<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This class is an intentional database-management/inspection layer. It must query live database state directly; caching these reads would make table, option, cleanup and maintenance results stale or misleading.

final class Volixta_Database_Manager_DB {
    /**
     * Defensive matching for credential identifiers used by WordPress and plugins.
     * This is deliberately conservative: these values belong in their provider's
     * settings screen, not in a general-purpose database browser.
     * The expression is shared by the PHP checks and SQL result filtering.
     */
    private const SENSITIVE_IDENTIFIER_PATTERN = '(api[_-]?keys?|client[_-]?secret|consumer[_-]?key|consumer[_-]?secret|private[_-]?key|activation[_-]?key|reset[_-]?key|access[_-]?tokens?|refresh[_-]?tokens?|password|passwd|user[_-]?pass|credential|(^|[_-])(secrets?|tokens?|authorization|auth[_-]?key|session[_-]?key|license[_-]?key)([_-]|$))';

    /**
     * An allowlist rather than a blacklist controls which WordPress option values
     * can be sent to the browser. Third-party settings are undisclosed by default,
     * even when they have innocent names (e.g. my_plugin_settings).
     * This is intentionally NOT a list of options that can bypass credential checks.
     */
    private const PUBLIC_OPTION_NAMES = [
        'blogname', 'blogdescription', 'siteurl', 'home', 'admin_email',
        'date_format', 'time_format', 'timezone_string', 'gmt_offset',
        'start_of_week', 'posts_per_page', 'posts_per_rss',
        'rss_use_excerpt', 'default_comment_status', 'default_ping_status',
        'blog_public', 'show_on_front', 'page_on_front', 'page_for_posts',
        'permalink_structure', 'category_base', 'tag_base',
        'uploads_use_yearmonth_folders', 'thumbnail_size_w', 'thumbnail_size_h',
        'thumbnail_crop', 'medium_size_w', 'medium_size_h',
        'large_size_w', 'large_size_h', 'avatar_default', 'avatar_rating',
        'show_avatars', 'use_smilies', 'require_name_email', 'comment_moderation',
        'comments_per_page', 'default_comments_page', 'thread_comments',
        'thread_comments_depth', 'close_comments_for_old_posts',
        'close_comments_days_old', 'links_updated_date_format', 'WPLANG',
    ];

    /** Only routine, documented WordPress metadata is displayed/edited. */
    private const PUBLIC_META_NAMES = [
        '_thumbnail_id', '_edit_last', '_edit_lock', '_wp_page_template',
        '_wp_attachment_image_alt',
    ];

    private const REDACTED_VALUE = '[Protected]';

    private function public_option_name(string $name): bool {
        return !$this->is_protected_option_name($name)
            && in_array($name, self::PUBLIC_OPTION_NAMES, true);
    }

    private function public_meta_name(string $name): bool {
        return !$this->is_sensitive_identifier($name)
            && in_array($name, self::PUBLIC_META_NAMES, true);
    }

