<?php
declare(strict_types=1);

namespace Starclock;

use MailPoet\API\JSON\SuccessResponse;
use MailPoet\API\JSON\v1\SendingQueue;
use MailPoet\Cron\Workers\SendingQueue\SendingQueue as Worker;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Mailer\MailerLog;
use MailPoet\Newsletter\NewsletterSaveController;
use MailPoet\Newsletter\NewsletterValidator;
use MailPoet\Newsletter\Sending\SendingQueuesRepository;
use MailPoet\Settings\SettingsController;
use MailPoetVendor\Doctrine\ORM\EntityManager;
use RuntimeException;

final class QueueAdapter extends MailPoetAdapter implements Adapter
{
    public const POLICY = 'mailpoet-queue-confirmed-v1';

    public static function workerBatchSize(mixed $size): mixed
    {
        $trace = debug_backtrace(0, 16);
        foreach ($trace as $i => $frame) {
            if (($frame['class'] ?? null) !== Worker::class || $frame['function'] !== 'getBatchSize') {
                continue;
            }
            $caller = $trace[$i + 1] ?? [];
            $task = $caller['args'][0] ?? null;
            if (($caller['class'] ?? null) === Worker::class && ($caller['function'] ?? null) === 'processSending'
                && $task instanceof ScheduledTaskEntity) {
                $copy = $task->getSendingQueue()?->getNewsletter()?->getId();
                if ($copy && (new Store($GLOBALS['wpdb']))->forExternal('mailpoet', (int)$copy)) {
                    return 1;
                }
            }
            break;
        }
        return $size;
    }

    public function available(): void
    {
        parent::available();
        foreach ([
            MailerLog::class => ['isSendingLimitReached'],
            SendingQueue::class => ['add', 'pause'], NewsletterSaveController::class => ['duplicate', 'save'],
            NewsletterValidator::class => ['validate'], SendingQueuesRepository::class => ['updateCounts'],
            EntityManager::class => ['getConnection'], Worker::class => ['processSending', 'processQueue'],
        ] as $class => $methods) {
            foreach ($methods as $method) {
                if (!method_exists($class, $method)) {
                    throw new RuntimeException('Die native MailPoet-Queue kann nicht sicher geprüft werden.');
                }
            }
        }
        static $checked = false;
        if (!$checked) {
            $method = new \ReflectionMethod(Worker::class, 'processSending');
            $file = $method->getFileName();
            $lines = $file && is_readable($file) ? file($file) : false;
            $body = $lines ? implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1)) : '';
            $code = '';
            foreach (token_get_all('<?php ' . $body) as $token) {
                if (!is_array($token)) {
                    $code .= $token;
                } elseif (!in_array($token[0], [T_OPEN_TAG, T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
                    $code .= $token[1];
                }
            }
            $hook = strpos($code, "\$filteredSubscribers=\$this->wp->applyFilters('mailpoet_sending_queue_subscribers_to_process',\$foundSubscribers,\$newsletter,\$task)");
            $limit = strpos($code, '$foundSubscribers=array_values($foundSubscribers);', $hook ?: 0);
            $send = strpos($code, '$this->processQueue($task,$newsletter,$foundSubscribers,', $limit ?: 0);
            if ($hook === false || $limit === false || $send === false
                || !str_contains($code, 'newBatchIterator($task->getId(),$this->getBatchSize())')) {
                throw new RuntimeException('MailPoets Empfängerprüfung vor dem Versand wurde nicht erkannt.');
            }
            $checked = true;
        }
    }

    public function inspect(int $templateId, bool $requireDraft = true): array
    {
        $mail = $this->mail($templateId);
        $data = $this->metadata($mail, $requireDraft);
        if (count($data['lists']) !== 1 || ($requireDraft && ($mail->getSentAt() || $mail->getOptionValue('isScheduled') || !$mail->getQueues()->isEmpty()))) {
            throw new RuntimeException('Nur eine unversandte Vorlage mit genau einer festen Liste ist zulässig.');
        }
        (new Audience($mail))->verifyLists();
        $config = $this->service(SettingsController::class)->get('mta');
        if (!is_array($config) || empty($config['method'])) {
            throw new RuntimeException('In MailPoet ist kein Versandweg eingerichtet.');
        }
        $data['content_hash'] = $data['fingerprint'];
        $data['delivery'] = self::POLICY . ':' . hash('sha256', wp_json_encode(array_intersect_key($config,
            array_flip(['method', 'host', 'port', 'encryption', 'authentication', 'region'])), JSON_THROW_ON_ERROR));
        $data['fingerprint'] = hash('sha256', $data['delivery'] . '|' . $data['content_hash']);
        return $data;
    }

    public function confirmed(int $id): array
    {
        $mail = $this->mail($id);
        if ($this->service(NewsletterValidator::class)->validate($mail)) {
            throw new RuntimeException('MailPoet hat die Vorlage nicht für seine Queue bestätigt.');
        }
        return (new Audience($mail))->snapshot();
    }

    public function audienceFor(int $id): Audience
    {
        return new Audience($this->mail($id));
    }

    public function duplicate(int $templateId): int
    {
        $this->inspect($templateId);
        $save = $this->service(NewsletterSaveController::class);
        $master = $this->mail($templateId);
        $copy = $save->duplicate($master);
        $id = (int)$copy->getId();
        if ($id < 1 || $id === $templateId || $copy->getStatus() !== 'draft' || !$copy->getQueues()->isEmpty()) {
            throw new RuntimeException('MailPoet hat keine neue unversandte Kopie bestätigt.');
        }
        $save->save(['id' => $id, 'subject' => $master->getSubject()]);
        if ($this->mail($id)->getOptionValue('isScheduled')) {
            throw new RuntimeException('Die Wochenkopie hat einen eigenen MailPoet-Termin.');
        }
        return $id;
    }

