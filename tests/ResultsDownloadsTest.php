<?php
/** Downloads from published result tables and their shortcode links. */
namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Certificates;
use PAUSATF\Results\DataExporter;
use PAUSATF\Results\FrontendDisplay;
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
        require_once __DIR__ . '/../includes/class-public-results.php';
        require_once __DIR__ . '/../includes/class-event-date.php';
        $db = new \Pdo\Sqlite('sqlite::memory:');
        $GLOBALS['wpdb'] = new PublicResultsWpdb($db);
        $db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_password TEXT, post_title TEXT);
            INSERT INTO wp_posts VALUES (1,'pausatf_event','publish','','Mile & Relay'),
                (2,'pausatf_event','draft','','Hidden race'),(3,'pausatf_event','publish','set','Locked'),
                (4,'page','publish','','Unrelated');
            CREATE TABLE wp_postmeta (post_id INTEGER, meta_key TEXT, meta_value TEXT);
            INSERT INTO wp_postmeta VALUES (1,'_pausatf_event_start','1998-09-12 08:00:00');
            CREATE TABLE wp_pausatf_results (id INTEGER PRIMARY KEY, event_id INTEGER, athlete_name TEXT,
                club TEXT, bib TEXT, place INTEGER, athlete_age INTEGER, division TEXT, time_display TEXT, points INTEGER);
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
