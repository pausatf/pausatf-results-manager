<?php
/**
 * Sync Scheduler - Handles automatic sync from pausatf.org
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Manages scheduled syncing of results
 */
class SyncScheduler {
    private const SYNC_HOOK = 'pausatf_results_sync';

    private const FAILURES_OPTION = 'pausatf_results_sync_failures';

    // A run is one request. Whatever is left waits for the next run.
    private const MAX_FILES_PER_RUN = 25;
    private const RUN_SECONDS = 120;
    private const FIRST_RETRY_SECONDS = 6 * 3600;
    private const MAX_RETRY_SECONDS = 30 * 86400;

    // The release excludes docs/. Keep the 2026 inventory out of both jobs until reviewed.
    private const REVIEW_PAGES = [
        'rrresults2026.html', 'xcresults2026.html', 'rr10min2026.html', 'rrhalfoak2026.html',
        'rrmisac2026.html', 'rr5ks2026.html', 'rrmid2026.html', 'rrhalfsj2026.html',
        'rr5kh2026.html', 'rr8k2026.html', 'rrhalfsac2026.html', 'rrhalfclark2026.html',
        'rrmarathon2026.html', 'xcscruz2026.html', 'xcemp2026.html', 'xcggp2026.html',
        'xcrebel2026.html', 'xcgar2026.html', 'xctam2026.html', 'xcwillow2026.html',
        'xcaggies2026.html', 'xcchamps2026.html',
    ];

    private static ?SyncScheduler $instance = null;

    public static function instance(): SyncScheduler {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->init_hooks();
    }

    private function init_hooks(): void {
        // Main sync hook
        add_action(self::SYNC_HOOK, [$this, 'run_sync']);

        // Batch import hook
        add_action('pausatf_batch_import', [$this, 'run_batch_import']);
    }

    /**
     * Keep the public callback for sites calling it directly. WordPress provides weekly.
     *
     * @param array<string, mixed> $schedules
     * @return array<string, mixed>
     */
    public function add_schedules(array $schedules): array {
        $schedules['weekly'] = [
            'interval' => 604800,
            'display' => __('Once Weekly', 'pausatf-results'),
        ];
        return $schedules;
    }

    public function run_sync(): void {
        if (get_option('pausatf_sync_enabled', 0)) {
            $this->import_year((int) wp_date('Y'), false);
        }
    }

    public function run_batch_import(int $year): void {
        if ($year >= 1994 && $year <= (int) wp_date('Y')) {
            $this->import_year($year, true);
        }
    }

    /** An operator asking for a year again expects its failed pages to be tried now. */
    public static function forget_failures(int $year): void {
        $base = rawurldecode(PAUSATF_LEGACY_SOURCE_URL . $year . '/');
        $failures = (array) get_option(self::FAILURES_OPTION, []);
        $kept = array_filter($failures, static fn($source) => !str_starts_with((string) $source, $base), ARRAY_FILTER_USE_KEY);
        if (count($kept) !== count($failures)) {
            update_option(self::FAILURES_OPTION, $kept, false);
        }
    }

