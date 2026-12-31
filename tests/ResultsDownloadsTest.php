<?php
/** Downloads from published result tables and their shortcode links. */
namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Certificates;
use PAUSATF\Results\DataExporter;
use PAUSATF\Results\FrontendDisplay;
use PAUSATF\Results\EventSummaryCache;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ResultsDownloadsTest extends TestCase {
    protected function setUp(): void {
        if (!class_exists(\Pdo\Sqlite::class)) {
            self::markTestSkipped('pdo_sqlite is not available.');
        }
        require_once __DIR__ . '/fixtures/results-query-db.php';
        require_once __DIR__ . '/fixtures/results-rest-doubles.php';
        require_once __DIR__ . '/fixtures/download-doubles.php';
        require_once __DIR__ . '/fixtures/event-cache.php';
        require_once __DIR__ . '/../includes/class-public-results.php';
        require_once __DIR__ . '/../includes/class-event-date.php';
        $db = new \Pdo\Sqlite('sqlite::memory:');
        // MySQL text functions used for ordering clock values on the server.
        $db->createFunction('regexp', static fn($pattern, $text) => preg_match('~' . $pattern . '~', $text ?? ''), 2);
        $db->createFunction('substring_index', static function ($text, $delimiter, $count) {
            $segments = explode($delimiter, $text);
            return implode($delimiter, $count > 0 ? array_slice($segments, 0, $count) : array_slice($segments, $count));
        }, 3);
        $GLOBALS['wpdb'] = new PublicResultsWpdb($db);
        $db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_password TEXT, post_title TEXT);
            INSERT INTO wp_posts VALUES (1,'pausatf_event','publish','','Mile & Relay'),
                (2,'pausatf_event','draft','','Hidden race'),(3,'pausatf_event','publish','set','Locked'),
                (4,'page','publish','','Unrelated');
            CREATE TABLE wp_postmeta (post_id INTEGER, meta_key TEXT, meta_value TEXT);
            INSERT INTO wp_postmeta VALUES (1,'_pausatf_event_start','1998-09-12 08:00:00');
            CREATE TABLE wp_pausatf_results (id INTEGER PRIMARY KEY, event_id INTEGER, athlete_name TEXT,
                club TEXT, bib TEXT, place INTEGER, athlete_age INTEGER, division TEXT, time_display TEXT, time_seconds INTEGER, points INTEGER);
            INSERT INTO wp_pausatf_results (id,event_id,athlete_name,club,bib,place,points) VALUES
                (1,1,'O''Neil, Lee','@Club','003',1,0),
                (2,1,'María <Runner>','West','004',1,2),
                (3,2,'Private',NULL,NULL,2,3),
                (4,3,'Protected',NULL,NULL,3,4),
                (5,4,'Unrelated',NULL,NULL,4,5)");
        $GLOBALS['pausatf_test_hooks'] = [];
        $GLOBALS['download_headers'] = [];
    }

    public function test_older_wordpress_loaders_keep_configuration_and_module_type(): void {
        require __DIR__ . '/../public/class-frontend-display.php';
        $inline = '<script type="text/javascript" id="pausatf-frontend-js-extra">var config = {};</script>';
        foreach ([
            "<script type='text/javascript' src='/blog/frontend.js' id='pausatf-frontend-js'></script>",
            '<script id="pausatf-frontend-js" nonce="abc" src="/blog/frontend.js"></script>',
        ] as $tag) {
            $result = FrontendDisplay::legacy_module_tag($inline . $tag, 'pausatf-frontend');
            self::assertStringStartsWith($inline . '<script type="module" ', $result);
            self::assertSame(2, substr_count($result, ' type='));
            self::assertStringContainsString('/blog/frontend.js', $result);
            self::assertSame($result, FrontendDisplay::legacy_module_tag($result, 'pausatf-frontend'));
            self::assertSame($tag, FrontendDisplay::legacy_module_tag($tag, 'unrelated'));
        }
    }

    public function test_hooks_registered_during_init_and_nonce_checked(): void {
        require __DIR__ . '/../includes/class-data-exporter.php';
        $hooks = $GLOBALS['pausatf_test_hooks'];
        self::assertArrayHasKey('wp_ajax_pausatf_export', $hooks);
        self::assertArrayHasKey('template_redirect', $hooks);
        $_GET = ['pausatf_export' => 'csv', 'event_id' => '1'];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(403);
        $hooks['template_redirect'][0][0]();
    }

    public function test_table_works_when_export_feature_is_disabled(): void {
        require __DIR__ . '/../public/class-frontend-display.php';
        $table = FrontendDisplay::instance()->render_interactive_table(['event_id' => 1]);
        self::assertStringContainsString('María', $table);
        self::assertStringNotContainsString('pausatf_export=', $table);
        require __DIR__ . '/../includes/class-data-exporter.php';
        $table = FrontendDisplay::instance()->render_interactive_table(['event_id' => 1]);
        self::assertStringContainsString('pausatf_export=csv', $table);
        self::assertStringContainsString('pausatf_export=pdf', $table);
    }

    public function test_warm_summary_keeps_performances_live_and_rechecks_event_visibility(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        $display = FrontendDisplay::instance();
        $attrs = ['event_id' => 1];
        $wpdb->db->exec("UPDATE wp_pausatf_results SET division='Masters' WHERE event_id=1");
        $first = $display->render_interactive_table($attrs);
        self::assertStringContainsString('Masters', $first);
        self::assertSame(3, $wpdb->queries);
        $wpdb->db->exec("UPDATE wp_pausatf_results SET club='New Club' WHERE event_id=1");
        $_GET = ['pausatf_table_1' => ['q' => 'New Club']];
        $warm = $display->render_interactive_table($attrs);
        self::assertStringContainsString('New Club', $warm);
        self::assertSame(5, $wpdb->queries);
        $cached = json_encode($GLOBALS['event_cache'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('Masters', $cached);
        foreach (['New Club', 'María', 'Runner', 'athlete_name'] as $term) {
            self::assertStringNotContainsString($term, $cached);
        }
        foreach (["post_password='set'", "post_password='', post_status='private'", "post_status='draft'"] as $change) {
            $wpdb->db->exec("UPDATE wp_posts SET $change WHERE ID=1");
            self::assertStringContainsString('Event not found', $display->render_interactive_table($attrs));
        }
        self::assertSame(8, $wpdb->queries);
    }

    public function test_late_cache_fill_is_unreachable_after_a_concurrent_commit(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        $display = FrontendDisplay::instance();
        $attrs = ['event_id' => 1];
        $wpdb->db->exec("UPDATE wp_pausatf_results SET division='Before' WHERE event_id=1");
        $GLOBALS['before_summary_store'] = static function () use ($wpdb): void {
            $wpdb->db->exec("UPDATE wp_pausatf_results SET division='After' WHERE event_id=1");
            EventSummaryCache::invalidate(1);
        };
        $first = $display->render_interactive_table($attrs);
        self::assertStringNotContainsString('Before', $first);
        self::assertStringContainsString('value="After"', $first);
        $current = $display->render_interactive_table($attrs);
        self::assertStringNotContainsString('Before', $current);
        self::assertStringContainsString('value="After"', $current);
        self::assertSame(7, $wpdb->queries);
        self::assertSame($current, $display->render_interactive_table($attrs));
        self::assertSame(9, $wpdb->queries);
    }

    public function test_local_filters_match_rows_between_commit_and_invalidation(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        $display = FrontendDisplay::instance();
        $wpdb->db->exec("UPDATE wp_pausatf_results SET division='Before' WHERE event_id=1");
        $GLOBALS['before_summary_store'] = static function () use ($wpdb): void {
            $wpdb->db->exec("UPDATE wp_pausatf_results SET division='After' WHERE event_id=1");
        };
        $html = $display->render_interactive_table(['event_id' => 1]);
        self::assertStringNotContainsString('Before', $html);
        self::assertSame(1, substr_count($html, 'value="After"'));
        self::assertSame(2, substr_count($html, 'data-division="After"'));
        $wpdb->db->exec("UPDATE wp_pausatf_results SET division='0' WHERE id=1");
        $wpdb->db->exec("DELETE FROM wp_pausatf_results WHERE id=2");
        $html = $display->render_interactive_table(['event_id' => 1]);
        self::assertStringContainsString('class="pausatf-total-count">1<', $html);
        self::assertStringContainsString('value="0"', $html);
        self::assertStringNotContainsString('Before', $html);
    }

    public function test_append_during_summary_fill_does_not_strand_runner_501(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        $display = FrontendDisplay::instance();
        $attrs = ['event_id' => 1, 'per_page' => 50];
        $wpdb->db->exec("WITH RECURSIVE field(n) AS (SELECT 3 UNION ALL SELECT n+1 FROM field WHERE n < 500)
            INSERT INTO wp_pausatf_results (event_id, place, athlete_name) SELECT 1, n, 'Runner ' || n FROM field");
        $GLOBALS['before_summary_store'] = static function () use ($wpdb): void {
            $wpdb->db->exec("INSERT INTO wp_pausatf_results (event_id, place, athlete_name, division)
                VALUES (1,501,'Late runner','New division')");
            // The reader observes committed rows just before writer invalidation.
        };
        $first = $display->render_interactive_table($attrs);
        self::assertStringContainsString('data-paged="1"', $first);
        self::assertStringContainsString('class="pausatf-total-count">501', $first);
        self::assertStringContainsString('value="New division"', $first);
        self::assertSame(50, substr_count($first, '<tr data-division='));
        self::assertStringContainsString('Next page', $first);
        $_GET = ['pausatf_table_1' => ['page' => '11']];
        $last = $display->render_interactive_table($attrs);
        self::assertStringContainsString('Late runner', $last);
        self::assertStringNotContainsString('Next page', $last);
    }

    public function test_paged_summary_matches_a_replacement_during_the_row_read(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        $wpdb->db->exec("UPDATE wp_pausatf_results SET division = 'Old';
            WITH RECURSIVE field(n) AS (SELECT 3 UNION ALL SELECT n+1 FROM field WHERE n < 501)
            INSERT INTO wp_pausatf_results (event_id, place, athlete_name, division)
            SELECT 1, n, 'Runner ' || n, 'Old' FROM field");
        $display = FrontendDisplay::instance();
        $attrs = ['event_id' => 1];
        self::assertStringContainsString('value="Old"', $display->render_interactive_table($attrs));
        $wpdb->before_results = static function (string $sql) use ($wpdb): void {
            if (str_contains($sql, 'SELECT r.place,')) {
                $wpdb->before_results = null;
                $wpdb->db->exec("UPDATE wp_pausatf_results SET division = 'Revised' WHERE event_id = 1");
                EventSummaryCache::invalidate(1);
            }
        };
        $html = $display->render_interactive_table($attrs);
        self::assertStringContainsString('value="Revised"', $html);
        self::assertStringNotContainsString('value="Old"', $html);
        self::assertSame(50, substr_count($html, 'data-division="Revised"'));
    }

    public function test_a_second_commit_during_a_late_fill_does_not_mix_versions(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        $_GET = ['pausatf_table_1' => ['page' => '1']];
        $GLOBALS['before_summary_store'] = static function () use ($wpdb): void {
            $wpdb->db->exec("UPDATE wp_pausatf_results SET division = 'First' WHERE event_id = 1");
            EventSummaryCache::invalidate(1);
        };
        $wpdb->before_results = static function (string $sql) use ($wpdb): void {
            if (str_contains($sql, 'SELECT r.place,')) {
                $wpdb->before_results = null;
                $wpdb->db->exec("UPDATE wp_pausatf_results SET division = 'Latest' WHERE event_id = 1");
                EventSummaryCache::invalidate(1);
            }
        };
        $html = FrontendDisplay::instance()->render_interactive_table(['event_id' => 1]);
        self::assertStringContainsString('value="Latest"', $html);
        self::assertStringNotContainsString('value="First"', $html);
        self::assertSame(2, substr_count($html, 'data-division="Latest"'));
    }

    public function test_repeated_invalidation_stops_after_one_table_retry(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        $_GET = ['pausatf_table_1' => ['page' => '1']];
        $reads = 0;
        $wpdb->before_results = static function (string $sql) use (&$reads): void {
            if (str_contains($sql, 'SELECT r.place,')) {
                ++$reads;
                EventSummaryCache::invalidate(1);
            }
        };
        $html = FrontendDisplay::instance()->render_interactive_table(['event_id' => 1]);
        self::assertSame(2, $reads);
        self::assertStringContainsString('Results changed.', $html);
        self::assertStringNotContainsString('pausatf-total-count', $html);
    }

    public function test_a_withdrawal_during_paging_hides_the_cached_summary(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        $display = FrontendDisplay::instance();
        $attrs = ['event_id' => 1];
        $wpdb->db->exec("UPDATE wp_pausatf_results SET division = 'Masters'");
        $_GET = ['pausatf_table_1' => ['page' => '1']];
        self::assertStringContainsString('value="Masters"', $display->render_interactive_table($attrs));
        $wpdb->before_results = static function (string $sql) use ($wpdb): void {
            if (str_contains($sql, 'SELECT r.place,')) {
                $wpdb->db->exec("UPDATE wp_posts SET post_status = 'draft' WHERE ID = 1");
            }
        };
        $html = $display->render_interactive_table($attrs);
        self::assertStringContainsString('Event not found', $html);
        self::assertStringNotContainsString('Masters', $html);
        self::assertStringNotContainsString('pausatf-total-count', $html);
    }

    public function test_event_eviction_group_reset_and_unavailable_cache_fall_back_to_sql(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        $display = FrontendDisplay::instance();
        $attrs = ['event_id' => 1];
        $first = $display->render_interactive_table($attrs);
        EventSummaryCache::invalidate(2);
        self::assertSame($first, $display->render_interactive_table($attrs));
        self::assertSame(5, $wpdb->queries);
        // A fixed division has its own SQL scope and must not poison the whole event.
        $display->render_interactive_table($attrs + ['division' => 'Open']);
        self::assertSame(9, $wpdb->queries); // Empty division also confirms event visibility.
        $GLOBALS['cache_clock'] = 61;
        self::assertSame($first, $display->render_interactive_table($attrs));
        self::assertSame(12, $wpdb->queries);
        EventSummaryCache::clear();
        self::assertSame($first, $display->render_interactive_table($attrs));
        self::assertSame(15, $wpdb->queries);
        $GLOBALS['cache_groups'] = true;
        EventSummaryCache::clear();
        self::assertSame([], $GLOBALS['cache_flushes'] ?? []);
        $GLOBALS['cache_add_disabled'] = true;
        self::assertSame($first, $display->render_interactive_table($attrs));
        self::assertSame($first, $display->render_interactive_table($attrs));
        self::assertSame(21, $wpdb->queries);
    }

    public function test_table_pages_and_sorts_all_finishers_before_slicing(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        $display = FrontendDisplay::instance();
        $insert = $wpdb->db->prepare('INSERT INTO wp_pausatf_results
            (event_id, athlete_name, club, place, division, points, time_seconds) VALUES (1,?,?,?,?,?,?)');
        for ($i = 3; $i <= 505; ++$i) {
            $insert->execute([sprintf('Runner %03d', $i), $i === 505 ? 'A_100%' : 'AX100X',
                intdiv($i, 2) + 2, $i === 505 ? '0' : 'Open', $i, 600 - $i]);
        }
        $atts = ['event_id' => 1, 'per_page' => '50'];
        $first = $display->render_interactive_table($atts);
        self::assertStringContainsString('data-paged="1"', $first);
        self::assertStringContainsString('value="0"', $first);
        self::assertStringContainsString('class="pausatf-total-count">505', $first);
        self::assertStringNotContainsString('Runner 051', $first);
        self::assertSame(50, substr_count($first, '<tr data-division='));
        self::assertStringContainsString('Next page', $first);
        self::assertStringNotContainsString('Previous page', $first);

        $_GET = ['page_id' => '45', 'pausatf_table_1' => ['page' => '11']];
        $last = $display->render_interactive_table($atts);
        self::assertStringContainsString('name="page_id" value="45"', $last);
        self::assertStringContainsString('Runner 501', $last);
        self::assertStringContainsString('Runner 505', $last);
        self::assertSame(5, substr_count($last, '<tr data-division='));
        self::assertStringNotContainsString('Next page', $last);
        self::assertStringContainsString('Previous page', $last);

        foreach (['time', '-points', '-place', '-name'] as $sort) {
            $_GET = ['pausatf_table_1' => ['sort' => $sort]];
            $html = $display->render_interactive_table($atts);
            self::assertStringContainsString('aria-sort=', $html);
            self::assertStringContainsString('Runner 505', $html);
            self::assertStringNotContainsString('Runner 005', $html);
        }
        $_GET = ['pausatf_table_1' => ['q' => '_100%', 'division' => '0']];
        $club = $display->render_interactive_table($atts);
        self::assertSame(1, substr_count($club, '<tr data-division='));
        self::assertStringContainsString('Runner 505', $club);
        self::assertStringNotContainsString('Next page', $club);
        self::assertSame(15, $wpdb->queries); // Seven post checks, one summary, seven bounded pages.
        $external = $display->render_interactive_table($atts + ['filterable' => 'false']);
        self::assertStringContainsString('type="hidden" name="pausatf_table_1[division]" value="0"', $external);
        self::assertStringContainsString('type="hidden" name="pausatf_table_1[q]" value="_100%"', $external);
        self::assertSame(1, substr_count($external, '<tr data-division='));
        self::assertStringContainsString('Runner 505', $external);
    }

    public function test_new_finisher_at_the_boundary_still_has_a_next_page(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        $wpdb->db->exec("WITH RECURSIVE entrants(n) AS (SELECT 3 UNION ALL SELECT n+1 FROM entrants WHERE n<500)
            INSERT INTO wp_pausatf_results (event_id, athlete_name, place, division)
            SELECT 1, 'Runner ' || n, n, 'Open' FROM entrants");
        $wpdb->before_results = static function ($sql) use ($wpdb): void {
            if (str_contains($sql, 'SELECT r.place,')) {
                $wpdb->before_results = null;
                $wpdb->db->exec("INSERT INTO wp_pausatf_results (event_id, athlete_name, place, division)
                    VALUES (1, 'Last entrant', 501, 'Masters')");
            }
        };
        $display = FrontendDisplay::instance();
        $atts = ['event_id' => 1, 'per_page' => 50];
        $first = $display->render_interactive_table($atts);
        self::assertStringContainsString('data-paged="1"', $first);
        self::assertSame(50, substr_count($first, '<tr data-division='));
        self::assertStringContainsString('Next page', $first);
        self::assertStringContainsString('class="pausatf-total-count">501', $first);
        self::assertStringContainsString('value="Masters"', $first);
        $_GET = ['pausatf_table_1' => ['page' => 11]];
        self::assertStringContainsString('Last entrant', $display->render_interactive_table($atts));
    }

    public function test_filter_spelling_survives_grouping_and_withdrawal(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        $wpdb->db->exec("UPDATE wp_pausatf_results SET division = 'Open'");
        $display = FrontendDisplay::instance();
        foreach (['open', 'Retired & Guest'] as $value) {
            $_GET = ['pausatf_table_1' => ['division' => $value]];
            $table = $display->render_interactive_table(['event_id' => 1]);
            self::assertStringContainsString('value="' . esc_attr($value) . '" selected="selected"', $table);
        }
    }

    public function test_oversize_search_keeps_an_editable_form_without_a_result_query(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        $input = str_repeat('界', 256);
        $_GET = ['pausatf_table_1' => ['q' => $input, 'division' => 'Masters']];
        $html = FrontendDisplay::instance()->render_interactive_table(['event_id' => 1]);
        self::assertSame(1, $wpdb->queries);
        self::assertStringContainsString('value="' . $input . '"', $html);
        self::assertStringContainsString('aria-invalid="true"', $html);
        self::assertStringContainsString('aria-describedby=', $html);
        self::assertStringContainsString('255', $html);
        self::assertStringContainsString('value="Masters"', $html);
        self::assertStringContainsString('Apply filters', $html);
    }

    public function test_fixed_division_and_zero_points_work_on_both_shortcodes(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        require __DIR__ . '/../public/class-shortcodes.php';
        $wpdb->db->exec("UPDATE wp_pausatf_results SET division = CASE WHEN id = 1 THEN '0' ELSE 'Open' END");
        $atts = ['event_id' => 1, 'division' => '0'];
        $interactive = FrontendDisplay::instance()->render_interactive_table($atts);
        self::assertStringNotContainsString('data-filter="division"', $interactive);
        foreach ([$interactive, \PAUSATF\Results\Shortcodes::instance()->render_results($atts)] as $html) {
            self::assertStringContainsString('Neil, Lee', $html);
            self::assertStringContainsString('0.0', $html);
            self::assertStringNotContainsString('María', $html);
        }
        self::assertStringContainsString('Event not found', FrontendDisplay::instance()->render_interactive_table(['event_id' => 3]));
        self::assertStringContainsString('specify an event', FrontendDisplay::instance()->render_interactive_table(''));
    }

    public function test_clock_sort_uses_fractions_unformatted_seconds_and_stable_ties(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        $wpdb->db->exec("INSERT INTO wp_pausatf_results (event_id,athlete_name,place,time_display,time_seconds) VALUES
            (1,'Later',3,'1:00.7',61), (1,'Earlier',4,'1:00.2',61), (1,'Whole',5,NULL,61),
            (1,'Equal',6,'1:00.2',60), (1,'Hours',7,'25:00:01.1',90002), (1,'No time',8,'DNF',NULL)");
        $display = FrontendDisplay::instance();
        $small = $display->render_interactive_table(['event_id' => 1]);
        self::assertStringContainsString('0:01:01', $small);
        $_GET = ['pausatf_table_1' => ['sort' => 'time']];
        $sorted = $display->render_interactive_table(['event_id' => 1, 'per_page' => 5]);
        preg_match_all('/<strong>(.*?)<\/strong>/', $sorted, $names);
        self::assertSame(['Earlier', 'Equal', 'Later', 'Whole', 'Hours'], $names[1]);
        $_GET = ['pausatf_table_1' => ['sort' => '-time']];
        $sorted = $display->render_interactive_table(['event_id' => 1, 'per_page' => 5]);
        preg_match_all('/<strong>(.*?)<\/strong>/', $sorted, $names);
        self::assertSame(['Hours', 'Whole', 'Later', 'Earlier', 'Equal'], $names[1]);
        $remote = $this->ajax_filter(['format' => 'rows', 'search' => 'Whole']);
        self::assertSame('0:01:01', $remote['rows'][0]['time_display']);
    }

    public function test_invalid_table_inputs_do_not_query_rows(): void {
        global $wpdb;
        require __DIR__ . '/../public/class-frontend-display.php';
        foreach ([['page' => [3]], ['sort' => 'other'], ['page' => (string) PHP_INT_MAX],
            ['division' => ['Open']], ['q' => str_repeat('界', 256)], 'string'] as $input) {
            $_GET = ['pausatf_table_1' => $input];
            self::assertStringContainsString('Invalid results filters',
                FrontendDisplay::instance()->render_interactive_table(['event_id' => 1]));
        }
        self::assertSame(6, $wpdb->queries); // Only event visibility checks.
    }

    private function ajax_filter(array $params, int $status = 200): array {
        unset($GLOBALS['table_ajax']);
        $_POST = $params + ['event_id' => '1', 'nonce' => 'test-pausatf_frontend'];
        try {
            FrontendDisplay::instance()->ajax_filter_results();
            self::fail('Expected an AJAX response');
        } catch (\RuntimeException $e) {
            self::assertSame($status, $e->getCode());
        }
        return $GLOBALS['table_ajax'] ?? [];
    }

    public function test_ajax_exposes_only_display_fields_and_keeps_legacy_html(): void {
        require __DIR__ . '/../public/class-frontend-display.php';
        $params = ['format' => 'rows'];
        $rows = $this->ajax_filter($params + ['search' => "O\\'Neil"]);
        self::assertSame(1, $rows['count']);
        self::assertSame('0.0', $rows['rows'][0]['points_label']);
        self::assertEqualsCanonicalizing(['athlete_name', 'division', 'place', 'points', 'points_label',
            'club', 'time_display', 'athlete_age'], array_keys($rows['rows'][0]));
        self::assertArrayNotHasKey('html', $rows);
        self::assertSame([], $this->ajax_filter($params + ['event_id' => 2])['rows']);
        self::assertSame([], $this->ajax_filter($params + ['event_id' => 3])['rows']);
        $legacy = $this->ajax_filter(['search' => 'West']);
        self::assertSame(1, $legacy['count']);
        self::assertStringContainsString('María &lt;Runner&gt;', $legacy['html']);
        self::assertStringNotContainsString('Neil', $legacy['html']);
        $this->ajax_filter(['division' => ['Open']], 400);
        $this->ajax_filter(['event_id' => [1]], 400);
        $this->ajax_filter(['nonce' => ''], 403);
    }

    public function test_csv_contract_and_source_values(): void {
        require __DIR__ . '/../includes/class-data-exporter.php';
        ob_start();
        DataExporter::instance()->export_csv();
        $csv = ob_get_clean();
        self::assertStringStartsWith("\xEF\xBB\xBFPlace,Name,Age,Division,Time,Points,Club,Bib,Event,Date", $csv);
        $rows = explode("\n", trim($csv));
        self::assertCount(3, $rows);
        $row = str_getcsv($rows[1], ',', '"', '');
        self::assertSame(['1', "O'Neil, Lee", '', '', '', '0', "'@Club", '003', 'Mile & Relay', '1998-09-12'], $row);
        self::assertSame('@Club', $GLOBALS['wpdb']->db->query('SELECT club FROM wp_pausatf_results WHERE id = 1')->fetchColumn());
    }

    public function test_database_failure_does_not_look_like_an_empty_download(): void {
        require __DIR__ . '/../includes/class-data-exporter.php';
        $exporter = DataExporter::instance();
        ob_start();
        $exporter->export_csv(1, 'No matches');
        self::assertSame(1, substr_count(ob_get_clean(), "\n"));

        $GLOBALS['download_headers'] = [];
        $GLOBALS['wpdb']->last_error = 'Could not read wp_pausatf_results';
        foreach (['export_csv', 'export_pdf'] as $method) {
            try {
                $exporter->$method();
                self::fail('Expected a failed download.');
            } catch (\RuntimeException $e) {
                self::assertSame(500, $e->getCode());
                self::assertStringNotContainsString('wp_pausatf_results', $e->getMessage());
            }
        }
        self::assertSame([], $GLOBALS['download_headers']);
    }

    public function test_quotes_and_trailing_backslashes_round_trip_without_shifting_columns(): void {
        require __DIR__ . '/../includes/class-data-exporter.php';
        $name = 'Lee \\"L", West\\';
        $GLOBALS['wpdb']->db->prepare('UPDATE wp_pausatf_results SET athlete_name = ? WHERE id = 1')->execute([$name]);
        ob_start();
        DataExporter::instance()->export_csv(1);
        $row = str_getcsv(explode("\n", ob_get_clean())[1], ',', '"', '');
        self::assertCount(10, $row);
        self::assertSame($name, $row[1]);
        self::assertSame('003', $row[7]);
    }

    public function test_repeated_calendar_meta_does_not_duplicate_finishers(): void {
        require __DIR__ . '/../includes/class-data-exporter.php';
        $GLOBALS['wpdb']->db->exec("INSERT INTO wp_postmeta VALUES (1,'_pausatf_event_start','1998-09-12 08:00:00')");
        ob_start();
        DataExporter::instance()->export_csv();
        $csv = ob_get_clean();
        self::assertSame(1, substr_count($csv, 'María'));
        self::assertSame(2, substr_count($csv, '1998-09-12'));
    }

    public function test_export_orders_competition_days_and_preserves_ties_after_timezone_conversion(): void {
        require __DIR__ . '/../includes/class-data-exporter.php';
        $GLOBALS['wpdb']->db->exec("UPDATE wp_posts SET post_status = 'publish' WHERE ID = 2;
            INSERT INTO wp_postmeta VALUES (2,'_pausatf_event_start','1998-09-14T01:00:00Z'),
                                         (2,'_pausatf_event_timezone','America/Los_Angeles')");
        ob_start();
        DataExporter::instance()->export_csv();
        $rows = explode("\n", trim(ob_get_clean()));
        self::assertStringEndsWith('1998-09-13', $rows[1]);
        self::assertStringContainsString('Neil', $rows[2]);
        self::assertStringContainsString('María', $rows[3]);
    }

    public function test_printable_page_uses_locale_and_escapes_results(): void {
        require __DIR__ . '/../includes/class-data-exporter.php';
        ob_start();
        DataExporter::instance()->export_pdf(1, 'María');
        $page = ob_get_clean();
        self::assertStringContainsString('lang="fr-FR"', $page);
        self::assertStringContainsString('María &lt;Runner&gt;', $page);
        self::assertStringContainsString('Mile &amp; Relay', $page);
        self::assertStringNotContainsString("Neil", $page);
        self::assertSame(7, substr_count($page, 'scope="col"'));
    }

    public function test_unavailable_events_have_no_download_or_filename(): void {
        require __DIR__ . '/../includes/class-data-exporter.php';
        foreach (['export_csv', 'export_pdf'] as $method) {
            foreach ([2, 3, 4, 99] as $id) {
                try {
                    DataExporter::instance()->$method($id);
                    self::fail('Expected an unavailable result.');
                } catch (\RuntimeException $e) {
                    self::assertSame(404, $e->getCode());
                }
                self::assertSame([], $GLOBALS['download_headers']);
            }
        }
    }

    public function test_share_urls_require_visible_events(): void {
        require __DIR__ . '/../includes/class-certificates.php';
        $certificates = new Certificates();
        self::assertStringContainsString('twitter.com', $certificates->get_share_url(1, 'twitter'));
        foreach ([3, 4, 5, 99] as $id) {
            self::assertSame('', $certificates->get_share_url($id, 'twitter'));
            self::assertFalse($certificates->generate_certificate($id));
        }
    }

    public function test_large_event_is_complete_and_broad_export_is_not_silently_truncated(): void {
        require __DIR__ . '/../includes/class-data-exporter.php';
        $GLOBALS['wpdb']->db->exec("WITH RECURSIVE n(x) AS (VALUES(1) UNION ALL SELECT x+1 FROM n WHERE x < 10001)
            INSERT INTO wp_pausatf_results (event_id, athlete_name, place) SELECT 1, 'Finisher ' || x, x FROM n");
        ob_start();
        DataExporter::instance()->export_csv(1);
        $csv = ob_get_clean();
        self::assertSame(10004, substr_count($csv, "\n"));
        self::assertStringContainsString('Finisher 10001', $csv);
        $GLOBALS['download_headers'] = [];
        try {
            DataExporter::instance()->export_csv();
            self::fail('An oversized archive must not look like a complete export.');
        } catch (\RuntimeException $e) {
            self::assertSame(413, $e->getCode());
        }
        self::assertSame([], $GLOBALS['download_headers']);
    }

    public function test_shortcodes_do_not_offer_unavailable_artifacts(): void {
        require __DIR__ . '/../includes/class-certificates.php';
        $certificates = new Certificates();
        foreach (['3', 4, '5', 99, '1bad', [1], -1] as $id) {
            self::assertSame('', $certificates->shortcode_share(['result_id' => $id]));
            self::assertSame('', $certificates->shortcode_download(['result_id' => $id]));
        }
        $GLOBALS['wpdb']->queries = 0;
        $share = $certificates->shortcode_share(['result_id' => '1']);
        self::assertStringContainsString('twitter.com', $share);
        self::assertStringContainsString('facebook.com', $share);
        self::assertSame(1, $GLOBALS['wpdb']->queries);
        self::assertStringContainsString('result_id=1', $certificates->shortcode_download(['result_id' => 1]));
    }

    public function test_certificate_template_needs_proof_in_the_stored_result(): void {
        require __DIR__ . '/../includes/class-certificates.php';
        $db = $GLOBALS['wpdb']->db;
        $db->exec('ALTER TABLE wp_pausatf_results ADD COLUMN division_place INTEGER');
        $db->exec("CREATE TABLE wp_pausatf_records (source_result_id INTEGER, verified INTEGER)");
        $db->exec("INSERT INTO wp_pausatf_results (id,event_id,athlete_name,place,division,division_place,time_display)
            VALUES (900,1,'Winner',1,'M40',1,'16:00'), (901,1,'Runner',7,'M40',3,'19:00'), (902,1,'Stopped',8,'M40',4,'DNF')");
        $db->exec('INSERT INTO wp_pausatf_records VALUES (900,1), (901,0)');
        $certificates = new Certificates();
        $load = new \ReflectionMethod($certificates, 'load_result');
        $proven = new \ReflectionMethod($certificates, 'proven_template');
        $resolve = static fn(int $id, string $template) => $proven->invoke($certificates, $load->invoke($certificates, $id), $template);
        foreach (['overall_winner', 'age_group_winner', 'record_holder'] as $template) {
            self::assertSame($template, $resolve(900, $template));
            self::assertSame('finisher', $resolve(901, $template));
        }
        self::assertSame('finisher', $resolve(900, 'pr'));
        self::assertNull($resolve(902, 'finisher'));
        self::assertFalse($certificates->generate_certificate(902, 'finisher'));
        self::assertSame('', $certificates->shortcode_download(['result_id' => 902]));
    }

    public function test_share_card_text_is_enlarged_without_a_font_file(): void {
        if (!function_exists('imagecreatetruecolor')) {
            self::markTestSkipped('gd is not available.');
        }
        require __DIR__ . '/../includes/class-certificates.php';
        $image = imagecreatetruecolor(400, 100);
        $white = imagecolorallocate($image, 255, 255, 255);
        (new \ReflectionMethod(Certificates::class, 'draw_centered_text'))
            ->invoke(new Certificates(), $image, 'HHHH', '/missing.ttf', 48, $white, 200, 90);

        $lit = [];
        for ($y = 0; $y < 100; $y++) {
            for ($x = 0; $x < 400; $x++) {
                if (imagecolorat($image, $x, $y) !== 0) {
                    $lit[] = $y;
                    break;
                }
            }
        }
        self::assertGreaterThan(30, max($lit) - min($lit));
    }

    public function test_invalid_ajax_result_ids_are_rejected_before_querying(): void {
        require __DIR__ . '/../includes/class-certificates.php';
        $certificates = new Certificates();
        foreach (['ajax_generate_certificate', 'ajax_generate_share_card'] as $handler) {
            $_GET = ['result_id' => ['1']];
            try {
                $certificates->$handler();
                self::fail('Expected a missing result.');
            } catch (\RuntimeException $e) {
                self::assertSame(404, $e->getCode());
            }
        }
        self::assertSame(0, $GLOBALS['wpdb']->queries);
    }

    public function test_certificate_cache_changes_with_calendar_edits(): void {
        require __DIR__ . '/../includes/class-certificates.php';
        $certificates = new Certificates();
        $load = new \ReflectionMethod($certificates, 'load_result');
        $version = new \ReflectionMethod($certificates, 'row_version');
        $current = static fn() => $version->invoke($certificates, $load->invoke($certificates, 1));
        $GLOBALS['results_test_meta'][1]['_event_location'] = 'Historical venue';
        self::assertSame('Historical venue', $load->invoke($certificates, 1)['event_location']);
        $original = $current();
        self::assertSame($original, $current());
        $GLOBALS['results_test_meta'][1]['_pausatf_event_start'] = '1998-09-13 10:00:00';
        $updated = $current();
        self::assertNotSame($original, $updated);
        $GLOBALS['results_test_meta'][1]['_pausatf_event_location'] = 'Test venue';
        self::assertNotSame($updated, $current());
    }

    public function test_missing_certificate_dates_are_not_invented(): void {
        require __DIR__ . '/../includes/class-certificates.php';
        $certificates = new Certificates();
        $format = new \ReflectionMethod($certificates, 'display_date');
        self::assertSame('', $format->invoke($certificates, ''));
        self::assertSame('Spring 1997', $format->invoke($certificates, 'Spring 1997'));
        self::assertSame('September 12, 1998', $format->invoke($certificates, '1998-09-12'));
    }

    public function test_invalid_filters_do_not_broaden_a_download(): void {
        require __DIR__ . '/../includes/class-data-exporter.php';
        foreach ([['event_id' => ['1']], ['event_id' => '-1'], ['event_id' => PHP_INT_MAX . '1'], ['athlete' => '<br>'], ['athlete' => []]] as $params) {
            $_GET = $params + ['pausatf_export' => 'csv', '_wpnonce' => \PAUSATF\Results\wp_create_nonce('pausatf_export')];
            try {
                DataExporter::instance()->handle_export_request();
                self::fail('Expected invalid export parameters.');
            } catch (\RuntimeException $e) {
                self::assertSame(400, $e->getCode());
            }
        }
        self::assertSame(0, $GLOBALS['wpdb']->queries);
    }
}
