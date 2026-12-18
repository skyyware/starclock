<?php
declare(strict_types=1);

namespace Starclock;

use MailPoet\API\JSON\SuccessResponse;
use MailPoet\API\JSON\v1\SendingQueue;
use MailPoet\DI\ContainerWrapper;
use MailPoet\Newsletter\Sending\ScheduledTasksRepository;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Newsletter\NewslettersRepository;
use RuntimeException;

class MailPoetAdapter implements Source
{
    public function __construct(public readonly SmtpTransport $transport = new SmtpTransport())
    {
    }

    public function id(): string
    {
        return 'mailpoet';
    }

    public function label(): string
    {
        return 'MailPoet';
    }

    public function available(): void
    {
        if (!class_exists(ContainerWrapper::class)) {
            throw new RuntimeException('MailPoet ist nicht aktiv. Der Zeitplan bleibt pausiert.');
        }
        foreach ([
            NewslettersRepository::class => ['findOneById', 'refresh', 'findDraftByTypes'],
            \MailPoet\Segments\SegmentSubscribersRepository::class => ['getSubscriberIdsInSegment'],
            \MailPoet\Subscribers\SubscribersRepository::class => ['findOneById', 'refresh'],
            \MailPoet\Newsletter\Renderer\Renderer::class => ['render'],
            \MailPoet\Newsletter\Shortcodes\Shortcodes::class => ['setNewsletter', 'setSubscriber', 'setQueue', 'replace'],
            \MailPoet\Subscription\Blacklist::class => ['isBlacklisted'],
            \MailPoet\Subscription\SubscriptionUrlFactory::class => ['getConfirmUnsubscribeUrl', 'getUnsubscribeUrl'],
        ] as $class => $methods) {
            foreach ($methods as $method) {
                if (!method_exists($class, $method)) {
                    throw new RuntimeException('Eine benötigte MailPoet-Funktion fehlt. Bitte die Schnittstellen prüfen.');
                }
            }
        }
    }

    protected function service(string $class): object
    {
        $this->available();
        return ContainerWrapper::getInstance()->get($class);
    }

    protected function mail(int $id): NewsletterEntity
    {
        $repo = $this->service(NewslettersRepository::class);
        $mail = $repo->findOneById($id);
        if (!$mail) {
            throw new RuntimeException('Die gewählte Mail wurde nicht gefunden.');
        }
        $repo->refresh($mail);
        return $mail;
    }

    public function choices(): array
    {
        return array_map(static fn($mail): array => ['id' => (int)$mail->getId(), 'label' => (string)$mail->getSubject()],
            $this->service(NewslettersRepository::class)->findDraftByTypes(['standard']));
    }

    public static function fingerprint(NewsletterEntity $mail): string
    {
        $segments = array_map('intval', $mail->getSegmentIds());
        sort($segments);
        return hash('sha256', json_encode([
            $mail->getType(), $mail->getBody(), $mail->getSubject(), $mail->getPreheader(),
            $mail->getSenderName(), $mail->getSenderAddress(), $mail->getReplyToName(),
            $mail->getReplyToAddress(), $segments, $mail->getFilterSegmentId(),
        ], JSON_THROW_ON_ERROR));
    }

    public function inspect(int $templateId, bool $requireDraft = true): array
    {
        $mail = $this->mail($templateId);
        $details = $this->metadata($mail, $requireDraft);
        $source = new Audience($mail);
        $source->verifyLists();
        $details['content_hash'] = $details['fingerprint'];
        $details['delivery'] = $this->transport->profile($mail);
        $details['fingerprint'] = hash('sha256', 'smtp-v1|' . $details['content_hash'] . '|' . $details['delivery']);
        return $details;
    }

    public function audience(int $id, array $approved): Audience
    {
        $mail = $this->mail($id);
        $source = new Audience($mail);
        $source->verifyLists();
        if (!hash_equals($approved['content_hash'], $this->metadata($mail, true)['fingerprint'])
            || !hash_equals($approved['delivery'], $this->transport->profile($mail))) {
            throw new RuntimeException('Vorlage oder Versandweg hat sich geändert. Bitte erneut prüfen.');
        }
        return $source;
    }

