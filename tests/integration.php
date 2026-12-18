<?php
declare(strict_types=1);

require_once __DIR__ . '/isolation.php';
starclock_require_isolation();
require_once __DIR__ . '/../src/load.php';
require_once __DIR__ . '/LegacyAdapter.php';

use Starclock\{Store, Engine, LegacyAdapter, Admin};
use MailPoet\DI\ContainerWrapper;
use MailPoet\Entities\{SubscriberEntity, SegmentEntity, SubscriberSegmentEntity};
use MailPoet\Newsletter\{NewsletterSaveController, NewslettersRepository};
use MailPoet\Settings\SettingsController;
use MailPoetVendor\Doctrine\ORM\EntityManager;

$checks = [];
$check = static function (string $name, bool $ok) use (&$checks): void {
    $checks[$name] = $ok;
    if (!$ok) {
        throw new RuntimeException($name);
    }
};
$store = new Store($GLOBALS['wpdb']);
$store->install();
$adapter = new LegacyAdapter();
$engine = new Engine($store, ['mailpoet' => $adapter], WP_HOME, true);
$tag = 'test-starclock-' . bin2hex(random_bytes(4));
$c = ContainerWrapper::getInstance();
$em = $c->get(EntityManager::class);
$c->get(SettingsController::class)->set('sender', ['name' => 'Synthetic', 'address' => 'test-starclock-sender@stage.dev']);
$c->get(SettingsController::class)->set('mta', ['method' => 'PHPMail']);
$c->get(SettingsController::class)->set('cron_trigger', ['method' => 'WordPress']);
$list = new SegmentEntity($tag, SegmentEntity::TYPE_DEFAULT, 'Synthetic test contacts');
$em->persist($list);
$em->flush();
$contacts = $memberships = [];
foreach (['subscribed', 'unconfirmed', 'unsubscribed', 'bounced', 'outside', 'removed_later'] as $key) {
    $subscriber = new SubscriberEntity();
    $subscriber->setEmail($tag . '-' . str_replace('_', '-', $key) . '@stage.dev');
    $subscriber->setStatus(in_array($key, ['outside', 'removed_later'], true) ? 'subscribed' : $key);
    $em->persist($subscriber);
    if ($key !== 'outside') {
        $membership = new SubscriberSegmentEntity($list, $subscriber, 'subscribed');
        $em->persist($membership);
        $memberships[$key] = $membership;
    }
    $contacts[$key] = $subscriber;
}
$em->flush();
$save = $c->get(NewsletterSaveController::class);
$blank = (new MailPoet\Config\PopulatorData\Templates\NewsletterBlank1Column(WP_HOME . '/assets'))->get();
$body = json_decode($blank['body'], true, 512, JSON_THROW_ON_ERROR);
$body['content']['blocks'] = [['type' => 'text', 'text' => '<p>Synthetic reminder only.</p><p>[link:subscription_unsubscribe]</p>', 'styles' => ['block' => ['textAlign' => 'left']]]];
$master = $save->save(['type' => 'standard', 'subject' => 'Erinnerung an Dienstag', 'body' => json_encode($body),
    'sender_name' => 'Synthetic', 'sender_address' => 'test-starclock-sender@stage.dev', 'reply_to_name' => 'Synthetic', 'reply_to_address' => 'test-starclock-reply@stage.dev',
    'segments' => [['id' => $list->getId()]]]);
$recipientLocalOptions = ['scheduleMode' => 'subscriber_timezone', 'scheduledLocalDate' => '2027-01-18', 'scheduledLocalTime' => '09:30'];
if (in_array(MAILPOET_VERSION, ['5.47.0', '5.48.0'], true)) {
    $master = $save->save(['id' => $master->getId(), 'options' => $recipientLocalOptions]);
}
$input = ['title' => 'Dienstags-Erinnerung', 'adapter' => 'mailpoet', 'template_id' => $master->getId(), 'weekday' => 1,
    'time' => '18:30', 'timezone' => 'Europe/Berlin', 'start_date' => '2026-01-01', 'window_minutes' => 60];
