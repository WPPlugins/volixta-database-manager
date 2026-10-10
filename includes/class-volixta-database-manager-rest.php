<?php
if (!defined('ABSPATH')) exit;

final class Volixta_Database_Manager_REST {
    public static function permission(WP_REST_Request $request): bool|WP_Error {
        if (!volixta_dbm_user_can_manage_database()) {
            return new WP_Error('volixta_dbm_forbidden', __('You do not have permission to manage the database.', 'volixta-database-manager'), ['status' => 403]);
        }

        // This plugin is an interactive wp-admin database workspace, not a remote API.
        // Requiring the WordPress REST nonce deliberately prevents Application Passwords
        // (or other non-cookie REST authentication) from expanding into database-wide access.
        $nonce = (string) $request->get_header('X-WP-Nonce');
        if ($nonce === '') {
            $nonce = (string) $request->get_param('_wpnonce');
        }
        if ($nonce === '' || !wp_verify_nonce($nonce, 'wp_rest')) {
            return new WP_Error('volixta_dbm_invalid_nonce', __('A valid WordPress admin session is required.', 'volixta-database-manager'), ['status' => 403]);
        }

        return true;
    }

    private static function db(): Volixta_Database_Manager_DB {
        return new Volixta_Database_Manager_DB();
    }

    private static function route(string $route, string $methods, callable $callback, array $args = []): void {
        register_rest_route(VOLIXTA_DBM_REST_NAMESPACE, $route, [
            'methods' => $methods,
            'callback' => $callback,
            'permission_callback' => [__CLASS__, 'permission'],
            'args' => $args,
        ]);
    }

    public static function register_routes(): void {
        self::route('/overview', WP_REST_Server::READABLE, [__CLASS__, 'overview']);
        self::route('/tables', WP_REST_Server::READABLE, [__CLASS__, 'tables']);
        self::route('/records', WP_REST_Server::READABLE, [__CLASS__, 'records'], [
            'table' => ['required' => true, 'type' => 'string'],
            'page' => ['type' => 'integer', 'default' => 1, 'sanitize_callback' => 'absint'],
            'per_page' => ['type' => 'integer', 'default' => 50, 'sanitize_callback' => 'absint'],
            'search' => ['type' => 'string', 'default' => ''],
            'filters' => ['type' => 'string', 'default' => '[]'],
            'order_by' => ['type' => 'string', 'default' => ''],
            'order' => ['type' => 'string', 'default' => 'ASC'],
        ]);
        self::route('/row/update', WP_REST_Server::CREATABLE, [__CLASS__, 'update_row']);
        self::route('/row/delete', WP_REST_Server::CREATABLE, [__CLASS__, 'delete_row']);
        self::route('/maintenance', WP_REST_Server::READABLE, [__CLASS__, 'maintenance']);
        self::route('/table/action', WP_REST_Server::CREATABLE, [__CLASS__, 'table_action']);
        self::route('/cleanup', WP_REST_Server::READABLE, [__CLASS__, 'cleanup']);
        self::route('/cleanup/preview', WP_REST_Server::READABLE, [__CLASS__, 'cleanup_preview']);
        self::route('/cleanup/run', WP_REST_Server::CREATABLE, [__CLASS__, 'cleanup_run']);
        self::route('/cleanup/settings', WP_REST_Server::CREATABLE, [__CLASS__, 'cleanup_settings']);
        self::route('/cleanup/duplicate-metadata', WP_REST_Server::READABLE, [__CLASS__, 'duplicate_metadata']);
        self::route('/cleanup/media-report', WP_REST_Server::READABLE, [__CLASS__, 'media_report']);
        self::route('/cleanup/media-exclusions', WP_REST_Server::CREATABLE, [__CLASS__, 'media_exclusions']);
        self::route('/options', WP_REST_Server::READABLE, [__CLASS__, 'options']);
        self::route('/option/update', WP_REST_Server::CREATABLE, [__CLASS__, 'update_option']);
        self::route('/option/delete', WP_REST_Server::CREATABLE, [__CLASS__, 'delete_option']);
        self::route('/search', WP_REST_Server::READABLE, [__CLASS__, 'search']);
    }

