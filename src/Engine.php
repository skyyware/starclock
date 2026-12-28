<?php
declare(strict_types=1);

namespace Starclock;

use DateTimeImmutable;
use MailPoet\Mailer\MailerLog;
use MailPoet\Mailer\SendingLimitReachedException;
use RuntimeException;
use Throwable;

final class Engine
{
    public function __construct(public readonly Store $store, private array $adapters, private string $site, private bool $canActivate = true, private bool $nativeAllowed = true)
    {
    }

    public function adapter(string $key): Source
    {
        $adapter = $this->adapters[$key] ?? null;
        if (!$adapter instanceof Source) {
            throw new RuntimeException('Die Erweiterung für diesen Zeitplan ist nicht verfügbar.');
        }
        return $adapter;
    }

    public function adapters(): array
    {
        return $this->adapters;
    }

    public function activationProblem(array $plan): ?string
    {
        if (!$this->allows($plan)) {
            return 'Die Aktivierung ist in dieser Umgebung gesperrt.';
        }
        try {
            $source = $this->adapter($plan['adapter']);
            $source->available();
            if ($source instanceof MailPoetAdapter && !empty($plan['approved']) && (!$source instanceof Adapter || $source instanceof QueueAdapter)) {
                $this->validateApproved($plan);
            }
        } catch (Throwable $error) {
            return $error->getMessage();
        }
        return null;
    }

    private function allows(array $plan): bool
    {
        return $this->canActivate && $plan['site'] === $this->site
            && ($this->nativeAllowed || !(($this->adapters[$plan['adapter']] ?? null) instanceof QueueAdapter));
    }

    public function save(array $input, int $id, int $revision): array
    {
        return $this->store->locked('plans', function () use ($input, $id, $revision): array {
            $schedule = Schedule::validate($input);
            $title = sanitize_text_field($input['title'] ?? '');
            $template = filter_var($input['template_id'] ?? null, FILTER_VALIDATE_INT);
            $key = sanitize_key($input['adapter'] ?? '');
            $this->adapter($key);
            if (!$title || strlen($title) > 160 || !$template || $template < 1) {
                throw new RuntimeException('Bitte einen Namen und eine Vorlage wählen.');
            }
            if ($id) {
                $old = $this->store->plan($id);
                $this->assertRevision($old, $revision);
                $this->assertEditable($old);
                $old['status'] = 'paused';
                $old['approved'] = null;
                $old = $this->store->save($old, $revision);
                $revision = $old['revision'];
                $this->stopPending($old);
            }
            return $this->store->save($schedule + ['id' => $id, 'title' => $title, 'adapter' => $key,
                'template_id' => $template, 'status' => 'paused', 'approved' => null, 'site' => $this->site,
                'not_before' => 0, 'notice' => 'Gespeichert. Bitte die Vorlage prüfen.'], $revision);
        });
    }

    private function assertRevision(array $plan, int $revision): void
    {
        if ($plan['revision'] !== $revision) {
            throw new RuntimeException('Der Zeitplan wurde zwischenzeitlich geändert. Bitte neu laden.');
        }
    }

    private function assertEditable(array $plan): void
    {
        if (in_array($plan['status'], ['archived', 'deleted'], true)) {
            throw new RuntimeException('Archivierte Zeitpläne zuerst wiederherstellen. Gelöschte Zeitpläne bleiben gelöscht.');
        }
    }

