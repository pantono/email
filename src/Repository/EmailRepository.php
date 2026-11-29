<?php

namespace Pantono\Email\Repository;

use Pantono\Database\Repository\DefaultRepository;
use Pantono\Email\Model\EmailSend;
use Pantono\Email\Model\EmailMessage;
use Pantono\Email\Model\EmailAttachment;
use Doctrine\DBAL\ParameterType;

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
        EmailAttachment::validateSizes($attachments);
        $originalId = $message->getId();
        $this->beginTransaction();
        try {
            $id = $this->insertOrUpdate('email_message', 'id', $originalId, $message->getAllData());
            if ($id) {
                $message->setId($id);
            }
            $this->getDb()->delete($this->quoteTable('email_message_attachment'), ['email_message_id' => $message->getId()]);
            foreach ($attachments as $attachment) {
                $query = $this->getDb()->createQueryBuilder()->insert($this->quoteTable('email_message_attachment'));
                foreach (['email_message_id' => $message->getId(), 'filename' => $attachment->getFilename(), 'mime_type' => $attachment->getMimeType(), 'size' => $attachment->getSize(), 'data' => $attachment->getData(), 'date_added' => (new \DateTimeImmutable())->format('Y-m-d H:i:s')] as $column => $value) {
                    $query->setValue($this->quoteTable($column), ':' . $column)
                        ->setParameter($column, $value, $column === 'data' ? ParameterType::BINARY : ParameterType::STRING);
                }
                $query->executeStatement();
            }
            $this->endTransaction();
        } catch (\Throwable $e) {
            $this->rollback();
            $message->setId($originalId);
            throw $e;
        }
    }

    /** @return EmailAttachment[] */
    public function getAttachmentsForMessage(EmailMessage $message): array
    {
        if ($message->getId() === null) {
            return [];
        }
        $rows = $this->selectRowsByValues('email_message_attachment', ['email_message_id' => $message->getId()], 'id');
        return array_map(static function (array $row): EmailAttachment {
            $data = is_resource($row['data']) ? stream_get_contents($row['data']) : $row['data'];
            return new EmailAttachment($row['filename'], $row['mime_type'], $data);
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
