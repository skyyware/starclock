<?php
declare(strict_types=1);

require_once __DIR__ . '/isolation.php';
starclock_require_isolation();
require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';

final class StarclockCapture extends \PHPMailer\PHPMailer\SMTP
{
    public array $messages = [];
    public ?Closure $after = null;
    private array $envelope = [];

    private function check(string $address): void
    {
        if (!preg_match('/\Atest-starclock-[a-z0-9]+(?:-[a-z0-9]+)*@stage\.dev\z/', $address)) {
            throw new RuntimeException('Rejected by capture');
        }
    }

    public function mail($from)
    {
        $this->check($from);
        if ($this->envelope) {
            throw new RuntimeException('Multiple senders');
        }
        $this->envelope = ['from' => $from];
        return true;
    }

    public function recipient($address, $dsn = '')
    {
        $this->check($address);
        if (count($this->envelope) !== 1) {
            throw new RuntimeException('Unexpected envelope recipient');
        }
        $this->envelope['to'] = $address;
        return true;
    }

    public function data($msg_data)
    {
        $headers = explode("\r\n\r\n", $msg_data, 2)[0];
        if (preg_match('/^(?:cc|bcc|resent-[^:]+):/im', $headers)
            || preg_match_all('/^To: ([^\r\n]+)/im', $headers, $matches) !== 1
            || $matches[1][0] !== $this->envelope['to']) {
            throw new RuntimeException('Unexpected MIME headers');
        }
        $this->messages[] = $this->envelope + ['mime' => $msg_data];
        $this->envelope = [];
        if ($this->after) {
            ($this->after)();
        }
        return true;
    }
}