    public function action(int $id, int $revision, string $action, DateTimeImmutable $now): array
    {
        return $this->store->locked('plans', function () use ($id, $revision, $action, $now): array {
            $plan = $this->store->plan($id);
            $this->assertRevision($plan, $revision);
            if ($plan['status'] === 'deleted') {
                throw new RuntimeException('Dieser Zeitplan ist gelöscht. Nur seine Nachweise bleiben erhalten.');
            }
            if ($action === 'restore') {
                if ($plan['status'] !== 'archived') {
                    throw new RuntimeException('Nur archivierte Zeitpläne können wiederhergestellt werden.');
                }
                $plan['status'] = 'paused';
                $plan['approved'] = null;
                $plan['not_before'] = 0;
                unset($plan['archived_at']);
                $plan['notice'] = 'Pausiert wiederhergestellt. Vor einem Versand erneut prüfen und aktivieren.';
                return $this->store->save($plan, $revision);
            }
            if ($action === 'archive' || $action === 'delete') {
                if ($action === 'delete' && !in_array($plan['status'], ['paused', 'archived'], true)) {
                    throw new RuntimeException('Den Zeitplan vor dem Löschen pausieren oder archivieren.');
                }
                if ($action === 'archive') {
                    $this->assertEditable($plan);
                    $plan['status'] = 'paused';
                    $plan['approved'] = null;
                    $plan['notice'] = 'Gestoppt. Archivierung noch nicht abgeschlossen; offene Läufe prüfen und erneut versuchen.';
                    $plan = $this->store->save($plan, $revision);
                }
                $this->stopPending($plan);
                if ($this->store->pending($id)) {
                    throw new RuntimeException('Offene Übergaben prüfen und mit „Unterbrochene Läufe schließen“ abschließen.');
                }
                if ($action === 'delete') {
                    return $this->store->save(['id' => $id, 'status' => 'deleted', 'title' => $plan['title'],
                        'adapter' => $plan['adapter'], 'site' => $plan['site'], 'deleted_at' => $now->getTimestamp()], $plan['revision']);
                }
                $plan['status'] = 'archived';
                $plan['archived_at'] = $now->getTimestamp();
                $plan['notice'] = 'Archiviert. Es werden keine weiteren Läufe gestartet.';
                return $this->store->save($plan, $plan['revision']);
            }
            $this->assertEditable($plan);
            if ($action === 'resolve') {
                $plan['status'] = 'paused';
                $plan['approved'] = null;
                $plan['notice'] = 'Unterbrochene Läufe geschlossen. Diese Termine werden nicht erneut übergeben.';
                $plan = $this->store->save($plan, $plan['revision']);
                $this->stopPending($plan);
                foreach ($this->store->pending($id) as $run) {
                    $this->store->closeAttempts($run['id']);
                    $run['state'] = 'closed';
                    $this->store->writeRun($run);
                }
                return $plan;
            }
            if ($action === 'pause' || $action === 'review') {
                $plan['status'] = 'paused';
                $plan['approved'] = null;
                $plan['notice'] = 'Pausiert. Bereits versandte E-Mails bleiben versandt.';
                $plan = $this->store->save($plan, $plan['revision']);
                $this->stopPending($plan);
                if ($action === 'review') {
                    $plan['approved'] = $this->adapter($plan['adapter'])->inspect($plan['template_id']);
                    $this->preflight($plan);
                    $plan['status'] = 'ready';
                    $plan['notice'] = 'Vorlage geprüft. Der Versand ist noch nicht aktiviert.';
                    $plan = $this->store->save($plan, $plan['revision']);
                }
                return $plan;
            }
            if ($action === 'enable') {
                if (!$this->allows($plan) || $plan['status'] !== 'ready') {
                    throw new RuntimeException('Aktivierung gesperrt. Umgebung und geprüften Zeitplan kontrollieren.');
                }
                $this->validateApproved($plan);
                if ($this->store->pending($id)) {
                    throw new RuntimeException('Vor der Aktivierung offene Läufe prüfen und schließen.');
                }
                $this->preflight($plan);
                foreach ($this->store->plans() as $other) {
                    if ($other['id'] !== $id && $other['status'] === 'active' && $other['adapter'] === $plan['adapter'] && $other['template_id'] === $plan['template_id']) {
                        throw new RuntimeException('Diese Vorlage wird bereits durch einen aktiven Zeitplan verwendet.');
                    }
                }
                $plan['status'] = 'active';
                $plan['not_before'] = $now->getTimestamp() + 1;
                $plan['notice'] = 'Aktiv. Start zum nächsten Termin; keine Nachholung vergangener Termine.';
            } elseif ($action === 'skip') {
                if ($plan['status'] !== 'active') {
                    throw new RuntimeException('Nur aktive Zeitpläne haben einen auslassbaren nächsten Lauf.');
                }
                $next = $this->next($plan, $now);
                if (!$next || !$this->store->claim($id, $next->format('Y-m-d'), ['adapter' => $plan['adapter'], 'created_at' => $now->getTimestamp()], 'skipped')) {
                    throw new RuntimeException('Der nächste Lauf ist bereits reserviert. Bitte den Status neu laden.');
                }
                $plan['notice'] = 'Der nächste Lauf wird ausgelassen.';
            } else {
                throw new RuntimeException('Unbekannte Aktion.');
            }
            return $this->store->save($plan, $plan['revision']);
        });
    }

