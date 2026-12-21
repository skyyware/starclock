<?php
declare(strict_types=1);

require_once __DIR__ . '/isolation.php';
starclock_require_isolation();
require_once __DIR__ . '/../src/load.php';
require_once __DIR__ . '/../src/SinglePreview.php';

use MailPoet\DI\ContainerWrapper;
use MailPoet\Mailer\Methods\Common\RecipientRefusalSMTP;
use MailPoet\Settings\SettingsController;
use PHPMailer\PHPMailer\SMTP;
use Starclock\{Plugin, SinglePreview, Store};

global $wpdb;
$store = new Store($wpdb);
$store->install();
$settings = ContainerWrapper::getInstance()->get(SettingsController::class);
$prior = [];
foreach (['sender', 'reply_to', 'mta'] as $name) {
    $prior[$name] = $settings->get($name);
}
$originalUser = get_current_user_id();
$counts = static fn(): array => array_map(static fn(string $table): string => (string)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mailpoet_{$table}"),
    ['newsletters','subscribers','segments','subscriber_segment','sending_queues','scheduled_tasks']);
$before = [$counts(), $store->plans(), wp_next_scheduled(Plugin::HOOK)];
$checks = [];
$check = static function (string $name, bool $pass) use (&$checks): void {
    if (!$pass) {
        throw new RuntimeException($name);
    }
    $checks[$name] = true;
};
$rejects = static function (callable $call): bool {
    try { $call(); } catch (RuntimeException) { return true; }
    return false;
};
$token = bin2hex(random_bytes(16));
$recipient = 'test-' . $token . '@stage.dev';
$mode = getenv('STARCLOCK_PREVIEW_CASE') ?: 'single';
$peers = [];
$inject = static function ($mailer) use (&$peers, $mode) {
    [$client, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_timeout($client, 2);
    $smtp = class_exists(RecipientRefusalSMTP::class) ? new RecipientRefusalSMTP() : new SMTP();
    (new ReflectionProperty(SMTP::class, 'smtp_conn'))->setValue($smtp, $client);
    $reply = $mode === 'refused' ? '451 not accepted' : '250 message accepted';
    fwrite($peer, "250 sender\r\n250 recipient\r\n354 send\r\n$reply\r\n221 bye\r\n");
    stream_set_blocking($peer, false);
    $peers[] = $peer;
    $mailer->setSMTPInstance($smtp);
    return $mailer;
};
try {
    $admins = get_users(['role' => 'administrator', 'number' => 1]);
    wp_set_current_user(0);
    $check('Anonymous CLI cannot inspect or submit', $rejects([SinglePreview::class, 'inspect']));
    wp_set_current_user($admins[0]->ID);
    $settings->set('sender', ['name' => 'Synthetic', 'address' => 'test-starclock-sender@stage.dev']);
    $settings->set('reply_to', ['name' => 'Synthetic', 'address' => 'test-starclock-reply@stage.dev']);
    $settings->set('mta', ['method' => 'PHPMail']);
    $check('Unsupported provider has no fallback', $rejects([SinglePreview::class, 'inspect']));
    $settings->set('mta', ['method' => 'SMTP', 'host' => 'relay.invalid', 'port' => 587, 'encryption' => 'tls',
        'authentication' => 1, 'login' => 'synthetic', 'password' => 'fixture-only']);
    $info = SinglePreview::inspect();
    $check('Inspection is template-free and does not send', $info['sent'] === false && !$peers);
    $check('No grant denies sending', $rejects(static fn() => SinglePreview::send($token)));
    $grant = ['site' => WP_HOME, 'fingerprint' => $info['fingerprint'], 'expires_at' => time() + 300,
        'recipient' => $mode === 'mixed' ? $recipient . ',test-other@stage.dev' : $recipient, 'approval' => $token];
    if ($mode === 'expired') { $grant['expires_at'] = time() - 3; }
    define('STARCLOCK_MAILPOET_TEST', $grant);
    add_filter('mailpoet_mailer_smtp_instance', $inject, PHP_INT_MAX);
    $check('Mismatched approval cannot submit', $rejects(static fn() => SinglePreview::send('other_' . $token)) && !$peers);
    if ($mode === 'single') {
        $receipt = SinglePreview::send($token);
        $wire = stream_get_contents($peers[0]);
        $id = $receipt['message_id'] ?? '';
        $check('One RCPT and one To on the native SMTP wire', preg_match_all('/^RCPT TO:<([^>\r\n]+)>/mi', $wire, $rs) === 1
            && $rs[1] === [$recipient] && preg_match_all('/^To: ([^\r\n]+)/mi', $wire, $tos) === 1 && $tos[1] === [$recipient]
            && !preg_match('/^(?:Cc|Bcc|Resent-To|Resent-Cc|Resent-Bcc):/mi', $wire));
        $check('Message-ID matches the accepted DATA transaction', $receipt['state'] === 'accepted' && $id !== ''
            && str_contains($wire, "\r\nMessage-ID: $id\r\n") && str_contains($wire, "\r\nDATA\r\n") && str_contains($wire, "\r\n.\r\n"));
        $parts = explode("\r\n\r\n", $wire, 2);
        $check('Fixed subject and plain technical body only', mb_decode_mimeheader(preg_replace('/\r\n[ \t]+/', ' ',
            (string)preg_replace('/^.*?^Subject: ([^\r\n]*(?:\r\n[ \t][^\r\n]*)*).*$/ms', '$1', $parts[0]))) === SinglePreview::SUBJECT
            && str_contains(quoted_printable_decode($parts[1]), SinglePreview::BODY) && !str_contains($wire, 'List-Unsubscribe'));
        $check('Consumed approval cannot send twice', $rejects(static fn() => SinglePreview::send($token))
            && (count($peers) === 1 || stream_get_contents($peers[1]) === ''));
        require_once __DIR__ . '/../src/PreviewMailer.php';
        foreach (['addAddress','addCC','addBCC'] as $extra) {
            $called = false;
            $probe = new Starclock\PreviewMailer($recipient, static function () use (&$called) { $called = true; });
            $probe->isSMTP();
            $probe->setFrom('test-starclock-sender@stage.dev');
            $probe->addAddress($recipient);
            $probe->$extra('test-starclock-extra@stage.dev');
            $probe->Subject = SinglePreview::SUBJECT;
            $probe->Body = SinglePreview::BODY;
            $probe->preSend();
            $check('Extra destination denied before SMTP: ' . $extra, $rejects([$probe, 'postSend']) && !$called);
        }
    } elseif ($mode === 'refused') {
        $check('Unaccepted DATA is not an acceptance receipt', $rejects(static fn() => SinglePreview::send($token))
            && count($peers) === 1 && str_contains(stream_get_contents($peers[0]), "\r\nDATA\r\n"));
        $check('Uncertain attempt blocks a second submission', $rejects(static fn() => SinglePreview::send($token)) && count($peers) === 1);
        $record = $store->previewReceipt('starclock_preview_' . hash('sha256', WP_HOME . '|' . $token));
        $check('Uncertain receipt remains reserved', json_decode($record, true, 512, JSON_THROW_ON_ERROR)['state'] === 'reserved');
    } else {
        $check('Invalid grant stopped before transport', $rejects(static fn() => SinglePreview::send($token)) && !$peers);
    }
    $check('No plan template list or queue change', $before === [$counts(), $store->plans(), wp_next_scheduled(Plugin::HOOK)]);
} finally {
    remove_filter('mailpoet_mailer_smtp_instance', $inject, PHP_INT_MAX);
    foreach ($peers as $peer) { fclose($peer); }
    foreach ($prior as $name => $value) {
        $value === null ? $settings->delete($name) : $settings->set($name, $value);
    }
    wp_set_current_user($originalUser);
}
echo wp_json_encode(['checks' => $checks, 'network' => 'denied', 'endpoint' => 'unnamed local socket pair'], JSON_THROW_ON_ERROR);
