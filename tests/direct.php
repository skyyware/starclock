<?php
declare(strict_types=1);

require_once __DIR__ . '/Capture.php';
require_once __DIR__ . '/../src/load.php';

use Starclock\{Store, Engine, MailPoetAdapter, SmtpTransport, Plugin};
use MailPoet\DI\ContainerWrapper;
use MailPoet\Entities\{SubscriberEntity, SegmentEntity, SubscriberSegmentEntity};
use MailPoet\Newsletter\NewsletterSaveController;
use MailPoet\Settings\SettingsController;
use MailPoetVendor\Doctrine\ORM\EntityManager;

$checks = [];
$check = static function (string $name, bool $ok) use (&$checks): void {
    $checks[$name] = $ok;
    if (!$ok) {
        throw new RuntimeException($name);
    }
};
global $wpdb;
$store = new Store($wpdb);
$store->install();
$tag = 'test-starclock-' . bin2hex(random_bytes(5));
$c = ContainerWrapper::getInstance();
$em = $c->get(EntityManager::class);
$settings = $c->get(SettingsController::class);
$smtp = ['method' => 'SMTP', 'authentication' => 1, 'login' => 'synthetic', 'password' => bin2hex(random_bytes(12)),
    'encryption' => 'tls', 'host' => 'smtp.invalid', 'port' => 587];
$settings->set('mta', $smtp);
$settings->set('sender', ['name' => 'Synthetic', 'address' => $tag . '-sender@stage.dev']);
$list = new SegmentEntity($tag, SegmentEntity::TYPE_DEFAULT, 'Synthetic guests');
$em->persist($list);
$em->flush();
$contacts = $memberships = [];
foreach (['ada', 'bob', 'late', 'blocked', 'unsubscribed', 'bounced', 'unconfirmed', 'outside', 'removed', 'deleted'] as $key) {
    $s = new SubscriberEntity();
    $s->setEmail($tag . '-' . $key . '@stage.dev');
    $s->setLinkToken(bin2hex(random_bytes(16)));
    $s->setFirstName(ucfirst($key));
    $s->setStatus(in_array($key, ['unsubscribed','bounced','unconfirmed'], true) ? $key : 'subscribed');
    if ($key !== 'unconfirmed') {
        $s->setConfirmedAt(new DateTimeImmutable('2020-01-01 UTC'));
    }
    if ($key === 'deleted') {
        $s->setDeletedAt(new DateTime());
    }
    $em->persist($s);
    if ($key !== 'outside') {
        $memberships[$key] = new SubscriberSegmentEntity($list, $s, $key === 'removed' ? 'unsubscribed' : 'subscribed');
        $em->persist($memberships[$key]);
    }
    $contacts[$key] = $s;
}
$em->flush();
$save = $c->get(NewsletterSaveController::class);
$blank = (new MailPoet\Config\PopulatorData\Templates\NewsletterBlank1Column(WP_HOME . '/assets'))->get();
$body = json_decode($blank['body'], true, 512, JSON_THROW_ON_ERROR);
$body['content']['blocks'] = [$body['content']['blocks'][1]];
$body['content']['blocks'][0]['blocks'][0]['blocks'] = [['type' => 'text', 'text' => '<p>Hallo [subscriber:firstname | default:Freund]!</p>'
    . '<p><a href="https://example.invalid/meeting?x=1&amp;y=2">Zum Webinar</a></p>'
    . '<p><a href="[link:subscription_manage_url]">Verwalten</a> <a href="[link:subscription_unsubscribe_url]">Abmelden</a></p>',
    'styles' => ['block' => ['textAlign' => 'left']]]];
$draft = ['type' => 'standard', 'subject' => 'Dienstag mit [subscriber:firstname]', 'body' => json_encode($body),
    'sender_name' => 'Synthetic', 'sender_address' => $tag . '-sender@stage.dev', 'reply_to_name' => 'Synthetic',
    'reply_to_address' => $tag . '-reply@stage.dev', 'segments' => [['id' => $list->getId()]]];
$master = $save->save($draft);
$box = new StarclockCapture();
$new = static fn() => new Engine(new Store($GLOBALS['wpdb']),
    ['mailpoet' => new MailPoetAdapter(new SmtpTransport($box))], WP_HOME, true);