    private function preflight(array $plan): void
    {
        $source = $this->adapter($plan['adapter']);
        if ($source instanceof QueueAdapter) {
            $source->confirmed($plan['template_id']);
        } elseif ($source instanceof MailPoetAdapter && !$source instanceof Adapter) {
            $source->preflight($plan['template_id'], $plan['approved']);
        }
    }

    private function validateApproved(array $plan): void
    {
        $current = $this->adapter($plan['adapter'])->inspect($plan['template_id']);
        if (($current['delivery'] ?? null) !== ($plan['approved']['delivery'] ?? null)) {
            throw new RuntimeException('Der Versandweg hat sich geändert. Bitte Vorlage und Versandweg neu prüfen und freigeben.');
        }
        if (empty($plan['approved']['fingerprint']) || !hash_equals($plan['approved']['fingerprint'], $current['fingerprint'])) {
            throw new RuntimeException('Vorlage, Empfänger oder Absender wurden geändert. Bitte den Plan erneut prüfen und aktivieren.');
        }
    }

    private function executionKey(array $plan): string
    {
        return hash('sha256', json_encode([Schedule::validate($plan), $plan['adapter'], $plan['template_id'],
            $plan['approved']['fingerprint'], $plan['not_before'], $plan['site']], JSON_THROW_ON_ERROR));
    }

    public function next(array $plan, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $skip = array_column($this->store->history($plan['id'], 100), 'occurrence');
        for ($i = 0; $i < 52; $i++) {
            $next = Schedule::next($plan, $now);
            if (!$next || !in_array($next->format('Y-m-d'), $skip, true)) {
                return $next;
            }
            $now = $next;
        }
        return null;
    }

    public function tick(DateTimeImmutable $now): array
    {
        return $this->store->locked('plans', function () use ($now): array {
            $outcomes = [];
            foreach ($this->store->plans() as $plan) {
                if ($plan['status'] !== 'active') {
                    continue;
                }
                try {
                    if (!$this->allows($plan)) {
                        throw new RuntimeException('Die Website oder Umgebung wurde geändert. Den Zeitplan am Ziel erneut prüfen.');
                    }
                    $this->validateApproved($plan);
                    $this->reconcile($plan, $now);
                    $due = Schedule::due($plan, $now);
                    if (!$due) {
                        continue;
                    }
                    $adapter = $this->adapter($plan['adapter']);
                    $direct = $adapter instanceof MailPoetAdapter && !$adapter instanceof Adapter;
                    $pending = $direct ? $this->store->pending($plan['id']) : [];
                    $run = $pending[0] ?? $this->store->claim($plan['id'], $due->format('Y-m-d'), [
                        'template_id' => $plan['template_id'], 'content_hash' => $plan['approved']['content_hash'] ?? null,
                        'adapter' => $plan['adapter'], 'created_at' => $now->getTimestamp(), 'revision' => $plan['revision'],
                        'execution_key' => $this->executionKey($plan),
                        'fingerprint' => $plan['approved']['fingerprint'], 'expires_at' => Schedule::expires($plan, $due)->getTimestamp(),
                    ]);
                    if (!$run) {
                        continue;
                    }
                    if ($direct) {
                        if (count($pending) > 1 || !in_array($run['state'], ['claimed', 'delivering'], true)
                            || $run['occurrence'] !== $due->format('Y-m-d')
                            || !hash_equals($run['execution_key'], $this->executionKey($plan))) {
                            throw new RuntimeException('Ein offener Lauf muss vor dem Versand geprüft werden.');
                        }
                        $outcomes[] = (new DirectDelivery($this->store, $adapter))->process($plan, $run, $now);
                    } else {
                        $outcomes[] = $this->handoff($plan, $run);
                    }
                } catch (Throwable $error) {
                    $plan = $this->store->plan($plan['id']);
                    $plan['status'] = 'needs_review';
                    $plan['notice'] = $error->getMessage();
                    $this->store->save($plan, $plan['revision']);
                    try {
                        $this->stopPending($plan);
                    } catch (Throwable $stopError) {
                        $outcomes[] = ['state' => 'needs_review', 'plan_id' => $plan['id'], 'message' => $stopError->getMessage()];
                    }
                    $outcomes[] = ['state' => 'needs_review', 'plan_id' => $plan['id'], 'message' => $error->getMessage()];
                }
            }
            return $outcomes;
        });
    }

