<?php

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Admin\AdminImport;
use PAUSATF\Results\Admin\AdminSettings;
use PAUSATF\Results\Parsers\ParsedResults;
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
             INSERT INTO wp_postmeta SELECT 10, meta_key, meta_value FROM wp_postmeta",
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
