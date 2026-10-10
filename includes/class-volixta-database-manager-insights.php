<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This on-demand database inspection tool must check current metadata and media references. A cached result could incorrectly classify live data as unused.

/**
 * On-demand, read-only database insights. Never deletes media or duplicate metadata.
 * Queries are deliberately bounded and are not run during the regular cleanup scan.
 */
final class Volixta_Database_Manager_Insights {
    private const DUPLICATE_SAMPLE = 1500;
    private const MEDIA_PAGE_SIZE = 10;
    private const MEDIA_EXCLUSION_OPTION = 'volixta_dbm_media_report_exclusions';

    private static function safe_meta_key(string $key): bool {
        // Never include credentials or authentication metadata in an inspection report.
        return !preg_match('/(?:api[_-]?key|password|passwd|secret|token|credential|auth[_-]?key|session[_-]?token|private[_-]?key|connectors?[_-])/i', $key);
    }

    /**
     * Exact-value candidates within a bounded sample of RECENT metadata rows.
     * SQL hashes the value; the browser never receives values or fingerprints.
     * Identical metadata is not necessarily redundant and cannot be deleted here.
     */
    public function duplicate_metadata_report(): array {
        global $wpdb;
        $tables = [
            'postmeta' => [$wpdb->postmeta, 'post_id'],
            'commentmeta' => [$wpdb->commentmeta, 'comment_id'],
            'usermeta' => [$wpdb->usermeta, 'user_id'],
            'termmeta' => [$wpdb->termmeta, 'term_id'],
        ];
        $groups = [];
        $scanned = [];
        foreach ($tables as $kind => [$table, $owner_column]) {
            // SELECT only the digest, not meta_value; table and columns are hard-coded.
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT meta_id, %i owner_id, meta_key, SHA2(meta_value, 256) value_digest
                     FROM %i ORDER BY meta_id DESC LIMIT %d',
                    $owner_column, $table, self::DUPLICATE_SAMPLE
                ),
                ARRAY_A
            );
            if ($wpdb->last_error !== '') {
                throw new RuntimeException(esc_html($wpdb->last_error));
            }
            $rows = is_array($rows) ? $rows : [];
            $scanned[$kind] = count($rows);
            $by_signature = [];
            foreach ($rows as $row) {
                $key = (string) $row['meta_key'];
                if (!self::safe_meta_key($key)) continue;
                $signature = hash('sha256', (string) $row['owner_id'] . "\0" . $key . "\0" . (string) $row['value_digest']);
                if (!isset($by_signature[$signature])) {
                    $by_signature[$signature] = [
                        'table' => $kind,
                        'owner_id' => (int) $row['owner_id'],
                        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Output array field; this is not a database query.
                        'meta_key' => $key,
                        'copies' => 0,
                        'sample_meta_ids' => [],
                    ];
                }
                $by_signature[$signature]['copies']++;
                if (count($by_signature[$signature]['sample_meta_ids']) < 4) {
                    $by_signature[$signature]['sample_meta_ids'][] = (int) $row['meta_id'];
                }
            }
            foreach ($by_signature as $group) {
                if ($group['copies'] >= 2) $groups[] = $group;
            }
        }
        usort($groups, static fn(array $a, array $b): int => $b['copies'] <=> $a['copies']);
        return [
            'read_only' => true,
            'sample_per_table' => self::DUPLICATE_SAMPLE,
            'scanned' => $scanned,
            'groups_in_sample' => count($groups),
            'items' => array_slice($groups, 0, 40),
            'limited' => count($groups) > 40,
            'warning' => 'Only the latest 1,500 rows per metadata table are inspected. Repeated values can be intentional; no deletion is offered.',
        ];
    }

    private static function excluded_media_ids(): array {
        $saved = get_option(self::MEDIA_EXCLUSION_OPTION, []);
        if (!is_array($saved)) return [];
        return array_values(array_unique(array_filter(array_map('absint', $saved))));
    }

    public function set_media_exclusions(array $ids): array {
        if (count($ids) > 500) {
            throw new InvalidArgumentException('The exclusion list may contain at most 500 IDs.');
        }
        $clean = [];
        foreach ($ids as $id) {
            if (!is_scalar($id) || !preg_match('/^[0-9]+$/D', (string) $id)) {
                throw new InvalidArgumentException('Exclusions must contain numeric attachment IDs.');
            }
            $id = absint($id);
            if (!$id || get_post_type($id) !== 'attachment') {
                throw new InvalidArgumentException('Each excluded ID must be an existing attachment.');
            }
            $clean[$id] = $id;
        }
        $clean = array_values($clean);
        sort($clean, SORT_NUMERIC);
        update_option(self::MEDIA_EXCLUSION_OPTION, $clean, false);
        return $clean;
    }

    /**
     * This is an advisory report, not proof of non-use. An image may be referenced
     * in theme files, CSS, external services or plugins with custom storage.
     */
    public function media_report(int $after_id = 0): array {
        global $wpdb;
        $after_id = max(0, $after_id);
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ID, post_title, post_parent, post_mime_type FROM %i
                 WHERE post_type='attachment' AND post_status NOT IN ('trash','auto-draft')
                   AND ID > %d ORDER BY ID ASC LIMIT %d",
                $wpdb->posts, $after_id, self::MEDIA_PAGE_SIZE + 1
            ), ARRAY_A
        );
        if ($wpdb->last_error !== '') throw new RuntimeException(esc_html($wpdb->last_error));
        $rows = is_array($rows) ? $rows : [];
        $has_more = count($rows) > self::MEDIA_PAGE_SIZE;
        $rows = array_slice($rows, 0, self::MEDIA_PAGE_SIZE);
        $excluded = self::excluded_media_ids();
        $items = [];
        $linked = 0;
        $skipped = 0;
        $last_id = $after_id;

        foreach ($rows as $row) {
            $id = (int) $row['ID'];
            $last_id = $id;
            if (in_array($id, $excluded, true)) { $skipped++; continue; }
            // An attachment linked to a parent is deliberately treated as in use.
            if ((int) $row['post_parent'] > 0) { $linked++; continue; }
            if ($this->has_known_media_reference($id)) { $linked++; continue; }

            $items[] = [
                'id' => $id,
                'title' => (string) ($row['post_title'] ?: ('Attachment #' . $id)),
                'mime' => (string) $row['post_mime_type'],
                'edit_url' => admin_url('post.php?post=' . $id . '&action=edit'),
            ];
        }
        return [
            'read_only' => true,
            'checked' => count($rows),
            'linked' => $linked,
            'excluded' => $skipped,
            'exclusions' => $excluded,
            'items' => $items,
            'next_cursor' => $has_more ? $last_id : null,
            'warning' => 'Potentially unused means no reference was found in the checked WordPress content or metadata. Theme code, CSS, remote services and custom plugin data may still reference these files. Do not delete based on this report alone.',
        ];
    }

    private function has_known_media_reference(int $id): bool {
        global $wpdb;
        $url = wp_get_attachment_url($id);
        $url = is_string($url) ? $url : '';
        // SQL structure is fixed: only identifiers and LIKE values are placeholders.
        // Empty attachment URLs must never generate a LIKE '%%' condition.
        $url_like = '%' . $wpdb->esc_like($url) . '%';
        $escaped_url_like = '%' . $wpdb->esc_like(str_replace('/', '\\/', $url)) . '%';
        $found = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT ID FROM %i WHERE ID <> %d AND (
                    post_content LIKE %s OR post_content LIKE %s OR
                    post_content LIKE %s OR post_content LIKE %s OR
                    post_content LIKE %s OR
                    (%s <> '' AND (post_content LIKE %s OR post_content LIKE %s))
                ) LIMIT 1",
                $wpdb->posts,
                $id,
                '%' . $wpdb->esc_like('wp-image-' . $id) . '%',
                '%' . $wpdb->esc_like('"id":' . $id . ',') . '%',
                '%' . $wpdb->esc_like('"id":' . $id . '}') . '%',
                '%' . $wpdb->esc_like('"id":"' . $id . '"') . '%',
                '%' . $wpdb->esc_like('"mediaId":' . $id) . '%',
                $url,
                $url_like,
                $escaped_url_like
            )
        );
        if ($wpdb->last_error !== '') throw new RuntimeException(esc_html($wpdb->last_error));
        if ($found !== null) return true;

        // Featured images and builder fields: IDs, URLs, and JSON/serialized content.
        $found = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT meta_id FROM %i WHERE post_id <> %d AND (
                    meta_value = %s OR meta_value LIKE %s OR
                    meta_value LIKE %s OR meta_value LIKE %s OR
                    (%s <> '' AND (meta_value LIKE %s OR meta_value LIKE %s))
                ) LIMIT 1",
                $wpdb->postmeta,
                $id,
                (string) $id,
                '%' . $wpdb->esc_like('"id":' . $id) . '%',
                '%' . $wpdb->esc_like('"id":"' . $id . '"') . '%',
                '%' . $wpdb->esc_like('"image_id":' . $id) . '%',
                $url,
                $url_like,
                $escaped_url_like
            )
        );
        if ($wpdb->last_error !== '') throw new RuntimeException(esc_html($wpdb->last_error));
        if ($found !== null) return true;

        // WordPress custom logos and widget data are often stored in wp_options.
        // Look only at known presentation options, never return their values.
        $found = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT option_id FROM %i WHERE (
                    option_name LIKE %s OR option_name LIKE %s OR option_name = %s
                ) AND (
                    (%s <> '' AND option_value LIKE %s) OR
                    option_value LIKE %s OR option_value LIKE %s
                ) LIMIT 1",
                $wpdb->options,
                $wpdb->esc_like('theme_mods_') . '%',
                $wpdb->esc_like('widget_') . '%',
                'sidebars_widgets',
                $url,
                $url_like,
                '%' . $wpdb->esc_like('"custom_logo":' . $id) . '%',
                '%' . $wpdb->esc_like('"id":' . $id) . '%'
            )
        );
        if ($wpdb->last_error !== '') throw new RuntimeException(esc_html($wpdb->last_error));
        if ($found !== null) return true;
        return false;
    }
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
