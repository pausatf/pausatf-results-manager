<?php

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Admin\AdminImport;
use PAUSATF\Results\Admin\AdminSettings;
use PAUSATF\Results\Parsers\ParsedResults;
use PAUSATF\Results\ResultsImporter;
use PAUSATF\Results\Storage\ResultsRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ImportReviewTest extends TestCase
{
    private const SOURCE = 'https://example.test/data/2001/Spring.html';
    private \PDO $db;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requires pdo_sqlite.');
        }
        require __DIR__ . '/fixtures/review-sources.php';
        $this->db = $GLOBALS['wpdb']->db;
    }

    private function ajax(array $payload, bool $success): mixed
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $payload + ['_wpnonce' => wp_create_nonce('pausatf_ajax')];
        try {
            AdminSettings::ajax_reparse_all();
            self::fail('No JSON response.');
        } catch (\RuntimeException $response) {
            self::assertSame($success ? 'sent' : 'rejected', $response->getMessage());
            return $GLOBALS['review_json'];
        }
    }

    public function testBlankFirstIdentifierCannotHideAReviewedIdentifier(): void
    {
        $this->db->exec("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (9, '_pausatf_event_uid', ''), (9, '_pausatf_event_uid', 'reviewed')");
        self::assertInstanceOf(\WP_Error::class, ResultsRepository::resolve_event(
            new ParsedResults(), ['source_url' => self::SOURCE], str_repeat('f', 64)
        ));
        self::assertInstanceOf(\WP_Error::class, ResultsRepository::event_for_uid('reviewed'));
    }

    public function testOnePostWithTwoDifferentUidsCannotBeUpdatedByEitherIdentifier(): void
    {
        $this->db->exec("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (9, '_pausatf_event_uid', 'one'), (9, '_pausatf_event_uid', 'one')");
        self::assertSame(9, ResultsRepository::event_for_uid('one'));
        $this->db->exec("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (9, '_pausatf_event_uid', 'two')");
        foreach (['one', 'two'] as $uid) {
            self::assertInstanceOf(\WP_Error::class, ResultsRepository::event_for_uid($uid));
        }
    }

    public function testTitleFallbackUsesLocalCompetitionDayAndLegacyDateWhenStartIsInvalid(): void
    {
        $this->db->exec("ALTER TABLE wp_posts ADD post_title TEXT;
            UPDATE wp_posts SET post_title = 'Spring';
            INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (9, '_pausatf_event_start', '2025-05-01T01:00:00Z'),
                (9, '_pausatf_event_timezone', 'America/Los_Angeles'),
                (9, '_pausatf_event_date', '2001-04-08')");
        $source = new ParsedResults();
        $source->event_name = 'Spring';
        $source->event_date = '2025-04-30';
        $hash = str_repeat('0', 64);
        self::assertSame(9, ResultsRepository::resolve_event($source, [], $hash));
        $source->event_date = '2025-05-01';
        self::assertNull(ResultsRepository::resolve_event($source, [], $hash));
        $this->db->exec("UPDATE wp_postmeta SET meta_value = 'unknown' WHERE meta_key = '_pausatf_event_start'");
        $source->event_date = '2001-04-08';
        self::assertSame(9, ResultsRepository::resolve_event($source, [], $hash));
    }

    public function testFileAndUidConflictsCannotOverrideTheCompetitionDay(): void
    {
        $this->db->exec("ALTER TABLE wp_posts ADD post_title TEXT;
            UPDATE wp_posts SET post_title = 'Spring 5K';
            INSERT INTO wp_posts VALUES (10, 'private', 'pausatf_event', '', 'Winter');
            INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (9, '_pausatf_event_date', 'April 8, 2001'),
                (10, '_pausatf_event_uid', 'winter'), (10, '_pausatf_source_file', '/data/winter.html')");
        $source = new ParsedResults();
        $source->event_name = 'Spring 5K';
        $source->event_date = '2001-04-08';
        $hash = str_repeat('a', 64);
        $url = ['source_url' => self::SOURCE];
        self::assertSame(9, ResultsRepository::resolve_event($source, [], $hash));
        self::assertSame(9, ResultsRepository::resolve_event($source, $url, $hash));
        foreach ([['event_uid' => 'winter'], ['source_file' => '/data/winter.html']] as $other) {
            self::assertInstanceOf(\WP_Error::class, ResultsRepository::resolve_event($source, $other, $hash));
        }
        $this->db->exec("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (9, '_pausatf_pending_html_sha256', '$hash')");
        self::assertInstanceOf(\WP_Error::class, ResultsRepository::resolve_event($source, [], $hash));
        $hash = str_repeat('b', 64);
        $source->event_name = 'Spring 10K';
        self::assertInstanceOf(\WP_Error::class, ResultsRepository::resolve_event($source, $url, $hash));
        self::assertInstanceOf(\WP_Error::class, ResultsRepository::resolve_event($source, ['source_file' => '/data/winter.html']));
    }

    public function testOnlyOriginalUrlCanResumePendingHtml(): void
    {
        $hash = str_repeat('c', 64);
        $this->db->exec("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (9, '_pausatf_pending_html_sha256', '$hash')");
        $source = new ParsedResults();
        self::assertSame(9, ResultsRepository::resolve_event($source, ['source_url' => self::SOURCE], $hash));
        self::assertInstanceOf(\WP_Error::class, ResultsRepository::resolve_event(
            $source, ['source_url' => self::SOURCE . '?mirror'], $hash
        ));
    }

    public function testWriteLookupRequiresAnExactUniqueEventAndAgreesAcrossKeys(): void
    {
        $source = new ParsedResults();
        $hash = str_repeat('f', 64);
        $url = ['source_url' => self::SOURCE];
        $lookUp = static fn() => ResultsRepository::resolve_event($source, $url, $hash);
        $this->db->exec("INSERT INTO wp_posts VALUES (10, 'private', 'pausatf_event', ''), (11, 'publish', 'post', '');
            INSERT INTO wp_postmeta (post_id, meta_key, meta_value) SELECT 11, meta_key, meta_value FROM wp_postmeta WHERE post_id = 9;
            INSERT INTO wp_postmeta (post_id, meta_key, meta_value) SELECT 9, meta_key, meta_value FROM wp_postmeta WHERE post_id = 9");
        self::assertSame(9, $lookUp());
        self::assertInstanceOf(\WP_Error::class, ResultsRepository::resolve_event(
            $source, ['source_url' => strtolower(self::SOURCE)], $hash
        ));
        $this->db->exec("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (10, '_pausatf_import_html_sha256', '$hash')");
        self::assertInstanceOf(\WP_Error::class, $lookUp());
        $this->db->exec("DELETE FROM wp_postmeta WHERE post_id = 10;
            INSERT INTO wp_postmeta (post_id, meta_key, meta_value) SELECT 10, meta_key, meta_value FROM wp_postmeta WHERE post_id = 9");
        self::assertInstanceOf(\WP_Error::class, $lookUp());
    }

    public function testNewAndLegacyIdentifiersAndDatesCannotPickDifferentEvents(): void
    {
        $source = new ParsedResults();
        $url = ['source_url' => self::SOURCE];
        $hash = str_repeat('0', 64);
        $current = $source->fallback_event_uid($url);
        // Fixed identifier from the old URL format, independent of the current generator.
        $legacy = 'legacy-3ef5f06b9cf078ae0ae40360b2ff45d4';
        $this->db->exec("INSERT INTO wp_posts VALUES (10, 'publish', 'pausatf_event', '');
            INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (9, '_pausatf_event_uid', '$current'), (10, '_pausatf_event_uid', '$legacy')");
        self::assertInstanceOf(\WP_Error::class, ResultsRepository::resolve_event($source, $url, $hash));
        self::assertSame(9, ResultsRepository::event_for_uid($current));
        $this->db->exec("UPDATE wp_postmeta SET meta_value = '$current' WHERE post_id = 10");
        self::assertInstanceOf(\WP_Error::class, ResultsRepository::event_for_uid($current));
        $this->db->exec("DELETE FROM wp_postmeta WHERE meta_key = '_pausatf_event_uid';
            ALTER TABLE wp_posts ADD post_title TEXT;
            UPDATE wp_posts SET post_title = 'Spring';
            INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (9, '_pausatf_event_date', '2001-04-08'),
                (10, '_pausatf_event_start', '2001-04-08 09:00:00')");
        $source->event_name = 'Spring';
        $source->event_date = '2001-04-08';
        self::assertInstanceOf(\WP_Error::class, ResultsRepository::resolve_event($source, [], $hash));
        $this->db->exec("UPDATE wp_posts SET post_title = 'Other' WHERE ID = 10");
        self::assertSame(9, ResultsRepository::resolve_event($source, [], $hash));
    }

    public function testNativeAndAjaxReviewLeaveLogAndResultsIntact(): void
    {
        $before = $this->db->query('SELECT total_changes()')->fetchColumn();
        $legacy = $this->ajax([], true);
        self::assertStringContainsString('review=completed', $legacy['review_url']);
        self::assertSame([], $GLOBALS['review_requests']);
        $request = ['pausatf_check_source' => '2', 'import_url' => 'https://other.invalid/unknown'];
        $result = $this->ajax($request, true);
        self::assertStringContainsString('Source only: 0. Live only: 0.', $result['message']);
        self::assertSame(self::SOURCE, $GLOBALS['review_requests'][0][0]);
        self::assertSame(0, $GLOBALS['review_requests'][0][1]['redirection']);
        self::assertSame(AdminImport::MAX_UPLOAD_BYTES + 1, $GLOBALS['review_requests'][0][1]['limit_response_size']);
        $GLOBALS['review_response']['body'] = str_replace('17:00', '17:01', $GLOBALS['review_response']['body']);
        $html = review_screen([], $request + ['_wpnonce' => wp_create_nonce('pausatf_import')]);
        self::assertStringContainsString('Source only: 1. Live only: 1.', $html);
        self::assertSame($before, $this->db->query('SELECT total_changes()')->fetchColumn());
        self::assertSame([], $GLOBALS['settings_writes']);
    }

    public function testFullHtmlFetchUsesTheUploadByteLimitAndPreservesRedirects(): void
    {
        $importer = new ResultsImporter();
        $fetch = new \ReflectionMethod($importer, 'fetch_html');
        $limit = AdminImport::MAX_UPLOAD_BYTES;
        $GLOBALS['review_response']['body'] = str_repeat('x', $limit);

        self::assertSame($GLOBALS['review_response']['body'], $fetch->invoke($importer, self::SOURCE));
        self::assertSame($limit + 1, $GLOBALS['review_requests'][0][1]['limit_response_size']);
        self::assertArrayNotHasKey('redirection', $GLOBALS['review_requests'][0][1]);

        $GLOBALS['review_response']['body'] .= 'x';
        self::assertInstanceOf(\WP_Error::class, $fetch->invoke($importer, self::SOURCE));
        self::assertSame($limit + 1, $GLOBALS['review_requests'][1][1]['limit_response_size']);
    }

    public function testFilterAndCursorKeepDistinctCaseAndLatestAttempts(): void
    {
        $insert = $this->db->prepare("INSERT INTO wp_pausatf_imports (source_url, status) VALUES (?, 'completed')");
        $insert->execute([strtolower(self::SOURCE)]);
        for ($i = 0; $i < 38; ++$i) {
            $insert->execute([PAUSATF_LEGACY_SOURCE_URL . "2001/Meet$i.html"]);
        }
        $repository = new ResultsRepository();
        $first = $repository->review_sources('completed');
        self::assertCount(20, $first['rows']);
        self::assertSame(0, $first['newer']);
        $second = $repository->review_sources('completed', $first['older']);
        self::assertCount(20, $second['rows']);
        self::assertSame(0, $second['older']);
        self::assertSame($first, $repository->review_sources('completed', $second['newer'], true));
        $ids = array_column(array_merge($first['rows'], $second['rows']), 'id');
        self::assertSame([...range(43, 5), 2], $ids);
        self::assertSame([3], array_column($repository->review_sources('failed')['rows'], 'id'));
        self::assertSame([4], array_column($repository->review_sources('pending')['rows'], 'id'));
        self::assertStringContainsString('Older sources', review_screen());
        self::assertStringContainsString('Newer sources', review_screen(['older' => (string) $first['older']]));
        self::assertSame([], $GLOBALS['review_requests']);
    }

    public function testReviewDetectsChangedRanksAndScoringFieldsEvenWithAnOverallPlace(): void
    {
        $this->db->exec("DELETE FROM wp_pausatf_results WHERE id = 1;
            UPDATE wp_pausatf_results SET division_place = 1, athlete_age = 41, pace = '5:28',
                points = '20.50', payout = '0.00'");
        $row = ['athlete_name' => 'Ann Runner', 'division' => 'Open', 'place' => 1, 'division_place' => 1,
            'time_display' => '17:00', 'time_seconds' => 1020, 'athlete_age' => 41, 'pace' => '5:28',
            'points' => 20.5, 'payout' => 0];
        $source = new ParsedResults();
        $repository = new ResultsRepository();
        $before = $this->db->query('SELECT total_changes()')->fetchColumn();
        $source->add_result($row);
        self::assertSame(['live_only' => 0, 'source_only' => 0], $repository->compare_source(self::SOURCE, $source));
        foreach (['division_place' => 2, 'athlete_age' => 42, 'pace' => '5:29', 'time_seconds' => 1021,
            'points' => 20.51, 'payout' => null] as $field => $change) {
            $source->results[0] = [$field => $change] + $row;
            self::assertSame(['live_only' => 1, 'source_only' => 1], $repository->compare_source(self::SOURCE, $source), $field);
        }
        self::assertSame($before, $this->db->query('SELECT total_changes()')->fetchColumn());
    }

    public function testComparisonKeepsCentsWithReducedPhpDisplayPrecision(): void
    {
        ini_set('precision', '6');
        $this->db->exec("DELETE FROM wp_pausatf_results WHERE id = 1;
            UPDATE wp_pausatf_results SET payout = '10000.01'");
        $source = new ParsedResults();
        $source->add_result(['athlete_name' => 'Ann Runner', 'division' => 'Open', 'place' => 1,
            'time_display' => '17:00', 'time_seconds' => 1020, 'payout' => 10000.02]);
        $repository = new ResultsRepository();
        self::assertSame(['live_only' => 1, 'source_only' => 1], $repository->compare_source(self::SOURCE, $source));
        $source->results[0]['payout'] = 10000.01;
        self::assertSame(['live_only' => 0, 'source_only' => 0], $repository->compare_source(self::SOURCE, $source));
    }

    public function testReviewUsesBothSexColumnsOnlyAfterUpgrade(): void
    {
        $GLOBALS['review_response']['body'] = str_replace(
            ['<th>Name</th>', '<td>Ann Runner</td>', '<td>Bea Runner</td>'],
            ['<th>Name</th><th>Sex</th>', '<td>Ann Runner</td><td>W</td>', '<td>Bea Runner</td><td>NB</td>'],
            $GLOBALS['review_response']['body']
        );
        self::assertStringContainsString('Sex is excluded', review_screen());
        self::assertStringContainsString('Source only: 0. Live only: 0.', AdminImport::check_source('2')['message']);
        $this->db->exec("ALTER TABLE wp_pausatf_results ADD sex TEXT;
            ALTER TABLE wp_pausatf_results ADD sex_listed TEXT;
            UPDATE wp_pausatf_results SET sex = 'F', sex_listed = 'W' WHERE id = 2;
            UPDATE wp_pausatf_results SET sex_listed = 'NB' WHERE id = 1");
        $GLOBALS['pausatf_test_options']['pausatf_results_schema'] = 1;
        self::assertStringNotContainsString('Sex is excluded', review_screen());
        self::assertStringContainsString('Source only: 0. Live only: 0.', AdminImport::check_source('2')['message']);
        $this->db->exec("UPDATE wp_pausatf_results SET sex_listed = 'X' WHERE id = 1");
        self::assertStringContainsString('Source only: 1. Live only: 1.', AdminImport::check_source('2')['message']);
        $this->db->exec("UPDATE wp_pausatf_results SET sex = 'M' WHERE id = 2");
        self::assertStringContainsString('Source only: 2. Live only: 2.', AdminImport::check_source('2')['message']);
    }

    public function testComparisonDistinguishesReversedDivisionRanksWithTheSameClock(): void
    {
        $this->db->exec("UPDATE wp_pausatf_results SET place = NULL, division = 'F 20-39',
            time_display = '4:59', time_seconds = 299, division_place = id");
        $source = new ParsedResults();
        foreach (['Bea Runner', 'Ann Runner'] as $i => $name) {
            $source->add_result(['athlete_name' => $name, 'division' => 'F 20-39',
                'division_place' => $i + 1, 'time_display' => '4:59', 'time_seconds' => 299]);
        }
        $repository = new ResultsRepository();
        self::assertSame(['live_only' => 0, 'source_only' => 0], $repository->compare_source(self::SOURCE, $source));
        $this->db->exec('UPDATE wp_pausatf_results SET division_place = 3 - id');
        self::assertSame(['live_only' => 2, 'source_only' => 2], $repository->compare_source(self::SOURCE, $source));
    }

    public function testSingleReadSurvivesReplacementAndPreservesRepeatedTies(): void
    {
        global $wpdb;
        $source = new ParsedResults();
        $this->db->exec('DELETE FROM wp_pausatf_results');
        $insert = $this->db->prepare("INSERT INTO wp_pausatf_results (event_id, athlete_name, place, time_display)
            VALUES (9, ?, 1, '17:00')");
        for ($i = 0; $i < 600; ++$i) {
            $name = 'Runner ' . intdiv($i, 2);
            $insert->execute([$name]);
            $source->add_result(['athlete_name' => $name, 'place' => 1, 'time_display' => '17:00']);
        }
        $repository = new ResultsRepository();
        $wpdb = new class($wpdb) {
            public string $posts = 'wp_posts';
            public string $postmeta = 'wp_postmeta';
            public string $last_error = '';
            public int $reads = 0;
            public function __construct(private PublicResultsWpdb $db) {}
            public function prepare($sql, ...$args) { return $this->db->prepare($sql, ...$args); }
            public function get_results($sql, $format) {
                $rows = $this->db->get_results($sql, $format);
                if (str_contains($sql, 'wp_pausatf_results') && ++$this->reads === 1) {
                    $this->db->db->exec('UPDATE wp_pausatf_results SET id = id + 1000');
                }
                return $rows;
            }
        };
        self::assertSame(['live_only' => 0, 'source_only' => 0], $repository->compare_source(self::SOURCE, $source));
        self::assertSame(1, $wpdb->reads);
        $source->results[0] = $source->results[2];
        self::assertSame(['live_only' => 1, 'source_only' => 1], $repository->compare_source(self::SOURCE, $source));
    }

    public function testPrivateAmbiguousAndEmptyEventsAreDifferent(): void
    {
        $this->db->exec('DELETE FROM wp_pausatf_results');
        self::assertStringContainsString('Source only: 2. Live only: 0.', AdminImport::check_source('2')['message']);
        foreach ([
            "UPDATE wp_posts SET post_password = ' '",
            "UPDATE wp_posts SET post_password = 'protected'",
            "UPDATE wp_posts SET post_password = '', post_status = 'private'",
            "INSERT INTO wp_posts VALUES (10, 'publish', 'pausatf_event', '');
             INSERT INTO wp_postmeta (post_id, meta_key, meta_value) SELECT 10, meta_key, meta_value FROM wp_postmeta",
        ] as $sql) {
            $this->db->exec($sql);
            self::assertStringContainsString('No unique public event', AdminImport::check_source('2')['message']);
        }
        self::assertStringContainsString('No unique public event', AdminImport::check_source('3')['message']);
    }

    public function testMalformedRequestsNeverFetchOrWrite(): void
    {
        $insert = $this->db->prepare("INSERT INTO wp_pausatf_imports (source_url, status) VALUES (?, 'completed')");
        foreach (['https://other.invalid/2001/a.html', self::SOURCE . '?q=1', PAUSATF_LEGACY_SOURCE_URL . '2001/../file.html'] as $url) {
            $insert->execute([$url]);
            $this->ajax(['pausatf_check_source' => $this->db->lastInsertId()], false);
        }
        foreach (['0', '-1', '2e0', '02', '1234567890123456789012345', '999', []] as $bad) {
            $this->ajax(['pausatf_check_source' => $bad], false);
        }
        $this->ajax(['pausatf_check_source' => '2', '_wpnonce' => []], false);
        $form = ['_wpnonce' => wp_create_nonce('pausatf_import'), 'pausatf_analyze_url' => '', 'import_url' => self::SOURCE];
        self::assertStringContainsString('Could not verify', render_import_screen($form + ['pausatf_import_url' => '']));
        self::assertStringContainsString('Enter a complete', render_import_screen(['import_url' => []] + $form));
        $GLOBALS['settings_admin'] = false;
        $this->ajax(['pausatf_check_source' => '2'], false);
        self::assertSame([], $GLOBALS['review_requests']);
    }

    public function testHtmlPreviewAndComparisonExplainRepeatedHeadings(): void
    {
        $before = $this->db->query('SELECT total_changes()')->fetchColumn();
        $GLOBALS['review_response']['body'] = str_replace('</table>',
            '<tr><td>Place</td><td>Name</td><td>Time</td></tr></table>', $GLOBALS['review_response']['body']);
        $html = render_import_screen(['_wpnonce' => wp_create_nonce('pausatf_import'),
            'pausatf_analyze_url' => '', 'import_url' => self::SOURCE]);
        $warning = 'Skipped repeated table headings. Check the finisher count.';
        self::assertStringContainsString('Preview found 2 results.', $html);
        self::assertStringContainsString($warning, $html);
        $response = $this->ajax(['pausatf_check_source' => '2'], true);
        self::assertStringContainsString($warning, $response['message']);
        self::assertStringContainsString('Source only: 0. Live only: 0.', $response['message']);
        self::assertStringContainsString($warning, AdminImport::import_message([
            'records_imported' => 2, 'event_name' => 'Spring 5K', 'warnings' => [$warning],
        ]));
        self::assertSame($before, $this->db->query('SELECT total_changes()')->fetchColumn());
    }

    public function testAnalyzeOnlyUsesCurrentAndLegacyFormFieldsWithoutImports(): void
    {
        $before = $this->db->query('SELECT total_changes()')->fetchColumn();
        foreach (['import_url', 'analyze_url'] as $field) {
            $html = render_import_screen(['_wpnonce' => wp_create_nonce('pausatf_import'), 'pausatf_analyze_url' => '', $field => self::SOURCE]);
            self::assertStringContainsString('Preview found 2 results.', $html);
            self::assertStringContainsString('Format Analysis', $html);
        }
        self::assertSame([self::SOURCE, self::SOURCE], array_column($GLOBALS['review_requests'], 0));
        self::assertSame($before, $this->db->query('SELECT total_changes()')->fetchColumn());
    }

    public function testFailuresRemainRetryableWithoutReclassifyingHistory(): void
    {
        $before = $this->db->query('SELECT total_changes()')->fetchColumn();
        $valid = $GLOBALS['review_response'];
        foreach ([
            new \WP_Error('transport'), ['response' => ['code' => 503]] + $valid,
            ['body' => '<p>Results pending</p>'] + $valid, ['body' => ''] + $valid,
            ['body' => str_repeat('x', AdminImport::MAX_UPLOAD_BYTES + 1)] + $valid,
        ] as $response) {
            $GLOBALS['review_response'] = $response;
            $this->ajax(['pausatf_check_source' => '2'], false);
        }
        $GLOBALS['review_response'] = $valid;
        $GLOBALS['wpdb']->last_error = 'fixture unavailable';
        self::assertStringContainsString('Could not read', review_screen());
        $this->ajax(['pausatf_check_source' => '2'], false);
        $GLOBALS['wpdb']->last_error = '';
        $this->ajax(['pausatf_check_source' => '2'], true);
        self::assertSame($before, $this->db->query('SELECT total_changes()')->fetchColumn());
    }
}
