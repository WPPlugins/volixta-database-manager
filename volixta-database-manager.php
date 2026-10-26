<?php
/**
 * Plugin Name: Volixta Database Manager
 * Description: A focused, modern WordPress database workspace for browsing, filtering, editing and maintaining database tables and options.
 * Version: 1.1.0
 * Author: HELLO SITE LLC
 * Text Domain: volixta-database-manager
 * Domain Path: /languages
 * License: GPLv2 or later
 * Requires at least: 6.2
 * Requires PHP: 8.0
 */

if (!defined('ABSPATH')) exit;

define('VOLIXTA_DBM_VERSION', '1.1.0');
define('VOLIXTA_DBM_FILE', __FILE__);
define('VOLIXTA_DBM_PATH', plugin_dir_path(__FILE__));
define('VOLIXTA_DBM_URL', plugin_dir_url(__FILE__));
define('VOLIXTA_DBM_REST_NAMESPACE', 'volixta-database/v1');

/**
 * Database-wide access is intentionally stricter on Multisite.
 * A sub-site administrator must never be able to browse or mutate tables
 * belonging to other sites in the same database.
 */
function volixta_dbm_required_capability(): string {
    return is_multisite() ? 'manage_network_options' : 'manage_options';
}

function volixta_dbm_user_can_manage_database(): bool {
    if (is_multisite() && !is_super_admin()) {
        return false;
    }
    return current_user_can(volixta_dbm_required_capability());
}

function volixta_dbm_asset_version(string $relative_path): string {
    $path = VOLIXTA_DBM_PATH . ltrim($relative_path, '/');
    $mtime = is_file($path) ? (int) filemtime($path) : 0;
    return $mtime > 0 ? VOLIXTA_DBM_VERSION . '.' . $mtime : VOLIXTA_DBM_VERSION;
}

require_once VOLIXTA_DBM_PATH . 'includes/class-volixta-database-manager-db.php';
require_once VOLIXTA_DBM_PATH . 'includes/class-volixta-database-manager-insights.php';
require_once VOLIXTA_DBM_PATH . 'includes/class-volixta-database-manager-rest.php';
require_once VOLIXTA_DBM_PATH . 'includes/class-volixta-database-manager-admin.php';
require_once VOLIXTA_DBM_PATH . 'includes/class-volixta-database-manager-review.php';
require_once VOLIXTA_DBM_PATH . 'includes/class-volixta-database-manager-setup-wizard.php';

final class Volixta_Database_Manager {
    public static function init(): void {
        add_action('admin_menu', ['Volixta_Database_Manager_Admin', 'register_menu']);
        add_action('admin_menu', ['Volixta_Database_Manager_Setup_Wizard', 'register_page']);
        add_action('admin_enqueue_scripts', ['Volixta_Database_Manager_Admin', 'enqueue']);
        add_action('admin_enqueue_scripts', ['Volixta_Database_Manager_Setup_Wizard', 'enqueue']);
        add_action('wp_dashboard_setup', ['Volixta_Database_Manager_Admin', 'register_dashboard_widget']);
        add_action('admin_head', ['Volixta_Database_Manager_Admin', 'suppress_external_notices'], PHP_INT_MAX - 1);
        add_filter('admin_body_class', ['Volixta_Database_Manager_Admin', 'admin_body_class']);
        add_filter('admin_body_class', ['Volixta_Database_Manager_Setup_Wizard', 'admin_body_class']);
        add_action('admin_head', ['Volixta_Database_Manager_Setup_Wizard', 'suppress_external_notices'], PHP_INT_MAX);
        add_action('rest_api_init', ['Volixta_Database_Manager_REST', 'register_routes']);
        add_action('admin_init', ['Volixta_Database_Manager_Setup_Wizard', 'handle_request'], 5);
        add_action('admin_init', ['Volixta_Database_Manager_Setup_Wizard', 'maybe_redirect'], 20);
        add_action('admin_post_volixta_dbm_save_settings', ['Volixta_Database_Manager_Admin', 'handle_settings_save']);
        add_action('wp_ajax_volixta_dbm_review_prompt', ['Volixta_Database_Manager_Review', 'handle_ajax']);
        add_filter('cron_schedules', [__CLASS__, 'cron_schedules']);
        add_action('volixta_dbm_cleanup_event', [__CLASS__, 'run_scheduled_cleanup']);
        add_action('volixta_dbm_cleanup_continue_event', [__CLASS__, 'run_scheduled_cleanup']);
    }

