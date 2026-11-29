<?php

namespace Pantono\Email\Repository;

use Pantono\Database\Repository\DefaultRepository;
use Pantono\Email\Model\EmailSend;
use Pantono\Email\Model\EmailMessage;
use Pantono\Email\Model\EmailAttachment;
use Pantono\Database\Adapter\Db;
use Pantono\Storage\FileStorage;

class EmailRepository extends DefaultRepository
{
    public function __construct(Db $db, private FileStorage $fileStorage)
    {
        parent::__construct($db);
    }

    public function getEmailMessageById(int $id): ?array
    {
        return $this->selectSingleRow('email_message', 'id', $id);
    }

    public function getEmailSendById(int $id): ?array
    {
        return $this->selectSingleRow('email_send', 'id', $id);
    }

    public function saveEmailSend(EmailSend $send): void
    {
        $id = $this->insertOrUpdate('email_send', 'id', $send->getId(), $send->getAllData());
        if ($id) {
            $send->setId($id);
        }
    }

    public function saveMessage(EmailMessage $message): void
    {
        $attachments = $message->getAttachments();
        EmailAttachment::validateSizes($attachments);
        $originalId = $message->getId();
        $uploadedFiles = [];
        $savedAttachments = [];
        $this->beginTransaction();
        try {
            $id = $this->insertOrUpdate('email_message', 'id', $originalId, $message->getAllData());
            if ($id) {
                $message->setId($id);
            }
            $this->getDb()->delete($this->quoteTable('email_message_attachment'), ['email_message_id' => $message->getId()]);
            foreach ($attachments as $attachment) {
                $fileId = $attachment->getStoredFileId();
                if ($fileId === null) {
                    $file = $this->fileStorage->uploadFile('email-attachment.bin', $attachment->getData());
                    $uploadedFiles[] = $file;
                    $fileId = $file->getId();
                    if ($fileId === null) {
                        throw new \RuntimeException('Uploaded attachment has no stored file ID');
                    }
                }
                $savedAttachments[] = new EmailAttachment($attachment->getFilename(), $attachment->getMimeType(), $attachment->getData(), $fileId);
                $query = $this->getDb()->createQueryBuilder()->insert($this->quoteTable('email_message_attachment'));
                foreach (['email_message_id' => $message->getId(), 'stored_file_id' => $fileId, 'filename' => $attachment->getFilename(), 'mime_type' => $attachment->getMimeType(), 'size' => $attachment->getSize(), 'date_added' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')] as $column => $value) {
                    $query->setValue($this->quoteTable($column), ':' . $column)
                        ->setParameter($column, $value);
                }
                $query->executeStatement();
            }
            $this->endTransaction();
        } catch (\Throwable $e) {
            $this->rollback();
            $message->setId($originalId);
            foreach ($uploadedFiles as $file) {
                try {
                    $this->fileStorage->getFilesystemForService($file->getStorageService())?->delete($file->getFilename());
                } catch (\Throwable) {
                    // Preserve the original failure if cleanup fails.
                }
            }
            throw $e;
        }
        $message->setAttachments($savedAttachments);
    }

    /** @return EmailAttachment[] */
    public function getAttachmentsForMessage(EmailMessage $message): array
    {
        if ($message->getId() === null) {
            return [];
        }
        $rows = $this->selectRowsByValues('email_message_attachment', ['email_message_id' => $message->getId()], 'id');
        return array_map(function (array $row): EmailAttachment {
            $file = $this->fileStorage->getFileById((int)$row['stored_file_id']);
            if ($file === null) {
                throw new \RuntimeException('Stored attachment file does not exist: ' . $row['stored_file_id']);
            }
            return new EmailAttachment($row['filename'], $row['mime_type'], $this->fileStorage->getFileData($file), (int)$row['stored_file_id']);
        }, $rows);
    }

    public function getSendsForEmail(EmailMessage $message): array
    {
        return $this->selectRowsByValues('email_send', ['email_message_id' => $message->getId()]);
    }

    public function addLogToSend(EmailSend $send, string $entry): void
    {
        $this->getDb()->insert('email_send_log', [
            'send_id' => $send->getId(),
            'date' => (new \DateTime)->format('Y-m-d H:i:s'),
            'entry' => $entry
        ]);
    }

    public function getStatusById(int $id): ?array
    {
        return $this->selectSingleRow('email_status', 'id', $id);
    }

    public function getConfig(): ?array
    {
        $select = $this->getDb()->select('c.*')->from('email_config', 'c');
        return $this->getDb()->fetchRow($select);
    }
}
