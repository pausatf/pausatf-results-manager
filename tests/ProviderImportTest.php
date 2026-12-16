<?php
namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Integrations\TimingSystems;
use PAUSATF\Results\Storage\CorrectionDb;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class ProviderImportTest extends TestCase {
    private \PDO $db;
    private const RACE = ['name' => 'Winter 10K', 'date' => '1998-02-14', 'id' => 'winter'];
    private const RUNNER = ['name' => 'A. Runner', 'time' => '35:42', 'bib' => '0003', 'gender' => 'X'];

    protected function setUp(): void {
        if (!class_exists(\Pdo\Sqlite::class) || !defined('MYSQLI_ASSOC')) {
            self::markTestSkipped('These tests use pdo_sqlite and mysqli.');
        }
        require_once __DIR__ . '/fixtures/correction-db.php';
        require_once __DIR__ . '/fixtures/csv-wordpress.php';
        require_once __DIR__ . '/fixtures/provider-http.php';
        require_once __DIR__ . '/../includes/class-event-date.php';
        require_once __DIR__ . '/../includes/class-listed-sex.php';
        require_once __DIR__ . '/../includes/class-placement-time.php';
        require_once __DIR__ . '/../includes/storage/class-results-repository.php';
        require_once __DIR__ . '/../includes/integrations/class-timing-systems.php';
        $this->db = new \Pdo\Sqlite('sqlite::memory:');
        $GLOBALS['wpdb'] = new CorrectionDb($this->db);
        create_import_tables($this->db);
        $GLOBALS['notifications'] = $GLOBALS['created'] = $GLOBALS['requests'] = $GLOBALS['http'] = [];
    }

    private function queue(array $body, int $status = 200): void {
        $GLOBALS['http'][] = ['response' => ['code' => $status], 'body' => json_encode($body, JSON_THROW_ON_ERROR)];
    }

    private function webscorer(array $rows, array $race = self::RACE): array {
        $this->queue(['race' => $race]);
        $this->queue(['results' => $rows]);
        $result = (new TimingSystems())->import_results('webscorer', 'winter');
        $GLOBALS['http'] = [];
        return $result;
    }

    private function saved(): array {
        return $this->db->query('SELECT * FROM wp_pausatf_results WHERE event_id=43 ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function imported(): array {
        return array_values(array_filter($GLOBALS['notifications'], static fn($entry) => $entry[0] === 'pausatf_results_imported'));
    }

    public function test_rejects_partial_pages_and_repeated_full_pages_before_creating_an_event(): void {
        $page = [];
        for ($i = 1; $i <= 500; ++$i) {
            $page[] = ['participantName' => "Runner $i", 'startNumber' => $i, 'finishTimeMs' => 2000000 + $i];
        }
        foreach ([[503, ['results' => []]], [200, ['results' => $page]], [200, ['error' => 'timeout']],
            [200, ['results' => [], 'total' => 502]]] as [$status, $body]) {
            $this->queue(['event' => self::RACE]);
            $this->queue(['results' => $page]);
            $this->queue($body, $status);
            $result = (new TimingSystems())->import_results('mylaps', 'winter');
            self::assertFalse($result['success']);
            self::assertSame([], $GLOBALS['created']);
            self::assertSame([], $this->imported());
        }
        $this->queue(['event' => self::RACE]);
        $this->queue(['results' => $page, 'total' => 501]);
        $this->queue(['results' => [['participantName' => 'Final runner', 'finishTimeMs' => 2200001]], 'total' => 501]);
        $result = (new TimingSystems())->import_results('mylaps', 'winter');
        self::assertTrue($result['success']);
        self::assertSame(501, $result['imported']);
        self::assertSame(2201, $this->saved()[500]['time_seconds']);
        self::assertSame(6, $GLOBALS['wpdb']->result_inserts);
        self::assertSame([['pausatf_results_imported', 43, 501]], $this->imported());
    }

    public function test_pagination_requires_promised_data_and_the_expected_page(): void {
        $client = (new TimingSystems())->get_client('mylaps');
        $rows = array_fill(0, 500, ['participantName' => 'Runner']);
        foreach ([['has_more' => true], ['next' => 'page2']] as $promise) {
            $this->queue(['results' => $rows] + $promise);
            $this->queue(['results' => []]);
            self::assertSame([], $client->get_results('race'));
        }
        $this->queue(['results' => $rows]);
        $this->queue(['results' => [['participantName' => 'Last']], 'page' => 3]);
        self::assertSame([], $client->get_results('race'));
        $this->queue(['results' => $rows]);
        $this->queue(['results' => []]);
        self::assertSame($rows, $client->get_results('race'));
        self::assertStringContainsString('page=2', $GLOBALS['requests'][7][0]);
        self::assertSame(0, $GLOBALS['requests'][7][1]['redirection']);
        foreach ([[], ['total_pages' => 2]] as $second) {
            $this->queue(['results' => $rows, 'total_pages' => 3]);
            $this->queue(['results' => [['participantName' => 'Last']]] + $second);
            self::assertSame([], $client->get_results('race'));
        }
        $this->queue(['results' => array_fill(0, 500, ['participantName' => 'Guest', 'finishTimeMs' => 1654000])]);
        $this->queue(['results' => array_fill(0, 500, ['finishTimeMs' => 1654000, 'participantName' => 'Guest'])]);
        $this->queue(['results' => []]);
        self::assertSame([], $client->get_results('race'));
        self::assertCount(1, $GLOBALS['http']);
        $GLOBALS['http'] = [];
        $GLOBALS['http'][] = new \WP_Error();
        self::assertSame([], $client->get_results('race'));
    }

    public function test_changed_calendar_start_keeps_the_saved_results_in_draft(): void {
        $GLOBALS['reject_publish'] = true;
        self::assertFalse($this->webscorer([self::RUNNER])['success']);
        $saved = $this->saved();
        self::assertCount(1, $saved);
        $GLOBALS['reject_publish'] = false;
        \PAUSATF\Results\update_post_meta(43, '_pausatf_event_start', '2026-10-11 08:00:00');
        self::assertFalse($this->webscorer([self::RUNNER])['success']);
        self::assertSame('draft', \PAUSATF\Results\get_post_status(43));
        self::assertSame([], $this->imported());
        \PAUSATF\Results\update_post_meta(43, '_pausatf_event_start', '1998-02-14 08:00:00');
        self::assertTrue($this->webscorer([self::RUNNER])['success']);
        self::assertSame($saved, $this->saved());
        self::assertSame([['pausatf_results_imported', 43, 1]], $this->imported());
    }

    public function test_publication_retry_requires_unchanged_complete_rows_and_notifies_once(): void {
        $GLOBALS['reject_publish'] = true;
        $failed = $this->webscorer([self::RUNNER]);
        self::assertFalse($failed['success']);
        self::assertSame(1, $failed['imported']);
        $saved = $this->saved();
        $GLOBALS['reject_publish'] = false;
        $GLOBALS['provider_user'] = 18;
        self::assertFalse($this->webscorer([self::RUNNER])['success']);
        $GLOBALS['provider_user'] = 17;
        $GLOBALS['created'][0]['post_title'] = 'New title';
        self::assertFalse($this->webscorer([self::RUNNER])['success']);
        $GLOBALS['created'][0]['post_title'] = self::RACE['name'];
        $this->db->exec("UPDATE wp_postmeta SET meta_value = '2' WHERE post_id=43 AND meta_key='_pausatf_result_count'");
        self::assertFalse($this->webscorer([self::RUNNER])['success']);
        $this->db->exec("UPDATE wp_postmeta SET meta_value = '1' WHERE post_id=43 AND meta_key='_pausatf_result_count'");
        $this->db->exec("UPDATE wp_pausatf_results SET bib='changed' WHERE event_id=43");
        self::assertFalse($this->webscorer([self::RUNNER])['success']);
        self::assertSame('draft', \PAUSATF\Results\get_post_status(43));
        self::assertSame([], $this->imported());
        $this->db->exec("UPDATE wp_pausatf_results SET bib='0003' WHERE event_id=43");
        $this->db->exec("UPDATE wp_pausatf_results SET raw_data='{}' WHERE event_id=43");
        self::assertFalse($this->webscorer([self::RUNNER])['success']);
        $this->db->prepare('UPDATE wp_pausatf_results SET raw_data=? WHERE event_id=43')->execute([$saved[0]['raw_data']]);
        self::assertTrue($this->webscorer([array_reverse(self::RUNNER, true)])['success']);
        self::assertSame($saved, $this->saved());
        self::assertSame(1, $GLOBALS['wpdb']->result_inserts);
        self::assertSame('publish', \PAUSATF\Results\get_post_status(43));
        self::assertSame([['pausatf_results_imported', 43, 1]], $this->imported());
    }

    public function test_malformed_provider_fields_and_duplicate_identified_results_leave_no_event(): void {
        foreach ([['name' => []], ['bib' => false], ['place' => -1], ['place' => '1st'], ['time' => '2:73'],
            ['gender' => []], ['resultId' => []], ['extra' => str_repeat('z', 65535)], ['name' => '']] as $bad) {
            self::assertFalse($this->webscorer([self::RUNNER, $bad + ['bib' => '0004'] + self::RUNNER])['success']);
        }
        self::assertFalse($this->webscorer([self::RUNNER], ['date' => '2025-02-29'] + self::RACE)['success']);
        self::assertFalse($this->webscorer([self::RUNNER], ['id' => 'different'] + self::RACE)['success']);
        self::assertFalse($this->webscorer([
            ['resultId' => 37] + self::RUNNER, ['resultId' => '37', 'time' => '34:59'] + self::RUNNER,
        ])['success']);
        self::assertFalse($this->webscorer([self::RUNNER, array_reverse(self::RUNNER, true)])['success']);
        self::assertSame([], $GLOBALS['created']);
        self::assertSame([], $this->imported());
    }

    public function test_provider_replay_keeps_source_rows_ties_and_original_record_ids(): void {
        $tie = ['name' => 'Guest', 'time' => '44:00'];
        $rows = [self::RUNNER, $tie, $tie];
        $first = $this->webscorer($rows);
        self::assertTrue($first['success']);
        self::assertSame(43, $first['event_id']);
        self::assertSame('webscorer', $first['source']);
        $saved = $this->saved();
        self::assertSame('0003', $saved[0]['bib']);
        self::assertSame('X', $saved[0]['sex_listed']);
        self::assertNull($saved[0]['sex']);
        self::assertSame(self::RUNNER, json_decode($saved[0]['raw_data'], true));
        self::assertSame(3, (int) \PAUSATF\Results\get_post_meta(43, '_pausatf_result_count', true));
        foreach ([$rows, array_reverse($rows), [self::RUNNER]] as $other) {
            $repeat = $this->webscorer($other);
            self::assertFalse($repeat['success']);
            self::assertSame(43, $repeat['event_id']);
            self::assertSame($saved, $this->saved());
        }
        self::assertCount(1, $GLOBALS['created']);
        self::assertSame([['pausatf_results_imported', 43, 3]], $this->imported());
    }

    public function test_failure_after_a_chunk_rolls_back_and_draft_retry_preserves_the_source(): void {
        $this->db->exec("CREATE TRIGGER reject_last BEFORE INSERT ON wp_pausatf_results
            WHEN NEW.athlete_name = 'Last' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $rows = array_fill(0, 100, ['name' => 'Guest', 'time' => '38:12']);
        $rows[] = ['name' => 'Last', 'time' => '39:01'];
        $failed = $this->webscorer($rows);
        self::assertFalse($failed['success']);
        self::assertSame(43, $failed['event_id']);
        self::assertSame(2, $GLOBALS['wpdb']->result_inserts);
        self::assertSame('draft', \PAUSATF\Results\get_post_status(43));
        self::assertSame([], $this->saved());
        self::assertSame([], $this->imported());
        $this->db->exec('DROP TRIGGER reject_last');
        self::assertFalse($this->webscorer([self::RUNNER])['success']);
        self::assertTrue($this->webscorer($rows)['success']);
        self::assertSame('publish', \PAUSATF\Results\get_post_status(43));
        self::assertCount(1, $GLOBALS['created']);
        self::assertCount(101, $this->saved());
        self::assertSame([['pausatf_results_imported', 43, 101]], $this->imported());
    }

    public function test_chronotrack_applies_the_new_events_placement_basis(): void {
        $GLOBALS['pausatf_test_filters']['pausatf_results_placement_time'] = static fn($basis, $id) => $id === 43 ? 'net' : $basis;
        $this->queue(['event' => self::RACE]);
        $this->queue(['results' => [[
            'firstName' => 'Rae', 'lastName' => 'Runner', 'gunTimeSeconds' => 1680, 'gunTime' => '28:00',
            'chipTimeSeconds' => 1670.02, 'chipTime' => '27:50.02',
        ]]]);
        self::assertTrue((new TimingSystems())->import_results('chronotrack', 'winter')['success']);
        self::assertSame(1671, $this->saved()[0]['time_seconds']);
        self::assertSame('27:50.02', $this->saved()[0]['time_display']);
    }

    public function test_chronotrack_refuses_incomplete_responses_and_retains_fractional_time(): void {
        $row = ['firstName' => 'Ánn', 'lastName' => 'Runner', 'bib' => 17, 'gunTimeSeconds' => 1680.04, 'gunTime' => '28:00.04'];
        foreach ([['results' => [$row], 'success' => 0], ['results' => [$row], 'success' => 'false'],
            ['results' => [['chipTime' => str_repeat('1', 21)] + $row]], ['results' => [$row], 'total' => 2], ['results' => [$row], 'has_more' => true],
            ['results' => [['gunTimeSeconds' => 'not-a-time'] + $row]], ['results' => 'incomplete']] as $body) {
            $this->queue(['event' => self::RACE]);
            $this->queue($body);
            self::assertFalse((new TimingSystems())->import_results('chronotrack', 'winter')['success']);
        }
        self::assertSame([], $GLOBALS['created']);
        $this->queue(['event' => self::RACE]);
        $this->queue(['results' => [$row], 'total' => 1]);
        self::assertTrue((new TimingSystems())->import_results('chronotrack', 'winter')['success']);
        self::assertSame(1681, $this->saved()[0]['time_seconds']);
        self::assertSame('28:00.04', $this->saved()[0]['time_display']);
        self::assertSame('17', $this->saved()[0]['bib']);
    }

    private function ultra_page(string $extra = '', string $date = 'February 14, 1998'): string {
        return '<html><body><h1>Winter 50 km</h1><p>' . $date . '</p><p>Location: Auburn, CA</p>'
            . '<table id="list"><tr><th>Place</th><th>Name</th><th>Bib</th><th>Sex</th><th>Time</th><th>Age</th><th>Team</th></tr>'
            . '<tr><td>1</td><td><a href="#">Zoë O&#39;Brien</a></td><td>0003</td><td>W</td><td>5:04:59.1</td><td>39</td><td>Rush &amp; Run</td></tr>'
            . $extra . '</table></body></html>';
    }

    private function ultra(string $html, int $status = 200): array {
        require_once __DIR__ . '/../includes/integrations/class-ultrasignup-import.php';
        $GLOBALS['http'][] = ['response' => ['code' => $status], 'body' => $html];
        return (new \PAUSATF\Results\Integrations\UltraSignupImport())->import_race(72);
    }

    public function test_ultrasignup_retains_source_cells_and_rejects_a_second_import(): void {
        $page = $this->ultra_page('<tr><td>DNF</td><td>Guest</td><td>0037</td><td>X</td><td>DNF</td><td></td><td></td></tr>');
        $result = $this->ultra($page);
        self::assertTrue($result['success']);
        self::assertSame('Winter 50 km', $result['event_name']);
        self::assertSame('ultrasignup', $result['source']);
        self::assertSame(2, $result['imported']);
        $rows = $this->saved();
        self::assertSame("Zoë O'Brien", $rows[0]['athlete_name']);
        self::assertSame('0003', $rows[0]['bib']);
        self::assertSame('W', $rows[0]['sex_listed']);
        self::assertSame('F', $rows[0]['sex']);
        self::assertSame(18300, $rows[0]['time_seconds']);
        self::assertSame('5:04:59.1', $rows[0]['time_display']);
        self::assertSame('Rush & Run', json_decode($rows[0]['raw_data'], true)['_source']['team']);
        self::assertNull($rows[1]['time_seconds']);
        self::assertSame('DNF', $rows[1]['time_display']);
        self::assertNull($rows[1]['place']);
        self::assertNull($rows[1]['sex']);
        self::assertSame('X', $rows[1]['sex_listed']);
        self::assertSame('1998-02-14', \PAUSATF\Results\get_post_meta(43, '_pausatf_event_date', true));
        self::assertSame('50', \PAUSATF\Results\get_post_meta(43, '_pausatf_event_distance', true));
        self::assertSame('km', \PAUSATF\Results\get_post_meta(43, '_pausatf_event_distance_unit', true));
        self::assertSame('Auburn, CA', \PAUSATF\Results\get_post_meta(43, '_pausatf_event_location', true));
        self::assertSame(['Mountain/Ultra/Trail'], $GLOBALS['race_terms'][43]['pausatf_event_type']);
        self::assertSame(['1998'], $GLOBALS['race_terms'][43]['pausatf_season']);
        self::assertFalse($this->ultra($page)['success']);
        self::assertSame($rows, $this->saved());
        self::assertCount(1, $GLOBALS['created']);
        self::assertSame([['pausatf_results_imported', 43, 2]], $this->imported());
    }

    public function test_ultrasignup_never_accepts_a_partial_or_ambiguous_table(): void {
        $page = $this->ultra_page();
        foreach ([
            $this->ultra_page('<tr><td>2</td><td></td><td>4</td><td>M</td><td>5:05:00</td><td>30</td><td></td></tr>'),
            $this->ultra_page('<tr><td>2</td><td>Someone</td></tr>'),
            str_replace('<th>Team</th>', '<th>Bib</th>', $page),
            str_replace('5:04:59.1', '5:60:30', $page),
            str_replace('5:04:59.1', '5:04:59.1x', $page),
            str_replace('>39<', '>39x<', $page),
            str_replace('>1<', '>1.5<', $page),
            str_replace('</table>', '', $page),
            str_replace('id="list"', 'id="list" data-total="30"', $page),
            str_replace('</body>', '<a href="?page=2" rel="next">Next</a></body>', $page),
            $this->ultra_page('', 'February 29, 1998'),
            str_replace('</body>', 'Showing 1 to 1 of 75 entries</body>', $page),
            str_replace('</body>', '<a href="results_event.aspx?did=72&amp;page=2">Next</a></body>', $page),
            str_replace('</body>', '<a href="/results_event.aspx?page=2">Next</a></body>', $page),
            str_replace('</body>', '<nav><a href="?page=3">Next</a></nav>', $page),
            str_replace('</body>', '<p>Showing 1 to 1 of 1</p><p>Showing 1 to 1 of 30</p></body>', $page),
            str_replace('<body>', '<head><link rel="canonical" href="results_event.aspx?did=91"></head><body>', $page),
            str_replace('</body>', 'Showing 1–1 of 75 entries</body>', $page),
            str_replace('<body>', '<head><link rel="canonical" href="?did=91#results"></head><body>', $page),
            str_replace('<body>', '<head><meta http-equiv="Content-Type" content="text/html; charset=windows-1252"></head><body>', $page),
            $page . $page,
        ] as $i => $invalid) {
            self::assertFalse($this->ultra($invalid)['success'], "Bad response $i");
            self::assertSame([], $GLOBALS['created']);
        }
        self::assertFalse($this->ultra($page, 503)['success']);
        self::assertSame([], $GLOBALS['created']);
        self::assertSame([], $this->imported());
    }

    public function test_ultrasignup_refuses_hidden_cells_orphan_rows_and_pagination_outside_event_details(): void {
        $page = $this->ultra_page();
        $summary = 'Showing 1–1 of 74 entries';
        foreach ([
            str_replace('<body>', '<body><nav>' . $summary . '</nav>', $page),
            str_replace('</body>', '<footer>' . $summary . '</footer></body>', $page),
            str_replace('id="list">', 'id="list"><caption>' . $summary . '</caption>', $page),
            str_replace('<body>', '<body><a href="?offset=20" rel="prev">Back</a>', $page),
            $page . "\0" . $summary,
            str_replace('id="list"', 'id="list" hidden', $page),
            str_replace('<table', '<template><table', str_replace('</table>', '</table></template>', $page)),
            str_replace('5:04:59.1', '<span hidden>2</span>5:04:59.1', $page),
            str_replace('5:04:59.1', '<span style="display: none">2</span>5:04:59.1', $page),
            $this->ultra_page('<td>2</td><td>Another Runner</td>'),
        ] as $index => $html) {
            self::assertFalse($this->ultra($html)['success'], "Ambiguous page $index");
        }
        self::assertSame([], $GLOBALS['created']);
        self::assertSame([], $this->imported());
    }

    public function test_ultrasignup_keeps_distances_separate_and_rejects_conflicting_cells(): void {
        $page = '<h1>Winter 50 km</h1><table id="list"><tr><th>Name</th><th>Distance</th><th>Time</th><th>Clock</th></tr>'
            . '<tr><td>Jo</td><td>50K</td><td>5:15:30</td><td></td></tr>'
            . '<tr><td>Rae</td><td>50 km</td><td>5:16:00</td><td>5:16:00</td></tr></table>';
        self::assertFalse($this->ultra(str_replace('50K', '20 km', $page))['success']);
        self::assertFalse($this->ultra(str_replace('50K', '50 miles', $page))['success']);
        self::assertFalse($this->ultra(str_replace('<td></td>', '<td>DNF</td>', $page))['success']);
        $mixed = str_replace(['<th>Distance</th>', '>50K<', '>50 km<'], ['<th>Event</th>', '>Short<', '>Long<'], $page);
        self::assertFalse($this->ultra($mixed)['success']);
        self::assertSame([], $GLOBALS['created']);
        self::assertTrue($this->ultra($page)['success']);
        self::assertCount(2, $this->saved());
    }

    public function test_ultrasignup_requires_consistent_runner_identity(): void {
        $page = '<h1>Winter Run</h1><table id="list">'
            . '<tr><th>Name</th><th>First</th><th>Last</th><th>Bib</th><th>Bib Number</th><th>Gender</th><th>Sex</th><th>Time</th></tr>'
            . '<tr><td>Jo Runner</td><td>Jo</td><td>Runner</td><td>0</td><td>0</td><td>F</td><td>F</td><td>22:11</td></tr></table>';
        foreach (['Jo' => 'Rae', 'Runner' => 'Walker', '0' => '098', 'F' => 'M'] as $old => $new) {
            $html = preg_replace("~>$old<~", ">$new<", $page, 1);
            self::assertFalse($this->ultra($html)['success']);
        }
        self::assertSame([], $GLOBALS['created']);
        self::assertTrue($this->ultra($page)['success']);
        self::assertSame('0', $this->saved()[0]['bib']);
        self::assertSame('F', $this->saved()[0]['sex_listed']);
    }

    public function test_ultrasignup_reads_visible_metadata_and_accessible_row_headers(): void {
        $html = '<h1 hidden>Other race 23 km</h1><nav>February 3, 2030</nav>'
            . '<div style="display: none"><h1>Other 5 km</h1></div><p style="visibility: hidden">October 3, 1980</p>'
            . '<div><h1>Winter Run</h1>Location: Auburn, CA<br>'
            . 'Feb&nbsp;1, 1999<br>100K</div><table class="results-table">'
            . '<tr><th>Rank</th><th>Name</th><th>Runner</th><th>Time</th><th>Clock</th></tr>'
            . '<tr><th scope="row">1</th><td></td><td>Ann Runner</td><td></td><td>31:14:05.5</td></tr>'
            . '</table>Showing 1 to 1 of 1 entries';
        $response = $this->ultra($html);
        self::assertTrue($response['success']);
        self::assertSame('Winter Run', $response['event_name']);
        self::assertSame('1999-02-01', \PAUSATF\Results\get_post_meta(43, '_pausatf_event_date', true));
        self::assertSame('Auburn, CA', \PAUSATF\Results\get_post_meta(43, '_pausatf_event_location', true));
        self::assertSame('100', \PAUSATF\Results\get_post_meta(43, '_pausatf_event_distance', true));
        self::assertSame('Ann Runner', $this->saved()[0]['athlete_name']);
        self::assertSame(112446, $this->saved()[0]['time_seconds']);
    }

    public function test_ultrasignup_requires_stored_metadata_before_publication(): void {
        $GLOBALS['drop_meta'] = '_pausatf_event_date';
        self::assertFalse($this->ultra($this->ultra_page())['success']);
        self::assertSame('draft', \PAUSATF\Results\get_post_status(43));
        self::assertSame([], $this->saved());
        self::assertSame([], $this->imported());
    }

    public function test_ultrasignup_checks_term_relationships_before_writing_results(): void {
        $GLOBALS['drop_terms'] = true;
        self::assertFalse($this->ultra($this->ultra_page())['success']);
        self::assertSame([], $this->saved());
        self::assertSame([], $this->imported());
        $GLOBALS['drop_terms'] = false;
        self::assertTrue($this->ultra($this->ultra_page())['success']);
        self::assertCount(1, $GLOBALS['created']);
        self::assertSame([['pausatf_results_imported', 43, 1]], $this->imported());
    }

    public function test_ultrasignup_rolls_back_and_preserves_draft_edits_on_retry(): void {
        $page = $this->ultra_page();
        $GLOBALS['wpdb']->fail = 'INSERT INTO `wp_pausatf_results`';
        self::assertFalse($this->ultra($page)['success']);
        self::assertSame('draft', \PAUSATF\Results\get_post_status(43));
        self::assertSame([], $this->saved());
        $GLOBALS['wpdb']->fail = '';
        $GLOBALS['reject_publish'] = true;
        self::assertFalse($this->ultra($page)['success']);
        $saved = $this->saved();
        self::assertCount(1, $saved);
        $GLOBALS['reject_publish'] = false;
        $GLOBALS['race_terms'][43]['pausatf_season'] = ['1999'];
        self::assertFalse($this->ultra($page)['success']);
        self::assertSame(['1999'], $GLOBALS['race_terms'][43]['pausatf_season']);
        $GLOBALS['race_terms'][43]['pausatf_season'] = ['1998'];
        \PAUSATF\Results\update_post_meta(43, '_pausatf_event_distance', '25');
        self::assertFalse($this->ultra($page)['success']);
        self::assertSame([], $this->imported());
        \PAUSATF\Results\update_post_meta(43, '_pausatf_event_distance', '50');
        self::assertTrue($this->ultra($page)['success']);
        self::assertSame($saved, $this->saved());
        self::assertSame([['pausatf_results_imported', 43, 1]], $this->imported());
    }
}