    private function taskMembers(int $task): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT subscriber_id,processed FROM {$wpdb->prefix}mailpoet_scheduled_task_subscribers WHERE task_id=%d ORDER BY subscriber_id", $task), ARRAY_A);
        if (!is_array($rows) || !$rows || $wpdb->last_error !== '') {
            throw new RuntimeException('Die native Empfängerliste ist nicht lesbar.');
        }
        $ids = [];
        foreach ($rows as $row) {
            $id = (int)$row['subscriber_id'];
            if ($id < 1 || (string)$row['processed'] !== '0' || isset($ids[$id])) {
                throw new RuntimeException('Die native Queue ist nicht neu und eindeutig.');
            }
            $ids[$id] = true;
        }
        return $ids;
    }

    public function enqueue(int $copyId): string
    {
        global $wpdb;
        $store = new Store($wpdb);
        $run = $store->forExternal($this->id(), $copyId);
        if (!$run || $run['state'] !== 'handing_over' || ($run['policy'] ?? '') !== self::POLICY
            || !$run['members'] || $run['template_id'] === $copyId) {
            throw new RuntimeException('Der Kopie fehlt eine eindeutige Starclock-Reservierung.');
        }
        $plan = $store->plan($run['plan_id']);
        $store->assertExclusive($plan, $run);
        $connection = $this->service(EntityManager::class)->getConnection();
        $owner = $store->lockedConnection();
        if ($connection->isTransactionActive() || (string)$connection->fetchOne('SELECT CONNECTION_ID()') !== $owner) {
            throw new RuntimeException('MailPoet verwendet keine freie gemeinsame Datenbankverbindung.');
        }
        $tables = array_map(fn($name) => $wpdb->prefix . $name, ['starclock_runs', 'starclock_attempts', 'mailpoet_newsletters',
            'mailpoet_scheduled_tasks', 'mailpoet_sending_queues', 'mailpoet_scheduled_task_subscribers']);
        $placeholders = implode(',', array_fill(0, count($tables), '%s'));
        $safe = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND engine='InnoDB' AND table_name IN ($placeholders)", ...$tables));
        if ((string)$safe !== (string)count($tables) || $wpdb->last_error !== '') {
            throw new RuntimeException('Die Queue benötigt Transaktionen für alle beteiligten Tabellen.');
        }
        $receipt = $connection->transactional(function () use ($copyId, $store, $owner, $run, $wpdb): string {
            $response = $this->service(SendingQueue::class)->add(['newsletter_id' => $copyId]);
            $copy = $this->mail($copyId);
            $queue = $copy->getLatestQueue();
            $task = $queue?->getTask();
            if (!$response instanceof SuccessResponse || !$task || $copy->getQueues()->count() !== 1
                || $task->getInProgress() || $task->getStatus() !== null || $store->lockedConnection() !== $owner) {
                throw new RuntimeException('MailPoet bestätigt keine eindeutige neue Queue. Keine Wiederholung.');
            }
            $id = (int)$task->getId();
            $ids = $this->taskMembers($id);
            $confirmed = $this->audienceFor($copyId)->snapshot();
            $allowed = array_intersect_assoc($run['members'], $confirmed);
            if (!$allowed || array_diff_key($allowed, $ids)) {
                throw new RuntimeException('Bestätigte Empfänger und native Queue stimmen nicht überein.');
            }
            $discard = array_keys(array_diff_key($ids, $allowed));
            if ($discard) {
                $remove = implode(',', array_map('intval', $discard));
                if ($wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}mailpoet_scheduled_task_subscribers WHERE task_id=%d AND processed=0 AND subscriber_id IN ($remove)", $id)) !== count($discard)) {
                    throw new RuntimeException('Nicht bestätigte Kontakte konnten nicht sicher ausgeschlossen werden.');
                }
                $this->service(SendingQueuesRepository::class)->updateCounts($queue);
            }
            if (array_keys($this->taskMembers($id)) !== array_keys($allowed) || $store->lockedConnection() !== $owner) {
                throw new RuntimeException('Die gespeicherten Empfänger der Kopie haben sich geändert.');
            }
            $run['members'] = $allowed;
            $run['state'] = 'queued';
            $run['receipt'] = (string)$id;
            if ($store->writeRun($run) !== $run || $store->lockedConnection() !== $owner) {
                throw new RuntimeException('Die Queue-Reservierung konnte nicht bestätigt werden.');
            }
            return (string)$id;
        });
        $saved = $store->run($run['id']);
        $store->assertExclusive($plan, $saved);
        if ($saved['state'] !== 'queued' || $saved['receipt'] !== $receipt) {
            throw new RuntimeException('Der gespeicherte MailPoet-Beleg ist unklar.');
        }
        return $receipt;
    }

    public function taskMatches(int $copy, string $receipt, ?ScheduledTaskEntity $workerTask = null): bool
    {
        $mail = $this->mail($copy);
        $task = $mail->getLatestQueue()?->getTask();
        if (!$task || $mail->getQueues()->count() !== 1 || (string)$task->getId() !== $receipt
            || ($workerTask && (string)$workerTask->getId() !== $receipt)) {
            return false;
        }
        $this->service(\MailPoet\Newsletter\Sending\ScheduledTasksRepository::class)->refresh($task);
        return !$mail->getSentAt() && $mail->getStatus() === 'sending' && in_array($task->getStatus(), [null, 'cli'], true);
    }
}
