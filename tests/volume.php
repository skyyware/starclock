<?php
declare(strict_types=1);

require_once __DIR__ . '/Capture.php';
require_once __DIR__ . '/../src/load.php';

use Starclock\{Engine, Store, MailPoetAdapter, SmtpTransport};
use MailPoet\DI\ContainerWrapper;
use MailPoet\Entities\{SubscriberEntity, SegmentEntity, SubscriberSegmentEntity};
use MailPoetVendor\Doctrine\ORM\EntityManager;

global $wpdb;
$store = new Store($wpdb);
$box = new StarclockCapture();
$engine = new Engine($store, ['mailpoet' => new MailPoetAdapter(new SmtpTransport($box))], WP_HOME, true);
$planId = (int)getenv('STARCLOCK_VOLUME_PLAN');
$listId = (int)getenv('STARCLOCK_VOLUME_LIST');
$step = (int)getenv('STARCLOCK_VOLUME_STEP');
$plan = $store->plan($planId);
$due = new DateTimeImmutable('2028-04-03 18:30 Europe/Berlin');
if ($plan['status'] === 'paused' && $step === -1) {
    $em = ContainerWrapper::getInstance()->get(EntityManager::class);
    $wpdb->update($wpdb->prefix . 'mailpoet_subscriber_segment', ['status' => 'unsubscribed'], ['segment_id' => $listId]);
    $keys = [];
    for ($i = 0; $i < 948; $i++) {
        $list = $em->find(SegmentEntity::class, $listId);
        $s = new SubscriberEntity();
        $s->setEmail($plan['title'] . '-volume-' . $i . '@stage.dev');
        $s->setFirstName('Volume' . $i);
        $s->setLinkToken(bin2hex(random_bytes(16)));
        $s->setStatus('subscribed');
        $s->setConfirmedAt(new DateTimeImmutable('2020-01-01 UTC'));
        $em->persist($s);
        $em->persist(new SubscriberSegmentEntity($list, $s, 'subscribed'));
        $keys[] = hash('sha256', $s->getEmail());
        if ($i % 50 === 49 || $i === 947) {
            $em->flush();
            $em->clear();
        }
    }
    foreach (['review', 'enable'] as $action) {
        $plan = $engine->action($planId, $plan['revision'], $action, $due->modify('-1 minute'));
    }
    echo json_encode(['expected' => $keys, 'version' => MAILPOET_VERSION]);
    return;
}
if ($plan['status'] !== 'active' || $step < 0 || $step > 59) {
    throw new RuntimeException('Unexpected fixture state.');
}
$outcome = $engine->tick($due->modify('+' . $step . ' minutes'));
$run = $store->history($planId)[0];
if (!$run || !in_array($run['state'], ['delivering','accepted'], true) || count($box->messages) > 30) {
    throw new RuntimeException('Volume run stopped. ' . $store->plan($planId)['notice']);
}
$keys = [];
foreach ($box->messages as $item) {
    if (!preg_match('/-volume-(\d+)@stage\.dev$/D', $item['to'], $match)
        || !str_contains(quoted_printable_decode($item['mime']), 'Hallo Volume' . $match[1] . '!')) {
        throw new RuntimeException('Personalization mismatch');
    }
    $keys[] = hash('sha256', $item['to']);
}
echo json_encode(['received' => $keys, 'accepted' => $run['accepted'], 'state' => $run['state'],
    'memory' => memory_get_peak_usage(true), 'limit' => ini_get('memory_limit')]);
