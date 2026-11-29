<?php

namespace Pantono\Email\Model;

use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Address;
use Pantono\Contracts\Application\Interfaces\SavableInterface;
use Pantono\Database\Traits\SavableModel;
use Pantono\Contracts\Attributes\DatabaseTable;
use Pantono\Contracts\Attributes\FieldName;
use Pantono\Contracts\Attributes\Lazy;
use Pantono\Contracts\Attributes\Locator;
use Pantono\Contracts\Attributes\NoSave;
use Pantono\Email\Repository\EmailRepository;

#[DatabaseTable('email_message')]
class EmailMessage implements SavableInterface
{
    use SavableModel;

    private ?int $id = null;
    private \DateTimeInterface $dateAdded;
    private string $fromAddress;
    private string $fromName;
    private string $subject;
    private string $textMessage;
    private string $htmlMessage;
    /** @var EmailAttachment[] */
    #[Locator(className: EmailRepository::class, methodName: 'getAttachmentsForMessage'), FieldName('$this'), Lazy, NoSave]
    private array $attachments = [];

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getDateAdded(): \DateTimeInterface
    {
        return $this->dateAdded;
    }

    public function setDateAdded(\DateTimeInterface $dateAdded): void
    {
        $this->dateAdded = $dateAdded;
    }

    public function createSymfonyMessage(): Email
    {
        $email = (new Email())->from(new Address($this->getFromAddress(), $this->getFromName()))
            ->subject($this->getSubject())
            ->html($this->getHtmlMessage())
            ->text($this->getTextMessage());
        foreach ($this->getAttachments() as $attachment) {
            $email->attach($attachment->getData(), $attachment->getFilename(), $attachment->getMimeType());
        }
        return $email;
    }

    /** @return EmailAttachment[] */
    public function getAttachments(): array
    {
        return $this->attachments;
    }

    /** @param EmailAttachment[] $attachments */
    public function setAttachments(array $attachments): void
    {
        $this->attachments = $attachments;
    }

    public function getFromAddress(): string
    {
        return $this->fromAddress;
    }

    public function setFromAddress(string $fromAddress): void
    {
        $this->fromAddress = $fromAddress;
    }

    public function getFromName(): string
    {
        return $this->fromName;
    }

    public function setFromName(string $fromName): void
    {
        $this->fromName = $fromName;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function setSubject(string $subject): void
    {
        $this->subject = $subject;
    }

    public function getHtmlMessage(): string
    {
        return $this->htmlMessage;
    }

    public function setHtmlMessage(string $htmlMessage): void
    {
        $this->htmlMessage = $htmlMessage;
    }

    public function getTextMessage(): string
    {
        return $this->textMessage;
    }

    public function setTextMessage(string $textMessage): void
    {
        $this->textMessage = $textMessage;
    }

    public function createEmailSend(string $to, ?string $toName = null): EmailSend
    {
        $send = new EmailSend();
        $send->setEmailMessageId($this->getId());
        $send->setMessage($this);
        $send->setToAddress($to);
        $send->setTrackingKey(uniqid());
        $send->setToName($toName ?? null);

        return $send;
    }
}
