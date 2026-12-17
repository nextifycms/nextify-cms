<?php
/**
 * Nextify CMS Background Worker
 *
 * @package NextifyCMS
 * @version 2.3.0
 *
 * Supports CLI and authenticated HTTP execution.
 */

declare(strict_types=1);

$is_cli = PHP_SAPI === 'cli';
$forceCounter = $is_cli && in_array('--force-counter', $_SERVER['argv'] ?? [], true);
$counterOnly = $is_cli && in_array('--counter-only', $_SERVER['argv'] ?? [], true);

if (!$is_cli) {
    ob_start();
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
}

$failed = false;

function nx_cron_log(string $message, bool $error = false): void
{
    if (PHP_SAPI === 'cli' && $error) {
        fwrite(STDERR, $message . PHP_EOL);
    } else {
        echo $message . PHP_EOL;
    }
}

try {

    // =============================================
    // LOAD CONFIGURATION
    // =============================================

    require_once __DIR__ . '/nx-config.php';

    // =============================================
    // SECURE HTTP EXECUTION
    // =============================================

    if (!$is_cli) {

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            http_response_code(405);
            exit('HTTP cron requires POST.');
        }

        $expected_key = defined('NX_CRON_KEY')
            ? (string) NX_CRON_KEY
            : '';

        $provided_key =
            $_SERVER['HTTP_X_NEXTIFY_CRON_KEY'] ?? '';

        if (
            strlen($expected_key) < 32 ||
            !is_string($provided_key) ||
            !hash_equals($expected_key, $provided_key)
        ) {
            http_response_code(403);
            exit('Unauthorized cron request.');
        }
    }

    // =============================================
    // LOAD NEXTIFY CORE
    // =============================================

    $settings = __DIR__ . '/nx-includes/nx-settings.php';

    if (is_file($settings)) {
        require_once $settings;
    }

    require_once __DIR__ . '/nx-includes/db.php';
    require_once __DIR__ . '/nx-includes/version.php';

    foreach ([
        'nx-includes/plugin.php',
        'nx-includes/options.php',
        'nx-admin/nx-options-loader.php'
    ] as $file) {

        if (is_file(__DIR__ . '/' . $file)) {
            require_once __DIR__ . '/' . $file;
        }
    }

    if (
        !function_exists('get_option') ||
        !function_exists('update_option')
    ) {
        throw new RuntimeException(
            'Options bootstrap unavailable.'
        );
    }



    // =============================================
    // PREVENT OVERLAPPING EXECUTION
    // =============================================

    require_once __DIR__ . '/nx-includes/nx-counter.php';
    $lock = nx_background_lock('cron');
    if ($lock === null) {
        nx_cron_log('Nextify background worker is already running.');
        exit(0);
    }

    try {

        if (is_file(__DIR__ . '/.maintenance')) {
            nx_cron_log('Maintenance active; worker skipped.');
            return;
        }
        nx_cron_log('Nextify CMS Background Worker');
        nx_cron_log('Started: ' . gmdate('c'));
        nx_cron_log('Mode: ' . ($is_cli ? 'CLI' : 'HTTP'));
        nx_cron_log('--------------------------------');

        // Remote badge discovery runs only in the authenticated background worker.
        if (!$counterOnly && function_exists('nx_menu')) {
            nx_menu()->refresh_update_badges(true);
        }
        $catalog = null;
        if (!$counterOnly) {

        // =========================================
        // AUTOMATIC PLUGIN UPDATES
        // =========================================

        try {

            $engine = __DIR__
                . '/nx-includes/nx-update-engine.php';

            if (!is_file($engine)) {
                throw new RuntimeException(
                    'Update engine unavailable.'
                );
            }

            require_once $engine;

            $auto = nxu_auto();

            if (!empty($auto)) {

                $catalog = nxu_catalog();

                foreach (array_unique($auto) as $slug) {

                    if (
                        !isset($catalog[$slug]) ||
                        !is_dir(nxu_root() . '/' . $slug)
                    ) {
                        continue;
                    }

                    try {

                        $result = nxu_update(
                            $slug,
                            $catalog
                        );

                        nx_cron_log(
                            $slug . ': ' . $result
                        );

                    } catch (Throwable $e) {

                        $failed = true;

                        error_log(
                            'Nextify update: '
                            . $slug . ': '
                            . $e->getMessage()
                        );

                        nx_cron_log(
                            $slug . ': Update failed.',
                            true
                        );
                    }
                }

            } else {

                nx_cron_log(
                    'No automatic updates enabled.'
                );
            }

        } catch (Throwable $e) {

            $failed = true;

            error_log(
                'Nextify updates: ' . $e->getMessage()
            );

            nx_cron_log(
                $is_cli
                    ? 'Updates: ' . $e->getMessage()
                    : 'Automatic update operation failed.',
                true
            );
        }

        // =========================================
        // AUTOMATIC THEME UPDATES
        // =========================================

        try {

            $engine = __DIR__
                . '/nx-includes/nx-update-engine.php';

            if (!is_file($engine)) {
                throw new RuntimeException(
                    'Update engine unavailable.'
                );
            }

            require_once $engine;

            if (
                !function_exists('nxu_theme_auto') ||
                !function_exists('nxu_theme_catalog') ||
                !function_exists('nxu_theme_root') ||
                !function_exists('nxu_theme_update')
            ) {
                throw new RuntimeException(
                    'Theme update functions unavailable.'
                );
            }

            $theme_auto = nxu_theme_auto();

            if (!empty($theme_auto)) {

                $theme_catalog = nxu_theme_catalog();

                foreach (array_unique($theme_auto) as $slug) {

                    if (
                        !nxu_slug($slug) ||
                        !isset($theme_catalog[$slug]) ||
                        !is_dir(nxu_theme_root() . '/' . $slug) ||
                        is_link(nxu_theme_root() . '/' . $slug)
                    ) {
                        continue;
                    }

                    try {

                        $result = nxu_theme_update(
                            $slug,
                            $theme_catalog
                        );

                        nx_cron_log(
                            'Theme ' . $slug . ': ' . $result
                        );

                    } catch (Throwable $e) {

                        $failed = true;

                        error_log(
                            'Nextify theme update: '
                            . $slug . ': '
                            . $e->getMessage()
                        );

                        nx_cron_log(
                            'Theme ' . $slug . ': Update failed.',
                            true
                        );
                    }
                }

            } else {

                nx_cron_log(
                    'No automatic theme updates enabled.'
                );
            }

        } catch (Throwable $e) {

            $failed = true;

            error_log(
                'Nextify theme updates: '
                . $e->getMessage()
            );

            nx_cron_log(
                $is_cli
                    ? 'Theme updates: ' . $e->getMessage()
                    : 'Automatic theme update operation failed.',
                true
            );
        }

        } // End automatic updates.

        // =========================================
        // INSTALLATION COUNTER
        // =========================================

        try {

            if (
                !defined('NX_COUNTER_ENABLED') ||
                NX_COUNTER_ENABLED === true
            ) {

                $counter = __DIR__
                    . '/nx-includes/nx-counter.php';

                if (!is_file($counter)) {
                    throw new RuntimeException(
                        'Counter module unavailable.'
                    );
                }

                require_once $counter;

                if (!function_exists('nx_counter_report')) {
                    throw new RuntimeException(
                        'Counter reporting function unavailable.'
                    );
                }

                nx_cron_log(nx_counter_report($catalog, $forceCounter));

            } else {

                nx_cron_log(
                    'Anonymous reporting disabled.'
                );
            }

        } catch (Throwable $e) {

            $failed = true;

            error_log(
                'Nextify counter: ' . $e->getMessage()
            );

            nx_cron_log(
                $is_cli
                    ? 'Counter: ' . $e->getMessage()
                    : 'Counter reporting failed.',
                true
            );
        }

        // =========================================
        // COMPLETION
        // =========================================

        nx_cron_log('--------------------------------');

        nx_cron_log(
            $failed
                ? 'Completed with errors.'
                : 'Worker completed successfully.'
        );

        nx_cron_log('Finished: ' . gmdate('c'));

    } finally {

        nx_background_unlock($lock);
    }

} catch (Throwable $e) {

    $failed = true;

    error_log(
        'Nextify cron: ' . $e->getMessage()
    );

    nx_cron_log(
        $is_cli
            ? $e->getMessage()
            : 'Background worker failed.',
        true
    );
}

if (!$is_cli && $failed && !headers_sent()) {
    http_response_code(500);
}

exit($failed ? 1 : 0);