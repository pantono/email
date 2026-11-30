<?php

namespace Pantono\Email\Repository;

use Pantono\Database\Repository\DefaultRepository;
use Pantono\Email\Model\EmailSend;
use Pantono\Email\Model\EmailMessage;

class EmailRepository extends DefaultRepository
{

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
        $originalId = $message->getId();
        $id = $this->insertOrUpdate('email_message', 'id', $originalId, $message->getAllData());
        if ($id) {
            $message->setId($id);
        }
        $this->getDb()->delete($this->quoteTable('email_message_attachment'), ['email_message_id' => $message->getId()]);
        foreach ($attachments as $attachment) {
            $fileId = $attachment->getStoredFileId();
            if ($fileId === null) {
                throw new \RuntimeException('Attachment has no stored file ID');
            }
            $query = $this->getDb()->createQueryBuilder()->insert($this->quoteTable('email_message_attachment'));
            foreach (['email_message_id' => $message->getId(), 'stored_file_id' => $fileId, 'filename' => $attachment->getFilename(), 'mime_type' => $attachment->getMimeType(), 'size' => $attachment->getSize(), 'date_added' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')] as $column => $value) {
                $query->setValue($this->quoteTable($column), ':' . $column)
                    ->setParameter($column, $value);
            }
            $query->executeStatement();
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function getAttachmentsForMessage(EmailMessage $message): array
    {
        if ($message->getId() === null) {
            return [];
        }
        return $this->selectRowsByValues('email_message_attachment', ['email_message_id' => $message->getId()], 'id');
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
