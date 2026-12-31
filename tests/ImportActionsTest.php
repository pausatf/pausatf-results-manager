<?php
/**
 * Every importer fires pausatf_results_imported once per event it commits, Grand Prix
 * recomputes on it, and ranking regeneration fires its webhook source.
 */

namespace {
    if (!defined('OBJECT')) {
        define('OBJECT', 'OBJECT');
    }
    if (!function_exists('do_action')) {
        function do_action($hook, ...$args) {
            $GLOBALS['pausatf_test_actions'][] = [$hook, ...$args];
            if ($hook === 'added_post_meta' && ($args[2] ?? '') === '_pausatf_result_count' && isset($GLOBALS['count_listener'])) {
                $listener = $GLOBALS['count_listener'];
                unset($GLOBALS['count_listener']);
                $listener($args[1]);
            }
        }
    }
    if (!function_exists('get_option')) {
        function get_option($name, $default = false) {
            return $GLOBALS['pausatf_test_options'][$name] ?? $default;
        }
    }
    if (!function_exists('esc_url_raw')) {
        function esc_url_raw($url, $allowed = ['http', 'https']) {
            // Core adds a scheme to labels unless the importer checks the input first.
            if ($url !== '' && !str_contains($url, ':') && $url[0] !== '/') {
                $url = 'https://' . $url;
            }
            return str_starts_with($url, '/') || in_array(parse_url($url, PHP_URL_SCHEME), $allowed, true) ? $url : '';
        }
    }
    if (!function_exists('current_time')) {
        function current_time($type) {
            return '2026-01-01 00:00:00';
        }
    }
    if (!function_exists('delete_post_meta')) {
        function delete_post_meta($post_id, $key, $value = '') {
            unset($GLOBALS['pausatf_test_post_meta'][$post_id][$key]);
            return true;
        }
    }
    if (!function_exists('remove_accents')) {
        function remove_accents($text) {
            return $text;
        }
    }
    if (!function_exists('wp_strip_all_tags')) {
        function wp_strip_all_tags($text) {
            return strip_tags((string) $text);
        }
    }
    if (!function_exists('get_page_by_title')) {
        function get_page_by_title($title, $output = 'OBJECT', $post_type = 'page') {
            return null;
        }
    }
    if (!function_exists('wp_json_encode')) {
        function wp_json_encode($data) {
            return json_encode($data);
        }
    }
    require_once __DIR__ . '/fixtures/import-posts.php';
    if (!function_exists('is_wp_error')) {
        function is_wp_error($thing) {
            return $thing instanceof \WP_Error;
        }
    }
    if (!function_exists('update_user_meta')) {
        function update_user_meta($user_id, $key, $value) {
            return true;
        }
    }
    if (!function_exists('get_the_title')) {
        function get_the_title($post_id = 0) {
            return '';
        }
    }
    if (!function_exists('get_user_by')) {
        function get_user_by($field, $value) {
            return false;
        }
    }
}

namespace PAUSATF\Results\Tests {
    use PAUSATF\Results\CanonicalEventService;
    use PAUSATF\Results\CSVImporter;
    use PAUSATF\Results\GrandPrix;
    use PAUSATF\Results\GrandPrixScoring;
    use PAUSATF\Results\Integrations\AthlinksIntegration;
    use PAUSATF\Results\Integrations\ChronoTrackClient;
    use PAUSATF\Results\Integrations\HyTekImporter;
    use PAUSATF\Results\Integrations\MYLAPSClient;
    use PAUSATF\Results\Integrations\RunSignUpIntegration;
    use PAUSATF\Results\Integrations\UltraSignupImport;
    use PAUSATF\Results\Integrations\WebscorerClient;
    use PAUSATF\Results\RankingSystem;
    use PAUSATF\Results\ResultsImporter;
    use PAUSATF\Results\Webhooks;
    use PAUSATF\Results\Storage\ResultsRepository;
    use PHPUnit\Framework\TestCase;

    /** wpdb double: stores result rows per event and answers the Grand Prix recompute from them. */
    final class ImportActionsWpdb {
        public string $prefix = 'wp_';
        public string $posts = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public string $last_error = '';
        public int $insert_id = 1;
        /** @var array<int, list<array<string, mixed>>> */
        public array $results = [];
        /** @var list<array<string, mixed>> */
        public array $standings = [];
        /** @var list<int> Series containing every event, for update_standings_for_event(). */
        public array $series_ids = [];
        public array $event_ids = [];
        public ?int $existing_event = null;
        public ?int $title_date_match = null;
        public ?int $name_match = null;
        public ?string $fail_on = null;
        public string $engine = 'InnoDB';
        public array $queries = [];
        public object $dbh;
        public array $locks = [];
        public int $attempts = 0;
        public ?\Closure $during_lookup = null;
        public int $warning_count = 0;
        public int $affected_rows = 0;
        private array $before = [];
        private array $before_meta = [];

        public function __construct() {
            $this->dbh = $this;
        }

        public function execute_query(string $sql, array $params): bool|object {
            if (str_starts_with($sql, 'SELECT')) {
                $sources = [];
                if (str_starts_with($sql, 'SELECT id, raw_data')
                    || str_starts_with($sql, 'SELECT * FROM `wp_pausatf_results`')) {
                    $sources = array_slice(array_filter($this->results[$params[0]] ?? [],
                        static fn($r) => $r['id'] > $params[1]), 0, 256);
                }
                $value = str_contains($sql, 'IS_FREE_LOCK') ? ['available' => 1] : (str_contains($sql, 'COUNT(*)') ? ['total' => count($this->results[$params[0]] ?? [])] : ['ID' => $params[0]]);
                if (str_contains($sql, 'GET_LOCK(')) {
                    ++$this->attempts;
                    if ($this->fail_on === 'lock_exception' && $this->attempts === 2) {
                        throw new \RuntimeException('Lock query failed');
                    }
                    $key = $params[0];
                    $free = !isset($this->locks[$key]) && !($this->fail_on === 'second_lock' && $this->attempts === 2);
                    if ($free) {
                        $this->locks[$key] = true;
                    }
                    $value = ['acquired' => (int) $free];
                } elseif (str_contains($sql, 'IS_USED_LOCK(')) {
                    $value = ['owned' => (int) !array_diff($params, array_keys($this->locks))];
                } elseif (str_contains($sql, 'RELEASE_LOCK(')) {
                    unset($this->locks[$params[0]]);
                    $value = ['released' => 1];
                }
                return new class($value, $sources) {
                    public function __construct(private array $value, private array $sources) {}
                    public function fetch_assoc(): array { return $this->value; }
                    public function fetch_all(int $mode): array { return $this->sources; }
                };
            }
            if (str_starts_with($sql, 'UPDATE `wp_postmeta`') || str_starts_with($sql, 'INSERT INTO `wp_postmeta`')) {
                return update_post_meta($params[1], $params[2], $params[0]);
            }
            if (str_starts_with($sql, 'DELETE FROM `wp_pausatf_results` WHERE event_id = ?')) {
                $this->affected_rows = count($this->results[$params[0]] ?? []);
                return $this->delete('wp_pausatf_results', ['event_id' => $params[0]]) !== false;
            }
            if (!preg_match('/^INSERT INTO `wp_pausatf_results` \((.*?)\) VALUES/', $sql, $matches)) {
                return false;
            }
            $keys = explode(', ', str_replace('`', '', $matches[1]));
            $this->affected_rows = 0;
            foreach (array_chunk($params, count($keys)) as $values) {
                $data = array_combine($keys, $values);
                if ($this->fail_on === 'disconnect' && $data['athlete_name'] === 'Bea Runner') {
                    $this->dbh = new self();
                    throw new \RuntimeException('Lost connection');
                }
                if (!$this->insert('wp_pausatf_results', $data)) {
                    return false;
                }
                ++$this->affected_rows;
            }
            return true;
        }

        public function prepare(string $sql, ...$args): string {
            if (str_contains($sql, "meta_key = '_pausatf_event_uid'")) {
                return 'event_uid:' . (isset($this->event_ids[$args[1]]) ? $args[1] : $args[0]);
            }
            if (($args[1] ?? '') === '_pausatf_import_html_sha256') {
                return 'html_hash:' . $args[0];
            }
            if (($args[1] ?? '') === '_pausatf_event_uid') {
                return 'event_uid:' . $args[0];
            }
            if (($args[1] ?? '') === '_pausatf_source_url') {
                return '_pausatf_source_url';
            }
            return $sql;
        }
        public function query(string $sql) {
            $this->queries[] = $sql;
            if ($sql === $this->fail_on) {
                return false;
            }
            if ($sql === 'START TRANSACTION') {
                $this->before = $this->results;
                $this->before_meta = $GLOBALS['pausatf_test_post_meta'] ?? [];
            } elseif ($sql === 'ROLLBACK') {
                $this->results = $this->before;
                $GLOBALS['pausatf_test_post_meta'] = $this->before_meta;
            }
            return true;
        }
        public function get_var(string $sql) {
            if (str_starts_with($sql, 'html_hash:')) {
                foreach ($GLOBALS['pausatf_test_post_meta'] as $id => $meta) {
                    if (($meta['_pausatf_import_html_sha256'] ?? '') === substr($sql, 10)) {
                        return $id;
                    }
                }
                return null;
            }
            if (str_contains($sql, 'p.post_title =')) {
                return $this->title_date_match;
            }
            if (str_starts_with($sql, 'event_uid:')) {
                return $this->event_ids[substr($sql, 10)] ?? $this->existing_event;
            }
            if (str_contains($sql, 'information_schema.tables')) {
                return $this->engine;
            }
            if (str_contains($sql, '_pausatf_name_normalized')) {
                return $this->name_match;
            }
            return str_contains($sql, '_pausatf_event_uid') || str_contains($sql, '_pausatf_source_url')
                ? $this->existing_event : null;
        }
        public function get_col(string $sql): array {
            if ($this->during_lookup !== null) {
                $hook = $this->during_lookup;
                $this->during_lookup = null;
                $hook();
            }
            if (str_contains($sql, 'grand_prix_events')) {
                return $this->series_ids;
            }
            return (array) $this->get_var($sql);
        }
        public function get_row(string $sql, $output = null): ?array {
            if (!str_contains($sql, 'grand_prix_series')) {
                return null;
            }
            return ['id' => 7, 'place_points' => json_encode(GrandPrixScoring::PA_ROAD_POINTS_A), 'bonus_points' => '{}',
                'divisions' => json_encode(['Open']), 'min_races' => 0, 'max_races' => null, 'drop_worst' => 0];
        }
        public function get_results(string $sql, $output = null): array {
            if (str_contains($sql, 'history_start') && $this->title_date_match) {
                return [['event_id' => $this->title_date_match, 'history_legacy' => get_post_meta($this->title_date_match, '_pausatf_event_date', true)]];
            }
            if (str_contains($sql, 'grand_prix_events')) {
                return array_map(static fn(int $id): array => ['event_id' => $id, 'multiplier' => 1.0,
                    'event_name' => "Event {$id}", 'event_date' => '2026-03-01'], array_keys($this->results));
            }
            if (str_contains($sql, 'pausatf_results')) {
                $rows = [];
                foreach ($this->results as $event_id => $event_rows) {
                    foreach ($event_rows as $row) {
                        $rows[] = $row + ['athlete_id' => null, 'sex' => null, 'event_name' => "Event {$event_id}"];
                    }
                }
                return $rows;
            }
            return [];
        }
        public function delete(string $table, array $where): int|false {
            if ($this->fail_on === 'DELETE') {
                return false;
            }
            if ($table === 'wp_pausatf_results' && isset($where['event_id'])) {
                unset($this->results[(int) $where['event_id']]);
            }
            return 0;
        }
        public function insert(string $table, array $data, $formats = null): int|false {
            if ($this->fail_on === 'INSERT' && ($data['athlete_name'] ?? '') === 'Bea Runner') {
                return false;
            }
            if ($table === 'wp_pausatf_results') {
                $this->results[(int) $data['event_id']][] = $data + ['id' => ++$this->insert_id];
            } elseif ($table === 'wp_pausatf_grand_prix_standings') {
                $this->standings[] = $data;
            }
            return 1;
        }
        public function update(string $table, array $data, array $where, $format = null, $where_format = null): int {
            return 1;
        }
        public function get_charset_collate(): string {
            return '';
        }
    }

    final class ImportActionsTest extends TestCase {
        private const FILES = [
        'includes/class-event-date.php', 'includes/class-listed-sex.php', 'includes/class-placement-time.php',
        'includes/parsers/class-parser-detector.php', 'includes/parsers/class-parser-table.php',
        'includes/parsers/class-parser-pre.php', 'includes/parsers/class-parser-word.php',
        'includes/class-results-importer.php', 'includes/storage/class-results-repository.php',
        'includes/class-canonical-event-service.php', 'includes/class-csv-importer.php',
        'includes/integrations/class-hytek-importer.php', 'includes/integrations/class-runsignup-integration.php',
        'includes/integrations/class-athlinks-integration.php', 'includes/integrations/class-timing-systems.php',
        'includes/integrations/class-ultrasignup-import.php', 'includes/class-grand-prix.php',
        'includes/class-age-grading.php', 'includes/rules/class-usatf-rules-engine.php',
        'includes/rules/class-usatf-age-divisions.php', 'includes/class-ranking-system.php', 'includes/class-webhooks.php',
    ];

        private mixed $previous_wpdb = null;
        private ImportActionsWpdb $db;