$plan = $engine->save($input, 0, 0);
$id = $plan['id'];
$now = new DateTimeImmutable('2026-11-02 18:29 Europe/Berlin');
$observed = $eligible = [];
add_filter('mailpoet_sending_queue_subscribers_to_process', static function (array $subscribers, $mail) use ($engine, &$now, &$observed): array {
    $observed[$mail->getId()] = array_map(static fn($s) => $s->getId(), $subscribers);
    return $engine->permits('mailpoet', $mail->getId(), $now) ? $subscribers : [];
}, 100, 2);
add_filter('mailpoet_sending_queue_subscribers_to_process', static function (array $subscribers, $mail) use (&$eligible): array {
    $eligible[$mail->getId()] = count($subscribers);
    return [];
}, PHP_INT_MAX, 2);
$check('New plan is paused', $plan['status'] === 'paused' && !$plan['approved']);
$check('Paused tick creates nothing', $engine->tick($now) === [] && $store->history($id) === []);
$failed = false;
try {
    $engine->action($id, $plan['revision'], 'enable', $now);
} catch (RuntimeException) {
    $failed = true;
}
$check('No activation before review', $failed);
$plan = $engine->action($id, $plan['revision'], 'review', $now);
$check('Review captures sender and recipients without sending', $plan['status'] === 'ready' && count($plan['approved']['lists']) === 1 && !$store->history($id));
$wrongSite = new Engine($store, ['mailpoet' => $adapter], 'http://clone.invalid', true);
$failed = false;
try {
    $wrongSite->action($id, $plan['revision'], 'enable', $now);
} catch (RuntimeException) {
    $failed = true;
}
$check('Clone cannot activate source schedule', $failed);
$plan = $engine->action($id, $plan['revision'], 'enable', $now);
$check('Activation starts in future', $plan['status'] === 'active' && !$engine->tick($now));
$now = new DateTimeImmutable('2026-11-02 18:30 Europe/Berlin');
$result = $engine->tick($now);
$run = $store->history($id)[0];
$check('Native MailPoet handoff has receipt', $run['state'] === 'queued' && $run['external_id'] > 0 && !empty($run['receipt']));
$check('Repeated tick does not duplicate', $engine->tick($now) === [] && count($store->history($id)) === 1);
$copy = $c->get(NewslettersRepository::class)->findOneById($run['external_id']);
if (in_array(MAILPOET_VERSION, ['5.47.0', '5.48.0'], true)) {
    foreach ($recipientLocalOptions as $name => $value) {
        $check("Master retains $name; recurring copy has no override", $master->getOptionValue($name) === $value && $copy->getOptionValue($name) === null);
    }
    $check('One occurrence creates one native queue and does not enqueue the master', $copy->getQueues()->count() === 1 && $master->getQueues()->isEmpty());
}
$check('Master unchanged and copy matches', $master->getStatus() === 'draft' && LegacyAdapter::fingerprint($copy) === $plan['approved']['fingerprint']);
$queued = array_map('intval', $GLOBALS['wpdb']->get_col($GLOBALS['wpdb']->prepare('SELECT subscriber_id FROM %i WHERE task_id=%d', $GLOBALS['wpdb']->prefix . 'mailpoet_scheduled_task_subscribers', $run['receipt'])));
sort($queued);
$expected = [$contacts['subscribed']->getId(), $contacts['removed_later']->getId()];
sort($expected);
$check('Only opted-in list contacts are queued', $queued === $expected);
$memberships['removed_later']->setStatus('unsubscribed');
$em->flush();
$finder = $c->get(MailPoet\Segments\SubscribersFinder::class);
$contacts['subscribed']->setStatus('unsubscribed');
$em->flush();
$check('Global opt-out after queue is respected', count($finder->findSubscribersInSegments($queued, [$list->getId()])) === 0);
$contacts['subscribed']->setStatus('subscribed');
$em->flush();
$worker = $c->get(MailPoet\Cron\Workers\SendingQueue\SendingQueue::class);
$worker->process();
$check('Worker rechecks opt-out before transport', ($eligible[$run['external_id']] ?? null) === 1 && $observed[$run['external_id']] === [$contacts['subscribed']->getId()]);
$check('Unowned MailPoet campaign is unaffected', $engine->permits('mailpoet', 2147483000, $now));
$firstRun = $run;
$task = $copy->getLatestQueue()->getTask();
$task->setStatus('completed');
$task->setInProgress(false);
$copy->setStatus('sent');
$em->flush();
$now = $now->modify('+1 minute');
$engine->tick($now);
$check('Native completed first week is reconciled without another handoff', $store->run($firstRun['id'])['state'] === 'completed'
    && count($store->history($id)) === 1 && $store->plan($id)['status'] === 'active');
$newContact = new SubscriberEntity();
$newContact->setEmail($tag . '-next-week@stage.dev');
$newContact->setStatus('subscribed');
$em->persist($newContact);
$em->persist(new SubscriberSegmentEntity($list, $newContact, 'subscribed'));
$em->flush();
$now = new DateTimeImmutable('2026-11-09 18:30 Europe/Berlin');
$engine->tick($now);
$run = $store->history($id)[0];
$check('Second consecutive Monday has a distinct campaign and receipt', $run['occurrence'] === '2026-11-09'
    && $run['state'] === 'queued' && $run['external_id'] !== $firstRun['external_id'] && $run['receipt'] !== $firstRun['receipt']);
$queued = array_map('intval', $GLOBALS['wpdb']->get_col($GLOBALS['wpdb']->prepare('SELECT subscriber_id FROM %i WHERE task_id=%d',
    $GLOBALS['wpdb']->prefix . 'mailpoet_scheduled_task_subscribers', $run['receipt'])));
sort($queued);
$expected = [$contacts['subscribed']->getId(), $newContact->getId()];
sort($expected);
$check('Second week includes newly confirmed contacts but not opted-out contacts', $queued === $expected);
$engine->tick($now);
$engine->tick($now->modify('+1 minute'));
$check('Repeated second-week ticks never duplicate either occurrence', count($store->history($id)) === 2
    && $store->run($firstRun['id'])['state'] === 'completed' && $store->history($id)[0]['receipt'] === $run['receipt']);
