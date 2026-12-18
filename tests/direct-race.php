<?php
declare(strict_types=1);

require_once __DIR__ . '/Capture.php';
require_once __DIR__ . '/../src/load.php';

use Starclock\{Engine, Store, MailPoetAdapter, SmtpTransport};

$store = new Store($GLOBALS['wpdb']);
$capture = new StarclockCapture();
$engine = new Engine($store, ['mailpoet' => new MailPoetAdapter(new SmtpTransport($capture))], WP_HOME, true);
$id = (int)getenv('STARCLOCK_DIRECT_PLAN');
$plan = $store->plan($id);
$now = new DateTimeImmutable('2028-05-01 18:30 Europe/Berlin');
switch (getenv('STARCLOCK_DIRECT_PHASE')) {
    case 'arm':
        foreach (['review', 'enable'] as $action) {
            $plan = $engine->action($id, $plan['revision'], $action, $now->modify('-5 minutes'));
        }
        echo json_encode(['checks' => ['arm' => $plan['status'] === 'active']]);
        break;
    case 'race':
        try {
            $engine->tick($now);
        } catch (RuntimeException $failure) {
            if (!str_contains($failure->getMessage(), 'gerade verarbeitet')) {
                throw $failure;
            }
        }
        echo json_encode(array_map(static fn($msg) => hash('sha256', $msg['to']), $capture->messages));
        break;
    case 'verify':
        $history = array_filter($store->history($id), static fn($item) => $item['occurrence'] === '2028-05-01');
        $run = reset($history);
        $checks = [
            'One occurrence across eight concurrent processes' => count($history) === 1 && $run['state'] === 'accepted',
            'Two accepted receipts, no remaining deliveries' => $run['accepted'] === 2 && !$store->pending($id),
            'Fresh worker cannot repeat the occurrence' => !$engine->tick($now) && !$capture->messages,
        ];
        $engine->action($id, $plan['revision'], 'pause', $now);
        echo json_encode(['checks' => $checks, 'passed' => count($checks)]);
        break;
    default:
        throw new RuntimeException('Unknown synthetic phase');
}
