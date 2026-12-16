<?php
/**
 * Results Importer - Orchestrates parsing and database storage
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

use PAUSATF\Results\Parsers\ParserDetector;
use PAUSATF\Results\Parsers\ParsedResults;
use PAUSATF\Results\Storage\ResultsRepository;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/storage/class-results-repository.php';

/**
 * Main import orchestration class
 */
class ResultsImporter {
    private ParserDetector $detector;

    public function __construct() {
        $this->detector = new ParserDetector();
    }

    /**
     * Import results from a URL
     *
     * @param string $url Source URL
     * @param array  $options Import options
     * @return array Import result
     */
    public function import_from_url(string $url, array $options = []): array {
        if (ResultsRepository::reset_pending()) {
            return [
                'success' => false,
                'error' => __('Cannot import during a results reset. Please try again later.', 'pausatf-results'),
                'import_id' => 0,
            ];
        }
        $import_id = $this->log_import_start($url);

        try {
            $html = $this->fetch_html($url);
            if ($html instanceof \WP_Error) {
                throw new \RuntimeException($html->get_error_message());
            }

            // Parse and import
            $result = $this->import_from_html($html, array_merge($options, [
                'source_url' => $url,
                'import_id' => $import_id,
            ]));

            if ($result['success']) {
                $this->log_import_complete($import_id, $result['records_imported']);
            } else {
                $this->log_import_failed($import_id, $result['error']);
            }

            return $result;

        } catch (\Exception $e) {
            $this->log_import_failed($import_id, $e->getMessage());
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'import_id' => $import_id,
            ];
        }
    }

    /** A preview reads at most one byte beyond its limit to detect a truncated page. */
    private function fetch_html(string $url, ?int $limit = null): string|\WP_Error {
        $args = ['timeout' => 30];
        if ($limit !== null) {
            $args['limit_response_size'] = $limit + 1;
            $args['redirection'] = 0;
        }
        $response = wp_safe_remote_get($url, $args);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return new \WP_Error('fetch_failed', __('Could not retrieve the results page. Check the URL and try again.', 'pausatf-results'));
        }
        $html = wp_remote_retrieve_body($response);
        if ($html === '' || ($limit !== null && strlen($html) > $limit)) {
            return new \WP_Error('invalid_body', __('The results page is empty or too large to check.', 'pausatf-results'));
        }
        return $html;
    }

    /**
     * Parse without logging an import, creating an event or firing import hooks.
     *
     * @return array<string, mixed>
     */
    public function preview_from_url(string $url, int $limit): array {
        $html = $this->fetch_html($url, $limit);
        if ($html instanceof \WP_Error) {
            return ['success' => false, 'error' => $html->get_error_message()];
        }
        $result = $this->parse_html($html, ['source_url' => $url]);
        $result['analysis'] ??= $this->detector->analyze($html);
        return $result;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function parse_html(string $html, array $options): array {
        // Detect parser
        $parser = $this->detector->detect($html);

        if (!$parser) {
            return [
                'success' => false,
                'error' => __('No suitable parser found for this HTML format.', 'pausatf-results'),
                'analysis' => $this->detector->analyze($html),
            ];
        }

        // Parse HTML
        $parsed = $parser->parse($html, $options);

        if ($parsed->has_errors()) {
            return [
                'success' => false,
                'error' => $parsed->errors[0],
                'errors' => $parsed->errors,
                'warnings' => $parsed->warnings,
                'parser' => $parser->get_id(),
            ];
        }

        if (!$parsed->results) {
            return ['success' => false, 'error' => __('No result rows were found.', 'pausatf-results')];
        }

        return ['success' => true, 'parsed' => $parsed, 'parser' => $parser->get_id()];
    }

    /**
     * Import results from HTML content
     *
     * @param string $html HTML content
     * @param array  $options Import options
     * @return array Import result
     */
    public function import_from_html(string $html, array $options = []): array {
        $result = $this->parse_html($html, $options);
        if (!$result['success']) {
            return $result;
        }
        $parsed = $result['parsed'];

        if (!empty($options['background']) && (!empty($options['results_only']) || !self::complete_background_results($parsed))) {
            return ['success' => false, 'error' => __('Review the event date, finish times and result rows before importing this page.', 'pausatf-results')];
        }
        $parsed->metadata['html_sha256'] = hash('sha256', $html);
        if (empty($options['event_id']) && empty($options['source_url'])) {
            // The upload form has no event selector. A filename alone cannot
            // distinguish two races, and a failed update can leave a draft.
            global $wpdb;
            $pending = $wpdb->get_var($wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta}
                 WHERE meta_key = '_pausatf_pending_html_sha256' AND meta_value = %s LIMIT 1",
                $parsed->metadata['html_sha256']
            ));
            if (!empty($wpdb->last_error)) {
                return ['success' => false, 'error' => __('Could not check for a pending upload.', 'pausatf-results')];
            }
            if ($pending) {
                return ['success' => false, 'error' => sprintf(
                    /* translators: %d is the WordPress event ID. */
                    __('This upload has a pending update. Check event %d and retry with its event ID.', 'pausatf-results'),
                    (int) $pending
                )];
            }
        }

        // Create or update event post
        $event_id = $this->create_or_update_event($parsed, $options);

        if (is_wp_error($event_id)) {
            return [
                'success' => false,
                'error' => $event_id->get_error_message(),
            ];
        }

        update_post_meta($event_id, '_pausatf_imported_at', current_time('mysql'));

        return [
            'success' => true,
            'event_id' => $event_id,
            'records_imported' => count($parsed->results),
            'divisions' => $parsed->divisions,
            'warnings' => $parsed->warnings,
            'parser' => $result['parser'],
            'event_name' => $parsed->event_name,
            'event_date' => $parsed->event_date,
        ];
    }

    /**
     * Import from a local file
     *
     * @param string $file_path Path to HTML file
     * @param array<string,mixed> $options Import options
     * @return array<string,mixed> Import result
     */
    public function import_from_file(string $file_path, array $options = []): array {
        if (!is_file($file_path)) {
            return [
                'success' => false,
                /* translators: %s is the local results file path. */
                'error' => sprintf(__('File not found: %s', 'pausatf-results'), $file_path),
            ];
        }

        $html = is_readable($file_path) ? file_get_contents($file_path) : false;

        if ($html === false) {
            return [
                'success' => false,
                /* translators: %s is the local results file path. */
                'error' => sprintf(__('Failed to read file: %s', 'pausatf-results'), $file_path),
            ];
        }

        // Extract context from filename
        $filename = basename($file_path);
        if (preg_match('/^([A-Z]+).*?(\d{4})/', $filename, $matches)) {
            $options['event_type_hint'] = $matches[1];
            $options['year_hint'] = (int) $matches[2];
        }

        return $this->import_from_html($html, array_merge($options, [
            'source_file' => $file_path,
        ]));
    }

    /**
     * Batch import from directory
     *
     * @param string $directory Path to directory
     * @param array<string,mixed> $options Import options
     * @return array{total_files:int, successful:int, failed:int, skipped:int, details:array<string,array<string,mixed>>, error?:string}
     */
    public function import_from_directory(string $directory, array $options = []): array {
        $results = [
            'total_files' => 0,
            'successful' => 0,
            'failed' => 0,
            'skipped' => 0,
            'details' => [],
        ];

        // Brackets in an archive directory name must not select a different event.
        $files = is_dir($directory) && is_readable($directory) ? scandir($directory) : false;
        if ($files === false) {
            $results['error'] = __('Could not read the results directory. Check the path and permissions.', 'pausatf-results');
            return $results;
        }

        foreach ($files as $filename) {
            if (str_starts_with($filename, '.') || !str_ends_with($filename, '.html')) {
                continue;
            }
            ++$results['total_files'];

            // Skip non-result files
            if (self::should_skip_file($filename)) {
                $results['skipped']++;
                continue;
            }

            $import_result = $this->import_from_file($directory . '/' . $filename, $options);

            if ($import_result['success']) {
                $results['successful']++;
            } else {
                $results['failed']++;
            }

            $results['details'][$filename] = $import_result;

            // Leave the caller's CLI deadline in place, including unlimited WP-CLI runs.
            if (PHP_SAPI !== 'cli' && function_exists('set_time_limit')) {
                set_time_limit(30);
            }
        }

        return $results;
    }

    /** Keep ambiguous pages out of unattended imports. Manual imports still use their existing parsers. */
    private static function complete_background_results(ParsedResults $parsed): bool {
        if (trim($parsed->event_name) === '' || EventDate::calendar_day($parsed->event_date ?? '') === '' || $parsed->warnings) {
            return false;
        }
        $timed = false;
        $seen = [];
        foreach ($parsed->results as $row) {
            if (!ResultFields::valid_result($row) || !preg_match('/\p{L}/u', $row['athlete_name'])) {
                return false;
            }
            $mark = trim($row['time_display'] ?? '');
            try {
                $seconds = PlacementTime::duration($mark);
            } catch (\InvalidArgumentException $error) {
                return false;
            }
            if ($mark === '' || ($seconds !== null && ($seconds <= 0 || ($row['place'] ?? 0) < 1))) {
                return false;
            }
            $timed = $timed || $seconds !== null;
            $key = ResultFields::csv_fingerprint($row);
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
        }
        return $timed;
    }

    /** A stored UTC start can fall on the day after the printed local competition date. */
    private static function background_competition(ParsedResults $parsed): int|\WP_Error|null {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT r.event_id, " . EventDate::history_fields_sql() . "
             FROM (SELECT ID AS event_id FROM {$wpdb->posts}
                   WHERE post_type = 'pausatf_event' AND post_title = %s) r",
            $parsed->event_name
        ), 'ARRAY_A');
        if (!is_array($rows) || !empty($wpdb->last_error)) {
            return new \WP_Error('event_lookup_failed', __('Could not check for existing events.', 'pausatf-results'));
        }
        $day = EventDate::calendar_day($parsed->event_date ?? '');
        foreach ($rows as $row) {
            $existing = EventDate::calendar_day(EventDate::from_meta(
                $row['history_start'] ?? '', $row['history_legacy'] ?? '', $row['history_timezone'] ?? ''
            ));
            if ($existing === '' || $existing === $day) {
                return (int) $row['event_id'];
            }
        }
        return null;
    }

    /**
     * Create or update event post
     */
    private function create_or_update_event(ParsedResults $parsed, array $options): int|\WP_Error {
        if (($options['results_only'] ?? false) === true) {
            $selected = (int) ($options['event_id'] ?? 0);
            if ($selected < 1) {
                return new \WP_Error('invalid_event', __('Select an event.', 'pausatf-results'));
            }
            // The repository locks the selected event post before writing any rows.
            return (new ResultsRepository())->store_upload(
                $selected, $parsed->results, ($options['replace'] ?? false) === true, 'html',
                $options['director_id'] ?? null
            );
        }

        if (!empty($options['event_id'])) {
            $event = get_post((int) $options['event_id']);
            if (!$event || 'pausatf_event' !== $event->post_type) {
                return new \WP_Error('invalid_event', __('The selected event is invalid.', 'pausatf-results'));
            }
            $existing = (int) $event->ID;
        } else {
            $existing = $this->find_existing_event($parsed, $options);
        }

        if (is_wp_error($existing)) {
            return $existing;
        }
        if ($existing && !empty($options['background'])) {
            return new \WP_Error('event_review_needed', __(
                'This source or competition already has an event. Review it before manually importing a replacement.',
                'pausatf-results'
            ));
        }

        $post_data = [
            'post_type' => 'pausatf_event',
            'post_title' => $parsed->event_name ?: 'Untitled Event',
            'post_status' => 'publish',
            'meta_input' => [
                '_pausatf_event_date' => $parsed->event_date,
                '_pausatf_event_location' => $parsed->event_location,
                '_pausatf_source_url' => $options['source_url'] ?? '',
                '_pausatf_source_file' => $options['source_file'] ?? '',
                '_pausatf_divisions' => $parsed->divisions,
            ],
        ];

        if (!$existing || get_post_meta($existing, '_pausatf_event_uid', true) === '') {
            $post_data['meta_input']['_pausatf_event_uid'] = $parsed->fallback_event_uid($options);
        }

        if ($existing) {
            // A portal upload attaches results to an event named by its organizer.
            if (!empty($options['event_id']) || !$parsed->event_name) {
                unset($post_data['post_title']);
            }
            $post_data['ID'] = $existing;
        }
        return (new ResultsRepository())->replace_event_results(
            $post_data, $parsed, fn(int $id) => $this->set_event_taxonomies($id, $parsed, $options),
            new_only: !empty($options['background'])
        );
    }

    /**
     * Find existing event by URL or name/date
     */
    private function find_existing_event(ParsedResults $parsed, array $options): int|\WP_Error|null {
        global $wpdb;

        // Check by source URL first
        if (!empty($options['source_url'])) {
            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta}
                 WHERE meta_key = '_pausatf_source_url' AND meta_value = %s
                 LIMIT 1",
                $options['source_url']
            ));

            if (!empty($options['background']) && !empty($wpdb->last_error)) {
                return new \WP_Error('event_lookup_failed', __('Could not check for existing events.', 'pausatf-results'));
            }
            if ($existing) {
                return (int) $existing;
            }
        }

        // Check by name and date
        if (!empty($options['background'])) {
            $match = self::background_competition($parsed);
            if ($match !== null) {
                return $match;
            }
        } elseif ($parsed->event_name && $parsed->event_date) {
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

        // An uploaded basename like results.html can belong to many different races.
        if (!empty(trim($options['source_url'] ?? ''))) {
            $match = ResultsRepository::find_by_uid($parsed, [
                'source_url' => $options['source_url'],
                'background' => !empty($options['background']),
            ]);
            if (!empty($options['background']) && !empty($wpdb->last_error)) {
                return new \WP_Error('event_lookup_failed', __('Could not check for existing events.', 'pausatf-results'));
            }
            if ($match && (!empty($options['background']) || get_post_meta($match, '_pausatf_source_url', true) === '')) {
                return $match;
            }
        }
        return null;
    }

    /**
     * Set event taxonomies
     */
    private function set_event_taxonomies(int $event_id, ParsedResults $parsed, array $options): void {
        // Detect event type from name or filename
        $event_type = $this->detect_event_type($parsed->event_name, $options);
        if ($event_type) {
            wp_set_object_terms($event_id, $event_type, 'pausatf_event_type');
        }

        // Set season/year
        $year = null;
        if ($parsed->event_date) {
            $year = date('Y', strtotime($parsed->event_date));
        } elseif (!empty($options['year_hint'])) {
            $year = $options['year_hint'];
        }

        if ($year) {
            wp_set_object_terms($event_id, (string) $year, 'pausatf_season');
        }

        // Set divisions
        if (!empty($parsed->divisions)) {
            wp_set_object_terms($event_id, $parsed->divisions, 'pausatf_division');
        }
    }

    /**
     * Detect event type from name/options
     */
    private function detect_event_type(string $name, array $options): ?string {
        $type_hint = $options['event_type_hint'] ?? '';
        $name_lower = strtolower($name . ' ' . $type_hint);

        $patterns = [
            'Cross Country' => ['xc', 'cross country', 'cross-country'],
            'Road Race' => ['5k', '10k', '10mi', 'half', 'marathon', 'mile', 'road'],
            'Track & Field' => ['track', 'field', 'tf', 'relay'],
            'Race Walk' => ['walk', 'rw', 'racewalk'],
            'Mountain/Ultra/Trail' => ['mountain', 'ultra', 'trail', 'mut'],
        ];

        foreach ($patterns as $type => $keywords) {
            foreach ($keywords as $keyword) {
                if (strpos($name_lower, $keyword) !== false) {
                    return $type;
                }
            }
        }

        return null;
    }

    /**
     * Check if file should be skipped
     */
    public static function should_skip_file(string $filename): bool {
        $skip_patterns = [
            '/^index/i',
            '/schedule/i',
            '/form/i',
            '/flyer/i',
            '/flier/i',
            '/^info/i',
            '/^about/i',
            '/bylaws/i',
            '/minutes/i',
            '/procedures/i',
        ];

        foreach ($skip_patterns as $pattern) {
            if (preg_match($pattern, $filename)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Log import start
     */
    private function log_import_start(string $url): int {
        global $wpdb;

        $wpdb->insert(
            $wpdb->prefix . 'pausatf_imports',
            [
                'source_url' => $url,
                'status' => 'processing',
            ]
        );

        return $wpdb->insert_id;
    }

    /**
     * Log import complete
     */
    private function log_import_complete(int $import_id, int $records): void {
        global $wpdb;

        $wpdb->update(
            $wpdb->prefix . 'pausatf_imports',
            [
                'status' => 'completed',
                'records_imported' => $records,
                'imported_at' => current_time('mysql'),
            ],
            ['id' => $import_id]
        );
    }

    /**
     * Log import failure
     */
    private function log_import_failed(int $import_id, string $error): void {
        global $wpdb;

        $wpdb->update(
            $wpdb->prefix . 'pausatf_imports',
            [
                'status' => 'failed',
                'error_message' => $error,
            ],
            ['id' => $import_id]
        );
    }

    /**
     * Get import history
     */
    public function get_import_history(int $limit = 50): array {
        return (new ResultsRepository())->get_import_history($limit);
    }

    /**
     * Get parser detector for analysis
     */
    public function get_detector(): ParserDetector {
        return $this->detector;
    }
}
