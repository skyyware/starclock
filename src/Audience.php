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

    private static function normalizedText(string $html): string
    {
        $text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\[[^\]]*\]/u', '', $text) ?? '';
        return mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', remove_accents($text)) ?? '', 'UTF-8');
    }

    private static function messageText(mixed $blocks): ?string
    {
        if (!is_array($blocks) || !array_is_list($blocks)) {
            return null;
        }
        $text = '';
        foreach ($blocks as $block) {
            $type = $block['type'] ?? null;
            if ($type === 'container' && is_array($block['blocks'] ?? null)) {
                $nested = self::messageText($block['blocks']);
                if ($nested === null) {
                    return null;
                }
                $text .= $nested;
            } elseif ($type === 'text' && is_string($block['text'] ?? null)) {
                $text .= self::normalizedText($block['text']);
            } elseif (!in_array($type, ['header','footer','button','image','divider','spacer','social'], true)) {
                return null;
            }
        }
        return $text;
    }

    private function independentCampaign(array $row, int $masterId): bool
    {
        if ($masterId < 1 || (int)$row['id'] === $masterId || $row['parent_id'] !== null || $row['deleted_at'] !== null
            || !$row['task_id'] || $row['task_type'] !== 'sending' || $row['task_deleted'] !== null || $row['owned']
            || $row['ambiguous'] || $row['filtered'] || $row['bad_lists'] || $row['segment_id'] === null
            || $this->lists !== [(int)$row['segment_id']] || (int)$row['count_total'] < 1) {
            return false;
        }
        $sending = $row['status'] === 'sending' && $row['task_status'] === null && $row['processed_at'] === null
            && $row['sent_at'] === null && (int)$row['count_to_process'] > 0;
        $sent = $row['status'] === 'sent' && $row['task_status'] === 'completed' && $row['processed_at']
            && $row['sent_at'] && !$row['in_progress'] && (string)$row['count_to_process'] === '0';
        if (!$sending && !$sent) {
            return false;
        }
        foreach ([$row['queue_meta'], $row['task_meta']] as $raw) {
            $meta = $raw === null ? [] : json_decode($raw, true);
            if (!is_array($meta) || array_diff(array_keys($meta), ['campaignId','templatedSendingDisabled'])) {
                return false;
            }
        }
        $subject = self::normalizedText((string)$this->mail->getSubject());
        $otherSubject = self::normalizedText((string)$row['subject']);
        $body = json_decode((string)$row['body'], true);
        $text = self::messageText($this->mail->getBody()['content']['blocks'] ?? null);
        $otherText = self::messageText($body['content']['blocks'] ?? null);
        if ($text === null || $otherText === null
            || str_contains($subject, $otherSubject) || str_contains($otherSubject, $subject)
            || str_contains($text, $otherText) || str_contains($otherText, $text)) {
            return false;
        }
        $members = $this->rows("SELECT COUNT(*) AS total, COUNT(DISTINCT s.email) AS addresses,
            SUM(EXISTS (SELECT 1 FROM {$this->prefix}newsletter_segment sel
                JOIN {$this->prefix}subscriber_segment m ON m.segment_id=sel.segment_id
                WHERE sel.newsletter_id=%d AND m.subscriber_id=ts.subscriber_id)) AS listed,
            SUM(ts.processed=1) AS finished, SUM(ts.processed=0) AS pending
            FROM {$this->prefix}scheduled_task_subscribers ts
            LEFT JOIN {$this->prefix}subscribers s ON s.id=ts.subscriber_id AND s.deleted_at IS NULL AND s.email<>''
            WHERE ts.task_id=%d", $row['id'], $row['task_id']);
        return count($members) === 1 && $members[0]['total'] === $row['count_total']
            && $members[0]['addresses'] === $row['count_total'] && $members[0]['listed'] === $row['count_total']
            && $members[0]['finished'] === $row['count_processed'] && $members[0]['pending'] === $row['count_to_process'];
    }

    public function guardOtherSends(string $day, int $ownCopy = 0, int $masterId = 0): void
    {
        $lists = implode(',', $this->lists);
        $conflicts = $this->rows("SELECT n.id, n.status, n.subject, n.body, n.parent_id, n.deleted_at, n.sent_at, ns.segment_id,
            t.id AS task_id, t.type AS task_type, t.status AS task_status, t.deleted_at AS task_deleted,
            t.in_progress, t.processed_at, t.meta AS task_meta, q.meta AS queue_meta, q.count_total, q.count_processed, q.count_to_process,
            EXISTS (SELECT 1 FROM {$this->prefix}newsletter_segment sel
                LEFT JOIN {$this->prefix}segments s ON s.id=sel.segment_id AND s.type='default' AND s.deleted_at IS NULL
                WHERE sel.newsletter_id=n.id AND s.id IS NULL) AS bad_lists,
            EXISTS (SELECT 1 FROM {$this->prefix}newsletter_option o
                LEFT JOIN {$this->prefix}newsletter_option_fields f ON f.id=o.option_field_id
                WHERE o.newsletter_id=n.id AND (f.id IS NULL OR f.name='filterSegmentId' AND COALESCE(o.value,'') NOT IN ('','0'))) AS filtered,
            EXISTS (SELECT 1 FROM {$this->prefix}sending_queues alt WHERE alt.id<>q.id AND alt.deleted_at IS NULL
                AND (alt.newsletter_id=n.id OR alt.task_id=t.id)) AS ambiguous,
            EXISTS (SELECT 1 FROM {$this->db->prefix}starclock_runs x WHERE x.adapter='mailpoet' AND x.external_id=n.id) AS owned
            FROM {$this->prefix}newsletters n
            LEFT JOIN {$this->prefix}newsletter_segment ns ON ns.newsletter_id=n.id
            LEFT JOIN {$this->prefix}sending_queues q ON q.newsletter_id=n.id AND q.deleted_at IS NULL
            LEFT JOIN {$this->prefix}scheduled_tasks t ON t.id=q.task_id
            WHERE (ns.segment_id IN ($lists) OR ns.newsletter_id IS NULL OR n.id=%d OR n.parent_id=%d)
            AND n.type='standard' AND n.id<>%d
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
                AND NOT EXISTS (SELECT 1 FROM {$this->db->prefix}starclock_attempts a WHERE a.run_id=r.id AND a.state='reserved'))",
            $masterId, $masterId, $ownCopy, $day, $day, $day, $day, QueueAdapter::POLICY);
        foreach ($conflicts as $conflict) {
            if (!$this->independentCampaign($conflict, $masterId)) {
                throw new RuntimeException('Für eine gewählte Liste gibt es einen weiteren Versand. Bitte MailPoet prüfen.');
            }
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
