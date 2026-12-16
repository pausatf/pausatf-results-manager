<?php
/**
 * Results Repository - Handles all database storage operations
 *
 * This class provides a clean separation between parsing logic and storage,
 * following the Repository pattern. All database operations for results
 * should go through this class.
 *
 * @package PAUSATF\Results\Storage
 * @since 2.3.0
 */

declare(strict_types=1);

namespace PAUSATF\Results\Storage;

use PAUSATF\Results\EventDate;
use PAUSATF\Results\ListedSex;
use PAUSATF\Results\Parsers\ParsedResults;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-result-corrections.php';

/**
 * Repository for result data storage operations
 */
class ResultsRepository {
    private string $results_table;
    private string $events_table;
    private string $imports_table;

    public function __construct() {
        global $wpdb;
        $this->results_table = $wpdb->prefix . 'pausatf_results';
        $this->events_table = $wpdb->posts;
        $this->imports_table = $wpdb->prefix . 'pausatf_imports';
    }

    /**
     * Store an event from parsed results
     *
     * @param ParsedResults $parsed The parsed results data
     * @param array $metadata Additional metadata (source_url, source_file, etc.)
     * @return int|\WP_Error Event ID or error
     */
    public function store_event(ParsedResults $parsed, array $metadata = []): int|\WP_Error {
        $existing_id = self::find_by_uid($parsed, $metadata) ?? $this->find_existing_event($parsed, $metadata);

        $post_data = [
            'post_type' => 'pausatf_event',
            'post_title' => $this->sanitize_event_name($parsed->event_name),
            'post_status' => 'publish',
            'meta_input' => $this->prepare_event_meta($parsed, $metadata),
        ];

        if (isset($metadata['event_uid']) || !$existing_id || get_post_meta($existing_id, '_pausatf_event_uid', true) === '') {
            $post_data['meta_input']['_pausatf_event_uid'] = $metadata['event_uid'] ?? $parsed->fallback_event_uid($metadata);
        }

        if ($existing_id) {
            $post_data['ID'] = $existing_id;
            $event_id = wp_update_post($post_data, true);

            /**
             * Fires after an existing event is updated
             *
             * @param int $event_id The event post ID
             * @param ParsedResults $parsed The parsed results
             * @param array $metadata Import metadata
             */
            do_action('pausatf_event_updated', $event_id, $parsed, $metadata);
        } else {
            $event_id = wp_insert_post($post_data, true);

            /**
             * Fires after a new event is created
             *
             * @param int $event_id The event post ID
             * @param ParsedResults $parsed The parsed results
             * @param array $metadata Import metadata
             */
            do_action('pausatf_event_created', $event_id, $parsed, $metadata);
        }

        if (!is_wp_error($event_id)) {
            $this->set_event_taxonomies($event_id, $parsed, $metadata);
        }

        return $event_id;
    }

    /**
     * Store individual results for an event
     *
     * @param int $event_id The event post ID
     * @param array<int, array<string, mixed>> $results Array of result data
     * @param bool $replace Whether to replace existing results
     * @return StorageResult
     */
    public function store_results(int $event_id, array $results, bool $replace = true): StorageResult {
        $batch = $this->write_batch($event_id, $results, $replace, false);
        if ($batch->is_success()) {
            $this->notify_import($batch, false);
        }
        return $batch;
    }

