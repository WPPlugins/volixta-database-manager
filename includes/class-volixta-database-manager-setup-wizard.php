<?php
if (!defined('ABSPATH')) exit;

final class Volixta_Database_Manager_Setup_Wizard {
    private const PAGE = 'volixta-database-setup';

    private static function query(string $key, string $default = ''): string {
        $value = filter_input(INPUT_GET, $key, FILTER_UNSAFE_RAW);
        return is_scalar($value) ? sanitize_text_field((string) $value) : $default;
    }

    private static function post(string $key, string $default = ''): string {
        $value = filter_input(INPUT_POST, $key, FILTER_UNSAFE_RAW);
        return is_scalar($value) ? (string) $value : $default;
    }

    private static function is_request(): bool {
        return sanitize_key(self::query('page')) === self::PAGE;
    }

    public static function register_page(): void {
        add_submenu_page(
            null,
            __('Volixta Database Setup', 'volixta-database-manager'),
            __('Setup Wizard', 'volixta-database-manager'),
            volixta_dbm_required_capability(),
            self::PAGE,
            [__CLASS__, 'render_page']
        );
    }

    public static function admin_body_class(string $classes): string {
        if (!self::is_request() || !volixta_dbm_user_can_manage_database()) return $classes;
        $mode = Volixta_Database_Manager_Admin::interface_mode();
        return trim($classes . ' vdb-setup-screen vdb-setup-mode-' . $mode);
    }

    /**
     * Keep the setup wizard distraction-free by removing global notices only
     * on this dedicated Volixta screen. Wizard feedback remains inline.
     */
    public static function suppress_external_notices(): void {
        if (!self::is_request() || !volixta_dbm_user_can_manage_database()) {
            return;
        }

        remove_all_actions('admin_notices');
        remove_all_actions('all_admin_notices');
        remove_all_actions('user_admin_notices');
        remove_all_actions('network_admin_notices');
    }

    public static function enqueue(string $hook): void {
        if (!self::is_request() || !volixta_dbm_user_can_manage_database()) return;
        wp_enqueue_style('volixta-dbm-setup', VOLIXTA_DBM_URL . 'assets/css/setup-wizard.css', [], volixta_dbm_asset_version('assets/css/setup-wizard.css'));
        wp_enqueue_script('volixta-dbm-setup', VOLIXTA_DBM_URL . 'assets/js/setup-wizard.js', [], volixta_dbm_asset_version('assets/js/setup-wizard.js'), true);
    }

