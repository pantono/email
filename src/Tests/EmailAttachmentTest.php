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
        $connection->executeStatement('CREATE TABLE email_message_attachment (id INTEGER PRIMARY KEY AUTOINCREMENT, email_message_id INTEGER, filename TEXT NOT NULL, mime_type TEXT, size INTEGER, data BLOB, date_added TEXT)');
        $repository = new EmailRepository($db);
        $generator = new MessageGenerator($this->createMock(Email::class));
        $generator->from('from@example.com')->subject('Subject')->setRenderedHtml('html')->setRenderedText('text');
        $generator->attach('binary.pdf', "\x00\xff\x80", 'application/pdf');
        $message = $generator->generateMessageModel();
        $repository->saveMessage($message);
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::once())->method('getClassAutoWire')->with(EmailRepository::class)->willReturn($repository);
        StaticLocator::setLocator($locator);
        if (!class_exists('Pantono\\Proxy\\EmailMessageProxyClass', false)) {
            eval(substr((new ProxyGenerator())->generateProxyClass(EmailMessage::class), 5));
        }
        $loaded = new \Pantono\Proxy\EmailMessageProxyClass();
        $loaded->setId($message->getId());
        self::assertSame("\x00\xff\x80", $loaded->getAttachments()[0]->getData());
        self::assertSame('binary.pdf', $loaded->getAttachments()[0]->getFilename());
        self::assertSame('application/pdf', $loaded->getAttachments()[0]->getMimeType());
        $message->setAttachments([new EmailAttachment('valid', 'text/plain', 'data'), new EmailAttachment('invalid', 'text/plain', 'data')]);
        $connection->executeStatement("CREATE TRIGGER reject_attachment BEFORE INSERT ON email_message_attachment WHEN NEW.filename = 'invalid' BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        try {
            $repository->saveMessage($message);
            self::fail('Expected database failure');
        } catch (\Doctrine\DBAL\Exception $e) {
            self::assertSame('binary.pdf', $repository->getAttachmentsForMessage($message)[0]->getFilename());
        }
    }
}