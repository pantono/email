<?php

namespace Pantono\Email\Tests;

use Pantono\Email\Email;
use Pantono\Email\Exception\AttachmentTooLargeException;
use Pantono\Email\Model\MessageGenerator;
use PHPUnit\Framework\TestCase;
use Pantono\Database\Adapter\MysqlDb;
use Pantono\Email\Model\EmailAttachment;
use Pantono\Email\Model\EmailMessage;
use Pantono\Email\Repository\EmailRepository;
use Pantono\Hydrator\ProxyGenerator;
use Pantono\Hydrator\Locator\StaticLocator;
use Pantono\Contracts\Locator\LocatorInterface;
use Pantono\Storage\FileStorage;
use Pantono\Storage\Model\StoredFile;
use League\Flysystem\Filesystem;

class EmailAttachmentTest extends TestCase
{
    public function testAttachmentSurvivesMessageConstructionAndHtmlReplacement(): void
    {
        $generator = new MessageGenerator($this->createMock(Email::class));
        $generator->from('from@example.com')->subject('Subject')->setRenderedHtml('<p>Before</p>')->setRenderedText('Before');
        $generator->attach('invoice.pdf', "\x00\xffPDF", 'application/pdf');
        $message = $generator->generateMessageModel();
        $email = $message->createSymfonyMessage()->html('<p>After</p>');
        self::assertSame("\x00\xffPDF", $message->getAttachments()[0]->getData());
        self::assertCount(1, $email->getAttachments());
        self::assertSame("\x00\xffPDF", $email->getAttachments()[0]->getBody());
        self::assertSame('invoice.pdf', $email->getAttachments()[0]->getFilename());
    }

    public function testSingleAttachmentLimit(): void
    {
        $generator = new MessageGenerator($this->createMock(Email::class));
        $this->expectException(AttachmentTooLargeException::class);
        $generator->attach('large', str_repeat('x', 10 * 1024 * 1024 + 1));
    }

    public function testTotalAttachmentLimit(): void
    {
        $generator = new MessageGenerator($this->createMock(Email::class));
        $generator->attach('one', str_repeat('x', 10 * 1024 * 1024));
        $generator->attach('two', str_repeat('x', 10 * 1024 * 1024));
        $this->expectException(AttachmentTooLargeException::class);
        $generator->attach('three', 'x');
    }

    public function testDatabaseRoundTripLazyLoadingAndRollback(): void
    {
        $db = new MysqlDb('pdo-sqlite:///:memory:');
        $connection = $db->getDoctrineConnection();
        $connection->executeStatement('CREATE TABLE email_message (id INTEGER PRIMARY KEY AUTOINCREMENT, date_added TEXT, from_address TEXT, from_name TEXT, subject TEXT, text_message TEXT, html_message TEXT)');
        $connection->executeStatement('CREATE TABLE stored_file (id INTEGER PRIMARY KEY AUTOINCREMENT)');
        $connection->executeStatement('CREATE TABLE email_message_attachment (id INTEGER PRIMARY KEY AUTOINCREMENT, email_message_id INTEGER, stored_file_id INTEGER NOT NULL REFERENCES stored_file(id), filename TEXT NOT NULL, mime_type TEXT, size INTEGER, date_added TEXT)');
        $files = [];
        $storage = $this->createMock(FileStorage::class);
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->expects(self::exactly(2))->method('delete');
        $storage->method('getFilesystemForService')->willReturn($filesystem);
        $storage->expects(self::exactly(3))->method('uploadFile')->willReturnCallback(function (string $filename, string $data) use ($connection, &$files): StoredFile {
            $connection->executeStatement('INSERT INTO stored_file DEFAULT VALUES');
            $file = new StoredFile();
            $file->setId((int)$connection->lastInsertId());
            $file->setFilename($filename . $file->getId());
            $files[$file->getId()] = [$file, $data];
            return $file;
        });
        $storage->method('getFileById')->willReturnCallback(function (int $id) use (&$files) {
            return $files[$id][0] ?? null;
        });
        $storage->method('getFileData')->willReturnCallback(function (StoredFile $file) use (&$files) {
            return $files[$file->getId()][1];
        });
        $repository = new EmailRepository($db);
        $service = (new \ReflectionClass(Email::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Email::class, 'repository'))->setValue($service, $repository);
        (new \ReflectionProperty(Email::class, 'fileStorage'))->setValue($service, $storage);
        $generator = new MessageGenerator($this->createMock(Email::class));
        $generator->from('from@example.com')->subject('Subject')->setRenderedHtml('html')->setRenderedText('text');
        $generator->attach('binary.pdf', "\x00\xff\x80", 'application/pdf');
        $message = $generator->generateMessageModel();
        $service->saveMessage($message);
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::once())->method('getClassAutoWire')->with(Email::class)->willReturn($service);
        StaticLocator::setLocator($locator);
        if (!class_exists('Pantono\\Proxy\\EmailMessageProxyClass', false)) {
            eval(substr((new ProxyGenerator())->generateProxyClass(EmailMessage::class), 5));
        }
        $loaded = new \Pantono\Proxy\EmailMessageProxyClass();
        $loaded->setId($message->getId());
        self::assertSame("\x00\xff\x80", $loaded->getAttachments()[0]->getData());
        self::assertSame('binary.pdf', $loaded->getAttachments()[0]->getFilename());
        self::assertSame('application/pdf', $loaded->getAttachments()[0]->getMimeType());
        $service->saveMessage($message);
        self::assertSame(1, (int)$connection->fetchOne('SELECT COUNT(*) FROM stored_file'));
        $message->setAttachments([new EmailAttachment('valid', 'text/plain', 'data'), new EmailAttachment('invalid', 'text/plain', 'data')]);
        $connection->executeStatement("CREATE TRIGGER reject_attachment BEFORE INSERT ON email_message_attachment WHEN NEW.filename = 'invalid' BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        try {
            $service->saveMessage($message);
            self::fail('Expected database failure');
        } catch (\Doctrine\DBAL\Exception $e) {
            self::assertSame('binary.pdf', $service->getAttachmentsForMessage($message)[0]->getFilename());
            self::assertSame(1, (int)$connection->fetchOne('SELECT COUNT(*) FROM stored_file'));
        }
    }
}