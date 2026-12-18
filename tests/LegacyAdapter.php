<?php
declare(strict_types=1);

namespace Starclock;

use MailPoet\API\JSON\SuccessResponse;
use MailPoet\API\JSON\v1\SendingQueue;
use MailPoet\DI\ContainerWrapper;
use MailPoet\Newsletter\Sending\ScheduledTasksRepository;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Newsletter\NewsletterSaveController;
use MailPoet\Newsletter\NewslettersRepository;
use RuntimeException;

require_once __DIR__ . '/isolation.php';
\starclock_require_isolation();

final class LegacyAdapter extends MailPoetAdapter implements Adapter
{
    public function inspect(int $templateId, bool $requireDraft = true): array
    {
        return $this->metadata($this->mail($templateId), $requireDraft);
    }

    public function duplicate(int $templateId): int
    {
        $master = $this->mail($templateId);
        $save = $this->service(NewsletterSaveController::class);
        $copy = $save->duplicate($master);
        $copy = $save->save(['id' => $copy->getId(), 'subject' => $master->getSubject()]);
        return (int)$copy->getId();
    }

    public function enqueue(int $copyId): string
    {
        $response = $this->service(SendingQueue::class)->add(['newsletter_id' => $copyId]);
        if (!$response instanceof SuccessResponse) {
            throw new RuntimeException('MailPoet hat die Übergabe nicht bestätigt. Den Lauf in MailPoet prüfen; er wird nicht automatisch wiederholt.');
        }
        $queue = $this->mail($copyId)->getLatestQueue();
        if (!$queue || !$queue->getTask()) {
            throw new RuntimeException('Der MailPoet-Versandbeleg fehlt. Den Lauf manuell prüfen.');
        }
        return (string)$queue->getTask()->getId();
    }
}