    public static function ensure_migrations(): void {
        $stored_version = (string) get_option('volixta_dbm_version', '');

        // The first public release is initialized exclusively by the activation hook.
        // This migration path is reserved for future published updates.
        if ($stored_version === '' || version_compare($stored_version, VOLIXTA_DBM_VERSION, '>=')) return;

        add_option('volixta_dbm_interface_mode', 'immersive', '', false);
        Volixta_Database_Manager_Review::ensure_state();
        update_option('volixta_dbm_version', VOLIXTA_DBM_VERSION, false);
    }

    public static function cron_schedules(array $schedules): array {
        if (!isset($schedules['monthly'])) {
            $schedules['monthly'] = [
                'interval' => 30 * DAY_IN_SECONDS,
                'display' => __('Once monthly', 'volixta-database-manager'),
            ];
        }
        return $schedules;
    }

    public static function sync_cleanup_schedule(?array $settings = null): void {
        $settings ??= (new Volixta_Database_Manager_DB())->get_cleanup_settings();
        $enabled = !empty($settings['automatic_enabled']);
        $frequency = in_array((string) ($settings['frequency'] ?? ''), ['daily', 'weekly', 'monthly'], true)
            ? (string) $settings['frequency']
            : 'weekly';

        $current = wp_get_scheduled_event('volixta_dbm_cleanup_event');
        if (!$enabled) {
            wp_clear_scheduled_hook('volixta_dbm_cleanup_event');
            wp_clear_scheduled_hook('volixta_dbm_cleanup_continue_event');
            return;
        }

        if ($current && isset($current->schedule) && $current->schedule === $frequency) return;
        wp_clear_scheduled_hook('volixta_dbm_cleanup_event');
        $delay = match ($frequency) {
            'daily' => DAY_IN_SECONDS,
            'monthly' => 30 * DAY_IN_SECONDS,
            default => WEEK_IN_SECONDS,
        };
        wp_schedule_event(time() + $delay, $frequency, 'volixta_dbm_cleanup_event');
    }