    private function handoff(array $plan, array $run): array
    {
        try {
            $adapter = $this->adapter($plan['adapter']);
            if ($adapter instanceof QueueAdapter) {
                $this->store->assertExclusive($plan, $run);
                $this->store->guardHandoffs($plan, $run);
                $adapter->audienceFor($plan['template_id'])->guardOtherSends($run['occurrence'], 0, $plan['template_id']);
                $run['members'] = $adapter->confirmed($plan['template_id']);
                $run['policy'] = QueueAdapter::POLICY;
            }
            $run['external_id'] = $adapter->duplicate($plan['template_id']);
            $run['state'] = 'handing_over';
            $run = $this->store->writeRun($run);
            $this->validateApproved($plan);
            if (!hash_equals($run['fingerprint'], $adapter->inspect($run['external_id'])['fingerprint'])) {
                throw new RuntimeException('Die Wochenkopie stimmt nicht mit der geprüften Vorlage überein.');
            }
            $run['receipt'] = $adapter->enqueue($run['external_id']);
            if ($adapter instanceof QueueAdapter) {
                return $this->store->run($run['id']);
            }
            $run['state'] = 'queued';
            return $this->store->writeRun($run);
        } catch (Throwable $error) {
            $run['state'] = 'needs_review';
            $run['message'] = $error->getMessage();
            $this->store->writeRun($run);
            throw $error;
        }
    }

    public function permits(string $adapter, int $externalId, DateTimeImmutable $now): bool
    {
        $run = $this->store->forExternal($adapter, $externalId);
        if (!$run) {
            return true;
        }
        if ($adapter === 'mailpoet' && !$this->adapter($adapter) instanceof Adapter) {
            return false;
        }
        $plan = $this->store->plan($run['plan_id']);
        if (!$this->allows($plan) || $plan['status'] !== 'active'
            || !in_array($run['state'], ['handing_over', 'queued'], true)
            || $now->getTimestamp() >= ($run['expires_at'] ?? 0)
            || !hash_equals($run['execution_key'], $this->executionKey($plan))) {
            return false;
        }
        $this->validateApproved($plan);
        $source = $this->adapter($adapter);
        if ($source instanceof QueueAdapter && (($run['policy'] ?? '') !== QueueAdapter::POLICY
            || $run['state'] !== 'queued' || Schedule::due($plan, $now)?->format('Y-m-d') !== $run['occurrence']
            || !$source->taskMatches($externalId, (string)($run['receipt'] ?? '')))) {
            return false;
        }
        return hash_equals($run['fingerprint'], $source->inspect($externalId, false)['fingerprint']);
    }