    public function preflight(int $id, array $approved): void
    {
        try {
            $audience = $this->audience($id, $approved);
            $snapshot = $audience->snapshot($this->transport);
            $letter = new Letter($audience->mail);
            foreach ($snapshot as $subscriberId => $identity) {
                $sample = $audience->subscriber($subscriberId, $identity);
                if ($sample) {
                    $letter->forSubscriber($sample);
                    return;
                }
            }
        } catch (\Throwable $failure) {
            if ($failure::class === RuntimeException::class && str_starts_with($failure->getFile(), __DIR__ . '/')) {
                throw $failure;
            }
            throw new RuntimeException('Vorlage, persönliche Links und Empfängerauswahl konnten nicht geprüft werden.');
        }
        throw new RuntimeException('Für die ausgewählten Listen fehlt ein bestätigter Empfänger.');
    }

    protected function metadata(NewsletterEntity $mail, bool $requireDraft): array
    {
        if ($mail->getType() !== 'standard' || ($requireDraft && $mail->getStatus() !== 'draft') || $mail->getDeletedAt()) {
            throw new RuntimeException('Bitte einen unveröffentlichten Standard-Newsletter als Vorlage wählen.');
        }
        if (!$mail->getSubject() || !is_email($mail->getSenderAddress()) || !is_email($mail->getReplyToAddress())) {
            throw new RuntimeException('Betreff, Absender und Antwortadresse müssen in MailPoet vollständig sein.');
        }
        if (!str_contains($mail->getContent(), '[link:subscription_unsubscribe')) {
            throw new RuntimeException('In der Vorlage fehlt der MailPoet-Abmeldelink.');
        }
        if ($mail->getFilterSegmentId()) {
            throw new RuntimeException('Bitte feste MailPoet-Listen ohne zusätzliches Filtersegment verwenden.');
        }
        $lists = [];
        foreach ($mail->getNewsletterSegments() as $membership) {
            $segment = $membership->getSegment();
            if (!$segment) {
                throw new RuntimeException('Eine Empfängerliste fehlt. Bitte die Vorlage prüfen.');
            }
            if ($segment->getDeletedAt() || $segment->getType() !== 'default') {
                throw new RuntimeException('Bitte aktive MailPoet-Listen verwenden.');
            }
            $lists[] = (string)$segment->getName();
        }
        if (!$lists) {
            throw new RuntimeException('In der Vorlage fehlt die Empfängerliste.');
        }
        return ['fingerprint' => self::fingerprint($mail), 'subject' => $mail->getSubject(),
            'sender' => $mail->getSenderName() . ' <' . $mail->getSenderAddress() . '>',
            'reply_to' => $mail->getReplyToAddress(), 'lists' => $lists];
    }

    public function pause(int $copyId): void
    {
        $mail = $this->mail($copyId);
        $queue = $mail->getLatestQueue();
        if (!$queue) {
            return;
        }
        $task = $queue->getTask();
        if (!$task) {
            throw new RuntimeException('Der MailPoet-Versandbeleg fehlt. Starclock aktiviert lassen und den Lauf prüfen.');
        }
        $tasks = $this->service(ScheduledTasksRepository::class);
        $tasks->refresh($task);
        if (!in_array($task->getStatus(), ['completed', 'cancelled', 'paused'], true)
            && !$this->service(SendingQueue::class)->pause(['newsletter_id' => $copyId]) instanceof SuccessResponse) {
            throw new RuntimeException('Der offene MailPoet-Lauf konnte nicht pausiert werden. Starclock aktiviert lassen und den Versand in MailPoet prüfen.');
        }
        $tasks->refresh($task);
        if ($task->getInProgress()) {
            throw new RuntimeException('MailPoet verarbeitet noch ein Versandpaket. Der Plan ist gestoppt; nach Abschluss erneut versuchen. Bereits übergebene E-Mails lassen sich nicht zurückholen.');
        }
        if (!in_array($task->getStatus(), ['completed', 'cancelled', 'paused'], true)) {
            throw new RuntimeException('MailPoet bestätigt die Pause noch nicht. Starclock aktiviert lassen.');
        }
    }

    public function deliveryState(int $copyId): string
    {
        $queue = $this->mail($copyId)->getLatestQueue();
        if (!$queue) {
            return 'draft';
        }
        return match ($queue->getTask()?->getStatus()) {
            'completed' => 'completed', 'paused' => 'paused', 'cancelled' => 'cancelled',
            default => 'queued',
        };
    }
}