        protected function setUp(): void {
            $this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
            $this->db = new ImportActionsWpdb();
            $GLOBALS['wpdb'] = $this->db;
            // GrandPrix instantiates itself on load, so load after $wpdb is in place.
            foreach (self::FILES as $file) {
                require_once dirname(__DIR__) . '/' . $file;
            }
            $GLOBALS['pausatf_test_actions'] = [];
            $GLOBALS['pausatf_test_hooks'] = [];
            $GLOBALS['pausatf_test_inserted_posts'] = [];
            $GLOBALS['pausatf_test_updated_posts'] = [];
            $GLOBALS['pausatf_test_post_meta'] = [];
        }

        protected function tearDown(): void {
            $GLOBALS['wpdb'] = $this->previous_wpdb;
            unset($GLOBALS['pausatf_test_insert_failed'], $GLOBALS['pausatf_test_terms']);
            unset($GLOBALS['count_listener'], $GLOBALS['pausatf_test_update_failed'], $GLOBALS['pausatf_test_forced_status'], $GLOBALS['pausatf_test_post_status']);
            unset($GLOBALS['pausatf_test_updated_posts'], $GLOBALS['pausatf_test_actions'], $GLOBALS['pausatf_test_hooks'], $GLOBALS['pausatf_test_inserted_posts'],
                $GLOBALS['pausatf_test_post_meta'], $GLOBALS['pausatf_test_options']);
        }

        /** @return list<list<mixed>> Arguments of each call to $hook, in order. */
        private function fired(string $hook): array {
            $calls = [];
            foreach ($GLOBALS['pausatf_test_actions'] as $call) {
                if ($call[0] === $hook) {
                    $calls[] = array_slice($call, 1);
                }
            }
            return $calls;
        }

        /** Run the listeners recorded by add_action() for every action fired so far, as WordPress would. */
        private function dispatch(): void {
            foreach ($GLOBALS['pausatf_test_actions'] as $call) {
                foreach ($GLOBALS['pausatf_test_hooks'][$call[0]] ?? [] as [$callback, $accepted]) {
                    $callback(...array_slice($call, 1, $accepted));
                }
            }
        }

        private function table_html(): string {
            return '<html><body><h1>Spring 5K</h1><table><tr><th>Place</th><th>Name</th><th>Time</th></tr>'
                . '<tr><td>1</td><td>Ann Runner</td><td>17:00</td></tr>'
                . '<tr><td>2</td><td>Bea Runner</td><td>17:30</td></tr></table></body></html>';
        }

