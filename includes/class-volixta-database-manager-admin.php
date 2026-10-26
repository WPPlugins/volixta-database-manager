<?php
if (!defined('ABSPATH')) exit;

final class Volixta_Database_Manager_Admin {
    private const PAGES = [
        'volixta-database' => 'overview',
        'volixta-database-tables' => 'tables',
        'volixta-database-options' => 'options',
        'volixta-database-cleanup' => 'cleanup',
        'volixta-database-tools' => 'tools',
        'volixta-database-settings' => 'settings',
        'volixta-database-ecosystem' => 'ecosystem',
    ];

    public static function register_menu(): void {
        $capability = volixta_dbm_required_capability();
        add_menu_page(
            __('Volixta Database Manager', 'volixta-database-manager'),
            __('Volixta Database Manager', 'volixta-database-manager'),
            $capability,
            'volixta-database',
            [__CLASS__, 'render_page'],
            'dashicons-database-view',
            59
        );
        add_submenu_page('volixta-database', __('Overview', 'volixta-database-manager'), __('Overview', 'volixta-database-manager'), $capability, 'volixta-database', [__CLASS__, 'render_page']);
        add_submenu_page('volixta-database', __('Tables', 'volixta-database-manager'), __('Tables', 'volixta-database-manager'), $capability, 'volixta-database-tables', [__CLASS__, 'render_page']);
        add_submenu_page('volixta-database', __('Options Explorer', 'volixta-database-manager'), __('Options Explorer', 'volixta-database-manager'), $capability, 'volixta-database-options', [__CLASS__, 'render_page']);
        add_submenu_page('volixta-database', __('Database Cleanup', 'volixta-database-manager'), __('Cleanup', 'volixta-database-manager'), $capability, 'volixta-database-cleanup', [__CLASS__, 'render_page']);
        add_submenu_page('volixta-database', __('Table Optimization', 'volixta-database-manager'), __('Optimization', 'volixta-database-manager'), $capability, 'volixta-database-tools', [__CLASS__, 'render_page']);
        add_submenu_page('volixta-database', __('Settings', 'volixta-database-manager'), __('Settings', 'volixta-database-manager'), $capability, 'volixta-database-settings', [__CLASS__, 'render_page']);
        add_submenu_page('volixta-database', __('Volixta Ecosystem', 'volixta-database-manager'), __('Volixta Ecosystem', 'volixta-database-manager'), $capability, 'volixta-database-ecosystem', [__CLASS__, 'render_page']);
    }

    private static function current_page(): string {
        $value = filter_input(INPUT_GET, 'page', FILTER_UNSAFE_RAW);
        return is_string($value) ? sanitize_key($value) : '';
    }

    private static function is_plugin_page(): bool {
        return array_key_exists(self::current_page(), self::PAGES);
    }

    /**
     * Keep Volixta Database Manager screens free from unrelated WordPress and
     * third-party admin notices. Plugin feedback is rendered inside the app UI,
     * so removing the global notice hooks here does not suppress Volixta's own
     * status messages.
     */
    public static function suppress_external_notices(): void {
        if (!self::is_plugin_page() || !volixta_dbm_user_can_manage_database()) {
            return;
        }

        remove_all_actions('admin_notices');
        remove_all_actions('all_admin_notices');
        remove_all_actions('user_admin_notices');
        remove_all_actions('network_admin_notices');
    }

    public static function interface_mode(): string {
        $mode = sanitize_key((string) get_option('volixta_dbm_interface_mode', 'immersive'));
        return in_array($mode, ['immersive', 'focus', 'standard'], true) ? $mode : 'immersive';
    }

    public static function handle_settings_save(): void {
        if (!volixta_dbm_user_can_manage_database()) {
            wp_die(esc_html__('You do not have permission to change these settings.', 'volixta-database-manager'));
        }
        check_admin_referer('volixta_dbm_save_settings');

        $mode = isset($_POST['volixta_dbm_interface_mode']) && is_scalar($_POST['volixta_dbm_interface_mode'])
            ? sanitize_key((string) wp_unslash($_POST['volixta_dbm_interface_mode']))
            : self::interface_mode();
        if (!in_array($mode, ['immersive', 'focus', 'standard'], true)) $mode = self::interface_mode();

        $rows = isset($_POST['volixta_dbm_rows_per_page']) && is_scalar($_POST['volixta_dbm_rows_per_page'])
            ? absint(wp_unslash((string) $_POST['volixta_dbm_rows_per_page']))
            : 50;
        if (!in_array($rows, [25, 50, 100, 200], true)) $rows = 50;

        $review_completed = isset($_POST['volixta_dbm_review_completed'])
            && is_scalar($_POST['volixta_dbm_review_completed'])
            && sanitize_key((string) wp_unslash($_POST['volixta_dbm_review_completed'])) === '1';

        update_option('volixta_dbm_interface_mode', $mode, false);
        update_option('volixta_dbm_rows_per_page', $rows, false);
        Volixta_Database_Manager_Review::set_completed_review($review_completed);

        $redirect_url = add_query_arg(
            [
                'vdb-saved' => '1',
                '_wpnonce' => wp_create_nonce('volixta_dbm_settings_saved'),
            ],
            admin_url('admin.php?page=volixta-database-settings')
        );
        wp_safe_redirect($redirect_url);
        exit;
    }