    private static function exception(Throwable $e): WP_Error {
        return new WP_Error('volixta_dbm_error', $e->getMessage(), ['status' => 400]);
    }

    public static function overview(): WP_REST_Response|WP_Error {
        try { return rest_ensure_response(self::db()->get_overview()); }
        catch (Throwable $e) { return self::exception($e); }
    }

    public static function tables(): WP_REST_Response|WP_Error {
        try { return rest_ensure_response(self::db()->get_overview()['tables']); }
        catch (Throwable $e) { return self::exception($e); }
    }

    public static function records(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            $filters = json_decode((string) $request->get_param('filters'), true);
            if (!is_array($filters)) $filters = [];
            return rest_ensure_response(self::db()->get_records(
                sanitize_text_field((string) $request->get_param('table')),
                max(1, absint($request->get_param('page'))),
                max(10, absint($request->get_param('per_page'))),
                $filters,
                sanitize_text_field((string) $request->get_param('search')),
                sanitize_text_field((string) $request->get_param('order_by')),
                sanitize_text_field((string) $request->get_param('order'))
            ));
        } catch (Throwable $e) { return self::exception($e); }
    }

    public static function update_row(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            $data = $request->get_json_params();
            if (!is_array($data)) $data = [];
            $updated = self::db()->update_row(
                sanitize_text_field((string) ($data['table'] ?? '')),
                is_array($data['data'] ?? null) ? $data['data'] : [],
                is_array($data['where'] ?? null) ? $data['where'] : [],
                (string) ($data['confirmation'] ?? '')
            );
            return rest_ensure_response(['success' => $updated !== false, 'updated' => (int) $updated]);
        } catch (Throwable $e) { return self::exception($e); }
    }

    public static function delete_row(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            $data = $request->get_json_params();
            if (!is_array($data)) $data = [];
            $deleted = self::db()->delete_row(
                sanitize_text_field((string) ($data['table'] ?? '')),
                is_array($data['where'] ?? null) ? $data['where'] : [],
                (string) ($data['confirmation'] ?? '')
            );
            return rest_ensure_response(['success' => $deleted !== false, 'deleted' => (int) $deleted]);
        } catch (Throwable $e) { return self::exception($e); }
    }

    public static function maintenance(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            return rest_ensure_response(self::db()->get_maintenance(
                max(1, absint($request->get_param('page') ?: 1)),
                max(1, min(150, absint($request->get_param('per_page') ?: 75)))
            ));
        }
        catch (Throwable $e) { return self::exception($e); }
    }

    public static function table_action(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            $data = $request->get_json_params();
            if (!is_array($data)) $data = [];
            $result = self::db()->table_action(
                sanitize_text_field((string) ($data['table'] ?? '')),
                sanitize_text_field((string) ($data['action'] ?? '')),
                (string) ($data['confirmation'] ?? '')
            );
            return rest_ensure_response(array_merge(['success' => true], $result));
        } catch (Throwable $e) { return self::exception($e); }
    }


    private static function cleanup_settings_from_request(WP_REST_Request $request): array {
        $settings = [];
        foreach (['revision_keep', 'revision_days', 'auto_draft_days', 'trash_days'] as $key) {
            if ($request->has_param($key)) {
                $settings[$key] = absint($request->get_param($key));
            }
        }
        return $settings;
    }

    public static function cleanup(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            return rest_ensure_response(self::db()->get_cleanup(self::cleanup_settings_from_request($request)));
        } catch (Throwable $e) { return self::exception($e); }
    }

    public static function cleanup_preview(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            $category = sanitize_key((string) $request->get_param('category'));
            return rest_ensure_response(self::db()->cleanup_preview(
                $category,
                self::cleanup_settings_from_request($request),
                max(1, min(100, absint($request->get_param('limit') ?: 25)))
            ));
        } catch (Throwable $e) { return self::exception($e); }
    }

    public static function cleanup_run(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            $data = $request->get_json_params();
            if (!is_array($data)) $data = [];
            $settings = is_array($data['settings'] ?? null) ? $data['settings'] : [];
            return rest_ensure_response(self::db()->run_cleanup_batch(
                sanitize_key((string) ($data['category'] ?? '')),
                $settings,
                max(1, min(100, absint($data['limit'] ?? 100))),
                (string) ($data['confirmation'] ?? '')
            ));
        } catch (Throwable $e) { return self::exception($e); }
    }

    public static function cleanup_settings(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            $data = $request->get_json_params();
            if (!is_array($data)) $data = [];
            $settings = self::db()->save_cleanup_settings(is_array($data) ? $data : []);
            if (class_exists('Volixta_Database_Manager')) {
                Volixta_Database_Manager::sync_cleanup_schedule($settings);
            }
            return rest_ensure_response(['success' => true, 'settings' => $settings]);
        } catch (Throwable $e) { return self::exception($e); }
    }

    public static function duplicate_metadata(): WP_REST_Response|WP_Error {
        try { return rest_ensure_response((new Volixta_Database_Manager_Insights())->duplicate_metadata_report()); }
        catch (Throwable $e) { return self::exception($e); }
    }

    public static function media_report(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            return rest_ensure_response((new Volixta_Database_Manager_Insights())->media_report(
                max(0, absint($request->get_param('after_id')))
            ));
        } catch (Throwable $e) { return self::exception($e); }
    }

    public static function media_exclusions(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            $payload = $request->get_json_params();
            if (!is_array($payload) || !isset($payload['ids']) || !is_array($payload['ids'])) {
                throw new InvalidArgumentException('A list of attachment IDs is required.');
            }
            return rest_ensure_response([
                'success' => true,
                'ids' => (new Volixta_Database_Manager_Insights())->set_media_exclusions($payload['ids']),
            ]);
        } catch (Throwable $e) { return self::exception($e); }
    }

    public static function options(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            return rest_ensure_response(self::db()->get_options(
                sanitize_text_field((string) $request->get_param('search')),
                sanitize_key((string) ($request->get_param('scope') ?: 'name')),
                sanitize_key((string) ($request->get_param('autoload') ?: 'all')),
                max(1, absint($request->get_param('page') ?: 1)),
                max(10, absint($request->get_param('per_page') ?: 50))
            ));
        } catch (Throwable $e) { return self::exception($e); }
    }

    public static function update_option(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            $data = $request->get_json_params();
            if (!is_array($data)) $data = [];
            $name = sanitize_text_field((string) ($data['name'] ?? ''));
            if ($name === '') throw new InvalidArgumentException('Missing option name.');
            $success = self::db()->update_option_value(
                $name,
                (string) ($data['value'] ?? ''),
                sanitize_key((string) ($data['autoload'] ?? 'preserve')),
                !empty($data['force']),
                (string) ($data['confirmation'] ?? '')
            );
            return rest_ensure_response(['success' => $success]);
        } catch (Throwable $e) { return self::exception($e); }
    }


    public static function delete_option(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            $data = $request->get_json_params();
            if (!is_array($data)) $data = [];
            $name = sanitize_text_field((string) ($data['name'] ?? ''));
            if ($name === '') throw new InvalidArgumentException('Missing option name.');
            return rest_ensure_response(self::db()->delete_option_value(
                $name,
                !empty($data['force']),
                (string) ($data['confirmation'] ?? '')
            ));
        } catch (Throwable $e) { return self::exception($e); }
    }

    public static function search(WP_REST_Request $request): WP_REST_Response|WP_Error {
        try {
            return rest_ensure_response(self::db()->global_search(sanitize_text_field((string) $request->get_param('q'))));
        } catch (Throwable $e) { return self::exception($e); }
    }
}
