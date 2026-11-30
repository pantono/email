<?php

namespace Pantono\Email;

use Symfony\Component\Mailer\Mailer;
use Pantono\Email\Repository\EmailRepository;
use Pantono\Hydrator\Hydrator;
use Pantono\Email\Model\EmailSend;
use Pantono\Email\Model\EmailMessage;
use Pantono\Email\Model\MessageGenerator;
use Pantono\Email\Exception\SubjectIsRequiredException;
use Pantono\Email\Exception\ToAddressRequired;
use Pantono\Email\Exception\InvalidToAddress;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Pantono\Email\Event\PreEmailSendEvent;
use Pantono\Email\Event\PostEmailSendEvent;
use Pantono\Email\Model\EmailStatus;
use Pantono\Email\Model\EmailTemplate;
use Pantono\Queue\QueueManager;
use Pantono\Config\Config;
use Pantono\Storage\FileStorage;
use Pantono\Email\Model\EmailAttachment;

class Email
{
    private Mailer $mailer;
    private EmailRepository $repository;
    private Hydrator $hydrator;
    private EmailAddresses $emailAddresses;
    private EventDispatcher $dispatcher;
    private EmailTemplates $templates;
    public const STATUS_PENDING = 1;
    public const STATUS_SENT = 2;
    public const STATUS_DELIVERED = 3;
    public const STATUS_SOFT_BOUNCE = 4;
    public const STATUS_HARD_BOUNCE = 5;
    public const STATUS_COMPLAINED = 6;
    public const STATUS_ERROR = 7;
    private QueueManager $queueManager;

    public function __construct( // @phpstan-ignore constructor.unusedParameter (Retained for backwards compatibility with named arguments.)
        Mailer          $mailer,
        EmailRepository $repository,
        Hydrator        $hydrator,
        EmailAddresses  $emailAddresses,
        EventDispatcher $dispatcher,
        EmailTemplates  $templates,
        QueueManager    $queueManager,
        Config          $config,
        private FileStorage $fileStorage
    )
    {
        $this->mailer = $mailer;
        $this->repository = $repository;
        $this->hydrator = $hydrator;
        $this->emailAddresses = $emailAddresses;
        $this->dispatcher = $dispatcher;
        $this->templates = $templates;
        $this->queueManager = $queueManager;
    }

    public function getEmailSendById(int $id): ?EmailSend
    {
        return $this->hydrator->hydrate(EmailSend::class, $this->repository->getEmailSendById($id));
    }

    public function getEmailMessageById(int $id): ?EmailMessage
    {
        return $this->hydrator->hydrate(EmailMessage::class, $this->repository->getEmailMessageById($id));
    }

    /** @return EmailAttachment[] */
    public function getAttachmentsForMessage(EmailMessage $message): array
    {
        return array_map(function (array $row): EmailAttachment {
            $file = $this->fileStorage->getFileById((int)$row['stored_file_id']);
            if ($file === null) {
                throw new \RuntimeException('Stored attachment file does not exist: ' . $row['stored_file_id']);
            }
            return new EmailAttachment($row['filename'], $row['mime_type'], $this->fileStorage->getFileData($file), (int)$row['stored_file_id']);
        }, $this->repository->getAttachmentsForMessage($message));
    }

