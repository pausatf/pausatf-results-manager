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
use PAUSATF\Results\EventSummaryCache;
use PAUSATF\Results\ListedSex;
use PAUSATF\Results\ResultFields;
use PAUSATF\Results\Parsers\ParsedResults;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-import-locks.php';
require_once __DIR__ . '/class-result-corrections.php';
require_once __DIR__ . '/class-import-athlete-matches.php';
require_once dirname(__DIR__) . '/class-result-fields.php';
require_once dirname(__DIR__) . '/class-event-date.php';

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
        if (self::reset_pending()) {
            return new \WP_Error('reset_pending', __('Cannot import during a results reset. Please try again later.', 'pausatf-results'));
        }
        if ($parsed->event_date !== null && $parsed->event_date !== '' && EventDate::import_year($parsed->event_date) === null) {
            return new \WP_Error('invalid_event_date', __('Check the competition date before saving the event.', 'pausatf-results'));
        }
        if (isset($metadata['event_uid']) && trim((string) $metadata['event_uid']) === '') {
            return self::event_conflict();
        }
        return ImportLocks::run([
            'uid' => isset($metadata['event_uid']) ? (string) $metadata['event_uid'] : self::fallback_uids($parsed, $metadata),
            'file' => $metadata['source_file'] ?? null,
            'url' => $metadata['source_url'] ?? null,
            // Reserve the day because MySQL title collations can fold accents.
            'day' => $parsed->event_date,
        ], fn(ImportLocks $locks) => $this->write_event($parsed, $metadata, $locks));
    }

    /** @param array<string,mixed> $metadata */
    private function write_event(ParsedResults $parsed, array $metadata, ImportLocks $locks): int|\WP_Error {
        $existing_id = self::resolve_event($parsed, $metadata);
        if (is_wp_error($existing_id)) {
            return $existing_id;
        }

        if ($existing_id && isset($parsed->metadata['road_list'])) {
            return new \WP_Error('separate_road_list', self::road_error());
        }
        $status = $existing_id ? self::replacement_status($existing_id) : (isset($parsed->metadata['road_list']) ? 'draft' : 'publish');
        if (is_wp_error($status)) {
            return $status;
        }
        $post_data = [
            'post_type' => 'pausatf_event',
            'post_title' => $this->sanitize_event_name($parsed->event_name),
            'post_status' => $status,
            'meta_input' => $this->prepare_event_meta($parsed, $metadata),
        ];

        if (isset($metadata['event_uid']) || !$existing_id || get_post_meta($existing_id, '_pausatf_event_uid', true) === '') {
            $post_data['meta_input']['_pausatf_event_uid'] = $metadata['event_uid'] ?? $parsed->fallback_event_uid($metadata);
        }

        if ($existing_id ? !$locks->reserve_event($existing_id) : !$locks->owned()) {
            return ImportLocks::busy();
        }
        if ($existing_id) {
            $post_data['ID'] = $existing_id;
            unset($post_data['post_status']);
            if (trim($parsed->event_name) === '') {
                unset($post_data['post_title']);
            }
            $post_data['meta_input'] = array_filter($post_data['meta_input'],
                static fn($value) => $value !== null && $value !== '');
            $event_id = wp_update_post($post_data, true);
            if (is_wp_error($event_id)) {
                return $event_id;
            }
            if (!$locks->owned()) {
                return ImportLocks::interrupted($event_id);
            }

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
            if (is_wp_error($event_id)) {
                return $event_id;
            }
            if (!$locks->reserve_event($event_id)) {
                return ImportLocks::interrupted($event_id);
            }

            /**
             * Fires after a new event is created
             *
             * @param int $event_id The event post ID
             * @param ParsedResults $parsed The parsed results
             * @param array $metadata Import metadata
             */
            do_action('pausatf_event_created', $event_id, $parsed, $metadata);
        }

        if (!$locks->owned()) {
            return ImportLocks::interrupted($event_id);
        }
        $this->set_event_taxonomies($event_id, $parsed, $metadata);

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
    public function replace_event_results(
        array $post, array|ParsedResults $source, callable $set_terms, bool $new_only = false, ?ImportLocks $locks = null
    ): int|\WP_Error {
        if (self::reset_pending()) {
            return new \WP_Error('reset_pending', __('Cannot import during a results reset. Please try again later.', 'pausatf-results'));
        }
        if ($new_only && isset($post['ID'])) {
            return new \WP_Error('existing_event', __('Background imports require a new event.', 'pausatf-results'));
        }
        $parsed = $source instanceof ParsedResults;
        $rows = $parsed ? $source->results : $source;
        $separate = array_any($rows, static fn($row) => in_array($row['road_list'] ?? null, ['M', 'F'], true));
        if ($separate) {
            // Retry the original file only. The transaction also requires a draft with no rows.
            $digest = $parsed ? ($source->metadata['html_sha256'] ?? '') : '';
            if (!$parsed || $new_only || (isset($post['ID']) && ($digest === ''
                || $digest !== get_post_meta($post['ID'], '_pausatf_import_html_sha256', true)))) {
                return new \WP_Error('separate_road_list', self::road_error());
            }
            $post['post_status'] = 'draft';
        }
        $event_id = $post['ID'] ?? wp_insert_post(['post_status' => 'draft'] + $post, true);
        if (is_wp_error($event_id)) {
            return $event_id;
        }

        if ($locks && !$locks->reserve_event($event_id)) {
            return isset($post['ID']) ? ImportLocks::busy() : ImportLocks::interrupted($event_id);
        }

        $hytek = $parsed && ($source->metadata['source'] ?? '') === 'hytek';
        // An insert hook can populate the new draft before its ID reaches us.
        // Never delete rows written during that interval.
        $fresh = $new_only || $separate || ($locks && !isset($post['ID']));
        $batch = $this->write_batch(
            $event_id, $rows, !$fresh, $parsed, hytek: $hytek, new: $fresh, locks: $locks
        );
        if (!$batch->is_success()) {
            return new \WP_Error('results_storage_failed', $batch->errors[0]['message']);
        }

        // Count listeners run after commit and can switch the site or connection.
        if ($locks && !$locks->owned()) {
            return ImportLocks::interrupted($event_id);
        }
        // Never replay the original draft over a concurrent edit.
        if ($new_only) {
            if (!self::unchanged_background_draft($event_id, $post)) {
                return new \WP_Error('draft_changed', __('The draft changed during import. Review its saved results before publishing.', 'pausatf-results'));
            }
            $post = ['post_status' => 'publish'];
        }

        // Existing HTML imports must not undo a withdrawal made during parsing.
        $update = ['ID' => $event_id] + $post;
        $can_update = true;
        if ($fresh) {
            wp_cache_delete($event_id, 'posts');
            $can_update = get_post_type($event_id) === 'pausatf_event' && get_post_status($event_id) === 'draft';
        } elseif ($parsed && isset($post['ID']) && !$hytek) {
            // wp_update_post merges the cached post with the supplied fields.
            wp_cache_delete($event_id, 'posts');
            $can_update = get_post_type($event_id) === 'pausatf_event' && get_post_status($event_id) === $post['post_status'];
            unset($update['post_status']);
        }
        // The inserted draft already has its metadata. Never publish a standalone list.
        if ($separate && !$can_update) {
            return ImportLocks::interrupted($event_id);
        }
        $updated = $can_update ? $event_id : false;
        if ($can_update && !$separate) {
            $updated = wp_update_post($update, true);
        }
        if ($locks && !$locks->owned()) {
            return ImportLocks::interrupted($event_id);
        }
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
        if ($locks && !$locks->owned()) {
            return ImportLocks::interrupted($event_id);
        }
        delete_post_meta($event_id, '_pausatf_pending_result_update');
        delete_post_meta($event_id, '_pausatf_pending_html_sha256');
        $this->notify_import($batch, $parsed);
        return $event_id;
    }

    /** @param array<string,mixed> $post */
    private static function unchanged_background_draft(int $event_id, array $post): bool {
        wp_cache_delete($event_id, 'posts');
        wp_cache_delete($event_id, 'post_meta');
        $current = get_post($event_id);
        if (!is_object($current) || $current->post_type !== 'pausatf_event' || $current->post_status !== 'draft'
            || $current->post_password !== '' || $current->post_content !== '' || $current->post_excerpt !== ''
            || wp_specialchars_decode($current->post_title, ENT_QUOTES) !== wp_specialchars_decode($post['post_title'], ENT_QUOTES)
            || EventDate::get($event_id) !== $post['meta_input']['_pausatf_event_date']) {
            return false;
        }
        foreach ($post['meta_input'] as $field => $value) {
            if (get_post_meta($event_id, $field, true) !== ($value ?? '')) {
                return false;
            }
        }
        return true;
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

    /**
     * Upload finishers to the selected event without editing the calendar post.
     * Hy-Tek athlete IDs belong to the meet, never to the WordPress posts table.
     *
     * @param list<array<string,mixed>> $results
     * @param list<array<string,mixed>> $repeated_headers Rows included in the old HTML batch digest.
     * @return int|\WP_Error
     */
    public function store_upload(
        int $event_id, array $results, bool $replace, string $format, ?int $director = null,
        array $repeated_headers = [], bool $word_tags = false
    ): int|\WP_Error {
        $keys = $identified = [];
        foreach ($results as $i => $result) {
            if (!ResultFields::valid_result($result) || json_encode($result) === false) {
                return new \WP_Error('invalid_result', sprintf(
                    /* translators: %d is a one-based result number. */
                    __('Check the fields of result %d.', 'pausatf-results'), $i + 1
                ));
            }
            $identity = $format === 'html' ? self::html_identity($result) : $result;
            $key = ResultFields::csv_fingerprint($identity, [$format]);
            $keys[] = $key;
            if ($format === 'html' && isset($result['source_line'], $result['sex'])
                && (array_key_exists('division_total', $result) || isset($result['division_source_line']))) {
                $identified[ResultFields::printout_key($result['source_line'], $result['sex'])] = $i + 1;
            }
            if (($result['bib'] ?? '') !== '' || ($result['athlete_id'] ?? '') !== '') {
                if (isset($identified[$key])) {
                    return new \WP_Error('duplicate_result', sprintf(
                        /* translators: 1: repeated result number, 2: original result number. */
                        __('Result %1$d repeats result %2$d.', 'pausatf-results'), $i + 1, $identified[$key]
                    ));
                }
                $identified[$key] = $i + 1;
                // Older rows predate upload markers. Hy-Tek stored just the D3 result.
                $identified[self::legacy_fingerprint($result)] = $i + 1;
                if ($format === 'html' && isset($result['source_line'], $result['bib'], $result['place'])) {
                    $identified[ResultFields::pre_identity($result)] = $i + 1;
                    $identified[ResultFields::pre_identity($result, missing_mark: true)] = $i + 1;
                }
            }
        }
        if (!$replace && $format === 'html') {
            foreach ($results as $index => $row) {
                // Older Word cleanup could discard a surname. Check the printed rank and
                // time even when the original report had no bib.
                if ($word_tags && (($row['place'] ?? 0) > 0 || ($row['bib'] ?? '') !== '' || ($row['time_display'] ?? '') !== '')) {
                    $identified['word-tags'] = 1;
                    $identified[self::word_identity($row)] = $index + 1;
                }
                if (!isset($row['age_group_raw'])) {
                    continue;
                }
                $identified[$keys[$index]] = $index + 1;
                $identified['grouped-table'] = 1;
                // Earlier “Division” reports retained the age. “Age Group” overwrote it
                // with all the digits of the group cell, including the printed rank.
                $row['athlete_age'] ??= 0; // The old parser cast an empty Age cell to zero.
                $identified[self::group_identity($row)] = $index + 1;
                $row['athlete_age'] = (int) preg_replace('/\D/', '', $row['age_group_raw']);
                $identified[self::group_identity($row)] = $index + 1;
            }
        }
        $digest = ResultFields::batch_digest($keys);
        if (!$replace && $format === 'html' && $repeated_headers) {
            // Older imports counted repeated headings as bibless finishers. Compare both
            // digests under the event lock, but only write the corrected one.
            $legacy = $keys;
            foreach ($repeated_headers as $header) {
                $legacy[] = ResultFields::csv_fingerprint(self::html_identity($header), ['html']);
            }
            $identified['batch:' . ResultFields::batch_digest($legacy)] = 1;
            unset($legacy);
        }
        foreach ($keys as $i => $key) {
            $results[$i]['_upload'] = ['format' => $format, 'row' => $key, 'batch' => $digest];
        }
        $batch = $this->write_batch($event_id, $results, $replace, true, $digest, $identified, $format === 'hytek', $director);
        if (!$batch->is_success()) {
            return new \WP_Error('results_storage_failed', $batch->errors[0]['message']);
        }
        $this->notify_import($batch, true);
        return $event_id;
    }

    /**
     * @param array<int,mixed> $results
     * @param array<string,int> $identified
     */
    private function write_batch(
        int $event_id, array $results, bool $replace, bool $parsed, ?string $digest = null, array $identified = [],
        bool $hytek = false, ?int $director = null, bool $new = false, ?ImportLocks $locks = null
    ): StorageResult {
        $batch = new StorageResult();
        $batch->event_id = $event_id;
        $batch->total_records = count($results);
        if ($event_id < 1 || !$results) {
            $batch->add_error(-1, __('An event and at least one result are required.', 'pausatf-results'));
            return $batch;
        }

        // Finish WordPress lookups and filters before taking any database locks.
        try {
            $matches = $hytek ? null : new ImportAthleteMatches($results, !$parsed);
        } catch (\Throwable $error) {
            $batch->add_error(-1, __('Could not check athlete profiles. Retry the import.', 'pausatf-results'));
            return $batch;
        }
        foreach ($results as $index => $result) {
            if (!is_array($result) || !is_string($result['athlete_name'] ?? null)
                || sanitize_text_field($result['athlete_name']) === '') {
                $batch->failed_records++;
                $batch->add_error((int) $index, __('Missing athlete name.', 'pausatf-results'));
                return $batch;
            }
            if (isset($result['road_list']) && !$new) {
                $list = $result['road_list'];
                if (($replace && $list !== 'combined') || (!$replace && $digest === null)) {
                    $batch->add_error((int) $index, self::road_error());
                    return $batch;
                }
                if (!$replace) {
                    $identified['road-count'] = $batch->total_records;
                    $identified['road-list:' . $list] = 1;
                    $identified['road-event:' . $result['road_event']] = 1;
                    $identified['road-place:' . $result['place']] = $result['time_seconds'];
                    $identified['road-bib:' . (int) $result['bib']] = 1;
                }
            }
            $row = $parsed ? $this->parsed_row($event_id, $result) : $this->canonical_row($event_id, $result);
            if ($row['raw_data'] === false || strlen($row['raw_data']) > 65535) {
                $batch->failed_records++;
                $batch->add_error((int) $index, __('Could not preserve the source row.', 'pausatf-results'));
                return $batch;
            }
            $row['athlete_id'] = $matches?->match((int) $index, $result, !$parsed);
            $results[$index] = $row;
        }

        return $this->commit_batch($batch, $results, $replace, $digest, $identified, $new, $director, $matches, $locks);
    }

    /**
     * A publication failure can leave a complete draft. Never publish edits,
     * an incomplete batch or another provider's rows on an automatic retry.
     * @internal
     * @param list<array<string,mixed>> $results
     */
    public function provider_draft_size(int $event_id, array $results): ?int {
        global $wpdb;
        $matched = 0;
        try {
            $this->transaction($event_id, function ($db) use ($wpdb, $event_id, $results, &$matched): void {
                ResultCorrections::check_replacement($db, $event_id);
                foreach ($this->event_rows($db, $event_id, true) as $row) {
                    if (!isset($results[$matched])) {
                        throw new \RuntimeException();
                    }
                    $fields = $this->provider_row($event_id, $results[$matched]) + ['athlete_id' => null];
                    foreach ($fields as $key => $expected) {
                        if ($key === 'raw_data') {
                            $saved = json_decode((string) ($row[$key] ?? ''), true, 64, JSON_THROW_ON_ERROR);
                            $source = json_decode($expected, true, 64, JSON_THROW_ON_ERROR);
                            if (!is_array($saved) || !is_array($source)
                                || ResultFields::ordered_fields($saved) !== ResultFields::ordered_fields($source)) {
                                throw new \RuntimeException();
                            }
                            continue;
                        }
                        if (!array_key_exists($key, $row) || ($row[$key] === null) !== ($expected === null)
                            || (string) $row[$key] !== (string) $expected) {
                            throw new \RuntimeException();
                        }
                    }
                    ++$matched;
                }
                $count = $db->execute_query(
                    "SELECT meta_value FROM `{$wpdb->postmeta}` WHERE post_id = ? AND meta_key = ? FOR UPDATE",
                    [$event_id, '_pausatf_result_count']
                );
                if (!is_object($count)) {
                    throw new \RuntimeException();
                }
                $meta = $count->fetch_all(MYSQLI_ASSOC);
                if (($matched && count($meta) !== 1) || ($meta && (string) $matched !== (string) $meta[0]['meta_value'])) {
                    throw new \RuntimeException();
                }
            }, draft: true);
        } catch (\Throwable) {
            return null;
        }
        return $matched;
    }

    /**
     * Only the provider's original JSON belongs in raw_data. The source
     * participant ID never identifies a WordPress athlete post.
     *
     * @internal
     * @param list<array<string,mixed>> $results
     */
    public function store_provider_rows(int $event_id, array $results, string $digest): StorageResult {
        $batch = new StorageResult();
        $batch->event_id = $event_id;
        $batch->total_records = count($results);
        return $this->commit_batch($batch, $this->provider_rows($event_id, $results), false, $digest, new: true);
    }

    /**
     * ProviderRace validates the feed and resolves listed sex before taking the
     * lock. Expand only the current chunk into SQL columns, including on retries.
     * @param list<array<string,mixed>> $results
     * @return \Generator<int,array<string,mixed>>
     */
    private function provider_rows(int $event_id, array $results): \Generator {
        foreach ($results as $result) {
            yield $this->provider_row($event_id, $result);
        }
    }

    /**
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function provider_row(int $event_id, array $result): array {
        $sex = array_intersect_key($result, ['sex' => true, 'sex_listed' => true]);
        $row = $this->parsed_row($event_id, $result, $sex, $result['raw_data']);
        if (isset($result['_local_athlete'])) {
            $row['athlete_id'] = $result['_local_athlete'];
        }
        return $row;
    }

    /**
     * Detect a reassigned result or missing race link before creating any
     * drafts. Legacy IDs live only in JSON and can belong to another athlete
     * in another race. Scan candidate rows once per sync in bounded pages.
     * @internal
     * @param array<int,int> $races Incoming result ID to race ID.
     */
    public function compatible_athlinks_history(int $local, int $profile, array $races): bool {
        global $wpdb;
        $cursor = 0;
        $seen = [];
        try {
            /** @var \mysqli $db */
            $db = $wpdb->dbh;
            do {
                // Page results before joining. Duplicate metadata for the last
                // result must stay together when the cursor moves to the next ID.
                $query = $db->execute_query(
                    "SELECT r.id, r.athlete_id, r.raw_data, m.meta_value
                     FROM (
                         SELECT id, event_id, athlete_id, raw_data FROM `{$this->results_table}`
                         WHERE id > ? AND raw_data LIKE ? ORDER BY id LIMIT 256
                     ) r
                     LEFT JOIN `{$wpdb->postmeta}` m ON r.athlete_id = ? AND m.post_id = r.event_id
                         AND m.meta_key = '_pausatf_athlinks_race_id'
                     ORDER BY r.id",
                    [$cursor, '%"athlinks_result_id"%', $local]
                );
                if (!is_object($query)) {
                    return false;
                }
                $page = $query->fetch_all(MYSQLI_ASSOC);
                foreach ($page as $row) {
                    $cursor = (int) $row['id'];
                    $saved = json_decode((string) $row['raw_data'], true, 64);
                    if (!is_array($saved) || !array_key_exists('athlinks_result_id', $saved)
                        || ($saved['source'] ?? 'athlinks') !== 'athlinks') {
                        continue;
                    }
                    $owner = (int) $row['athlete_id'];
                    $candidate = $saved['athlinks_result_id'];
                    if ($owner !== $local && ((!is_int($candidate) && !is_string($candidate)) || !isset($races[$candidate]))) {
                        continue;
                    }
                    $id = self::athlinks_id($saved);
                    if ($owner !== $local || isset($seen[$id]) || (isset($saved['athlinks_athlete_id']) && $saved['athlinks_athlete_id'] !== $profile)
                        || (isset($races[$id]) && ((string) $races[$id] !== $row['meta_value']
                            || (string) ($saved['athlinks_race_id'] ?? '') !== $row['meta_value']))) {
                        return false;
                    }
                    $seen[$id] = true;
                }
            } while (count($page) >= 256);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param array<string,mixed> $saved */
    private static function athlinks_id(array $saved): int {
        $id = $saved['athlinks_result_id'];
        if ((!is_string($id) && !is_int($id)) || (int) $id <= 0 || (string) (int) $id !== (string) $id
            || ($saved['source'] ?? '') !== 'athlinks') {
            throw new \RuntimeException();
        }
        return (int) $id;
    }

    /**
     * @param \mysqli $db
     * @param array<string,string> $event
     */
    private function check_athlinks_event(object $db, int $id, string $race, array $event): void {
        global $wpdb;
        $query = $db->execute_query(
            "SELECT m.meta_key, m.meta_value FROM `{$this->events_table}` p JOIN `{$wpdb->postmeta}` m ON p.ID = m.post_id
             WHERE p.ID = ? AND p.post_status = 'publish' AND m.meta_key IN (?, ?, ?, ?, ?, ?, ?) FOR UPDATE",
            [$id, '_pausatf_athlinks_race_id', '_pausatf_import_source', '_pausatf_provider_pending',
                EventDate::START_META, EventDate::LEGACY_META, EventDate::TIMEZONE_META, '_pausatf_event_distance']
        );
        if (!is_object($query)) {
            throw new \RuntimeException();
        }
        $meta = [];
        foreach ($query->fetch_all(MYSQLI_ASSOC) as $row) {
            if (array_key_exists($row['meta_key'], $meta)) {
                throw new \RuntimeException();
            }
            $meta[$row['meta_key']] = $row['meta_value'];
        }
        $day = EventDate::from_meta($meta[EventDate::START_META] ?? '', $meta[EventDate::LEGACY_META] ?? '',
            $meta[EventDate::TIMEZONE_META] ?? '');
        $distance = $meta['_pausatf_event_distance'] ?? '';
        if (($meta['_pausatf_athlinks_race_id'] ?? '') !== $race || ($meta['_pausatf_import_source'] ?? '') !== 'athlinks'
            || array_key_exists('_pausatf_provider_pending', $meta)
            || ($event['date'] !== '' && $event['date'] !== $day)
            || ($distance !== '' && $event['distance'] !== '' && $distance !== $event['distance'])) {
            throw new \RuntimeException();
        }
    }

    /**
     * Add only new performances to a published Athlinks event. Compare exact
     * decoded identifiers within the locked event, including legacy JSON.
     * @internal
     * @param array<string,string> $event
     * @param list<array<string,mixed>> $results
     */
    public function append_athlinks(int $event_id, string $race_id, array $event, array $results): ?int {
        $added = 0;
        $changes = $incoming = [];
        try {
            foreach ($results as $result) {
                $raw = json_decode($result['raw_data'], true, 64, JSON_THROW_ON_ERROR);
                $id = $raw['athlinks_result_id'];
                $incoming[$id] = ['source' => $raw, 'row' => $this->provider_row($event_id, $result)];
            }
            $this->transaction($event_id, function ($db) use ($event_id, $race_id, $event, $incoming, &$added, &$changes): void {
                if (!ImportLocks::available($db, $event_id)) {
                    throw new \RuntimeException();
                }
                $this->check_athlinks_event($db, $event_id, $race_id, $event);
                $seen = [];
                foreach ($this->event_rows($db, $event_id, true) as $row) {
                    $saved = json_decode((string) $row['raw_data'], true, 64, JSON_THROW_ON_ERROR);
                    if (!is_array($saved) || !array_key_exists('athlinks_result_id', $saved)
                        || ($saved['source'] ?? 'athlinks') !== 'athlinks') {
                        continue;
                    }
                    $id = self::athlinks_id($saved);
                    if (isset($seen[$id]) || (string) ($saved['athlinks_race_id'] ?? '') !== $race_id) {
                        throw new \RuntimeException();
                    }
                    $seen[$id] = true;
                    if (!isset($incoming[$id])) {
                        continue;
                    }
                    $item = $incoming[$id];
                    // JSON IDs may switch between strings and integers. Compare
                    // canonical IDs without altering either archived payload.
                    if (array_key_exists('result', $saved)) {
                        foreach (['resultId' => $id, 'raceId' => $race_id] as $key => $expected) {
                            if ((string) ($saved['result'][$key] ?? '') !== (string) $expected) {
                                throw new \RuntimeException();
                            }
                            unset($saved['result'][$key], $item['source']['result'][$key]);
                        }
                    }
                    if ((int) $row['athlete_id'] !== $item['row']['athlete_id']
                        || (isset($saved['athlinks_athlete_id']) && $saved['athlinks_athlete_id'] !== $item['source']['athlinks_athlete_id'])
                        || (isset($saved['result']) && ResultFields::ordered_fields($saved['result'])
                            !== ResultFields::ordered_fields($item['source']['result']))) {
                        throw new \RuntimeException();
                    }
                    unset($incoming[$id]);
                }
                foreach (array_chunk(array_column($incoming, 'row'), 100) as $chunk) {
                    $added += $this->insert_chunk($db, $chunk);
                }
                $changes = $this->write_count($db, $event_id);
            });
        } catch (\Throwable) {
            return null;
        }
        $this->notify_count($event_id, $changes);
        return $added;
    }

    /**
     * @internal CSVImporter validates all records before creating an event.
     * @param array<string,int> $identified Source row numbers by fingerprint.
     */
    public function store_csv(
        int $event_id, \SplTempFileObject $rows, int $count, array $identified, string $digest, bool $replace, bool $new,
        ?int $director = null
    ): StorageResult {
        $batch = new StorageResult();
        $batch->event_id = $event_id;
        $batch->total_records = $count;
        return $this->commit_batch($batch, $this->csv_rows($rows, $event_id, $digest), $replace, $digest, $identified, $new, $director);
    }

    /** @return \Generator<int,array<string,mixed>> */
    private function csv_rows(\SplTempFileObject $rows, int $event_id, string $digest): \Generator {
        $rows->rewind();
        while (!$rows->eof()) {
            $line = $rows->fgets();
            if ($line === '') {
                break;
            }
            [$number, $result, $sex] = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
            $result['_csv']['batch'] = $digest;
            yield $number => $this->parsed_row($event_id, $result, array_intersect_key($sex, ['sex' => true, 'sex_listed' => true]));
        }
    }

    /** @internal A publication retry must not reinsert or publish a different batch. */
    public function csv_draft_size(int $event_id, string $digest): ?int {
        $matched = 0;
        try {
            $this->transaction($event_id, function ($db) use ($event_id, $digest, &$matched): void {
                ResultCorrections::check_replacement($db, $event_id);
                foreach ($this->event_rows($db, $event_id) as $row) {
                    $raw = json_decode((string) $row['raw_data'], true);
                    if (($raw['_csv']['batch'] ?? null) !== $digest) {
                        throw new \RuntimeException();
                    }
                    ++$matched;
                }
            });
        } catch (\Throwable) {
            return null;
        }
        return $matched;
    }

    /**
     * Ignore presentation differences in hometowns and the printed group. Parsed group fields remain part of the key.
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function html_identity(array $row): array {
        unset($row['city_raw'], $row['state_raw'], $row['age_group_raw']);
        return $row;
    }

    /** @param array<string,mixed> $row */
    private static function word_identity(array $row): string {
        return 'word:' . ResultFields::csv_fingerprint([
            'place' => $row['place'] ?? null,
            'bib' => $row['bib'] ?? null,
            'time' => $row['time_display'] ?? null,
        ]);
    }

    /** @param array<string,mixed> $row */
    private static function group_identity(array $row): string {
        return 'group:' . ResultFields::csv_fingerprint(array_intersect_key($row, array_flip([
            'place', 'athlete_name', 'athlete_age', 'bib', 'time_display', 'pace',
        ])));
    }

    /** @param array<string,mixed> $row */
    private static function legacy_fingerprint(array $row): string {
        if (isset($row['event_code'], $row['athlete_id'])) {
            // Compare original D3 cells. Older parsers derived different seconds for the same display.
            $row = array_intersect_key($row, array_flip([
                'athlete_id', 'event_code', 'time_display', 'place', 'heat', 'lane', 'points',
            ]));
        } else {
            $row = self::html_identity($row);
        }
        return ResultFields::csv_fingerprint($row);
    }

    /**
     * @param \mysqli $db
     * @param array<string,int> $identified
     */
    private function check_upload_append(
        object $db, int $event_id, ?string $digest, array $identified, bool $new, ?ImportAthleteMatches $matches
    ): void {
        $check_links = $matches?->needs_append_check() ?? false;
        $separate = isset($identified['road-list:M']) || isset($identified['road-list:F']);
        $road = $separate || isset($identified['road-list:combined']);
        $existing = 0;
        foreach ($this->event_rows($db, $event_id, $check_links || $road) as $row) {
            if ($check_links) {
                $matches?->existing_result($row);
            }
            $raw = json_decode((string) $row['raw_data'], true);
            if ($new) {
                throw new RepeatedUploadResult();
            }
            $source = $raw['_csv'] ?? $raw['_upload'] ?? null;
            $key = $source['row'] ?? null;
            if (is_string($raw['source_line'] ?? null) && is_string($raw['sex'] ?? null)
                && isset($identified[ResultFields::printout_key($raw['source_line'], $raw['sex'])])) {
                throw new RepeatedUploadResult();
            }
            if (isset($identified['word-tags']) && is_array($raw)
                && ($source === null || ($source['format'] ?? '') === 'html')
                && isset($identified[self::word_identity($raw)])) {
                throw new AmbiguousWordUpload();
            }
            if (isset($identified['grouped-table']) && is_array($raw) && !isset($raw['age_group_raw'])
                && ($source === null || ($source['format'] ?? '') === 'html')
                && isset($identified[self::group_identity($raw)])) {
                throw new RepeatedUploadResult();
            }
            if ($road) {
                self::match_road_row($identified, $row, $raw);
                ++$existing;
            }
            if (isset($raw['bib'], $raw['place']) && is_scalar($raw['bib']) && is_scalar($raw['place'])
                && isset($identified[ResultFields::pre_identity($raw)])) {
                throw new RepeatedUploadResult();
            }
            if ($source === null && is_array($raw) && (($raw['bib'] ?? '') !== '' || isset($raw['event_code'], $raw['athlete_id']))) {
                unset($raw['strava_activity_id']);
                if (isset($identified[self::legacy_fingerprint($raw)])) {
                    throw new RepeatedUploadResult();
                }
                $legacy = array_filter($raw, static fn($value) => $value !== '' && $value !== null);
                foreach (['athlete_age', 'place', 'division_place'] as $field) {
                    if (($legacy[$field] ?? null) === 0) {
                        unset($legacy[$field]);
                    }
                }
                if (self::matches_legacy_row($identified, $legacy)) {
                    throw new RepeatedUploadResult();
                }
                // The legacy parser cast both a blank Points cell and an explicit zero to 0.
                if (($legacy['points'] ?? null) === 0) {
                    unset($legacy['points']);
                    if (self::matches_legacy_row($identified, $legacy)) {
                        throw new RepeatedUploadResult();
                    }
                }
            }
            $batch = $source['batch'] ?? null;
            if ($batch === $digest || (is_string($batch) && isset($identified['batch:' . $batch]))
                || (is_string($key) && isset($identified[$key]))) {
                throw new RepeatedUploadResult();
            }
        }
        if ($separate) {
            $last = 0;
            for ($place = 1; $place <= $existing + $identified['road-count']; ++$place) {
                $seconds = $identified['road-place:' . $place] ?? null;
                if (!$existing || $seconds === null || $seconds < $last) {
                    throw new IncompatibleRoadList();
                }
                $last = $seconds;
            }
        }
    }

    private static function road_error(): string {
        return __('A separate list cannot replace event results. Append the matching list with the same title and date, or use a combined report.', 'pausatf-results');
    }

    /**
     * Only join complementary lists from the same report. Recheck corrected
     * places, bibs, categories and times while the event is locked.
     * @param array<string,int> $identified
     * @param array<string,mixed> $row
     */
    private static function match_road_row(array &$identified, array $row, mixed $raw): void {
        $other = isset($identified['road-list:M']) ? 'F' : 'M';
        if (isset($identified['road-list:combined']) || ($raw['road_list'] ?? null) !== $other
            || empty($raw['road_event']) || !isset($identified['road-event:' . $raw['road_event']])
            || ($row['sex'] ?? null) !== $other || (int) $row['place'] !== $raw['place']
            || (string) $row['bib'] !== $raw['bib'] || (int) $row['time_seconds'] !== $raw['time_seconds']
            || isset($identified['road-place:' . $row['place']]) || isset($identified['road-bib:' . (int) $row['bib']])) {
            throw new IncompatibleRoadList();
        }
        $identified['road-place:' . $row['place']] = (int) $row['time_seconds'];
        $identified['road-bib:' . (int) $row['bib']] = 1;
    }

    /**
     * @param array<string,int> $identified
     * @param array<string,mixed> $legacy
     */
    private static function matches_legacy_row(array $identified, array $legacy): bool {
        $key = ResultFields::csv_fingerprint($legacy);
        return isset($identified[$key]) || isset($identified['legacy:' . $key]);
    }

    /**
     * Read bounded pages under the same lock as the append. A corrected row
     * still carries its original source fingerprint.
     *
     * @param \mysqli $db
     * @return \Generator<int,array<string,mixed>>
     */
    private function event_rows(object $db, int $event_id, bool $all = false): \Generator {
        $columns = $all ? '*' : 'id, raw_data';
        $cursor = 0;
        do {
            $query = $db->execute_query(
                "SELECT {$columns} FROM `{$this->results_table}`
                 WHERE event_id = ? AND id > ? ORDER BY id LIMIT 256 FOR UPDATE", [$event_id, $cursor]
            );
            if (!is_object($query)) {
                throw new \RuntimeException();
            }
            $page = $query->fetch_all(MYSQLI_ASSOC);
            foreach ($page as $row) {
                $cursor = (int) $row['id'];
                yield $row;
            }
        } while (count($page) === 256);
    }

    /**
     * The event lock prevents a delayed count update from overwriting a later
     * import. Invalidate the WordPress cache only after COMMIT.
     *
     * @param \mysqli $db
     * @return list<array{added:bool,id:int,total:int}>
     */
    private function write_count(object $db, int $event_id): array {
        global $wpdb;
        $query = $db->execute_query(
            "SELECT COUNT(*) AS total FROM `{$this->results_table}` WHERE event_id = ?", [$event_id]
        );
        $total = is_object($query) ? ($query->fetch_assoc()['total'] ?? null) : null;
        if ($total === null) {
            throw new \RuntimeException();
        }
        $key = '_pausatf_result_count';
        $existing = $db->execute_query(
            "SELECT meta_id, meta_value FROM `{$wpdb->postmeta}` WHERE post_id = ? AND meta_key = ? FOR UPDATE", [$event_id, $key]
        );
        if (!is_object($existing)) {
            throw new \RuntimeException();
        }
        $meta = $existing->fetch_all(MYSQLI_ASSOC);
        $sql = $meta
            ? "UPDATE `{$wpdb->postmeta}` SET meta_value = ? WHERE post_id = ? AND meta_key = ?"
            : "INSERT INTO `{$wpdb->postmeta}` (meta_value, post_id, meta_key) VALUES (?, ?, ?)";
        if (!$db->execute_query($sql, [$total, $event_id, $key]) || $db->warning_count > 0) {
            throw new \RuntimeException();
        }
        if (!$meta) {
            return [['added' => true, 'id' => (int) $db->insert_id, 'total' => (int) $total]];
        }
        $changes = [];
        foreach ($meta as $row) {
            if ((string) $row['meta_value'] !== (string) $total) {
                $changes[] = ['added' => false, 'id' => (int) $row['meta_id'], 'total' => (int) $total];
            }
        }
        return $changes;
    }

    /**
     * @param iterable<int,array<string,mixed>> $results
     * @param array<string,int> $identified
     */
    private function commit_batch(
        StorageResult $batch, iterable $results, bool $replace, ?string $digest = null, array $identified = [],
        bool $new = false, ?int $director = null, ?ImportAthleteMatches $matches = null, ?ImportLocks $locks = null
    ): StorageResult {
        $event_id = $batch->event_id;
        $index = -1;
        $changes = [];
        try {
            $this->transaction($event_id, function ($connection) use (
                $event_id, $replace, $batch, $results, $digest, $identified, $new, &$index, &$changes, $matches, $locks
            ): void {
                // A results-only upload must not interleave with the interval
                // between another writer committing rows and saving the source.
                if (!($locks?->owned() ?? ImportLocks::available($connection, $event_id))) {
                    throw new \RuntimeException();
                }
                $matches?->confirm($connection);
                if ($replace) {
                    $batch->deleted_records = $this->remove_rows($connection, $event_id);
                } elseif ($new || $digest !== null) {
                    $this->check_upload_append($connection, $event_id, $digest, $identified, $new, $matches);
                } elseif ($matches?->needs_append_check()) {
                    foreach ($this->event_rows($connection, $event_id, true) as $prior) {
                        $matches->existing_result($prior);
                    }
                }

                $written = 0;
                $chunk = [];
                $bytes = 0;
                foreach ($results as $index => $row) {
                    if ($matches?->conflicts((int) $index)) {
                        $row['athlete_id'] = null;
                    }
                    $chunk[] = $row;
                    $bytes += strlen($row['raw_data']);
                    // Existing API consumers expect individual insert IDs. File uploads
                    // returns counts only, so amortize network round trips there.
                    if ($digest === null || count($chunk) >= 100 || $bytes >= 384 * 1024) {
                        $written += $this->insert_chunk($connection, $chunk);
                        if ($digest === null) {
                            $batch->result_ids[] = $connection->insert_id;
                        }
                        $chunk = [];
                        $bytes = 0;
                    }
                }
                if ($chunk) {
                    $written += $this->insert_chunk($connection, $chunk);
                }
                $index = -1;
                if (!$batch->total_records || $written !== $batch->total_records) {
                    throw new \RuntimeException();
                }
                $changes = $this->write_count($connection, $event_id);
            }, $director, $new || isset($identified['road-list:M']) || isset($identified['road-list:F']));
            $batch->inserted_records = $batch->total_records;
        } catch (\Throwable $error) {
            $this->record_write_failure($batch, $error, $index);
            return $batch;
        }

        $this->notify_count($event_id, $changes);
        return $batch;
    }

    /** @param list<array{added:bool,id:int,total:int}> $changes */
    private function notify_count(int $event_id, array $changes): void {
        // Replacements can change the divisions without changing the total.
        EventSummaryCache::invalidate($event_id);
        wp_cache_delete($event_id, 'post_meta');
        // Keep WordPress post-write listeners outside the transaction. A listener
        // can read the committed rows or run its own database queries.
        foreach ($changes as $change) {
            $meta_id = $change['id'];
            if ($change['added']) {
                do_action('added_post_meta', $meta_id, $event_id, '_pausatf_result_count', $change['total']);
            } else {
                do_action('updated_post_meta', $meta_id, $event_id, '_pausatf_result_count', $change['total']);
                do_action('updated_postmeta', $meta_id, $event_id, '_pausatf_result_count', $change['total']);
            }
        }
    }

    private function record_write_failure(StorageResult $batch, \Throwable $error, int $index): void {
        $batch->deleted_records = 0;
        $batch->result_ids = [];
        $batch->failed_records = (int) ($index >= 0);
        $batch->add_error($index, match (true) {
            $error instanceof AthleteDirectoryChanged => __('Athlete profiles changed. Retry the import.', 'pausatf-results'),
            $error instanceof ActiveResultCorrection => __('Review active corrections before replacing results.', 'pausatf-results'),
            $error instanceof IncompatibleRoadList => self::road_error(),
            $error instanceof AmbiguousWordUpload => __('A Word result may have already been imported. Compare the source with the saved event before appending.', 'pausatf-results'),
            $error instanceof RepeatedUploadResult => __('This file or an identified result has already been imported. Review the event before retrying.', 'pausatf-results'),
            default => __('Could not confirm the results were saved. Check the event before retrying.', 'pausatf-results'),
        });
    }

    /**
     * @param \mysqli $db
     * @param non-empty-list<array<string,mixed>> $chunk
     */
    private function insert_chunk(object $db, array $chunk): int {
        // Only the fixed column sets from parsed_row() and canonical_row() reach SQL.
        $keys = array_keys($chunk[0]);
        $columns = implode('`, `', $keys);
        $values = '(' . implode(', ', array_fill(0, count($keys), '?')) . ')';
        $sql = "INSERT INTO `{$this->results_table}` (`{$columns}`) VALUES " . implode(', ', array_fill(0, count($chunk), $values));
        $params = [];
        foreach ($chunk as $row) {
            if (array_keys($row) !== $keys) {
                throw new \RuntimeException();
            }
            array_push($params, ...array_values($row));
        }
        if (!$db->execute_query($sql, $params) || $db->warning_count > 0 || $db->affected_rows !== count($chunk)) {
            throw new \RuntimeException();
        }
        return count($chunk);
    }

    /**
     * Preserve the HTML and CSV parsers' original values, including nulls and long race times.
     *
     * @param array<string, mixed> $result
     * @param array<string,?string>|null $sex Listed columns prepared before the transaction.
     * @return array<string, mixed>
     */
    private function parsed_row(int $event_id, array $result, ?array $sex = null, ?string $raw = null): array {
        $data = ['event_id' => $event_id];
        foreach (['athlete_name', 'athlete_age', 'place', 'division', 'division_place', 'time_seconds',
            'time_display', 'points', 'payout', 'club', 'bib', 'pace'] as $field) {
            $data[$field] = $result[$field] ?? null;
        }
        $data['raw_data'] = $raw ?? json_encode($result);
        return $data + ($sex ?? ListedSex::columns($result['sex'] ?? null));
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

    /** @param array<string,mixed> $metadata */
    public static function find_by_uid(ParsedResults $parsed, array $metadata): ?int {
        // Retain the nullable public lookup. Writers must distinguish errors from absence.
        $id = self::match_uids($parsed, $metadata);
        return is_int($id) ? $id : null;
    }

    /** @param array<string,mixed> $metadata */
    private static function match_uids(ParsedResults $parsed, array $metadata): int|\WP_Error|null {
        if (isset($metadata['event_uid'])) {
            return self::event_for_uid((string) $metadata['event_uid']);
        }
        [$current, $previous] = self::fallback_uids($parsed, $metadata);
        if ($current === '') {
            return null;
        }
        // Both generations use the same meta key. Look for either in one scan.
        global $wpdb;
        return self::one_event($wpdb->prepare(
            "SELECT DISTINCT CASE WHEN HEX(m.meta_value) IN (HEX(%s), HEX(%s)) THEN p.ID ELSE 0 END
             FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
             WHERE p.post_type = 'pausatf_event' AND m.meta_key = '_pausatf_event_uid'
               AND m.meta_value IN (%s, %s) LIMIT 2",
            $current, $previous, $current, $previous
        ));
    }

    public static function event_for_uid(string $uid): int|\WP_Error|null {
        $match = self::match_meta('_pausatf_event_uid', $uid);
        return is_int($match) ? self::check_event($match, $uid) : $match;
    }

    /** Preserve publication decisions and incomplete recovery markers on reimport. */
    public static function replacement_status(int $id, string $uid = ''): string|\WP_Error {
        $checked = self::check_event($id, $uid);
        if (is_wp_error($checked)) {
            return $checked;
        }
        wp_cache_delete($id, 'posts');
        $status = get_post_status($id);
        $pending = get_post_meta($id, '_pausatf_pending_result_update', true);
        if (!$status || in_array($status, ['trash', 'auto-draft', 'inherit'], true)
            || ($pending !== '' && ($pending['requested_status'] ?? null) !== $status)) {
            return new \WP_Error('invalid_event', __('Check the event status and any pending publication before replacing results.', 'pausatf-results'));
        }
        return $status;
    }

    private static function lookup_failed(): \WP_Error {
        return new \WP_Error('event_lookup_failed', __('Could not check for existing events.', 'pausatf-results'));
    }

    private static function check_event(int $id, string $uid = '', string $url = ''): int|\WP_Error {
        global $wpdb;
        wp_cache_delete($id, 'post_meta');
        if (update_meta_cache('post', [$id]) === false || !empty($wpdb->last_error)) {
            return self::lookup_failed();
        }
        foreach (['_pausatf_event_uid' => $uid, '_pausatf_source_url' => $url] as $field => $expected) {
            $stored = get_post_meta($id, $field, false);
            if (!is_array($stored)) {
                return self::lookup_failed();
            }
            // Even a blank first value matters. WordPress reads the first and
            // updates every row for this key when no previous value is given.
            foreach ($stored as $value) {
                if (!is_string($value) || $value !== $stored[0]
                    || ($expected !== '' && $value !== '' && $value !== $expected)) {
                    return self::event_conflict();
                }
            }
        }
        return $id;
    }

    private static function competition_day(string $date): string {
        return EventDate::calendar_day($date) ?: $date;
    }

    private static function match_competition(string $name, string $date, bool $background): int|\WP_Error|null {
        global $wpdb;
        // Read the first date values directly. Another writer may have changed
        // the competition since WordPress populated this request's meta cache.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT r.event_id, " . EventDate::history_fields_sql() . "
             FROM (SELECT ID AS event_id FROM {$wpdb->posts}
                   WHERE post_type = 'pausatf_event' AND post_title = %s) r",
            $name
        ), 'ARRAY_A');
        if (!is_array($rows) || !empty($wpdb->last_error)) {
            return self::lookup_failed();
        }
        $day = self::competition_day($date);
        $match = null;
        foreach ($rows as $row) {
            $stored = EventDate::from_meta(
                $row['history_start'] ?? '', $row['history_legacy'] ?? '', $row['history_timezone'] ?? ''
            );
            if ($background && EventDate::calendar_day($stored) === '') {
                return self::event_conflict();
            }
            if (self::competition_day($stored) !== $day) {
                continue;
            }
            if ($match !== null) {
                return self::event_conflict();
            }
            $match = (int) $row['event_id'];
        }
        return $match;
    }

    private static function event_conflict(): \WP_Error {
        return new \WP_Error('event_review_needed', __(
            'The source may belong to another event. Check the original URL, event date and existing results before importing.',
            'pausatf-results'
        ));
    }

    private static function match_meta(string $key, string $value): int|\WP_Error|null {
        global $wpdb;
        if ($value === '') {
            return null;
        }
        // A case-insensitive database can match different paths or identifiers.
        // Keep its indexed comparison, but flag any non-identical value for review.
        return self::one_event($wpdb->prepare(
            "SELECT DISTINCT CASE WHEN HEX(m.meta_value) = HEX(%s) THEN p.ID ELSE 0 END
             FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
             WHERE p.post_type = 'pausatf_event' AND m.meta_key = %s AND m.meta_value = %s LIMIT 2",
            $value, $key, $value
        ));
    }

    private static function one_event(string $sql): int|\WP_Error|null {
        global $wpdb;
        $ids = $wpdb->get_col($sql);
        if (!is_array($ids) || !empty($wpdb->last_error)) {
            return self::lookup_failed();
        }
        if (!$ids) {
            return null;
        }
        return count($ids) === 1 && (int) $ids[0] > 0 ? (int) $ids[0] : self::event_conflict();
    }

    /**
     * Collect independent evidence before replacing a post. Neither a matching
     * upload basename nor identical HTML alone authorizes an HTML replacement.
     *
     * @param array<string,mixed> $metadata
     */
    public static function resolve_event(ParsedResults $parsed, array $metadata, ?string $html_hash = null): int|\WP_Error|null {
        $url = (string) ($metadata['source_url'] ?? '');
        $uid = (string) ($metadata['event_uid'] ?? '');
        $candidates = [];
        if ($html_hash !== null && $uid !== '') {
            $candidates[] = self::event_for_uid($uid);
        }
        if ($html_hash === null || $url !== '') {
            $candidates[] = self::match_uids($parsed, $html_hash === null ? $metadata : ['source_url' => $url]);
        }
        $source = self::match_meta('_pausatf_source_url', $url);
        if (is_wp_error($source)) {
            return $source;
        }
        $candidates[] = $source;
        if ($parsed->event_name !== '' && $parsed->event_date) {
            $candidates[] = self::match_competition($parsed->event_name, $parsed->event_date, !empty($metadata['background']));
        }
        $existing = self::unique_candidate($candidates);
        if (is_wp_error($existing)) {
            return $existing;
        }

        $file = (string) ($metadata['source_file'] ?? '');
        $conflict = self::check_copies($existing, $source, $file, $html_hash);
        if ($conflict) {
            return $conflict;
        }
        return $existing ? self::confirm_competition($existing, $parsed, $uid, $url) : null;
    }

    /** @param list<int|\WP_Error|null> $candidates */
    private static function unique_candidate(array $candidates): int|\WP_Error|null {
        $existing = null;
        foreach ($candidates as $candidate) {
            if (is_wp_error($candidate)) {
                return $candidate;
            }
            if ($existing && $candidate && $candidate !== $existing) {
                return self::event_conflict();
            }
            $existing ??= $candidate;
        }
        return $existing;
    }

    private static function check_copies(?int $existing, ?int $source, string $file, ?string $html_hash): ?\WP_Error {
        if ($html_hash !== null) {
            $pending = self::match_meta('_pausatf_pending_html_sha256', $html_hash);
            if (is_wp_error($pending)) {
                return $pending;
            }
            if ($pending && $pending !== $source) {
                return new \WP_Error('pending_upload', sprintf(
                    /* translators: %d is the WordPress event ID. */
                    __('This upload has a pending update. Check event %d and retry with its event ID.', 'pausatf-results'),
                    $pending
                ));
            }
            $copy = self::match_meta('_pausatf_import_html_sha256', $html_hash);
            if (is_wp_error($copy)) {
                return $copy;
            }
            if ($copy && $copy !== $existing) {
                return self::event_conflict();
            }
        }
        // A common upload basename cannot select a post. When another key
        // selects one, check that the file does not belong to a different race.
        if ($existing || $html_hash === null) {
            $owner = self::match_meta('_pausatf_source_file', $file);
            if (is_wp_error($owner)) {
                return $owner;
            }
            if ($owner && $owner !== $existing) {
                return self::event_conflict();
            }
        }
        return null;
    }

    private static function confirm_competition(int $existing, ParsedResults $parsed, string $uid, string $url): int|\WP_Error {
        global $wpdb;
        $checked = self::check_event($existing, $uid, $url);
        if (is_wp_error($checked)) {
            return $checked;
        }
        $date = EventDate::get($existing);
        if ($parsed->event_date && $date !== '' && self::competition_day($parsed->event_date) !== self::competition_day($date)) {
            return self::event_conflict();
        }
        if ($parsed->event_name !== '') {
            $title = $wpdb->get_var($wpdb->prepare(
                "SELECT post_title FROM {$wpdb->posts} WHERE ID = %d AND post_type = 'pausatf_event'", $existing
            ));
            if (!empty($wpdb->last_error)) {
                return self::lookup_failed();
            }
            if ($title && strcasecmp(trim(html_entity_decode($title)), trim(html_entity_decode($parsed->event_name))) !== 0) {
                return self::event_conflict();
            }
        }
        return $existing;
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

    /**
     * The lock and lookup must cover the same generations of identifiers.
     * @internal
     * @param array<string,mixed> $metadata
     * @return array{string,string}
     */
    public static function fallback_uids(ParsedResults $parsed, array $metadata): array {
        return [$parsed->fallback_event_uid($metadata), self::previous_event_uid($parsed, $metadata)];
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
        $year = EventDate::import_year($parsed->event_date);
        if ($year !== null) {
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

    /** @internal Shared with the account and profile writers during reset. */
    public static function claim_lock(): string {
        global $wpdb;
        return 'pausatf-claims-' . substr(hash('sha256', (defined('DB_NAME') ? DB_NAME : '') . ':' . $wpdb->usermeta), 0, 48);
    }

    /** @internal */
    public static function bulk_lock(): string {
        global $wpdb;
        return 'pausatf-bulk-' . substr(hash('sha256', (defined('DB_NAME') ? DB_NAME : '') . ':' . $wpdb->posts), 0, 48);
    }

    /** @internal One reset per database and WordPress site. */
    public static function reset_lock(): string {
        global $wpdb;
        return 'pausatf-reset-' . substr(hash('sha256', (defined('DB_NAME') ? DB_NAME : '') . ':' . $wpdb->prefix), 0, 48);
    }

    /** Check before creating import logs or posts, then again under the event lock. */
    public static function reset_pending(): bool {
        global $wpdb;
        try {
            /** @var \mysqli $db */
            $db = $wpdb->dbh;
            $gate = $db->execute_query('SELECT IS_FREE_LOCK(?) AS available', [self::reset_lock()]);
            return !is_object($gate) || (int) ($gate->fetch_assoc()['available'] ?? 0) !== 1;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Serialize imports, deletes and corrections for one event. The callback must
     * only use the captured handle. wpdb can reconnect and replay on autocommit.
     *
     * @internal
     * @param callable(\mysqli):void $write
     */
    public function transaction(int $event_id, callable $write, ?int $director = null, bool $draft = false): void {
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
            // The event may have changed owner or visibility while parsing the file.
            $scope = $director === null ? '' : " AND post_author = ? AND post_status IN ('draft','pending','publish')";
            if ($draft) {
                $scope .= " AND post_status = 'draft'";
            }
            $post = $connection->execute_query(
                "SELECT ID FROM `{$this->events_table}` WHERE ID = ? AND post_type = 'pausatf_event'
                 AND post_status NOT IN ('trash', 'auto-draft'){$scope} FOR UPDATE",
                $director === null ? [$event_id] : [$event_id, $director]
            );
            if (!is_object($post) || !$post->fetch_assoc()) {
                throw new \RuntimeException();
            }
            // Check after taking the event lock. A reset must first obtain every
            // event lock and keeps its named lock through WordPress post cleanup.
            if ($wpdb->dbh !== $connection || self::reset_pending()) {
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
        $changes = [];
        try {
            $this->transaction($event_id, function ($connection) use ($event_id, &$deleted, &$changes): void {
                if (!ImportLocks::available($connection, $event_id)) {
                    throw new \RuntimeException();
                }
                $deleted = $this->remove_rows($connection, $event_id);
                $changes = $this->write_count($connection, $event_id);
            });
        } catch (\Throwable) {
            return 0;
        }

        $this->notify_count($event_id, $changes);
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
        if (self::reset_pending()) {
            return 0;
        }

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

        $history = $this->read_import_rows($wpdb->prepare(
            "SELECT * FROM {$this->imports_table}
             ORDER BY created_at DESC, id DESC
             LIMIT %d OFFSET %d",
            $limit,
            $offset
        ));
        return is_array($history) ? $history : [];
    }

    /**
     * Show the latest entry per URL within one status. The repair-era schema has
     * no event_id or parser. Keep the indexed equality as well as exact path case.
     *
     * @return array{rows: list<array<string,mixed>>, older: int, newer: int}|\WP_Error
     */
    public function review_sources(string $status, int $cursor = 0, bool $newer = false): array|\WP_Error {
        global $wpdb;
        $direction = $newer ? 'ASC' : 'DESC';
        $boundary = $cursor > 0 ? $wpdb->prepare($newer ? 'AND i.id > %d' : 'AND i.id < %d', $cursor) : '';
        $rows = $this->read_import_rows($wpdb->prepare(
            "SELECT i.id, i.source_url, i.created_at, i.records_imported
             FROM {$this->imports_table} i
             WHERE i.status = %s AND i.source_url <> '' {$boundary}
               AND NOT EXISTS (
                   SELECT 1 FROM {$this->imports_table} later
                   WHERE later.source_url = i.source_url AND later.status = i.status AND later.id > i.id
                     AND HEX(later.source_url) = HEX(i.source_url)
               )
             ORDER BY i.id {$direction} LIMIT 21",
            $status
        ));
        if ($rows instanceof \WP_Error) {
            return $rows;
        }
        $more = count($rows) > 20;
        $rows = array_slice($rows, 0, 20);
        if ($newer) {
            $rows = array_reverse($rows);
        }
        return [
            'rows' => $rows,
            'older' => $rows && ($newer ? $cursor : $more) ? (int) end($rows)['id'] : 0,
            'newer' => $rows && ($newer ? $more : $cursor) ? (int) $rows[0]['id'] : 0,
        ];
    }

    /** @return array<string, mixed>|null|\WP_Error */
    public function review_import(int $id): array|null|\WP_Error {
        global $wpdb;
        $rows = $this->read_import_rows($wpdb->prepare(
            "SELECT id, source_url, status, records_imported FROM {$this->imports_table}
             WHERE id = %d AND status IN ('completed', 'failed', 'pending')", $id
        ));
        return $rows instanceof \WP_Error ? $rows : ($rows[0] ?? null);
    }

    /** @return ($objects is true ? list<\stdClass>|\WP_Error : list<array<string, mixed>>|\WP_Error) */
    private function read_import_rows(string $sql, bool $objects = false): array|\WP_Error {
        global $wpdb;
        $rows = $wpdb->get_results($sql, $objects ? OBJECT : ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') {
            return new \WP_Error('review_failed', __('Could not read the stored data. Try again.', 'pausatf-results'));
        }
        return $rows;
    }

    // Select only the fields being checked. In particular, avoid loading raw_data
    // and correction history for every athlete in a large event.
    private const REVIEW_FIELDS = [
        'athlete_name', 'bib', 'athlete_age', 'division', 'place', 'division_place',
        'time_display', 'time_seconds', 'pace', 'club', 'points', 'payout',
    ];

    /**
     * Count unmatched performances in both directions, preserving repeated ties.
     * A URL must identify one visible event. Neither name nor date is an identifier.
     *
     * @return array{live_only: int, source_only: int}|null|\WP_Error
     */
    public function compare_source(string $url, ParsedResults $source): array|null|\WP_Error {
        global $wpdb;
        $fields = self::REVIEW_FIELDS;
        $with_sex = ListedSex::schema_ready();
        if ($with_sex) {
            $fields[] = 'sex';
            $fields[] = 'sex_listed';
        }
        $columns = 'r.' . implode(', r.', $fields);
        // Select the event and its rows in one statement. Separate ID pages can
        // mix two committed versions when an import replaces rows during review.
        $rows = $this->read_import_rows($wpdb->prepare(
            "SELECT r.id, {$columns}
             FROM (
                 SELECT MIN(p.ID) AS event_id FROM {$wpdb->posts} p
                 JOIN {$wpdb->postmeta} m ON p.ID = m.post_id
                 WHERE p.post_type = 'pausatf_event' AND m.meta_key = '_pausatf_source_url'
                   AND m.meta_value = %s AND HEX(m.meta_value) = HEX(%s)
                 HAVING COUNT(DISTINCT p.ID) = 1
                    AND MIN(CASE WHEN p.post_status = 'publish' AND LENGTH(p.post_password) = 0 THEN 1 ELSE 0 END) = 1
             ) matched LEFT JOIN {$this->results_table} r ON r.event_id = matched.event_id",
            $url, $url
        ), objects: true);
        if ($rows instanceof \WP_Error) {
            return $rows;
        }
        if (!$rows) {
            return null;
        }
        $remaining = [];
        foreach ($source->results as $row) {
            if ($with_sex && isset($row['sex'])) {
                // HTML parsers supply the printed value. Store the same two
                // representations as parsed_row() without changing the preview.
                $row['sex_listed'] = ListedSex::listed($row['sex']);
                $row['sex'] = ListedSex::category($row['sex']);
            }
            $key = self::performance_key($row, $fields);
            $remaining[$key] = ($remaining[$key] ?? 0) + 1;
        }
        $live_only = 0;
        // WordPress keeps the query result as objects. Project one row at a
        // time instead of allocating another array for every live result.
        foreach ($rows as $row) {
            if ($row->id === null) {
                continue; // Unique published event with no results yet.
            }
            $key = self::performance_key((array) $row, $fields);
            if (!empty($remaining[$key])) {
                --$remaining[$key];
            } else {
                ++$live_only;
            }
        }
        return ['live_only' => $live_only, 'source_only' => array_sum($remaining)];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $fields
     */
    private static function performance_key(array $row, array $fields): string {
        // MySQL returns DECIMAL(10,2) as text. Compare numeric values while
        // preserving the difference between an absent award and an explicit zero.
        foreach (['points', 'payout'] as $decimal) {
            if (isset($row[$decimal])) {
                $row[$decimal] = number_format((float) $row[$decimal], 2, '.', '');
            }
        }
        $values = [];
        // Keep the column positions, including zero values. Most printed
        // reports omit several fields, so omit those blanks from the key.
        foreach ($fields as $position => $field) {
            if (isset($row[$field]) && $row[$field] !== '') {
                $values[$position] = (string) $row[$field];
            }
        }
        return serialize($values);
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

final class AmbiguousWordUpload extends \RuntimeException {}
final class RepeatedUploadResult extends \RuntimeException {}
final class IncompatibleRoadList extends \RuntimeException {}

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