    /**
     * Update the WordPress event only after its replacement rows have committed.
     *
     * @param array<string, mixed> $post
     * @param array<int, array<string, mixed>>|ParsedResults $source
     * @param callable(int): void $set_terms
     */
    public function replace_event_results(array $post, array|ParsedResults $source, callable $set_terms): int|\WP_Error {
        $event_id = $post['ID'] ?? wp_insert_post(['post_status' => 'draft'] + $post, true);
        if (is_wp_error($event_id)) {
            return $event_id;
        }

        $parsed = $source instanceof ParsedResults;
        $batch = $this->write_batch($event_id, $parsed ? $source->results : $source, true, $parsed);
        if (!$batch->is_success()) {
            return new \WP_Error('results_storage_failed', $batch->errors[0]['message']);
        }

        $post['ID'] = $event_id;
        $updated = wp_update_post($post, true);
        if (is_wp_error($updated) || !$updated || get_post_status($event_id) !== $post['post_status']) {
            // WordPress publication filters can keep a post in draft even on a positive ID.
            return $this->record_pending_update(
                $event_id,
                $batch->inserted_records,
                $post['post_status'],
                $parsed ? ($source->metadata['html_sha256'] ?? null) : null
            );
        }
        $set_terms($event_id);
        delete_post_meta($event_id, '_pausatf_pending_result_update');
        delete_post_meta($event_id, '_pausatf_pending_html_sha256');
        $this->notify_import($batch, $parsed);
        return $event_id;
    }

    private function record_pending_update(int $event_id, int $rows, string $status, ?string $digest): \WP_Error {
        update_post_meta($event_id, '_pausatf_pending_result_update', [
            'rows' => $rows,
            'requested_status' => $status,
            'time' => current_time('mysql', true),
        ]);
        if ($digest !== null) {
            update_post_meta($event_id, '_pausatf_pending_html_sha256', $digest);
            // Metadata filters can report success without persisting the value.
            if (get_post_meta($event_id, '_pausatf_pending_html_sha256', true) !== $digest) {
                return new \WP_Error('event_update_failed', sprintf(
                    /* translators: %d is the WordPress event ID. */
                    __('Results were saved, but the event update failed and the upload could not be tracked. Retry only with event ID %d to avoid creating a duplicate.', 'pausatf-results'),
                    $event_id
                ));
            }
        }
        return new \WP_Error('event_update_failed', sprintf(
            /* translators: %d is the WordPress event ID. */
            __('Results were saved, but event %d could not be updated. Check its status and retry the import.', 'pausatf-results'),
            $event_id
        ));
    }

    private function notify_import(StorageResult $batch, bool $parsed): void {
        if (!$parsed) {
            do_action('pausatf_results_stored', $batch->event_id, $batch);
        }
        do_action('pausatf_results_imported', $batch->event_id, $batch->inserted_records);
    }

    /** @param array<int, mixed> $results */
    private function write_batch(int $event_id, array $results, bool $replace, bool $parsed): StorageResult {
        $batch = new StorageResult();
        $batch->event_id = $event_id;
        $batch->total_records = count($results);
        if ($event_id < 1 || !$results) {
            $batch->add_error(-1, __('An event and at least one result are required.', 'pausatf-results'));
            return $batch;
        }

        // Finish WordPress lookups and filters before taking any database locks.
        foreach ($results as $index => $result) {
            if (!is_array($result) || !is_string($result['athlete_name'] ?? null)
                || sanitize_text_field($result['athlete_name']) === '') {
                $batch->failed_records++;
                $batch->add_error((int) $index, __('Missing athlete name.', 'pausatf-results'));
                return $batch;
            }
            $row = $parsed ? $this->parsed_row($event_id, $result) : $this->canonical_row($event_id, $result);
            if ($row['raw_data'] === false || strlen($row['raw_data']) > 65535) {
                $batch->failed_records++;
                $batch->add_error((int) $index, __('Could not preserve the source row.', 'pausatf-results'));
                return $batch;
            }
            $row['athlete_id'] = $this->find_athlete($result, !$parsed);
            $results[$index] = $row;
        }

        $index = -1;
        try {
            $this->transaction($event_id, function ($connection) use ($event_id, $replace, $batch, $results, &$index): void {
                if ($replace) {
                    $batch->deleted_records = $this->remove_rows($connection, $event_id);
                }

                // Both row builders use fixed column names. Source keys stay in raw_data.
                $first = reset($results);
                $columns = implode('`, `', array_keys($first));
                $values = implode(', ', array_fill(0, count($first), '?'));
                $sql = "INSERT INTO `{$this->results_table}` (`{$columns}`) VALUES ({$values})";
                foreach ($results as $index => $row) {
                    if (!$connection->execute_query($sql, array_values($row)) || $connection->warning_count > 0) {
                        throw new \RuntimeException();
                    }
                    $batch->result_ids[] = $connection->insert_id;
                }
                $index = -1;
            });
            $batch->inserted_records = count($results);
        } catch (\Throwable $error) {
            $batch->deleted_records = 0;
            $batch->result_ids = [];
            $batch->failed_records = $index === -1 ? 0 : 1;
            $batch->add_error((int) $index, $error instanceof ActiveResultCorrection
                ? __('Review active corrections before replacing results.', 'pausatf-results')
                : __('Could not confirm the results were saved. Check the event before retrying.', 'pausatf-results'));
            return $batch;
        }

        update_post_meta($event_id, '_pausatf_result_count', $batch->inserted_records);
        return $batch;
    }

