<?php
declare(strict_types=1);

require_once __DIR__ . '/isolation.php';
starclock_require_isolation();
require_once __DIR__ . '/../src/load.php';

use Starclock\Store;

global $wpdb;
$store = new Store($wpdb);
$store->install();
$lock = 'starclock_' . substr(hash('sha256', $store->plans . ':plans'), 0, 40);
$tag = 'test-starclock-db-' . bin2hex(random_bytes(6));
$plan = $store->save(['title' => $tag, 'site' => WP_HOME, 'adapter' => 'guard', 'status' => 'archived'], 0);
$run = $store->claim($plan['id'], '2030-01-01', ['adapter' => 'guard'], 'skipped');
$checks = [];
$probe = stripos($wpdb->db_server_info(), 'MariaDB') !== false ? 'SELECT @@SESSION.in_transaction' : 'SET TRANSACTION READ ONLY';
$preview = 'starclock_preview_' . hash('sha256', $tag);
$check = static function (string $name, bool $ok) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($name);
    }
    $checks[$name] = true;
};
$sql = static function (string $query) use ($wpdb): void {
    if ($wpdb->query($query) === false) {
        throw new RuntimeException('Fixture SQL failed: ' . $wpdb->last_error);
    }
};
$exercise = static function (string $label, bool $allow = false) use ($wpdb, $store, $plan, $run, $tag, $check, $preview): void {
    $key = hash('sha256', $tag . $label);
    $reserved = false;
    try {
        $store->reserve($plan, $run, $key, time());
        $reserved = true;
    } catch (RuntimeException $error) {
        if ($allow) {
            throw $error;
        }
    }
    $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$store->attempts} WHERE receipt=%s AND run_id=%d", $key, $run['id']));
    $check($label, $reserved === $allow && $wpdb->last_error === '' && (string)$count === ($allow ? '1' : '0'));
    if (!$allow) {
        $denied = false;
        try {
            $store->previewWrite($preview, null, 'reserved');
        } catch (RuntimeException) {
            $denied = true;
        }
        $check('Preview: ' . $label, $denied && $store->previewReceipt($preview) === null);
    }
};
$filtered = static function (callable $filter, callable $probe): void {
    add_filter('query', $filter, PHP_INT_MAX);
    try {
        $probe();
    } finally {
        remove_filter('query', $filter, PHP_INT_MAX);
    }
};
$beforeErrors = $wpdb->suppress_errors();
try {
    $exercise('No named lock denies reservation');
    $other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    try {
        $check('Another fixture connection owns the lock', (string)$other->get_var($other->prepare('SELECT GET_LOCK(%s,0)', $lock)) === '1');
        $exercise('Lock on another connection denies reservation');
    } finally {
        $other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        $other->close();
    }
    $store->locked('plans', static function () use ($wpdb, $store, $sql, $exercise, $filtered, $lock, $check, $probe, $preview, $plan, $run): void {
        if (getenv('STARCLOCK_TEST_WARM_CACHE') === '1') {
            $settings = $wpdb->get_row('SELECT @@query_cache_type, @@query_cache_size, @@log_bin, @@binlog_format', ARRAY_N);
            $check('Active 16 MiB query cache with MIXED binary logging', array_map('strval', $settings) === ['ON','16777216','1','MIXED']);
            $hits = static function () use ($wpdb): int {
                $n = $wpdb->get_var("SHOW GLOBAL STATUS LIKE 'Qcache_hits'", 1);
                if (!is_numeric($n) || $wpdb->last_error !== '') {
                    throw new RuntimeException('Cannot observe MariaDB query cache');
                }
                return (int)$n;
            };
            $store->previewReceipt($preview);
            $before = $hits();
            $check('Repeated preview SELECT hits the cache', $store->previewReceipt($preview) === null && $hits() > $before);
            $store->previewWrite($preview, null, 'reserved');
            $store->previewWrite($preview, 'reserved', 'accepted');
            $check('Warm preview insert and receipt update succeed', $store->previewReceipt($preview) === 'accepted');
            $check('Only the synthetic receipt was removed', $wpdb->delete($wpdb->options, ['option_name'=>$preview, 'option_value'=>'accepted']) === 1);
            $store->plan($plan['id']);
            $store->run($run['id']);
            $before = $hits();
            $check('Repeated plan and run SELECTs hit the cache', $store->plan($plan['id']) === $plan
                && $store->run($run['id']) === $run && $hits() >= $before + 2);
            $exercise('Warm weekly reservation persists once', true);
        }
        $exercise('Idle owner can persist a reservation', true);
        foreach (['READ ONLY', 'READ WRITE'] as $mode) {
            $sql('START TRANSACTION ' . $mode);
            try {
                $sql('SAVEPOINT sc_owned_probe');
                $exercise($mode . ' transaction denies reservation');
                $sql('RELEASE SAVEPOINT sc_owned_probe');
                $check($mode . ' transaction was not ended by the guard', true);
            } finally {
                $sql('ROLLBACK');
            }
        }
        $sql('SET SESSION autocommit=0');
        try {
            $exercise('Disabled autocommit denies reservation');
        } finally {
            $sql('ROLLBACK');
            $sql('SET SESSION autocommit=1');
        }
        foreach (['missing' => '', 'null' => 'SELECT NULL', 'malformed' => "SELECT '1x'"] as $kind => $reply) {
            $wpdb->get_var('SELECT CONNECTION_ID()');
            $filtered(static fn(string $q): string => str_starts_with($q, 'SELECT IF(@@SESSION.autocommit=1') ? $reply : $q,
                static fn() => $exercise('Indeterminate connection result denies reservation: ' . $kind));
        }
        foreach (['missing' => '', 'unexpected' => 'SELECT NULL', 'substituted' => 'DO 0', 'false idle' => 'SELECT 0'] as $kind => $reply) {
            $filtered(static fn(string $q): string => $q === $probe ? $reply : $q,
                static fn() => $exercise('Indeterminate transaction probe denies reservation: ' . $kind));
        }
        $exercise('Owner can reserve after refused probes', true);
        $filtered(static function (string $q) use ($wpdb, $store, $lock): string {
            if (str_starts_with($q, "INSERT IGNORE INTO {$store->attempts}")) {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
            return $q;
        }, static fn() => $exercise('Lock lost at insertion denies reservation'));
    });
    $store->locked('plans', static function () use ($wpdb, $store, $filtered, $lock, $check, $preview): void {
        $filtered(static function (string $q) use ($wpdb, $lock): string {
            if (str_starts_with($q, "INSERT IGNORE INTO {$wpdb->options}")) {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
            return $q;
        }, static function () use ($store, $check, $preview): void {
            $denied = false;
            try {
                $store->previewWrite($preview, null, 'reserved');
            } catch (RuntimeException) {
                $denied = true;
            }
            $check('Lock lost at preview insertion denies reservation', $denied && $store->previewReceipt($preview) === null);
        });
    });
} finally {
    $wpdb->suppress_errors($beforeErrors);
    $wpdb->delete($wpdb->options, ['option_name' => $preview, 'option_value' => 'reserved']);
    $wpdb->delete($wpdb->options, ['option_name' => $preview, 'option_value' => 'accepted']);
    $wpdb->delete($store->attempts, ['run_id' => $run['id']]);
    $wpdb->delete($store->runs, ['id' => $run['id'], 'plan_id' => $plan['id']]);
    $wpdb->delete($store->plans, ['id' => $plan['id'], 'status' => 'archived', 'revision' => $plan['revision']]);
}
foreach ([[$store->attempts, 'run_id', $run['id']], [$store->runs, 'id', $run['id']], [$store->plans, 'id', $plan['id']]] as [$table, $key, $id]) {
    $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE $key=%d", $id));
    $check('Removed owned fixture in ' . $table, $wpdb->last_error === '' && (string)$count === '0');
}
$check('Named lock released', (string)$wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $lock)) === '1');
$check('No synthetic preview receipt remains', $store->previewReceipt($preview) === null);
echo json_encode(['checks' => $checks, 'passed' => count($checks)]) . "\n";
