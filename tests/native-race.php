<?php
declare(strict_types=1);

require_once __DIR__ . '/isolation.php';
starclock_require_isolation();
require_once __DIR__ . '/../src/load.php';

use Starclock\{Engine, Plugin, Store};

$store = new Store($GLOBALS['wpdb']);
$engine = new Engine($store, Plugin::engine()->adapters(), WP_HOME, true);
$plan = $store->plan((int)getenv('STARCLOCK_NATIVE_PLAN'));
$when = new DateTimeImmutable('2029-01-22 18:30 Europe/Berlin');
$phase = getenv('STARCLOCK_NATIVE_PHASE');
if ($phase === 'arm') {
    foreach (['review','enable'] as $step) {
        $plan = $engine->action($plan['id'], $plan['revision'], $step, $when->modify('-1 minute'));
    }
    echo wp_json_encode(['active'=>$plan['status'] === 'active']);
} elseif ($phase === 'tick') {
    try { $engine->tick($when); } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'gerade verarbeitet')) { throw $error; }
    }
    echo '{}';
} elseif ($phase === 'verify') {
    $latest = $store->history($plan['id'])[0];
    $runs = $store->pending($plan['id']);
    $ok = $latest['occurrence'] === '2029-01-22' && $latest['state'] === 'queued' && count($runs) === 1
        && $latest['id'] === $runs[0]['id'] && $engine->permits('mailpoet', $latest['external_id'], $when)
        && $engine->adapter('mailpoet')->taskMatches($latest['external_id'], $latest['receipt'])
        && $engine->tick($when) === [];
    $engine->action($plan['id'], $plan['revision'], 'pause', $when);
    echo wp_json_encode(['checks'=>['Eight ticks produce one authorized native task'=>$ok, 'Concurrent task closed without sending'=>!$store->pending($plan['id'])]]);
} else {
    throw new RuntimeException('Unknown test phase');
}