    public function queueRecipients(array $subscribers, int $copyId, \MailPoet\Entities\ScheduledTaskEntity $task, DateTimeImmutable $now): array
    {
        if (!$this->store->forExternal('mailpoet', $copyId)) {
            return $subscribers;
        }
        return $this->store->locked('plans', function () use ($subscribers, $copyId, $task, $now): array {
            $run = $this->store->forExternal('mailpoet', $copyId);
            if (!$run) {
                throw new RuntimeException('Die native Versandreservierung fehlt.');
            }
            $plan = $this->store->plan($run['plan_id']);
            if ($plan['status'] === 'needs_review' || $run['state'] === 'needs_review') {
                throw new RuntimeException('Dieser Lauf ist bis zur manuellen Prüfung gesperrt.');
            }
            if ($plan['status'] !== 'active' || in_array($run['state'], ['paused','completed','cancelled','expired','closed'], true)) {
                return [];
            }
            if (MailerLog::isSendingLimitReached()) {
                $message = __('Sending frequency limit has been reached.', 'mailpoet');
                throw class_exists(SendingLimitReachedException::class)
                    ? new SendingLimitReachedException($message) : new RuntimeException($message);
            }
            try {
                $source = $this->adapter('mailpoet');
                if (!$source instanceof QueueAdapter || !$this->permits('mailpoet', $copyId, $now)
                    || !$source->taskMatches($copyId, $run['receipt'], $task)) {
                    throw new RuntimeException('Diese MailPoet-Queue hat keine aktuelle Freigabe.');
                }
                $this->store->assertExclusive($plan, $run);
                $audience = $source->audienceFor($copyId);
                if (count($subscribers) > 1) {
                    throw new RuntimeException('Die native Queue hat keinen Einzelaufruf bestätigt.');
                }
                $this->store->guardHandoffs($plan, $run);
                $audience->guardOtherSends($run['occurrence'], $copyId, $plan['template_id']);
                $allowed = [];
                foreach ($subscribers as $subscriber) {
                    if (!$subscriber instanceof \MailPoet\Entities\SubscriberEntity) {
                        throw new RuntimeException('MailPoet übergibt keinen eindeutigen Kontakt.');
                    }
                    $id = (int)$subscriber->getId();
                    $identity = $run['members'][$id] ?? null;
                    if (!$identity || !$audience->eligible($id, $identity)) {
                        continue;
                    }
                    if (isset($allowed[$id]) || !hash_equals($identity, Audience::identity($subscriber->getEmail()))) {
                        throw new RuntimeException('Die Empfängerkennung hat sich vor dem Versand geändert.');
                    }
                    $receipt = hash('sha256', implode('|', [$plan['template_id'], $run['occurrence'], $identity]));
                    $this->store->reserve($plan, $run, $receipt, $now->getTimestamp());
                    $allowed[$id] = $subscriber;
                }
                return array_values($allowed);
            } catch (Throwable $error) {
                $this->store->assertExclusive($plan, $run);
                $run['state'] = $plan['status'] = 'needs_review';
                $run['message'] = $plan['notice'] = 'Die native Übergabe ist nicht eindeutig. Keine automatische Wiederholung.';
                $this->store->writeRun($run);
                $this->store->save($plan, $plan['revision']);
                throw new RuntimeException($plan['notice'], 0, $error);
            }
        });
    }

    private function reconcile(array $plan, DateTimeImmutable $now): void
    {
        foreach ($this->store->pending($plan['id']) as $run) {
            if ($run['state'] === 'delivering' && ($now->getTimestamp() >= $run['expires_at']
                || !hash_equals($run['execution_key'], $this->executionKey($plan)))) {
                throw new RuntimeException('Der offene Versand passt nicht mehr zum Zeitfenster oder zur Freigabe.');
            }
            if (in_array($run['state'], ['claimed', 'handing_over', 'needs_review'], true)) {
                throw new RuntimeException('Ein vorheriger Lauf wurde unterbrochen. Vor einem neuen Versand die letzte Übergabe prüfen.');
            }
            if ($run['external_id']) {
                $state = $this->adapter($plan['adapter'])->deliveryState($run['external_id']);
                if (in_array($state, ['completed', 'paused', 'cancelled'], true)) {
                    if (($run['policy'] ?? '') === QueueAdapter::POLICY) {
                        $this->store->closeAttempts($run['id']);
                    }
                    $run['state'] = $state;
                    $this->store->writeRun($run);
                } elseif ($now->getTimestamp() >= $run['expires_at']) {
                    $this->adapter($plan['adapter'])->pause($run['external_id']);
                    $this->store->closeAttempts($run['id']);
                    $run['state'] = 'expired';
                    $this->store->writeRun($run);
                }
            }
        }
    }

    public function stopPending(array $plan): void
    {
        foreach ($this->store->pending($plan['id']) as $run) {
            if ($run['external_id']) {
                $this->adapter($plan['adapter'])->pause($run['external_id']);
                if (($run['policy'] ?? '') === QueueAdapter::POLICY && $run['state'] === 'queued') {
                    $this->store->closeAttempts($run['id']);
                }
            }
            if (!in_array($run['state'], ['claimed', 'handing_over', 'needs_review'], true)) {
                $run['state'] = 'paused';
                $this->store->writeRun($run);
            }
        }
    }

    public function deactivate(): void
    {
        $this->store->locked('plans', function (): void {
            foreach ($this->store->plans() as $plan) {
                if (in_array($plan['status'], ['archived', 'deleted'], true)) {
                    continue;
                }
                $plan['status'] = 'paused';
                $plan['approved'] = null;
                $plan['notice'] = 'Starclock wurde deaktiviert. Vor dem nächsten Start erneut prüfen.';
                $plan = $this->store->save($plan, $plan['revision']);
                $this->stopPending($plan);
            }
        });
    }
}