        public function test_directory_import_reads_only_the_literal_selected_folder(): void {
            $root = sys_get_temp_dir() . '/pausatf-' . bin2hex(random_bytes(8));
            $selected = $root . '/Series [12]';
            $neighbor = $root . '/Series 1';
            $files = [
                $selected . '/RR2026.html' => $this->table_html(),
                $selected . '/index.html' => $this->table_html(),
                $selected . '/bad.html' => 'No results',
                $selected . '/.hidden.html' => $this->table_html(),
                $neighbor . '/Other.html' => str_replace('Spring', 'Winter', $this->table_html()),
            ];
            mkdir($root, 0700);
            try {
                mkdir($selected);
                mkdir($neighbor);
                foreach ($files as $path => $html) {
                    file_put_contents($path, $html);
                }
                $batch = (new ResultsImporter())->import_from_directory($selected);
                self::assertSame(3, $batch['total_files']);
                self::assertSame(1, $batch['successful']);
                self::assertSame(1, $batch['failed']);
                self::assertSame(1, $batch['skipped']);
                self::assertArrayNotHasKey('error', $batch);
                self::assertSame('Spring 5K', $batch['details']['RR2026.html']['event_name']);
                self::assertCount(1, $GLOBALS['pausatf_test_inserted_posts']);
                $source = $GLOBALS['pausatf_test_inserted_posts'][0]['meta_input']['_pausatf_source_file'];
                self::assertSame($selected . '/RR2026.html', $source);
            } finally {
                foreach (array_keys($files) as $path) {
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
                rmdir($selected);
                rmdir($neighbor);
                rmdir($root);
            }
        }

        public function test_directory_import_keeps_the_cli_execution_limit(): void {
            $root = sys_get_temp_dir() . '/pausatf-' . bin2hex(random_bytes(8));
            $original = ini_get('max_execution_time');
            mkdir($root, 0700);
            try {
                file_put_contents($root . '/race.html', $this->table_html());
                $batch = (new ResultsImporter())->import_from_directory($root);
                self::assertSame(1, $batch['successful']);
                self::assertSame($original, ini_get('max_execution_time'));
            } finally {
                if (is_file($root . '/race.html')) {
                    unlink($root . '/race.html');
                }
                rmdir($root);
            }
        }

        public function test_directory_import_distinguishes_unavailable_and_empty_folders(): void {
            $importer = new ResultsImporter();
            $folder = sys_get_temp_dir() . '/pausatf-' . bin2hex(random_bytes(8));
            $missing = $importer->import_from_directory($folder);
            self::assertNotEmpty($missing['error']);
            self::assertSame(0, $missing['total_files']);
            mkdir($folder, 0700);
            try {
                self::assertFalse($importer->import_from_file($folder)['success']);
                self::assertSame(
                    ['total_files' => 0, 'successful' => 0, 'failed' => 0, 'skipped' => 0, 'details' => []],
                    $importer->import_from_directory($folder)
                );
                self::assertSame([], $GLOBALS['pausatf_test_inserted_posts']);
            } finally {
                rmdir($folder);
            }
        }

        public function test_html_import_recomputes_grand_prix_standings(): void {
            $grand_prix = new GrandPrix();
            $this->db->series_ids = [7];

            $result = (new ResultsImporter())->import_from_html($this->table_html(), ['source_url' => 'https://example.test/a.html']);

            self::assertTrue($result['success']);
            self::assertSame([[$result['event_id'], 2]], $this->fired('pausatf_results_imported'));
            self::assertSame([], $this->db->standings);

            $this->dispatch();

            self::assertSame(['Ann Runner', 'Bea Runner'], array_column($this->db->standings, 'athlete_name'));
            self::assertSame(100.0, (float) $this->db->standings[0]['total_points']);
        }

        public function test_legacy_standings_refresh_when_a_place_is_cleared_and_restored(): void {
            $grand_prix = new GrandPrix();
            $listeners = array_column($GLOBALS['pausatf_test_hooks']['pausatf_result_corrected'] ?? [], 0);
            self::assertContains([$grand_prix, 'update_standings_for_event'], $listeners);
            $this->db->series_ids = [7];
            $row = ['event_id' => 42, 'athlete_name' => 'Ann Runner', 'division' => 'Open', 'time_display' => '17:00'];
            foreach ([null, 1] as $place) {
                $this->db->results[42] = [$row + ['place' => $place]];
                $this->db->standings = [];
                $GLOBALS['pausatf_test_actions'] = [];
                do_action('pausatf_result_corrected', 42, 7);
                $this->dispatch();
                self::assertCount(1, $this->db->standings);
                self::assertSame($place === null ? 0.0 : 100.0, (float) $this->db->standings[0]['total_points']);
            }
        }

        public function test_importers_generate_the_same_uid_for_a_new_source(): void {
            $source = ['source_url' => 'https://example.org/Spring', 'source_file' => 'other.html'];
            (new ResultsImporter())->import_from_html($this->table_html(), $source);
            $parsed = new \PAUSATF\Results\Parsers\ParsedResults();
            $parsed->event_name = 'Spring 5K';
            (new \PAUSATF\Results\Storage\ResultsRepository())->store_event($parsed, $source);

            $expected = 'legacy-' . hash('sha256', 'https://example.org/spring');
            self::assertCount(2, $GLOBALS['pausatf_test_inserted_posts']);
            foreach ($GLOBALS['pausatf_test_inserted_posts'] as $post) {
                self::assertSame($expected, $post['meta_input']['_pausatf_event_uid']);
            }
        }

        public function test_html_import_retains_supplied_uid_and_rejects_ambiguous_values(): void {
            $importer = new ResultsImporter();
            foreach (['', '   ', ['spring']] as $invalid) {
                self::assertFalse($importer->import_from_html($this->table_html(), ['event_uid' => $invalid])['success']);
            }
            self::assertSame([], $GLOBALS['pausatf_test_inserted_posts']);
            $source = ['event_uid' => 'spring-2026'];
            $first = $importer->import_from_html($this->table_html(), $source);
            self::assertTrue($first['success']);
            $id = $first['event_id'];
            $stored = get_post_meta($id, '_pausatf_event_uid', true);
            self::assertSame($source['event_uid'], $stored);
            $this->db->event_ids[$stored] = $id;
            $retry = $importer->import_from_html($this->table_html(), $source);
            self::assertTrue($retry['success']);
            self::assertSame($id, $retry['event_id']);
            foreach ([1, 'false'] as $flag) {
                $invalid = ['event_id' => $id, 'event_uid' => ['spring'], 'results_only' => $flag];
                self::assertFalse($importer->import_from_html($this->table_html(), $invalid)['success']);
            }
            $wrong = ['event_id' => $id, 'event_uid' => 'different'];
            self::assertFalse($importer->import_from_html($this->table_html(), $wrong)['success']);
            self::assertCount(1, $GLOBALS['pausatf_test_inserted_posts']);
        }

        public function test_repository_only_announces_successful_event_writes(): void {
            $parsed = new \PAUSATF\Results\Parsers\ParsedResults();
            $parsed->event_name = 'Spring 5K';
            $repository = new ResultsRepository();
            $source = ['event_uid' => 'spring'];

            $GLOBALS['pausatf_test_insert_failed'] = true;
            $error = $repository->store_event($parsed, $source);
            self::assertInstanceOf(\WP_Error::class, $error);
            self::assertSame('insert_failed', $error->get_error_code());
            self::assertSame([], $this->fired('pausatf_event_created'));
            self::assertSame([], $this->fired('pausatf_set_event_taxonomies'));
            self::assertSame([], $this->db->locks);

            unset($GLOBALS['pausatf_test_insert_failed']);
            $id = $repository->store_event($parsed, $source);
            self::assertIsInt($id);
            self::assertSame([[$id, $parsed, $source]], $this->fired('pausatf_event_created'));
            $this->db->event_ids['spring'] = $id;
            $GLOBALS['pausatf_test_update_failed'] = true;
            $error = $repository->store_event($parsed, $source);
            self::assertInstanceOf(\WP_Error::class, $error);
            self::assertSame('update_failed', $error->get_error_code());
            self::assertSame([], $this->fired('pausatf_event_updated'));
            self::assertCount(1, $this->fired('pausatf_set_event_taxonomies'));
            self::assertSame([], $this->db->locks);

            unset($GLOBALS['pausatf_test_update_failed']);
            self::assertSame($id, $repository->store_event($parsed, $source));
            self::assertSame([[$id, $parsed, $source]], $this->fired('pausatf_event_updated'));
            self::assertCount(2, $this->fired('pausatf_set_event_taxonomies'));
        }

        public function test_repository_assigns_only_the_printed_competition_year(): void {
            $parsed = new \PAUSATF\Results\Parsers\ParsedResults();
            $parsed->event_name = 'Winter 10K';
            $repository = new ResultsRepository();
            $invalid = ['unconfirmed', '2026-02-29', '2026-02', 'February 2026', '2026-12-31 +1 day'];
            foreach ([...$invalid, '2026-12-31T23:30:00-08:00', '1970-01-01'] as $date) {
                $parsed->event_date = $date;
                $id = $repository->store_event($parsed);
                if (in_array($date, $invalid, true)) {
                    self::assertInstanceOf(\WP_Error::class, $id);
                    self::assertSame([], $GLOBALS['pausatf_test_inserted_posts']);
                    self::assertSame([], $this->fired('pausatf_event_created'));
                    continue;
                }
                self::assertIsInt($id);
                self::assertSame([crc32(substr($date, 0, 4))], wp_get_object_terms($id, 'pausatf_season'));
            }
        }

        public function test_repository_recognizes_an_old_uid_without_replacing_it(): void {
            $old = 'legacy-1a909e63f36f4cdc3b38d80180ea18ea';
            $this->db->event_ids[$old] = 42;
            $GLOBALS['pausatf_test_post_meta'][42]['_pausatf_event_uid'] = $old;
            $parsed = new \PAUSATF\Results\Parsers\ParsedResults();
            $parsed->event_name = 'Spring 5K';
            $repository = new \PAUSATF\Results\Storage\ResultsRepository();

            self::assertSame(42, $repository->store_event($parsed, ['source_file' => 'Spring.html']));
            self::assertArrayNotHasKey('_pausatf_event_uid', $GLOBALS['pausatf_test_updated_posts'][0]['meta_input']);

            $result = (new ResultsImporter())->import_from_html($this->table_html(), ['source_file' => 'Spring.html']);
            self::assertNotSame(42, $result['event_id'], 'An upload basename alone cannot identify a race.');
        }

        public function test_html_import_recovers_an_old_url_uid_without_source_metadata(): void {
            $old = 'legacy-bfb28842e24ba4e4b50ae6757af51133';
            $this->db->event_ids[$old] = 42;
            $GLOBALS['pausatf_test_post_meta'][42]['_pausatf_event_uid'] = $old;
            $result = (new ResultsImporter())->import_from_html($this->table_html(), ['source_url' => 'https://example.org/Spring']);
            self::assertSame(42, $result['event_id']);
            self::assertArrayNotHasKey('_pausatf_event_uid', $GLOBALS['pausatf_test_updated_posts'][0]['meta_input']);
            self::assertSame([], $GLOBALS['pausatf_test_inserted_posts']);
        }

        public function test_background_import_requires_a_complete_timed_field(): void {
            $importer = new ResultsImporter();
            $options = ['source_url' => 'https://example.test/results.html', 'background' => true];
            $page = str_replace('</h1>', '</h1><p>March 1, 2026</p>', $this->table_html());
            $heading = '<tr><td>Place</td><td>Name</td><td>Time</td></tr>';
            foreach ([
                'impossible date' => str_replace('March 1', 'February 30', $page),
                'event column' => str_replace(
                    ['Time</th>', '17:00</td>', '17:30</td>'],
                    ['Time</th><th>Event</th>', '17:00</td><td>5K</td>', '17:30</td><td>10K</td>'],
                    $page
                ),
                'entry sheet' => str_replace('<th>Time</th>', '<th>Bib</th>', $page),
                'heading' => str_replace('</table>', $heading . '</table>', $page),
                'missing clock' => str_replace('17:30', '', $page),
                'invalid clock' => str_replace('17:30', '17:72', $page),
                'duplicate row' => str_replace(['Bea', '17:30', '>2<'], ['Ann', '17:00', '>1<'], $page),
                'undated' => $this->table_html(),
            ] as $case => $invalid) {
                self::assertFalse($importer->import_from_html($invalid, $options)['success'], $case);
            }
            self::assertEmpty($GLOBALS['pausatf_test_inserted_posts']);
            $complete = str_replace('17:30', 'DNF', $page);
            $saved = $importer->import_from_html($complete, $options);
            self::assertTrue($saved['success']);
            self::assertSame(2, $saved['records_imported']);
        }

        public function test_older_uid_and_repository_file_are_reserved_during_first_lookup(): void {
            $source = 'https://example.test/Spring.html';
            $nested = null;
            $this->db->during_lookup = static function () use (&$nested): void {
                $nested = (new CanonicalEventService())->import([
                    'event_uid' => 'legacy-e315913fe00e0fd5fa6f1bdb48c31273', 'name' => 'Spring',
                ]);
            };
            $answer = (new ResultsImporter())->import_from_html($this->table_html(), ['source_url' => $source]);
            self::assertTrue($answer['success']);
            self::assertInstanceOf(\WP_Error::class, $nested);
            self::assertSame('import_busy', $nested->get_error_code());

            $parsed = new \PAUSATF\Results\Parsers\ParsedResults();
            $parsed->event_name = 'Winter';
            $repo = new ResultsRepository();
            $this->db->during_lookup = static function () use ($repo, $parsed, &$nested): void {
                $nested = $repo->store_event($parsed, ['event_uid' => 'alternative', 'source_file' => 'winter.html']);
            };
            self::assertIsInt($repo->store_event($parsed, ['event_uid' => 'winter', 'source_file' => 'winter.html']));
            self::assertInstanceOf(\WP_Error::class, $nested);
            self::assertSame('import_busy', $nested->get_error_code());
            self::assertSame([], $this->db->locks);
        }

        #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
        #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
        public function test_site_local_day_protects_title_lookup_across_writers_and_collations(): void {
            require __DIR__ . '/fixtures/import-site-date.php';
            $nested = null;
            $this->db->during_lookup = static function () use (&$nested): void {
                $source = new \PAUSATF\Results\Parsers\ParsedResults();
                $source->event_name = 'Cafe 5K';
                $source->event_date = '2025-04-30';
                $nested = (new ResultsRepository())->store_event($source, ['source_file' => 'results.html']);
            };
            $answer = (new CanonicalEventService())->import([
                'name' => 'Café 5K', 'startDate' => '2025-05-01T01:00:00Z', 'event_uid' => 'new-cafe',
            ]);
            self::assertIsArray($answer);
            self::assertInstanceOf(\WP_Error::class, $nested);
            self::assertSame('import_busy', $nested->get_error_code());
            self::assertSame([], $this->db->locks);
        }

        public function test_equivalent_dates_and_source_files_block_other_writers(): void {
            $parsed = new \PAUSATF\Results\Parsers\ParsedResults();
            $parsed->event_name = 'Same day';
            $parsed->event_date = 'April 8, 2001';
            $repo = new ResultsRepository();
            $nested = null;
            $this->db->during_lookup = static function () use (&$nested): void {
                $nested = (new CanonicalEventService())->import([
                    'name' => 'Same day', 'date' => '2001-04-08', 'event_uid' => 'other',
                ]);
            };
            self::assertIsInt($repo->store_event($parsed, ['event_uid' => 'same-day']));
            self::assertInstanceOf(\WP_Error::class, $nested);
            self::assertSame('import_busy', $nested->get_error_code());

            $this->db->during_lookup = static function () use ($repo, $parsed, &$nested): void {
                $nested = $repo->store_event($parsed, ['event_uid' => 'alternate', 'source_file' => 'spring.html']);
            };
            $result = (new ResultsImporter())->import_from_html($this->table_html(), ['source_file' => 'spring.html']);
            self::assertTrue($result['success']);
            self::assertInstanceOf(\WP_Error::class, $nested);
            self::assertSame('import_busy', $nested->get_error_code());
            self::assertSame([], $this->db->locks);
        }

        #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
        #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
        public function test_count_listener_cannot_redirect_publication_after_commit(): void {
            foreach (['site', 'connection', 'released'] as $reason) {
                $GLOBALS['count_listener'] = function () use ($reason): void {
                    if ($reason === 'site') {
                        $this->db->posts = 'wp_2_posts';
                    } elseif ($reason === 'connection') {
                        $this->db->dbh = new ImportActionsWpdb();
                    } else {
                        $this->db->locks = [];
                    }
                };
                $html = str_replace('Spring 5K', $reason, $this->table_html());
                $answer = (new ResultsImporter())->import_from_html($html);
                self::assertFalse($answer['success'], $reason);
                self::assertStringContainsString('saved', $answer['error']);
                self::assertSame([], $this->db->locks);
                self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
                self::assertSame([], $this->fired('pausatf_results_imported'));
                $this->db->posts = 'wp_posts';
                $this->db->dbh = $this->db;
            }
        }

        #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
        #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
        public function test_new_imports_preserve_a_withdrawal_after_the_rows_commit(): void {
            foreach (['manual', 'canonical'] as $type) {
                $withdrawn = null;
                $GLOBALS['count_listener'] = static function ($id) use (&$withdrawn): void {
                    $withdrawn = $id;
                    $GLOBALS['pausatf_test_post_status'][$id] = 'private';
                };
                if ($type === 'manual') {
                    self::assertFalse((new ResultsImporter())->import_from_html($this->table_html())['success']);
                } else {
                    $answer = (new CanonicalEventService())->import([
                        'event_uid' => 'withdrawn', 'name' => 'Withdrawn race', 'results' => [['athlete_name' => 'Ann']],
                    ], true);
                    self::assertInstanceOf(\WP_Error::class, $answer);
                }
                self::assertSame('private', get_post_status($withdrawn));
                self::assertSame('publish', get_post_meta($withdrawn, '_pausatf_pending_result_update', true)['requested_status']);
                self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
                self::assertSame([], $this->fired('pausatf_results_imported'));
                self::assertSame([], $this->db->locks);
            }
        }

        public function test_lookup_exception_releases_all_reservations(): void {
            $this->db->during_lookup = static fn() => throw new \RuntimeException('Stopped lookup');
            try {
                (new ResultsImporter())->import_from_html($this->table_html(), ['source_url' => 'https://example.test/spring']);
                self::fail('The lookup exception was swallowed.');
            } catch (\RuntimeException $error) {
                self::assertSame('Stopped lookup', $error->getMessage());
            }
            self::assertSame([], $this->db->locks);
            self::assertSame([], $GLOBALS['pausatf_test_inserted_posts']);
        }

        public function test_overlapping_first_imports_cannot_create_duplicate_sources(): void {
            $importer = new ResultsImporter();
            $html = $this->table_html();
            $url = ['source_url' => 'https://example.test/2005/a.html'];
            $other = ['source_url' => 'https://example.test/2004/2005/a.html'];
            $nested = [];
            $this->db->during_lookup = static function () use ($importer, $html, $url, $other, &$nested): void {
                $nested[] = $importer->import_from_html(str_replace('17:30', '17:31', $html), $url);
                $nested[] = $importer->import_from_html($html, $other);
                $nested[] = $importer->import_from_html(str_replace('17:30', '17:32', $html), $other);
            };
            $first = $importer->import_from_html($html, $url);
            self::assertTrue($first['success']);
            self::assertSame([false, false, true], array_column($nested, 'success'));
            self::assertCount(2, $GLOBALS['pausatf_test_inserted_posts']);
            self::assertSame([], $this->db->locks);
        }

        public function test_canonical_and_repository_writers_coordinate_before_any_post_exists(): void {
            $service = new CanonicalEventService();
            $record = ['event_uid' => 'new-race', 'name' => 'Winter'];
            $nested = [];
            $this->db->during_lookup = static function () use ($service, $record, &$nested): void {
                $nested[] = $service->import($record);
                $parsed = new \PAUSATF\Results\Parsers\ParsedResults();
                $parsed->event_name = 'Winter';
                $nested[] = (new ResultsRepository())->store_event($parsed, ['event_uid' => 'new-race']);
            };
            self::assertSame(100, $service->import($record, true)['event_id']);
            self::assertCount(2, $nested);
            foreach ($nested as $result) {
                self::assertInstanceOf(\WP_Error::class, $result);
                self::assertSame('import_busy', $result->get_error_code());
            }
            self::assertCount(1, $GLOBALS['pausatf_test_inserted_posts']);
            self::assertSame([], $this->db->locks);
        }

        public function test_contention_or_connection_change_releases_partial_locks_and_stops_the_write(): void {
            $importer = new ResultsImporter();
            $source = ['source_url' => 'https://example.test/winter.html'];
            foreach (['second_lock', 'lock_exception', 'lost_lock', 'reconnect'] as $reason) {
                $this->db->fail_on = $reason;
                $this->db->attempts = 0;
                $this->db->during_lookup = function () use ($reason): void {
                    if ($reason === 'reconnect') {
                        $this->db->dbh = new ImportActionsWpdb();
                    }
                    if ($reason === 'lost_lock') {
                        $this->db->locks = [];
                    }
                };
                $answer = $importer->import_from_html($this->table_html(), $source);
                self::assertFalse($answer['success'], $reason);
                self::assertSame([], $this->db->locks);
                self::assertSame([], $GLOBALS['pausatf_test_inserted_posts']);
                self::assertSame([], $this->db->results);
                $this->db->dbh = $this->db;
            }
            $this->db->fail_on = null;
            self::assertTrue($importer->import_from_html($this->table_html(), $source)['success']);
            self::assertSame([], $this->db->locks);
        }

        public function test_retry_does_not_clear_pending_publication_while_the_event_is_still_a_draft(): void {
            $importer = new ResultsImporter();
            $source = ['source_url' => 'https://example.test/staged.html'];
            $GLOBALS['pausatf_test_update_failed'] = true;
            self::assertFalse($importer->import_from_html($this->table_html(), $source)['success']);
            unset($GLOBALS['pausatf_test_update_failed']);
            $this->db->existing_event = 100;
            $pending = get_post_meta(100, '_pausatf_pending_result_update', true);
            self::assertSame('publish', $pending['requested_status']);
            self::assertFalse($importer->import_from_html($this->table_html(), $source)['success']);
            self::assertSame($pending, get_post_meta(100, '_pausatf_pending_result_update', true));
            self::assertSame([], $this->fired('pausatf_results_imported'));
            $GLOBALS['pausatf_test_post_status'][100] = 'publish';
            self::assertTrue($importer->import_from_html($this->table_html(), $source)['success']);
            self::assertSame('', get_post_meta(100, '_pausatf_pending_result_update', true));
        }

        public function test_repository_preserves_private_sources_and_rejects_uid_changes_and_failed_reads(): void {
            $this->existing_results();
            $GLOBALS['pausatf_test_post_status'][42] = 'private';
            $GLOBALS['pausatf_test_post_meta'][42] += [
                '_pausatf_event_uid' => 'original', '_pausatf_source_url' => 'https://example.test/race.html',
                '_pausatf_event_date' => '1999-10-23',
            ];
            $parsed = new \PAUSATF\Results\Parsers\ParsedResults();
            $parsed->event_name = 'Autumn';
            $repository = new ResultsRepository();
            self::assertInstanceOf(\WP_Error::class, $repository->store_event($parsed, [
                'event_uid' => 'different', 'source_url' => 'https://example.test/race.html',
            ]));
            $this->db->fail_on = 'metadata';
            self::assertFalse((new ResultsImporter())->import_from_html($this->table_html(), [
                'source_url' => 'https://example.test/race.html',
            ])['success']);
            $this->db->fail_on = null;
            self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
            self::assertSame(42, $repository->store_event($parsed, ['event_uid' => 'original']));
            self::assertSame('private', get_post_status(42));
            self::assertArrayNotHasKey('post_status', $GLOBALS['pausatf_test_updated_posts'][0]);
            $meta = $GLOBALS['pausatf_test_updated_posts'][0]['meta_input'];
            self::assertArrayNotHasKey('_pausatf_source_url', $meta);
            self::assertArrayNotHasKey('_pausatf_event_date', $meta);
            $GLOBALS['pausatf_test_post_status'][42] = 'trash';
            self::assertInstanceOf(\WP_Error::class, $repository->store_event($parsed, ['event_uid' => 'original']));
        }

        public function test_html_replacement_keeps_visibility_and_missing_event_fields(): void {
            $this->existing_results();
            $GLOBALS['pausatf_test_post_status'][42] = 'private';
            $saved = [
                '_pausatf_event_date' => '1999-10-23', '_pausatf_event_location' => 'Auburn',
                '_pausatf_source_file' => 'spring.html', '_pausatf_source_url' => 'https://example.test/a.html',
                '_pausatf_event_uid' => 'reviewed-1999',
            ];
            $GLOBALS['pausatf_test_post_meta'][42] += $saved;
            $result = (new ResultsImporter())->import_from_html($this->table_html(), ['source_url' => $saved['_pausatf_source_url']]);
            self::assertTrue($result['success']);
            self::assertSame(42, $result['event_id']);
            self::assertSame('private', get_post_status(42));
            self::assertArrayNotHasKey('post_status', $GLOBALS['pausatf_test_updated_posts'][0]);
            $meta = $GLOBALS['pausatf_test_updated_posts'][0]['meta_input'];
            foreach ($saved as $key => $value) {
                self::assertSame($value, ($meta + $saved)[$key]);
            }
            self::assertSame(hash('sha256', $this->table_html()), $meta['_pausatf_import_html_sha256']);
        }

        public function test_identical_url_mirror_requires_review_without_merging_events(): void {
            $importer = new ResultsImporter();
            $html = $this->table_html();
            $first = $importer->import_from_html($html, ['source_url' => 'https://example.test/2005/a.html']);
            self::assertTrue($first['success']);
            $before = $this->db->results;
            $mirror = ['source_url' => 'https://example.test/2004/2005/a.html'];
            foreach ([false, true] as $background) {
                $result = $importer->import_from_html($html, $mirror + ['background' => $background]);
                self::assertFalse($result['success']);
            }
            self::assertCount(1, $GLOBALS['pausatf_test_inserted_posts']);
            self::assertCount(1, $GLOBALS['pausatf_test_updated_posts']);
            self::assertSame($before, $this->db->results);
        }

        public function test_conflicts_and_lookup_failures_leave_original_results_untouched(): void {
            $original = $this->existing_results();
            $importer = new ResultsImporter();
            $options = ['source_url' => 'https://example.test/a.html'];
            $html = str_replace('</h1>', '</h1><p>March 1, 2026</p>', $this->table_html());
            $this->db->title_date_match = 99;
            $GLOBALS['pausatf_test_post_meta'][99]['_pausatf_event_date'] = '2026-03-01';
            self::assertFalse($importer->import_from_html($html, $options)['success']);
            $this->db->title_date_match = null;
            $GLOBALS['pausatf_test_post_meta'][42]['_pausatf_source_url'] = 'https://example.test/A.html';
            self::assertFalse($importer->import_from_html($html, $options)['success']);
            unset($GLOBALS['pausatf_test_post_meta'][42]['_pausatf_source_url']);
            $GLOBALS['pausatf_test_post_meta'][42]['_pausatf_event_date'] = '1999-10-23';
            self::assertFalse($importer->import_from_html($html, $options)['success']);
            $GLOBALS['pausatf_test_post_status'][42] = 'trash';
            self::assertFalse($importer->import_from_html($this->table_html(), $options)['success']);
            $this->db->existing_event = null;
            $this->db->last_error = 'lookup failed';
            self::assertFalse($importer->import_from_html($html, $options)['success']);
            $record = ['event_uid' => 'unavailable', 'name' => 'Winter 5K'];
            self::assertInstanceOf(\WP_Error::class, (new CanonicalEventService())->import($record));
            self::assertSame($original, $this->db->results);
            self::assertSame([], $GLOBALS['pausatf_test_inserted_posts']);
            self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
            self::assertSame([], $this->fired('pausatf_results_imported'));
        }

        public function test_background_import_never_replaces_a_source_or_title_date_match(): void {
            $importer = new ResultsImporter();
            $html = str_replace('</h1>', '</h1><p>March 1, 2026</p>', $this->table_html());
            $first = $importer->import_from_html($html, ['source_url' => 'https://example.test/a.html', 'background' => true]);
            self::assertTrue($first['success']);
            $id = $first['event_id'];
            $before = $this->db->results;
            $updated = $GLOBALS['pausatf_test_updated_posts'];
            $this->db->title_date_match = $id;
            $second = $importer->import_from_html($html, ['source_url' => 'https://example.test/b.html', 'background' => true]);
            self::assertFalse($second['success']);

            $this->db->title_date_match = null;
            $this->db->existing_event = $id;
            $GLOBALS['pausatf_test_post_status'][$id] = 'private';
            $withdrawn = $importer->import_from_html($html, ['source_url' => 'https://example.test/a.html', 'background' => true]);
            self::assertFalse($withdrawn['success']);
            $this->db->existing_event = null;
            $this->db->last_error = 'fixture failure';
            self::assertFalse($importer->import_from_html($html, ['source_url' => 'https://example.test/c.html', 'background' => true])['success']);
            self::assertSame($before, $this->db->results);
            self::assertSame($updated, $GLOBALS['pausatf_test_updated_posts']);
            self::assertCount(1, $GLOBALS['pausatf_test_inserted_posts']);
            self::assertSame([[$id, 2]], $this->fired('pausatf_results_imported'));
        }

        public function test_failed_parse_fires_nothing(): void {
            (new ResultsImporter())->import_from_html('<html><body><p>No results here.</p></body></html>');

            self::assertSame([], $this->fired('pausatf_results_imported'));
        }

        public function test_canonical_bad_or_omitted_source_does_not_clear_the_url(): void {
            $this->existing_results();
            $url = 'https://example.test/Spring%20Race.html';
            $GLOBALS['pausatf_test_post_meta'][42]['_pausatf_source_url'] = $url;
            $record = ['event_uid' => 'spring', 'name' => 'Spring'];
            $service = new CanonicalEventService();
            $omitted = [[], ['source_url' => 'ftp://example.test/unsupported'], ['source_url' => '/missing.html'],
                ['source_url' => '//example.test/relative'], ['source_url' => 'https:/missing-host']];
            foreach ($omitted as $index => $extra) {
                self::assertSame(42, $service->import($record + $extra)['event_id']);
                self::assertArrayNotHasKey('_pausatf_source_url', $GLOBALS['pausatf_test_updated_posts'][$index]['meta_input']);
            }
            self::assertSame(42, $service->import($record + ['source_url' => $url])['event_id']);
            self::assertSame($url, $GLOBALS['pausatf_test_updated_posts'][count($omitted)]['meta_input']['_pausatf_source_url']);
        }

        public function test_partial_reimport_does_not_replace_public_links_with_labels_or_empty_values(): void {
            $this->existing_results();
            $service = new CanonicalEventService();
            $record = ['event_uid' => 'spring', 'name' => 'Spring'];
            $links = ['_pausatf_map_url', '_pausatf_registration_url', '_pausatf_organizer_url'];
            foreach ([[], ['location' => ['hasMap' => []], 'registration_url' => 'Closed', 'organizer' => ['url' => 'https:/bad']]] as $i => $extra) {
                self::assertSame(42, $service->import($record + $extra)['event_id']);
                foreach ($links as $key) {
                    self::assertArrayNotHasKey($key, $GLOBALS['pausatf_test_updated_posts'][$i]['meta_input']);
                }
            }
            self::assertSame('closed', $GLOBALS['pausatf_test_updated_posts'][1]['meta_input']['_pausatf_registration_status']);
            $url = '/Winter%205K?entry=1%2B2';
            self::assertSame(42, $service->import($record + ['registration_url' => $url])['event_id']);
            self::assertSame($url, $GLOBALS['pausatf_test_updated_posts'][2]['meta_input']['_pausatf_registration_url']);
        }

        public function test_changed_venue_needs_a_replacement_for_a_saved_map(): void {
            $before = $this->existing_results();
            $GLOBALS['pausatf_test_post_meta'][42] += [
                '_pausatf_venue_name' => 'North Park',
                '_pausatf_map_url' => '/north',
            ];
            $record = ['event_uid' => 'spring', 'name' => 'Spring', 'location' => ['name' => 'South Park']];
            $service = new CanonicalEventService();
            self::assertSame('map_conflict', $service->import($record)->get_error_code());
            self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
            self::assertSame($before, $this->db->results);
            $record['location']['hasMap'] = '/south';
            self::assertSame(42, $service->import($record)['event_id']);
            self::assertSame('/south', $GLOBALS['pausatf_test_updated_posts'][0]['meta_input']['_pausatf_map_url']);
        }

        #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
        #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
        public function test_partial_calendar_updates_keep_local_times_until_the_race_moves(): void {
            require __DIR__ . '/fixtures/import-site-date.php';
            $this->existing_results();
            $GLOBALS['pausatf_test_post_meta'][42] += [
                '_pausatf_event_date' => '2026-04-06',
                '_pausatf_start_datetime' => '2026-04-06T01:00:00Z',
                '_pausatf_end_datetime' => '2026-04-06T02:00:00Z',
                '_pausatf_event_start' => '2026-04-05 18:00:00',
                '_pausatf_event_end' => '2026-04-05 19:00:00',
                '_pausatf_event_timezone' => 'America/Los_Angeles',
            ];
            $record = ['event_uid' => 'spring', 'name' => 'Spring', 'registration_url' => 'Sold Out'];
            $service = new CanonicalEventService();
            self::assertSame(42, $service->import($record + ['date' => '2026-04-05'])['event_id']);
            $meta = $GLOBALS['pausatf_test_updated_posts'][0]['meta_input'];
            foreach (['_pausatf_event_start', '_pausatf_event_end', '_pausatf_event_state', '_pausatf_event_all_day'] as $key) {
                self::assertArrayNotHasKey($key, $meta);
            }
            self::assertSame('sold out', $meta['_pausatf_registration_status']);
            $service->import($record + ['eventStatus' => 'https://schema.org/EventCancelled']);
            self::assertSame('cancelled', $GLOBALS['pausatf_test_updated_posts'][1]['meta_input']['_pausatf_event_state']);
            $service->import($record + ['date' => '2026-04-06']);
            $moved = $GLOBALS['pausatf_test_updated_posts'][2]['meta_input'];
            self::assertSame('', $moved['_pausatf_start_datetime']);
            self::assertSame('', $moved['_pausatf_end_datetime']);
            self::assertSame('2026-04-06 00:00:00', $moved['_pausatf_event_start']);
            $service->import($record + ['startDate' => '2026-04-06T03:00:00Z']);
            $later = $GLOBALS['pausatf_test_updated_posts'][3]['meta_input'];
            self::assertSame('', $later['_pausatf_end_datetime']);
            self::assertSame('', $later['_pausatf_event_end']);
            $service->import($record + ['endDate' => '2026-04-06T03:00:00Z']);
            self::assertSame('2026-04-05 20:00:00', $GLOBALS['pausatf_test_updated_posts'][4]['meta_input']['_pausatf_event_end']);
            $bad = $service->import($record + ['endDate' => '2026-04-06T00:59:00Z']);
            self::assertSame('invalid_date', $bad->get_error_code());
            self::assertCount(5, $GLOBALS['pausatf_test_updated_posts']);
            $service->import($record + ['startDate' => '2026-04-06T01:00:00Z', 'endDate' => '2026-04-06T04:00:00Z']);
            self::assertSame('2026-04-05 21:00:00', $GLOBALS['pausatf_test_updated_posts'][5]['meta_input']['_pausatf_event_end']);
            $service->import($record + ['startDate' => '2026-04-05T18:00:00-07:00']);
            $repeat = $GLOBALS['pausatf_test_updated_posts'][6]['meta_input'];
            self::assertArrayNotHasKey('_pausatf_end_datetime', $repeat);
            self::assertArrayNotHasKey('_pausatf_event_end', $repeat);
            $GLOBALS['pausatf_test_post_meta'][42]['_pausatf_event_timezone'] = 'America/New_York';
            $GLOBALS['pausatf_test_post_meta'][42]['_pausatf_event_start'] = '2026-04-05 21:00:00';
            $GLOBALS['pausatf_test_post_meta'][42]['_pausatf_event_end'] = '2026-04-05 22:00:00';
            $service->import($record + ['startDate' => '2026-04-05T21:00:00-04:00', 'endDate' => '2026-04-06T03:00:00Z']);
            $east = $GLOBALS['pausatf_test_updated_posts'][7]['meta_input'];
            self::assertArrayNotHasKey('_pausatf_event_timezone', $east);
            self::assertArrayNotHasKey('_pausatf_event_start', $east);
            self::assertSame('2026-04-05 23:00:00', $east['_pausatf_event_end']);
        }

        #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
        #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
        public function test_finish_validation_uses_the_offset_during_the_repeated_hour(): void {
            require __DIR__ . '/fixtures/import-site-date.php';
            $this->existing_results();
            $GLOBALS['pausatf_test_post_meta'][42] += [
                '_pausatf_start_datetime' => '2026-11-01T09:30:00Z',
                '_pausatf_event_start' => '2026-11-01 01:30:00',
                '_pausatf_event_timezone' => 'America/Los_Angeles',
            ];
            $service = new CanonicalEventService();
            $record = ['event_uid' => 'fall', 'name' => 'Fall', 'endDate' => '2026-11-01T09:10:00Z'];
            self::assertSame('invalid_date', $service->import($record)->get_error_code());
            self::assertSame('invalid_date', $service->import($record + ['startDate' => '2026-11-01T09:30:00Z'])->get_error_code());
            self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
        }

        public function test_organizer_change_cannot_reuse_the_previous_clubs_link(): void {
            $this->existing_results();
            $GLOBALS['pausatf_test_post_meta'][42] += [
                '_pausatf_organizer_name' => 'Spring Club',
                '_pausatf_organizer_url' => 'https://example.test/spring',
            ];
            $record = ['event_uid' => 'spring', 'name' => 'Spring'];
            $service = new CanonicalEventService();
            $error = $service->import($record + ['organizer' => 'Autumn Club']);
            self::assertInstanceOf(\WP_Error::class, $error);
            self::assertSame('organizer_conflict', $error->get_error_code());
            self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
            self::assertSame(42, $service->import($record + ['organizer' => 'Spring Club'])['event_id']);
            $organizer = ['name' => 'Autumn Club', 'url' => 'https://example.test/autumn'];
            self::assertSame(42, $service->import($record + ['organizer' => $organizer])['event_id']);
            self::assertSame($organizer['url'], $GLOBALS['pausatf_test_updated_posts'][1]['meta_input']['_pausatf_organizer_url']);
        }

        public function test_event_links_do_not_publish_user_information(): void {
            $url = 'https://runner@example.test/path';
            $service = new CanonicalEventService();
            $service->import(['event_uid' => 'spring', 'name' => 'Spring', 'source_url' => $url,
                'registration_url' => $url, 'map_url' => '//runner@example.test/path']);
            $meta = $GLOBALS['pausatf_test_inserted_posts'][0]['meta_input'];
            foreach (['_pausatf_source_url', '_pausatf_map_url', '_pausatf_registration_url'] as $key) {
                self::assertArrayNotHasKey($key, $meta);
            }
        }

        public function test_canonical_confidence_is_checked_before_writes(): void {
            $service = new CanonicalEventService();
            $record = ['event_uid' => 'spring', 'name' => 'Spring'];
            foreach ([-0.1, 1.1, 'bad', '1e500', INF, NAN, false, [], ''] as $value) {
                $error = $service->import($record + ['import_confidence' => $value]);
                self::assertInstanceOf(\WP_Error::class, $error);
                self::assertSame('invalid_confidence', $error->get_error_code());
            }
            self::assertSame([], $GLOBALS['pausatf_test_inserted_posts']);
            self::assertSame([], $this->fired('pausatf_results_imported'));
            foreach ([0, 1, '0.875'] as $i => $value) {
                $service->import(['event_uid' => "spring-$i", 'name' => 'Spring', 'import_confidence' => $value]);
                self::assertSame((string) $value, $GLOBALS['pausatf_test_inserted_posts'][$i]['meta_input']['_pausatf_import_confidence']);
            }
        }

        public function test_canonical_import_fingerprints_only_records_without_a_source_hash(): void {
            $service = new CanonicalEventService();
            $record = ['event_uid' => 'pa-2026-spring-5k', 'name' => 'Spring 5K'];
            $service->import($record);
            $service->import(['event_uid' => 'pa-2026-fall-5k', 'name' => 'Fall 5K', 'source_hash' => 'upstream-123']);

            [$spring, $fall] = $GLOBALS['pausatf_test_inserted_posts'];
            self::assertSame(hash('sha256', wp_json_encode($record)), $spring['meta_input']['_pausatf_source_hash']);
            self::assertSame('upstream-123', $fall['meta_input']['_pausatf_source_hash']);
            self::assertSame($record['event_uid'], $spring['meta_input']['_pausatf_event_uid']);
        }

        public function test_canonical_import_fires_once_after_the_commit(): void {
            $result = (new CanonicalEventService())->import([
                'event_uid' => 'pa-2026-spring-5k',
                'name' => 'Spring 5K',
                'results' => [['athlete_name' => 'Ann Runner', 'place' => 1], ['athlete_name' => 'Bea Runner', 'place' => 2]],
            ]);

            self::assertSame([[$result['event_id'], 2]], $this->fired('pausatf_results_imported'));
        }

        private function existing_results(): array {
            $this->db->existing_event = 42;
            $this->db->results[42] = [['id' => 7, 'athlete_name' => 'Original Runner', 'raw_data' => '{"place":1}']];
            $GLOBALS['pausatf_test_post_meta'][42]['_pausatf_result_count'] = 1;
            return $this->db->results;
        }

        public function test_replacement_preserves_original_rows_on_database_failure(): void {
            $original = $this->existing_results();
            foreach (['SET TRANSACTION READ WRITE', 'START TRANSACTION', 'DELETE', 'INSERT', 'COMMIT', 'disconnect'] as $failure) {
                $this->db->fail_on = $failure;
                $stored = (new ResultsRepository())->store_results(42, [
                    ['athlete_name' => 'Ann Runner'], ['athlete_name' => 'Bea Runner'],
                ]);

                self::assertFalse($stored->is_success(), $failure);
                self::assertTrue($stored->has_errors());
                self::assertSame(0, $stored->inserted_records);
                self::assertSame(0, $stored->deleted_records);
                self::assertSame([], $stored->result_ids);
                self::assertSame($original, $this->db->results);
                self::assertSame(1, get_post_meta(42, '_pausatf_result_count', true));
                self::assertSame([], $this->fired('pausatf_results_imported'));
                self::assertSame([], $this->fired('pausatf_results_stored'));
            }
        }

        public function test_nontransactional_table_cannot_be_replaced(): void {
            $original = $this->existing_results();
            $this->db->engine = 'MyISAM';
            $stored = (new ResultsRepository())->store_results(42, [['athlete_name' => 'Ann Runner']]);

            self::assertTrue($stored->has_errors());
            self::assertSame($original, $this->db->results);
            self::assertSame([], $this->db->queries);
        }

        public function test_html_import_rolls_back_incomplete_batch(): void {
            $original = $this->existing_results();
            $this->db->fail_on = 'INSERT';
            $result = (new ResultsImporter())->import_from_html($this->table_html(), ['source_url' => 'https://example.test/a.html']);

            self::assertFalse($result['success']);
            self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
            self::assertSame($original, $this->db->results);
            self::assertSame(1, get_post_meta(42, '_pausatf_result_count', true));
            self::assertSame([], $this->fired('pausatf_results_imported'));
        }

        public function test_empty_html_table_does_not_create_an_event(): void {
            $result = (new ResultsImporter())->import_from_html('<table><tr><th>Name</th><th>Time</th></tr><tr><td></td><td></td></tr></table>');

            self::assertFalse($result['success']);
            self::assertSame([], $GLOBALS['pausatf_test_inserted_posts']);
            self::assertSame([], $this->fired('pausatf_results_imported'));
        }

        public function test_invalid_dates_never_become_epoch_or_roll_over_to_next_month(): void {
            $record = ['event_uid' => 'pa-spring', 'name' => 'Spring'];
            foreach ([['date' => '2025-02-29'], ['startDate' => 'invalid'], ['endDate' => ['2024-10-13']]] as $invalid) {
                $error = (new CanonicalEventService())->import($record + $invalid);
                self::assertInstanceOf(\WP_Error::class, $error);
                self::assertSame('invalid_date', $error->get_error_code());
            }
            self::assertSame([], $GLOBALS['pausatf_test_inserted_posts']);
            $ok = (new CanonicalEventService())->import($record + ['startDate' => '2024-02-29T10:30:00-08:00']);
            self::assertSame(100, $ok['event_id']);
        }

        public function test_invalid_canonical_batch_is_rejected_before_post_creation(): void {
            $row = ['athlete_name' => 'Ann Runner', 'bib' => '013', 'place' => 1];
            $athlete = ['name' => 'Ann Runner', 'uid' => 'aa013'];
            foreach ([[['athlete' => $athlete], ['athlete' => array_reverse($athlete, true)]],
                [$row + ['source' => str_repeat('a', 65536)]], null, 'invalid', ['not a row'], [$row, ['athlete_name' => '  ']], [$row, array_reverse($row, true)],
                [['athlete_name' => 'Ann Runner', 'place' => []]], [['athlete_name' => 'Ann Runner', 'place' => 65536]]] as $results) {
                $result = (new CanonicalEventService())->import(['event_uid' => 'pa-spring', 'name' => 'Spring', 'results' => $results]);

                self::assertInstanceOf(\WP_Error::class, $result);
                self::assertSame([], $GLOBALS['pausatf_test_inserted_posts']);
                self::assertSame([], $this->db->queries);
                self::assertSame([], $this->fired('pausatf_results_imported'));
            }
        }

        public static function road_list_orders(): array {
            return [['men', 'women'], ['women', 'men'], ['combined', 'women']];
        }

        #[\PHPUnit\Framework\Attributes\DataProvider('road_list_orders')]
        public function test_separate_road_lists_never_replace_each_other_or_a_combined_event(string $initial, string $next): void {
            $html = file_get_contents(__DIR__ . '/fixtures/road-printout.html');
            $men = str_replace('<pre>', '<h4>MENS RESULTS</h4><pre>', preg_replace('/^ +[13] .*\n/m', '', $html));
            $women = str_replace('<pre>', '<h4>WOMENS RESULTS</h4><pre>', preg_replace('/^ +2 .*\n/m', '', $html));
            $importer = new ResultsImporter();
            $sources = ['men' => $men, 'women' => $women, 'combined' => $html];
            $first = $sources[$initial];
            $second = $sources[$next];
            self::assertFalse($importer->import_from_html($second, ['background' => true])['success']);
            $created = $importer->import_from_html($first);
            self::assertTrue($created['success']);
            $id = $created['event_id'];
            self::assertSame($initial === 'combined' ? 'publish' : 'draft', get_post_status($id));
            $this->db->title_date_match = $id;
            $saved = $this->db->results;
            $updated = $GLOBALS['pausatf_test_updated_posts'];
            $options = ['event_id' => $id, 'results_only' => true];
            foreach ([[], ['event_id' => $id], $options + ['replace' => true]] as $target) {
                $outcome = $importer->import_from_html($second, $target);
                self::assertFalse($outcome['success']);
                self::assertStringContainsString('separate list', $outcome['error']);
                self::assertSame($saved, $this->db->results);
                self::assertSame($updated, $GLOBALS['pausatf_test_updated_posts']);
            }
            if ($first === $men) {
                foreach ([
                    str_replace(' 007', '1519', $women),
                    str_replace('Mar 23', 'Mar 24', $women),
                    str_replace('Spring 12K', 'Winter 12K', $women),
                    str_replace('       3 Bea', '       4 Bea', $women),
                    str_replace('45:00', '46:00', $women),
                    str_replace('       1 Ana', '       2 Ana', $women),
                    str_replace(['1519', '       2 Chris'], ['1520', '       4 Chris'], $men),
                ] as $conflict) {
                    self::assertFalse($importer->import_from_html($conflict, $options)['success']);
                    self::assertSame($saved, $this->db->results);
                }
            }
            if ($first === $women) {
                $this->db->results[$id][0]['bib'] = '1519';
                self::assertFalse($importer->import_from_html($second, $options)['success']);
                $this->db->results[$id][0]['bib'] = '007';
            }
            self::assertSame($first !== $html, $importer->import_from_html($second, $options)['success']);
            self::assertCount(3, $this->db->results[$id]);
        }

        public function test_road_list_protection_survives_direct_storage_and_heading_changes(): void {
            $importer = new ResultsImporter();
            $html = file_get_contents(__DIR__ . '/fixtures/road-printout.html');
            $id = $importer->import_from_html($html)['event_id'];
            $saved = $this->db->results;
            $women = str_replace('       3 Bea', '       2 Bea', preg_replace('/^ +2 Chris.*\n/m', '', $html));
            $table = '<table><tr><th>Place</th><th>Name</th><th>Time</th></tr>'
                . '<tr><td>1</td><td>Other Race</td><td>30:00</td></tr></table>';
            foreach ([$women, str_replace('<pre>', '<h4 class="title">WOMENS RESULTS</h4><hr><pre>', $women),
                $html . $table, $table . $html] as $report) {
                self::assertFalse($importer->import_from_html($report, ['event_id' => $id])['success']);
                self::assertSame($saved, $this->db->results);
            }
            $parsed = (new \PAUSATF\Results\Parsers\ParserPre())->parse($women);
            self::assertCount(2, $parsed->results);
            $repository = new ResultsRepository();
            $post = ['ID' => $id, 'post_status' => 'publish'];
            self::assertTrue(is_wp_error($repository->replace_event_results($post, $parsed, static fn() => null)));
            unset($post['ID']);
            self::assertTrue(is_wp_error($repository->replace_event_results($post, $parsed->results, static fn() => null, true)));
            self::assertCount(1, $GLOBALS['pausatf_test_inserted_posts']);
            foreach ([true, false] as $replace) {
                self::assertFalse($repository->store_results($id, $parsed->results, $replace)->is_success());
                self::assertTrue(is_wp_error($repository->store_upload($id, $parsed->results, $replace, 'html')));
                self::assertSame($saved, $this->db->results);
            }
        }

        public function test_only_the_same_file_can_retry_an_empty_road_draft(): void {
            $importer = new ResultsImporter();
            $html = file_get_contents(__DIR__ . '/fixtures/road-printout.html');
            $women = str_replace('<pre>', '<h4>WOMENS RESULTS</h4><pre>', preg_replace('/^ +2 Chris.*\n/m', '', $html));
            $this->db->fail_on = 'INSERT';
            self::assertFalse($importer->import_from_html($women)['success']);
            self::assertSame('draft', get_post_status(100));
            $this->db->fail_on = null;
            $this->db->title_date_match = 100;
            self::assertFalse($importer->import_from_html(str_replace('Bea', 'Lea', $women))['success']);
            self::assertEmpty($this->db->results[100] ?? []);
            self::assertTrue($importer->import_from_html($women)['success']);
            $saved = $this->db->results;
            self::assertCount(2, $saved[100]);
            self::assertFalse($importer->import_from_html($women)['success']);
            self::assertSame($saved, $this->db->results);
            self::assertCount(1, $GLOBALS['pausatf_test_inserted_posts']);
        }

        public function test_incomplete_road_printout_cannot_replace_a_saved_event(): void {
            $original = $this->existing_results();
            $options = ['event_id' => 42, 'results_only' => true, 'replace' => true];
            $html = file_get_contents(__DIR__ . '/fixtures/road-printout.html');
            $importer = new ResultsImporter();
            $truncated = preg_replace('/^ +3 Bea.*\n/m', '', $html);
            self::assertFalse($importer->import_from_html($truncated, $options)['success']);
            self::assertSame($original, $this->db->results);
            self::assertSame([], $this->fired('pausatf_results_imported'));
            $complete = str_replace("\n       3", "\n\f       3", $html);
            self::assertTrue($importer->import_from_html($complete, $options)['success']);
            $saved = $this->db->results[42];
            self::assertSame(2, $saved[2]['division_place']);
            $raw = json_decode($saved[2]['raw_data'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('AC', $raw['club_or_special']);
            self::assertSame(2, $raw['sex_place']);
            self::assertStringStartsWith("\f       3 ", $raw['source_line']);
        }

        public function test_late_fixed_width_errors_leave_the_entire_event_intact(): void {
            $original = $this->existing_results();
            $html = "<pre>Winter 5K\nPlace Name Bib Time\n1. Ana Runner    001   15:00</pre>"
                . "<pre>Place Name Bib Time\n2. 李 明    002   15:72</pre>";
            foreach ([['source_url' => 'https://example.test/a.html'], ['event_id' => 42, 'results_only' => true, 'replace' => true]] as $options) {
                $answer = (new ResultsImporter())->import_from_html($html, $options);
                self::assertFalse($answer['success']);
                self::assertSame('pre', $answer['parser']);
                self::assertStringContainsString('2', $answer['error']);
                self::assertSame($original, $this->db->results);
                self::assertSame(1, get_post_meta(42, '_pausatf_result_count', true));
                self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
                self::assertSame([], $this->fired('pausatf_results_imported'));
            }
            $answer = (new ResultsImporter())->import_from_html(str_replace('15:72', '15:42', $html), $options);
            self::assertTrue($answer['success']);
            self::assertSame(2, $answer['records_imported']);
            $saved = $this->db->results[42];
            self::assertSame(['Ana Runner', '李 明'], array_column($saved, 'athlete_name'));
            self::assertSame([900, 942], array_column($saved, 'time_seconds'));
            self::assertSame('2. 李 明    002   15:42', json_decode($saved[1]['raw_data'], true)['source_line']);
            self::assertSame([[42, 2]], $this->fired('pausatf_results_imported'));
        }

        public function test_append_checks_legacy_fixed_width_mark_before_writing(): void {
            $this->existing_results();
            $this->db->results[42][0]['raw_data'] = json_encode([
                'athlete_name' => 'Ana Runner', 'place' => 1, 'bib' => '003', 'pace' => '14:13', 'time_display' => null,
            ]);
            $original = $this->db->results;
            $options = ['event_id' => 42, 'results_only' => true, 'replace' => false];
            $html = "<pre>Place Name Bib Time\n1. Ana Runner    003  14:13\n2. Bea Runner   004   14:14</pre>";
            $importer = new ResultsImporter();
            self::assertFalse($importer->import_from_html($html, $options)['success']);
            self::assertSame($original, $this->db->results);
            self::assertSame([], $this->fired('pausatf_results_imported'));
            $this->db->results[42][0]['raw_data'] = json_encode([
                'athlete_name' => 'Ana Runner', 'place' => 1, 'bib' => '003', 'pace' => null, 'time_display' => null,
            ]);
            self::assertFalse($importer->import_from_html(str_replace('14:13', '1:02:03', $html), $options)['success']);
            foreach (['Ana Runner, CA', 'Ana Runner, Oakland'] as $name) {
                $replay = "<pre>Place Name # Time\n1. $name  003  1:02:03</pre>";
                self::assertFalse($importer->import_from_html($replay, $options)['success'], $name);
                self::assertSame([], $this->fired('pausatf_results_imported'));
            }
            self::assertCount(1, $this->db->results[42]);
            $one = "<pre>Place Name Bib Time\n2. Bea Runner   004   14:14</pre>";
            self::assertTrue($importer->import_from_html($one, $options)['success']);
            self::assertFalse($importer->import_from_html(str_replace('   004', '      004', $one), $options)['success']);
            self::assertCount(2, $this->db->results[42]);
            self::assertSame([[42, 1]], $this->fired('pausatf_results_imported'));
        }

        public static function non_race_tables(): iterable {
            yield 'series scores' => [
                '<tr><td>Rank</td><td>Name</td><td>Team</td><td>Park #1</td><td>City#2</td><td>Total&nbsp; (Best 7)</td></tr>'
                . '<tr><td>1</td><td>Example</td><td>Club</td><td>8</td><td>7</td><td>15</td></tr>', 'series standings',
            ];
            yield 'entry sheet' => [
                '<tr><td>Club Name or Unattached:</td><td>Coach’s Name</td><td>E-mail address</td></tr>'
                . '<tr><td>Athlete Name</td><td>USATF&nbsp; Membership #</td><td>Age Group</td><td>Male or Female</td></tr>'
                . '<tr><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr>', 'entry form',
            ];
            $labels = '<tr><td>Time</td><td>Event</td><td>No.</td><td>Name</td><td>Age</td><td>Club</td></tr>';
            $race = '<tr><td>18.2</td><td>100M</td><td>2</td><td>Example</td><td>33</td><td>Club</td></tr>';
            $mixed = str_replace('>Event<', '>Event&nbsp;<', $labels) . $race
                . str_replace(['100M', 'Example'], ['200M', ''], $race);
            yield 'unnamed finisher' => [$mixed, 'different events'];
            yield 'apparent header' => ['<tr><td>Club Name</td><td>Date</td></tr>' . $mixed, 'column headings'];
            yield 'participant alias' => ['<tr><td>Meet</td></tr>' . str_replace('>Name<', '>Participant<', $mixed), 'column headings'];
            yield 'title row' => ['<tr><td colspan="6">Meet report</td></tr>' . $mixed, 'column headings'];
            foreach (['', '</table><table>' . $labels] as $split) {
                yield [$labels . $race . $split . str_replace('100M', '200M', $race), 'different events'];
            }
        }

        #[\PHPUnit\Framework\Attributes\DataProvider('non_race_tables')]
        public function test_non_race_reports_do_not_change_events(string $rows, string $problem): void {
            $before = $this->existing_results();
            $html = str_replace('</body>', '<table>' . $rows . '</table></body>', $this->table_html());
            $importer = new ResultsImporter();
            foreach ([['source_url' => 'https://example.test/a.html'],
                ['event_id' => 42, 'results_only' => true], ['event_id' => 42, 'results_only' => true, 'replace' => true]] as $options) {
                $result = $importer->import_from_html($html, $options);
                self::assertFalse($result['success']);
                self::assertStringContainsString($problem, $result['error']);
            }
            self::assertSame($before, $this->db->results);
            self::assertSame(1, get_post_meta(42, '_pausatf_result_count', true));
            self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
            self::assertSame([], $GLOBALS['pausatf_test_inserted_posts']);
            self::assertSame([], $this->fired('pausatf_results_imported'));
        }

        public function test_incomplete_dom_read_cannot_replace_an_event(): void {
            $original = $this->existing_results();
            $html = str_replace('<tr><td>2', "\0<tr><td>2", $this->table_html());
            foreach (['', '<meta name=ProgId content=Word>'] as $prefix) {
                $result = (new ResultsImporter())->import_from_html($prefix . $html, ['source_url' => 'https://example.test/a.html']);
                self::assertFalse($result['success']);
                self::assertSame($original, $this->db->results);
                self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
                self::assertSame([], $this->fired('pausatf_results_imported'));
            }
        }

        public function test_incomplete_html_table_cannot_replace_an_event(): void {
            $original = $this->existing_results();
            $html = str_replace('Bea Runner', '', $this->table_html());
            $result = (new ResultsImporter())->import_from_html($html, ['source_url' => 'https://example.test/a.html']);

            self::assertFalse($result['success']);
            self::assertSame($original, $this->db->results);
            self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
        }

        public function test_failed_post_update_is_reported_until_a_successful_retry(): void {
            $this->existing_results();
            $service = new CanonicalEventService();
            $record = ['event_uid' => 'pa-spring', 'name' => 'Spring', 'results' => [['athlete_name' => 'Ann Runner']]];

            foreach (['pausatf_test_update_failed' => true, 'pausatf_test_forced_status' => 'draft'] as $key => $value) {
                $GLOBALS[$key] = $value;
                $error = $service->import($record, true);
                unset($GLOBALS[$key]);

                self::assertInstanceOf(\WP_Error::class, $error);
                self::assertSame('event_update_failed', $error->get_error_code());
                self::assertSame('Ann Runner', $this->db->results[42][0]['athlete_name']);
                self::assertSame(1, get_post_meta(42, '_pausatf_pending_result_update', true)['rows']);
                self::assertSame('', get_post_meta(42, '_pausatf_last_synced_at', true));
                self::assertSame([], $this->fired('pausatf_results_imported'));
            }

            self::assertSame(42, $service->import($record, true)['event_id']);
            self::assertSame('', get_post_meta(42, '_pausatf_pending_result_update', true));
            self::assertSame([[42, 1]], $this->fired('pausatf_results_imported'));
        }

        public function test_failed_first_import_leaves_only_a_draft(): void {
            $this->db->fail_on = 'INSERT';
            $result = (new ResultsImporter())->import_from_html($this->table_html());

            self::assertFalse($result['success']);
            self::assertSame('draft', $GLOBALS['pausatf_test_inserted_posts'][0]['post_status']);
            self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
            self::assertSame([], $this->db->results);
        }

        public function test_multiday_result_preserves_elapsed_seconds(): void {
            $result = (new CanonicalEventService())->import([
                'event_uid' => 'pa-200m', 'name' => 'Trail 200',
                'results' => [['athlete_name' => 'Ann Runner', 'time_seconds' => 295200]],
            ]);

            self::assertSame(295200, $this->db->results[$result['event_id']][0]['time_seconds']);
        }

        public function test_distinct_performances_and_namesakes_are_preserved(): void {
            $row = ['athlete' => ['name' => 'Ann Runner'], 'time_seconds' => 1010];
            $result = (new CanonicalEventService())->import([
                'event_uid' => 'pa-spring', 'name' => 'Spring',
                'results' => [$row, $row, $row + ['bib' => '7', 'heat' => 1], $row + ['bib' => '7', 'heat' => 2]],
            ]);

            self::assertSame(4, $result['results_imported']);
            self::assertCount(4, $this->db->results[100]);
        }

        public function test_calendar_refresh_preserves_results_and_count(): void {
            $original = $this->existing_results();
            foreach ([[], ['results' => []]] as $extra) {
                $result = (new CanonicalEventService())->import(['event_uid' => 'pa-spring', 'name' => 'Spring'] + $extra);

                self::assertSame(0, $result['results_imported']);
                self::assertSame(1, get_post_meta(42, '_pausatf_result_count', true));
                self::assertSame($original, $this->db->results);
                self::assertSame([], $this->fired('pausatf_results_imported'));
            }
        }

        public function test_canonical_failure_does_not_mark_event_synced(): void {
            $original = $this->existing_results();
            $this->db->fail_on = 'INSERT';
            $result = (new CanonicalEventService())->import([
                'event_uid' => 'pa-spring', 'name' => 'Spring',
                'results' => [['athlete_name' => 'Ann Runner'], ['athlete_name' => 'Bea Runner']],
            ]);

            self::assertInstanceOf(\WP_Error::class, $result);
            self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
            self::assertSame('', get_post_meta(42, '_pausatf_last_synced_at', true));
            self::assertSame(1, get_post_meta(42, '_pausatf_result_count', true));
            self::assertSame($original, $this->db->results);
            self::assertSame([], $this->fired('pausatf_results_imported'));
        }

        public function test_csv_import_fires_once(): void {
            $file = tempnam(sys_get_temp_dir(), 'pausatf-csv');
            file_put_contents($file, "Place,Name,Time\n1,\"Runner, Ann\",17:00\n2,Bea Runner,17:30\n3,Cy Runner,18:00\n");
            try {
                (new CSVImporter())->import_from_file($file, ['event_id' => 55]);
            } finally {
                unlink($file);
            }

            self::assertSame('Runner, Ann', $this->db->results[55][0]['athlete_name']);
            self::assertSame(1020, $this->db->results[55][0]['time_seconds']);
            self::assertSame([[55, 3]], $this->fired('pausatf_results_imported'));
        }

        public function test_portal_html_only_changes_the_selected_events_rows(): void {
            $before = $this->existing_results();
            $options = ['event_id' => 42, 'results_only' => true, 'replace' => false];
            $result = (new ResultsImporter())->import_from_html($this->table_html(), $options);
            self::assertTrue($result['success']);
            self::assertSame(42, $result['event_id']);
            self::assertSame($before[42][0], $this->db->results[42][0]);
            self::assertCount(3, $this->db->results[42]);
            self::assertSame(3, get_post_meta(42, '_pausatf_result_count', true));
            self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
            self::assertSame([], $GLOBALS['pausatf_test_inserted_posts']);
            self::assertSame([[42, 2]], $this->fired('pausatf_results_imported'));
            self::assertFalse((new ResultsImporter())->import_from_html($this->table_html(), $options)['success']);
            self::assertCount(3, $this->db->results[42]);
            $options['replace'] = true;
            self::assertTrue((new ResultsImporter())->import_from_html($this->table_html(), $options)['success']);
            self::assertSame(['Ann Runner', 'Bea Runner'], array_column($this->db->results[42], 'athlete_name'));
            self::assertSame([], $GLOBALS['pausatf_test_updated_posts']);
        }

        public function test_repeated_headings_do_not_bypass_old_or_new_bibless_uploads(): void {
            $this->existing_results();
            $options = ['event_id' => 42, 'results_only' => true];
            $header = '<tr><td>Place</td><td>Name</td><td>Time</td></tr>';
            $html = str_replace('</table>', $header . $header . '</table>', $this->table_html());
            $importer = new ResultsImporter();
            $old = (new \PAUSATF\Results\Parsers\ParserTable())->parse($this->table_html());
            for ($i = 0; $i < 2; $i++) {
                $old->add_result(['place' => 0, 'athlete_name' => 'Name', 'time_display' => 'Time', 'division' => 'Open']);
            }
            self::assertIsInt((new ResultsRepository())->store_upload(42, $old->results, true, 'html'));
            $saved = $this->db->results[42];
            self::assertCount(4, $saved);
            self::assertFalse($importer->import_from_html($html, $options)['success']);
            self::assertSame($saved, $this->db->results[42]);

            $receipt = $importer->import_from_html($html, $options + ['replace' => true]);
            self::assertTrue($receipt['success']);
            self::assertSame(2, $receipt['skipped_headings']);
            self::assertSame(['Ann Runner', 'Bea Runner'], array_column($this->db->results[42], 'athlete_name'));
            self::assertFalse($importer->import_from_html($this->table_html(), $options)['success']);
            self::assertFalse($importer->import_from_html($html, $options)['success']);
            self::assertSame([[42, 4], [42, 2]], $this->fired('pausatf_results_imported'));
        }

        public function test_ranked_age_groups_reject_historical_replays_and_partial_replacements(): void {
            $this->existing_results();
            $options = ['event_id' => 42, 'results_only' => true];
            $importer = new ResultsImporter();
            $heading = '<tr><th>Place</th><th>Name</th><th>City</th><th>Age</th><th>Division</th><th>Time</th><th>Pace</th></tr>';
            $row = '<tr><td>8</td><td>Ann Runner</td><td>Oakland</td><td>43</td><td>2 F 40-44</td><td>17:00</td><td>5:28</td></tr>';
            $html = '<table>' . $heading . $row . str_replace('Division', 'Age Group', $heading) . '</table>';
            $old = new \PAUSATF\Results\Parsers\ParsedResults();
            $old->add_result(['place' => 8, 'athlete_name' => 'Ann Runner', 'athlete_age' => 43,
                'division' => '2 F 40-44', 'time_display' => '17:00', 'time_seconds' => 1020, 'pace' => '5:28']);
            $old->add_result(['place' => 0, 'athlete_name' => 'Name', 'athlete_age' => 0,
                'division' => 'Age Group', 'time_display' => 'Time', 'pace' => 'Pace']);
            self::assertIsInt((new ResultsRepository())->store_upload(42, $old->results, true, 'html'));
            $saved = $this->db->results[42];
            self::assertFalse($importer->import_from_html($html, $options)['success']);
            self::assertSame($saved, $this->db->results[42]);

            $renamed = str_replace('Division', 'Age Group', $html);
            self::assertFalse($importer->import_from_html($renamed, $options)['success']);
            self::assertSame($saved, $this->db->results[42]);
            $replace = $options + ['replace' => true];
            self::assertTrue($importer->import_from_html($html, $replace)['success']);
            $correct = $this->db->results[42];
            self::assertCount(1, $correct);
            self::assertSame(43, $correct[0]['athlete_age']);
            self::assertSame(2, $correct[0]['division_place']);
            self::assertSame('F', $correct[0]['sex']);
            self::assertSame('2 F 40-44', json_decode($correct[0]['raw_data'], true)['age_group_raw']);
            self::assertFalse($importer->import_from_html(str_replace('Division', 'Age Group', $html), $options)['success']);
            foreach (['0 F 40-44', '2 F 40-39', '2 F 50-54', '65536 F 40-44', '2 F 40-'] as $bad) {
                self::assertFalse($importer->import_from_html(str_replace('2 F 40-44', $bad, $html), $replace)['success']);
            }
            $truncated = '<table>' . $heading . $row . '<tr><td>9</td><td>Other</td><td>Oakland</td><td>27</td></tr></table>';
            self::assertFalse($importer->import_from_html($truncated, $replace)['success']);
            self::assertSame($correct, $this->db->results[42]);
            self::assertSame([[42, 2], [42, 1]], $this->fired('pausatf_results_imported'));
        }

        public function test_repeated_bib_is_detected_across_an_age_group_heading_change(): void {
            $this->existing_results();
            $old = new \PAUSATF\Results\Parsers\ParsedResults();
            $old->add_result(['place' => 17, 'athlete_name' => 'Example', 'athlete_age' => 36, 'bib' => '007',
                'division' => '2 F 35-39', 'time_display' => '18:00', 'time_seconds' => 1080, 'pace' => '5:48']);
            self::assertIsInt((new ResultsRepository())->store_upload(42, $old->results, true, 'html'));
            $saved = $this->db->results[42];
            $head = '<table><tr><th>Place</th><th>Name</th><th>Bib No</th><th>Age</th><th>Age Group</th><th>Time</th><th>Pace</th></tr>';
            $row = '<tr><td>17</td><td>Example</td><td>007</td><td>36</td><td>2 F 35-39</td><td>18:00</td><td>5:48</td></tr>';
            $other = str_replace(['17', '007', 'Example'], ['18', '008', 'Other'], $row);
            $importer = new ResultsImporter();
            $options = ['event_id' => 42, 'results_only' => true];
            self::assertFalse($importer->import_from_html($head . $row . $other . '</table>', $options)['success']);
            self::assertSame($saved, $this->db->results[42]);
            $legacy = $old->results[0];
            $legacy['athlete_age'] = 23539;
            $legacy['division'] = 'Open';
            $this->db->results[42][0]['raw_data'] = json_encode($legacy);
            self::assertFalse($importer->import_from_html($head . $row . '</table>', $options)['success']);
            self::assertTrue($importer->import_from_html($head . $other . '</table>', $options)['success']);
            self::assertCount(2, $this->db->results[42]);
        }

        public function test_an_empty_age_matches_the_old_zero_in_a_division_upload(): void {
            $this->existing_results();
            foreach (['', '007'] as $bib) {
                $old = new \PAUSATF\Results\Parsers\ParsedResults();
                $old->add_result(['place' => 12, 'athlete_name' => 'Runner', 'athlete_age' => 0, 'bib' => $bib ?: null,
                    'division' => '2 F 40-44', 'time_display' => '19:00', 'time_seconds' => 1140, 'pace' => '6:07']);
                self::assertIsInt((new ResultsRepository())->store_upload(42, $old->results, true, 'html'));
                $saved = $this->db->results[42];
                $html = '<table><tr><th>Place</th><th>Name</th>' . ($bib ? '<th>Bib No</th>' : '')
                    . '<th>Age</th><th>Age Group</th><th>Time</th><th>Pace</th></tr><tr><td>12</td><td>Runner</td>'
                    . ($bib ? '<td>007</td>' : '') . '<td></td><td>2 F 40-44</td><td>19:00</td><td>6:07</td></tr></table>';
                $result = (new ResultsImporter())->import_from_html($html, ['event_id' => 42, 'results_only' => true]);
                self::assertFalse($result['success']);
                self::assertStringContainsString('already been imported', $result['error']);
                self::assertSame($saved, $this->db->results[42]);
            }
        }

        public function test_word_smart_tags_cannot_hide_an_earlier_timed_result(): void {
            $this->existing_results();
            $importer = new ResultsImporter();
            $options = ['event_id' => 42, 'results_only' => true];
            $head = '<html xmlns:w="urn:schemas-microsoft-com:office:word"><body><table>'
                . '<tr><th>Place</th><th>Name</th><th>Bib</th><th>Time</th></tr>';
            $row = '<tr><td>1</td><td>Alex</td><td>003</td><td>14:13</td></tr>';
            $tail = '</table></body></html>';
            self::assertTrue($importer->import_from_html($head . $row . $tail, $options)['success']);
            $saved = $this->db->results[42];
            $restored = str_replace('Alex', 'Alex <st1:PersonName>Example</st1:PersonName>', $row);
            $other = str_replace(['>1<', '003', 'Alex'], ['>2<', '004', 'Other'], $row);
            $replay = $importer->import_from_html($head . $restored . $other . $tail, $options);
            self::assertFalse($replay['success']);
            self::assertStringContainsString('already been imported', $replay['error']);
            self::assertSame($saved, $this->db->results[42]);
            self::assertTrue($importer->import_from_html($head . $other . $tail, $options)['success']);
            self::assertSame(['Original Runner', 'Alex', 'Other'], array_column($this->db->results[42], 'athlete_name'));
        }

        public function test_word_surname_restoration_cannot_replay_a_bibless_table(): void {
            $this->existing_results();
            $importer = new ResultsImporter();
            $options = ['event_id' => 42, 'results_only' => true];
            $html = str_replace('<html>', '<html xmlns:w="urn:schemas-microsoft-com:office:word">', $this->table_html());
            self::assertTrue($importer->import_from_html($html, $options)['success']);
            $saved = $this->db->results[42];
            $restored = str_replace('Ann Runner', 'Ann Runner <st1:PersonName>Example</st1:PersonName>', $html);
            $replay = $importer->import_from_html($restored, $options);
            self::assertFalse($replay['success']);
            self::assertStringContainsString('Compare the source', $replay['error']);
            self::assertSame($saved, $this->db->results[42]);
        }

        public function test_word_points_only_rows_without_identifiers_can_be_appended(): void {
            $this->existing_results();
            $importer = new ResultsImporter();
            $options = ['event_id' => 42, 'results_only' => true];
            $html = '<html xmlns:w="urn:schemas-microsoft-com:office:word"><table><tr><th>Name</th><th>Points</th></tr>'
                . '<tr><td>First Runner<o:p>&nbsp;</o:p></td><td>10</td></tr></table></html>';
            $second = str_replace('First Runner', 'Second Runner', $html);
            self::assertTrue($importer->import_from_html($html, $options)['success']);
            self::assertTrue($importer->import_from_html($second, $options)['success']);
            self::assertFalse($importer->import_from_html($second, $options)['success']);
            self::assertSame(['Original Runner', 'First Runner', 'Second Runner'], array_column($this->db->results[42], 'athlete_name'));
        }

        public function test_word_cleanup_error_prevents_partial_replacement(): void {
            $before = $this->existing_results();
            $html = '<html xmlns:w="urn:schemas-microsoft-com:office:word"><body><!--[if word]>'
                . str_repeat('not a result ', 2000) . '<![endif]-->' . $this->table_html() . '</body></html>';
            $limit = ini_set('pcre.backtrack_limit', '1000');
            try {
                $result = (new ResultsImporter())->import_from_html($html, ['event_id' => 42, 'results_only' => true, 'replace' => true]);
            } finally {
                ini_set('pcre.backtrack_limit', $limit);
            }
            self::assertFalse($result['success']);
            self::assertStringContainsString('Word markup', $result['error']);
            self::assertSame($before, $this->db->results);
            self::assertSame([], $this->fired('pausatf_results_imported'));
        }

        public function test_printed_cities_survive_without_changing_upload_identity(): void {
            $this->existing_results();
            $options = ['event_id' => 42, 'results_only' => true, 'replace' => true];
            $importer = new ResultsImporter();
            $html = str_replace(
                ['<th>Time', 'Runner</td><td>17:00', 'Runner</td><td>17:30'],
                ['<th>City</th><th>State</th><th>Time', 'Runner</td><td>San Jos&eacute;</td><td>CA</td><td>17:00',
                    'Runner</td><td></td><td></td><td>17:30'],
                $this->table_html()
            );
            self::assertTrue($importer->import_from_html($html, $options)['success']);
            $saved = $this->db->results[42];
            $first = json_decode($saved[0]['raw_data'], true, flags: JSON_THROW_ON_ERROR);
            $second = json_decode($saved[1]['raw_data'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('San José', $first['city_raw']);
            self::assertSame('CA', $first['state_raw']);
            self::assertSame('', $second['city_raw']);
            self::assertSame('', $second['state_raw']);
            self::assertArrayNotHasKey('city_raw', $saved[0]);
            self::assertArrayNotHasKey('state_raw', $saved[0]);

            $options['replace'] = false;
            self::assertFalse($importer->import_from_html($this->table_html(), $options)['success']);
            self::assertFalse($importer->import_from_html(str_replace('San Jos&eacute;', 'Davis', $html), $options)['success']);
            self::assertSame($saved, $this->db->results[42]);
            self::assertSame([[42, 2]], $this->fired('pausatf_results_imported'));
        }

        public function test_city_columns_cannot_hide_a_previously_imported_bib(): void {
            $this->existing_results();
            $importer = new ResultsImporter();
            $options = ['event_id' => 42, 'results_only' => true];
            $start = '<table><tr><th>Name</th><th>Bib</th>';
            $row = '</tr><tr><td>Ann Runner</td><td>004</td>';
            $legacy = $start . $row . '</tr></table>';
            $new = $start . '<th>City</th>' . $row . '<td>Oakland</td></tr>'
                . '<tr><td>Bea Runner</td><td>005</td><td>Fresno</td></tr></table>';
            self::assertTrue($importer->import_from_html($legacy, $options)['success']);
            $saved = $this->db->results[42];
            self::assertFalse($importer->import_from_html($new, $options)['success']);
            self::assertSame($saved, $this->db->results[42]);
        }

        public function test_append_checks_legacy_html_bibs_before_writing(): void {
            $old = ['athlete_name' => 'Ann Runner', 'bib' => '001', 'place' => 1];
            $this->db->results[42] = [['id' => 8, 'raw_data' => json_encode($old)]];
            $other = ['athlete_name' => 'Bea Runner', 'bib' => '002', 'place' => 2];
            $result = (new ResultsRepository())->store_upload(42, [$other, $old], false, 'html');
            self::assertInstanceOf(\WP_Error::class, $result);
            self::assertCount(1, $this->db->results[42]);
            self::assertSame([], $this->fired('pausatf_results_imported'));
        }

        private function meet(string $id, string $name, string $time = '4:30.00'): string {
            return sprintf("D1%-12s%-20s%-20s%-6sF01011990 36\nD3%-12s%-4s%-8s%-4s\n",
                $id, 'Runner', $name, 'PAC', $id, '1500', $time, '1');
        }

        private function import_zip(array $entries, int $event_id = 42): array {
            if (!class_exists(\ZipArchive::class)) {
                self::markTestSkipped('The ZIP tests require ext-zip.');
            }
            $path = tempnam(sys_get_temp_dir(), 'pausatf-meet');
            try {
                $zip = new \ZipArchive();
                self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
                foreach ($entries as $name => $content) {
                    self::assertTrue($zip->addFromString($name, $content));
                }
                self::assertTrue($zip->close());
                return (new HyTekImporter())->import($path, ['extension' => 'zip', 'event_id' => $event_id, 'replace' => true]);
            } finally {
                unlink($path);
            }
        }

        public function test_all_meet_members_commit_together_and_notify_once(): void {
            $this->existing_results();
            $result = $this->import_zip(['first.HY3' => $this->meet('01', 'Ann'), 'second.cl2' => $this->meet('02', 'Bea')]);
            self::assertTrue($result['success']);
            self::assertSame(2, $result['files_processed']);
            self::assertSame(2, $result['imported']);
            self::assertSame(['Ann Runner', 'Bea Runner'], array_column($this->db->results[42], 'athlete_name'));
            self::assertSame(270, $this->db->results[42][0]['time_seconds']);
            self::assertNull($this->db->results[42][0]['athlete_id']);
            self::assertSame('01', json_decode($this->db->results[42][0]['raw_data'], true)['athlete_id']);
            self::assertSame([[42, 2]], $this->fired('pausatf_results_imported'));
        }

        public function test_standalone_zip_checks_each_meet_before_creating_posts(): void {
            $first = $this->meet('01', 'Ann');
            $second = $this->meet('01', 'Bea');
            $repeated = $second . substr($second, strpos($second, 'D3'));
            $bad = $this->import_zip(['a.hy3' => $first, 'b.hy3' => $repeated], 0);
            self::assertFalse($bad['success']);
            self::assertSame([], $GLOBALS['pausatf_test_inserted_posts']);
            self::assertSame([], $this->fired('pausatf_results_imported'));
            $good = $this->import_zip(['a.hy3' => $first, 'b.hy3' => $second], 0);
            self::assertTrue($good['success']);
            self::assertSame(2, $good['imported']);
            self::assertCount(2, $GLOBALS['pausatf_test_inserted_posts']);
        }

        public function test_padded_meet_records_cannot_disappear_during_replacement(): void {
            $this->existing_results();
            $meet = $this->meet('01', 'Ann') . str_replace('D3', "\t D3", $this->meet('02', 'Bea'));
            $result = $this->import_zip(['race.hy3' => $meet]);
            self::assertTrue($result['success']);
            self::assertSame(['Ann Runner', 'Bea Runner'], array_column($this->db->results[42], 'athlete_name'));
            $before = $this->db->results;
            self::assertFalse($this->import_zip(['race.hy3' => $meet . "  E2relay\n"])['success']);
            self::assertSame($before, $this->db->results);
            self::assertSame([[42, 2]], $this->fired('pausatf_results_imported'));
        }

        public function test_unreadable_empty_incomplete_and_duplicate_meets_cannot_replace_results(): void {
            $original = $this->existing_results();
            foreach (['', 'D3missing', $this->meet('01', 'Ann'), $this->meet('2', 'Bea', '3:80.00'),
                $this->meet('2', 'Bea', 'invalid'), $this->meet('2', 'Bea') . "E2relay\n",
                $this->meet('2', 'Bea') . "D3unknown\n", str_repeat("C1ABC\n", 19999) . $this->meet('2', 'Bea')] as $bad) {
                $result = $this->import_zip(['first.hy3' => $this->meet('01', 'Ann'), 'bad.hyv' => $bad]);
                self::assertFalse($result['success']);
                self::assertSame($original, $this->db->results);
            }
            self::assertFalse($this->import_zip(['readme.txt' => 'unrelated'])['success']);
            $this->db->fail_on = 'INSERT';
            self::assertFalse($this->import_zip(['first.hy3' => $this->meet('01', 'Ann'), 'second.hy3' => $this->meet('02', 'Bea')])['success']);
            self::assertSame($original, $this->db->results);
            self::assertSame([], $this->fired('pausatf_results_imported'));
        }

        public function test_standalone_meet_does_not_link_an_athlete_by_name_and_legacy_replay_is_refused(): void {
            $this->db->name_match = 32;
            $path = tempnam(sys_get_temp_dir(), 'pausatf-meet');
            try {
                file_put_contents($path, $this->meet('01', 'Ann', '4:30'));
                $result = (new HyTekImporter())->import($path);
                self::assertTrue($result['success']);
                $id = $result['event_id'];
                self::assertNull($this->db->results[$id][0]['athlete_id']);
                $this->db->results[$id][0]['raw_data'] = json_encode([
                    'athlete_id' => '01', 'event_code' => '1500', 'event_name' => 'Unknown', 'time' => null,
                    'time_display' => '4:30', 'place' => 1, 'heat' => 0, 'lane' => 0, 'points' => 0,
                ]);
                self::assertFalse((new HyTekImporter())->import($path, ['event_id' => $id])['success']);
                self::assertCount(1, $this->db->results[$id]);
            } finally {
                unlink($path);
            }
        }

        public function test_hytek_import_fires_once(): void {
            $line = static fn(array $fields): string => implode('', array_map(
                static fn(array $field): string => str_pad($field[0], $field[1]),
                $fields
            ));
            $file = tempnam(sys_get_temp_dir(), 'pausatf-hy3');
            file_put_contents($file, implode("\n", [
                $line([['D1', 2], ['A1', 12], ['Runner', 20], ['Ann', 20], ['PAC', 6], ['F', 1], ['01011990', 8], ['36', 3]]),
                $line([['D3', 2], ['A1', 12], ['1500', 4], ['4:30.00', 8], ['1', 4]]),
            ]));
            try {
                (new HyTekImporter())->import($file, ['event_id' => 56]);
            } finally {
                unlink($file);
            }

            self::assertSame([[56, 1]], $this->fired('pausatf_results_imported'));
        }

        public function test_runsignup_import_fires_once(): void {
            $GLOBALS['pausatf_test_options']['pausatf_runsignup_api_key'] = 'key';
            $GLOBALS['pausatf_test_options']['pausatf_runsignup_api_secret'] = 'secret';
            $client = self::getStubBuilder(RunSignUpIntegration::class)->onlyMethods(['is_configured', 'get_race', 'get_result_sets', 'get_results'])->getStub();
            $client->method('is_configured')->willReturn(true);
            $client->method('get_race')->willReturn([
                'name' => 'Spring 5K', 'race_id' => 9, 'is_private_race' => 'F', 'is_draft_race' => 'F',
                'events' => [['event_id' => 90, 'start_time' => '04/25/1998 09:00']],
            ]);
            $client->method('get_result_sets')->willReturn([[
                'individual_result_set_id' => 91, 'public_results' => 'T', 'preliminary_results' => 'F',
                'num_finishers' => 2,
            ]]);
            $client->method('get_results')->willReturn([
                ['result_id' => 1, 'user' => ['first_name' => 'Ann', 'last_name' => 'Runner'], 'place' => 1, 'clock_time' => '17:00'],
                ['result_id' => 2, 'user' => ['first_name' => 'Bea', 'last_name' => 'Runner'], 'place' => 2, 'clock_time' => '17:30'],
            ]);

            $result = $client->import_race_results(9);

            self::assertSame([[$result['event_id'], 2]], $this->fired('pausatf_results_imported'));
        }

        public function test_ultrasignup_import_fires_once(): void {
            $client = self::getStubBuilder(UltraSignupImport::class)->onlyMethods(['get_results'])->getStub();
            $client->method('get_results')->willReturn(['event' => ['name' => 'Trail 50K'], 'results' => [
                ['athlete_name' => 'Ann Runner', 'athlete_age' => 30, 'place' => 1, 'time_seconds' => 18000,
                    'time_display' => '5:00:00', 'division' => 'F30-39', 'division_place' => 1, 'gender' => 'F'],
            ]]);

            $result = $client->import_race(9);

            self::assertSame([[$result['event_id'], 1]], $this->fired('pausatf_results_imported'));
        }

        public function test_timing_system_imports_fire_once_each(): void {
            $race = ['name' => 'Spring 5K'];
            foreach ([
                [ChronoTrackClient::class, [['firstName' => 'Ann', 'lastName' => 'Runner', 'gunTimeSeconds' => 1020]]],
                [MYLAPSClient::class, [['participantName' => 'Ann Runner', 'finishTimeMs' => 1020000]]],
                [WebscorerClient::class, [['name' => 'Ann Runner', 'time' => '17:00']]],
            ] as [$class, $rows]) {
                $GLOBALS['pausatf_test_actions'] = [];
                $client = self::getStubBuilder($class)->onlyMethods(['get_race', 'get_results'])->getStub();
                $client->method('get_race')->willReturn($race);
                $client->method('get_results')->willReturn($rows);

                $result = $client->import_race('r1');

                self::assertSame([[$result['event_id'], 1]], $this->fired('pausatf_results_imported'), $class);
            }
        }

        public function test_athlinks_sync_fires_once_per_event_touched(): void {
            $GLOBALS['pausatf_test_options']['pausatf_athlinks_api_key'] = 'key';
            $client = self::getStubBuilder(AthlinksIntegration::class)->onlyMethods(['get_athlete_results'])->getStub();
            $client->method('get_athlete_results')->willReturn([
                ['resultId' => 1, 'raceId' => 10, 'raceName' => 'Spring 5K', 'gunTime' => 1020000],
                ['resultId' => 2, 'raceId' => 11, 'raceName' => 'Fall 10K', 'gunTime' => 2100000],
            ]);

            $client->sync_athlete_results(5, 77);

            self::assertSame([[100, 1], [101, 1]], $this->fired('pausatf_results_imported'));
        }

        public function test_webhooks_and_grand_prix_listen_for_the_action_importers_fire(): void {
            $webhooks = new Webhooks();
            $grand_prix = new GrandPrix();
            $listeners = array_column($GLOBALS['pausatf_test_hooks']['pausatf_results_imported'] ?? [], 0);

            self::assertContains([$webhooks, 'on_results_imported'], $listeners);
            self::assertContains([$grand_prix, 'update_standings_for_event'], $listeners);
            self::assertContains([$webhooks, 'on_athlete_claimed'], array_column($GLOBALS['pausatf_test_hooks']['pausatf_athlete_claimed'], 0));
            self::assertContains([$webhooks, 'on_rankings_updated'], array_column($GLOBALS['pausatf_test_hooks']['pausatf_rankings_updated'], 0));
        }

        public function test_regenerating_rankings_fires_once_per_event(): void {
            $GLOBALS['pausatf_test_options']['pausatf_results_rankings_schema'] = 1;
            (new RankingSystem())->regenerate_all(2026);

            self::assertSame(
                [['5K', 0], ['10K', 0], ['15K', 0], ['10 Miles', 0], ['Half Marathon', 0], ['Marathon', 0]],
                $this->fired('pausatf_rankings_updated')
            );
        }
    }
}
