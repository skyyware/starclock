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
$batches = [];
$clock = new DateTimeImmutable('2029-01-01 18:30 Europe/Berlin');
$guard = static function ($batch, $mail, $task) use ($engine, &$clock, &$batches, &$foreign) {
    $id = (int)$mail->getId();
    $batches[$id][] = count($batch);
    $result = $engine->queueRecipients($batch, $id, $task, $clock);
    if ($id === $foreign) {
        if ($batch !== $result) { throw new RuntimeException('Changed foreign batch'); }
        return [];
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
    $keys = array_merge(range(1, 67), ['missing','future','bounced','removed','outside','late-confirm','late-optout']);
    foreach ($keys as $key) {
        $s = new SubscriberEntity();
        $s->setEmail($tag . '-' . $key . '@stage.dev');
        $s->setStatus($key === 'bounced' ? 'bounced' : 'subscribed');
        $s->setLinkToken(bin2hex(random_bytes(16)));
        if ($key !== 'missing') { $s->setConfirmedAt(new DateTime($key === 'future' ? '+5 years' : '2020-01-01 UTC')); }
        $em->persist($s);
        $subs[$key] = $s;
        if ($key !== 'outside') {
            $links[$key] = new SubscriberSegmentEntity($list, $s, $key === 'removed' ? 'unsubscribed' : 'subscribed');
            $em->persist($links[$key]);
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
    $first = $engine->tick($clock);
    $run = $store->history($planId)[0];
    if ($run['state'] !== 'queued') { throw new RuntimeException('Native handoff: ' . wp_json_encode($first)); }
    $copy = $run['external_id'];
    $own[] = $copy;
    $ids = $nativeIds($run['receipt']);
    $expectedIds = array_map(fn($k) => (int)$subs[$k]->getId(), array_merge(range(1,67), ['late-confirm','late-optout']));
    sort($expectedIds);
    $check('Only confirmed active fixed-list members enter native queue', $ids === $expectedIds && $attempts($run) === 0);
    $check('Repeated tick does not enqueue a second copy', $engine->tick($clock) === [] && count($store->history($planId)) === 1);
    $subs['late-confirm']->setConfirmedAt(null);
    $links['late-optout']->setStatus('unsubscribed');
    $em->flush();
    $worker = $c->get(Worker::class);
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
