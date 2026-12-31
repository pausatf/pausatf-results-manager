<?php
/**
 * The scheduled sync and batch import fetch the directory listing with TLS verification.
 */

namespace {
    if (!function_exists('add_filter')) {
        function add_filter(...$args): void {
        }
    }
    if (!function_exists('get_option')) {
        function get_option($name, $default = false) {
            return $GLOBALS['pausatf_test_options'][$name] ?? $default;
        }
    }
    if (!function_exists('update_option')) {
        function update_option($name, $value, $autoload = null) {
            $GLOBALS['pausatf_test_options'][$name] = $value;
            return true;
        }
    }
    if (!function_exists('wp_next_scheduled')) {
        function wp_next_scheduled($hook, $args = []) {
            return false;
        }
    }
    if (!function_exists('wp_schedule_single_event')) {
        function wp_schedule_single_event($timestamp, $hook, $args = []) {
            $GLOBALS['sync_scheduled'][] = [$hook, $args];
            return true;
        }
    }
    if (!function_exists('wp_date')) {
        function wp_date($format, $timestamp = null, $timezone = null) {
            return date($format, $timestamp ?? time());
        }
    }
    if (!function_exists('wp_remote_get')) {
        // Only the synthetic directory listing succeeds. No request leaves the fixture.
        function wp_remote_get($url, $args = []) {
            $GLOBALS['pausatf_test_http'][] = ['url' => $url, 'args' => $args];
            if (str_ends_with($url, '/')) {
                return $GLOBALS['sync_listing'] ?? ['body' => ''];
            }
            return ['response' => ['code' => 503], 'body' => ''];
        }
    }
    if (!function_exists('wp_safe_remote_get')) {
        function wp_safe_remote_get($url, $args = []) {
            return wp_remote_get($url, $args);
        }
    }
    if (!function_exists('is_wp_error')) {
        function is_wp_error($thing) {
            return false;
        }
    }
    if (!function_exists('wp_remote_retrieve_response_code')) {
        function wp_remote_retrieve_response_code($response) {
            return $response['response']['code'] ?? 200;
        }
    }
    if (!function_exists('wp_remote_retrieve_body')) {
        function wp_remote_retrieve_body($response) {
            return is_array($response) ? ($response['body'] ?? '') : '';
        }
    }
}

namespace PAUSATF\Results\Tests {
    use PAUSATF\Results\SyncScheduler;
    use PHPUnit\Framework\TestCase;

    #[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    final class SyncSchedulerTest extends TestCase {
        protected function setUp(): void {
            defined('PAUSATF_LEGACY_SOURCE_URL') || define('PAUSATF_LEGACY_SOURCE_URL', 'https://www.pausatf.org/data/');
            require_once dirname(__DIR__) . '/includes/parsers/interface-parser.php';
            require_once dirname(__DIR__) . '/includes/parsers/class-parser-detector.php';
            require_once dirname(__DIR__) . '/includes/parsers/class-parser-table.php';
            require_once dirname(__DIR__) . '/includes/parsers/class-parser-pre.php';
            require_once dirname(__DIR__) . '/includes/parsers/class-parser-word.php';
            require_once dirname(__DIR__) . '/includes/class-results-importer.php';
            require_once dirname(__DIR__) . '/cron/class-sync-scheduler.php';
            $GLOBALS['pausatf_test_http'] = [];
            $GLOBALS['pausatf_test_options']['pausatf_sync_enabled'] = 1;
        }

        protected function tearDown(): void {
            unset($GLOBALS['pausatf_test_http'], $GLOBALS['pausatf_test_options']['pausatf_sync_enabled']);
        }