    public function saveMessage(EmailMessage $message): void
    {
        $attachments = $message->getAttachments();
        EmailAttachment::validateSizes($attachments);
        $originalId = $message->getId();
        $uploadedFiles = [];
        $savedAttachments = [];
        $this->repository->beginTransaction();
        try {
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
            }
            $message->setAttachments($savedAttachments);
            $this->repository->saveMessage($message);
            $this->repository->endTransaction();
        } catch (\Throwable $e) {
            $this->repository->rollback();
            $message->setId($originalId);
            $message->setAttachments($attachments);
            foreach ($uploadedFiles as $file) {
                try {
                    $this->fileStorage->getFilesystemForService($file->getStorageService())?->delete($file->getFilename());
                } catch (\Throwable) {
                    // Preserve the original failure if cleanup fails.
                }
            }
            throw $e;
        }
    }

    /**
     * @return EmailSend[]
     */
    public function getSendsForEmail(EmailMessage $message): array
    {
        return $this->hydrator->hydrateSet(EmailSend::class, $this->repository->getSendsForEmail($message));
    }

    /**
     * @param string $type
     * @param array<string,mixed> $variables
     * @return MessageGenerator|null
     */
    public function createMessageForType(string $type, array $variables = []): ?MessageGenerator
    {
        $template = $this->templates->getTemplateForType($type);
        if (!$template) {
            return null;
        }
        return $this->createMessageFromTemplate($template, $variables);
    }

    /**
     * @param EmailTemplate $template
     * @param array<string,mixed> $variables
     * @return MessageGenerator
     */
    public function createMessageFromTemplate(EmailTemplate $template, array $variables = []): MessageGenerator
    {
        $html = $this->templates->renderTemplate($template, $variables);
        $text = strip_tags($html);
        return $this->createMessage()->subject($template->getSubject() ?? '')->setVariables($variables)->setRenderedHtml($html)->setRenderedText($text)->setTemplate($template);
    }

    public function sendTemplate(EmailTemplate $template, array $variables, string $toAddress, string $toName = '', array $attachments = []): MessageGenerator
    {
        $message = $this->createMessageFromTemplate($template, $variables);

        foreach ($attachments as $attachment) {
            $message->addAttachment($attachment);
        }

        $message->to($toAddress, $toName);
        $this->sendEmail($message);
        return $message;
    }

    public function sendEmailForType(string $type, array $variables, string $toAddress, string $toName = '', array $attachments = []): MessageGenerator
    {
        $message = $this->createMessageForType($type, $variables);
        if ($message === null) {
            throw new \RuntimeException('No email template found for type: ' . $type);
        }
        foreach ($attachments as $attachment) {
            $message->addAttachment($attachment);
        }
        $message->to($toAddress, $toName);
        $this->sendEmail($message);
        return $message;
    }

    public function sendInkyTemplate(string $toAddress, string $toName, string $inkyTemplate, array $variables = [], ?string $fromAddress = null, ?string $fromName = null): EmailMessage
    {
        $variables['content'] = $inkyTemplate;
        $email = $this->createMessage()
            ->subject('test')
            ->template('email/inky-template.twig')
            ->setVariables($variables)
            ->to($toAddress, $toName);

        if ($fromAddress) {
            $email->from($fromAddress, $fromName ?: $fromAddress);
        }

        $this->sendEmail($email);

        return $email->getMessage();
    }

    public function createMessage(): MessageGenerator
    {
        $config = $this->getEmailConfig();
        return new MessageGenerator($this)->from($config['default_from_address'], $config['default_from_name']);
    }

    public function sendEmail(MessageGenerator $email): void
    {
        $config = $this->getEmailConfig();
        $this->validateMessageGenerator($email);
        $this->renderEmail($email);
        $message = $email->generateMessageModel();
        $this->saveMessage($message);
        $pendingStatus = $this->getStatusById(self::STATUS_PENDING);
        if (!$pendingStatus) {
            throw new \RuntimeException('Pending status does not exist');
        }
        foreach ($email->getToAddresses() as $address) {
            $send = $message->createEmailSend($address->getAddress(), $address->getName());
            $send->setDateSent(new \DateTimeImmutable());
            $send->setStatus($pendingStatus);
            $mailerSend = $send->createSymfonyModel();
            $send->setMessageId($mailerSend->generateMessageId());
            $this->repository->saveEmailSend($send);
            if ($config['deferred_send'] === false) {
                $this->sendEmailSend($send);
            } else {
                $this->queueEmailSend($send);
            }
            $this->repository->saveEmailSend($send);
            $email->addSend($send);
        }
    }

    public function queueEmailSend(EmailSend $send): void
    {
        $this->queueManager->createTask('send_email', ['send_id' => $send->getId()]);
    }

    public function sendEmailSend(EmailSend $send): void
    {
        $sentStatus = $this->getStatusById(self::STATUS_SENT);
        if (!$sentStatus) {
            throw new \RuntimeException('Sent status does not exist');
        }
        $errorStatus = $this->getStatusById(self::STATUS_ERROR);
        if (!$errorStatus) {
            throw new \RuntimeException('Error status does not exist');
        }
        $mailerSend = $send->createSymfonyModel();
        $mailerSend->html($this->replaceTracking($send->getMessage()->getHtmlMessage(), $send->getTrackingKey()));
        try {
            $mailerSend->ensureValidity();
            $preSendEvent = new PreEmailSendEvent();
            $preSendEvent->setSend($send);
            $this->dispatcher->dispatch($preSendEvent);
            $this->mailer->send($mailerSend);
            $send->setStatus($sentStatus);
        } catch (\Exception $e) {
            $send->setStatus($errorStatus);
            $send->setErrorMessage($e->getMessage());
        }
        $this->repository->saveEmailSend($send);
        $postSendEvent = new PostEmailSendEvent();
        $postSendEvent->setSend($send);
        $this->dispatcher->dispatch($postSendEvent);
    }

    private function validateMessageGenerator(MessageGenerator $email): void
    {
        if ($email->getSubject() === null) {
            throw new SubjectIsRequiredException('Subject is required to send an e-mail');
        }
        if (empty($email->getToAddresses())) {
            throw new ToAddressRequired('At least 1 to address is required to send an e-mail');
        }
        foreach ($email->getToAddresses() as $address) {
            $valid = $this->emailAddresses->validateEmailAddress($address->getAddress());
            if ($valid === false) {
                $email->removeToAddress($address->getAddress());
            }
        }
        if (empty($email->getToAddresses())) {
            throw new InvalidToAddress('No valid e-mail addresses to send to');
        }
    }

    public function renderEmail(MessageGenerator $email): void
    {
        if (!$email->getRenderedHtml()) {
            $htmlContent = $this->templates->renderTemplate($email->getTemplate(), $email->getContext());
            $email->setRenderedHtml($htmlContent);
        }
        $textContent = $this->generatePlainText($email->getRenderedHtml());
        $email->setRenderedText($textContent);
    }

    public function generatePlainText(string $html): string
    {
        $html = preg_replace('/<!--[\s\S]*?-->/', '', $html);
        $html = preg_replace('~<(head|style|script)\b[^>]*>[\s\S]*?</\1\s*>~i', '', $html);
        $html = preg_replace_callback('~<a\b([^>]*)>([\s\S]*?)</a\s*>~i', function (array $matches): string {
            if (!preg_match('~\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i', $matches[1], $href)) {
                return $matches[2];
            }
            $url = $href[1] !== '' ? $href[1] : ($href[2] ?? '');
            if ($url === '') {
                $url = $href[3] ?? '';
            }
            $decodedUrl = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = html_entity_decode(trim(strip_tags($matches[2])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decodedUrl === '' || str_starts_with($decodedUrl, '#') || stripos($decodedUrl, 'mailto:') === 0 || $text === $decodedUrl) {
                return $matches[2];
            }
            return $text === '' ? $url : $matches[2] . ' (' . $url . ')';
        }, $html);
        $html = preg_replace('~<br\b[^>]*>~i', "\n", $html);
        $html = preg_replace('~<li\b[^>]*>~i', '- ', $html);
        $html = preg_replace('~</li\s*>~i', "\n", $html);
        $html = preg_replace('~</(?:p|div|h[1-6]|table|tr|ul|ol)\s*>~i', "\n\n", $html);
        $html = preg_replace('~</(?:td|th)\s*>~i', ' ', $html);
        $plainText = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plainText = str_replace(["\xc2\xa0", "\r\n", "\r"], [' ', "\n", "\n"], $plainText);
        $lines = explode("\n", $plainText);
        $lines = array_map(fn(string $line): string => trim(preg_replace('/[ \t]+/', ' ', $line)), $lines);
        return trim(preg_replace('/\n{3,}/', "\n\n", implode("\n", $lines)));
    }

    private function replaceTracking(string $content, string $code): string
    {
        return str_replace('__TRACKING_CODE__', $code, $content);
    }

    public function addLogToSend(EmailSend $send, string $entry): void
    {
        $this->repository->addLogToSend($send, $entry);
    }

    public function getStatusById(int $id): ?EmailStatus
    {
        return $this->hydrator->hydrate(EmailStatus::class, $this->repository->getStatusById($id));
    }

    private function getEmailConfig(): array
    {
        $config = $this->repository->getConfig();
        if ($config === null) {
            $config = [
                'check_dns' => '1',
                'check_smtp' => '0',
                'check_disposable_domain' => 1,
                'default_from_name' => 'Pantono',
                'default_from_address' => 'noreply@pantono.com',
                'deferred_send' => 0
            ];
        }
        return $config;
    }
}