    private function import_year(int $year, bool $batch): void {
        global $wpdb;

        $base = PAUSATF_LEGACY_SOURCE_URL . $year . '/';
        $response = wp_remote_get($base, ['timeout' => 30]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            error_log("PAUSATF: Unable to read results directory for {$year}.");
            return;
        }

        $files = $this->listing_files(wp_remote_retrieve_body($response));
        if (!$files) {
            return;
        }

        // A one-off batch and the recurring job can see the same competition.
        static $active = [];
        $lock = 'pausatf-sync-' . substr(hash('sha256', (defined('DB_NAME') ? DB_NAME : '') . ':' . $wpdb->prefix . ':' . $year), 0, 48);
        if (isset($active[$year]) || (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
            error_log("PAUSATF: Could not acquire the import lock for {$year}.");
            return;
        }
        $active[$year] = true;
        try {
            $completed = $wpdb->get_col($wpdb->prepare(
                "SELECT source_url FROM {$wpdb->prefix}pausatf_imports
                 WHERE status = 'completed' AND source_url LIKE %s",
                $wpdb->esc_like($base) . '%'
            ));
            if (!is_array($completed) || $wpdb->last_error !== '') {
                error_log("PAUSATF: Could not read completed imports for {$year}.");
                return;
            }
            $seen = array_fill_keys(array_map('rawurldecode', $completed), true);
            $importer = new ResultsImporter();
            $failures = (array) get_option(self::FAILURES_OPTION, []);
            $started = time();
            $count = 0;
            $errors = 0;
            $remaining = false;
            foreach ($files as $file) {
                $url = $base . $file;
                $source = rawurldecode($url);
                if (isset($seen[$source]) || strlen($url) > 500 || (int) ($failures[$source]['retry_after'] ?? 0) > time()) {
                    continue;
                }
                if ($count + $errors >= self::MAX_FILES_PER_RUN || time() - $started >= self::RUN_SECONDS) {
                    $remaining = true;
                    break;
                }
                $result = $importer->import_from_url($url, ['background' => true]);
                if ($result['success']) {
                    $count++;
                    unset($failures[$source]);
                } else {
                    $errors++;
                    // Doubles each time, so a page that needs review stops crowding out the rest.
                    $attempts = (int) ($failures[$source]['attempts'] ?? 0) + 1;
                    $failures[$source] = [
                        'attempts' => $attempts,
                        'retry_after' => time() + min(self::MAX_RETRY_SECONDS, self::FIRST_RETRY_SECONDS * 2 ** min($attempts - 1, 10)),
                    ];
                }
                // Saved per file: a request that times out keeps what it learned.
                update_option(self::FAILURES_OPTION, $failures, false);
                usleep($batch ? 500000 : 1000000);
            }
            if ($batch && $remaining && !wp_next_scheduled('pausatf_batch_import', [$year])) {
                wp_schedule_single_event(time() + 60, 'pausatf_batch_import', [$year]);
            }
            error_log("PAUSATF: Year {$year}, imported {$count}, errors {$errors}.");
        } finally {
            unset($active[$year]);
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /** @return list<string> */
    private function listing_files(string $html): array {
        if (trim($html) === '') {
            return [];
        }
        $listing = new \DOMDocument();
        if (!$listing->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }
        $files = [];
        foreach ($listing->getElementsByTagName('a') as $link) {
            $file = trim($link->getAttribute('href'));
            if (!str_ends_with(strtolower($file), '.html')) {
                continue;
            }
            if (str_starts_with($file, './')) {
                $file = substr($file, 2);
            }
            $path = rawurldecode($file);
            if (str_starts_with($path, '/') || array_intersect(['.', '..'], explode('/', $path))
                || preg_match('~[:?#\\\\\x00-\x1F\x7F]~', $path)
                || in_array(strtolower(basename($path)), self::REVIEW_PAGES, true)
                || ResultsImporter::should_skip_file(basename($path))
                || preg_match('/grant|application/i', basename($path))) {
                continue;
            }
            $files[$path] ??= $file;
        }
        return array_values($files);
    }

    /** Retain the legacy callable for integrations. AdminSettings owns the action. */
    public function ajax_bulk_create_athletes(): void {
        Admin\AdminSettings::ajax_bulk_create_athletes();
    }

    /** Retain the existing option callback for third-party integrations. */
    public static function update_schedule(): void {
        self::reconcile_schedule();
    }

    /** Keep a matching event's due time and avoid dropping a working schedule on failure. */
    public static function reconcile_schedule(): bool {
        $existing = wp_get_scheduled_event(self::SYNC_HOOK);
        if (!get_option('pausatf_sync_enabled', 0)) {
            if (!$existing) {
                return true;
            }
            wp_clear_scheduled_hook(self::SYNC_HOOK);
            return !wp_get_scheduled_event(self::SYNC_HOOK);
        }

        $frequency = get_option('pausatf_sync_frequency', 'daily');
        if (!is_string($frequency) || !isset(wp_get_schedules()[$frequency])) {
            return false;
        }
        $jobs = self::scheduled_jobs($existing);
        $due = array_search($frequency, $jobs, true);
        $created = $due === false;
        if ($created) {
            // Core keys jobs by timestamp, hook and arguments. If a job is already
            // due this second, scheduling at the same time replaces it in place.
            $due = time();
            if (!wp_schedule_event($due, $frequency, self::SYNC_HOOK)) {
                return false;
            }
            $replacement = wp_get_scheduled_event(self::SYNC_HOOK, [], $due);
            if (!$replacement || $replacement->schedule !== $frequency) {
                return false;
            }
        }

        unset($jobs[$due]);
        foreach ($jobs as $timestamp => $interval) {
            if (!wp_unschedule_event($timestamp, self::SYNC_HOOK)) {
                if ($created) {
                    wp_unschedule_event($due, self::SYNC_HOOK);
                }
                return false;
            }
        }
        return true;
    }

    /**
     * @param object{timestamp: int|string, schedule: string|false}|false $next
     * @return array<int, string|false> Recurrences indexed by timestamp, earliest first.
     */
    private static function scheduled_jobs(object|false $next): array {
        if (!$next) {
            return [];
        }
        $events = [(int) $next->timestamp => $next->schedule];
        // WordPress exposes only the next event. Inspect the stored timestamps,
        // verifying each no-argument job through the public cron API.
        foreach ((array) get_option('cron', []) as $timestamp => $jobs) {
            if (isset($events[$timestamp]) || !isset($jobs[self::SYNC_HOOK])) {
                continue;
            }
            $event = wp_get_scheduled_event(self::SYNC_HOOK, [], (int) $timestamp);
            if ($event) {
                $events[(int) $timestamp] = $event->schedule;
            }
        }
        ksort($events);
        return $events;
    }
}

// update_option() uses add_option() on the first save.
foreach (['pausatf_sync_enabled', 'pausatf_sync_frequency'] as $option) {
    foreach (['add', 'update', 'delete'] as $action) {
        add_action("{$action}_option_{$option}", [SyncScheduler::class, 'update_schedule'], 10, 0);
    }
}