$engine = $new();
$input = ['title' => $tag, 'adapter' => 'mailpoet', 'template_id' => $master->getId(), 'weekday' => 1,
    'time' => '18:30', 'timezone' => 'Europe/Berlin', 'start_date' => '2026-01-01', 'window_minutes' => 60];
$plan = $engine->save($input, 0, 0);
$id = $plan['id'];
$due = new DateTimeImmutable('2026-12-21 18:30 Europe/Berlin');
$arm = static function (DateTimeImmutable $date) use ($engine, $store, $id): array {
    foreach (['resolve','review','enable'] as $action) {
        $plan = $engine->action($id, $store->plan($id)['revision'], $action, $date->modify('-2 minutes'));
    }
    return $plan;
};
$exclude = static fn(array $items) => array_filter($items, static fn($item) => $item->getId() !== $contacts['blocked']->getId());
add_filter('mailpoet_sending_queue_subscribers_to_process', $exclude);
$queues = static fn() => $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM ' . $GLOBALS['wpdb']->prefix . 'mailpoet_sending_queues');
$before = $queues();
try {
    $arm($due);
    $check('Earlier versions cannot consume this SMTP approval',
        $store->plan($id)['approved']['fingerprint'] !== MailPoetAdapter::fingerprint($master));
    $check('No early send', !$engine->tick($due->modify('-1 second')) && !$box->messages);
    $box->after = static function () use ($memberships, $wpdb): void {
        $wpdb->update($wpdb->prefix . 'mailpoet_subscriber_segment', ['status' => 'unsubscribed'], ['subscriber_id' => $memberships['late']->getSubscriber()->getId()]);
    };
    $result = $engine->tick($due);
    $box->after = null;
    $run = $store->history($id)[0] ?? [];
    if (($run['state'] ?? '') !== 'accepted') {
        throw new RuntimeException($store->plan($id)['notice'] . ' ' . ($run['state'] ?? 'before claim'));
    }
    $check('Two confirmed recipients, opt-out and suppression excluded', ($run['state'] ?? '') === 'accepted'
        && $run['accepted'] === 2 && $run['excluded'] === 2 && count($box->messages) === 2);
    $check('No second attempt on restart', !$new()->tick($due) && count($box->messages) === 2);
    $check('No provider queue created', $queues() === $before);
    foreach (['ada','bob'] as $position => $key) {
        $item = $box->messages[$position];
        $mime = quoted_printable_decode($item['mime']);
        $urls = MailPoet\Subscription\SubscriptionUrlFactory::getInstance();
        $contact = $contacts[$key];
        $check('Exact envelope and sender for ' . $key, $item['to'] === $contact->getEmail()
            && $item['from'] === $draft['sender_address'] && str_contains($mime, $draft['reply_to_address']));
        $check('Personalized subject and message for ' . $key, str_contains($mime, 'Dienstag mit ' . ucfirst($key))
            && str_contains($mime, 'Hallo ' . ucfirst($key) . '!') && !str_contains($mime, '[subscriber:'));
        $check('Meeting and personal preference links for ' . $key,
            str_contains(html_entity_decode($mime), 'https://example.invalid/meeting?x=1&y=2')
            && str_contains(html_entity_decode($mime), $urls->getManageUrl($contact))
            && str_contains(html_entity_decode($mime), $urls->getConfirmUnsubscribeUrl($contact))
            && str_contains($item['mime'], $urls->getUnsubscribeUrl($contact))
            && str_contains($item['mime'], 'List-Unsubscribe-Post: List-Unsubscribe=One-Click'));
    }
    $check('No address or SMTP secret in run history', !str_contains(json_encode($run), '@')
        && !str_contains(json_encode($run), $smtp['password']));
    $check('The SMTP connection is off in local mode without capture', (static function () use ($master) {
        try {
            (new SmtpTransport())->profile($master);
        } catch (RuntimeException) {
            return true;
        }
        return false;
    })());
    $guard = new SmtpTransport($box);
    foreach (['test-starclock-near@stage.dev.invalid','test-starclock-test@sub.stage.dev',
        'test-starclock-bad@invalid.invalid','test-starclock-test@stage.dev,other@stage.dev',
        "test-starclock-a@stage.dev\r\nBcc: test-starclock-b@stage.dev"] as $i => $bad) {
        $rejected = false;
        try {
            $guard->checkAddress($bad);
        } catch (RuntimeException) {
            $rejected = true;
        }
        $check('Reject foreign or malformed address ' . $i, $rejected);
    }
    foreach (['To','Cc','Bcc','Sender'] as $field) {
        $mime = new PHPMailer\PHPMailer\PHPMailer(true);
        $mime->isSMTP();
        $mime->setFrom($draft['sender_address']);
        $mime->Sender = $draft['sender_address'];
        $mime->addAddress($contacts['ada']->getEmail());
        match ($field) {
            'To' => $mime->addAddress($contacts['bob']->getEmail()),
            'Cc' => $mime->addCC($contacts['bob']->getEmail()),
            'Bcc' => $mime->addBCC($contacts['bob']->getEmail()),
            'Sender' => $mime->Sender = $contacts['bob']->getEmail(),
        };
        $mime->Body = 'Synthetic';
        $mime->preSend();
        $refused = false;
        try {
            (new ReflectionMethod(SmtpTransport::class, 'assertEnvelope'))->invoke($guard, $mime,
                $contacts['ada']->getEmail(), $draft['sender_address'], $mime->getSentMIMEMessage());
        } catch (RuntimeException) {
            $refused = true;
        }
        $check('Final SMTP boundary refuses additional or altered ' . $field, $refused);
    }
    $date = $due->modify('+7 days');
    $origin = $store->history($id)[0];
    $replacement = $engine->save($input, 0, 0);
    $engine->action($id, $store->plan($id)['revision'], 'pause', $due);
    foreach (['review','enable'] as $operation) {
        $replacement = $engine->action($replacement['id'], $replacement['revision'], $operation, $due->modify('-1 minute'));
    }
    $check('A different plan cannot replay this template on the same day',
        $new()->tick($due)[0]['state'] === 'needs_review' && $origin === $store->run($origin['id']) && count($box->messages) === 2);
    $engine->action($replacement['id'], $store->plan($replacement['id'])['revision'], 'resolve', $due);
    $arm($date);
    $injected = static fn(array $items) => [...$items, $contacts['outside']];
    add_filter('mailpoet_sending_queue_subscribers_to_process', $injected, 40);
    $check('A hook cannot widen the audience', $new()->tick($date)[0]['state'] === 'needs_review' && count($box->messages) === 2);
    remove_filter('mailpoet_sending_queue_subscribers_to_process', $injected, 40);
    $date = $date->modify('+7 days');
    $arm($date);
    $box->after = static function (): void { throw new RuntimeException('Lost response after DATA'); };
    $failed = $new()->tick($date);
    $box->after = null;
    $check('Uncertain reply stops before another recipient', $failed[0]['state'] === 'needs_review'
        && count($box->messages) === 3 && $store->pending($id)[0]['state'] === 'needs_review');
    $check('No retry after ambiguous acceptance', !$new()->tick($date) && count($box->messages) === 3);
    $arm($date);
    $check('Closing and rearming cannot resend that occurrence', !$new()->tick($date) && count($box->messages) === 3);
    $date = $date->modify('+7 days');
    $legacy = $store->claim($id, $date->format('Y-m-d'), ['adapter' => 'mailpoet'], 'handing_over');
    $check('An interrupted transition is never replayed', $new()->tick($date)[0]['state'] === 'needs_review'
        && count($box->messages) === 3);
    $date = $date->modify('+7 days');
    $arm($date);
    $legacy['external_id'] = 2147483000;
    $legacy['state'] = 'completed';
    $store->writeRun($legacy);
    $check('Owned legacy jobs are fenced, unrelated work is unaffected',
        !$engine->permits('mailpoet', 2147483000, $date) && $engine->permits('mailpoet', 2147483001, $date));
    $competing = $save->save($draft);
    $wpdb->update($wpdb->prefix . 'mailpoet_newsletters', ['status' => 'scheduled'], ['id' => $competing->getId()]);
    $check('A scheduled second campaign for this list blocks the run',
        $new()->tick($date)[0]['state'] === 'needs_review' && count($box->messages) === 3);
    $wpdb->update($wpdb->prefix . 'mailpoet_newsletters', ['status' => 'draft'], ['id' => $competing->getId()]);
    $date = $date->modify('+7 days');
    $arm($date);
    $wpdb->update($wpdb->prefix . 'mailpoet_subscribers', ['email' => 'synthetic@example.invalid'], ['id' => $contacts['bob']->getId()]);
    $check('Mixed test lists fail before the first recipient', $new()->tick($date)[0]['state'] === 'needs_review'
        && count($box->messages) === 3);
    $wpdb->update($wpdb->prefix . 'mailpoet_subscribers', ['email' => $contacts['bob']->getEmail()], ['id' => $contacts['bob']->getId()]);
    $date = $date->modify('+7 days');
    $arm($date);
    $wpdb->update($wpdb->prefix . 'mailpoet_newsletters', ['subject' => 'Changed'], ['id' => $master->getId()]);
    $check('Changed template stops before handoff', $new()->tick($date)[0]['state'] === 'needs_review' && count($box->messages) === 3);
    $wpdb->update($wpdb->prefix . 'mailpoet_newsletters', ['subject' => $draft['subject']], ['id' => $master->getId()]);
    $date = $date->modify('+7 days');
    $old = $arm($date);
    unset($old['approved']['delivery']);
    $store->save($old, $old['revision']);
    $check('Existing approvals cannot activate a new delivery route', $new()->tick($date)[0]['state'] === 'needs_review'
        && count($box->messages) === 3);
    $date = $date->modify('+7 days');
    $arm($date);
    $check('Expired windows never catch up', !$new()->tick($date->modify('+60 minutes')) && count($box->messages) === 3);
    $date = $date->modify('+7 days');
    $arm($date);
    $settings->set('mta', ['method' => 'PHPMail']);
    $check('An unavailable SMTP configuration never falls back', $new()->tick($date)[0]['state'] === 'needs_review'
        && count($box->messages) === 3);
    $settings->set('mta', $smtp);
    $date = $date->modify('+7 days');
    $arm($date);
    $wpdb->update($wpdb->prefix . 'mailpoet_subscriber_segment', ['status' => 'unsubscribed'], ['segment_id' => $list->getId()]);
    $check('An empty confirmed selection stops safely', $new()->tick($date)[0]['state'] === 'needs_review'
        && count($box->messages) === 3);
    $check('No newsletter handed to MailPoet throughout the run', $queues() === $before);
    $date = $date->modify('+7 days');
    $rejected = false;
    try {
        $arm($date);
    } catch (RuntimeException $error) {
        $rejected = str_contains($error->getMessage(), 'Empfänger');
    }
    $check('Review refuses a list without confirmed contacts', $rejected && $store->plan($id)['status'] === 'paused');
    $wpdb->update($wpdb->prefix . 'mailpoet_subscriber_segment', ['status' => 'subscribed'], ['subscriber_id' => $contacts['ada']->getId()]);
    $malformed = $body;
    $malformed['content']['blocks'][0]['blocks'][0]['blocks'][0]['text'] = '<p>[link:subscription_unsubscribe_url]</p>';
    $save->save(['id' => $master->getId(), 'body' => json_encode($malformed)]);
    $rejected = false;
    try {
        $arm($date);
    } catch (RuntimeException $error) {
        $rejected = str_contains($error->getMessage(), 'Abmeld');
    }
    $check('A placeholder without a working unsubscribe link cannot pass review',
        $rejected && $store->plan($id)['status'] === 'paused' && count($box->messages) === 3);
    $save->save(['id' => $master->getId(), 'body' => json_encode($body)]);
    $date = $date->modify('+7 days');
    $plan = $engine->action($id, $store->plan($id)['revision'], 'review', $date->modify('-2 minutes'));
    $wpdb->update($wpdb->prefix . 'mailpoet_subscriber_segment', ['status' => 'unsubscribed'], ['subscriber_id' => $contacts['ada']->getId()]);
    $rejected = false;
    try {
        $engine->action($id, $plan['revision'], 'enable', $date->modify('-1 minute'));
    } catch (RuntimeException $error) {
        $rejected = str_contains($error->getMessage(), 'Empfänger');
    }
    $check('Activation rechecks a change in consent after review', $rejected && $store->plan($id)['status'] === 'ready');
    $wpdb->update($wpdb->prefix . 'mailpoet_subscriber_segment', ['status' => 'subscribed'], ['subscriber_id' => $contacts['ada']->getId()]);
    $arm($date);
    $wpdb->update($wpdb->prefix . 'mailpoet_subscribers', ['link_token' => null], ['id' => $contacts['ada']->getId()]);
    $check('Missing unsubscribe data stops delivery', $new()->tick($date)[0]['state'] === 'needs_review'
        && count($box->messages) === 3);
    $wpdb->update($wpdb->prefix . 'mailpoet_subscribers', ['link_token' => bin2hex(random_bytes(16))], ['id' => $contacts['ada']->getId()]);
    $date = $date->modify('+7 days');
    $arm($date);
    $wpdb->update($wpdb->prefix . 'mailpoet_subscriber_segment', ['status' => 'unsubscribed'], ['subscriber_id' => $contacts['ada']->getId()]);
    $size = 32;
    for ($i = 0; $i < $size; $i++) {
        $s = new SubscriberEntity();
        $s->setEmail($tag . '-group-' . $i . '@stage.dev');
        $s->setFirstName('Group' . $i);
        $s->setLinkToken(bin2hex(random_bytes(16)));
        $s->setStatus('subscribed');
        $s->setConfirmedAt(new DateTimeImmutable('2020-01-01 UTC'));
        $em->persist($s);
        $em->persist(new SubscriberSegmentEntity($list, $s, 'subscribed'));
    }
    $em->flush();
    $run = $new()->tick($date)[0];
    $check('First batch obeys the thirty-message limit', $run['state'] === 'delivering'
        && $run['accepted'] === 30 && $run['total'] === $size && count($box->messages) === 33);
    $check('Repeated ticks share the same rolling limit',
        $new()->tick($date)[0]['accepted'] === 30 && count($box->messages) === 33);
    $batches = 1;
    while ($run['state'] === 'delivering' && $batches < 55) {
        $run = $new()->tick($date->modify('+' . ($batches * 61) . ' seconds'))[0];
        $batches++;
    }
    $group = array_slice($box->messages, 3);
    $check('Restarted batches complete exactly once per confirmed recipient',
        $run['state'] === 'accepted' && $run['accepted'] === $size && count($group) === $size
        && count(array_unique(array_column($group, 'to'))) === $size && !$store->pending($id));
    $check('No test link token or recipient address persisted in receipts',
        !str_contains(json_encode($store->history($id, 100)), '@stage.dev')
        && !str_contains(json_encode($store->history($id, 100)), $contacts['bob']->getLinkToken()));
    $date = $date->modify('+7 days');
    $arm($date);
    $box->after = static function () use ($wpdb, $list): void {
        $wpdb->update($wpdb->prefix . 'mailpoet_subscriber_segment', ['status' => 'unsubscribed'], ['segment_id' => $list->getId()]);
    };
    $run = $new()->tick($date)[0];
    $box->after = null;
    $check('No further send after an immediate list opt-out', $run['accepted'] === 1 && $run['excluded'] === 29);
    $check('Pause stops remaining batches', $engine->action($id, $store->plan($id)['revision'], 'pause', $date)['status'] === 'paused'
        && !$new()->tick($date->modify('+1 minute')) && !$store->pending($id));
    foreach (['ada','bob'] as $key) {
        $wpdb->update($wpdb->prefix . 'mailpoet_subscriber_segment', ['status' => 'subscribed'], ['subscriber_id' => $contacts[$key]->getId()]);
    }

} finally {
    $engine->action($id, $store->plan($id)['revision'], 'resolve', $due);
    remove_filter('mailpoet_sending_queue_subscribers_to_process', $exclude);
    wp_clear_scheduled_hook(Plugin::HOOK);
}
echo json_encode(['checks' => $checks, 'passed' => count($checks), 'captured' => count($box->messages), 'synthetic_group' => $size,
    'batches' => $batches, 'mailpoet' => MAILPOET_VERSION, 'plan' => $id, 'list' => $list->getId(), 'external_deliveries' => 0]) . "\n";