    public static function admin_body_class(string $classes): string {
        if (!volixta_dbm_user_can_manage_database()) return trim($classes);

        if (self::is_plugin_page()) {
            $classes .= ' volixta-dbm-screen vdb-mode-' . self::interface_mode();
        } elseif (($GLOBALS['pagenow'] ?? '') === 'index.php') {
            $classes .= ' volixta-dbm-dashboard vdb-dashboard-mode-' . self::interface_mode();
        }
        return trim($classes);
    }

    public static function enqueue(string $hook): void {
        if (!volixta_dbm_user_can_manage_database()) return;

        if ($hook === 'index.php') {
            wp_enqueue_style('volixta-dbm-dashboard-widget', VOLIXTA_DBM_URL . 'assets/css/dashboard-widget.css', [], volixta_dbm_asset_version('assets/css/dashboard-widget.css'));
            return;
        }

        if (!self::is_plugin_page()) return;
        wp_enqueue_style('volixta-dbm-admin', VOLIXTA_DBM_URL . 'assets/css/admin.css', [], volixta_dbm_asset_version('assets/css/admin.css'));
        wp_enqueue_script('volixta-dbm-admin', VOLIXTA_DBM_URL . 'assets/js/admin.js', [], volixta_dbm_asset_version('assets/js/admin.js'), true);
        wp_localize_script('volixta-dbm-admin', 'VolixtaDBM', [
            'restRoot' => esc_url_raw(rest_url(VOLIXTA_DBM_REST_NAMESPACE)),
            'nonce' => wp_create_nonce('wp_rest'),
            'view' => self::PAGES[self::current_page()] ?? 'overview',
            'rowsPerPage' => (int) get_option('volixta_dbm_rows_per_page', 50),
            'interfaceMode' => self::interface_mode(),
            'setupUrl' => admin_url('admin.php?page=volixta-database-setup'),
            'reviewPrompt' => Volixta_Database_Manager_Review::client_config(),
            'urls' => [
                'overview' => admin_url('admin.php?page=volixta-database'),
                'tables' => admin_url('admin.php?page=volixta-database-tables'),
                'options' => admin_url('admin.php?page=volixta-database-options'),
                'cleanup' => admin_url('admin.php?page=volixta-database-cleanup'),
                'tools' => admin_url('admin.php?page=volixta-database-tools'),
                'settings' => admin_url('admin.php?page=volixta-database-settings'),
                'ecosystem' => admin_url('admin.php?page=volixta-database-ecosystem'),
                'wordpress' => admin_url('index.php'),
            ],
        ]);
    }

