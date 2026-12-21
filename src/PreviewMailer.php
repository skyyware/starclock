<?php
declare(strict_types=1);

namespace Starclock;

use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;

final class PreviewMailer extends PHPMailer
{
    public ?string $acceptedId = null;
    private bool $started = false;

    public function __construct(private string $allowed, private \Closure $check)
    {
        parent::__construct(true);
    }

    public function postSend()
    {
        $headers = explode("\r\n\r\n", $this->getSentMIMEMessage(), 2)[0];
        $id = $this->getLastMessageID();
        if ($this->started || $this->Mailer !== 'smtp' || $this->getToAddresses() !== [[$this->allowed, '']]
            || $this->Subject !== SinglePreview::SUBJECT || $this->Body !== SinglePreview::BODY
            || $this->AltBody !== '' || $this->ContentType !== 'text/plain' || $this->getAttachments()
            || $this->getCcAddresses() || $this->getBccAddresses() || $this->SingleTo
            || array_keys($this->getAllRecipientAddresses()) !== [strtolower($this->allowed)]
            || preg_match('/^(?:cc:|bcc:|resent-|apparently-to:|delivered-to:|x-original-to:)/im', $headers)
            || preg_match_all('/^To:[ \t]*([^\r\n]+)/im', $headers, $tos) !== 1 || $tos[1][0] !== $this->allowed
            || !preg_match('/\A<[^<>\s@]+@[^<>\s@]+>\z/D', $id)
            || preg_match_all('/^Message-ID:[ \t]*([^\r\n]+)/im', $headers, $ids) !== 1 || $ids[1][0] !== $id) {
            throw new RuntimeException('Einzeltest vor Übergabe gestoppt: Empfänger, Umschlag oder Message-ID nicht eindeutig.');
        }
        $this->started = true;
        ($this->check)();
        if (!parent::postSend()) {
            throw new RuntimeException('Keine bestätigte SMTP-Annahme. Nicht erneut senden.');
        }
        $this->acceptedId = $id;
        return true;
    }
}
