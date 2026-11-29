<?php

namespace Pantono\Email\Model;

use Symfony\Component\Mime\Address;
use Pantono\Contracts\Locations\BrandInterface;
use Pantono\Email\Email;

class MessageGenerator
{
    private Email $mailer;
    private ?Address $from = null;
    private ?Address $replyTo = null;
    private ?EmailTemplate $template = null;
    private string $twigTemplateFile;
    /**
     * @var Address[]
     */
    private array $toAddresses = [];
    private ?string $subject = null;
    private array $context = [];
    /** @var EmailAttachment[] */
    private array $attachments = [];

    private ?string $renderedText = null;
    private ?string $renderedHtml = null;
    /**
     * @var EmailSend[]
     */
    private array $sends = [];

    private ?EmailMessage $message = null;

    public function __construct(Email $mailer)
    {
        $this->mailer = $mailer;
    }

    public function to(string $address, string $name = ''): self
    {
        $this->toAddresses[] = new Address($address, $name);
        return $this;
    }

    public function attach(string $filename, string $data, string $mimeType = 'application/octet-stream'): self
    {
        return $this->addAttachment(new EmailAttachment($filename, $mimeType, $data));
    }

    public function addAttachment(EmailAttachment $attachment): self
    {
        EmailAttachment::validateSizes([...$this->attachments, $attachment]);
        $this->attachments[] = $attachment;
        return $this;
    }

    /** @return EmailAttachment[] */
    public function getAttachments(): array
    {
        return $this->attachments;
    }

    public function from(string $address, string $name = ''): self
    {
        $this->from = new Address($address, $name);
        return $this;
    }

    public function template(string $template): self
    {
        $this->twigTemplateFile = $template;
        return $this;
    }

    public function subject(string $subject): self
    {
        $this->subject = $subject;
        return $this;
    }

    public function replyTo(string $address, string $name): self
    {
        $this->replyTo = new Address($address, $name);
        return $this;
    }

    public function setVariables(array $variables): self
    {
        $this->context = $variables;
        return $this;
    }

    public function addVariable(string $variable, mixed $value): self
    {
        $this->context[$variable] = $value;
        return $this;
    }

    public function getReplyTo(): ?Address
    {
        return $this->replyTo;
    }

    public function getTwigTemplateFile(): string
    {
        return $this->twigTemplateFile;
    }

    public function getContext(): array
    {
        return $this->context;
    }

    public function send(): self
    {
        $this->mailer->sendEmail($this);
        return $this;
    }

    public function generateMessageModel(): EmailMessage
    {
        $message = new EmailMessage();
        $message->setTextMessage($this->getRenderedText());
        $message->setHtmlMessage($this->getRenderedHtml());
        $message->setSubject($this->getSubject());
        $message->setDateAdded(new \DateTime);
        $message->setFromAddress($this->getFrom()->getAddress());
        $message->setFromName($this->getFrom()->getName());
        $message->setAttachments($this->getAttachments());
        $this->message = $message;
        return $message;
    }

    public function getSubject(): ?string
    {
        return $this->subject;
    }

    public function getFrom(): ?Address
    {
        return $this->from;
    }

    public function getMessage(): ?EmailMessage
    {
        return $this->message;
    }

    public function getTemplate(): ?EmailTemplate
    {
        return $this->template;
    }

    public function setTemplate(?EmailTemplate $template = null): MessageGenerator
    {
        $this->template = $template;
        return $this;
    }

    public function removeToAddress(string $email): void
    {
        $addresses = [];
        foreach ($this->getToAddresses() as $address) {
            if ($address->getAddress() !== $email) {
                $addresses[] = $address;
            }
        }
        $this->toAddresses = $addresses;
    }

    public function getToAddresses(): array
    {
        return $this->toAddresses;
    }

    public function getRenderedText(): ?string
    {
        return $this->renderedText;
    }

    public function setRenderedText(?string $renderedText): MessageGenerator
    {
        $this->renderedText = $renderedText;
        return $this;
    }

    public function getRenderedHtml(): ?string
    {
        return $this->renderedHtml;
    }

    public function setRenderedHtml(?string $renderedHtml): MessageGenerator
    {
        $this->renderedHtml = $renderedHtml;
        return $this;
    }

    public function addSend(EmailSend $send): self
    {
        $this->sends[] = $send;
        return $this;
    }

    public function getSends(): array
    {
        return $this->sends;
    }
}
