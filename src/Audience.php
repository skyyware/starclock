<?php
declare(strict_types=1);

namespace Starclock;

use MailPoet\DI\ContainerWrapper;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Segments\SegmentSubscribersRepository;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Subscription\Blacklist;
use RuntimeException;

final class Audience
{
    private array $lists;
    private \wpdb $db;
    private string $prefix;

    public function __construct(public readonly NewsletterEntity $mail)
    {
        $this->db = $GLOBALS['wpdb'];
        $this->prefix = $this->db->prefix . 'mailpoet_';
        $this->lists = array_values(array_map('intval', $mail->getSegmentIds()));
        sort($this->lists);
        if (!$this->lists || min($this->lists) < 1 || count($this->lists) !== count(array_unique($this->lists))) {
            throw new RuntimeException('Die Empfängerauswahl ist nicht eindeutig.');
        }
    }

    private function rows(string $query, mixed ...$args): array
    {
        $result = $this->db->get_results($args ? $this->db->prepare($query, ...$args) : $query, ARRAY_A);
        if (!is_array($result) || $this->db->last_error) {
            throw new RuntimeException('MailPoet-Daten konnten nicht sicher gelesen werden.');
        }
        return $result;
    }

    public function verifyLists(): void
    {
        $rows = $this->rows("SELECT s.id AS segment_id FROM {$this->prefix}newsletter_segment ns
            LEFT JOIN {$this->prefix}segments s ON s.id=ns.segment_id AND s.type='default' AND s.deleted_at IS NULL
            WHERE ns.newsletter_id=%d ORDER BY ns.segment_id", $this->mail->getId());
        if (array_map('intval', array_column($rows, 'segment_id')) !== $this->lists) {
            throw new RuntimeException('Die gespeicherten Listen stimmen nicht mit der Vorlage überein.');
        }
    }

    public function guardOtherSends(string $day, int $ownCopy = 0): void
    {
        $lists = implode(',', $this->lists);
        $conflict = $this->rows("SELECT n.id FROM {$this->prefix}newsletters n
            JOIN {$this->prefix}newsletter_segment ns ON ns.newsletter_id=n.id
            LEFT JOIN {$this->prefix}sending_queues q ON q.newsletter_id=n.id AND q.deleted_at IS NULL
            LEFT JOIN {$this->prefix}scheduled_tasks t ON t.id=q.task_id
            WHERE ns.segment_id IN ($lists) AND n.type='standard' AND n.id<>%d
            AND (n.status IN ('scheduled','sending') OR n.sent_at >= %s OR t.in_progress=1
            OR (q.id IS NOT NULL AND (t.status IS NULL OR t.status NOT IN ('completed','cancelled','paused')
            OR t.processed_at >= %s AND t.status='completed')))
            AND NOT EXISTS (SELECT 1 FROM {$this->db->prefix}starclock_runs r
                WHERE r.adapter='mailpoet' AND r.external_id=n.id AND r.occurrence<%s
                AND r.state IN ('closed','expired','paused','cancelled') AND n.status='sending'
                AND (n.sent_at IS NULL OR n.sent_at<%s) AND t.in_progress=0 AND t.status IN ('paused','cancelled')
                AND JSON_UNQUOTE(JSON_EXTRACT(r.payload,'$.policy'))=%s
                AND JSON_UNQUOTE(JSON_EXTRACT(r.payload,'$.receipt'))=CAST(t.id AS CHAR)
                AND (SELECT COUNT(*) FROM {$this->prefix}sending_queues other WHERE other.newsletter_id=n.id AND other.deleted_at IS NULL)=1
                AND NOT EXISTS (SELECT 1 FROM {$this->db->prefix}starclock_attempts a WHERE a.run_id=r.id AND a.state='reserved'))
            LIMIT 1", $ownCopy, $day, $day, $day, $day, QueueAdapter::POLICY);
        if ($conflict) {
            throw new RuntimeException('Für eine gewählte Liste gibt es einen weiteren Versand. Bitte MailPoet prüfen.');
        }
    }

    private function members(?int $id = null): array
    {
        $lists = implode(',', $this->lists);
        return $this->rows("SELECT DISTINCT s.id, s.email, s.link_token FROM {$this->prefix}subscribers s
            JOIN {$this->prefix}subscriber_segment m ON m.subscriber_id=s.id
            WHERE m.segment_id IN ($lists) AND BINARY m.status='subscribed'
            AND BINARY s.status='subscribed' AND s.deleted_at IS NULL
            AND s.confirmed_at IS NOT NULL AND YEAR(s.confirmed_at)>0 AND MONTH(s.confirmed_at)>0
            AND DAYOFMONTH(s.confirmed_at)>0 AND s.confirmed_at<=UTC_TIMESTAMP()"
            . ($id === null ? '' : ' AND s.id=' . $id) . ' ORDER BY s.id');
    }

    public static function identity(string $address): string
    {
        return hash_hmac('sha256', strtolower($address), wp_salt('auth'));
    }

    public function snapshot(?SmtpTransport $transport = null): array
    {
        $this->verifyLists();
        $repo = ContainerWrapper::getInstance()->get(SegmentSubscribersRepository::class);
        $authorized = [];
        foreach ($this->lists as $list) {
            foreach ($repo->getSubscriberIdsInSegment($list) as $id) {
                if (!filter_var($id, FILTER_VALIDATE_INT) || $id < 1) {
                    throw new RuntimeException('Eine Empfängerkennung ist ungültig.');
                }
                $authorized[(int)$id] = true;
            }
        }
        ksort($authorized);
        $snapshot = [];
        foreach ($this->members() as $row) {
            if (!isset($authorized[(int)$row['id']]) || !is_email($row['email'])) {
                throw new RuntimeException('Liste und bestätigter Kontakt stimmen nicht überein.');
            }
            $transport?->checkAddress($row['email']);
            if ((new Blacklist())->isBlacklisted($row['email']) !== false) {
                continue;
            }
            if (!is_string($row['link_token']) || trim($row['link_token']) === '') {
                throw new RuntimeException('Ein persönlicher Abmeldeschlüssel fehlt.');
            }
            $snapshot[(int)$row['id']] = self::identity($row['email']);
        }
        if (!$snapshot || count(array_unique($snapshot)) !== count($snapshot)) {
            throw new RuntimeException('Die bestätigten Empfänger sind leer oder nicht eindeutig.');
        }
        return $snapshot;
    }

    public function eligible(int $id, string $identity): bool
    {
        $rows = $this->members($id);
        if (!$rows) {
            return false;
        }
        if (count($rows) !== 1 || !hash_equals($identity, self::identity($rows[0]['email']))) {
            throw new RuntimeException('Eine Empfängeradresse hat sich während des Laufs geändert.');
        }
        return (new Blacklist())->isBlacklisted($rows[0]['email']) === false;
    }

    public function subscriber(int $id, string $identity): ?SubscriberEntity
    {
        if (!$this->eligible($id, $identity)) {
            return null;
        }
        $repo = ContainerWrapper::getInstance()->get(SubscribersRepository::class);
        $subscriber = $repo->findOneById($id);
        if (!$subscriber instanceof SubscriberEntity) {
            throw new RuntimeException('Der bestätigte Kontakt konnte nicht geladen werden.');
        }
        $repo->refresh($subscriber);
        if (!is_string($subscriber->getLinkToken()) || trim($subscriber->getLinkToken()) === '') {
            throw new RuntimeException('Der Kontakt hat keinen gültigen Abmeldeschlüssel.');
        }
        if ((int)$subscriber->getId() !== $id || $subscriber->getStatus() !== 'subscribed'
            || $subscriber->getDeletedAt() || !hash_equals($identity, self::identity($subscriber->getEmail()))) {
            throw new RuntimeException('Der Kontakt stimmt nicht mit der Empfängerauswahl überein.');
        }
        return $subscriber;
    }

    public function recipient(int $id, string $identity): ?SubscriberEntity
    {
        $subscriber = $this->subscriber($id, $identity);
        if (!$subscriber) {
            return null;
        }
        $task = new ScheduledTaskEntity();
        $task->setType('sending');
        $filtered = apply_filters('mailpoet_sending_queue_subscribers_to_process', [$subscriber], $this->mail, $task);
        if ($filtered === []) {
            return null;
        }
        if (!is_array($filtered) || array_values($filtered) !== [$subscriber]
            || (int)$subscriber->getId() !== $id || $subscriber->getStatus() !== 'subscribed'
            || $subscriber->getDeletedAt() || !hash_equals($identity, self::identity($subscriber->getEmail()))) {
            throw new RuntimeException('Ein Filter hat die Empfängerauswahl verändert.');
        }
        return $subscriber;
    }
}
