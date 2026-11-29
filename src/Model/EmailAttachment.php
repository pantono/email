<?php

namespace Pantono\Email\Model;

use Pantono\Email\Exception\AttachmentTooLargeException;

final class EmailAttachment
{
    public function __construct(private string $filename, private string $mimeType, private string $data, private ?int $storedFileId = null)
    {
    }

    public function getFilename(): string
    {
        return $this->filename;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function getData(): string
    {
        return $this->data;
    }

    public function getSize(): int
    {
        return strlen($this->data);
    }

    public function getStoredFileId(): ?int
    {
        return $this->storedFileId;
    }

    /** @param EmailAttachment[] $attachments */
    public static function validateSizes(array $attachments): void
    {
        $total = 0;
        foreach ($attachments as $attachment) {
            $size = $attachment->getSize();
            if ($size > 10 * 1024 * 1024) {
                throw new AttachmentTooLargeException('An attachment cannot exceed 10 MB');
            }
            $total += $size;
        }
        if ($total > 20 * 1024 * 1024) {
            throw new AttachmentTooLargeException('Attachments cannot exceed 20 MB in total');
        }
    }
}