    /**
     * An option name is unique in MySQL, unlike a transient check-then-set.
     * Use compare-and-delete when replacing an expired owner to avoid deleting
     * a new owner's lock if two cron requests arrive together.
     */
    private static function acquire_cleanup_lock(): string|false {
        global $wpdb;
        $key = 'volixta_dbm_cleanup_run_lock';
        $token = wp_generate_uuid4();
        $new_value = ['token' => $token, 'expires' => time() + (15 * MINUTE_IN_SECONDS)];
        if (add_option('volixta_dbm_cleanup_run_lock', $new_value, '', false)) return $token;

        $old = get_option('volixta_dbm_cleanup_run_lock', null);
        if (!is_array($old) || (int) ($old['expires'] ?? 0) >= time()) return false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Compare-and-delete is required to avoid removing a lock replaced by another cleanup process.
        $removed = $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE option_name = %s AND option_value = %s',
            $wpdb->options, $key, maybe_serialize($old)
        ));
        if ($removed !== 1) return false;
        wp_cache_delete($key, 'options');
        wp_cache_delete('notoptions', 'options');
        return add_option('volixta_dbm_cleanup_run_lock', $new_value, '', false) ? $token : false;
    }

    private static function release_cleanup_lock(string $token): void {
        global $wpdb;
        $key = 'volixta_dbm_cleanup_run_lock';
        $existing = get_option('volixta_dbm_cleanup_run_lock', null);
        if (!is_array($existing) || !hash_equals((string) ($existing['token'] ?? ''), $token)) return;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Atomically release only the lock owned by this cleanup run.
        $removed = $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE option_name = %s AND option_value = %s',
            $wpdb->options, $key, maybe_serialize($existing)
        ));
        if ($removed === 1) {
            wp_cache_delete($key, 'options');
            wp_cache_delete('notoptions', 'options');
        }
    }

    /** Keep a small, credential-free history for admin diagnostics. */
    private static function log_scheduled_cleanup(array $entry): void {
        $entry = array_merge(['time' => time(), 'status' => 'unknown', 'deleted' => 0, 'categories' => [], 'message' => ''], $entry);
        $history = get_option('volixta_dbm_cleanup_history', []);
        if (!is_array($history)) $history = [];
        array_unshift($history, $entry);
        update_option('volixta_dbm_cleanup_history', array_slice($history, 0, 20), false);
        update_option('volixta_dbm_cleanup_last_status', $entry, false);
    }

    public static function run_scheduled_cleanup(): void {
        $token = self::acquire_cleanup_lock();
        if ($token === false) {
            // A continuation must not be lost just because a prior batch is running.
            if (current_filter() === 'volixta_dbm_cleanup_continue_event' && !wp_next_scheduled('volixta_dbm_cleanup_continue_event')) {
                wp_schedule_single_event(time() + (5 * MINUTE_IN_SECONDS), 'volixta_dbm_cleanup_continue_event');
            }
            return;
        }

        try {
            $result = (new Volixta_Database_Manager_DB())->run_automatic_cleanup();
            $warning = (string) ($result['warning'] ?? '');
            self::log_scheduled_cleanup([
                'status' => $warning !== '' ? 'skipped' : (!empty($result['errors']) ? 'warning' : (!empty($result['enabled']) ? 'completed' : 'disabled')),
                'deleted' => max(0, (int) ($result['deleted'] ?? 0)),
                'categories' => is_array($result['categories'] ?? null) ? $result['categories'] : [],
                'message' => $warning !== '' ? $warning : (!empty($result['errors']) ? 'Some cleanup items could not be deleted.' : ''),
            ]);
            if (!empty($result['enabled']) && !empty($result['has_more'])) {
                if (!wp_next_scheduled('volixta_dbm_cleanup_continue_event')) {
                    wp_schedule_single_event(time() + MINUTE_IN_SECONDS, 'volixta_dbm_cleanup_continue_event');
                }
            } else {
                wp_clear_scheduled_hook('volixta_dbm_cleanup_continue_event');
            }
        } catch (Throwable $e) {
            self::log_scheduled_cleanup([
                'status' => 'error',
                'message' => 'The scheduled cleanup stopped unexpectedly. Review the site error log.',
            ]);
            if (!wp_next_scheduled('volixta_dbm_cleanup_continue_event')) {
                wp_schedule_single_event(time() + (5 * MINUTE_IN_SECONDS), 'volixta_dbm_cleanup_continue_event');
            }
            /** Fires when an automatic database cleanup pass fails. */
            do_action('volixta_dbm_cleanup_failed', $e);
        } finally {
            self::release_cleanup_lock($token);
        }
    }

    public static function activate(): void {
        if (version_compare(PHP_VERSION, '8.0', '<')) {
            wp_die(esc_html__('Volixta Database Manager requires PHP 8.0 or newer.', 'volixta-database-manager'));
        }
        update_option('volixta_dbm_version', VOLIXTA_DBM_VERSION, false);
        add_option('volixta_dbm_rows_per_page', 50, '', false);
        add_option('volixta_dbm_interface_mode', 'immersive', '', false);
        Volixta_Database_Manager_Review::ensure_state();
        add_option('volixta_dbm_setup_completed', 0, '', false);
        add_option('volixta_dbm_setup_wizard_seen', 0, '', false);
        add_option('volixta_dbm_cleanup_settings', [
            'revision_keep' => 5,
            'revision_days' => 30,
            'auto_draft_days' => 7,
            'trash_days' => 30,
            'automatic_enabled' => false,
            'frequency' => 'weekly',
        ], '', false);
        if (!get_option('volixta_dbm_setup_completed', false) && !get_option('volixta_dbm_setup_wizard_seen', false)) {
            update_option('volixta_dbm_setup_wizard_pending', 1, false);
        } else {
            delete_option('volixta_dbm_setup_wizard_pending');
        }
        self::sync_cleanup_schedule();
    }

    public static function deactivate(): void {
        wp_clear_scheduled_hook('volixta_dbm_cleanup_event');
        wp_clear_scheduled_hook('volixta_dbm_cleanup_continue_event');
        delete_transient('volixta_dbm_cleanup_lock'); // Legacy pre-upgrade lock.
        delete_option('volixta_dbm_cleanup_run_lock');
    }
}

add_action('plugins_loaded', ['Volixta_Database_Manager', 'ensure_migrations'], 5);
register_activation_hook(__FILE__, ['Volixta_Database_Manager', 'activate']);
register_deactivation_hook(__FILE__, ['Volixta_Database_Manager', 'deactivate']);
Volixta_Database_Manager::init();