        public function test_listing_checks_http_status_and_completed_sources_before_importing(): void {
            // PHPUnit treats any child-process stderr as a failure. Capture the expected errors.
            $log = tmpfile();
            self::assertIsResource($log);
            ini_set('error_log', stream_get_meta_data($log)['uri']);
            $base = PAUSATF_LEGACY_SOURCE_URL . '2005/';
            $GLOBALS['wpdb'] = $db = new class($base) {
                public string $prefix = 'wp_';
                public int $insert_id = 17;
                public string $last_error = '';
                public array $states = [];
                public int $released = 0;

                public object $dbh;
                public function __construct(private string $base) { $this->dbh = $this; }
                public function execute_query($sql, $values) {
                    return str_contains($sql, 'IS_FREE_LOCK') ? $this : false;
                }
                public function fetch_assoc() { return ['available' => 1]; }
                public function prepare($sql, ...$values) { return $sql; }
                public function esc_like($value) { return $value; }
                public function get_var($sql) {
                    if (str_contains($sql, 'RELEASE_LOCK')) {
                        $this->released++;
                    }
                    return 1;
                }
                public function get_col($sql) { return [$this->base . 'old.html']; }
                public function insert($table, $row) { $this->states[] = $row['status']; return 1; }
                public function update($table, $row, $where) { $this->states[] = $row['status']; return 1; }
            };
            $body = '<a href="old.html">old</a><a href="index.html">index</a>'
                . '<a href="one.html">new</a><a href="./one.html">copy</a><a href="%6Fne.html">encoded</a>'
                . '<a href="sub/./one.html">dot</a><a href="sub/../other.html">parent</a>'
                . '<a href="../other.html">up</a><a href="/other.html">root</a><a href="flyer.html">flyer</a>'
                . '<a href="https://example.invalid/a.html">external</a><div data-href="not-a-link.html"></div>';
            $inventory = fopen(dirname(__DIR__) . '/docs/2026-results-sources.csv', 'r');
            $review = '';
            while (($row = fgetcsv($inventory, escape: '')) !== false) {
                if (str_starts_with($row[6], PAUSATF_LEGACY_SOURCE_URL . '2026/')) {
                    $review .= '<a href="' . basename($row[6]) . '">pending</a>';
                }
            }
            fclose($inventory);
            self::assertStringContainsString('RRMarathon2026.html', $review);
            $review .= '<a href="./%52RMarathon2026.html">encoded</a>';
            $GLOBALS['sync_listing'] = ['response' => ['code' => 200], 'body' => $review];
            SyncScheduler::instance()->run_batch_import(2026);
            self::assertSame([PAUSATF_LEGACY_SOURCE_URL . '2026/'], array_column($GLOBALS['pausatf_test_http'], 'url'));
            $GLOBALS['pausatf_test_http'] = [];

            $GLOBALS['sync_listing'] = ['response' => ['code' => 503], 'body' => $body];
            SyncScheduler::instance()->run_batch_import(2005);
            self::assertCount(1, $GLOBALS['pausatf_test_http']);
            self::assertSame([], $db->states);
            $GLOBALS['sync_listing']['response']['code'] = 200;
            SyncScheduler::instance()->run_batch_import(2005);
            self::assertSame([$base, $base, $base . 'one.html'], array_column($GLOBALS['pausatf_test_http'], 'url'));
            self::assertSame(['processing', 'failed'], $db->states);
            self::assertSame(1, $db->released);

            $db->last_error = 'history unavailable';
            SyncScheduler::instance()->run_batch_import(2005);
            self::assertCount(4, $GLOBALS['pausatf_test_http']);
            self::assertSame(2, $db->released);
            rewind($log);
            self::assertStringContainsString('Could not read completed imports', stream_get_contents($log));
            ini_restore('error_log');
            fclose($log);
        }

        public function test_a_run_is_bounded_and_failed_pages_wait_before_a_retry(): void {
            $log = tmpfile();
            ini_set('error_log', stream_get_meta_data($log)['uri']);
            $GLOBALS['wpdb'] = new class {
                public string $prefix = 'wp_';
                public int $insert_id = 1;
                public string $last_error = '';
                public object $dbh;
                public function __construct() { $this->dbh = $this; }
                public function execute_query($sql, $values) { return str_contains($sql, 'IS_FREE_LOCK') ? $this : false; }
                public function fetch_assoc() { return ['available' => 1]; }
                public function prepare($sql, ...$values) { return $sql; }
                public function esc_like($value) { return $value; }
                public function get_var($sql) { return 1; }
                public function get_col($sql) { return []; }
                public function insert($table, $row) { return 1; }
                public function update($table, $row, $where) { return 1; }
            };
            $links = implode('', array_map(static fn($n) => "<a href=\"race{$n}.html\">r</a>", range(1, 27)));
            $GLOBALS['sync_listing'] = ['response' => ['code' => 200], 'body' => $links];

            SyncScheduler::instance()->run_batch_import(2005);
            self::assertCount(26, $GLOBALS['pausatf_test_http']);
            self::assertSame([['pausatf_batch_import', [2005]]], $GLOBALS['sync_scheduled']);

            $GLOBALS['pausatf_test_http'] = $GLOBALS['sync_scheduled'] = [];
            SyncScheduler::instance()->run_batch_import(2005);
            self::assertSame(
                [PAUSATF_LEGACY_SOURCE_URL . '2005/', PAUSATF_LEGACY_SOURCE_URL . '2005/race26.html', PAUSATF_LEGACY_SOURCE_URL . '2005/race27.html'],
                array_column($GLOBALS['pausatf_test_http'], 'url')
            );
            self::assertSame([], $GLOBALS['sync_scheduled']);
            ini_restore('error_log');
        }

        public function test_queuing_a_year_again_clears_only_its_backoff(): void {
            $GLOBALS['pausatf_test_options']['pausatf_results_sync_failures'] = [
                PAUSATF_LEGACY_SOURCE_URL . '2005/a.html' => ['retry_after' => PHP_INT_MAX],
                PAUSATF_LEGACY_SOURCE_URL . '2006/b.html' => ['retry_after' => PHP_INT_MAX],
            ];

            SyncScheduler::forget_failures(2005);

            self::assertSame(
                [PAUSATF_LEGACY_SOURCE_URL . '2006/b.html'],
                array_keys($GLOBALS['pausatf_test_options']['pausatf_results_sync_failures'])
            );
        }

        public function test_sync_and_batch_listing_requests_verify_certificates(): void {
            SyncScheduler::instance()->run_sync();
            SyncScheduler::instance()->run_batch_import(2005);

            $requests = $GLOBALS['pausatf_test_http'];
            self::assertCount(2, $requests);
            self::assertSame('https://www.pausatf.org/data/2005/', $requests[1]['url']);
            foreach ($requests as $request) {
                // Absent means WordPress's default, which verifies against its CA bundle.
                self::assertNotFalse($request['args']['sslverify'] ?? true, $request['url']);
            }
        }
    }
}