    public static function maybe_redirect(): void {
        if (!volixta_dbm_user_can_manage_database()) return;
        if (wp_doing_ajax() || wp_doing_cron()) return;
        if (defined('WP_CLI') && WP_CLI) return;
        if (!get_option('volixta_dbm_setup_wizard_pending', false)) return;

        if (get_option('volixta_dbm_setup_completed', false)) {
            delete_option('volixta_dbm_setup_wizard_pending');
            return;
        }

        update_option('volixta_dbm_setup_wizard_seen', 1, false);
        delete_option('volixta_dbm_setup_wizard_pending');

        if (self::is_request()) return;
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE));
        exit;
    }

    private static function wizard_url(string $step): string {
        return add_query_arg(['page' => self::PAGE, 'step' => $step], admin_url('admin.php'));
    }

    private static function mark_complete(): void {
        add_option('volixta_dbm_interface_mode', 'immersive', '', false);
        update_option('volixta_dbm_setup_completed', 1, false);
        update_option('volixta_dbm_setup_completed_version', VOLIXTA_DBM_VERSION, false);
        update_option('volixta_dbm_setup_wizard_seen', 1, false);
        delete_option('volixta_dbm_setup_wizard_pending');
    }

    public static function handle_request(): void {
        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])
            ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])))
            : 'GET';
        if ($method !== 'POST' || !self::is_request() || !volixta_dbm_user_can_manage_database()) return;

        $nonce = sanitize_text_field(self::post('volixta_dbm_setup_nonce'));
        if (!wp_verify_nonce($nonce, 'volixta_dbm_setup_wizard')) {
            wp_die(esc_html__('Security check failed.', 'volixta-database-manager'));
        }

        $step = sanitize_key(self::post('volixta_dbm_setup_step', 'welcome'));
        $action = sanitize_key(self::post('volixta_dbm_setup_action', 'continue'));

        if ($step === 'welcome') {
            $mode = sanitize_key(self::post('volixta_dbm_interface_mode', 'immersive'));
            if (in_array($mode, ['immersive', 'focus', 'standard'], true)) {
                update_option('volixta_dbm_interface_mode', $mode, false);
            }
        }

        if ($action === 'skip') {
            self::mark_complete();
            wp_safe_redirect(admin_url('admin.php?page=volixta-database'));
            exit;
        }

        if ($step === 'welcome') {
            wp_safe_redirect(self::wizard_url('cleanup'));
            exit;
        }

        if ($step === 'cleanup') {
            $db = new Volixta_Database_Manager_DB();
            $settings = $db->get_cleanup_settings();
            $settings['automatic_enabled'] = filter_input(INPUT_POST, 'volixta_dbm_auto_cleanup', FILTER_UNSAFE_RAW) !== null;
            $frequency = sanitize_key(self::post('volixta_dbm_cleanup_frequency', 'weekly'));
            $settings['frequency'] = in_array($frequency, ['daily', 'weekly', 'monthly'], true) ? $frequency : 'weekly';
            // Match the same retention validation used by the Cleanup settings API.
            // Do not schedule an automatic run if any configured limit is unsafe.
            try {
                $settings = $db->save_cleanup_settings($settings);
            } catch (InvalidArgumentException $e) {
                wp_safe_redirect(add_query_arg('setup_error', 'retention', self::wizard_url('cleanup')));
                exit;
            }
            Volixta_Database_Manager::sync_cleanup_schedule($settings);
            wp_safe_redirect(self::wizard_url('ready'));
            exit;
        }

        if ($step === 'ready' || $action === 'complete') {
            self::mark_complete();
            wp_safe_redirect(admin_url('admin.php?page=volixta-database'));
            exit;
        }
    }


    private static function analytics_lite_promo_state(): array {
        $slug = 'volixta-analytics-lite';
        $plugin_file = 'volixta-analytics-lite/volixta-analytics-lite.php';
        $wordpress_org_url = 'https://wordpress.org/plugins/volixta-analytics-lite/';

        if (!function_exists('get_plugins') || !function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $plugins = function_exists('get_plugins') ? get_plugins() : [];
        $installed = isset($plugins[$plugin_file]);
        $active = function_exists('is_plugin_active') && is_plugin_active($plugin_file);

        if (is_multisite() && function_exists('is_plugin_active_for_network') && is_plugin_active_for_network($plugin_file)) {
            $active = true;
        }

        $primary_url = $wordpress_org_url;
        $primary_label = __('View on WordPress.org', 'volixta-database-manager');
        $primary_external = true;
        $loading_label = __('Opening WordPress.org…', 'volixta-database-manager');

        if ($active) {
            $primary_url = admin_url('admin.php?page=volixta-analytics-lite');
            $primary_label = __('Open Analytics', 'volixta-database-manager');
            $primary_external = false;
            $loading_label = __('Opening Volixta Analytics…', 'volixta-database-manager');
        } elseif ($installed) {
            if (is_multisite()) {
                $primary_url = network_admin_url('plugins.php');
                $primary_label = __('Open Network Plugins', 'volixta-database-manager');
                $primary_external = false;
                $loading_label = __('Opening Network Plugins…', 'volixta-database-manager');
            } elseif (current_user_can('activate_plugins')) {
                $primary_url = wp_nonce_url(
                    admin_url('plugins.php?action=activate&plugin=' . rawurlencode($plugin_file) . '&plugin_status=all&paged=1&s'),
                    'activate-plugin_' . $plugin_file
                );
                $primary_label = __('Activate Analytics Lite', 'volixta-database-manager');
                $primary_external = false;
                $loading_label = __('Opening plugin activation…', 'volixta-database-manager');
            } else {
                $primary_url = admin_url('plugins.php');
                $primary_label = __('Open Plugins', 'volixta-database-manager');
                $primary_external = false;
                $loading_label = __('Opening Plugins…', 'volixta-database-manager');
            }
        } elseif (current_user_can('install_plugins')) {
            $install_admin_url = is_multisite() ? network_admin_url('update.php') : admin_url('update.php');
            $primary_url = wp_nonce_url(
                add_query_arg(['action' => 'install-plugin', 'plugin' => $slug], $install_admin_url),
                'install-plugin_' . $slug
            );
            $primary_label = __('Install Analytics Lite', 'volixta-database-manager');
            $primary_external = false;
            $loading_label = __('Opening Analytics Lite installer…', 'volixta-database-manager');
        }

        return [
            'slug' => $slug,
            'plugin_file' => $plugin_file,
            'wordpress_org_url' => $wordpress_org_url,
            'installed' => $installed,
            'active' => $active,
            'primary_url' => $primary_url,
            'primary_label' => $primary_label,
            'primary_external' => $primary_external,
            'loading_label' => $loading_label,
        ];
    }

    private static function interface_cards(string $mode): void {
        $cards = [
            'immersive' => [__('Immersive', 'volixta-database-manager'), __('Full-screen Volixta workspace with the dark blue and cyan design.', 'volixta-database-manager'), __('Vivid', 'volixta-database-manager')],
            'focus' => [__('Focus', 'volixta-database-manager'), __('Distraction-free full screen with a calm, low-saturation palette.', 'volixta-database-manager'), __('Comfort', 'volixta-database-manager')],
            'standard' => [__('Standard', 'volixta-database-manager'), __('Full-width Volixta workspace with familiar WordPress colors.', 'volixta-database-manager'), __('WordPress', 'volixta-database-manager')],
        ];
        foreach ($cards as $key => [$title, $description, $tag]) { ?>
            <label class="vdb-setup-interface-option">
                <input type="radio" name="volixta_dbm_interface_mode" value="<?php echo esc_attr($key); ?>" <?php checked($mode, $key); ?>>
                <span class="vdb-setup-interface-card vdb-setup-interface-card--<?php echo esc_attr($key); ?>">
                    <span class="vdb-setup-interface-preview" aria-hidden="true"><i></i><b></b><em></em><u></u></span>
                    <span class="vdb-setup-interface-copy"><strong><?php echo esc_html($title); ?></strong><small><?php echo esc_html($description); ?></small><em><?php echo esc_html($tag); ?></em></span>
                </span>
            </label>
        <?php }
    }

    public static function render_page(): void {
        if (!volixta_dbm_user_can_manage_database()) {
            wp_die(esc_html__('You do not have permission to access this page.', 'volixta-database-manager'));
        }

        $step = sanitize_key(self::query('step', 'welcome'));
        if (!in_array($step, ['welcome', 'cleanup', 'ready'], true)) $step = 'welcome';
        $mode = Volixta_Database_Manager_Admin::interface_mode();
        $cleanup = (new Volixta_Database_Manager_DB())->get_cleanup_settings();
        $analytics = $step === 'ready' ? self::analytics_lite_promo_state() : [];
        $step_number = ['welcome' => 1, 'cleanup' => 2, 'ready' => 3][$step];
        ?>
        <div class="vdb-setup-wrap">
            <header class="vdb-setup-header">
                <a class="vdb-setup-brand" href="<?php echo esc_url(admin_url('admin.php?page=volixta-database')); ?>" data-setup-nav data-loading-label="<?php esc_attr_e('Opening Volixta Database…', 'volixta-database-manager'); ?>">
                    <span class="vdb-setup-logo"><svg viewBox="0 0 48 48"><ellipse cx="24" cy="12" rx="14" ry="6"/><path d="M10 12v12c0 3.3 6.3 6 14 6s14-2.7 14-6V12M10 24v12c0 3.3 6.3 6 14 6s14-2.7 14-6V24"/></svg></span>
                    <span><strong>Volixta</strong><small><?php esc_html_e('Database Manager', 'volixta-database-manager'); ?></small></span>
                </a>
                <div class="vdb-setup-header-tools">
                    <?php if ($step !== 'ready'): ?>
                        <form method="post" class="vdb-setup-skip-form">
                            <?php wp_nonce_field('volixta_dbm_setup_wizard', 'volixta_dbm_setup_nonce'); ?>
                            <input type="hidden" name="volixta_dbm_setup_step" value="<?php echo esc_attr($step); ?>">
                            <button class="vdb-setup-skip-button" type="submit" name="volixta_dbm_setup_action" value="skip" data-loading-label="<?php esc_attr_e('Skipping setup…', 'volixta-database-manager'); ?>"><?php esc_html_e('Skip setup', 'volixta-database-manager'); ?></button>
                        </form>
                    <?php endif; ?>
                    <div class="vdb-setup-progress"><span><?php
                        /* translators: 1: current setup step number, 2: total setup steps. */
                        echo esc_html(sprintf(__('Step %1$d of %2$d', 'volixta-database-manager'), $step_number, 3));
                    ?></span><div><i style="width:<?php echo esc_attr((string) (($step_number / 3) * 100)); ?>%"></i></div></div>
                </div>
            </header>

            <main class="vdb-setup-main">
                <?php if ($step === 'welcome'): ?>
                    <section class="vdb-setup-card is-wide">
                        <span class="vdb-setup-eyebrow"><?php esc_html_e('Welcome', 'volixta-database-manager'); ?></span>
                        <h1><?php esc_html_e('Set up your database workspace', 'volixta-database-manager'); ?></h1>
                        <p class="vdb-setup-lead"><?php esc_html_e('Choose how Volixta should look. You can change this later from Settings without losing any data or configuration.', 'volixta-database-manager'); ?></p>
                        <form method="post">
                            <?php wp_nonce_field('volixta_dbm_setup_wizard', 'volixta_dbm_setup_nonce'); ?>
                            <input type="hidden" name="volixta_dbm_setup_step" value="welcome">
                            <div class="vdb-setup-interface-options"><?php self::interface_cards($mode); ?></div>
                            <div class="vdb-setup-actions is-end"><button class="vdb-setup-button" type="submit" name="volixta_dbm_setup_action" value="continue" data-loading-label="<?php esc_attr_e('Opening maintenance settings…', 'volixta-database-manager'); ?>"><?php esc_html_e('Continue', 'volixta-database-manager'); ?><span>→</span></button></div>
                        </form>
                    </section>
                <?php elseif ($step === 'cleanup'): ?>
                    <section class="vdb-setup-card">
                        <span class="vdb-setup-eyebrow"><?php esc_html_e('Maintenance', 'volixta-database-manager'); ?></span>
                        <h1><?php esc_html_e('Automatic safe cleanup', 'volixta-database-manager'); ?></h1>
                        <p class="vdb-setup-lead"><?php esc_html_e('Volixta can periodically clean only the categories classified as Safe. Review and Advanced cleanup always remain manual.', 'volixta-database-manager'); ?></p>
                        <?php if (self::query('setup_error') === 'retention'): ?>
                            <div class="vdb-setup-validation" role="alert">
                                <strong><?php esc_html_e('Automatic cleanup was not enabled.', 'volixta-database-manager'); ?></strong>
                                <p><?php esc_html_e('One or more retention settings are set to zero. Continue with automatic cleanup disabled, then adjust the retention values on the Cleanup page before enabling it.', 'volixta-database-manager'); ?></p>
                            </div>
                        <?php endif; ?>
                        <form method="post">
                            <?php wp_nonce_field('volixta_dbm_setup_wizard', 'volixta_dbm_setup_nonce'); ?>
                            <input type="hidden" name="volixta_dbm_setup_step" value="cleanup">
                            <label class="vdb-setup-toggle"><input type="checkbox" name="volixta_dbm_auto_cleanup" value="1" <?php checked(!empty($cleanup['automatic_enabled'])); ?>><span class="vdb-setup-toggle-track"><i></i></span><span><strong><?php esc_html_e('Enable automatic safe cleanup', 'volixta-database-manager'); ?></strong><small><?php esc_html_e('Expired transients and other conservative Safe categories only.', 'volixta-database-manager'); ?></small></span></label>
                            <div class="vdb-setup-frequency"><span><?php esc_html_e('Frequency', 'volixta-database-manager'); ?></span><div><?php foreach (['daily' => __('Daily', 'volixta-database-manager'), 'weekly' => __('Weekly', 'volixta-database-manager'), 'monthly' => __('Monthly', 'volixta-database-manager')] as $value => $label): ?><label><input type="radio" name="volixta_dbm_cleanup_frequency" value="<?php echo esc_attr($value); ?>" <?php checked((string) ($cleanup['frequency'] ?? 'weekly'), $value); ?>><span><?php echo esc_html($label); ?></span></label><?php endforeach; ?></div></div>
                            <div class="vdb-setup-safety"><strong><?php esc_html_e('Safe by default', 'volixta-database-manager'); ?></strong><p><?php esc_html_e('Volixta never schedules orphaned-data cleanup, removal of all transients or physical table optimization automatically.', 'volixta-database-manager'); ?></p></div>
                            <div class="vdb-setup-actions"><a class="vdb-setup-link" href="<?php echo esc_url(self::wizard_url('welcome')); ?>" data-setup-nav data-loading-label="<?php esc_attr_e('Returning to workspace setup…', 'volixta-database-manager'); ?>"><span aria-hidden="true">←</span><?php esc_html_e('Back', 'volixta-database-manager'); ?></a><button class="vdb-setup-button" type="submit" name="volixta_dbm_setup_action" value="continue" data-loading-label="<?php esc_attr_e('Saving maintenance settings…', 'volixta-database-manager'); ?>"><?php esc_html_e('Continue', 'volixta-database-manager'); ?><span>→</span></button></div>
                        </form>
                    </section>
                <?php else: ?>
                    <section class="vdb-setup-card is-ready">
                        <span class="vdb-setup-ready-icon">✓</span>
                        <span class="vdb-setup-eyebrow"><?php esc_html_e('Ready', 'volixta-database-manager'); ?></span>
                        <h1><?php esc_html_e('Your workspace is ready', 'volixta-database-manager'); ?></h1>
                        <p class="vdb-setup-lead"><?php esc_html_e('Start with Overview to inspect database size, autoload usage and maintenance opportunities. No destructive action runs automatically when you open the dashboard.', 'volixta-database-manager'); ?></p>
                        <div class="vdb-setup-summary"><div><span><?php esc_html_e('Interface', 'volixta-database-manager'); ?></span><strong><?php echo esc_html(ucfirst($mode)); ?></strong></div><div><span><?php esc_html_e('Automatic cleanup', 'volixta-database-manager'); ?></span><strong><?php echo !empty($cleanup['automatic_enabled']) ? esc_html(ucfirst((string) ($cleanup['frequency'] ?? 'weekly'))) : esc_html__('Off', 'volixta-database-manager'); ?></strong></div><div><span><?php esc_html_e('Safe mode', 'volixta-database-manager'); ?></span><strong><?php esc_html_e('Enabled', 'volixta-database-manager'); ?></strong></div></div>

                        <?php if (!empty($analytics) && empty($analytics['installed'])): ?>
                            <div class="vdb-setup-recommendation-intro" aria-label="<?php esc_attr_e('Optional recommendation', 'volixta-database-manager'); ?>">
                                <span><?php esc_html_e('Optional recommendation', 'volixta-database-manager'); ?></span>
                                <strong><?php esc_html_e('Complete your Volixta workspace', 'volixta-database-manager'); ?></strong>
                                <p><?php esc_html_e('Add privacy-friendly analytics directly inside WordPress.', 'volixta-database-manager'); ?></p>
                            </div>
                            <section class="vdb-setup-analytics-card" aria-labelledby="vdb-setup-analytics-title">
                                <div class="vdb-setup-analytics-copy">
                                    <div class="vdb-setup-analytics-heading">
                                        <span class="vdb-setup-analytics-mark" aria-hidden="true">
                                            <svg viewBox="0 0 24 24"><path d="M4 19V9m5 10V5m5 14v-7m5 7V3"/></svg>
                                        </span>
                                        <span>
                                            <span class="vdb-setup-analytics-kicker"><?php esc_html_e('VOLIXTA ANALYTICS LITE', 'volixta-database-manager'); ?></span>
                                            <h2 id="vdb-setup-analytics-title"><?php esc_html_e('Understand your visitors, directly in WordPress.', 'volixta-database-manager'); ?></h2>
                                        </span>
                                    </div>
                                    <p class="vdb-setup-analytics-intro"><?php esc_html_e('See real-time activity, top pages and traffic sources while keeping analytics records on your own WordPress site.', 'volixta-database-manager'); ?></p>
                                    <div class="vdb-setup-analytics-benefits">
                                        <div><strong><?php esc_html_e('Real-time', 'volixta-database-manager'); ?></strong><span><?php esc_html_e('See active visitors and live activity.', 'volixta-database-manager'); ?></span></div>
                                        <div><strong><?php esc_html_e('Traffic insights', 'volixta-database-manager'); ?></strong><span><?php esc_html_e('Top pages, acquisition and audience technology.', 'volixta-database-manager'); ?></span></div>
                                        <div><strong><?php esc_html_e('Privacy-first', 'volixta-database-manager'); ?></strong><span><?php esc_html_e('No external analytics account required.', 'volixta-database-manager'); ?></span></div>
                                    </div>
                                    <div class="vdb-setup-analytics-actions">
                                        <a class="vdb-setup-button vdb-setup-analytics-primary" href="<?php echo esc_url((string) $analytics['primary_url']); ?>" <?php echo !empty($analytics['primary_external']) ? 'target="_blank" rel="noopener noreferrer"' : 'data-setup-nav data-loading-label="' . esc_attr((string) $analytics['loading_label']) . '"'; ?>><?php echo esc_html((string) $analytics['primary_label']); ?></a>
                                        <a class="vdb-setup-analytics-details" href="<?php echo esc_url((string) $analytics['wordpress_org_url']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('View details', 'volixta-database-manager'); ?></a>
                                    </div>
                                </div>
                                <div class="vdb-setup-analytics-preview" aria-hidden="true">
                                    <div class="vdb-setup-analytics-preview-head"><span></span><span></span></div>
                                    <div class="vdb-setup-analytics-preview-kpis"><i></i><i></i><i></i></div>
                                    <svg viewBox="0 0 220 74" preserveAspectRatio="none"><path class="area" d="M0,61 C24,52 31,61 49,45 C69,27 77,48 96,36 C119,21 128,34 146,22 C163,11 177,28 220,8 L220,74 L0,74 Z"/><path class="line" d="M0,61 C24,52 31,61 49,45 C69,27 77,48 96,36 C119,21 128,34 146,22 C163,11 177,28 220,8"/></svg>
                                    <div class="vdb-setup-analytics-preview-list"><span></span><span></span><span></span></div>
                                </div>
                            </section>
                        <?php endif; ?>

                        <form method="post">
                            <?php wp_nonce_field('volixta_dbm_setup_wizard', 'volixta_dbm_setup_nonce'); ?>
                            <input type="hidden" name="volixta_dbm_setup_step" value="ready">
                            <div class="vdb-setup-actions"><a class="vdb-setup-link" href="<?php echo esc_url(self::wizard_url('cleanup')); ?>" data-setup-nav data-loading-label="<?php esc_attr_e('Returning to maintenance settings…', 'volixta-database-manager'); ?>"><span aria-hidden="true">←</span><?php esc_html_e('Back', 'volixta-database-manager'); ?></a><button class="vdb-setup-button" type="submit" name="volixta_dbm_setup_action" value="complete" data-loading-label="<?php esc_attr_e('Opening Volixta Database…', 'volixta-database-manager'); ?>"><?php esc_html_e('Open Volixta Database', 'volixta-database-manager'); ?><span>→</span></button></div>
                        </form>
                    </section>
                <?php endif; ?>
            </main>
            <div class="vdb-setup-nav-loader" id="vdb-setup-nav-loader" hidden aria-live="polite" aria-atomic="true">
                <div class="vdb-setup-nav-bar"><i></i></div>
                <div class="vdb-setup-nav-card">
                    <span class="vdb-setup-nav-spinner" aria-hidden="true"></span>
                    <span><strong id="vdb-setup-nav-title"><?php esc_html_e('Loading…', 'volixta-database-manager'); ?></strong><small><?php esc_html_e('Your action was received.', 'volixta-database-manager'); ?></small></span>
                </div>
            </div>
        </div>
        <?php
    }
}
