<?php
declare(strict_types=1);

namespace Starclock;

use MailPoet\DI\ContainerWrapper;
use MailPoet\Mailer\MailerFactory;
use MailPoet\Mailer\Methods\Common\RecipientRefusalSMTP;
use MailPoet\Settings\SettingsController;
use MailPoet\Subscription\Blacklist;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use RuntimeException;

final class SinglePreview
{
    public const SUBJECT = 'Starclock SMTP-Test – kein Kundenversand';
    public const BODY = 'Interner Zustelltest für Starclock. Keine Aktion nötig.';

    private static function authorize(): void
    {
        if (PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI || !Admin::authorized()) {
            throw new RuntimeException('Der Einzeltest erfordert WP-CLI mit berechtigtem Benutzer.');
        }
    }

    public static function inspect(): array
    {
        self::authorize();
        if (!class_exists(ContainerWrapper::class) || !method_exists(MailerFactory::class, 'buildMailer')) {
            throw new RuntimeException('Der native MailPoet-Transport ist nicht verfügbar.');
        }
        $settings = ContainerWrapper::getInstance()->get(SettingsController::class);
        $mta = $settings->get('mta');
        if (!is_array($mta) || ($mta['method'] ?? null) !== 'SMTP') {
            throw new RuntimeException('Der Einzeltest erfordert den eingerichteten MailPoet-SMTP-Weg. Kein Ersatzversand.');
        }
        $route = array_intersect_key($mta, array_flip(['method', 'host', 'port', 'encryption', 'authentication']));
        $fingerprint = hash('sha256', wp_json_encode([self::SUBJECT, self::BODY, $route, $settings->get('sender'),
            $settings->get('reply_to'), $settings->get('bounce.address')], JSON_THROW_ON_ERROR));
        return ['subject' => self::SUBJECT, 'text' => self::BODY, 'fingerprint' => $fingerprint, 'sent' => false];
    }

    private static function recipient(string $to): void
    {
        global $wpdb;
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !is_email($to) || preg_match('/[\s,;<>]/', $to)
            || (new Blacklist())->isBlacklisted($to) !== false) {
            throw new RuntimeException('Für den Einzeltest ist genau eine ungesperrte Adresse erforderlich.');
        }
        $q = $wpdb->prepare("SELECT (BINARY status='subscribed' AND deleted_at IS NULL AND confirmed_at IS NOT NULL AND YEAR(confirmed_at)>0
            AND MONTH(confirmed_at)>0 AND DAYOFMONTH(confirmed_at)>0 AND confirmed_at<=UTC_TIMESTAMP()) AS eligible FROM {$wpdb->prefix}mailpoet_subscribers WHERE email=%s", $to);
        $rows = $wpdb->query($q);
        if ($wpdb->last_error !== '' || $wpdb->last_query !== $q || !in_array($rows, [0,1], true)
            || ($rows === 1 && (string)$wpdb->get_var() !== '1')) {
            throw new RuntimeException('Der vorhandene Testkontakt ist nicht bestätigt oder nicht aktiv.');
        }
    }

    public static function send(string $approval): array
    {
        $info = self::inspect();
        $grant = defined('STARCLOCK_MAILPOET_TEST') ? STARCLOCK_MAILPOET_TEST : null;
        if (!is_array($grant) || ($grant['site'] ?? null) !== untrailingslashit(home_url())
            || ($grant['fingerprint'] ?? null) !== $info['fingerprint'] || !is_int($grant['expires_at'] ?? null)
            || $grant['expires_at'] <= time() || $grant['expires_at'] > time() + HOUR_IN_SECONDS
            || !is_string($grant['recipient'] ?? null) || !preg_match('/\A[A-Za-z0-9_-]{12,80}\z/D', $approval)
            || ($grant['approval'] ?? null) !== $approval) {
            throw new RuntimeException('Die einzelne Freigabe passt nicht zu Website, Testtext, Versandweg und Ablaufzeit.');
        }
        $to = $grant['recipient'];
        self::recipient($to);
        $store = new Store($GLOBALS['wpdb']);
        $key = 'starclock_preview_' . hash('sha256', $grant['site'] . '|' . $approval);
        if ($store->previewReceipt($key) !== null) {
            throw new RuntimeException('Diese Testfreigabe wurde bereits verwendet. Kein erneuter Versuch.');
        }
        $c = ContainerWrapper::getInstance();
        $native = $c->get(MailerFactory::class)->buildMailer();
        if ($native->mailerMethod::class !== \MailPoet\Mailer\Methods\SMTP::class) {
            throw new RuntimeException('Der eingerichtete MailPoet-Transport liefert hier keinen prüfbaren Einzelbeleg. Kein Ersatzversand.');
        }
        $php = $native->mailerMethod->mailer;
        if ($php::class !== PHPMailer::class || $php->Mailer !== 'smtp' || !in_array($php->SMTPSecure, ['tls','ssl'], true)
            || !$php->SMTPAuth || !in_array($php->getSMTPInstance()::class, [SMTP::class, RecipientRefusalSMTP::class], true)
            || !is_string($php->Host) || !preg_match('/\A[a-z0-9.-]+\z/iD', $php->Host)
            || ($php->SMTPOptions['ssl']['verify_peer'] ?? true) !== true
            || ($php->SMTPOptions['ssl']['verify_peer_name'] ?? true) !== true
            || !empty($php->SMTPOptions['ssl']['allow_self_signed'])
            || $php->action_function || $php->getAllRecipientAddresses() || $php->getAttachments()) {
            throw new RuntimeException('Der konfigurierte MailPoet-SMTP-Weg ist nicht eindeutig prüfbar.');
        }
        $reserved = wp_json_encode(['state' => 'reserved', 'fingerprint' => $info['fingerprint'],
            'recipient' => Audience::identity($to)], JSON_THROW_ON_ERROR);
        return $store->locked('plans', function () use ($native, $php, $to, $store, $key, $reserved, $grant, $info): array {
            foreach ($store->plans() as $plan) {
                if ($store->pending($plan['id'])) {
                    throw new RuntimeException('Der Einzeltest darf keine offene Übergabe überlappen.');
                }
            }
            require_once __DIR__ . '/PreviewMailer.php';
            $scoped = new PreviewMailer($to, static function () use ($to, $store, $key, $reserved, $info, $grant): void {
                self::recipient($to);
                if (time() >= $grant['expires_at'] || self::inspect()['fingerprint'] !== $info['fingerprint'] || $store->previewReceipt($key) !== $reserved) {
                    throw new RuntimeException('Die Testfreigabe hat sich vor der Übergabe geändert.');
                }
                $store->lockedConnection();
            });
            foreach (get_object_vars($php) as $property => $value) {
                $scoped->$property = $value;
            }
            $scoped->SMTPKeepAlive = false;
            $scoped->SMTPDebug = 0;
            $scoped->setSMTPInstance($php->getSMTPInstance());
            $native->mailerMethod->mailer = $scoped;
            $store->previewWrite($key, null, $reserved);
            try {
                $result = $native->send(['subject' => self::SUBJECT, 'body' => ['text' => self::BODY]], $to);
            } finally {
                $scoped->smtpClose();
            }
            if (($result['response'] ?? null) !== true || !$scoped->acceptedId) {
                throw new RuntimeException('Die native Vorschau hat keine eindeutige Annahme mit Message-ID bestätigt.');
            }
            $receipt = ['state' => 'accepted', 'message_id' => $scoped->acceptedId];
            $store->previewWrite($key, $reserved, wp_json_encode($receipt + json_decode($reserved, true, 512, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR));
            return $receipt;
        });
    }
}