    /**
     * A known-safe key can still contain a secret/JSON/serialized payload after
     * another extension has overwritten it. Such values are never returned.
     */
    private function is_safe_public_scalar(string $value, bool $enforce_size = true): bool {
        if (($enforce_size && strlen($value) > 2048) || is_serialized($value)) return false;
        $trimmed = ltrim($value);
        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) return false;
        if (preg_match('~-----BEGIN [A-Z ]*PRIVATE KEY-----|\b(?:bearer\s+[a-z0-9._-]+|sk-[a-z0-9_-]{12,}|gh[pousr]_[a-z0-9_]{12,}|xox[baprs]-[a-z0-9-]+)\b~i', $value)) return false;
        if (preg_match('~[\"\']?(?:api[_-]?key|client[_-]?secret|access[_-]?token|refresh[_-]?token|password|private[_-]?key|authorization)[\"\']?\s*[:=]~i', $value)) return false;
        return true;
    }

    /** Recognize common key/value schemas without relying on the table name. */
    private function key_value_fields(array $column_map): array {
        foreach ([
            ['option_name', 'option_value'], ['meta_key', 'meta_value'],
            ['setting_name', 'setting_value'], ['config_key', 'config_value'],
            ['name', 'value'], ['key', 'value'],
        ] as $pair) {
            if (isset($column_map[$pair[0]], $column_map[$pair[1]])) return $pair;
        }
        return [];
    }

    /** Database column policy shared by projection, filtering and mutations. */
    private function protected_column_names(array $column_map): array {
        $names = array_keys($column_map);
        $pair = $this->key_value_fields($column_map);
        return array_values(array_filter($names, function (string $name) use ($column_map, $pair): bool {
            if ($this->is_sensitive_identifier($name)) return true;
            if ($pair && $name === $pair[1]) return true;
            $type = strtolower((string) ($column_map[$name]['type'] ?? ''));
            // JSON/configuration payloads in unfamiliar plugin tables cannot be
            // assumed public just because the column name isn't 'api_key'.
            if (str_contains($type, 'json')) return true;
            return preg_match('~(^|[_-])(settings?|config(?:uration)?|payload|credentials?|secrets?)([_-]|$)~i', $name) === 1;
        }));
    }

    private function is_sensitive_identifier(string $name): bool {
        return preg_match('~' . self::SENSITIVE_IDENTIFIER_PATTERN . '~i', $name) === 1;
    }

    private function is_protected_option_name(string $name): bool {
        // Protect both the default namespace and custom connector setting names.
        if (str_starts_with(strtolower($name), 'connectors_')) return true;
        foreach ($this->connector_credential_option_names() as $registered_name) {
            if (strcasecmp($name, $registered_name) === 0) return true;
        }
        return $this->is_sensitive_identifier($name);
    }

    public function get_table_names(): array {
        global $wpdb;
        $tables = $wpdb->get_col('SHOW TABLES');
        return array_values(array_filter(array_map('strval', is_array($tables) ? $tables : [])));
    }

    public function table_exists(string $table): bool {
        return $table !== '' && in_array($table, $this->get_table_names(), true);
    }

    private function table_identifier(string $table): string {
        if (!$this->table_exists($table)) {
            throw new InvalidArgumentException('Unknown table.');
        }
        return $table;
    }

    /**
     * Returns option names used by the WordPress Connectors API for credentials.
     *
     * WordPress 7.0+ exposes connector metadata through wp_get_connectors().
     * Earlier WordPress versions simply return an empty list here.
     */
    private function connector_credential_option_names(): array {
        if (!function_exists('wp_get_connectors')) return [];

        $names = [];
        foreach (wp_get_connectors() as $connector) {
            if (!is_array($connector)) continue;
            $authentication = $connector['authentication'] ?? null;
            if (!is_array($authentication)) continue;

            // Protect every connector-owned stored credential, including future
            // authentication methods that may use setting_name. A connector with
            // method=none does not have credentials to protect.
            $method = (string) ($authentication['method'] ?? '');
            if ($method === 'none') continue;

            $setting_name = (string) ($authentication['setting_name'] ?? '');
            if ($setting_name !== '') $names[] = $setting_name;
        }

        return array_values(array_unique($names));
    }

    /**
     * Detects WordPress-managed connector credential options without reading them.
     */
    private function is_connector_credential_option(string $name): bool {
        return $this->is_protected_option_name($name);
    }

    /**
     * Builds a prepared SQL condition matching WordPress-managed connector credentials.
     * The result contains no request-controlled SQL syntax.
     */
    private function connector_credential_sql_condition(string $name_column = 'option_name'): string {
        global $wpdb;

        $conditions = [
            $wpdb->prepare(
                'LOWER(%i) LIKE %s',
                $name_column,
                $wpdb->esc_like('connectors_') . '%'
            ),
        ];

        // Avoid exposing password/token/API-key options from other plugins too.
        // MySQL/MariaDB REGEXP is supported on the minimum WordPress database versions.
        $conditions[] = $wpdb->prepare(
            'LOWER(%i) REGEXP %s',
            $name_column,
            self::SENSITIVE_IDENTIFIER_PATTERN
        );

        $registered = $this->connector_credential_option_names();
        if ($registered) {
            $registered_sql = '';
            foreach ($registered as $setting_name) {
                $value_sql = $wpdb->prepare('%s', strtolower($setting_name));
                $registered_sql = $registered_sql === ''
                    ? $value_sql
                    : sprintf('%s, %s', $registered_sql, $value_sql);
            }
            $conditions[] = sprintf('LOWER(%s) IN (%s)', $wpdb->prepare('%i', $name_column), $registered_sql);
        }

        return '(' . implode(' OR ', $conditions) . ')';
    }

    private function assert_option_is_not_connector_credential(string $name): void {
        if ($this->is_connector_credential_option($name)) {
            throw new RuntimeException(
                'Sensitive credentials are protected. Manage them from their original settings screen.'
            );
        }
    }


    public function get_columns(string $table): array {
        global $wpdb;
        $table = $this->table_identifier($table);
        $rows = $wpdb->get_results(
            $wpdb->prepare('DESCRIBE %i', $table),
            ARRAY_A
        );
        $rows = is_array($rows) ? $rows : [];
        $columns = [];
        foreach ($rows as $row) {
            $columns[] = [
                'name' => (string) ($row['Field'] ?? ''),
                'type' => (string) ($row['Type'] ?? ''),
                'nullable' => strtoupper((string) ($row['Null'] ?? '')) === 'YES',
                'key' => (string) ($row['Key'] ?? ''),
                'default' => null, // SQL defaults may themselves be credentials.
                'extra' => (string) ($row['Extra'] ?? ''),
            ];
        }
        return $columns;
    }

    public function get_primary_key(string $table): array {
        $keys = [];
        foreach ($this->get_columns($table) as $column) {
            if (($column['key'] ?? '') === 'PRI') {
                $keys[] = $column['name'];
            }
        }
        return $keys;
    }

    private function wordpress_table_role(string $table): ?string {
        global $wpdb;
        $known_core_tables = array_values(array_unique(array_merge(
            $wpdb->tables('all', true),
            $wpdb->tables('global', true),
            is_multisite() ? $wpdb->tables('ms_global', true) : []
        )));
        if (in_array($table, $known_core_tables, true)) {
            return $table === $wpdb->options ? 'options' : 'core';
        }

        $base_prefix = (string) $wpdb->base_prefix;
        if ($base_prefix === '' || !str_starts_with($table, $base_prefix)) return null;

        $relative = substr($table, strlen($base_prefix));
        if ($relative === false || $relative === '') return null;
        if (preg_match('/^\d+_(.+)$/', $relative, $match)) {
            $relative = (string) $match[1];
        }

        $site_tables = [
            'posts', 'postmeta', 'comments', 'commentmeta', 'terms', 'termmeta',
            'term_taxonomy', 'term_relationships', 'options', 'links',
        ];
        $network_tables = [
            'users', 'usermeta', 'blogs', 'blogmeta', 'signups', 'site', 'sitemeta',
            'registration_log', 'blog_versions', 'sitecategories',
        ];
        if (!in_array($relative, array_merge($site_tables, $network_tables), true)) return null;
        return $relative === 'options' ? 'options' : 'core';
    }

    /**
     * Core content is edited using the relevant WordPress APIs. Sensitive core
     * data, network tables, and other sites' tables remain read-only here.
     */
    private function core_content_kind(string $table): string {
        global $wpdb;
        $supported = [
            $wpdb->posts => 'post',
            $wpdb->postmeta => 'postmeta',
            $wpdb->comments => 'comment',
            $wpdb->commentmeta => 'commentmeta',
            $wpdb->termmeta => 'termmeta',
        ];
        return $supported[$table] ?? '';
    }

    public function get_table_mutation_policy(string $table): array {
        $this->table_identifier($table);
        $primary = $this->get_primary_key($table);
        $role = $this->wordpress_table_role($table);
        $kind = $this->core_content_kind($table);
        $allowed = [
            'post' => [
                'post_author', 'post_date', 'post_date_gmt', 'post_content',
                'post_title', 'post_excerpt', 'post_status', 'comment_status',
                'ping_status', 'post_password', 'post_name', 'to_ping', 'pinged',
                'post_content_filtered', 'post_parent', 'menu_order',
            ],
            'postmeta' => ['meta_value'],
            'comment' => [
                'comment_post_ID', 'comment_author', 'comment_author_email',
                'comment_author_url', 'comment_author_IP', 'comment_date',
                'comment_date_gmt', 'comment_content', 'comment_karma',
                'comment_approved', 'comment_agent', 'comment_type',
                'comment_parent', 'user_id',
            ],
            'commentmeta' => ['meta_value'],
            'termmeta' => ['meta_value'],
        ];
        $is_unknown_key_value = $role === null && $this->key_value_fields($this->column_map($table));
        $can_mutate = (bool) $primary && ($role === null || $kind !== '')
            && !$is_unknown_key_value
            && !array_intersect($primary, $this->protected_column_names($this->column_map($table)));
        $reason = '';
        if (!$primary) {
            $reason = 'This table has no reliable primary key.';
        } elseif ($is_unknown_key_value) {
            $reason = 'Unrecognized key/value configuration tables are read-only to protect third-party credentials.';
        } elseif ($role === 'options') {
            $reason = 'WordPress options are read-only in Table Explorer. Use Options Explorer, which protects credentials and WordPress option caches.';
        } elseif ($role !== null && $kind === '') {
            $reason = 'This WordPress core/system table is protected. Edit its records through the dedicated WordPress interface.';
        }
        $editable = $kind !== '' ? $allowed[$kind] : array_keys($this->column_map($table));
        $editable = array_values(array_diff($editable, $primary));
        $protected_for_edits = $this->protected_column_names($this->column_map($table));
        if (in_array($kind, ['postmeta', 'commentmeta', 'termmeta'], true)) {
            // Only rows with a public meta_key may edit meta_value (verified again
            // by the server, after looking up the row's primary key).
            $protected_for_edits = array_values(array_diff($protected_for_edits, ['meta_value']));
        }
        $editable = array_values(array_diff($editable, $protected_for_edits));
        foreach ($this->get_columns($table) as $col) {
            if (str_contains(strtolower((string) ($col['extra'] ?? '')), 'generated')) {
                $editable = array_values(array_diff($editable, [(string) $col['name']]));
            }
        }
        return [
            'can_update' => $can_mutate && !empty($editable),
            'can_delete' => $can_mutate,
            'reason' => $reason,
            'recommended_view' => $role === 'options' ? 'options' : '',
            'primary_key' => $primary,
            'editable_columns' => $can_mutate ? $editable : [],
            'core_content' => $kind !== '',
        ];
    }

    private function assert_row_confirmation(string $table, string $confirmation): void {
        if (!hash_equals($table, $confirmation)) {
            throw new RuntimeException('Type the exact table name to confirm this operation.');
        }
    }

    private function assert_generic_mutation_allowed(string $table, string $operation): void {
        $policy = $this->get_table_mutation_policy($table);
        $key = $operation === 'delete' ? 'can_delete' : 'can_update';
        if (empty($policy[$key])) {
            throw new RuntimeException(
                esc_html((string) ($policy['reason'] ?? 'This table is read-only in the generic explorer.'))
            );
        }
    }


    public function get_overview(): array {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_ROWS AS rows_estimate,
                        DATA_LENGTH AS data_bytes, INDEX_LENGTH AS index_bytes, DATA_FREE AS free_bytes,
                        TABLE_COLLATION AS collation
                 FROM INFORMATION_SCHEMA.TABLES
                 WHERE TABLE_SCHEMA = %s AND TABLE_TYPE = 'BASE TABLE'
                 ORDER BY TABLE_NAME",
                DB_NAME
            ),
            ARRAY_A
        );
        $rows = is_array($rows) ? $rows : [];
        $core_tables = array_values(array_unique(array_merge(
            $wpdb->tables('all', true),
            $wpdb->tables('global', true),
            is_multisite() ? $wpdb->tables('ms_global', true) : []
        )));
        $tables = [];
        $total_size = 0;
        $total_rows = 0;
        $total_free = 0;
        foreach ($rows as $row) {
            $data = (int) ($row['data_bytes'] ?? 0);
            $index = (int) ($row['index_bytes'] ?? 0);
            $free = (int) ($row['free_bytes'] ?? 0);
            $estimate = max(0, (int) ($row['rows_estimate'] ?? 0));
            $size = $data + $index;
            $total_size += $size;
            $total_rows += $estimate;
            $total_free += $free;
            $tables[] = [
                'name' => (string) ($row['name'] ?? ''),
                'engine' => (string) ($row['engine'] ?? ''),
                'rows' => $estimate,
                'data_bytes' => $data,
                'index_bytes' => $index,
                'size_bytes' => $size,
                'free_bytes' => $free,
                'collation' => (string) ($row['collation'] ?? ''),
                'kind' => (in_array((string) ($row['name'] ?? ''), $core_tables, true) || $this->wordpress_table_role((string) ($row['name'] ?? '')) !== null) ? 'core' : 'custom',
            ];
        }

        usort($tables, static fn(array $a, array $b): int => ($b['size_bytes'] <=> $a['size_bytes']));

        return [
            'database' => DB_NAME,
            'prefix' => $wpdb->prefix,
            'table_count' => count($tables),
            'rows_estimate' => $total_rows,
            'size_bytes' => $total_size,
            'free_bytes' => $total_free,
            'autoload_bytes' => $this->get_autoload_size(),
            'tables' => $tables,
        ];
    }


    private function database_variable(string $name): ?string {
        global $wpdb;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) return null;
        $row = $wpdb->get_row(
            $wpdb->prepare('SHOW SESSION VARIABLES LIKE %s', $name),
            ARRAY_A
        );
        if (!is_array($row) || !array_key_exists('Value', $row)) return null;
        return (string) $row['Value'];
    }

    private function database_server_info(): array {
        global $wpdb;
        $raw = (string) $wpdb->get_var('SELECT VERSION()');
        $type = 'MySQL';
        if (stripos($raw, 'mariadb') !== false) $type = 'MariaDB';
        elseif (stripos($raw, 'percona') !== false) $type = 'Percona';

        $version = '0.0.0';
        if ($type === 'MariaDB' && preg_match('/(\d+\.\d+(?:\.\d+)?)-MariaDB/i', $raw, $match)) {
            $version = $match[1];
        } elseif (preg_match('/(\d+\.\d+(?:\.\d+)?)/', $raw, $match)) {
            $version = $match[1];
        }

        $file_per_table_raw = $this->database_variable('innodb_file_per_table');
        $defragment_raw = $this->database_variable('innodb_defragment');
        $file_per_table = $file_per_table_raw !== null && strtoupper($file_per_table_raw) === 'ON';
        $defragment = $defragment_raw !== null && strtoupper($defragment_raw) === 'ON';

        return [
            'type' => $type,
            'version' => $version,
            'raw_version' => $raw,
            'innodb_file_per_table' => $file_per_table,
            'innodb_file_per_table_available' => $file_per_table_raw !== null,
            'innodb_defragment' => $defragment,
            'innodb_defragment_available' => $defragment_raw !== null,
        ];
    }

    private function optimization_capability(string $engine, array $server): array {
        $engine_normalized = strtoupper(trim($engine));
        $supported = in_array($engine_normalized, ['MYISAM', 'INNODB', 'ARCHIVE', 'ARIA'], true);
        if (!$supported) {
            return [
                'supported' => false,
                'optimizable' => false,
                'reason' => $engine !== '' ? sprintf('%s does not support this optimization workflow.', $engine) : 'Unknown storage engine.',
            ];
        }

        if (in_array($engine_normalized, ['MYISAM', 'ARCHIVE', 'ARIA'], true)) {
            return ['supported' => true, 'optimizable' => true, 'reason' => 'Supported storage engine.'];
        }

        $type = (string) ($server['type'] ?? 'MySQL');
        $version = (string) ($server['version'] ?? '0.0.0');
        $file_per_table = !empty($server['innodb_file_per_table']);
        $defragment = !empty($server['innodb_defragment']);

        if (in_array($type, ['MySQL', 'Percona'], true) && version_compare($version, '5.7', '>=')) {
            return ['supported' => true, 'optimizable' => true, 'reason' => 'InnoDB online DDL is available on this server.'];
        }

        if ($type === 'MariaDB') {
            if ($file_per_table) {
                return ['supported' => true, 'optimizable' => true, 'reason' => 'InnoDB file-per-table is enabled.'];
            }
            if (version_compare($version, '10.1.1', '>=') && $defragment) {
                return ['supported' => true, 'optimizable' => true, 'reason' => 'MariaDB InnoDB defragmentation is enabled.'];
            }
            return [
                'supported' => true,
                'optimizable' => false,
                'reason' => 'InnoDB optimization is not recommended with the current MariaDB settings.',
            ];
        }

        return [
            'supported' => true,
            'optimizable' => false,
            'reason' => 'This InnoDB server configuration cannot be verified as safely optimizable.',
        ];
    }

    private function maintenance_row_info(array $row, array $server): array {
        $name = (string) ($row['name'] ?? '');
        $engine = (string) ($row['engine'] ?? '');
        $capability = $this->optimization_capability($engine, $server);
        $raw_free = max(0, (int) ($row['free_bytes'] ?? 0));
        $data_bytes = max(0, (int) ($row['data_bytes'] ?? 0));
        $index_bytes = max(0, (int) ($row['index_bytes'] ?? 0));
        $size_bytes = $data_bytes + $index_bytes;
        $engine_normalized = strtoupper(trim($engine));
        $is_innodb = $engine_normalized === 'INNODB';
        $file_per_table = !empty($server['innodb_file_per_table']);
        $repairable = in_array($engine_normalized, ['MYISAM', 'ARCHIVE', 'CSV', 'ARIA'], true);

        // DATA_FREE for a shared InnoDB tablespace is not attributable to one table.
        $effective_free = ($is_innodb && !$file_per_table) ? 0 : $raw_free;
        $ratio = $size_bytes > 0 ? min(1, $effective_free / $size_bytes) : 0.0;
        $optimizable = !empty($capability['optimizable']);
        $recommended = false;
        $status = 'unsupported';

        if (!empty($capability['supported'])) {
            if (!$optimizable) {
                $status = 'blocked';
            } elseif ($is_innodb) {
                // InnoDB DATA_FREE is only a hint. Suggest a rebuild only when the signal is
                // substantial, file-per-table is enabled, and the table itself is not tiny.
                $recommended = $file_per_table
                    && $size_bytes >= (32 * 1024 * 1024)
                    && $effective_free >= (16 * 1024 * 1024)
                    && $ratio >= 0.20;
                $status = $recommended ? 'recommended' : 'available';
            } else {
                // For engines where DATA_FREE is more meaningful, require both an absolute
                // and relative amount before calling an optimization worthwhile.
                $recommended = $effective_free >= (1024 * 1024) && $ratio >= 0.10;
                $status = $recommended ? 'recommended' : ($effective_free > 0 ? 'available' : 'noop');
            }
        }

        $reason = (string) ($capability['reason'] ?? '');
        if ($status === 'recommended' && $is_innodb) {
            $reason = 'Large InnoDB free-space signal with file-per-table enabled. Optimization may be worthwhile.';
        } elseif ($status === 'recommended') {
            $reason = 'Reported free space is at least 1 MB and 10% of the table size.';
        } elseif ($status === 'noop') {
            $reason = 'No meaningful free space is currently reported for this table.';
        } elseif ($status === 'available' && $is_innodb) {
            $reason = 'OPTIMIZE is available, but Volixta does not see a strong enough signal to recommend rebuilding this InnoDB table.';
        }

        return [
            'name' => $name,
            'engine' => $engine,
            'rows' => max(0, (int) ($row['rows_estimate'] ?? 0)),
            'data_bytes' => $data_bytes,
            'index_bytes' => $index_bytes,
            'size_bytes' => $size_bytes,
            'free_bytes' => $effective_free,
            'raw_free_bytes' => $raw_free,
            'free_ratio' => round($ratio, 4),
            'collation' => (string) ($row['collation'] ?? ''),
            'supported' => !empty($capability['supported']),
            'optimizable' => $optimizable,
            'checkable' => $engine_normalized !== '',
            'repairable' => $repairable,
            'repair_reason' => $repairable ? 'REPAIR TABLE is supported for this storage engine.' : 'REPAIR TABLE is reserved for MyISAM, Archive, CSV and Aria tables.',
            'recommended' => $recommended,
            'status' => $status,
            'reason' => $reason,
            'overhead_reliable' => !$is_innodb,
            'overhead_note' => $is_innodb
                ? ($file_per_table ? 'InnoDB DATA_FREE is an estimate, not guaranteed reclaimable disk space.' : 'InnoDB uses a shared tablespace; per-table free space is hidden because it is not reliable.')
                : 'Free space reported by the storage engine.',
        ];
    }


    private function maintenance_table_info(string $table, ?array $server = null): array {
        global $wpdb;
        $table = $this->table_identifier($table);
        $server ??= $this->database_server_info();
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_ROWS AS rows_estimate,
                        DATA_LENGTH AS data_bytes, INDEX_LENGTH AS index_bytes, DATA_FREE AS free_bytes,
                        TABLE_COLLATION AS collation
                 FROM INFORMATION_SCHEMA.TABLES
                 WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND TABLE_TYPE = 'BASE TABLE'
                 LIMIT 1",
                DB_NAME,
                $table
            ),
            ARRAY_A
        );
        if (!is_array($row)) throw new RuntimeException('Table information is unavailable.');
        return $this->maintenance_row_info($row, $server);
    }


    public function get_maintenance(): array {
        global $wpdb;
        $server = $this->database_server_info();
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_ROWS AS rows_estimate,
                        DATA_LENGTH AS data_bytes, INDEX_LENGTH AS index_bytes, DATA_FREE AS free_bytes,
                        TABLE_COLLATION AS collation
                 FROM INFORMATION_SCHEMA.TABLES
                 WHERE TABLE_SCHEMA = %s AND TABLE_TYPE = 'BASE TABLE'
                 ORDER BY TABLE_NAME",
                DB_NAME
            ),
            ARRAY_A
        );
        $rows = is_array($rows) ? $rows : [];
        $tables = [];
        $total_size = 0;
        $total_overhead = 0;
        $supported = 0;
        $optimizable = 0;
        $recommended = 0;
        $repairable = 0;

        foreach ($rows as $row) {
            $table = $this->maintenance_row_info($row, $server);
            $tables[] = $table;
            $total_size += (int) $table['size_bytes'];
            if ($table['optimizable']) $total_overhead += (int) $table['free_bytes'];
            if ($table['supported']) $supported++;
            if ($table['optimizable']) $optimizable++;
            if ($table['recommended']) $recommended++;
            if ($table['repairable']) $repairable++;
        }

        usort($tables, static function(array $a, array $b): int {
            if ($a['recommended'] !== $b['recommended']) return $a['recommended'] ? -1 : 1;
            if ($a['free_bytes'] !== $b['free_bytes']) return $b['free_bytes'] <=> $a['free_bytes'];
            return strcmp($a['name'], $b['name']);
        });

        return [
            'server' => $server,
            'summary' => [
                'table_count' => count($tables),
                'supported_count' => $supported,
                'optimizable_count' => $optimizable,
                'recommended_count' => $recommended,
                'repairable_count' => $repairable,
                'size_bytes' => $total_size,
                'overhead_bytes' => $total_overhead,
            ],
            'tables' => $tables,
        ];
    }


    private function get_autoload_size(): int {
        global $wpdb;
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COALESCE(SUM(LENGTH(option_name) + LENGTH(option_value)), 0)
                 FROM %i
                 WHERE autoload IN (%s, %s, %s, %s)',
                $wpdb->options,
                'yes',
                'on',
                'auto-on',
                'auto'
            )
        );
    }

    private function column_map(string $table): array {
        $map = [];
        foreach ($this->get_columns($table) as $column) {
            $map[$column['name']] = $column;
        }
        return $map;
    }


    public function get_records(string $table, int $page, int $per_page, array $filters = [], string $search = '', string $order_by = '', string $order = 'ASC'): array {
        global $wpdb;
        $table = $this->table_identifier($table);
        $columns = $this->get_columns($table);
        $column_map = [];
        foreach ($columns as $column) {
            $column_map[(string) $column['name']] = $column;
        }
        $column_names = array_keys($column_map);
        $protected_columns = $this->protected_column_names($column_map);

        /*
         * Build the WHERE clause from independently prepared fragments. Operators
         * are selected only from fixed branches; identifiers use %i and values use
         * %s, so no request data is ever treated as SQL syntax.
         */
        $where_sql = '';
        if (isset($column_map['option_name'], $column_map['option_value'])) {
            // Never expose credential options, including in copied or custom options tables.
            $where_sql = sprintf(' WHERE NOT %s', $this->connector_credential_sql_condition());
        }
        $key_value_pair = $this->key_value_fields($column_map);
        if ($key_value_pair && $key_value_pair[0] !== 'option_name') {
            // For copied metadata and unfamiliar plugin key/value tables, do
            // not let a credential row appear through a custom column name.
            $sensitive_entry = $this->connector_credential_sql_condition($key_value_pair[0]);
            $where_sql .= $where_sql === ''
                ? sprintf(' WHERE NOT %s', $sensitive_entry)
                : sprintf(' AND NOT %s', $sensitive_entry);
        }
        foreach ($filters as $filter) {
            if (!is_array($filter)) continue;
            $column = isset($filter['column']) ? sanitize_text_field((string) $filter['column']) : '';
            $operator = strtoupper(trim((string) ($filter['operator'] ?? '=')));
            $value = $filter['value'] ?? '';
            if (!isset($column_map[$column]) || in_array($column, $protected_columns, true)) continue;

            $clause = '';
            if ($operator === 'IS NULL') {
                $clause = $wpdb->prepare('%i IS NULL', $column);
            } elseif ($operator === 'IS NOT NULL') {
                $clause = $wpdb->prepare('%i IS NOT NULL', $column);
            } elseif ($operator === 'IN' || $operator === 'NOT IN') {
                $parts = array_values(array_filter(
                    array_map('trim', explode(',', (string) $value)),
                    static fn($item): bool => $item !== ''
                ));
                if (!$parts) continue;

                $list_sql = '';
                foreach ($parts as $part) {
                    $value_sql = $wpdb->prepare('%s', $part);
                    $list_sql = $list_sql === ''
                        ? $value_sql
                        : sprintf('%s, %s', $list_sql, $value_sql);
                }
                $column_sql = $wpdb->prepare('%i', $column);
                $clause = $operator === 'IN'
                    ? sprintf('%s IN (%s)', $column_sql, $list_sql)
                    : sprintf('%s NOT IN (%s)', $column_sql, $list_sql);
            } elseif ($operator === 'BETWEEN' || $operator === 'NOT BETWEEN') {
                $parts = array_map('trim', explode(',', (string) $value, 2));
                if (count($parts) !== 2) continue;
                $clause = $operator === 'BETWEEN'
                    ? $wpdb->prepare('%i BETWEEN %s AND %s', $column, $parts[0], $parts[1])
                    : $wpdb->prepare('%i NOT BETWEEN %s AND %s', $column, $parts[0], $parts[1]);
            } elseif ($operator === '=') {
                $clause = $wpdb->prepare('%i = %s', $column, (string) $value);
            } elseif ($operator === '!=') {
                $clause = $wpdb->prepare('%i != %s', $column, (string) $value);
            } elseif ($operator === '>') {
                $clause = $wpdb->prepare('%i > %s', $column, (string) $value);
            } elseif ($operator === '>=') {
                $clause = $wpdb->prepare('%i >= %s', $column, (string) $value);
            } elseif ($operator === '<') {
                $clause = $wpdb->prepare('%i < %s', $column, (string) $value);
            } elseif ($operator === '<=') {
                $clause = $wpdb->prepare('%i <= %s', $column, (string) $value);
            } elseif ($operator === 'LIKE') {
                $clause = $wpdb->prepare('%i LIKE %s', $column, '%' . $wpdb->esc_like((string) $value) . '%');
            } elseif ($operator === 'NOT LIKE') {
                $clause = $wpdb->prepare('%i NOT LIKE %s', $column, '%' . $wpdb->esc_like((string) $value) . '%');
            }

            if ($clause !== '') {
                $where_sql = $where_sql === ''
                    ? sprintf(' WHERE %s', $clause)
                    : sprintf('%s AND %s', $where_sql, $clause);
            }
        }

        $search = trim($search);
        if ($search !== '') {
            $search_sql = '';
            foreach ($column_map as $name => $meta) {
                $type = strtolower((string) ($meta['type'] ?? ''));
                if (!preg_match('/char|text|json|enum|set/', $type)
                    || in_array($name, $protected_columns, true)) continue;

                $search_clause = $wpdb->prepare(
                    '%i LIKE %s',
                    $name,
                    '%' . $wpdb->esc_like($search) . '%'
                );
                $search_sql = $search_sql === ''
                    ? $search_clause
                    : sprintf('%s OR %s', $search_sql, $search_clause);

                if (substr_count($search_sql, ' OR ') >= 11) break;
            }

            if ($search_sql !== '') {
                $search_group = sprintf('(%s)', $search_sql);
                $where_sql = $where_sql === ''
                    ? sprintf(' WHERE %s', $search_group)
                    : sprintf('%s AND %s', $where_sql, $search_group);
            }
        }

        $per_page = max(10, min(200, $per_page));
        $page = max(1, $page);
        $offset = ($page - 1) * $per_page;

        $table_sql = $wpdb->prepare('%i', $table);
        $count_sql = sprintf('SELECT COUNT(*) FROM %s%s', $table_sql, $where_sql);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query uses only pre-prepared/validated SQL fragments and bounded integers; no raw request value is concatenated here.
        $total = (int) $wpdb->get_var($count_sql);

        $order_sql = '';
        if ($order_by !== '' && in_array($order_by, $column_names, true)
            && !in_array($order_by, $protected_columns, true)) {
            $order_column_sql = $wpdb->prepare('%i', $order_by);
            $order_sql = strtoupper($order) === 'DESC'
                ? sprintf(' ORDER BY %s DESC', $order_column_sql)
                : sprintf(' ORDER BY %s ASC', $order_column_sql);
        }

        // Explicit projection: sensitive columns are constant placeholders and
        // NEVER retrieved by SELECT * (even on a direct REST request).
        $select = [];
        foreach ($column_names as $column) {
            $column_sql = $wpdb->prepare('%i', $column);
            if ($column === 'meta_value' && isset($column_map['meta_key'])) {
                // A narrow allowlist of routine metadata can be browsed. The DB
                // does not select arbitrary meta_value payloads, including JSON
                // objects or serialized credentials under neutral names.
                $allowed_meta_sql = implode(', ', array_map(
                    fn(string $name): string => $wpdb->prepare('%s', $name),
                    self::PUBLIC_META_NAMES
                ));
                $select[] = sprintf(
                    'CASE WHEN meta_key IN (%s) AND LENGTH(meta_value) <= 2048 THEN meta_value ELSE %s END AS %s',
                    $allowed_meta_sql,
                    $wpdb->prepare('%s', self::REDACTED_VALUE),
                    $column_sql
                );
            } else {
                $select[] = in_array($column, $protected_columns, true)
                    ? sprintf('%s AS %s', $wpdb->prepare('%s', self::REDACTED_VALUE), $column_sql)
                    : $column_sql;
            }
        }
        $data_sql = sprintf(
            'SELECT %s FROM %s%s%s LIMIT %d OFFSET %d',
            implode(', ', $select),
            $table_sql,
            $where_sql,
            $order_sql,
            $per_page,
            $offset
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query uses only pre-prepared/validated SQL fragments and bounded integers; no raw request value is concatenated here.
        $rows = $wpdb->get_results($data_sql, ARRAY_A);
        $rows = is_array($rows) ? $rows : [];
        foreach ($rows as &$row) {
            foreach ($row as $column => &$value) {
                if ($column === 'meta_value' && isset($column_map['meta_key'])) {
                    if (!$this->public_meta_name((string) ($row['meta_key'] ?? ''))
                        || !is_string($value) || !$this->is_safe_public_scalar($value)) {
                        $value = self::REDACTED_VALUE;
                    }
                } elseif (in_array($column, $protected_columns, true)) {
                    $value = self::REDACTED_VALUE;
                } elseif (is_string($value) && !$this->is_safe_public_scalar($value, false)) {
                    // Defense in depth for unrecognized secrets in ordinary fields.
                    $value = self::REDACTED_VALUE;
                }
            }
            unset($value);
        }
        unset($row);

        $mutation = $this->get_table_mutation_policy($table);
        $protected_rows = [];
        $core_kind = $this->core_content_kind($table);
        foreach ($rows as $index => $row) {
            $protected_rows[$index] = (bool) $key_value_pair && (
                !in_array($core_kind, ['postmeta', 'commentmeta', 'termmeta'], true)
                || !$this->public_meta_name((string) ($row[$key_value_pair[0]] ?? ''))
            );
        }
        return [
            'protected_rows' => $protected_rows,
            'table' => $table,
            'columns' => $columns,
            'primary_key' => $mutation['primary_key'],
            'mutation' => $mutation,
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'per_page' => $per_page,
            'pages' => max(1, (int) ceil($total / $per_page)),
        ];
    }

    private function normalize_where(string $table, array $where): array {
        $primary = $this->get_primary_key($table);
        if (!$primary) throw new RuntimeException('This table has no primary key.');
        $normalized = [];
        foreach ($primary as $key) {
            if (!array_key_exists($key, $where)) throw new RuntimeException('Incomplete primary key.');
            $value = $where[$key];
            if (!is_scalar($value) && $value !== null) {
                throw new RuntimeException('Invalid primary-key value.');
            }
            $normalized[$key] = $value;
        }
        return $normalized;
    }

    /**
     * Avoid a direct REST request targeting a hidden secret in a key/value table.
     * WHERE identifiers are actual primary-key columns and every value is prepared.
     */
    private function assert_row_does_not_target_sensitive_entry(string $table, array $where, array $column_map): void {
        global $wpdb;
        $pair = $this->key_value_fields($column_map);
        if (!$pair) return;
        $key_column = $pair[0];

        $clauses = [];
        foreach ($where as $field => $value) {
            $clauses[] = $value === null
                ? $wpdb->prepare('%i IS NULL', $field)
                : $wpdb->prepare('%i = %s', $field, (string) $value);
        }
        if (!$clauses) throw new RuntimeException('Missing primary key.');
        $sql = sprintf(
            'SELECT %s FROM %s WHERE %s LIMIT 1',
            $wpdb->prepare('%i', $key_column),
            $wpdb->prepare('%i', $table),
            implode(' AND ', $clauses)
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifiers and values are prepared above.
        $name = $wpdb->get_var($sql);
        if (!is_string($name)) return;
        $kind = $this->core_content_kind($table);
        $protected = !in_array($kind, ['postmeta', 'commentmeta', 'termmeta'], true)
            || !$this->public_meta_name($name);
        if ($protected) {
            throw new RuntimeException('This protected configuration entry cannot be modified through Table Explorer.');
        }
    }

    public function update_row(string $table, array $data, array $where, string $confirmation = ''): int|false {
        global $wpdb;
        $this->table_identifier($table);
        $this->assert_generic_mutation_allowed($table, 'update');
        $this->assert_row_confirmation($table, $confirmation);
        $policy = $this->get_table_mutation_policy($table);
        $where = $this->normalize_where($table, $where);
        $column_map = $this->column_map($table);
        $this->assert_row_does_not_target_sensitive_entry($table, $where, $column_map);
        $clean = [];
        foreach ($data as $key => $value) {
            if (!is_string($key) || !isset($column_map[$key]) || !in_array($key, $policy['editable_columns'], true)) {
                throw new RuntimeException('A protected or unknown column cannot be edited.');
            }
            if (!is_scalar($value) && $value !== null) {
                throw new RuntimeException('Invalid column value.');
            }
            $clean[$key] = $value;
        }
        if (!$clean) throw new RuntimeException('No editable columns were supplied.');
        foreach ($clean as $key => $value) {
            if (is_string($value) && !$this->is_safe_public_scalar($value, false)) {
                throw new RuntimeException('Structured or credential-like values cannot be edited in Table Explorer.');
            }
        }

        $kind = $this->core_content_kind($table);
        if ($kind === 'post') {
            $id = (int) ($where['ID'] ?? 0);
            if (!$id || !get_post($id)) throw new RuntimeException('Post not found.');
            // WordPress unslashes post data internally; slash it first to preserve literal backslashes.
            $result = wp_update_post(array_merge(['ID' => $id], wp_slash($clean)), true);
            if (is_wp_error($result)) throw new RuntimeException(esc_html($result->get_error_message()));
            return $result ? 1 : false;
        }
        if ($kind === 'comment') {
            $id = (int) ($where['comment_ID'] ?? 0);
            if (!$id || !get_comment($id)) throw new RuntimeException('Comment not found.');
            $result = wp_update_comment(array_merge(['comment_ID' => $id], wp_slash($clean)), true);
            if (is_wp_error($result)) throw new RuntimeException(esc_html($result->get_error_message()));
            return $result === false ? false : 1;
        }
        if (in_array($kind, ['postmeta', 'commentmeta', 'termmeta'], true)) {
            $meta_type = substr($kind, 0, -4);
            $meta_id = (int) ($where['meta_id'] ?? 0);
            $metadata = $meta_id > 0 ? get_metadata_by_mid($meta_type, $meta_id) : false;
            if (!$metadata) throw new RuntimeException('Metadata row not found.');
            if (!$this->public_meta_name((string) ($metadata->meta_key ?? ''))) {
                throw new RuntimeException('Protected metadata cannot be changed in Table Explorer.');
            }
            // The API serializes its input. Passing a serialized SQL value to it
            // would double-serialize and corrupt structured metadata.
            $stored = $wpdb->get_var($wpdb->prepare(
                'SELECT meta_value FROM %i WHERE meta_id = %d LIMIT 1',
                $table,
                $meta_id
            ));
            if (!$this->is_safe_public_scalar((string) $stored) || !$this->is_safe_public_scalar((string) $clean['meta_value'])) {
                throw new RuntimeException('Serialized metadata cannot be edited in Table Explorer.');
            }
            $value = $clean['meta_value'];
            $success = update_metadata_by_mid($meta_type, $meta_id, wp_slash($value));
            return $success ? 1 : 0;
        }
        return $wpdb->update($table, $clean, $where);
    }

    public function delete_row(string $table, array $where, string $confirmation = ''): int|false {
        global $wpdb;
        $this->table_identifier($table);
        $this->assert_generic_mutation_allowed($table, 'delete');
        $this->assert_row_confirmation($table, $confirmation);
        $where = $this->normalize_where($table, $where);
        $this->assert_row_does_not_target_sensitive_entry($table, $where, $this->column_map($table));
        $kind = $this->core_content_kind($table);
        if ($kind === 'post') {
            $id = (int) ($where['ID'] ?? 0);
            $post = $id ? get_post($id) : null;
            if (!$post) throw new RuntimeException('Post not found.');
            if ($post->post_type === 'attachment') {
                throw new RuntimeException('Attachments must be deleted through the WordPress Media Library.');
            }
            return wp_delete_post($id, true) ? 1 : false;
        }
        if ($kind === 'comment') {
            $id = (int) ($where['comment_ID'] ?? 0);
            if (!$id || !get_comment($id)) throw new RuntimeException('Comment not found.');
            return wp_delete_comment($id, true) ? 1 : false;
        }
        if (in_array($kind, ['postmeta', 'commentmeta', 'termmeta'], true)) {
            $meta_type = substr($kind, 0, -4);
            $id = (int) ($where['meta_id'] ?? 0);
            $metadata = $id > 0 ? get_metadata_by_mid($meta_type, $id) : false;
            if (!$metadata) throw new RuntimeException('Metadata row not found.');
            $old_value = $metadata->meta_value ?? null;
            if (!$this->public_meta_name((string) ($metadata->meta_key ?? ''))
                || !is_scalar($old_value)
                || !$this->is_safe_public_scalar((string) $old_value)) {
                throw new RuntimeException('Protected metadata cannot be deleted in Table Explorer.');
            }
            return delete_metadata_by_mid($meta_type, $id) ? 1 : false;
        }
        return $wpdb->delete($table, $where);
    }

    public function table_action(string $table, string $action, string $confirmation = ''): array {
        global $wpdb;
        $table = $this->table_identifier($table);
        $action = strtoupper($action);
        if (!in_array($action, ['CHECK', 'ANALYZE', 'OPTIMIZE', 'REPAIR'], true)) {
            throw new InvalidArgumentException('Unsupported table action.');
        }

        $server = $this->database_server_info();
        $before = $this->maintenance_table_info($table, $server);
        if ($action === 'OPTIMIZE') {
            if (!$before['optimizable']) {
                throw new RuntimeException(
                    esc_html((string) ($before['reason'] ?: 'This table is not considered safely optimizable on the current database server.'))
                );
            }
            if (!hash_equals('OPTIMIZE:' . $table, $confirmation)) {
                throw new RuntimeException('Explicit server-side confirmation is required before OPTIMIZE TABLE.');
            }
        }
        if ($action === 'REPAIR') {
            if (empty($before['repairable'])) {
                throw new RuntimeException(
                    esc_html((string) ($before['repair_reason'] ?? 'This storage engine is not supported by the repair workflow.'))
                );
            }
            if (!hash_equals('REPAIR:' . $table, $confirmation)) {
                throw new RuntimeException('Explicit server-side confirmation is required before REPAIR TABLE.');
            }
        }

        if ($action === 'CHECK') {
            $result = $wpdb->get_results($wpdb->prepare('CHECK TABLE %i', $table), ARRAY_A);
        } elseif ($action === 'ANALYZE') {
            $result = $wpdb->get_results($wpdb->prepare('ANALYZE TABLE %i', $table), ARRAY_A);
        } elseif ($action === 'OPTIMIZE') {
            $result = $wpdb->get_results($wpdb->prepare('OPTIMIZE TABLE %i', $table), ARRAY_A);
        } else {
            $result = $wpdb->get_results($wpdb->prepare('REPAIR TABLE %i', $table), ARRAY_A);
        }
        $result = is_array($result) ? $result : [];

        if ($wpdb->last_error !== '') {
            throw new RuntimeException(esc_html($wpdb->last_error));
        }
        foreach ($result as $row) {
            $type = strtolower((string) ($row['Msg_type'] ?? ''));
            if ($type === 'error') {
                throw new RuntimeException(esc_html((string) ($row['Msg_text'] ?? 'Database maintenance failed.')));
            }
        }

        $after = $this->maintenance_table_info($table, $server);
        return [
            'action' => $action,
            'result' => $result,
            'before' => $before,
            'after' => $after,
            'estimated_reclaimed_bytes' => $action === 'OPTIMIZE'
                ? max(0, (int) $before['free_bytes'] - (int) $after['free_bytes'])
                : 0,
        ];
    }


    public function get_options(string $search, string $scope, string $autoload, int $page, int $per_page): array {
        global $wpdb;
        $search = trim($search);
        // Value-based searching can reveal hidden secrets through a match oracle.
        $scope = 'name';
        $autoload = in_array($autoload, ['all', 'on', 'off'], true) ? $autoload : 'all';
        $on_values = ['yes', 'on', 'auto-on', 'auto'];

        // Credential options (including WordPress Connectors' keys) are excluded.
        // Their values must be handled by the relevant provider's settings UI.
        $where_sql = sprintf(' WHERE NOT %s', $this->connector_credential_sql_condition());
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $search_sql = $wpdb->prepare('option_name LIKE %s', $like);
            $where_sql = sprintf('%s AND %s', $where_sql, $search_sql);
        }

        if ($autoload === 'on' || $autoload === 'off') {
            $autoload_sql = $autoload === 'on'
                ? $wpdb->prepare(
                    'autoload IN (%s, %s, %s, %s)',
                    $on_values[0],
                    $on_values[1],
                    $on_values[2],
                    $on_values[3]
                )
                : $wpdb->prepare(
                    'autoload NOT IN (%s, %s, %s, %s)',
                    $on_values[0],
                    $on_values[1],
                    $on_values[2],
                    $on_values[3]
                );
            $where_sql = sprintf('%s AND %s', $where_sql, $autoload_sql);
        }

        $page = max(1, $page);
        $per_page = max(10, min(200, $per_page));
        $offset = ($page - 1) * $per_page;

        $table_sql = $wpdb->prepare('%i', $wpdb->options);
        $count_sql = sprintf('SELECT COUNT(*) FROM %s%s', $table_sql, $where_sql);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query uses only pre-prepared/validated SQL fragments and bounded integers; no raw request value is concatenated here.
        $total = (int) $wpdb->get_var($count_sql);

        // Only a small documented set of plain public WP options can have
        // their value selected. Other settings (including nested credentials)
        // never enter the browser response, even under an innocent name.
        $public_name_sql = implode(', ', array_map(
            fn(string $name): string => $wpdb->prepare('%s', $name),
            self::PUBLIC_OPTION_NAMES
        ));
        $value_projection = sprintf(
            'CASE WHEN option_name IN (%s) AND LENGTH(option_value) <= 2048 THEN option_value ELSE NULL END',
            $public_name_sql
        );
        $data_sql = sprintf(
            'SELECT option_id, option_name, %s AS visible_value, autoload, LENGTH(option_value) AS value_bytes
             FROM %s%s ORDER BY option_name ASC LIMIT %d OFFSET %d',
            $value_projection,
            $table_sql,
            $where_sql,
            $per_page,
            $offset
        );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query uses only pre-prepared/validated SQL fragments and bounded integers; no raw request value is concatenated here.
        $rows = $wpdb->get_results($data_sql, ARRAY_A);
        $rows = is_array($rows) ? $rows : [];

        $items = [];
        foreach ($rows as $row) {
            $name = (string) ($row['option_name'] ?? '');
            $candidate = $row['visible_value'] ?? null;
            $visible = $this->public_option_name($name)
                && is_string($candidate)
                && $this->is_safe_public_scalar($candidate);
            $raw = $visible ? $candidate : '';
            $items[] = [
                'id' => (int) ($row['option_id'] ?? 0),
                'name' => $name,
                'value' => $visible ? $raw : null,
                'preview' => $visible
                    ? (function_exists('mb_substr')
                        ? mb_substr(preg_replace('/\s+/', ' ', $raw) ?? $raw, 0, 220)
                        : substr(preg_replace('/\s+/', ' ', $raw) ?? $raw, 0, 220))
                    : self::REDACTED_VALUE,
                'value_visible' => $visible,
                'autoload' => (string) ($row['autoload'] ?? ''),
                'autoloaded' => in_array((string) ($row['autoload'] ?? ''), $on_values, true),
                'value_bytes' => (int) ($row['value_bytes'] ?? 0),
                'serialized' => $visible && is_serialized($raw),
                'critical' => $this->option_safety($name)['critical'],
                'critical_reason' => $this->option_safety($name)['reason'],
            ];
        }

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $per_page,
            'pages' => max(1, (int) ceil($total / $per_page)),
        ];
    }


    public function update_option_value(string $name, string $value, string $autoload = 'preserve', bool $force = false, string $confirmation = ''): bool {
        global $wpdb;
        $name = trim($name);
        if ($name === '') throw new InvalidArgumentException('Missing option name.');
        $this->assert_option_is_not_connector_credential($name);
        if (!$this->public_option_name($name) || !$this->is_safe_public_scalar($value)) {
            throw new RuntimeException('This setting has a protected or unrecognized value. Manage it through its original settings screen.');
        }

        $current = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT option_value, autoload FROM %i WHERE option_name = %s LIMIT 1',
                $wpdb->options,
                $name
            ),
            ARRAY_A
        );
        if (!is_array($current)) throw new RuntimeException('Option not found.');
        if (!$this->is_safe_public_scalar((string) $current['option_value'])) {
            throw new RuntimeException('Serialized options are read-only in this version for safety.');
        }
        $safety = $this->option_safety($name);
        if (!hash_equals($name, $confirmation)) {
            throw new RuntimeException('Type the exact option name to confirm this change.');
        }
        if ($safety['critical'] && !$force) {
            throw new RuntimeException('This is a critical WordPress option. Confirm its exact name before editing.');
        }

        $autoload_on_values = ['yes', 'on', 'auto-on', 'auto'];
        $autoload_arg = in_array((string) $current['autoload'], $autoload_on_values, true);
        if ($autoload === 'on') $autoload_arg = true;
        if ($autoload === 'off') $autoload_arg = false;
        $result = update_option($name, $value, $autoload_arg);
        // update_option() returns false when the stored value is already identical.
        // Use the value fetched above instead of dynamically reading an arbitrary option name.
        if (!$result && (string) $current['option_value'] !== $value) return false;
        return true;
    }

    private function option_safety(string $name): array {
        global $wpdb;
        $critical = [
            'siteurl' => 'Controls the WordPress site URL.',
            'home' => 'Controls the public home URL.',
            'active_plugins' => 'Controls which plugins are active.',
            'template' => 'Controls the active parent theme.',
            'stylesheet' => 'Controls the active stylesheet/theme.',
            'current_theme' => 'Used by WordPress theme state.',
            'rewrite_rules' => 'Contains generated rewrite rules.',
            'cron' => 'Contains scheduled WordPress events.',
            'admin_email' => 'Stores the site administration email.',
            'db_version' => 'Used by WordPress database upgrade logic.',
            'initial_db_version' => 'Used by WordPress database upgrade logic.',
        ];
        if (isset($critical[$name])) {
            return ['critical' => true, 'reason' => $critical[$name]];
        }
        if ($name === $wpdb->prefix . 'user_roles') {
            return ['critical' => true, 'reason' => 'Stores WordPress roles and capabilities for this site.'];
        }
        return ['critical' => false, 'reason' => ''];
    }


    public function delete_option_value(string $name, bool $force = false, string $confirmation = ''): array {
        global $wpdb;
        $name = trim($name);
        if ($name === '') throw new InvalidArgumentException('Missing option name.');
        $this->assert_option_is_not_connector_credential($name);

        $current = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT option_name, autoload FROM %i WHERE option_name = %s LIMIT 1',
                $wpdb->options,
                $name
            ),
            ARRAY_A
        );
        if (!is_array($current)) throw new RuntimeException('Option not found.');

        $safety = $this->option_safety($name);
        if (!hash_equals($name, $confirmation)) {
            throw new RuntimeException('Type the exact option name to confirm this change.');
        }
        if ($safety['critical'] && !$force) {
            throw new RuntimeException('This is a critical WordPress option. Confirm its exact name before deletion.');
        }

        $deleted = delete_option($name);
        $still_exists = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT option_id FROM %i WHERE option_name = %s LIMIT 1',
                $wpdb->options,
                $name
            )
        );
        if (!$deleted && $still_exists !== null) {
            throw new RuntimeException('WordPress could not delete this option.');
        }

        return [
            'success' => true,
            'name' => $name,
            'critical' => (bool) $safety['critical'],
            'serialized' => false, // The payload is intentionally not read.
        ];
    }

    private function cleanup_defaults(): array {
        return [
            'revision_keep' => 5,
            'revision_days' => 30,
            'auto_draft_days' => 7,
            'trash_days' => 30,
            'automatic_enabled' => false,
            'frequency' => 'weekly',
        ];
    }

    public function normalize_cleanup_settings(array $settings): array {
        $defaults = $this->cleanup_defaults();
        return [
            'revision_keep' => min(99, max(0, absint($settings['revision_keep'] ?? $defaults['revision_keep']))),
            'revision_days' => min(3650, max(0, absint($settings['revision_days'] ?? $defaults['revision_days']))),
            'auto_draft_days' => min(3650, max(0, absint($settings['auto_draft_days'] ?? $defaults['auto_draft_days']))),
            'trash_days' => min(3650, max(0, absint($settings['trash_days'] ?? $defaults['trash_days']))),
            'automatic_enabled' => !empty($settings['automatic_enabled']),
            'frequency' => in_array((string) ($settings['frequency'] ?? ''), ['daily', 'weekly', 'monthly'], true)
                ? (string) $settings['frequency']
                : $defaults['frequency'],
        ];
    }

    public function get_cleanup_settings(): array {
        $saved = get_option('volixta_dbm_cleanup_settings', []);
        return $this->normalize_cleanup_settings(is_array($saved) ? $saved : []);
    }

    public function save_cleanup_settings(array $settings): array {
        $normalized = $this->normalize_cleanup_settings($settings);
        update_option('volixta_dbm_cleanup_settings', $normalized, false);
        return $normalized;
    }

    private function cleanup_cutoff(int $days): string {
        if ($days <= 0) return '9999-12-31 23:59:59';
        return gmdate('Y-m-d H:i:s', time() - ($days * DAY_IN_SECONDS));
    }


    private function cleanup_stat_row(?array $row): array {
        return [
            'count' => max(0, (int) ($row['item_count'] ?? 0)),
            'bytes' => max(0, (int) ($row['item_bytes'] ?? 0)),
        ];
    }

    private function cleanup_category_stats(string $category, array $settings): array {
        global $wpdb;
        $trash_cutoff = $this->cleanup_cutoff((int) $settings['trash_days']);

        if ($category === 'revisions') {
            $keep = (int) $settings['revision_keep'];
            $cutoff = $this->cleanup_cutoff((int) $settings['revision_days']);
            if ($keep > 0) {
                $row = $wpdb->get_row(
                    $wpdb->prepare(
                        "SELECT COUNT(*) item_count,
                                COALESCE(SUM(LENGTH(p.post_content)+LENGTH(p.post_title)+LENGTH(p.post_excerpt)+LENGTH(p.post_name)),0) item_bytes
                         FROM %i p
                         WHERE p.post_type='revision'
                           AND p.post_date_gmt < %s
                           AND (
                               SELECT COUNT(*) FROM %i newer
                               WHERE newer.post_type='revision'
                                 AND newer.post_parent=p.post_parent
                                 AND (
                                     newer.post_date_gmt > p.post_date_gmt
                                     OR (newer.post_date_gmt=p.post_date_gmt AND newer.ID > p.ID)
                                 )
                           ) >= %d",
                        $wpdb->posts,
                        $cutoff,
                        $wpdb->posts,
                        $keep
                    ),
                    ARRAY_A
                );
            } else {
                $row = $wpdb->get_row(
                    $wpdb->prepare(
                        "SELECT COUNT(*) item_count,
                                COALESCE(SUM(LENGTH(p.post_content)+LENGTH(p.post_title)+LENGTH(p.post_excerpt)+LENGTH(p.post_name)),0) item_bytes
                         FROM %i p
                         WHERE p.post_type='revision' AND p.post_date_gmt < %s",
                        $wpdb->posts,
                        $cutoff
                    ),
                    ARRAY_A
                );
            }
            if ($wpdb->last_error !== '') {
                throw new RuntimeException(esc_html($wpdb->last_error));
            }
            return $this->cleanup_stat_row(is_array($row) ? $row : null);
        }

        if ($category === 'auto_drafts') {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) item_count,
                            COALESCE(SUM(LENGTH(post_content)+LENGTH(post_title)+LENGTH(post_excerpt)+LENGTH(post_name)),0) item_bytes
                     FROM %i WHERE post_status='auto-draft' AND post_date_gmt < %s",
                    $wpdb->posts,
                    $this->cleanup_cutoff((int) $settings['auto_draft_days'])
                ),
                ARRAY_A
            );
            return $this->cleanup_stat_row(is_array($row) ? $row : null);
        }

        if ($category === 'trashed_posts') {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) item_count,
                            COALESCE(SUM(LENGTH(post_content)+LENGTH(post_title)+LENGTH(post_excerpt)+LENGTH(post_name)),0) item_bytes
                     FROM %i WHERE post_status='trash' AND post_modified_gmt < %s",
                    $wpdb->posts,
                    $trash_cutoff
                ),
                ARRAY_A
            );
            return $this->cleanup_stat_row(is_array($row) ? $row : null);
        }

        if ($category === 'spam_comments') {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) item_count,
                            COALESCE(SUM(LENGTH(comment_content)+LENGTH(comment_author)+LENGTH(comment_author_email)),0) item_bytes
                     FROM %i WHERE comment_approved='spam' AND comment_date_gmt < %s",
                    $wpdb->comments,
                    $trash_cutoff
                ),
                ARRAY_A
            );
            return $this->cleanup_stat_row(is_array($row) ? $row : null);
        }

        if ($category === 'trashed_comments') {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) item_count,
                            COALESCE(SUM(LENGTH(comment_content)+LENGTH(comment_author)+LENGTH(comment_author_email)),0) item_bytes
                     FROM %i WHERE comment_approved IN ('trash','post-trashed') AND comment_date_gmt < %s",
                    $wpdb->comments,
                    $trash_cutoff
                ),
                ARRAY_A
            );
            return $this->cleanup_stat_row(is_array($row) ? $row : null);
        }

        if ($category === 'unapproved_comments') {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) item_count,
                            COALESCE(SUM(LENGTH(comment_content)+LENGTH(comment_author)+LENGTH(comment_author_email)),0) item_bytes
                     FROM %i WHERE comment_approved='0' AND comment_date_gmt < %s",
                    $wpdb->comments,
                    $trash_cutoff
                ),
                ARRAY_A
            );
            return $this->cleanup_stat_row(is_array($row) ? $row : null);
        }

        if (in_array($category, ['pingbacks', 'trackbacks'], true)) {
            $type = $category === 'pingbacks' ? 'pingback' : 'trackback';
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) item_count,
                            COALESCE(SUM(LENGTH(comment_content)+LENGTH(comment_author)+LENGTH(comment_author_url)),0) item_bytes
                     FROM %i
                     WHERE comment_type=%s AND comment_approved='1' AND comment_date_gmt < %s",
                    $wpdb->comments,
                    $type,
                    $trash_cutoff
                ),
                ARRAY_A
            );
            return $this->cleanup_stat_row(is_array($row) ? $row : null);
        }

        if ($category === 'orphaned_attachments') {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) item_count,
                            COALESCE(SUM(LENGTH(a.post_title)+LENGTH(a.post_content)+LENGTH(a.guid)),0) item_bytes
                     FROM %i a
                     LEFT JOIN %i parent ON parent.ID=a.post_parent
                     WHERE a.post_type='attachment' AND a.post_parent>0 AND parent.ID IS NULL",
                    $wpdb->posts,
                    $wpdb->posts
                ),
                ARRAY_A
            );
            return $this->cleanup_stat_row(is_array($row) ? $row : null);
        }

        if ($category === 'expired_transients') {
            $now = time();
            $stats = ['count' => 0, 'bytes' => 0];
            foreach ([
                ['value' => '_transient_', 'timeout' => '_transient_timeout_'],
                ['value' => '_site_transient_', 'timeout' => '_site_transient_timeout_'],
            ] as $prefixes) {
                $value_like = $wpdb->esc_like($prefixes['value']) . '%';
                $value_length = strlen($prefixes['value']);
                $row = $wpdb->get_row(
                    $wpdb->prepare(
                        "SELECT COUNT(*) item_count,
                                COALESCE(SUM(LENGTH(v.option_name)+LENGTH(v.option_value)),0) item_bytes
                         FROM %i v
                         INNER JOIN %i t
                           ON t.option_name = CONCAT(%s, SUBSTRING(v.option_name, %d))
                         WHERE v.option_name LIKE %s
                           AND t.option_name LIKE %s
                           AND CAST(t.option_value AS UNSIGNED) > 0
                           AND CAST(t.option_value AS UNSIGNED) < %d",
                        $wpdb->options,
                        $wpdb->options,
                        $prefixes['timeout'],
                        $value_length + 1,
                        $value_like,
                        $wpdb->esc_like($prefixes['timeout']) . '%',
                        $now
                    ),
                    ARRAY_A
                );
                $part = $this->cleanup_stat_row(is_array($row) ? $row : null);
                $stats['count'] += $part['count'];
                $stats['bytes'] += $part['bytes'];
            }

            if (is_multisite() && isset($wpdb->sitemeta)) {
                $network_id = get_current_network_id();
                $row = $wpdb->get_row(
                    $wpdb->prepare(
                        "SELECT COUNT(*) item_count,
                                COALESCE(SUM(LENGTH(v.meta_key)+LENGTH(v.meta_value)),0) item_bytes
                         FROM %i v
                         INNER JOIN %i t
                           ON t.site_id=v.site_id
                          AND t.meta_key=CONCAT('_site_transient_timeout_', SUBSTRING(v.meta_key, %d))
                         WHERE v.site_id=%d
                           AND v.meta_key LIKE %s
                           AND CAST(t.meta_value AS UNSIGNED) > 0
                           AND CAST(t.meta_value AS UNSIGNED) < %d",
                        $wpdb->sitemeta,
                        $wpdb->sitemeta,
                        strlen('_site_transient_') + 1,
                        $network_id,
                        $wpdb->esc_like('_site_transient_') . '%',
                        $now
                    ),
                    ARRAY_A
                );
                $part = $this->cleanup_stat_row(is_array($row) ? $row : null);
                $stats['count'] += $part['count'];
                $stats['bytes'] += $part['bytes'];
            }
            return $stats;
        }

        if ($category === 'all_transients') {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) item_count, COALESCE(SUM(LENGTH(option_name)+LENGTH(option_value)),0) item_bytes
                     FROM %i
                     WHERE (option_name LIKE %s AND option_name NOT LIKE %s)
                        OR (option_name LIKE %s AND option_name NOT LIKE %s)",
                    $wpdb->options,
                    $wpdb->esc_like('_transient_') . '%',
                    $wpdb->esc_like('_transient_timeout_') . '%',
                    $wpdb->esc_like('_site_transient_') . '%',
                    $wpdb->esc_like('_site_transient_timeout_') . '%'
                ),
                ARRAY_A
            );
            $stats = $this->cleanup_stat_row(is_array($row) ? $row : null);

            if (is_multisite() && isset($wpdb->sitemeta)) {
                $network_row = $wpdb->get_row(
                    $wpdb->prepare(
                        "SELECT COUNT(*) item_count, COALESCE(SUM(LENGTH(meta_key)+LENGTH(meta_value)),0) item_bytes
                         FROM %i
                         WHERE site_id=%d AND meta_key LIKE %s AND meta_key NOT LIKE %s",
                        $wpdb->sitemeta,
                        get_current_network_id(),
                        $wpdb->esc_like('_site_transient_') . '%',
                        $wpdb->esc_like('_site_transient_timeout_') . '%'
                    ),
                    ARRAY_A
                );
                $part = $this->cleanup_stat_row(is_array($network_row) ? $network_row : null);
                $stats['count'] += $part['count'];
                $stats['bytes'] += $part['bytes'];
            }
            return $stats;
        }

        if ($category === 'orphaned_postmeta') {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) item_count, COALESCE(SUM(LENGTH(pm.meta_key)+LENGTH(pm.meta_value)),0) item_bytes
                     FROM %i pm LEFT JOIN %i p ON p.ID=pm.post_id WHERE p.ID IS NULL",
                    $wpdb->postmeta,
                    $wpdb->posts
                ),
                ARRAY_A
            );
            return $this->cleanup_stat_row(is_array($row) ? $row : null);
        }

        if ($category === 'orphaned_commentmeta') {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) item_count, COALESCE(SUM(LENGTH(cm.meta_key)+LENGTH(cm.meta_value)),0) item_bytes
                     FROM %i cm LEFT JOIN %i c ON c.comment_ID=cm.comment_id WHERE c.comment_ID IS NULL",
                    $wpdb->commentmeta,
                    $wpdb->comments
                ),
                ARRAY_A
            );
            return $this->cleanup_stat_row(is_array($row) ? $row : null);
        }

        if ($category === 'orphaned_usermeta') {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) item_count, COALESCE(SUM(LENGTH(um.meta_key)+LENGTH(um.meta_value)),0) item_bytes
                     FROM %i um LEFT JOIN %i u ON u.ID=um.user_id WHERE u.ID IS NULL",
                    $wpdb->usermeta,
                    $wpdb->users
                ),
                ARRAY_A
            );
            return $this->cleanup_stat_row(is_array($row) ? $row : null);
        }

        if ($category === 'orphaned_term_relationships') {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) item_count, 0 item_bytes
                     FROM %i tr
                     LEFT JOIN %i tt ON tt.term_taxonomy_id=tr.term_taxonomy_id
                     WHERE tt.term_taxonomy_id IS NULL",
                    $wpdb->term_relationships,
                    $wpdb->term_taxonomy
                ),
                ARRAY_A
            );
            return $this->cleanup_stat_row(is_array($row) ? $row : null);
        }

        throw new InvalidArgumentException('Unknown cleanup category.');
    }

    private function cleanup_definitions(): array {
        return [
            'revisions' => [
                'title' => 'Old post revisions',
                'description' => 'Keeps the newest revisions for each post and removes only revisions older than the retention window.',
                'risk' => 'safe',
                'automatic' => true,
            ],
            'expired_transients' => [
                'title' => 'Expired transients',
                'description' => 'Removes temporary cached values only after their expiration time has passed.',
                'risk' => 'safe',
                'automatic' => true,
            ],
            'auto_drafts' => [
                'title' => 'Old auto-drafts',
                'description' => 'Removes auto-drafts older than the configured minimum age.',
                'risk' => 'safe',
                'automatic' => true,
            ],
            'trashed_posts' => [
                'title' => 'Old trashed posts',
                'description' => 'Permanently removes posts that have remained in the trash beyond the retention period.',
                'risk' => 'safe',
                'automatic' => true,
            ],
            'spam_comments' => [
                'title' => 'Old spam comments',
                'description' => 'Permanently removes spam comments older than the retention period.',
                'risk' => 'safe',
                'automatic' => true,
            ],
            'trashed_comments' => [
                'title' => 'Old trashed comments',
                'description' => 'Removes old comments in trash, including comments marked post-trashed by WordPress.',
                'risk' => 'safe',
                'automatic' => true,
            ],
            'unapproved_comments' => [
                'title' => 'Old unapproved comments',
                'description' => 'Pending comments older than the retention period. Review them before permanent deletion.',
                'risk' => 'review',
                'automatic' => false,
            ],
            'pingbacks' => [
                'title' => 'Old approved pingbacks',
                'description' => 'Approved pingback comments older than the retention period. Manual review is recommended.',
                'risk' => 'review',
                'automatic' => false,
            ],
            'trackbacks' => [
                'title' => 'Old approved trackbacks',
                'description' => 'Approved trackback comments older than the retention period. Manual review is recommended.',
                'risk' => 'review',
                'automatic' => false,
            ],
            'orphaned_postmeta' => [
                'title' => 'Orphaned post metadata',
                'description' => 'Metadata whose parent post no longer exists. Preview before removal.',
                'risk' => 'review',
                'automatic' => false,
            ],
            'orphaned_commentmeta' => [
                'title' => 'Orphaned comment metadata',
                'description' => 'Metadata whose parent comment no longer exists. Preview before removal.',
                'risk' => 'review',
                'automatic' => false,
            ],
            'orphaned_usermeta' => [
                'title' => 'Orphaned user metadata',
                'description' => 'Metadata whose parent user no longer exists. Preview before removal.',
                'risk' => 'review',
                'automatic' => false,
            ],
            'orphaned_attachments' => [
                'title' => 'Attachments with missing parents',
                'description' => 'Attachment posts that still reference a parent post that no longer exists. Deletion also removes attachment files, so preview carefully.',
                'risk' => 'advanced',
                'automatic' => false,
            ],
            'orphaned_term_relationships' => [
                'title' => 'Broken taxonomy relationships',
                'description' => 'Term relationships that reference a taxonomy record that no longer exists.',
                'risk' => 'advanced',
                'automatic' => false,
            ],
            'all_transients' => [
                'title' => 'All transients',
                'description' => 'Removes expired and non-expired transient caches. Use only when troubleshooting cache state.',
                'risk' => 'advanced',
                'automatic' => false,
            ],
        ];
    }

    public function get_cleanup(array $overrides = []): array {
        $settings = $this->normalize_cleanup_settings(array_merge($this->get_cleanup_settings(), $overrides));
        $categories = [];
        $total_count = 0;
        $total_bytes = 0;
        $safe_ready = 0;
        $review_ready = 0;

        foreach ($this->cleanup_definitions() as $key => $definition) {
            $stats = $this->cleanup_category_stats($key, $settings);
            $item = array_merge(['key' => $key], $definition, $stats);
            $categories[] = $item;
            if ($key !== 'all_transients') {
                $total_count += $stats['count'];
                $total_bytes += $stats['bytes'];
            }
            if ($stats['count'] > 0 && $definition['risk'] === 'safe') $safe_ready++;
            if ($stats['count'] > 0 && $definition['risk'] !== 'safe') $review_ready++;
        }

        return [
            'settings' => $settings,
            'summary' => [
                'removable_count' => $total_count,
                'estimated_bytes' => $total_bytes,
                'safe_ready' => $safe_ready,
                'review_ready' => $review_ready,
            ],
            'categories' => $categories,
        ];
    }


    private function cleanup_candidates(string $category, array $settings, int $limit = 25): array {
        global $wpdb;
        $limit = min(100, max(1, $limit));
        $trash_cutoff = $this->cleanup_cutoff((int) $settings['trash_days']);

        if ($category === 'revisions') {
            $keep = (int) $settings['revision_keep'];
            $cutoff = $this->cleanup_cutoff((int) $settings['revision_days']);
            if ($keep > 0) {
                $rows = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT p.ID, p.post_parent, p.post_title, p.post_date_gmt
                         FROM %i p
                         WHERE p.post_type='revision'
                           AND p.post_date_gmt < %s
                           AND (
                               SELECT COUNT(*) FROM %i newer
                               WHERE newer.post_type='revision'
                                 AND newer.post_parent=p.post_parent
                                 AND (
                                     newer.post_date_gmt > p.post_date_gmt
                                     OR (newer.post_date_gmt=p.post_date_gmt AND newer.ID > p.ID)
                                 )
                           ) >= %d
                         ORDER BY p.ID ASC LIMIT %d",
                        $wpdb->posts,
                        $cutoff,
                        $wpdb->posts,
                        $keep,
                        $limit
                    ),
                    ARRAY_A
                );
            } else {
                $rows = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT p.ID, p.post_parent, p.post_title, p.post_date_gmt
                         FROM %i p
                         WHERE p.post_type='revision' AND p.post_date_gmt < %s
                         ORDER BY p.ID ASC LIMIT %d",
                        $wpdb->posts,
                        $cutoff,
                        $limit
                    ),
                    ARRAY_A
                );
            }
            $rows = is_array($rows) ? $rows : [];
            return array_map(static fn(array $row): array => [
                'id' => (int) $row['ID'],
                'label' => '#' . (int) $row['ID'] . ' · Revision',
                'detail' => 'Parent #' . (int) $row['post_parent'] . ' · ' . (string) $row['post_date_gmt'],
            ], $rows);
        }

        if (in_array($category, ['auto_drafts', 'trashed_posts'], true)) {
            $status = $category === 'auto_drafts' ? 'auto-draft' : 'trash';
            $cutoff = $category === 'auto_drafts'
                ? $this->cleanup_cutoff((int) $settings['auto_draft_days'])
                : $trash_cutoff;
            $date_column = $category === 'auto_drafts' ? 'post_date_gmt' : 'post_modified_gmt';
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT ID, post_title, post_type, %i clean_date
                     FROM %i WHERE post_status=%s AND %i<%s ORDER BY ID ASC LIMIT %d',
                    $date_column,
                    $wpdb->posts,
                    $status,
                    $date_column,
                    $cutoff,
                    $limit
                ),
                ARRAY_A
            );
            $rows = is_array($rows) ? $rows : [];
            return array_map(static fn(array $row): array => [
                'id' => (int) $row['ID'],
                'label' => '#' . (int) $row['ID'] . ' · ' . ((string) $row['post_title'] !== '' ? (string) $row['post_title'] : '(no title)'),
                'detail' => (string) $row['post_type'] . ' · ' . (string) $row['clean_date'],
            ], $rows);
        }

        if (in_array($category, ['spam_comments', 'trashed_comments', 'unapproved_comments'], true)) {
            if ($category === 'trashed_comments') {
                $rows = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT comment_ID, comment_post_ID, comment_author, comment_date_gmt
                         FROM %i
                         WHERE comment_approved IN ('trash','post-trashed') AND comment_date_gmt<%s
                         ORDER BY comment_ID ASC LIMIT %d",
                        $wpdb->comments,
                        $trash_cutoff,
                        $limit
                    ),
                    ARRAY_A
                );
            } else {
                $status = $category === 'spam_comments' ? 'spam' : '0';
                $rows = $wpdb->get_results(
                    $wpdb->prepare(
                        'SELECT comment_ID, comment_post_ID, comment_author, comment_date_gmt
                         FROM %i
                         WHERE comment_approved=%s AND comment_date_gmt<%s
                         ORDER BY comment_ID ASC LIMIT %d',
                        $wpdb->comments,
                        $status,
                        $trash_cutoff,
                        $limit
                    ),
                    ARRAY_A
                );
            }
            $rows = is_array($rows) ? $rows : [];
            return array_map(static fn(array $row): array => [
                'id' => (int) $row['comment_ID'],
                'label' => 'Comment #' . (int) $row['comment_ID'] . ' · ' . ((string) $row['comment_author'] ?: 'Anonymous'),
                'detail' => 'Post #' . (int) $row['comment_post_ID'] . ' · ' . (string) $row['comment_date_gmt'],
            ], $rows);
        }

        if (in_array($category, ['pingbacks', 'trackbacks'], true)) {
            $type = $category === 'pingbacks' ? 'pingback' : 'trackback';
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT comment_ID, comment_post_ID, comment_author, comment_author_url, comment_date_gmt
                     FROM %i
                     WHERE comment_type=%s AND comment_approved='1' AND comment_date_gmt<%s
                     ORDER BY comment_ID ASC LIMIT %d",
                    $wpdb->comments,
                    $type,
                    $trash_cutoff,
                    $limit
                ),
                ARRAY_A
            );
            $rows = is_array($rows) ? $rows : [];
            return array_map(static fn(array $row): array => [
                'id' => (int) $row['comment_ID'],
                'label' => ucfirst($type) . ' #' . (int) $row['comment_ID'] . ' · ' . ((string) $row['comment_author'] ?: 'Unknown source'),
                'detail' => 'Post #' . (int) $row['comment_post_ID'] . ' · ' . (string) $row['comment_date_gmt'],
            ], $rows);
        }

        if ($category === 'orphaned_attachments') {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT a.ID, a.post_parent, a.post_title, a.post_mime_type
                     FROM %i a
                     LEFT JOIN %i parent ON parent.ID=a.post_parent
                     WHERE a.post_type='attachment' AND a.post_parent>0 AND parent.ID IS NULL
                     ORDER BY a.ID ASC LIMIT %d",
                    $wpdb->posts,
                    $wpdb->posts,
                    $limit
                ),
                ARRAY_A
            );
            $rows = is_array($rows) ? $rows : [];
            return array_map(static fn(array $row): array => [
                'id' => (int) $row['ID'],
                'label' => 'Attachment #' . (int) $row['ID'] . ' · ' . ((string) $row['post_title'] ?: '(no title)'),
                'detail' => 'Missing parent #' . (int) $row['post_parent'] . ' · ' . ((string) $row['post_mime_type'] ?: 'unknown type'),
            ], $rows);
        }

        if (in_array($category, ['expired_transients', 'all_transients'], true)) {
            $items = [];
            $prefix_sets = [
                ['value' => '_transient_', 'timeout' => '_transient_timeout_', 'scope' => 'transient'],
                ['value' => '_site_transient_', 'timeout' => '_site_transient_timeout_', 'scope' => 'site_transient'],
            ];
            foreach ($prefix_sets as $set) {
                if (count($items) >= $limit) break;
                $remaining = $limit - count($items);
                $value_like = $wpdb->esc_like($set['value']) . '%';
                $timeout_like = $wpdb->esc_like($set['timeout']) . '%';
                if ($category === 'expired_transients') {
                    $found = $wpdb->get_results(
                        $wpdb->prepare(
                        'SELECT v.option_name, LENGTH(v.option_value) value_bytes, t.option_value expires
                         FROM %i v
                         INNER JOIN %i t ON t.option_name=CONCAT(%s, SUBSTRING(v.option_name, %d))
                         WHERE v.option_name LIKE %s
                           AND t.option_name LIKE %s
                           AND CAST(t.option_value AS UNSIGNED)>0
                           AND CAST(t.option_value AS UNSIGNED)<%d
                         ORDER BY v.option_name ASC LIMIT %d',
                        $wpdb->options,
                        $wpdb->options,
                        $set['timeout'],
                        strlen($set['value']) + 1,
                        $value_like,
                        $timeout_like,
                        time(),
                        $remaining
                        ),
                        ARRAY_A
                    );
                } else {
                    $found = $wpdb->get_results(
                        $wpdb->prepare(
                        'SELECT option_name, LENGTH(option_value) value_bytes, 0 expires
                         FROM %i
                         WHERE option_name LIKE %s AND option_name NOT LIKE %s
                         ORDER BY option_name ASC LIMIT %d',
                        $wpdb->options,
                        $value_like,
                        $timeout_like,
                        $remaining
                        ),
                        ARRAY_A
                    );
                }
                $found = is_array($found) ? $found : [];
                foreach ($found as $row) {
                    $key = substr((string) $row['option_name'], strlen($set['value']));
                    $items[] = [
                        'id' => $set['scope'] . ':' . $key,
                        'scope' => $set['scope'],
                        'key' => $key,
                        'label' => $key,
                        'detail' => $set['scope'] === 'site_transient' ? 'Site transient' : 'Transient',
                    ];
                }
            }

            if (is_multisite() && isset($wpdb->sitemeta) && count($items) < $limit) {
                $remaining = $limit - count($items);
                $network_id = get_current_network_id();
                if ($category === 'expired_transients') {
                    $found = $wpdb->get_results(
                        $wpdb->prepare(
                        "SELECT v.meta_key, v.site_id, t.meta_value expires
                         FROM %i v
                         INNER JOIN %i t
                           ON t.site_id=v.site_id
                          AND t.meta_key=CONCAT('_site_transient_timeout_', SUBSTRING(v.meta_key, %d))
                         WHERE v.site_id=%d
                           AND v.meta_key LIKE %s
                           AND CAST(t.meta_value AS UNSIGNED)>0
                           AND CAST(t.meta_value AS UNSIGNED)<%d
                         ORDER BY v.meta_key ASC LIMIT %d",
                        $wpdb->sitemeta,
                        $wpdb->sitemeta,
                        strlen('_site_transient_') + 1,
                        $network_id,
                        $wpdb->esc_like('_site_transient_') . '%',
                        time(),
                        $remaining
                        ),
                        ARRAY_A
                    );
                } else {
                    $found = $wpdb->get_results(
                        $wpdb->prepare(
                        'SELECT meta_key, site_id, 0 expires FROM %i
                         WHERE site_id=%d AND meta_key LIKE %s AND meta_key NOT LIKE %s
                         ORDER BY meta_key ASC LIMIT %d',
                        $wpdb->sitemeta,
                        $network_id,
                        $wpdb->esc_like('_site_transient_') . '%',
                        $wpdb->esc_like('_site_transient_timeout_') . '%',
                        $remaining
                        ),
                        ARRAY_A
                    );
                }
                $found = is_array($found) ? $found : [];
                foreach ($found as $row) {
                    $key = substr((string) $row['meta_key'], strlen('_site_transient_'));
                    $items[] = [
                        'id' => 'network_site_transient:' . $key,
                        'scope' => 'network_site_transient',
                        'key' => $key,
                        'label' => $key,
                        'detail' => 'Network site transient',
                    ];
                }
            }
            return $items;
        }

        if ($category === 'orphaned_postmeta') {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT pm.meta_id, pm.post_id, pm.meta_key
                     FROM %i pm LEFT JOIN %i p ON p.ID=pm.post_id
                     WHERE p.ID IS NULL ORDER BY pm.meta_id ASC LIMIT %d',
                    $wpdb->postmeta,
                    $wpdb->posts,
                    $limit
                ),
                ARRAY_A
            );
            $rows = is_array($rows) ? $rows : [];
            return array_map(static fn(array $row): array => [
                'id' => (int) $row['meta_id'],
                'label' => 'Meta #' . (int) $row['meta_id'] . ' · ' . (string) $row['meta_key'],
                'detail' => 'Missing post #' . (int) $row['post_id'],
            ], $rows);
        }

        if ($category === 'orphaned_commentmeta') {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT cm.meta_id, cm.comment_id, cm.meta_key
                     FROM %i cm LEFT JOIN %i c ON c.comment_ID=cm.comment_id
                     WHERE c.comment_ID IS NULL ORDER BY cm.meta_id ASC LIMIT %d',
                    $wpdb->commentmeta,
                    $wpdb->comments,
                    $limit
                ),
                ARRAY_A
            );
            $rows = is_array($rows) ? $rows : [];
            return array_map(static fn(array $row): array => [
                'id' => (int) $row['meta_id'],
                'label' => 'Meta #' . (int) $row['meta_id'] . ' · ' . (string) $row['meta_key'],
                'detail' => 'Missing comment #' . (int) $row['comment_id'],
            ], $rows);
        }

        if ($category === 'orphaned_usermeta') {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT um.umeta_id, um.user_id, um.meta_key
                     FROM %i um LEFT JOIN %i u ON u.ID=um.user_id
                     WHERE u.ID IS NULL ORDER BY um.umeta_id ASC LIMIT %d',
                    $wpdb->usermeta,
                    $wpdb->users,
                    $limit
                ),
                ARRAY_A
            );
            $rows = is_array($rows) ? $rows : [];
            return array_map(static fn(array $row): array => [
                'id' => (int) $row['umeta_id'],
                'label' => 'Meta #' . (int) $row['umeta_id'] . ' · ' . (string) $row['meta_key'],
                'detail' => 'Missing user #' . (int) $row['user_id'],
            ], $rows);
        }

        if ($category === 'orphaned_term_relationships') {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT tr.object_id, tr.term_taxonomy_id
                     FROM %i tr
                     LEFT JOIN %i tt ON tt.term_taxonomy_id=tr.term_taxonomy_id
                     WHERE tt.term_taxonomy_id IS NULL
                     ORDER BY tr.object_id ASC LIMIT %d',
                    $wpdb->term_relationships,
                    $wpdb->term_taxonomy,
                    $limit
                ),
                ARRAY_A
            );
            $rows = is_array($rows) ? $rows : [];
            return array_map(static fn(array $row): array => [
                'id' => (string) $row['object_id'] . ':' . (string) $row['term_taxonomy_id'],
                'object_id' => (int) $row['object_id'],
                'term_taxonomy_id' => (int) $row['term_taxonomy_id'],
                'label' => 'Object #' . (int) $row['object_id'],
                'detail' => 'Missing taxonomy #' . (int) $row['term_taxonomy_id'],
            ], $rows);
        }

        throw new InvalidArgumentException('Unknown cleanup category.');
    }

    public function cleanup_preview(string $category, array $overrides = [], int $limit = 25): array {
        $definitions = $this->cleanup_definitions();
        if (!isset($definitions[$category])) throw new InvalidArgumentException('Unknown cleanup category.');
        $settings = $this->normalize_cleanup_settings(array_merge($this->get_cleanup_settings(), $overrides));
        $stats = $this->cleanup_category_stats($category, $settings);
        return [
            'category' => array_merge(['key' => $category], $definitions[$category], $stats),
            'items' => $this->cleanup_candidates($category, $settings, $limit),
            'settings' => $settings,
        ];
    }

    public function run_cleanup_batch(string $category, array $overrides = [], int $limit = 100, string $confirmation = ''): array {
        global $wpdb;
        $definitions = $this->cleanup_definitions();
        if (!isset($definitions[$category])) throw new InvalidArgumentException('Unknown cleanup category.');
        $definition = $definitions[$category];
        if (($definition['risk'] ?? 'safe') !== 'safe') {
            $expected = (string) $definition['risk'] . ':' . $category;
            if (!hash_equals($expected, $confirmation)) {
                throw new RuntimeException('Explicit server-side confirmation is required for Review and Advanced cleanup categories.');
            }
        }

        $settings = $this->normalize_cleanup_settings(array_merge($this->get_cleanup_settings(), $overrides));
        $items = $this->cleanup_candidates($category, $settings, min(100, max(1, $limit)));
        $deleted = 0;
        $errors = [];

        foreach ($items as $item) {
            try {
                $ok = false;
                if ($category === 'revisions') {
                    $ok = (bool) wp_delete_post_revision((int) $item['id']);
                } elseif (in_array($category, ['auto_drafts', 'trashed_posts'], true)) {
                    $ok = (bool) wp_delete_post((int) $item['id'], true);
                } elseif ($category === 'orphaned_attachments') {
                    $ok = (bool) wp_delete_attachment((int) $item['id'], true);
                } elseif (in_array($category, ['spam_comments', 'trashed_comments', 'unapproved_comments', 'pingbacks', 'trackbacks'], true)) {
                    $ok = (bool) wp_delete_comment((int) $item['id'], true);
                } elseif (in_array($category, ['expired_transients', 'all_transients'], true)) {
                    $scope = (string) ($item['scope'] ?? '');
                    $key = (string) ($item['key'] ?? '');
                    if ($scope === 'transient') $ok = delete_transient($key);
                    elseif (in_array($scope, ['site_transient', 'network_site_transient'], true)) $ok = delete_site_transient($key);
                } elseif ($category === 'orphaned_postmeta') {
                    $ok = delete_metadata_by_mid('post', (int) $item['id']);
                } elseif ($category === 'orphaned_commentmeta') {
                    $ok = delete_metadata_by_mid('comment', (int) $item['id']);
                } elseif ($category === 'orphaned_usermeta') {
                    $ok = delete_metadata_by_mid('user', (int) $item['id']);
                } elseif ($category === 'orphaned_term_relationships') {
                    $result = $wpdb->delete(
                        $wpdb->term_relationships,
                        [
                            'object_id' => (int) ($item['object_id'] ?? 0),
                            'term_taxonomy_id' => (int) ($item['term_taxonomy_id'] ?? 0),
                        ],
                        ['%d', '%d']
                    );
                    $ok = $result !== false && $result > 0;
                }
                if ($ok) $deleted++;
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }

        $after = $this->cleanup_category_stats($category, $settings);
        return [
            'category' => $category,
            'attempted' => count($items),
            'deleted' => $deleted,
            'remaining' => $after['count'],
            'remaining_bytes' => $after['bytes'],
            'errors' => array_slice(array_values(array_unique($errors)), 0, 5),
        ];
    }

    public function run_automatic_cleanup(): array {
        $settings = $this->get_cleanup_settings();
        if (empty($settings['automatic_enabled'])) {
            return ['enabled' => false, 'deleted' => 0, 'categories' => [], 'has_more' => false];
        }

        $result = ['enabled' => true, 'deleted' => 0, 'categories' => [], 'remaining' => [], 'has_more' => false];
        foreach ($this->cleanup_definitions() as $key => $definition) {
            if (empty($definition['automatic'])) continue;
            $category_deleted = 0;
            $remaining = 0;
            $made_progress = false;
            for ($batch = 0; $batch < 5; $batch++) {
                $run = $this->run_cleanup_batch($key, $settings, 100);
                $category_deleted += (int) $run['deleted'];
                $remaining = (int) $run['remaining'];
                if ((int) $run['deleted'] > 0) $made_progress = true;
                if ((int) $run['attempted'] < 100 || $remaining === 0 || (int) $run['deleted'] === 0) break;
            }
            $result['categories'][$key] = $category_deleted;
            $result['remaining'][$key] = $remaining;
            $result['deleted'] += $category_deleted;
            if ($remaining > 0 && $made_progress) $result['has_more'] = true;
        }
        update_option('volixta_dbm_cleanup_last_run', time(), false);
        return $result;
    }

    public function global_search(string $query): array {
        $query = trim($query);
        if ($query === '') return ['tables' => [], 'options' => []];
        $needle = strtolower($query);
        $tables = [];
        foreach ($this->get_table_names() as $table) {
            if (str_contains(strtolower($table), $needle)) {
                $tables[] = $table;
                if (count($tables) >= 8) break;
            }
        }

        $options = $this->get_options($query, 'name', 'all', 1, 8);
        return [
            'tables' => $tables,
            'options' => array_map(static fn(array $item): array => [
                'name' => $item['name'],
                'autoloaded' => $item['autoloaded'],
                'value_bytes' => $item['value_bytes'],
            ], $options['items']),
        ];
    }
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
