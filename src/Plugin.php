<?php
declare(strict_types=1);

namespace Starclock;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class Plugin
{
    public const HOOK = 'starclock_tick';

    public static function engine(): Engine
    {
        $valid = ['mailpoet' => new QueueAdapter()];
        $adapters = apply_filters('starclock_adapters', $valid);
        foreach ($adapters as $key => $adapter) {
            if ($key !== 'mailpoet' && $adapter instanceof Adapter && $key === $adapter->id() && preg_match('/^[a-z][a-z0-9_-]{0,39}$/D', $key)) {
                $valid[$key] = $adapter;
            }
        }
        return new Engine(new Store($GLOBALS['wpdb']), $valid, untrailingslashit(home_url()),
            wp_get_environment_type() === 'production' || (defined('STARCLOCK_ALLOW_NONPRODUCTION') && STARCLOCK_ALLOW_NONPRODUCTION),
            wp_get_environment_type() === 'production');
    }

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public static function activate(bool $networkWide = false): void
    {
        if ($networkWide) {
            wp_die(esc_html__('Starclock bitte einzeln pro Website aktivieren.', 'starclock'));
        }
        (new Store($GLOBALS['wpdb']))->install();
    }

    public static function deactivate(): void
    {
        try {
            self::engine()->deactivate();
            wp_clear_scheduled_hook(self::HOOK);
        } catch (Throwable $error) {
            wp_die(esc_html($error->getMessage()), esc_html__('Offene MailPoet-Läufe prüfen', 'starclock'), ['back_link' => true]);
        }
    }

    public static function syncCron(Engine $engine): void
    {
        $active = array_filter($engine->store->plans(), static fn(array $plan): bool => in_array($plan['status'], ['active', 'needs_review'], true));
        if (!$active) {
            wp_clear_scheduled_hook(self::HOOK);
        } elseif (!wp_next_scheduled(self::HOOK)) {
            $result = wp_schedule_event(time() + 60, 'starclock_minute', self::HOOK, [], true);
            if (is_wp_error($result)) {
                throw new \RuntimeException('Der WordPress-Takt konnte nicht eingerichtet werden. Bitte die Website-Konfiguration prüfen.');
            }
        }
    }

    public static function ensureCron(): void
    {
        try {
            self::syncCron(self::engine());
        } catch (Throwable $error) {
            update_option('starclock_tick_error', sanitize_text_field($error->getMessage()), false);
        }
    }

    public static function boot(string $file): void
    {
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('starclock preview', static function (array $args, array $opts): void {
                try {
                    if ($args || array_diff(array_keys($opts), ['confirm'])) {
                        throw new \RuntimeException('Der technische Einzeltest übernimmt weder Vorlage noch Empfänger aus der Befehlszeile.');
                    }
                    require_once __DIR__ . '/SinglePreview.php';
                    $result = array_key_exists('confirm', $opts) ? SinglePreview::send((string)$opts['confirm']) : SinglePreview::inspect();
                    \WP_CLI::line(wp_json_encode($result, JSON_THROW_ON_ERROR));
                } catch (Throwable $error) {
                    \WP_CLI::error($error instanceof \RuntimeException && str_starts_with($error->getFile(), __DIR__ . '/') ? $error->getMessage() : 'Einzeltest nicht bestätigt. Keine automatische Wiederholung.');
                }
            });
        }
        add_filter('cron_schedules', static function (array $schedules): array {
            $schedules['starclock_minute'] = ['interval' => 60, 'display' => 'Starclock: jede Minute'];
            return $schedules;
        });
        add_action('init', static function (): void {
            if ((int)get_option('starclock_schema') < 2) {
                (new Store($GLOBALS['wpdb']))->install();
            }
        }, 1);
        add_action('init', [self::class, 'ensureCron']);
        add_filter('site_status_tests', static function (array $tests): array {
            $tests['direct']['starclock'] = ['label' => 'Starclock-Zeitpläne',
                'test' => static fn(): array => (new Diagnostics(self::engine()))->siteHealth()];
            return $tests;
        });
        add_action(self::HOOK, static function (): void {
            try {
                $engine = self::engine();
                $outcomes = $engine->tick(self::now());
                update_option('starclock_last_tick', time(), false);
                $errors = array_column(array_filter($outcomes, static fn(array $run): bool => $run['state'] === 'needs_review'), 'message');
                foreach ($engine->store->plans() as $plan) {
                    if ($plan['status'] === 'needs_review') {
                        $errors[] = $plan['notice'] ?? 'Ein Zeitplan benötigt eine Prüfung.';
                    }
                }
                if ($errors) {
                    update_option('starclock_tick_error', sanitize_text_field(implode(' ', array_unique($errors))), false);
                } else {
                    delete_option('starclock_tick_error');
                }
                self::syncCron($engine);
            } catch (Throwable $error) {
                update_option('starclock_tick_error', sanitize_text_field($error->getMessage()), false);
            }
        });
        foreach (['mailpoet_cron_worker_sending_queue_batch_size', 'mailpoet_cron_worker_sending_queue_templated_batch_size'] as $hook) {
            add_filter($hook, [QueueAdapter::class, 'workerBatchSize'], PHP_INT_MAX);
        }
        add_filter('mailpoet_sending_queue_subscribers_to_process', static function (array $subscribers, $newsletter, $task): array {
            return self::engine()->queueRecipients($subscribers, (int)$newsletter->getId(), $task, self::now());
        }, PHP_INT_MAX, 3);
        if (is_admin()) {
            (new Admin(self::engine(), $file))->hooks();
            add_action('admin_notices', [new Diagnostics(self::engine()), 'notice']);
        }
    }
}
