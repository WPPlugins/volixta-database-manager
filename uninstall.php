<?php
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

/**
 * Volixta Database Manager does not create database tables and must never
 * delete data merely because that data was viewed/edited through the plugin.
 * Uninstall removes only Volixta-owned settings and scheduled events.
 */
function volixta_dbm_uninstall_current_site(): void {
    wp_clear_scheduled_hook('volixta_dbm_cleanup_event');
    wp_clear_scheduled_hook('volixta_dbm_cleanup_continue_event');
    delete_transient('volixta_dbm_cleanup_lock');
    delete_option('volixta_dbm_cleanup_run_lock');
    delete_option('volixta_dbm_cleanup_history');
    delete_option('volixta_dbm_cleanup_last_status');

    foreach ([
        'volixta_dbm_version',
        'volixta_dbm_rows_per_page',
        'volixta_dbm_cleanup_settings',
        'volixta_dbm_media_report_exclusions',
        'volixta_dbm_cleanup_last_run',
        'volixta_dbm_interface_mode',
        'volixta_dbm_setup_completed',
        'volixta_dbm_setup_completed_version',
        'volixta_dbm_setup_wizard_seen',
        'volixta_dbm_setup_wizard_pending',
        'volixta_dbm_review_activated_at',
        'volixta_dbm_review_dismissed',
        'volixta_dbm_review_completed',
        'volixta_dbm_review_remind_at',
    ] as $option_name) {
        delete_option($option_name);
    }
}

if (!is_multisite()) {
    volixta_dbm_uninstall_current_site();
    return;
}

// Clean Volixta-owned per-site state across the network in bounded batches.
$volixta_dbm_offset = 0;
$volixta_dbm_batch_size = 100;
do {
    $volixta_dbm_site_ids = get_sites([
        'fields' => 'ids',
        'number' => $volixta_dbm_batch_size,
        'offset' => $volixta_dbm_offset,
        'orderby' => 'id',
        'order' => 'ASC',
    ]);

    if (!$volixta_dbm_site_ids) break;

    foreach ($volixta_dbm_site_ids as $volixta_dbm_site_id) {
        switch_to_blog((int) $volixta_dbm_site_id);
        volixta_dbm_uninstall_current_site();
        restore_current_blog();
    }

    $volixta_dbm_offset += count($volixta_dbm_site_ids);
} while (count($volixta_dbm_site_ids) === $volixta_dbm_batch_size);
