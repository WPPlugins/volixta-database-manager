<?php
if (!defined('ABSPATH')) exit;

final class Volixta_Database_Manager_Review {
    private const ACTIVATED_AT_OPTION = 'volixta_dbm_review_activated_at';
    private const DISMISSED_OPTION = 'volixta_dbm_review_dismissed';
    private const COMPLETED_OPTION = 'volixta_dbm_review_completed';
    private const REMIND_AT_OPTION = 'volixta_dbm_review_remind_at';
    private const INITIAL_DELAY = DAY_IN_SECONDS;
    private const REMINDER_DELAY = 7 * DAY_IN_SECONDS;

    public static function ensure_state(): void {
        add_option(self::ACTIVATED_AT_OPTION, time(), '', false);
        add_option(self::COMPLETED_OPTION, 0, '', false);
    }

    public static function has_completed_review(): bool {
        return (int) get_option(self::COMPLETED_OPTION, 0) === 1;
    }

    public static function set_completed_review(bool $completed): void {
        update_option(self::COMPLETED_OPTION, $completed ? 1 : 0, false);
        if ($completed) {
            delete_option(self::REMIND_AT_OPTION);
        }
    }

    public static function review_url(): string {
        return 'https://wordpress.org/support/plugin/volixta-database-manager/reviews/#new-post';
    }

    public static function client_config(): array {
        return [
            'show' => self::can_request_review(),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('volixta_dbm_review_prompt'),
            'reviewUrl' => self::review_url(),
            'copy' => [
                'eyebrow' => __('A small favor', 'volixta-database-manager'),
                'title' => __('Enjoying Volixta Database Manager?', 'volixta-database-manager'),
                'message' => __('If Volixta makes database work easier, a quick WordPress.org review helps other WordPress users discover the plugin.', 'volixta-database-manager'),
                'review' => __('Leave a review', 'volixta-database-manager'),
                'later' => __('Remind me later', 'volixta-database-manager'),
                'dismiss' => __("Don't ask again", 'volixta-database-manager'),
                'close' => __('Close and remind me later', 'volixta-database-manager'),
            ],
        ];
    }

    public static function handle_ajax(): void {
        if (!volixta_dbm_user_can_manage_database()) {
            wp_send_json_error(['message' => __('You do not have permission to change this preference.', 'volixta-database-manager')], 403);
        }

        check_ajax_referer('volixta_dbm_review_prompt', 'nonce');

        $decision = isset($_POST['decision']) && is_scalar($_POST['decision'])
            ? sanitize_key((string) wp_unslash($_POST['decision']))
            : '';

        if ($decision === 'later') {
            update_option(self::REMIND_AT_OPTION, time() + self::REMINDER_DELAY, false);
            wp_send_json_success();
        }

        if ($decision === 'dismiss') {
            update_option(self::DISMISSED_OPTION, 1, false);
            delete_option(self::REMIND_AT_OPTION);
            wp_send_json_success();
        }

        wp_send_json_error(['message' => __('Invalid review-prompt action.', 'volixta-database-manager')], 400);
    }

    /**
     * Apply the same eligibility rules to the popup and review shortcuts.
     * The original activation timestamp survives deactivation/reactivation.
     */
    public static function can_request_review(): bool {
        if (!volixta_dbm_user_can_manage_database()) return false;
        if (!get_option('volixta_dbm_setup_completed', false)) return false;
        if ((int) get_option(self::DISMISSED_OPTION, 0) === 1) return false;
        if (self::has_completed_review()) return false;

        $activated_at = (int) get_option(self::ACTIVATED_AT_OPTION, 0);
        if ($activated_at <= 0) return false;

        $now = time();
        if ($now < ($activated_at + self::INITIAL_DELAY)) return false;

        $remind_at = (int) get_option(self::REMIND_AT_OPTION, 0);
        if ($remind_at > $now) return false;

        return true;
    }
}