    private static function icon(string $name): void {
        $icons = [
            'overview' => '<svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="2"/><rect x="14" y="3" width="7" height="7" rx="2"/><rect x="3" y="14" width="7" height="7" rx="2"/><rect x="14" y="14" width="7" height="7" rx="2"/></svg>',
            'tables' => '<svg viewBox="0 0 24 24"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v7c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12v7c0 1.7 3.6 3 8 3s8-1.3 8-3v-7"/></svg>',
            'options' => '<svg viewBox="0 0 24 24"><path d="M4 7h10M18 7h2M10 17h10M4 17h2M15 4v6M9 14v6"/></svg>',
            'cleanup' => '<svg viewBox="0 0 24 24"><path d="M4 7h16M9 7V4h6v3M7 7l1 13h8l1-13M10 11v5M14 11v5"/></svg>',
            'tools' => '<svg viewBox="0 0 24 24"><path d="m14.7 6.3 3-3a4.5 4.5 0 0 1-5.4 5.4L5.5 15.5a2.1 2.1 0 1 0 3 3l6.8-6.8a4.5 4.5 0 0 1 5.4-5.4l-3 3"/></svg>',
            'ecosystem' => '<svg viewBox="0 0 24 24"><rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/></svg>',
            'settings' => '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-2.8 2.8-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.6V21h-4v-.1a1.7 1.7 0 0 0-1-1.6 1.7 1.7 0 0 0-1.9.3l-.1.1L4.2 17l.1-.1a1.7 1.7 0 0 0 .3-1.9 1.7 1.7 0 0 0-1.6-1H3v-4h.1a1.7 1.7 0 0 0 1.6-1 1.7 1.7 0 0 0-.3-1.9L4.2 7 7 4.2l.1.1a1.7 1.7 0 0 0 1.9.3 1.7 1.7 0 0 0 1-1.6V3h4v.1a1.7 1.7 0 0 0 1 1.6 1.7 1.7 0 0 0 1.9-.3l.1-.1L19.8 7l-.1.1a1.7 1.7 0 0 0-.3 1.9 1.7 1.7 0 0 0 1.6 1h.1v4H21a1.7 1.7 0 0 0-1.6 1Z"/></svg>',
        ];
        echo wp_kses($icons[$name] ?? '', ['svg' => ['viewBox' => true], 'rect' => ['x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true], 'ellipse' => ['cx' => true, 'cy' => true, 'rx' => true, 'ry' => true], 'circle' => ['cx' => true, 'cy' => true, 'r' => true], 'path' => ['d' => true]]);
    }

    private static function navigation(string $active): void {
        $items = [
            'overview' => [__('Overview', 'volixta-database-manager'), admin_url('admin.php?page=volixta-database')],
            'tables' => [__('Tables', 'volixta-database-manager'), admin_url('admin.php?page=volixta-database-tables')],
            'options' => [__('Options Explorer', 'volixta-database-manager'), admin_url('admin.php?page=volixta-database-options')],
            'cleanup' => [__('Cleanup', 'volixta-database-manager'), admin_url('admin.php?page=volixta-database-cleanup')],
            'tools' => [__('Optimization', 'volixta-database-manager'), admin_url('admin.php?page=volixta-database-tools')],
            'settings' => [__('Settings', 'volixta-database-manager'), admin_url('admin.php?page=volixta-database-settings')],
            'ecosystem' => [__('Volixta Ecosystem', 'volixta-database-manager'), admin_url('admin.php?page=volixta-database-ecosystem')],
        ];
        ?>
        <aside class="vdb-sidebar">
            <a class="vdb-brand" href="<?php echo esc_url(admin_url('admin.php?page=volixta-database')); ?>">
                <span class="vdb-logo" aria-hidden="true"><svg viewBox="0 0 48 48"><ellipse cx="24" cy="12" rx="14" ry="6"/><path d="M10 12v12c0 3.3 6.3 6 14 6s14-2.7 14-6V12M10 24v12c0 3.3 6.3 6 14 6s14-2.7 14-6V24"/></svg></span>
                <span class="vdb-brand-copy"><strong>Volixta</strong><small>Database Manager</small></span>
            </a>
            <nav class="vdb-nav">
                <?php foreach ($items as $key => [$label, $url]): ?>
                    <a class="vdb-nav-link <?php echo $active === $key ? 'is-active' : ''; ?>" href="<?php echo esc_url($url); ?>" aria-label="<?php echo esc_attr($label); ?>" title="<?php echo esc_attr($label); ?>" data-loading-label="<?php echo esc_attr($label); ?>" <?php echo $active === $key ? 'aria-current="page"' : ''; ?>>
                        <span class="vdb-nav-icon"><?php self::icon($key); ?></span><span><?php echo esc_html($label); ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>
            <div class="vdb-sidebar-spacer"></div>
            <div class="vdb-sidebar-footer">
                <div class="vdb-safe-note"><span class="vdb-safe-dot"></span><div><strong><?php esc_html_e('Safe mode', 'volixta-database-manager'); ?></strong><small><?php esc_html_e('No raw SQL console', 'volixta-database-manager'); ?></small></div></div>
                <?php if (Volixta_Database_Manager_Review::can_request_review()): ?>
                    <a class="vdb-sidebar-review" href="<?php echo esc_url(Volixta_Database_Manager_Review::review_url()); ?>" target="_blank" rel="noopener noreferrer">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 2.7 5.5 6.1.9-4.4 4.3 1 6.1-5.4-2.9-5.4 2.9 1-6.1-4.4-4.3 6.1-.9L12 3Z"/></svg>
                        <span><strong><?php esc_html_e('Leave a review', 'volixta-database-manager'); ?></strong><small><?php esc_html_e('Support Volixta on WordPress.org', 'volixta-database-manager'); ?></small></span>
                    </a>
                <?php endif; ?>
                <a class="vdb-back" href="<?php echo esc_url(admin_url('index.php')); ?>"><svg viewBox="0 0 24 24"><path d="M10 6 4 12l6 6M4 12h16"/></svg><span><?php esc_html_e('Back to WordPress', 'volixta-database-manager'); ?></span></a>
                <span class="vdb-edition">v<?php echo esc_html(VOLIXTA_DBM_VERSION); ?> · Database workspace</span>
            </div>
        </aside>
        <?php
    }

    /**
     * Use WordPress core's own nonce-protected install and activation flows.
     * Plugin detection is deliberately limited to the Ecosystem screen.
     */
    private static function ecosystem_plugin_state(string $slug, string $plugin_file, string $org_url, string $admin_page, string $install_label, string $activate_label, string $open_label): array {
        if (!function_exists('get_plugins') || !function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $installed_plugins = get_plugins();
        $installed = isset($installed_plugins[$plugin_file]);
        $active = is_plugin_active($plugin_file);
        if (is_multisite() && function_exists('is_plugin_active_for_network') && is_plugin_active_for_network($plugin_file)) {
            $active = true;
        }

        $result = [
            'status' => __('Available on WordPress.org', 'volixta-database-manager'),
            'status_class' => 'is-available',
            'url' => $org_url,
            'action' => __('View on WordPress.org', 'volixta-database-manager'),
            'external' => true,
        ];
        if ($active) {
            $result['status'] = __('Active on this site', 'volixta-database-manager');
            $result['status_class'] = 'is-active';
            $result['url'] = admin_url($admin_page);
            $result['action'] = $open_label;
            $result['external'] = false;
        } elseif ($installed) {
            $result['status'] = __('Installed, not active', 'volixta-database-manager');
            $result['status_class'] = 'is-installed';
            $result['external'] = false;
            if (is_multisite()) {
                $result['url'] = network_admin_url('plugins.php');
                $result['action'] = __('Open Network Plugins', 'volixta-database-manager');
            } elseif (current_user_can('activate_plugins')) {
                $result['url'] = wp_nonce_url(
                    admin_url('plugins.php?action=activate&plugin=' . rawurlencode($plugin_file) . '&plugin_status=all&paged=1&s'),
                    'activate-plugin_' . $plugin_file
                );
                $result['action'] = $activate_label;
            } else {
                $result['url'] = admin_url('plugins.php');
                $result['action'] = __('Open Plugins', 'volixta-database-manager');
            }
        } elseif (current_user_can('install_plugins')) {
            $install_url = is_multisite() ? network_admin_url('update.php') : admin_url('update.php');
            $result['url'] = wp_nonce_url(
                add_query_arg(['action' => 'install-plugin', 'plugin' => $slug], $install_url),
                'install-plugin_' . $slug
            );
            $result['action'] = $install_label;
            $result['external'] = false;
        }
        return $result;
    }

    private static function render_ecosystem(): void {
        $products = [
            [
                'kind' => 'analytics',
                'name' => 'Volixta Analytics Lite',
                'description' => __('Privacy-conscious, self-hosted analytics with live activity, traffic, acquisition and audience reports.', 'volixta-database-manager'),
                'org' => 'https://wordpress.org/plugins/volixta-analytics-lite/',
                'state' => self::ecosystem_plugin_state('volixta-analytics-lite', 'volixta-analytics-lite/volixta-analytics-lite.php', 'https://wordpress.org/plugins/volixta-analytics-lite/', 'admin.php?page=volixta-analytics-lite', __('Install Analytics Lite', 'volixta-database-manager'), __('Activate Analytics Lite', 'volixta-database-manager'), __('Open Analytics', 'volixta-database-manager')),
            ],
            [
                'kind' => 'security',
                'name' => 'Volixta SSL & Security Headers',
                'description' => __('Configure HTTPS, SSL certificates, mixed-content fixes and modern browser security headers from WordPress.', 'volixta-database-manager'),
                'org' => 'https://wordpress.org/plugins/volixta-ssl-security-headers/',
                'state' => self::ecosystem_plugin_state('volixta-ssl-security-headers', 'volixta-ssl-security-headers/volixta-ssl-security-headers.php', 'https://wordpress.org/plugins/volixta-ssl-security-headers/', 'admin.php?page=volixta-ssl-security-headers', __('Install SSL & Security', 'volixta-database-manager'), __('Activate SSL & Security', 'volixta-database-manager'), __('Open SSL & Security', 'volixta-database-manager')),
            ],
            [
                'kind' => 'support',
                'name' => 'Volixta Support',
                'description' => __('Manage support tickets, customer conversations and flexible support plans directly in WordPress.', 'volixta-database-manager'),
                'org' => 'https://wordpress.org/plugins/volixta-support/',
                'state' => self::ecosystem_plugin_state('volixta-support', 'volixta-support/volixta-support.php', 'https://wordpress.org/plugins/volixta-support/', 'admin.php?page=volixta-support', __('Install Volixta Support', 'volixta-database-manager'), __('Activate Volixta Support', 'volixta-database-manager'), __('Open Volixta Support', 'volixta-database-manager')),
            ],
            [
                'kind' => 'tasks',
                'name' => 'Volixta Task Manager Lite',
                'description' => __('Organize projects and tasks with Kanban boards, deadlines and Volixta Support integration.', 'volixta-database-manager'),
                'org' => 'https://wordpress.org/plugins/volixta-task-manager-lite/',
                'state' => self::ecosystem_plugin_state('volixta-task-manager-lite', 'volixta-task-manager-lite/volixta-task-manager-lite.php', 'https://wordpress.org/plugins/volixta-task-manager-lite/', 'admin.php?page=volixta-task-manager', __('Install Task Manager Lite', 'volixta-database-manager'), __('Activate Task Manager Lite', 'volixta-database-manager'), __('Open Task Manager', 'volixta-database-manager')),
            ],
            [
                'kind' => 'booking',
                'name' => 'Volixta Booking',
                'description' => __('Premium booking software for appointments, staff, customers, payments and scheduling in one WordPress workspace.', 'volixta-database-manager'),
                'org' => '',
                'state' => [
                    'status' => __('Premium plugin', 'volixta-database-manager'),
                    'status_class' => 'is-premium',
                    'url' => 'https://volixta.com/',
                    'action' => __('Visit website', 'volixta-database-manager'),
                    'external' => true,
                ],
            ],
        ];
        ?>
        <div class="vdb-ecosystem-page">
            <div class="vdb-ecosystem-intro">
                <span class="vdb-eyebrow"><?php esc_html_e('Discover more from Volixta', 'volixta-database-manager'); ?></span>
                <h2><?php esc_html_e('Tools that work better together', 'volixta-database-manager'); ?></h2>
                <p><?php esc_html_e('Discover Volixta tools for analytics, security, customer support, task management and booking. Each product works independently.', 'volixta-database-manager'); ?></p>
            </div>
            <div class="vdb-ecosystem-grid">
                <?php foreach ($products as $product):
                    $state = $product['state'];
                    $is_external = !empty($state['external']);
                    ?>
                    <article class="vdb-panel vdb-ecosystem-card">
                        <div class="vdb-ecosystem-card-top">
                            <span class="vdb-ecosystem-icon is-<?php echo esc_attr($product['kind']); ?>" aria-hidden="true">
                                <?php if ($product['kind'] === 'analytics'): ?>
                                    <svg viewBox="0 0 24 24"><path d="M4 19V5M4 19h16M8 16v-5M13 16V7M18 16V9"/></svg>
                                <?php elseif ($product['kind'] === 'security'): ?>
                                    <svg viewBox="0 0 24 24"><path d="M12 2.5 20 6v5.7c0 5-3.4 8.3-8 10-4.6-1.7-8-5-8-10V6l8-3.5Z"/><path d="m9 12 2 2 4-4"/></svg>
                                <?php elseif ($product['kind'] === 'support'): ?>
                                    <svg viewBox="0 0 24 24"><path d="M4 5h16v11H9l-5 4V5Z"/><path d="M8 9h8M8 12h5"/></svg>
                                <?php elseif ($product['kind'] === 'tasks'): ?>
                                    <svg viewBox="0 0 24 24"><rect x="4" y="4" width="16" height="16" rx="2"/><path d="m8 10 2 2 4-4M8 16h8"/></svg>
                                <?php else: ?>
                                    <svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4M17 3v4M3 10h18M8 15h3M14 15h2"/></svg>
                                <?php endif; ?>
                            </span>
                            <span class="vdb-ecosystem-status <?php echo esc_attr($state['status_class']); ?>"><span aria-hidden="true"></span><?php echo esc_html($state['status']); ?></span>
                        </div>
                        <div class="vdb-ecosystem-copy">
                            <h3><?php echo esc_html($product['name']); ?></h3>
                            <p><?php echo esc_html($product['description']); ?></p>
                        </div>
                        <div class="vdb-ecosystem-actions">
                            <a class="vdb-button is-primary" href="<?php echo esc_url($state['url']); ?>" <?php if ($is_external): ?>target="_blank" rel="noopener noreferrer"<?php endif; ?>><?php echo esc_html($state['action']); ?><?php if ($is_external): ?><span aria-hidden="true">↗</span><?php endif; ?></a>
                            <?php if ($product['org'] !== ''): ?>
                                <a class="vdb-button is-ghost" href="<?php echo esc_url($product['org']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('View on WordPress.org', 'volixta-database-manager'); ?><span aria-hidden="true">↗</span></a>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
            <div class="vdb-ecosystem-note"><strong><?php esc_html_e('Install safely through WordPress', 'volixta-database-manager'); ?></strong><span><?php esc_html_e('Free plugins use WordPress core install and activation links. Volixta Booking is a premium product and opens the official Volixta website.', 'volixta-database-manager'); ?></span></div>
        </div>
        <?php
    }

    private static function render_settings(): void {
        $mode = self::interface_mode();
        $rows = (int) get_option('volixta_dbm_rows_per_page', 50);
        $review_completed = Volixta_Database_Manager_Review::has_completed_review();
        $saved_flag = filter_input(INPUT_GET, 'vdb-saved', FILTER_UNSAFE_RAW);
        $saved_nonce = filter_input(INPUT_GET, '_wpnonce', FILTER_UNSAFE_RAW);
        $saved = is_string($saved_flag)
            && is_string($saved_nonce)
            && wp_verify_nonce(sanitize_text_field($saved_nonce), 'volixta_dbm_settings_saved')
            && sanitize_key($saved_flag) === '1';
        ?>
        <div class="vdb-settings-page">
            <?php if ($saved): ?><div class="vdb-settings-saved"><strong><?php esc_html_e('Settings saved.', 'volixta-database-manager'); ?></strong><span><?php esc_html_e('The interface design is now active.', 'volixta-database-manager'); ?></span></div><?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="volixta_dbm_save_settings">
                <?php wp_nonce_field('volixta_dbm_save_settings'); ?>
                <section class="vdb-panel vdb-settings-section">
                    <div class="vdb-panel-head"><div><span class="vdb-eyebrow"><?php esc_html_e('Interface', 'volixta-database-manager'); ?></span><h2><?php esc_html_e('Volixta workspace', 'volixta-database-manager'); ?></h2><p><?php esc_html_e('Choose the same three workspace styles available in Volixta Analytics.', 'volixta-database-manager'); ?></p></div></div>
                    <div class="vdb-interface-options" role="radiogroup" aria-label="<?php esc_attr_e('Volixta interface design', 'volixta-database-manager'); ?>">
                        <?php foreach ([
                            'immersive' => [__('Immersive', 'volixta-database-manager'), __('Full-screen dark blue workspace with vivid cyan highlights.', 'volixta-database-manager'), __('Vivid', 'volixta-database-manager')],
                            'focus' => [__('Focus', 'volixta-database-manager'), __('Distraction-free full screen with a calm, low-saturation palette.', 'volixta-database-manager'), __('Comfort', 'volixta-database-manager')],
                            'standard' => [__('Standard', 'volixta-database-manager'), __('Full-width Volixta workspace with familiar WordPress colors.', 'volixta-database-manager'), __('WordPress', 'volixta-database-manager')],
                        ] as $key => [$label, $desc, $tag]): ?>
                            <label class="vdb-interface-option">
                                <input type="radio" name="volixta_dbm_interface_mode" value="<?php echo esc_attr($key); ?>" <?php checked($mode, $key); ?>>
                                <span class="vdb-interface-card vdb-interface-card--<?php echo esc_attr($key); ?>">
                                    <span class="vdb-interface-preview" aria-hidden="true"><i></i><b></b><em></em><u></u></span>
                                    <span class="vdb-interface-copy"><strong><?php echo esc_html($label); ?></strong><small><?php echo esc_html($desc); ?></small><em><?php echo esc_html($tag); ?></em></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div id="vdb-interface-preview-status" class="vdb-interface-preview-status" data-mode="<?php echo esc_attr($mode); ?>"><strong><?php
                        /* translators: %s: selected interface mode name. */
                        echo esc_html(sprintf(__('Previewing %s', 'volixta-database-manager'), ucfirst($mode)));
                    ?></strong><span><?php esc_html_e('Choose a design to preview it instantly. Save settings to keep it.', 'volixta-database-manager'); ?></span></div>
                </section>

                <section class="vdb-panel vdb-settings-section">
                    <div class="vdb-panel-head"><div><span class="vdb-eyebrow"><?php esc_html_e('Workspace', 'volixta-database-manager'); ?></span><h2><?php esc_html_e('Table browsing', 'volixta-database-manager'); ?></h2><p><?php esc_html_e('Control how many records are shown on each Table Explorer page.', 'volixta-database-manager'); ?></p></div></div>
                    <div class="vdb-settings-row"><div><strong><?php esc_html_e('Rows per page', 'volixta-database-manager'); ?></strong><small><?php esc_html_e('Larger pages can be slower on very large tables.', 'volixta-database-manager'); ?></small></div><select name="volixta_dbm_rows_per_page"><?php foreach ([25,50,100,200] as $value): ?><option value="<?php echo esc_attr((string) $value); ?>" <?php selected($rows, $value); ?>><?php echo esc_html((string) $value); ?></option><?php endforeach; ?></select></div>
                </section>

                <section class="vdb-panel vdb-settings-section">
                    <div class="vdb-panel-head"><div><span class="vdb-eyebrow"><?php esc_html_e('Reviews', 'volixta-database-manager'); ?></span><h2><?php esc_html_e('WordPress.org review', 'volixta-database-manager'); ?></h2><p><?php esc_html_e('Tell Volixta when you have already reviewed the plugin so review reminders are no longer shown.', 'volixta-database-manager'); ?></p></div></div>
                    <label class="vdb-settings-row vdb-settings-row--review">
                        <div><strong><?php esc_html_e("I've already left a review", 'volixta-database-manager'); ?></strong><small><?php esc_html_e('Hides the review popup and all Leave a review shortcuts. You can turn this off again at any time.', 'volixta-database-manager'); ?></small></div>
                        <span class="vdb-review-toggle">
                            <input type="checkbox" name="volixta_dbm_review_completed" value="1" <?php checked($review_completed); ?>>
                            <span class="vdb-review-toggle-ui" aria-hidden="true"></span>
                        </span>
                    </label>
                </section>

                <div class="vdb-settings-actions"><button class="vdb-button is-primary" type="submit"><?php esc_html_e('Save settings', 'volixta-database-manager'); ?></button><a class="vdb-button is-ghost" href="<?php echo esc_url(admin_url('admin.php?page=volixta-database-setup')); ?>" data-loading-label="Setup Wizard"><?php esc_html_e('Run setup wizard again', 'volixta-database-manager'); ?></a></div>
            </form>
        </div>
        <?php
    }

    public static function register_dashboard_widget(): void {
        if (!volixta_dbm_user_can_manage_database()) return;
        wp_add_dashboard_widget(
            'volixta_dbm_dashboard_widget',
            __('Volixta Database Manager', 'volixta-database-manager'),
            [__CLASS__, 'render_dashboard_widget']
        );
    }

    public static function render_dashboard_widget(): void {
        if (!volixta_dbm_user_can_manage_database()) return;

        $mode = self::interface_mode();
        $review_url = Volixta_Database_Manager_Review::review_url();
        $overview_url = admin_url('admin.php?page=volixta-database');
        $cleanup_url = admin_url('admin.php?page=volixta-database-cleanup');
        $tools_url = admin_url('admin.php?page=volixta-database-tools');

        if (!get_option('volixta_dbm_setup_completed', false)) {
            ?>
            <div class="vdb-dashboard-card vdb-dashboard-card--<?php echo esc_attr($mode); ?>">
                <div class="vdb-dashboard-brand">
                    <span class="vdb-dashboard-logo" aria-hidden="true"><svg viewBox="0 0 48 48"><ellipse cx="24" cy="12" rx="14" ry="6"/><path d="M10 12v12c0 3.3 6.3 6 14 6s14-2.7 14-6V12M10 24v12c0 3.3 6.3 6 14 6s14-2.7 14-6V24"/></svg></span>
                    <div><strong><?php esc_html_e('Database snapshot', 'volixta-database-manager'); ?></strong><small><?php esc_html_e('Finish setup to show live database metrics here.', 'volixta-database-manager'); ?></small></div>
                </div>
                <div class="vdb-dashboard-actions"><a class="vdb-dashboard-primary" href="<?php echo esc_url(admin_url('admin.php?page=volixta-database-setup')); ?>"><?php esc_html_e('Finish setup', 'volixta-database-manager'); ?></a></div>
            </div>
            <?php
            return;
        }

        try {
            $overview = (new Volixta_Database_Manager_DB())->get_overview();
        } catch (Throwable $e) {
            ?>
            <div class="vdb-dashboard-card vdb-dashboard-card--<?php echo esc_attr($mode); ?>">
                <div class="vdb-dashboard-brand"><div><strong><?php esc_html_e('Database snapshot unavailable', 'volixta-database-manager'); ?></strong><small><?php esc_html_e('Open Volixta Database Manager to inspect the database directly.', 'volixta-database-manager'); ?></small></div></div>
                <div class="vdb-dashboard-actions"><a class="vdb-dashboard-primary" href="<?php echo esc_url($overview_url); ?>"><?php esc_html_e('Open Database Manager', 'volixta-database-manager'); ?></a></div>
            </div>
            <?php
            return;
        }

        $tables = isset($overview['tables']) && is_array($overview['tables']) ? $overview['tables'] : [];
        $largest = $tables[0] ?? null;
        $largest_name = is_array($largest) ? (string) ($largest['name'] ?? '') : '';
        $largest_size = is_array($largest) ? (int) ($largest['size_bytes'] ?? 0) : 0;
        ?>
        <div class="vdb-dashboard-card vdb-dashboard-card--<?php echo esc_attr($mode); ?>">
            <div class="vdb-dashboard-brand">
                <span class="vdb-dashboard-logo" aria-hidden="true"><svg viewBox="0 0 48 48"><ellipse cx="24" cy="12" rx="14" ry="6"/><path d="M10 12v12c0 3.3 6.3 6 14 6s14-2.7 14-6V12M10 24v12c0 3.3 6.3 6 14 6s14-2.7 14-6V24"/></svg></span>
                <div><strong><?php esc_html_e('Database snapshot', 'volixta-database-manager'); ?></strong><small><?php esc_html_e('Live values from the current WordPress database.', 'volixta-database-manager'); ?></small></div>
            </div>
            <div class="vdb-dashboard-metrics">
                <div><span><?php esc_html_e('Database size', 'volixta-database-manager'); ?></span><strong><?php echo esc_html(size_format((int) ($overview['size_bytes'] ?? 0), 1)); ?></strong></div>
                <div><span><?php esc_html_e('Tables', 'volixta-database-manager'); ?></span><strong><?php echo esc_html(number_format_i18n((int) ($overview['table_count'] ?? 0))); ?></strong></div>
                <div><span><?php esc_html_e('Autoload', 'volixta-database-manager'); ?></span><strong><?php echo esc_html(size_format((int) ($overview['autoload_bytes'] ?? 0), 1)); ?></strong></div>
                <div><span><?php esc_html_e('Overhead', 'volixta-database-manager'); ?></span><strong><?php echo esc_html(size_format((int) ($overview['free_bytes'] ?? 0), 1)); ?></strong></div>
            </div>
            <?php if ($largest_name !== ''): ?>
                <div class="vdb-dashboard-largest"><span><?php esc_html_e('Largest table', 'volixta-database-manager'); ?></span><strong title="<?php echo esc_attr($largest_name); ?>"><?php echo esc_html($largest_name); ?></strong><small><?php echo esc_html(size_format($largest_size, 1)); ?></small></div>
            <?php endif; ?>
            <div class="vdb-dashboard-links">
                <a href="<?php echo esc_url($overview_url); ?>"><?php esc_html_e('Overview', 'volixta-database-manager'); ?></a>
                <a href="<?php echo esc_url($cleanup_url); ?>"><?php esc_html_e('Cleanup', 'volixta-database-manager'); ?></a>
                <a href="<?php echo esc_url($tools_url); ?>"><?php esc_html_e('Optimization', 'volixta-database-manager'); ?></a>
            </div>
            <div class="vdb-dashboard-actions">
                <a class="vdb-dashboard-primary" href="<?php echo esc_url($overview_url); ?>"><?php esc_html_e('Open Database Manager', 'volixta-database-manager'); ?></a>
                <?php if (Volixta_Database_Manager_Review::can_request_review()): ?>
                    <a class="vdb-dashboard-review" href="<?php echo esc_url($review_url); ?>" target="_blank" rel="noopener noreferrer"><span aria-hidden="true">★</span><?php esc_html_e('Leave a review', 'volixta-database-manager'); ?></a>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    public static function render_page(): void {
        if (!volixta_dbm_user_can_manage_database()) wp_die(esc_html__('You do not have permission to access this page.', 'volixta-database-manager'));
        $view = self::PAGES[self::current_page()] ?? 'overview';
        $titles = [
            'overview' => [__('Database overview', 'volixta-database-manager'), __('See database size, tables, autoload usage and maintenance opportunities.', 'volixta-database-manager')],
            'tables' => [__('Table explorer', 'volixta-database-manager'), __('Browse, filter and edit table rows without leaving WordPress.', 'volixta-database-manager')],
            'options' => [__('Options Explorer', 'volixta-database-manager'), __('Find, edit or delete WordPress options and inspect autoload usage.', 'volixta-database-manager')],
            'cleanup' => [__('Database Cleanup', 'volixta-database-manager'), __('Preview and remove stale WordPress data with retention rules and risk levels.', 'volixta-database-manager')],
            'tools' => [__('Table Optimization', 'volixta-database-manager'), __('Analyze table health and run physical table optimization only when it is worthwhile.', 'volixta-database-manager')],
            'settings' => [__('Settings', 'volixta-database-manager'), __('Choose the Volixta workspace design and general database workspace preferences.', 'volixta-database-manager')],
            'ecosystem' => [__('Volixta Ecosystem', 'volixta-database-manager'), __('Focused WordPress tools that work independently and fit together when you need them.', 'volixta-database-manager')],
        ];
        [$title, $subtitle] = $titles[$view];
        ?>
        <div class="vdb-wrap" data-view="<?php echo esc_attr($view); ?>">
            <div class="vdb-shell">
                <?php self::navigation($view); ?>
                <header class="vdb-header">
                    <div class="vdb-heading"><span class="vdb-eyebrow">Volixta Database</span><h1><?php echo esc_html($title); ?></h1><p><?php echo esc_html($subtitle); ?></p></div>
                    <div class="vdb-global-search-wrap">
                        <div class="vdb-global-search"><svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input id="vdb-global-search" type="search" autocomplete="off" placeholder="<?php esc_attr_e('Search tables, options, tools…', 'volixta-database-manager'); ?>"><kbd>⌘ K</kbd></div>
                        <div id="vdb-search-results" class="vdb-search-results" hidden></div>
                    </div>
                </header>
                <main class="vdb-main">
                    <div id="vdb-notice" class="vdb-notice" hidden></div>
                    <div id="vdb-app" class="vdb-app" aria-live="polite"><?php if ($view === 'settings') { self::render_settings(); } elseif ($view === 'ecosystem') { self::render_ecosystem(); } else { ?><div class="vdb-loading"><span></span><p><?php esc_html_e('Loading database workspace…', 'volixta-database-manager'); ?></p></div><?php } ?></div>
                </main>
            </div>
            <div id="vdb-modal" class="vdb-modal" hidden><div class="vdb-modal-backdrop" data-close-modal></div><div class="vdb-modal-dialog" role="dialog" aria-modal="true"><div id="vdb-modal-content"></div></div></div>
            <div id="vdb-navigation-loader" class="vdb-navigation-loader" hidden aria-live="assertive" aria-busy="true">
                <div class="vdb-navigation-loader-bar"></div>
                <div class="vdb-navigation-loader-card"><span class="vdb-navigation-spinner" aria-hidden="true"></span><div><strong id="vdb-navigation-loader-title"><?php esc_html_e('Loading…', 'volixta-database-manager'); ?></strong><small><?php esc_html_e('Volixta is preparing the next view.', 'volixta-database-manager'); ?></small></div></div>
            </div>
        </div>
        <?php
    }
}
