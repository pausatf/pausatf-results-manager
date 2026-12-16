<?php
namespace PAUSATF\Results\Tests;

use PAUSATF\Results\CSVImporter;
use PAUSATF\Results\EventSummaryCache;
use PAUSATF\Results\Storage\ResultsRepository;
use PAUSATF\Results\Storage\CorrectionDb;
use PAUSATF\Results\Storage\ResultCorrections;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class CsvImportTest extends TestCase {
    private \PDO $db;

    protected function setUp(): void {
        if (!class_exists(\Pdo\Sqlite::class) || !defined('MYSQLI_ASSOC')) {
            self::markTestSkipped('These tests use pdo_sqlite and mysqli.');
        }
        require_once __DIR__ . '/fixtures/correction-db.php';
        require_once __DIR__ . '/fixtures/csv-wordpress.php';
        require_once __DIR__ . '/../includes/class-listed-sex.php';
        require_once __DIR__ . '/../includes/storage/class-results-repository.php';
        require_once __DIR__ . '/../includes/class-csv-importer.php';
        $GLOBALS['manager'] = true;
        $GLOBALS['notifications'] = $GLOBALS['created'] = [];
        $this->db = new \Pdo\Sqlite('sqlite::memory:');
        $GLOBALS['wpdb'] = new CorrectionDb($this->db);
        create_import_tables($this->db);
    }

    private function run_csv(string $source, array $options = ['event_id' => 42]): array {
        $path = tempnam(sys_get_temp_dir(), 'pausatf-csv');
        try {
            file_put_contents($path, $source);
            return (new CSVImporter())->import_from_file($path, $options);
        } finally {
            unlink($path);
        }
    }

    public function test_exported_backslashes_and_quotes_leave_the_next_result_intact(): void {
        $stream = fopen('php://memory', 'w+');
        $name = 'Lee \\"L", West\\';
        fwrite($stream, "\xEF\xBB\xBFPlace,Name,Age,Division,Time,Points,Club,Bib,Event,Date\n");
        foreach ([$name, 'María'] as $index => $athlete) {
            fputcsv($stream, [$index + 1, $athlete, 32, 'Open', '19:02', 0, 'West', '003' . $index, 'Race', '1998-09-12'], escape: '');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        $result = $this->run_csv($csv);
        self::assertTrue($result['success']);
        $rows = array_slice($this->results(), -2);
        self::assertSame([$name, 'María'], array_column($rows, 'athlete_name'));
        self::assertSame(['0030', '0031'], array_column($rows, 'bib'));
    }

    public function test_literal_quotes_in_multiline_exports_keep_the_bib(): void {
        $stream = fopen('php://memory', 'w+');
        $name = 'Test \"' . "\nRunner";
        fwrite($stream, "Name,Bib\n");
        fputcsv($stream, [$name, '009'], escape: '');
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        self::assertTrue($this->run_csv($csv)['success']);
        $row = $this->results()[1];
        self::assertSame($name, json_decode($row['raw_data'], true)['_csv']['cells']['athlete_name']);
        self::assertSame('009', $row['bib']);
    }

    public function test_exported_dash_status_and_explicit_empty_age_round_trip(): void {
        self::assertTrue($this->run_csv("Name,Bib,Age,Time\nRelay Team 3,007,,'-")['success']);
        $row = $this->results()[1];
        self::assertSame('-', $row['time_display']);
        self::assertSame("'-", json_decode($row['raw_data'], true)['_csv']['cells']['time_display']);
        self::assertSame('Relay Team 3', $row['athlete_name']);
        self::assertNull($row['athlete_age']);
        self::assertFalse($this->run_csv("Name,Time\nTest,'-10")['success']);
    }

    public function test_legacy_numeric_suffix_match_does_not_merge_distinct_new_rows(): void {
        $this->db->prepare('UPDATE wp_pausatf_results SET raw_data = ? WHERE id = 1')
            ->execute([json_encode(['bib' => '007', 'athlete_name' => 'Relay Team', 'athlete_age' => 3])]);
        self::assertFalse($this->run_csv("Name,Age,Bib\nRelay Team 3,,007")['success']);
        self::assertTrue($this->run_csv("Name,Age,Bib\nRelay Team,3,008")['success']);
        self::assertTrue($this->run_csv("Name,Age,Bib\nRelay Team 3,,008")['success']);
        self::assertCount(3, $this->results());
    }

    public function test_legacy_replay_with_export_metadata_is_rejected(): void {
        $this->db->prepare('UPDATE wp_pausatf_results SET raw_data = ? WHERE id = 1')
            ->execute([json_encode(['bib' => '009', 'athlete_name' => 'Test', 'time_display' => '12:33', 'time_seconds' => 753])]);
        $before = $this->results();
        self::assertFalse($this->run_csv("Name,Bib,Time,Event,Date\nTest,009,12:33,Trial,2001-11-01")['success']);
        self::assertSame($before, $this->results());
    }

    private function results(): array {
        return $this->db->query('SELECT * FROM wp_pausatf_results ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function count_meta(): array {
        return $this->db->query("SELECT meta_value FROM wp_postmeta WHERE meta_key = '_pausatf_result_count' ORDER BY post_id")
            ->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function test_summary_tracks_committed_imports_corrections_undo_and_deletion(): void {
        require_once __DIR__ . '/fixtures/event-cache.php';
        require_once __DIR__ . '/fixtures/results-query-db.php';
        require_once __DIR__ . '/../includes/class-public-results.php';
        $this->db->exec("ALTER TABLE wp_posts ADD COLUMN post_password TEXT DEFAULT ''");
        // Use the same database for the mysqli write and wpdb read adapters.
        $reader = new PublicResultsWpdb($this->db);
        $summary = static function () use ($reader): array {
            $writer = $GLOBALS['wpdb'];
            try {
                $GLOBALS['wpdb'] = $reader;
                return EventSummaryCache::for_event((object) ['ID' => 42], '');
            } finally {
                $GLOBALS['wpdb'] = $writer;
            }
        };
        self::assertSame(1, $summary()['total']);
        self::assertTrue($this->run_csv("Name,Bib,Division\nAnn,03,Open")['success']);
        self::assertSame(['total' => 2, 'divisions' => ['Open']], $summary());

        $options = ['event_id' => 42, 'replace' => true];
        $file = "Name,Bib,Division\nBea,1,Masters\nLee,2,Masters";
        $GLOBALS['wpdb']->fail = 'COMMIT';
        self::assertFalse($this->run_csv($file, $options)['success']);
        self::assertSame(['Open'], $summary()['divisions']);
        self::assertSame(2, $reader->queries);
        $GLOBALS['wpdb']->fail = '';
        self::assertTrue($this->run_csv($file, $options)['success']);
        self::assertSame(['total' => 2, 'divisions' => ['Masters']], $summary());
        $id = $this->results()[0]['id'];
        $version = ResultCorrections::preview(42, $id)['version'];
        self::assertSame('saved', ResultCorrections::change(42, $id, $version, 'division', 'Open', 'Review'));
        self::assertSame(['Open', 'Masters'], $summary()['divisions']);
        $version = ResultCorrections::preview(42, $id)['version'];
        self::assertSame('saved', ResultCorrections::change(42, $id, $version, 'undo', '', 'Review'));
        self::assertSame(['Masters'], $summary()['divisions']);

        $repo = new ResultsRepository();
        $GLOBALS['wpdb']->fail = 'UPDATE `wp_postmeta`';
        self::assertSame(0, $repo->delete_results(42));
        self::assertCount(2, $this->results());
        self::assertSame(['2'], $this->count_meta());
        self::assertSame(['Masters'], $summary()['divisions']);
        self::assertSame(5, $reader->queries);
        $GLOBALS['wpdb']->fail = '';
        self::assertSame(2, $repo->delete_results(42));
        self::assertSame(['0'], $this->count_meta());
        self::assertSame(['total' => 0, 'divisions' => []], $summary());
        self::assertContains(['updated_post_meta', 1, 42, '_pausatf_result_count', 0], $GLOBALS['notifications']);
    }

    public function test_upload_requires_authorized_event_and_explicit_replacement(): void {
        require_once __DIR__ . '/../includes/class-race-director-portal.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->db->exec("ALTER TABLE wp_posts ADD post_author INTEGER DEFAULT 17");
        $portal = new \PAUSATF\Results\RaceDirectorPortal();
        $path = tempnam(sys_get_temp_dir(), 'pausatf-upload');
        try {
            file_put_contents($path, CSVImporter::get_template());
            $GLOBALS['uploaded_file'] = $path;
            $_FILES = ['results_file' => ['tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'name' => 'race.CSV']];
            $before = $this->results();
            $request = static function ($id, array $fields = [], bool $director = true, bool $upload = true) use ($portal) {
                $GLOBALS['director'] = $director;
                $GLOBALS['upload'] = $upload;
                $_POST = $fields + ['event_id' => $id, 'rd_nonce' => 'pausatf_rd_upload'];
                try {
                    $portal->ajax_upload_results();
                    self::fail('Expected a JSON response.');
                } catch (\PAUSATF\Results\UploadResponse $response) {
                    return [$response->success, $response->getCode()];
                }
            };
            foreach (['7', '8', '9', '42oops', ['42'], '0'] as $bad) {
                self::assertSame([false, 403], $request($bad));
            }
            self::assertSame([false, 403], $request('42', ['rd_nonce' => 'invalid']));
            self::assertSame([false, 403], $request('42', [], false));
            self::assertSame([false, 403], $request('42', [], true, false));
            self::assertSame([false, 200], $request('42', ['replace_existing' => 'false']));
            $_FILES['results_file']['tmp_name'] = [$path];
            self::assertSame([false, 200], $request('42'));
            $_FILES['results_file']['tmp_name'] = $path;
            // Simulate a cached post whose ownership or visibility changed before the transaction.
            $this->db->exec("UPDATE wp_posts SET post_author = 16 WHERE ID = 42");
            self::assertSame([false, 200], $request('42', ['replace_existing' => '1']));
            $this->db->exec("UPDATE wp_posts SET post_author = 17, post_status = 'private' WHERE ID = 42");
            self::assertSame([false, 200], $request('42'));
            $this->db->exec("UPDATE wp_posts SET post_status = 'publish' WHERE ID = 42");
            self::assertSame($before, $this->results());
            self::assertSame([true, 200], $request('42'));
            self::assertCount(4, $this->results());
            self::assertSame([false, 200], $request('42'));
            self::assertSame([true, 200], $request('42', ['replace_existing' => '1']));
            self::assertSame(['3'], $this->count_meta());
            self::assertFileExists($path);
        } finally {
            unlink($path);
        }
    }

    public function test_valid_append_preserves_evidence_and_counts_all_rows(): void {
        $result = $this->run_csv("\xEF\xBB\xBFPlace;Division Place;Bib;Name;Age Group;Sex;Time;Points;Heat\n"
            . "12;2;003;\"Rivera, María\";Open;W;100:01:02.75;1,200.50;First\n\n");
        self::assertTrue($result['success']);
        self::assertSame(1, $result['imported']);
        $row = $this->results()[1];
        self::assertSame(12, $row['place']);
        self::assertSame(2, $row['division_place']);
        self::assertSame('003', $row['bib']);
        self::assertSame('Open', $row['division']);
        self::assertSame('Rivera, María', $row['athlete_name']);
        self::assertSame('W', $row['sex_listed']);
        self::assertSame('F', $row['sex']);
        self::assertSame(360062, $row['time_seconds']);
        self::assertSame('100:01:02.75', $row['time_display']);
        self::assertSame(1200.5, $row['points']);
        self::assertSame('1,200.50', json_decode($row['raw_data'], true)['_csv']['cells']['points']);
        self::assertSame(['2'], $this->count_meta());
        self::assertContains(['updated_post_meta', 1, 42, '_pausatf_result_count', 2], $GLOBALS['notifications']);
        self::assertContains(['updated_postmeta', 1, 42, '_pausatf_result_count', 2], $GLOBALS['notifications']);
        self::assertSame(1, count(array_keys($GLOBALS['notifications'], ['pausatf_results_imported', 42, 1], true)));
    }

    public function test_invalid_rows_or_headers_never_create_an_event_or_save_a_subset(): void {
        foreach (['', "Name,Bib\n", "Bib,Time\n3,10:20", "Name,Runner\nAnn,Bea", "Name,Place\nAnn,1\n,2",
            "Name,Place\nAnn,1\nBea,-3", "Name,Time\nAnn,17:60", "Name,Time\nAnn,17:30abc",
            "Name,Points\nAnn,1.233", "Name,Age\nAnn,134", "Name,Club\nAnn," . str_repeat('x', 101),
            "Name,Bib\nAnn,003\nBea", "Name,Bib\nAnn,3,4", "Name,Club\nAnn,\"open", "Name,Bib\nAnn,\x00",
            "Name,Bib\nAnn,\xff", "Name,Bib\nAnn,003\nAnn,003"] as $csv) {
            $failed = $this->run_csv($csv, ['event_name' => 'Winter 5K']);
            self::assertFalse($failed['success'], $csv);
            self::assertNotEmpty($failed['error']);
            self::assertSame([], $GLOBALS['created']);
        }
        $failed = $this->run_csv("Name,Bib\nAnn,3\nBea,4\nAnn,3", ['event_id' => 42, 'replace' => true]);
        self::assertFalse($failed['success']);
        self::assertStringContainsString('4', $failed['error']);
        self::assertStringContainsString('2', $failed['error']);
        self::assertCount(1, $this->results());
        self::assertSame([], $GLOBALS['notifications']);
    }

    public function test_replay_and_overlap_leave_history_alone_but_ties_and_heats_are_preserved(): void {
        $csv = "Name,Bib,Time,Heat\nAnn,03,11:02,1\nAnn,03,11:02,2\nAlex,,11:09,1\nAlex,,11:09,1\n";
        self::assertTrue($this->run_csv($csv)['success']);
        $before = $this->results();
        self::assertCount(5, $before);
        $calls = $GLOBALS['notifications'];
        self::assertFalse($this->run_csv($csv)['success']);
        self::assertFalse($this->run_csv("Heat,Time,Bib,Name\n1,11:02,03,Ann\n2,11:14,08,Bea")['success']);
        self::assertSame($before, $this->results());
        self::assertSame($calls, $GLOBALS['notifications']);
        self::assertTrue($this->run_csv("Name,Bib,Time,Heat\nAnn,03,11:02,3")['success']);
        self::assertSame(['6'], $this->count_meta());
        $ties = "Name,Time\nAlex,11:09\nAlex,11:09";
        self::assertTrue($this->run_csv($ties)['success']);
        self::assertFalse($this->run_csv($ties)['success']);
        self::assertSame(['8'], $this->count_meta());
    }

    public function test_insert_failure_rolls_back_replacement_and_suppresses_notifications(): void {
        $this->db->exec("CREATE TRIGGER reject_second BEFORE INSERT ON wp_pausatf_results
            WHEN NEW.athlete_name = 'Bea' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $before = $this->results();
        $source = "Name,Bib\nAnn,1\nBea,2";
        $options = ['event_id' => 42, 'replace' => true];
        self::assertFalse($this->run_csv($source, $options)['success']);
        self::assertSame($before, $this->results());
        self::assertSame(['1'], $this->count_meta());
        self::assertSame([], $GLOBALS['notifications']);
        $this->db->exec('DROP TRIGGER reject_second');
        self::assertTrue($this->run_csv($source, $options)['success']);
        self::assertSame(['Ann', 'Bea'], array_column($this->results(), 'athlete_name'));
        self::assertSame(['2'], $this->count_meta());
    }

    public function test_no_replacement_over_a_live_correction_or_unknown_event(): void {
        $version = ResultCorrections::preview(42, 1)['version'];
        self::assertSame('saved', ResultCorrections::change(42, 1, $version, 'bib', '05', 'Timing review'));
        $before = $this->results();
        foreach ([42, 9, 8, -1, '42oops', 999] as $id) {
            self::assertFalse($this->run_csv(CSVImporter::get_template(), ['event_id' => $id, 'replace' => true])['success']);
            self::assertSame($before, $this->results());
        }
    }

    public function test_new_event_recovers_publication_without_replacing_rows(): void {
        $options = ['event_name' => 'Winter 5K', 'event_date' => '2025-12-01'];
        $GLOBALS['reject_publish'] = true;
        $failed = $this->run_csv(CSVImporter::get_template(), $options);
        self::assertFalse($failed['success']);
        self::assertSame(43, $failed['event_id']);
        self::assertSame(3, $failed['imported']);
        self::assertSame('draft', \PAUSATF\Results\get_post_status(43));
        self::assertSame(['1', '3'], $this->count_meta());
        $count_id = (int) $this->db->query("SELECT meta_id FROM wp_postmeta WHERE post_id = 43 AND meta_key = '_pausatf_result_count'")->fetchColumn();
        self::assertContains(['added_post_meta', $count_id, 43, '_pausatf_result_count', 3], $GLOBALS['notifications']);
        $before = $this->results();
        $GLOBALS['reject_publish'] = false;
        self::assertTrue($this->run_csv(CSVImporter::get_template(), $options)['success']);
        self::assertSame('publish', \PAUSATF\Results\get_post_status(43));
        self::assertFalse($this->run_csv(CSVImporter::get_template(), $options)['success']);
        self::assertCount(1, $GLOBALS['created']);
        self::assertSame([], $GLOBALS['locks']);
        self::assertSame($before, $this->results());
        self::assertSame(1, count(array_keys($GLOBALS['notifications'], ['pausatf_results_imported', 43, 3], true)));
    }

    public function test_reordered_ties_and_legacy_identified_rows_are_not_imported_twice(): void {
        self::assertTrue($this->run_csv("Name,Time\nAnn,12:00\nBea,12:00\nAnn,12:00")['success']);
        self::assertFalse($this->run_csv("Name,Time\nAnn,12:00\nAnn,12:00\nBea,12:00")['success']);
        $this->db->prepare('UPDATE wp_pausatf_results SET raw_data = ? WHERE id = 1')
            ->execute([json_encode(['bib' => '7', 'athlete_name' => 'Original Runner', 'points' => 10, 'club' => '', 'time_seconds' => null, 'time_display' => '', 'athlete_age' => 0])]);
        self::assertFalse($this->run_csv("Name,Bib,Points,Club,Time,Age\nOriginal Runner,7,10.00,,,")['success']);
        $this->db->prepare('UPDATE wp_pausatf_results SET raw_data = ? WHERE id = 1')
            ->execute([json_encode(['bib' => '7', 'athlete_name' => 'Original Runner', 'points' => 0])]);
        foreach (['', '0'] as $points) {
            self::assertFalse($this->run_csv("Name,Bib,Points\nOriginal Runner,7,{$points}")['success']);
        }
        self::assertCount(4, $this->results());
    }

    public function test_replay_after_the_first_page_and_count_failure_are_atomic(): void {
        $source = "Name,Bib\n";
        for ($i = 1; $i <= 500; ++$i) {
            $source .= "Alex,{$i}\n";
        }
        self::assertTrue($this->run_csv($source)['success']);
        self::assertFalse($this->run_csv("Name,Bib\nBea,501\nAlex,500")['success']);
        $GLOBALS['wpdb']->fail = 'UPDATE `wp_postmeta`';
        self::assertFalse($this->run_csv("Name,Bib\nBea,501")['success']);
        self::assertSame(6, $GLOBALS['wpdb']->result_inserts);
        self::assertSame(['501'], $this->count_meta());
        self::assertCount(501, $this->results());
    }

    public function test_late_batch_failure_preserves_the_previous_event(): void {
        $this->db->exec("CREATE TRIGGER reject_late BEFORE INSERT ON wp_pausatf_results
            WHEN NEW.bib = '202' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $before = $this->results();
        $source = "Name,Bib\n";
        for ($i = 1; $i <= 205; ++$i) {
            $source .= "Runner,{$i}\n";
        }
        self::assertFalse($this->run_csv($source, ['event_id' => 42, 'replace' => true])['success']);
        self::assertSame(3, $GLOBALS['wpdb']->result_inserts);
        self::assertSame($before, $this->results());
        self::assertSame(['1'], $this->count_meta());
        self::assertSame([], $GLOBALS['notifications']);
    }

    public function test_multiline_quoting_and_explicit_header_aliases(): void {
        $source = "Athlete Name\tAge Group Place\tTeam Name\tPhone Number\tNotes\r\n"
            . "\"Rivera, \"\"María\"\"\"\t2nd\tAC\tprivate\t\"Heat one\r\nthird lap\"\r\n";
        self::assertTrue($this->run_csv($source)['success']);
        $row = $this->results()[1];
        self::assertSame('Rivera, "María"', $row['athlete_name']);
        self::assertSame(2, $row['division_place']);
        self::assertSame('AC', $row['club']);
        self::assertNull($row['bib']);
        self::assertStringNotContainsString('private', $row['raw_data']);
        self::assertTrue($this->run_csv("Name;\"Split, time, type\";Bib;Club\nAnn;ignored;12;\"AC\\\"")['success']);
        self::assertSame('AC\\', $this->results()[2]['club']);
        self::assertFalse($this->run_csv("Name,Club\n\"Fred \\\"Fast\\\" Runner\",\"AC\\\"")['success']);
        foreach (["Emergency Contact Name,Bib\nAlex,03", "Name,Age\nAnn,24th", "Name\nAnn 0",
            "Name,Bib\n\"Ann\"oops,03", "Name,Bib\nAnn,003\rBea\r", str_repeat(',', 70000) . "\nName,Place",
            "Name,Club\nAnn," . str_repeat(' ', 70000)] as $bad) {
            self::assertFalse($this->run_csv($bad)['success']);
        }
        self::assertCount(3, $this->results());
    }

    public function test_legacy_embedded_quote_followed_by_separator_is_not_a_record_boundary(): void {
        foreach ([',', ';', '|', "\t"] as $i => $sep) {
            $name = 'Ann \"Ace\"' . $sep . ' Jr.';
            $id = (string) (42 + $i);
            $record = '"' . $name . '"' . $sep . $id;
            self::assertTrue($this->run_csv('Name' . $sep . "Bib\n" . $record)['success']);
            $row = $this->results()[$i + 1];
            self::assertSame($name, json_decode($row['raw_data'], true)['_csv']['cells']['athlete_name']);
            self::assertSame($id, $row['bib']);
        }
    }

    public function test_multiline_escape_does_not_end_a_short_record(): void {
        $name = 'Ann \"' . "\n" . 'Ace\"';
        self::assertTrue($this->run_csv("Name,Bib\n" . '"' . $name . '",42')['success']);
        $row = $this->results()[1];
        self::assertSame($name, json_decode($row['raw_data'], true)['_csv']['cells']['athlete_name']);
        self::assertSame('42', $row['bib']);
        self::assertTrue($this->run_csv("Name,Bib\n" . '"Ann \",43' . "\nBea,44")['success']);
        self::assertCount(4, $this->results());
    }

    public function test_new_event_stays_in_draft_if_writes_fail(): void {
        $GLOBALS['wpdb']->fail = 'INSERT INTO `wp_pausatf_results`';
        $failed = $this->run_csv(CSVImporter::get_template(), ['event_name' => 'Winter 5K']);
        self::assertFalse($failed['success']);
        self::assertSame(43, $failed['event_id']);
        self::assertSame('draft', \PAUSATF\Results\get_post_status(43));
        self::assertSame(['1'], $this->count_meta());
        self::assertSame([], $GLOBALS['notifications']);
        $GLOBALS['wpdb']->fail = '';
        $retry = $this->run_csv(CSVImporter::get_template(), ['event_name' => 'Winter 5K']);
        self::assertTrue($retry['success']);
        self::assertSame(43, $retry['event_id']);
        self::assertCount(1, $GLOBALS['created']);
        self::assertSame(['1', '3'], $this->count_meta());
    }
}
