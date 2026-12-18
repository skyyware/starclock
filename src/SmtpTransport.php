<?php
declare(strict_types=1);

namespace Starclock;

use MailPoet\DI\ContainerWrapper;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Settings\SettingsController;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use RuntimeException;
use Throwable;

final class SmtpTransport
{
    private ?SMTP $connection = null;

    public function __construct(private readonly ?SMTP $capture = null)
    {
    }

    private function guard(): void
    {
        if ($this->capture !== null) {
            if (PHP_SAPI === 'cli' && wp_get_environment_type() === 'local'
                && defined('WP_HOME') && WP_HOME === 'http://starclock-test.invalid'
                && str_starts_with(DB_NAME, 'starclock_test_')
                && defined('DISABLE_WP_CRON') && DISABLE_WP_CRON === true && !function_exists('mail')) {
                return;
            }
            throw new RuntimeException('Der Mailfang benötigt eine isolierte Testinstallation.');
        }
        if (wp_get_environment_type() !== 'production' || !defined('STARCLOCK_SMTP_ENABLED')
            || STARCLOCK_SMTP_ENABLED !== true || !str_starts_with(home_url(), 'https://')
            || str_starts_with(DB_NAME, 'starclock_test_')) {
            throw new RuntimeException('Der direkte SMTP-Versand ist für diese Installation gesperrt.');
        }
    }

    public function checkAddress(string $address): void
    {
        if (!is_email($address) || !filter_var($address, FILTER_VALIDATE_EMAIL)
            || preg_match('/[\s,;<>]/', $address)
            || ($this->capture && !preg_match('/\Atest-starclock-[a-z0-9]+(?:-[a-z0-9]+)*@stage\.dev\z/', $address))) {
            throw new RuntimeException('Die Adresse ist für diesen Versandweg nicht zugelassen.');
        }
    }

    private function config(NewsletterEntity $mail): array
    {
        $this->guard();
        $settings = ContainerWrapper::getInstance()->get(SettingsController::class);
        $config = $settings->get('mta');
        if (!is_array($config) || ($config['method'] ?? null) !== 'SMTP'
            || !is_string($config['host'] ?? null) || !filter_var($config['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !filter_var($config['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])
            || !in_array($config['encryption'] ?? null, ['tls', 'ssl'], true)
            || !in_array($config['authentication'] ?? null, [1, '1', true], true)
            || !is_string($config['login'] ?? null) || trim($config['login']) === ''
            || !is_string($config['password'] ?? null) || $config['password'] === '') {
            throw new RuntimeException('Bitte den SMTP-Zugang mit Anmeldung und Verschlüsselung prüfen.');
        }
        $bounce = $settings->get('bounce.address');
        $config['envelope'] = $bounce === null || $bounce === false || $bounce === '' ? $mail->getSenderAddress() : $bounce;
        foreach ([$mail->getSenderAddress(), $mail->getReplyToAddress(), $config['envelope']] as $address) {
            $this->checkAddress($address);
        }
        return $config;
    }

    private function digest(array $config): string
    {
        return hash_hmac('sha256', json_encode([
            $this->capture ? 'capture-v1' : 'smtp-v1', $config['host'], (int)$config['port'],
            $config['encryption'], $config['login'], $config['envelope'],
        ], JSON_THROW_ON_ERROR), wp_salt('auth'));
    }

    public function profile(NewsletterEntity $mail): string
    {
        return $this->digest($this->config($mail));
    }

    public function deliver(NewsletterEntity $mail, string $profile, string $to, array $message, string $key, callable $reserve): bool
    {
        require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
        require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
        require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
        $config = $this->config($mail);
        if (!hash_equals($profile, $this->digest($config))) {
            throw new RuntimeException('Der geprüfte SMTP-Zugang hat sich geändert.');
        }
        $this->checkAddress($to);
        foreach ([$mail->getSenderName(), $mail->getReplyToName(), $message['subject'], $message['unsubscribe']] as $header) {
            if (preg_match('/[\x00-\x1f\x7f]/', (string)$header)) {
                throw new RuntimeException('Ungültige Kopfzeile in der Nachricht.');
            }
        }
        $mime = new PHPMailer(true);
        $mime->isSMTP();
        $mime->Host = $config['host'];
        $mime->Port = (int)$config['port'];
        $mime->SMTPAuth = true;
        $mime->Username = $config['login'];
        $mime->Password = $config['password'];
        $mime->SMTPSecure = $config['encryption'];
        $mime->Timeout = 8;
        $mime->CharSet = 'UTF-8';
        $mime->Encoding = 'quoted-printable';
        $mime->XMailer = ' ';
        $mime->setFrom($mail->getSenderAddress(), (string)$mail->getSenderName(), false);
        $mime->Sender = $config['envelope'];
        $mime->addReplyTo($mail->getReplyToAddress(), (string)$mail->getReplyToName());
        $mime->addAddress($to);
        $mime->MessageID = '<' . hash('sha256', $key) . '@' . explode('@', $mime->From)[1] . '>';
        $mime->Subject = $message['subject'];
        $mime->isHTML();
        $mime->Body = $message['html'];
        $mime->AltBody = $message['text'];
        $mime->addCustomHeader('List-Unsubscribe', '<' . $message['unsubscribe'] . '>');
        $mime->addCustomHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        if (!$mime->preSend()) {
            throw new RuntimeException('Die Nachricht konnte nicht vorbereitet werden.');
        }
        $data = $mime->getSentMIMEMessage();
        if (!$this->connection) {
            if ($this->capture) {
                $this->connection = $this->capture;
            } else {
                if (!$mime->smtpConnect()) {
                    throw new RuntimeException('Der SMTP-Zugang ist nicht erreichbar.');
                }
                $this->connection = $mime->getSMTPInstance();
                $mime->SMTPKeepAlive = false;
                $mime->setSMTPInstance(new SMTP());
            }
        }
        if (!$reserve()) {
            return false;
        }
        $this->guard();
        $this->assertEnvelope($mime, $to, $config['envelope'], $data);
        try {
            if (!$this->connection->mail($config['envelope']) || !$this->connection->recipient($to)
                || !$this->connection->data($data)) {
                throw new RuntimeException();
            }
        } catch (Throwable) {
            throw new RuntimeException('SMTP-Annahme unklar. Bitte den Lauf prüfen. Keine automatische Wiederholung.');
        }
        return true;
    }

    private function assertEnvelope(PHPMailer $mime, string $to, string $sender, string $data): void
    {
        $this->checkAddress($to);
        $this->checkAddress($sender);
        $headers = explode("\r\n\r\n", $data, 2)[0];
        if ($mime->Sender !== $sender || $mime->getToAddresses() !== [[$to, '']]
            || $mime->getCcAddresses() || $mime->getBccAddresses()
            || array_keys($mime->getAllRecipientAddresses()) !== [strtolower($to)]
            || preg_match('/^(?:resent-|cc:|bcc:|apparently-to:)/im', $headers)
            || preg_match_all('/^To:\s*([^\r\n]+)/im', $headers, $matches) !== 1 || $matches[1][0] !== $to) {
            throw new RuntimeException('Der SMTP-Umschlag stimmt nicht mit der Freigabe überein.');
        }
    }

    public function close(): void
    {
        if ($this->connection && !$this->capture) {
            $this->connection->close();
        }
        $this->connection = null;
    }
}