    /**
     * Preserve the HTML parsers' original values, including nulls and long race times.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function parsed_row(int $event_id, array $result): array {
        $data = ['event_id' => $event_id];
        foreach (['athlete_name', 'athlete_age', 'place', 'division', 'division_place', 'time_seconds',
            'time_display', 'points', 'payout', 'club', 'bib', 'pace'] as $field) {
            $data[$field] = $result[$field] ?? null;
        }
        $data['raw_data'] = json_encode($result);
        return $data + ListedSex::columns($result['sex'] ?? null);
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function canonical_row(int $event_id, array $result): array {
        // Prepare data with proper typing and sanitization
        $data = [
            'event_id' => $event_id,
            'athlete_name' => $this->sanitize_athlete_name($result['athlete_name'] ?? ''),
            'athlete_age' => $this->validate_age($result['athlete_age'] ?? null),
            'place' => $this->validate_place($result['place'] ?? null),
            'division' => sanitize_text_field($result['division'] ?? ''),
            'division_place' => $this->validate_place($result['division_place'] ?? null),
            'time_seconds' => $this->validate_time_seconds($result['time_seconds'] ?? null),
            'time_display' => sanitize_text_field($result['time_display'] ?? ''),
            'points' => $this->validate_decimal($result['points'] ?? null),
            'payout' => $this->validate_decimal($result['payout'] ?? null),
            'club' => sanitize_text_field($result['club'] ?? ''),
            'bib' => sanitize_text_field($result['bib'] ?? ''),
            'pace' => sanitize_text_field($result['pace'] ?? ''),
            'raw_data' => wp_json_encode($result),
            'created_at' => current_time('mysql'),
        ];

        return $data + ListedSex::columns($result['sex'] ?? null);
    }

    /**
     * Prefer an exact ID match before checking the source and event details.
     */
    public static function find_by_uid(ParsedResults $parsed, array $metadata): ?int {
        global $wpdb;

        $uid = $metadata['event_uid'] ?? $parsed->fallback_event_uid($metadata);
        $candidates = [$uid];
        if (!isset($metadata['event_uid']) && $uid !== '') {
            $candidates[] = self::previous_event_uid($parsed, $metadata);
        }
        foreach ($candidates as $event_uid) {
            if ($event_uid === '') {
                continue;
            }
            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT m.post_id FROM {$wpdb->postmeta} m
                 JOIN {$wpdb->posts} p ON p.ID = m.post_id
                 WHERE p.post_type = 'pausatf_event' AND m.meta_key = '_pausatf_event_uid' AND m.meta_value = %s LIMIT 1",
                $event_uid
            ));
            if ($existing) {
                return (int) $existing;
            }
        }

        return null;
    }

    private function find_existing_event(ParsedResults $parsed, array $metadata): ?int {
        global $wpdb;

        // Check by source URL first (most reliable)
        if (!empty($metadata['source_url'])) {
            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta}
                 WHERE meta_key = '_pausatf_source_url' AND meta_value = %s
                 LIMIT 1",
                $metadata['source_url']
            ));

            if ($existing) {
                return (int) $existing;
            }
        }

        // Check by source file
        if (!empty($metadata['source_file'])) {
            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta}
                 WHERE meta_key = '_pausatf_source_file' AND meta_value = %s
                 LIMIT 1",
                $metadata['source_file']
            ));

            if ($existing) {
                return (int) $existing;
            }
        }

        // Check by name and date (fallback)
        if (!empty($parsed->event_name) && !empty($parsed->event_date)) {
            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT p.ID FROM {$wpdb->posts} p
                 " . EventDate::sql_join('p.ID', 'm') . "
                 WHERE p.post_type = 'pausatf_event'
                 AND p.post_title = %s
                 AND " . EventDate::sql_expr('m') . " = %s
                 LIMIT 1",
                $parsed->event_name,
                $parsed->event_date
            ));

            if ($existing) {
                return (int) $existing;
            }
        }

        return null;
    }

    /**
     * Prepare event meta data
     */
    private function prepare_event_meta(ParsedResults $parsed, array $metadata): array {
        return [
            '_pausatf_event_date' => $parsed->event_date,
            '_pausatf_event_location' => $parsed->event_location,
            '_pausatf_event_type' => $parsed->event_type,
            '_pausatf_source_url' => $metadata['source_url'] ?? '',
            '_pausatf_source_file' => $metadata['source_file'] ?? '',
            '_pausatf_parser_used' => $metadata['parser'] ?? '',
            '_pausatf_result_count' => count($parsed->results),
            '_pausatf_divisions' => $parsed->divisions,
            '_pausatf_imported_at' => current_time('mysql'),
            '_pausatf_import_warnings' => $parsed->warnings,
            '_pausatf_import_metadata' => $parsed->metadata,
        ];
    }

    /** Lookup only. Older events may have no remaining source metadata. */
    private static function previous_event_uid(ParsedResults $parsed, array $metadata): string {
        $identity = $parsed->event_identity($metadata);
        return $identity === '' ? '' : 'legacy-' . md5($identity);
    }

    /**
     * Set event taxonomies based on parsed data
     */
    private function set_event_taxonomies(int $event_id, ParsedResults $parsed, array $metadata): void {
        // Set event type
        if (!empty($parsed->event_type)) {
            wp_set_object_terms($event_id, $parsed->event_type, 'pausatf_event_type');
        }

        // Set year/season
        if (!empty($parsed->event_date)) {
            $year = date('Y', strtotime($parsed->event_date));
            wp_set_object_terms($event_id, $year, 'pausatf_season');
        }

        // Set divisions
        if (!empty($parsed->divisions)) {
            wp_set_object_terms($event_id, $parsed->divisions, 'pausatf_division');
        }

        /**
         * Allows adding custom taxonomies after event is saved
         *
         * @param int $event_id The event post ID
         * @param ParsedResults $parsed The parsed results
         * @param array $metadata Import metadata
         */
        do_action('pausatf_set_event_taxonomies', $event_id, $parsed, $metadata);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function find_athlete(array $result, bool $use_filter): ?int {
        $name = $result['athlete_name'] ?? '';
        if (empty($name)) {
            return null;
        }

        global $wpdb;

        // Stable source identities always win over names. A name can change;
        // a source identifier is the durable link across meet imports.
        foreach (['athlete_uid', 'athlete_source_id'] as $key) {
            if (!empty($result[$key])) {
                $athlete = $wpdb->get_var($wpdb->prepare(
                    "SELECT post_id FROM {$wpdb->postmeta}
                     WHERE meta_key IN ('_pausatf_athlete_uid', '_pausatf_source_athlete_id')
                     AND meta_value = %s LIMIT 1",
                    sanitize_text_field((string) $result[$key])
                ));
                if ($athlete) {
                    return (int) $athlete;
                }
            }
        }

        $normalized = $this->normalize_athlete_name($name);
        if ($normalized !== '') {
            $athlete = $wpdb->get_var($wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta}
                 WHERE meta_key = '_pausatf_name_normalized' AND meta_value = %s LIMIT 1",
                $normalized
            ));
            if ($athlete) {
                return (int) $athlete;
            }
        }

        // Try exact match first
        $athlete = get_page_by_title($name, OBJECT, 'pausatf_athlete');
        if ($athlete) {
            return $athlete->ID;
        }

        /**
         * Filter to allow custom athlete matching logic
         *
         * @param int|null $athlete_id The matched athlete ID or null
         * @param array $result The result data being imported
         */
        return $use_filter ? apply_filters('pausatf_find_athlete', null, $result) : null;
    }

    private function normalize_athlete_name(string $name): string {
        $name = strtolower(remove_accents(wp_strip_all_tags($name)));
        $name = preg_replace('/[^a-z0-9]+/', ' ', $name) ?: '';
        return trim($name);
    }

    /**
     * Get results for an event
     *
     * @param int $event_id The event post ID
     * @param array $args Query arguments (orderby, order, division, sex, limit, offset)
     * @return array Array of result objects
     */
    public function get_results(int $event_id, array $args = []): array {
        global $wpdb;

        $defaults = [
            'orderby' => 'place',
            'order' => 'ASC',
            'division' => '',
            'sex' => '',
            'limit' => 0,
            'offset' => 0,
        ];

        $args = wp_parse_args($args, $defaults);

        $sql = "SELECT * FROM {$this->results_table} WHERE event_id = %d";
        $params = [$event_id];

        if (!empty($args['division'])) {
            $sql .= " AND division = %s";
            $params[] = $args['division'];
        }

        if (!empty($args['sex'])) {
            $sql .= " AND sex = %s";
            $params[] = $args['sex'];
        }

        // Whitelist orderby columns
        $allowed_orderby = ['place', 'division_place', 'time_seconds', 'points', 'athlete_name'];
        $orderby = in_array($args['orderby'], $allowed_orderby, true) ? $args['orderby'] : 'place';
        $order = strtoupper($args['order']) === 'DESC' ? 'DESC' : 'ASC';

        $sql .= " ORDER BY {$orderby} {$order}";

        if ($args['limit'] > 0) {
            $sql .= " LIMIT %d OFFSET %d";
            $params[] = $args['limit'];
            $params[] = $args['offset'];
        }

        return $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);
    }

    /**
     * Serialize imports, deletes and corrections for one event. The callback must
     * only use the captured handle. wpdb can reconnect and replay on autocommit.
     *
     * @internal
     * @param callable(\mysqli):void $write
     */
    public function transaction(int $event_id, callable $write): void {
        global $wpdb;

        foreach ([$this->results_table, $this->events_table, $wpdb->postmeta] as $table) {
            if (!preg_match('/^[a-zA-Z0-9_]+$/D', $table) || $wpdb->get_var($wpdb->prepare(
                'SELECT ENGINE FROM information_schema.tables
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND @@session.autocommit = 1',
                $table
            )) !== 'InnoDB') {
                throw new \RuntimeException();
            }
        }
        /** @var \mysqli $connection */
        $connection = $wpdb->dbh;
        // SET TRANSACTION fails in a caller's transaction, which START would commit.
        if (!$connection->query('SET TRANSACTION READ WRITE') || !$connection->query('START TRANSACTION')) {
            throw new \RuntimeException();
        }
        try {
            $post = $connection->execute_query(
                "SELECT ID FROM `{$this->events_table}` WHERE ID = ? AND post_type = 'pausatf_event'
                 AND post_status NOT IN ('trash', 'auto-draft') FOR UPDATE", [$event_id]
            );
            if (!is_object($post) || !$post->fetch_assoc()) {
                throw new \RuntimeException();
            }
            $write($connection);
            if (!$connection->query('COMMIT')) {
                throw new \RuntimeException();
            }
        } catch (\Throwable $error) {
            if (!$connection->query('ROLLBACK')) {
                throw new \RuntimeException();
            }
            throw $error;
        }
    }

    /** @param \mysqli $connection */
    private function remove_rows(object $connection, int $event_id): int {
        ResultCorrections::check_replacement($connection, $event_id);
        if (!$connection->execute_query("DELETE FROM `{$this->results_table}` WHERE event_id = ?", [$event_id])) {
            throw new \RuntimeException();
        }
        return (int) $connection->affected_rows;
    }

    public function delete_results(int $event_id): int {
        $deleted = 0;
        try {
            $this->transaction($event_id, function ($connection) use ($event_id, &$deleted): void {
                $deleted = $this->remove_rows($connection, $event_id);
            });
        } catch (\Throwable) {
            return 0;
        }

        /**
         * Fires after results are deleted
         *
         * @param int $event_id The event post ID
         * @param int $deleted Number of deleted records
         */
        do_action('pausatf_results_deleted', $event_id, $deleted);

        return $deleted ?: 0;
    }

    /**
     * Log an import operation
     */
    public function log_import(array $data): int {
        global $wpdb;

        $wpdb->insert(
            $this->imports_table,
            [
                'source_url' => $data['source_url'] ?? '',
                'source_file' => $data['source_file'] ?? '',
                'parser' => $data['parser'] ?? '',
                'status' => $data['status'] ?? 'processing',
                'event_id' => $data['event_id'] ?? null,
                'records_imported' => $data['records_imported'] ?? 0,
                'error_message' => $data['error_message'] ?? null,
                'created_at' => current_time('mysql'),
            ]
        );

        return $wpdb->insert_id;
    }

    /**
     * Update import log
     */
    public function update_import_log(int $import_id, array $data): void {
        global $wpdb;

        $data['updated_at'] = current_time('mysql');

        $wpdb->update($this->imports_table, $data, ['id' => $import_id]);
    }

    /**
     * Get import history
     */
    public function get_import_history(int $limit = 50, int $offset = 0): array {
        global $wpdb;

        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->imports_table}
             ORDER BY created_at DESC
             LIMIT %d OFFSET %d",
            $limit,
            $offset
        ), ARRAY_A);
    }

    // ===== Validation/Sanitization Helpers =====

    private function sanitize_event_name(string $name): string {
        $name = trim($name);
        if (empty($name)) {
            return 'Untitled Event';
        }
        return sanitize_text_field($name);
    }

    private function sanitize_athlete_name(string $name): string {
        $name = trim($name);
        // Remove excess whitespace
        $name = preg_replace('/\s+/', ' ', $name);
        // Basic title case for names
        return sanitize_text_field($name);
    }

    private function validate_age(?int $age): ?int {
        if ($age === null) {
            return null;
        }
        if ($age < 1 || $age > 120) {
            return null;
        }
        return $age;
    }

    private function validate_place(?int $place): ?int {
        if ($place === null) {
            return null;
        }
        return $place > 0 ? $place : null;
    }

    private function validate_time_seconds(?int $seconds): ?int {
        if ($seconds === null) {
            return null;
        }
        // Multi-day ultras can exceed 72 hours. Keep the full unsigned INT range.
        return ($seconds > 0 && $seconds <= 4294967295) ? $seconds : null;
    }

    private function validate_decimal(?float $value): ?float {
        if ($value === null) {
            return null;
        }
        return $value >= 0 ? round($value, 2) : null;
    }
}

/**
 * Storage result data structure
 */
class StorageResult {
    public int $event_id = 0;
    public int $total_records = 0;
    public int $inserted_records = 0;
    public int $failed_records = 0;
    public int $deleted_records = 0;
    /** @var list<int|string> */
    public array $result_ids = [];
    /** @var list<array{index: int, message: string}> */
    public array $errors = [];

    public function add_error(int $index, string $message): void {
        $this->errors[] = [
            'index' => $index,
            'message' => $message,
        ];
    }

    public function has_errors(): bool {
        return !empty($this->errors);
    }

    public function is_success(): bool {
        return $this->inserted_records > 0 && $this->failed_records === 0;
    }

    /** @return array<string, mixed> */
    public function to_array(): array {
        return [
            'event_id' => $this->event_id,
            'total_records' => $this->total_records,
            'inserted_records' => $this->inserted_records,
            'failed_records' => $this->failed_records,
            'deleted_records' => $this->deleted_records,
            'result_ids' => $this->result_ids,
            'errors' => $this->errors,
            'success' => $this->is_success(),
        ];
    }
}