$check('Completed first-week campaign cannot send again', !$engine->permits('mailpoet', $firstRun['external_id'], $now));
$check('The second-week campaign remains permitted within its window', $engine->permits('mailpoet', $run['external_id'], $now));
$check('Second week retains the original approved draft', $adapter->inspect($master->getId())['fingerprint'] === $plan['approved']['fingerprint']);
$plan = $store->plan($id);
$failed = false;
try {
    $engine->save($input, $id, $plan['revision'] - 1);
} catch (RuntimeException) {
    $failed = true;
}
$check('Stale admin form is rejected', $failed && $store->plan($id)['status'] === 'active');
$plan = $engine->action($id, $plan['revision'], 'skip', $now);
$check('Skip advances next occurrence', $engine->next($plan, $now)?->format('Y-m-d') === '2026-11-23');
$now = new DateTimeImmutable('2026-11-16 18:30 Europe/Berlin');
$check('Skipped occurrence produces no handoff', $engine->tick($now) === []);
$now = new DateTimeImmutable('2026-11-23 18:30 Europe/Berlin');
$engine->tick($now);
$run = $store->history($id)[0];
$check('Next week has independent receipt', $run['state'] === 'queued' && $run['occurrence'] === '2026-11-23');
$plan = $engine->action($id, $plan['revision'], 'pause', $now);
$check('Pause stops owned pending MailPoet queue', $adapter->deliveryState($run['external_id']) === 'paused' && !$engine->permits('mailpoet', $run['external_id'], $now));
$plan = $engine->action($id, $plan['revision'], 'review', $now);
$plan = $engine->action($id, $plan['revision'], 'enable', $now);
$master->setSubject('Changed after approval');
$em->flush();
$now = new DateTimeImmutable('2026-11-30 18:30 Europe/Berlin');
$result = $engine->tick($now);
$check('Changed master stops before handoff', $store->plan($id)['status'] === 'needs_review' && $store->history($id)[0]['occurrence'] !== '2026-11-30');
$plan = $store->plan($id);
$plan = $engine->action($id, $plan['revision'], 'review', $now);
$plan = $engine->action($id, $plan['revision'], 'enable', $now);
$interrupted = $store->claim($id, '2026-12-07', ['adapter' => 'mailpoet', 'created_at' => $now->getTimestamp()]);
$now = new DateTimeImmutable('2026-12-07 18:30 Europe/Berlin');
$engine->tick($now);
$check('Interrupted handoff is not retried', $store->plan($id)['status'] === 'needs_review' && $store->history($id)[0]['id'] === $interrupted['id']);
$plan = $store->plan($id);
$plan = $engine->action($id, $plan['revision'], 'resolve', $now);
$check('Explicit close retains occurrence reservation', $store->run($interrupted['id'])['state'] === 'closed' && $store->claim($id, '2026-12-07', ['adapter' => 'mailpoet']) === null);
$plan = $engine->action($id, $plan['revision'], 'review', $now);
$plan = $engine->action($id, $plan['revision'], 'enable', $now);
$now = new DateTimeImmutable('2026-12-14 18:30 Europe/Berlin');
$engine->tick($now);
$run = $store->history($id)[0];
$now = $now->modify('+61 minutes');
$check('Final guard blocks expired campaign', !$engine->permits('mailpoet', $run['external_id'], $now));
$engine->tick($now);
$check('Expired pending campaign is paused in MailPoet', $store->run($run['id'])['state'] === 'expired' && $adapter->deliveryState($run['external_id']) === 'paused');
$now = new DateTimeImmutable('2026-12-21 18:30 Europe/Berlin');
$engine->tick($now);
$run = $store->history($id)[0];
$copy = $c->get(NewslettersRepository::class)->findOneById($run['external_id']);
$originalSubject = $copy->getSubject();
$copy->setSubject('Changed queued copy');
$em->flush();
$check('Changed queued copy is blocked at final guard', !$engine->permits('mailpoet', $run['external_id'], $now));
$copy->setSubject($originalSubject);
$em->flush();
$engine->deactivate();
$check('Deactivation pauses owned queues before guard removal', $adapter->deliveryState($run['external_id']) === 'paused' && $store->plan($id)['status'] === 'paused');
wp_set_current_user(0);
$check('Anonymous user has no admin mutation rights', !Admin::authorized());
$admin = get_users(['role' => 'administrator', 'number' => 1]);
wp_set_current_user($admin[0]->ID);
$check('Administrator can manage the plugin', Admin::authorized());
wp_set_current_user(0);
$sent = (int)$GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM ' . $GLOBALS['wpdb']->prefix . 'mailpoet_statistics_newsletters');
$check('No newsletter sent', $sent === 0);
echo json_encode(['wordpress' => get_bloginfo('version'), 'mailpoet' => MAILPOET_VERSION, 'transport' => 'OS blocked', 'plan_id' => $id, 'checks' => $checks, 'passed' => count($checks)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
