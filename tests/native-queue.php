<?php
declare(strict_types=1);

require_once __DIR__ . '/isolation.php';
starclock_require_isolation();
require_once __DIR__ . '/../src/load.php';

use MailPoet\API\JSON\v1\SendingQueue;
use MailPoet\Cron\Workers\SendingQueue\SendingQueue as Worker;
use MailPoet\DI\ContainerWrapper;
use MailPoet\Entities\{SegmentEntity, SubscriberEntity, SubscriberSegmentEntity};
use MailPoet\Mailer\MailerLog;
use MailPoet\Newsletter\{NewsletterSaveController, NewslettersRepository};
use MailPoet\Settings\SettingsController;
use MailPoetVendor\Doctrine\ORM\EntityManager;
use PHPMailer\PHPMailer\PHPMailer;
use Starclock\{Engine, Plugin, QueueAdapter, Store};

global $wpdb;
$store = new Store($wpdb);
$store->install();
$engine = new Engine($store, Plugin::engine()->adapters(), WP_HOME, true);
$adapter = $engine->adapter('mailpoet');
$checks = [];
$check = static function (string $name, bool $result) use (&$checks): void {
    if (!$result) { throw new RuntimeException($name); }
    $checks[$name] = true;
};
$check('Production default uses the native queue', $adapter instanceof QueueAdapter);
$c = ContainerWrapper::getInstance();
$settings = $c->get(SettingsController::class);
$em = $c->get(EntityManager::class);
$save = $c->get(NewsletterSaveController::class);
$repo = $c->get(NewslettersRepository::class);
$prior = [];
foreach (['sender', 'reply_to', 'mta', 'mta_log', 'cron_trigger'] as $name) { $prior[$name] = $settings->get($name); }
$tag = 'test-starclock-' . bin2hex(random_bytes(6));
$captured = [];
$capture = static function (PHPMailer $mailer) use (&$captured, $tag): PHPMailer {
    $sink = new class($captured, $tag) extends PHPMailer {
        private array $seen;
        public function __construct(array &$seen, private string $prefix) { parent::__construct(true); $this->seen = &$seen; }
        public function postSend() {
            $to = $this->getToAddresses();
            if (count($to) !== 1 || $this->getCcAddresses() || $this->getBccAddresses()
                || !str_starts_with($to[0][0], $this->prefix . '-') || !str_ends_with($to[0][0], '@stage.dev')) {
                throw new RuntimeException('Unexpected synthetic envelope');
            }
            $this->seen[] = $to[0][0];
            if (count($this->seen) === 3) { usleep(3100000); }
            return true;
        }
    };
    foreach (get_object_vars($mailer) as $key => $value) { $sink->$key = $value; }
    return $sink;
};
$planId = 0;
$own = [];
$foreign = null;
$independent = null;
$batches = [];
$clock = new DateTimeImmutable('2029-01-01 18:30 Europe/Berlin');
$guard = static function ($batch, $mail, $task) use ($engine, &$clock, &$batches, &$foreign, &$independent) {
    $id = (int)$mail->getId();
    $batches[$id][] = count($batch);
    $result = $engine->queueRecipients($batch, $id, $task, $clock);
    if ($id === $foreign || $id === $independent) {
        if ($batch !== $result) { throw new RuntimeException('Changed foreign batch'); }
        if ($id === $foreign) { return []; }
    }
    return $result;
};
$sizeHooks = ['mailpoet_cron_worker_sending_queue_batch_size', 'mailpoet_cron_worker_sending_queue_templated_batch_size'];
$attempts = static fn($run) => (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$store->attempts} WHERE run_id=%d", $run['id']));
$nativeIds = static function ($task, bool $all = true) use ($wpdb): array {
    return array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT subscriber_id FROM {$wpdb->prefix}mailpoet_scheduled_task_subscribers WHERE task_id=%d"
        . ($all ? '' : ' AND processed=0') . ' ORDER BY subscriber_id', $task)));
};
$baselineStats = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mailpoet_statistics_newsletters");
try {
    $settings->set('sender', ['name' => 'Synthetic', 'address' => $tag . '-sender@stage.dev']);
    $settings->set('reply_to', ['name' => 'Synthetic', 'address' => $tag . '-reply@stage.dev']);
    $settings->set('mta', ['method'=>'SMTP','host'=>'relay.invalid','port'=>587,'authentication'=>1,'encryption'=>'tls',
        'login'=>'synthetic','password'=>'fixture-only','frequency'=>['interval'=>1,'emails'=>65]]);
    $settings->set('cron_trigger', ['method' => 'Action Scheduler']);
    MailerLog::resetMailerLog();
    add_filter('mailpoet_mailer_smtp_instance', $capture, PHP_INT_MAX);
    foreach ($sizeHooks as $name) { add_filter($name, [QueueAdapter::class, 'workerBatchSize'], PHP_INT_MAX); }
    add_filter('mailpoet_sending_queue_subscribers_to_process', $guard, PHP_INT_MAX, 3);
    $list = new SegmentEntity($tag, 'default', 'Synthetic');
    $em->persist($list);
    $subs = $links = [];
    $keys = array_merge(range(1, 67), ['missing','future','bounced','removed','outside','late-confirm','late-optout','foreign-only']);
    foreach ($keys as $key) {
        $s = new SubscriberEntity();
        $s->setEmail($tag . '-' . $key . '@stage.dev');
        $s->setStatus($key === 'bounced' ? 'bounced' : 'subscribed');
        $s->setLinkToken(bin2hex(random_bytes(16)));
        if ($key !== 'missing') { $s->setConfirmedAt(new DateTime($key === 'future' ? '+5 years' : '2020-01-01 UTC')); }
        $em->persist($s);
        $subs[$key] = $s;
        if (!in_array($key, ['outside','foreign-only'], true)) {
            $links[$key] = new SubscriberSegmentEntity($list, $s, $key === 'removed' ? 'unsubscribed' : 'subscribed');
            if ($key === 1) { $em->persist($links[$key]); }
        }
    }
    $em->flush();
    $blank = (new MailPoet\Config\PopulatorData\Templates\NewsletterBlank1Column(WP_HOME . '/assets'))->get();
    $body = json_decode($blank['body'], true, 512, JSON_THROW_ON_ERROR);
    $body['content']['blocks'] = [['type'=>'text','text'=>'<p>Synthetic weekly message</p><p>[link:subscription_unsubscribe]</p>',
        'styles'=>['block'=>['textAlign'=>'left']]]];
    $master = $save->save(['type'=>'standard','subject'=>'Synthetic native weekly','body'=>wp_json_encode($body),'sender_name'=>'Synthetic',
        'sender_address'=>$tag.'-sender@stage.dev','reply_to_name'=>'Synthetic','reply_to_address'=>$tag.'-reply@stage.dev','segments'=>[['id'=>$list->getId()]]]);
    $masterId = (int)$master->getId();
    $masterBefore = $adapter->inspect($masterId);
    $plan = $engine->save(['title'=>$tag,'adapter'=>'mailpoet','template_id'=>$masterId,'weekday'=>1,'time'=>'18:30',
        'timezone'=>'Europe/Berlin','start_date'=>'2028-12-01','window_minutes'=>60], 0, 0);
    $planId = $plan['id'];
    $check('No activation or catch-up on creation', $plan['status'] === 'paused' && $engine->tick($clock) === []);
    $plan = $engine->action($planId, $plan['revision'], 'review', $clock->modify('-1 minute'));
    $plan['approved']['delivery'] = 'older-direct-transport';
    $plan = $store->save($plan, $plan['revision']);
    $denied = false;
    try { $engine->action($planId, $plan['revision'], 'enable', $clock); } catch (RuntimeException) { $denied = true; }
    $check('Earlier transport approval is not reused', $denied && $store->history($planId) === []);
    foreach (['review','enable'] as $action) { $plan = $engine->action($planId, $plan['revision'], $action, $clock->modify('-1 minute')); }
    $otherLists = [$list];
    foreach (range(1, 4) as $number) {
        $otherLists[$number] = new SegmentEntity($tag . '-other-' . $number, 'default', 'Synthetic');
        $em->persist($otherLists[$number]);
    }
    $em->persist(new SubscriberSegmentEntity($otherLists[1], $subs[1], 'subscribed'));
    $em->persist(new SubscriberSegmentEntity($otherLists[2], $subs['foreign-only'], 'subscribed'));
    $em->persist(new SubscriberSegmentEntity($otherLists[3], $subs['foreign-only'], 'subscribed'));
    $em->flush();
    $otherBody = $body;
    $otherBody['content']['blocks'][0]['text'] = '<p>Independent annual gathering</p><p>[link:subscription_unsubscribe]</p>';
    $other = $save->save(['type'=>'standard','subject'=>'Annual gathering','body'=>wp_json_encode($otherBody),'sender_name'=>'Synthetic',
        'sender_address'=>$tag.'-sender@stage.dev','reply_to_name'=>'Synthetic','reply_to_address'=>$tag.'-reply@stage.dev',
        'segments'=>array_map(static fn($segment) => ['id'=>$segment->getId()], $otherLists)]);
    $independent = (int)$other->getId();
    $own[] = $independent;
    $c->get(SendingQueue::class)->add(['newsletter_id'=>$independent]);
    $otherQueue = $repo->findOneById($independent)->getLatestQueue();
    $otherTask = $otherQueue->getTask();
    $otherTask->setPriority(1);
    foreach ($links as $key=>$link) { if ($key !== 1) { $em->persist($link); } }
    $em->flush();
    $check('Five foreign lists share one member with the master', count($other->getSegmentIds()) === 5
        && $nativeIds($otherTask->getId()) === [(int)$subs[1]->getId(), (int)$subs['foreign-only']->getId()]);
    $audience = $adapter->audienceFor($masterId);
    $guarded = static function () use ($audience, $masterId, $clock): bool {
        try {
            $audience->guardOtherSends($clock->format('Y-m-d'), 0, $masterId);
            return false;
        } catch (RuntimeException $e) {
            if (!str_contains($e->getMessage(), 'weiteren Versand')) { throw $e; }
            return true;
        }
    };
    $check('Different active content on the same list permits a native handoff', !$guarded());
    $denied = false;
    try {
        $audience->guardOtherSends($clock->format('Y-m-d'), 0, $independent);
    } catch (RuntimeException $e) {
        $denied = str_contains($e->getMessage(), 'weiteren Versand');
    }
    $check('Identical master blocked', $denied);
    $otherTable = $wpdb->prefix . 'mailpoet_newsletters';
    $otherBefore = $wpdb->get_row($wpdb->prepare("SELECT subject, body, status, sent_at FROM $otherTable WHERE id=%d", $independent), ARRAY_A);
    $variant = $body;
    $variant['content']['blocks'][0]['text'] = '<p><b>Synthetic</b> weekly MESSAGE!</p><p>[link:subscription_unsubscribe]</p>';
    $restyled = $variant;
    $restyled['content']['blocks'] = [
        ['type'=>'header','text'=>'Browser link'],
        ['type'=>'container','blocks'=>$variant['content']['blocks']],
        ['type'=>'footer','text'=>'Other subscription settings'],
    ];
    $metadataOnly = $body;
    $metadataOnly['content']['blocks'] = [['type'=>'image','styles'=>['text'=>'A different value']]];
    $unknown = $otherBody;
    $unknown['content']['blocks'][] = ['type'=>'container','blocks'=>[['type'=>'unknown']]];
    foreach ([
        'Retitled copy' => ['body'=>wp_json_encode($body)],
        'Reformatted copy' => ['body'=>wp_json_encode($variant)],
        'Matching subject' => ['subject'=>$master->getSubject()],
        'Missing content' => ['body'=>null],
        'Unrecognized content' => ['body'=>'{}'],
        'Altered header and footer' => ['body'=>wp_json_encode($restyled)],
        'Metadata without message' => ['body'=>wp_json_encode($metadataOnly)],
        'Unknown nested content' => ['body'=>wp_json_encode($unknown)],
        'Another child of the master' => ['parent_id'=>$masterId],
    ] as $name => $change) {
        try {
            $check($name . ' staged', $wpdb->update($otherTable, $change, ['id'=>$independent]) === 1);
            $check($name . ' blocked', $guarded());
        } finally {
            $wpdb->update($otherTable, $otherBefore + ['parent_id'=>null], ['id'=>$independent]);
        }
    }
    $taskTable = $wpdb->prefix . 'mailpoet_scheduled_tasks';
    $queueTable = $wpdb->prefix . 'mailpoet_sending_queues';
    $foreignState = static fn() => [
        $wpdb->get_row($wpdb->prepare("SELECT * FROM $otherTable WHERE id=%d", $independent), ARRAY_A),
        $wpdb->get_row($wpdb->prepare("SELECT * FROM $taskTable WHERE id=%d", $otherTask->getId()), ARRAY_A),
        $wpdb->get_row($wpdb->prepare("SELECT * FROM $queueTable WHERE id=%d", $otherQueue->getId()), ARRAY_A),
        $nativeIds($otherTask->getId(), false),
    ];
    $activeState = $foreignState();
    $otherId = $otherTask->getId();
    $segmentTable = $wpdb->prefix . 'mailpoet_newsletter_segment';
    $selection = $wpdb->get_results($wpdb->prepare("SELECT * FROM $segmentTable WHERE newsletter_id=%d", $independent), ARRAY_A);
    $membersTable = $wpdb->prefix . 'mailpoet_scheduled_task_subscribers';
    $taskRow = $activeState[1];
    $queueRow = $activeState[2];
    unset($taskRow['id'], $queueRow['id']);
    $check('Second task staged', $wpdb->insert($taskTable, $taskRow) === 1);
    $extra = $wpdb->insert_id;
    try {
        $queueRow['task_id'] = $extra;
        $check('Second queue staged', $wpdb->insert($queueTable, $queueRow) === 1);
        $check('Multiple queues blocked', $guarded());
    } finally {
        $wpdb->delete($queueTable, ['task_id'=>$extra, 'newsletter_id'=>$independent]);
        $wpdb->delete($taskTable, ['id'=>$extra]);
    }
    try {
        $check('Invalid segment staged', $wpdb->insert($segmentTable, ['newsletter_id'=>$independent, 'segment_id'=>0]) === 1);
        $check('Ambiguous list blocked', $guarded());
    } finally {
        $wpdb->delete($segmentTable, ['newsletter_id'=>$independent, 'segment_id'=>0]);
    }
    try {
        $check('Missing segment staged', $wpdb->delete($segmentTable, ['newsletter_id'=>$independent]) === 5);
        $check('Missing list blocked', $guarded());
    } finally {
        foreach ($selection as $segment) { $wpdb->insert($segmentTable, $segment); }
    }
    try {
        $check('Unassigned recipient staged', $wpdb->update($membersTable, ['subscriber_id'=>$subs['outside']->getId()],
            ['task_id'=>$otherId,'subscriber_id'=>$subs[1]->getId()]) === 1);
        $check('Unassigned recipient blocked', $guarded());
    } finally {
        $wpdb->update($membersTable, ['subscriber_id'=>$subs[1]->getId()], ['task_id'=>$otherId,'subscriber_id'=>$subs['outside']->getId()]);
    }
    foreach ([
        'Wrong task type'=>[$taskTable, $activeState[1], ['type'=>'bounce']],
        'Paused task'=>[$taskTable, $activeState[1], ['status'=>'paused']],
        'Inconsistent count'=>[$queueTable, $activeState[2], ['count_total'=>3]],
        'Replay'=>[$queueTable, $activeState[2], ['meta'=>'{"latest_newsletter_replay":true}']],
    ] as $label=>[$table, $original, $change]) {
        try {
            $check($label . ' staged', $wpdb->update($table, $change, ['id'=>$original['id']]) === 1);
            $check($label . ' blocked', $guarded());
        } finally {
            $wpdb->update($table, $original, ['id'=>$original['id']]);
        }
    }
    $check('Restored independent job is eligible', !$guarded() && $activeState === $foreignState());
    $first = $engine->tick($clock);
    $run = $store->history($planId)[0];
    if ($run['state'] !== 'queued') { throw new RuntimeException('Native handoff: ' . wp_json_encode($first)); }
    $copy = $run['external_id'];
    $own[] = $copy;
    $ids = $nativeIds($run['receipt']);
    $expectedIds = array_map(fn($k) => (int)$subs[$k]->getId(), array_merge(range(1,67), ['late-confirm','late-optout']));
    sort($expectedIds);
    $check('Only confirmed active fixed-list members enter native queue', $ids === $expectedIds && $attempts($run) === 0);
    $check('No foreign-only recipient enters the owned job', !in_array((int)$subs['foreign-only']->getId(), $ids, true));
    $check('Repeated tick does not enqueue a second copy', $engine->tick($clock) === [] && count($store->history($planId)) === 1);
    $check('Owned handoff leaves active foreign job intact', $foreignState() === $activeState);
    $subs['late-confirm']->setConfirmedAt(null);
    $links['late-optout']->setStatus('unsubscribed');
    $em->flush();
    $worker = $c->get(Worker::class);
    $log = MailerLog::getMailerLog();
    $log['sent'] = [gmdate('Y-m-d H:i:s') => 63];
    MailerLog::updateMailerLog($log);
    $limit = null;
    try { $worker->process(); } catch (Exception $e) { $limit = $e; }
    $check('Foreign last slot leaves owned queue unreserved', $limit && str_contains($limit->getMessage(), 'frequency limit')
        && $captured === [$subs[1]->getEmail(), $subs['foreign-only']->getEmail()] && $attempts($run) === 0 && MailerLog::sentSince(60) === 65
        && $store->run($run['id'])['state'] === 'queued' && $store->plan($planId)['status'] === 'active');
    $captured = [];
    [$sent, $finished, $doneQueue, $remaining] = $foreignState();
    $check('Real foreign task completed', $sent['status'] === 'sent' && $finished['status'] === 'completed'
        && $sent['sent_at'] && $finished['processed_at'] && !$remaining && (int)$doneQueue['count_processed'] === 2);
    $today = $clock->format('Y-m-d H:i:s');
    $wpdb->update($otherTable, ['sent_at'=>$today], ['id'=>$independent]);
    $wpdb->update($taskTable, ['processed_at'=>$today], ['id'=>$otherTask->getId()]);
    $completedState = $foreignState();
    $copyGuard = static function () use ($adapter, $masterId, $clock, $copy): void {
        $adapter->audienceFor($copy)->guardOtherSends($clock->format('Y-m-d'), $copy, $masterId);
    };
    $copyGuard();
    $check('Independent completed campaign does not lock the day', $completedState === $foreignState());
    try {
        $check('Completed duplicate staged', $wpdb->update($otherTable,
            ['body'=>wp_json_encode($body), 'updated_at'=>'2020-01-01 00:00:00'], ['id'=>$independent]) === 1);
        $denied = false;
        try { $copyGuard(); } catch (RuntimeException $e) { $denied = str_contains($e->getMessage(), 'weiteren Versand'); }
        $check('Completed duplicate still blocks', $denied);
    } finally {
        $wpdb->update($otherTable, ['body'=>$completedState[0]['body'], 'updated_at'=>$completedState[0]['updated_at']], ['id'=>$independent]);
    }
    $check('Duplicate fixture restored before worker', $completedState === $foreignState());
    $log = MailerLog::getMailerLog();
    $log['sent'] = [gmdate('Y-m-d H:i:s', time()-120) => 65];
    MailerLog::updateMailerLog($log);
    $timeout = null;
    try { $worker->process(microtime(true) - 17); } catch (Exception $e) { $timeout = $e; }
    $check('Native 20-second stop reserves only attempted recipients', $timeout && str_contains($timeout->getMessage(), 'maximum execution time')
        && count($captured) > 0 && count($captured) <= 3 && $attempts($run) === count($captured));
    $limit = null;
    try { $worker->process(); } catch (Exception $e) { $limit = $e; }
    if (count($captured) !== 65) { throw new RuntimeException('Captured ' . count($captured) . ' before limit: ' . ($limit?->getMessage() ?? 'none'), 0, $limit); }
    $check('At the native rate stop only 65 attempts exist', $limit && str_contains($limit->getMessage(),'frequency limit')
        && count(array_unique($captured)) === 65 && $attempts($run) === 65
        && $store->run($run['id'])['state'] === 'queued' && max($batches[$copy]) === 1);
    try { $worker->process(); } catch (Exception $e) { if (!str_contains($e->getMessage(),'frequency limit')) { throw $e; } }
    $check('Still throttled worker creates no next reservation', count($captured) === 65 && $attempts($run) === 65);
    $log = MailerLog::getMailerLog();
    $log['sent'] = [gmdate('Y-m-d H:i:s', time()-120) => 65];
    MailerLog::updateMailerLog($log);
    $worker->process();
    $wanted = array_map(fn($k) => $subs[$k]->getEmail(), range(1,67));
    sort($wanted);
    $actual = $captured;
    sort($actual);
    $check('Worker resumes with 66 and 67 exactly once', $actual === $wanted && $attempts($run) === 67 && !($nativeIds($run['receipt'], false)));
    $check('Owned worker leaves completed foreign job intact', $completedState === $foreignState());
    $check('Opt-out and lost confirmation suppress pending recipients', !in_array($subs['late-confirm']->getEmail(), $captured, true)
        && !in_array($subs['late-optout']->getEmail(), $captured, true));
    $engine->tick($clock->modify('+3 minutes'));
    $check('Unsent master preserved and completed copy closed', $adapter->inspect($masterId) === $masterBefore
        && $store->run($run['id'])['state'] === 'completed' && !$engine->permits('mailpoet', $copy, $clock));
    $clock = $clock->modify('+1 week');
    $second = $engine->tick($clock);
    $run2 = $store->history($planId)[0];
    $check('Next Monday 18:30 gets a new copy and receipt', $run2['state'] === 'queued' && $run2['external_id'] !== $copy
        && $run2['receipt'] !== $run['receipt'] && $engine->tick($clock) === [] && count($store->history($planId)) === 2);
    $own[] = $run2['external_id'];
    $task = $repo->findOneById($run2['external_id'])->getLatestQueue()->getTask();
    $engine->queueRecipients([$subs[1]], $run2['external_id'], $task, $clock);
    $denied = false;
    try { $worker->process(); } catch (RuntimeException) { $denied = true; }
    $check('Ambiguous individual reservation is never resubmitted', $denied && $attempts($run2) === 1
        && count($captured) === 67 && $store->plan($planId)['status'] === 'needs_review');
    $plan = $engine->action($planId, $store->plan($planId)['revision'], 'resolve', $clock);
    foreach (['review','enable'] as $action) { $plan = $engine->action($planId, $plan['revision'], $action, $clock); }
    $clock = $clock->modify('+1 week');
    $engine->tick($clock);
    $overlap = $store->history($planId)[0];
    $check('No reservations before native processing', $overlap['state'] === 'queued' && $attempts($overlap) === 0);
    $own[] = $overlap['external_id'];
    $f = $save->duplicate($master);
    $foreign = (int)$f->getId();
    $c->get(SendingQueue::class)->add(['newsletter_id'=>$foreign]);
    $foreignTask = $repo->findOneById($foreign)->getLatestQueue()->getTask();
    $foreignTask->setPriority($task->getPriority() + 1);
    $em->flush();
    $denied = false;
    try { $worker->process(); } catch (RuntimeException) { $denied = true; }
    $check('Late competing send stops the owned task before reserving', $denied && $attempts($overlap) === 0
        && $store->plan($planId)['status'] === 'needs_review' && !$f->getLatestQueue()->getTask()->getStatus());
    $engine->action($planId, $store->plan($planId)['revision'], 'resolve', $clock);
    $worker->process();
    $check('Unowned native task keeps its regular batch size', max($batches[$foreign] ?? [0]) === 20 && count($captured) === 67);
} finally {
    if ($planId) { $engine->action($planId, $store->plan($planId)['revision'], 'resolve', $clock); }
    remove_filter('mailpoet_mailer_smtp_instance', $capture, PHP_INT_MAX);
    remove_filter('mailpoet_sending_queue_subscribers_to_process', $guard, PHP_INT_MAX);
    foreach ($sizeHooks as $name) { remove_filter($name, [QueueAdapter::class, 'workerBatchSize'], PHP_INT_MAX); }
    foreach ($own as $copyId) { $wpdb->delete($wpdb->prefix . 'mailpoet_statistics_newsletters', ['newsletter_id'=>$copyId]); }
    foreach ($prior as $name=>$value) { $value === null ? $settings->delete($name) : $settings->set($name,$value); }
}
$check('Synthetic transport closed without residual attempts', $store->pending($planId) === []
    && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mailpoet_statistics_newsletters") === $baselineStats);
echo wp_json_encode(['checks'=>$checks,'capture_count'=>count($captured),'worker_rate'=>65,'external_deliveries'=>0,'plan'=>$planId], JSON_THROW_ON_ERROR);
