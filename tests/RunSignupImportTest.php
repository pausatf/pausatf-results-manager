<?php
namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Integrations\RunSignUpIntegration;
use function PAUSATF\Results\get_post_meta;

require_once __DIR__ . '/fixtures/provider-case.php';

#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class RunSignupImportTest extends ProviderImportCase {
    private const EVENT = ['event_id' => 33, 'name' => '5K', 'start_time' => '02/14/1998 08:00'];
    private const RACE = [
        'race_id' => 22, 'name' => 'Spring Run', 'is_private_race' => 'F', 'is_draft_race' => 'F',
        'address' => ['city' => 'Sacramento', 'state' => 'CA'],
        'next_date' => '03/01/2027', 'last_date' => '03/02/2026', 'events' => [self::EVENT],
    ];
    private const SET = [
        'individual_result_set_id' => 87, 'public_results' => 'T', 'preliminary_results' => 'F', 'num_finishers' => 1,
    ];
    private const ROW = [
        'result_id' => 100, 'first_name' => 'Zoë', 'last_name' => 'Runner', 'bib' => '0003', 'gender' => 'X',
        'place' => 1, 'age' => 38, 'clock_time' => '0:19:12.3', 'chip_time' => '0:19:11.8', 'team_name' => 'River Club',
    ];
    private RunSignUpIntegration $client;

    protected function setUp(): void {
        parent::setUp();
        require_once __DIR__ . '/../includes/integrations/class-runsignup-integration.php';
        $this->client = new RunSignUpIntegration();
    }

    private function feed(array $rows = [self::ROW], array $race = self::RACE, array $set = self::SET): void {
        $this->queue(['race' => $race]);
        $this->queue(['individual_results_sets' => [$set]]);
        foreach (array_chunk($rows, 1000) as $page) {
            $this->queue(['individual_results_sets' => [['results' => $page] + $set]]);
        }
    }

    public function test_uses_the_selected_historical_start_and_keeps_the_result_source(): void {
        $rows = [
            self::ROW,
            ['result_id' => 101, 'user' => ['first_name' => 'Sam', 'last_name' => 'Runner', 'dob' => '1960-03-01', 'age' => 66, 'gender' => 'W'],
                'bib_num' => '0004', 'place' => '2', 'clock_time' => '19:20', 'age_group_place' => '1'],
            ['result_id' => 102, 'first_name' => 'Guest', 'clock_time' => 'NONE', 'chip_time' => ''],
        ];
        $GLOBALS['pausatf_test_filters']['pausatf_results_placement_time'] = static fn($basis, $id) => $id === 43 ? 'net' : $basis;
        $this->feed($rows, self::RACE, ['num_finishers' => 3] + self::SET);
        $answer = $this->client->import_race_results(22);
        self::assertTrue($answer['success']);
        self::assertSame(22, $answer['source_id']);
        self::assertSame('Spring Run', $answer['race_name']);
        self::assertSame(3, $answer['imported']);
        self::assertSame('1998-02-14', get_post_meta(43, '_pausatf_event_date', true));
        self::assertSame('Sacramento, CA', get_post_meta(43, '_pausatf_event_location', true));
        self::assertSame('22', get_post_meta(43, '_pausatf_runsignup_id', true));
        self::assertSame('33', get_post_meta(43, '_pausatf_runsignup_event_id', true));
        self::assertSame('87', get_post_meta(43, '_pausatf_runsignup_set_id', true));
        self::assertSame(['1998'], $GLOBALS['race_terms'][43]['pausatf_season']);
        $saved = $this->saved();
        self::assertSame(['Zoë Runner', 'Sam Runner', 'Guest'], array_column($saved, 'athlete_name'));
        self::assertSame([38, 37, null], array_column($saved, 'athlete_age'));
        self::assertSame(['0003', '0004', null], array_column($saved, 'bib'));
        self::assertSame([1152, 1160, null], array_column($saved, 'time_seconds'));
        self::assertSame(['0:19:11.8', '19:20', 'NONE'], array_column($saved, 'time_display'));
        self::assertSame([null, 'F', null], array_column($saved, 'sex'));
        self::assertSame(['X', 'W', null], array_column($saved, 'sex_listed'));
        self::assertSame('Open', $saved[1]['division']);
        self::assertSame('River Club', $saved[0]['club']);
        self::assertSame($rows, array_map(static fn($r) => json_decode($r['raw_data'], true), $saved));
        self::assertSame([['pausatf_results_imported', 43, 3]], $this->imported());
    }

    public function test_mixed_records_use_age_on_race_day_and_the_nonempty_identity_fields(): void {
        $rows = [
            ['result_id' => 1, 'user' => ['first_name' => 'Sam', 'last_name' => 'Runner', 'gender' => '', 'age' => 66],
                'gender' => 'F', 'dob' => '1960-03-01', 'bib' => '', 'bib_num' => '008', 'clock_time' => '19:20'],
            ['result_id' => 2, 'first_name' => 'Jo', 'last_name' => 'Runner', 'bib' => 0, 'bib_num' => '0',
                'dob' => '1960-02-14', 'user' => ['dob' => '2/14/1960'], 'clock_time' => '19:21'],
        ];
        $this->feed($rows, self::RACE, ['num_finishers' => 2] + self::SET);
        self::assertTrue($this->client->import_race_results(22)['success']);
        $saved = $this->saved();
        self::assertSame(['Sam Runner', 'Jo Runner'], array_column($saved, 'athlete_name'));
        self::assertSame([37, 38], array_column($saved, 'athlete_age'));
        self::assertSame(['008', '0'], array_column($saved, 'bib'));
        self::assertSame(['F', null], array_column($saved, 'sex_listed'));
        self::assertSame($rows, array_map(static fn($r) => json_decode($r['raw_data'], true), $saved));
    }

    public function test_conflicting_profile_data_does_not_create_an_event(): void {
        $user = ['first_name' => 'Zoë', 'last_name' => 'Runner'];
        foreach ([
            ['user' => $user, 'dob' => '1960-03-01'],
            ['user' => $user, 'dob' => '2000-01-01', 'age' => null],
            ['user' => ['dob' => '1960-01-01'] + $user, 'dob' => '1960-02-01'],
            ['user' => ['first_name' => 'Jo'] + $user],
            ['user' => ['last_name' => 'Walker'] + $user],
            ['user' => ['gender' => 'F'] + $user],
            ['bib_num' => '0030'],
        ] as $index => $bad) {
            $this->feed([$bad + self::ROW]);
            self::assertFalse($this->client->import_race_results(22)['success'], "Conflicting identity $index");
        }
        self::assertSame([], $GLOBALS['created']);
        self::assertSame([], $this->imported());
    }

    public function test_rejects_failed_or_mismatched_response_metadata(): void {
        $sets = ['individual_results_sets' => [['results' => [self::ROW]] + self::SET]];
        foreach ([['success' => false], ['success' => 'F'], ['race_id' => 23], ['event_id' => 34],
            ['individual_result_set_id' => 88], ['page' => 2]] as $wrong) {
            $this->queue(['race' => self::RACE]);
            $this->queue(['individual_results_sets' => [self::SET]]);
            $this->queue($wrong + $sets);
            self::assertFalse($this->client->import_race_results(22)['success']);
        }
        self::assertSame([], $GLOBALS['created']);
        self::assertSame([], $this->imported());
        $this->queue(['race_id' => 23, 'race' => self::RACE]);
        self::assertNull($this->client->get_race(22));
        $this->queue(['event_id' => 34, 'individual_results_sets' => [self::SET]]);
        self::assertSame([], $this->client->get_result_sets(22, 33));
        $this->queue(['success' => true, 'race_id' => '22', 'event_id' => 33, 'page' => '1', 'individual_result_set_id' => 87] + $sets);
        self::assertSame([self::ROW], $this->client->get_results(22, 33));
    }

    public function test_follows_the_documented_result_set_and_page_contract(): void {
        $rows = [];
        for ($i = 1; $i <= 1001; ++$i) {
            $rows[] = ['result_id' => $i, 'bib' => (string) $i, 'place' => $i] + self::ROW;
        }
        $this->feed($rows, self::RACE, ['num_finishers' => '1001'] + self::SET);
        $answer = $this->client->import_race_results(22, ['event_id' => '33', 'individual_result_set_id' => '87']);
        self::assertTrue($answer['success']);
        self::assertCount(1001, $this->saved());
        self::assertSame(11, $GLOBALS['wpdb']->result_inserts);
        self::assertSame(1001, $this->saved()[1000]['place']);
        self::assertCount(4, $GLOBALS['requests']);
        foreach ($GLOBALS['requests'] as $i => [$url, $args]) {
            self::assertSame('api.runsignup.com', parse_url($url, PHP_URL_HOST));
            self::assertSame(0, $args['redirection']);
            $suffix = ['', '/results/get-result-sets', '/results/get-results', '/results/get-results'][$i];
            self::assertSame('/rest/race/22' . $suffix, parse_url($url, PHP_URL_PATH));
            parse_str(parse_url($url, PHP_URL_QUERY), $params);
            if ($i > 0) {
                self::assertSame('33', $params['event_id']);
                self::assertSame('T', $params['include_total_finishers']);
            }
            if ($i > 1) {
                self::assertSame('87', $params['individual_result_set_id']);
                self::assertSame((string) ($i - 1), $params['page']);
                self::assertSame('T', $params['supports_nb']);
                self::assertArrayNotHasKey('expected_finishers', $params);
            }
        }
    }

    public function test_an_inconsistent_second_page_or_duplicate_id_never_creates_a_post(): void {
        $first = [];
        for ($i = 1; $i <= 1000; ++$i) {
            $first[] = ['result_id' => $i] + self::ROW;
        }
        $set = ['num_finishers' => 1001] + self::SET;
        $last = ['results' => [['result_id' => 1001] + self::ROW]] + $set;
        foreach ([
            [503, $last], [200, ['results' => []] + $set], [200, ['results' => [['result_id' => '1', 'bib' => 88] + self::ROW]] + $set],
            [200, ['num_finishers' => 1002] + $last], [200, ['individual_result_set_id' => 88] + $last],
            [200, ['preliminary_results' => 'T'] + $last], [200, ['public_results' => 'F'] + $last],
        ] as [$status, $second]) {
            $this->feed($first, self::RACE, $set);
            $this->queue(['individual_results_sets' => [$second]], $status);
            self::assertFalse($this->client->import_race_results(22)['success']);
            self::assertSame([], $GLOBALS['http']);
            self::assertSame([], $GLOBALS['created']);
            self::assertSame([], $this->imported());
        }
    }

    public function test_separates_editions_and_distances_without_publishing_another_set_twice(): void {
        $events = [
            self::EVENT, ['event_id' => 34, 'name' => '10K'] + self::EVENT,
            ['event_id' => 35, 'start_time' => '02/13/1999 07:00'] + self::EVENT,
        ];
        $race = ['events' => $events] + self::RACE;
        $this->queue(['race' => $race]);
        self::assertFalse($this->client->import_race_results(22)['success']);
        $this->queue(['race' => $race]);
        $this->queue(['individual_results_sets' => [self::SET, ['individual_result_set_id' => 88] + self::SET]]);
        self::assertFalse($this->client->import_race_results(22, ['event_id' => 33])['success']);
        self::assertSame([], $GLOBALS['created']);
        foreach ($events as $index => $event) {
            $this->feed([self::ROW], $race, ['individual_result_set_id' => 87 + $index] + self::SET);
            $saved = $this->client->import_race_results(22, ['event_id' => $event['event_id']]);
            self::assertSame(43 + $index, $saved['event_id']);
            self::assertTrue($saved['success']);
        }
        self::assertSame('1999-02-13', get_post_meta(45, '_pausatf_event_date', true));
        $before = $this->saved();
        foreach ([[33, 87], [33, 99], [34, 87]] as [$event, $set]) {
            $this->feed([self::ROW], $race, ['individual_result_set_id' => $set] + self::SET);
            self::assertFalse($this->client->import_race_results(22, ['event_id' => $event])['success']);
        }
        self::assertSame($before, $this->saved());
        self::assertCount(3, $GLOBALS['created']);
        self::assertCount(3, $this->imported());
    }

    public function test_legacy_race_only_metadata_requires_review(): void {
        \PAUSATF\Results\update_post_meta(42, '_pausatf_runsignup_id', '22');
        $before = $this->saved(42);
        $this->feed();
        $answer = $this->client->import_race_results(22);
        self::assertFalse($answer['success']);
        self::assertSame(42, $answer['event_id']);
        self::assertSame($before, $this->saved(42));
        self::assertSame([], $GLOBALS['created']);
    }

    public function test_invalid_race_set_or_row_is_rejected_before_publication(): void {
        foreach ([['race_id' => 21], ['events' => []], ['is_draft_race' => 'T'], ['is_private_race' => 'T'],
            ['events' => [['start_time' => '02/29/1998 08:00'] + self::EVENT]], ['address' => ['city' => []]]] as $bad) {
            $this->queue(['race' => $bad + self::RACE]);
            self::assertFalse($this->client->import_race_results(22)['success']);
        }
        foreach ([['public_results' => 'F'], ['preliminary_results' => 'T'], ['num_finishers' => '1.5'],
            ['num_finishers' => 100001], ['event_id' => 34], ['race_id' => 21]] as $bad) {
            $this->queue(['race' => self::RACE]);
            $this->queue(['individual_results_sets' => [$bad + self::SET]]);
            self::assertFalse($this->client->import_race_results(22)['success']);
        }
        foreach ([['clock_time' => '0:60:10'], ['chip_time' => '18:03.3 trailing'], ['age' => 121], ['user' => []],
            ['race_id' => 21], ['age' => 66, 'dob' => '1960-03-01'], ['dob' => '1998-02-15'],
            ['clock_time' => 'DNF'], ['chip_time' => 'DNS'], ['clock_time' => 'DNF', 'chip_time' => 'DNS'],
            ['clock_time' => '00:00', 'chip_time' => ''], ['clock_time' => '', 'chip_time' => ''], ['age' => null, 'dob' => '1998-02-15'], ['place' => '4th'], ['bib' => []], ['result_id' => 0], ['event_id' => 34]] as $bad) {
            $this->feed([$bad + self::ROW]);
            self::assertFalse($this->client->import_race_results(22)['success']);
        }
        self::assertSame([], $GLOBALS['created']);
        self::assertSame([], $this->imported());
    }

    public function test_trashed_and_unscoped_imports_remain_recoverable(): void {
        \PAUSATF\Results\update_post_meta(8, '_pausatf_runsignup_id', '22');
        foreach ([['33', '87'], ['', '99'], ['42', ''], ['bad', '99']] as [$event, $set]) {
            \PAUSATF\Results\update_post_meta(8, '_pausatf_runsignup_event_id', $event);
            \PAUSATF\Results\update_post_meta(8, '_pausatf_runsignup_set_id', $set);
            $this->feed();
            $result = $this->client->import_race_results(22);
            self::assertFalse($result['success']);
            self::assertSame(8, $result['event_id']);
        }
        self::assertSame('trash', \PAUSATF\Results\get_post_status(8));
        self::assertSame([], $GLOBALS['created']);
        self::assertSame([], $this->imported());
    }

    public function test_direct_page_reads_validate_scope_and_preserve_query_parameters(): void {
        foreach ([false, [], ['result_id' => 'invalid'], ['race_id' => 99] + self::ROW, ['event_id' => 99] + self::ROW,
            ['individual_result_set_id' => 99] + self::ROW] as $row) {
            $this->queue(['individual_results_sets' => [['results' => [$row]] + self::SET]]);
            self::assertSame([], $this->client->get_results(22, 33, ['individual_result_set_id' => 87]));
        }
        $this->queue(['individual_results_sets' => [['results' => [self::ROW]] + self::SET]]);
        $params = ['individual_result_set_id' => 87, 'page' => 3, 'results_per_page' => 25, 'last_name' => 'Runner'];
        self::assertSame([self::ROW], $this->client->get_results(22, 33, $params));
        [$url] = end($GLOBALS['requests']);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        foreach ($params as $field => $value) {
            self::assertSame((string) $value, $query[$field]);
        }
    }

    public function test_status_and_time_fallback_match_the_selected_display(): void {
        $this->feed([
            ['clock_time' => 'DNF', 'chip_time' => ''] + self::ROW,
            ['result_id' => 101, 'clock_time' => 'NONE', 'chip_time' => 'DNS'] + self::ROW,
            ['result_id' => 102, 'clock_time' => 'NONE', 'chip_time' => '18:00.5'] + self::ROW,
        ], self::RACE, ['num_finishers' => 3] + self::SET);
        self::assertTrue($this->client->import_race_results(22)['success']);
        self::assertSame([null, null, 1081], array_column($this->saved(), 'time_seconds'));
        self::assertSame(['DNF', 'DNS', '18:00.5'], array_column($this->saved(), 'time_display'));
    }

    public function test_retry_does_not_insert_rows_again_or_repeat_the_notification(): void {
        $GLOBALS['reject_publish'] = true;
        $this->feed();
        self::assertFalse($this->client->import_race_results(22)['success']);
        $saved = $this->saved();
        self::assertCount(1, $saved);
        $GLOBALS['reject_publish'] = false;
        foreach (['_pausatf_runsignup_event_id', '_pausatf_runsignup_set_id', '_pausatf_runsignup_id'] as $key) {
            $this->db->prepare("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (43, ?, '999')")->execute([$key]);
            $this->feed();
            self::assertFalse($this->client->import_race_results(22)['success']);
            self::assertSame([], $this->imported());
            $this->db->prepare("DELETE FROM wp_postmeta WHERE post_id=43 AND meta_key=? AND meta_value='999'")->execute([$key]);
        }
        $this->feed();
        self::assertTrue($this->client->import_race_results(22)['success']);
        self::assertSame($saved, $this->saved());
        self::assertSame(1, $GLOBALS['wpdb']->result_inserts);
        self::assertSame([['pausatf_results_imported', 43, 1]], $this->imported());
    }

    public function test_explicit_selection_among_multiple_sets_and_exact_full_page(): void {
        $rows = [];
        for ($id = 1; $id <= 1000; ++$id) {
            $rows[] = ['result_id' => $id] + self::ROW;
        }
        $set = ['num_finishers' => count($rows)] + self::SET;
        $this->queue(['race' => self::RACE]);
        $this->queue(['individual_results_sets' => [['individual_result_set_id' => 86] + $set, $set]]);
        $this->queue(['individual_results_sets' => [['results' => $rows] + $set]]);
        $answer = $this->client->import_race_results(22, ['individual_result_set_id' => 87]);
        self::assertTrue($answer['success']);
        self::assertCount(1000, $this->saved());
        self::assertCount(3, $GLOBALS['requests']);
    }

    public function test_rejects_an_incomplete_registration_without_contacting_the_provider(): void {
        define('PAUSATF_RUNSIGNUP_API_REG', 'registration');
        self::assertFalse($this->client->import_race_results(22)['success']);
        self::assertSame([], $GLOBALS['requests']);
    }

    public function test_v2_and_registered_caller_use_separate_header_fields(): void {
        define('PAUSATF_RUNSIGNUP_V2', true);
        define('PAUSATF_RUNSIGNUP_API_REG', 'registration');
        define('PAUSATF_RUNSIGNUP_API_REG_SECRET', 'registration-fixture');
        $this->feed();
        self::assertTrue($this->client->import_race_results(22)['success']);
        foreach ($GLOBALS['requests'] as [$url, $args]) {
            parse_str(parse_url($url, PHP_URL_QUERY), $params);
            self::assertSame('registration', $params['rsu_api_reg']);
            self::assertSame('fixture', $params['rsu_api_key']);
            self::assertArrayNotHasKey('api_secret', $params);
            self::assertSame('fixture', $args['headers']['X-RSU-API-SECRET']);
            self::assertSame('registration-fixture', $args['headers']['X-RSU-API-REG-SECRET']);
        }
    }
}
