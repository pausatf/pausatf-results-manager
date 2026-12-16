<?php
namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Integrations\AthlinksIntegration;
use function PAUSATF\Results\get_post_meta;
use function PAUSATF\Results\update_post_meta;

require_once __DIR__ . '/fixtures/provider-case.php';

#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class AthlinksHistoryTest extends ProviderImportCase {
    private const RESULT = [
        'resultId' => 12, 'raceId' => 10, 'athleteId' => 77, 'raceName' => 'Winter 5K',
        'raceDate' => '1998-02-14T23:30:00-08:00', 'city' => 'Auburn', 'state' => 'CA',
        'overallPlace' => 3, 'gunTime' => 1012001, 'gunTimeFormatted' => '16:52.001',
        'chipTime' => 1010020, 'chipTimeFormatted' => '16:50.020',
        'gender' => 'W', 'bib' => '0003', 'distance' => '5K',
    ];
    private const OTHER = ['resultId' => 14, 'raceId' => 11, 'raceName' => 'River Run'] + self::RESULT;
    private AthlinksIntegration $client;

    protected function setUp(): void {
        parent::setUp();
        require_once __DIR__ . '/../includes/integrations/class-athlinks-integration.php';
        $this->client = new AthlinksIntegration();
        foreach ([5 => 'A. Runner', 6 => 'Other Runner'] as $id => $name) {
            $GLOBALS['local_athletes'][$id] = (object) [
                'ID' => $id, 'post_type' => 'pausatf_athlete', 'post_status' => 'publish', 'post_title' => $name,
            ];
            $this->db->exec("INSERT INTO wp_posts VALUES ($id, 'pausatf_athlete', 'publish')");
        }
    }

    private function sync(array $rows = [self::RESULT]): array {
        $this->queue(['results' => $rows]);
        return $this->client->sync_athlete_results(5, 77);
    }

    private function first_page(): array {
        $rows = [];
        for ($id = 1; $id <= 100; ++$id) {
            $rows[] = ['resultId' => $id, 'overallPlace' => $id] + self::RESULT;
        }
        return $rows;
    }

    private function legacy(): void {
        update_post_meta(42, '_pausatf_athlinks_race_id', '10');
        update_post_meta(42, '_pausatf_import_source', 'athlinks');
        update_post_meta(42, '_pausatf_event_date', '1998-02-14');
        $this->db->prepare("UPDATE wp_pausatf_results SET athlete_id=5, raw_data=? WHERE id=1")
            ->execute(['{ "source": "athlinks", "athlinks_result_id": "123", "athlinks_race_id": 10 }']);
    }

    public function test_pages_are_complete_before_one_import_per_race(): void {
        $GLOBALS['pausatf_test_filters']['pausatf_results_placement_time'] = static fn($basis, $id) => $id === 43 ? 'net' : $basis;
        $this->queue(['results' => $this->first_page(), 'total' => 102, 'offset' => 0, 'hasMore' => true]);
        $this->queue(['results' => [['resultId' => 101] + self::RESULT, ['resultId' => 102] + self::OTHER], 'offset' => 100]);
        $answer = $this->client->sync_athlete_results(5, 77);
        self::assertTrue($answer['success']);
        self::assertSame(102, $answer['imported']);
        self::assertSame(102, $answer['total']);
        self::assertSame(0, $answer['skipped']);
        self::assertCount(2, $GLOBALS['requests']);
        self::assertStringContainsString('offset=100', $GLOBALS['requests'][1][0]);
        self::assertSame(0, $GLOBALS['requests'][1][1]['redirection']);
        self::assertSame('1998-02-14', get_post_meta(43, '_pausatf_event_date', true));
        self::assertSame(['1998'], $GLOBALS['race_terms'][43]['pausatf_season']);
        self::assertSame('101', get_post_meta(43, '_pausatf_result_count', true));
        self::assertSame(3, $GLOBALS['wpdb']->result_inserts);
        self::assertSame([['pausatf_results_imported', 43, 101], ['pausatf_results_imported', 44, 1]], $this->imported());
        $row = $this->saved()[0];
        self::assertSame(5, $row['athlete_id']);
        self::assertSame('A. Runner', $row['athlete_name']);
        self::assertSame('0003', $row['bib']);
        self::assertSame(1011, $row['time_seconds']);
        self::assertSame('16:50.020', $row['time_display']);
        self::assertSame(1013, $this->saved(44)[0]['time_seconds']);
        self::assertSame('F', $row['sex']);
        self::assertSame('W', $row['sex_listed']);
        self::assertSame(77, $this->client->get_linked_athlinks_id(5));
        self::assertNotEmpty(get_post_meta(5, '_pausatf_athlinks_synced', true));
    }

    public function test_late_page_errors_or_overlaps_have_no_side_effects(): void {
        $last = [['resultId' => 101] + self::RESULT];
        foreach ([
            [503, ['results' => $last]], [200, ['results' => $last, 'error' => 'unavailable']],
            [200, ['results' => $last, 'offset' => 0]], [200, ['results' => $last, 'total' => 100]],
            [200, ['results' => $last, 'nextOffset' => 200]], [200, ['results' => $last, 'total_pages' => 3]],
            [200, ['results' => (object) $last]], [200, ['results' => $last, 'hasMore' => false, 'has_more' => true]],
            [200, ['results' => $last, 'hasMore' => true]], [200, ['results' => []]],
            [200, ['results' => [['resultId' => '1'] + self::OTHER]]], [200, ['results' => [null]]],
            [200, ['results' => [['resultId' => 101, 'raceId' => 11, 'gunTime' => -20] + self::RESULT]]],
        ] as [$status, $body]) {
            $this->queue(['results' => $this->first_page(), 'total' => 101]);
            $this->queue($body, $status);
            self::assertFalse($this->client->sync_athlete_results(5, 77)['success']);
            self::assertSame([], $GLOBALS['http']);
        }
        self::assertSame([], $GLOBALS['created']);
        self::assertSame([], $this->imported());
        self::assertFalse(get_post_meta(5, '_pausatf_athlinks_synced', true));
    }

    public function test_exact_legacy_ids_and_replay_keep_rows_and_corrections(): void {
        $this->legacy();
        $original = $this->saved(42)[0];
        $rows = [self::RESULT, ['resultId' => 123] + self::RESULT];
        $result = $this->sync($rows);
        self::assertTrue($result['success']);
        self::assertSame(1, $result['imported']);
        self::assertSame(1, $result['skipped']);
        self::assertSame($original, $this->saved(42)[0]);
        self::assertSame('2', get_post_meta(42, '_pausatf_result_count', true));
        $this->db->exec("UPDATE wp_pausatf_results SET club='Corrected Club' WHERE id=2");
        $saved = $this->saved(42);
        $raw = json_decode($saved[1]['raw_data'], true);
        self::assertSame(12, $raw['athlinks_result_id']);
        self::assertSame(10, $raw['athlinks_race_id']);
        self::assertSame(77, $raw['athlinks_athlete_id']);
        self::assertSame(1012001, $raw['result']['gunTime']);
        $again = $this->sync(array_reverse($rows));
        self::assertTrue($again['success']);
        self::assertSame(2, $again['skipped']);
        self::assertSame(0, $again['imported']);
        self::assertFalse($this->sync([['overallPlace' => 1] + self::RESULT])['success']);
        self::assertSame($saved, $this->saved(42));
        self::assertSame([['pausatf_results_imported', 42, 1]], $this->imported());
        self::assertSame([], $GLOBALS['created']);
    }

    public function test_partial_history_reports_progress_and_recovers_without_duplicate_results(): void {
        $this->db->exec("CREATE TRIGGER reject_later BEFORE INSERT ON wp_pausatf_results WHEN NEW.event_id=44
            BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        $failed = $this->sync([self::RESULT, self::OTHER]);
        self::assertFalse($failed['success']);
        self::assertSame(1, $failed['imported']);
        self::assertSame(44, $failed['event_id']);
        self::assertSame('draft', \PAUSATF\Results\get_post_status(44));
        self::assertSame([], $this->saved(44));
        self::assertFalse(get_post_meta(5, '_pausatf_athlinks_synced', true));
        self::assertSame(77, $this->client->get_linked_athlinks_id(5));
        self::assertFalse($this->client->sync_athlete_results(6, 77)['success']);
        self::assertFalse($this->client->sync_athlete_results(5, 78)['success']);
        self::assertCount(1, $GLOBALS['requests']);
        $original = $this->saved();
        self::assertSame([['pausatf_results_imported', 43, 1]], $this->imported());
        $this->db->exec('DROP TRIGGER reject_later');
        $retry = $this->sync([self::RESULT, self::OTHER]);
        self::assertTrue($retry['success']);
        self::assertSame(1, $retry['imported']);
        self::assertSame(1, $retry['skipped']);
        self::assertSame($original, $this->saved());
        self::assertCount(2, $GLOBALS['created']);
        self::assertCount(2, $this->imported());
    }

    public function test_failed_append_rolls_back_both_records_and_count(): void {
        $this->legacy();
        $before = $this->saved(42);
        $this->db->exec("CREATE TRIGGER reject_count BEFORE UPDATE ON wp_postmeta WHEN OLD.meta_key='_pausatf_result_count'
            BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        $this->queue(['results' => $this->first_page(), 'total' => 101]);
        $this->queue(['results' => [['resultId' => 101] + self::RESULT]]);
        self::assertFalse($this->client->sync_athlete_results(5, 77)['success']);
        self::assertSame(2, $GLOBALS['wpdb']->result_inserts);
        self::assertSame($before, $this->saved(42));
        self::assertSame('1', get_post_meta(42, '_pausatf_result_count', true));
        self::assertSame([], $this->imported());
        self::assertFalse(get_post_meta(5, '_pausatf_athlinks_synced', true));
    }

    public function test_retries_publication_and_never_steals_another_athletes_result(): void {
        $GLOBALS['reject_publish'] = true;
        self::assertFalse($this->sync()['success']);
        $saved = $this->saved();
        self::assertCount(1, $saved);
        self::assertSame([], $this->imported());
        $GLOBALS['reject_publish'] = false;
        self::assertTrue($this->sync()['success']);
        $this->queue(['results' => [['athleteId' => 78] + self::RESULT]]);
        self::assertFalse($this->client->sync_athlete_results(6, 78)['success']);
        self::assertSame($saved, $this->saved());
        self::assertCount(1, $this->imported());
        self::assertFalse(get_post_meta(6, '_pausatf_athlinks_synced', true));
    }

    public function test_validation_happens_before_a_new_draft_or_sync_stamp(): void {
        foreach ([['athleteId' => 78], ['raceId' => 0], ['raceDate' => '1998-02-29'], ['overallPlace' => -1],
            ['gunTimeFormatted' => 'DNF'], ['chipTimeFormatted' => '16:97.3'], ['chipTimeFormatted' => 'bad'],
            ['chipTimeFormatted' => '12:30'], ['distance' => -5], ['distance' => '-10K'],
            ['gender' => []], ['gunTime' => '17:00'], ['gunTime' => 0, 'chipTime' => null],
            ['chipTimeFormatted' => str_repeat('9', 21)], ['raceName' => ''], ['resultId' => 0]] as $change) {
            self::assertFalse($this->sync([$change + self::RESULT])['success']);
        }
        self::assertFalse($this->sync([self::RESULT, ['raceName' => 'Different', 'resultId' => 13] + self::RESULT])['success']);
        self::assertSame([], $GLOBALS['created']);
        self::assertFalse(get_post_meta(5, '_pausatf_athlinks_synced', true));
        self::assertSame(0, $this->sync([])['imported']);
        self::assertFalse($this->client->sync_athlete_results(5, 77)['success']);
    }

    public function test_duplicate_race_metadata_at_page_boundary_requires_review(): void {
        $insert = $this->db->prepare('INSERT INTO wp_pausatf_results(event_id, athlete_id, raw_data) VALUES(42, ?, ?)');
        for ($i = 1; $i <= 257; ++$i) {
            $insert->execute([$i === 256 ? 5 : 6, json_encode(['source' => 'athlinks', 'athlinks_result_id' => $i, 'athlinks_race_id' => 10])]);
        }
        $repo = new \PAUSATF\Results\Storage\ResultsRepository();
        update_post_meta(42, '_pausatf_athlinks_race_id', '10');
        self::assertTrue($repo->compatible_athlinks_history(5, 77, [256 => 10]));
        self::assertFalse($repo->compatible_athlinks_history(5, 77, [257 => 10]));
        $this->db->exec("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (42, '_pausatf_athlinks_race_id', '10')");
        self::assertFalse($repo->compatible_athlinks_history(5, 77, [256 => 10]));
    }

    public function test_combination_placement_sees_original_fields_without_storing_extra_profile_data(): void {
        $GLOBALS['pausatf_test_filters']['pausatf_results_placement_time'] = static fn() => 'combination';
        $GLOBALS['pausatf_test_filters']['pausatf_results_placement_time_combination'] =
            static fn($basis, $context) => ($context['athleteId'] ?? 0) === 77 && ($context['wave'] ?? '') === 'B' ? 'net' : 'gun';
        $answer = $this->sync([['wave' => 'B', 'profileNote' => 'Fixture only'] + self::RESULT]);
        self::assertTrue($answer['success']);
        $result = $this->saved()[0];
        self::assertSame(1011, $result['time_seconds']);
        self::assertSame('16:50.020', $result['time_display']);
        $source = json_decode($result['raw_data'], true, 64, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('profileNote', $source['result']);
        self::assertArrayNotHasKey('wave', $source['result']);
    }

    public function test_profile_identifiers_must_agree_before_saving_a_link(): void {
        foreach ([['athleteId' => 77, 'id' => 78], ['athleteId' => null, 'id' => 77], ['id' => 0, 'athleteId' => 77]] as $profile) {
            $this->queue(['athlete' => $profile]);
            self::assertFalse($this->client->link_athlete(5, 77));
            self::assertNull($this->client->get_linked_athlinks_id(5));
        }
        $this->queue(['athlete' => ['athleteId' => '77', 'id' => 77]]);
        self::assertTrue($this->client->link_athlete(5, 77));
    }

    public function test_paginated_identity_check_ignores_unrelated_malformed_keys(): void {
        $insert = $this->db->prepare('INSERT INTO wp_pausatf_results(event_id, athlete_id, raw_data) VALUES(42, 6, ?)');
        for ($index = 0; $index < 512; ++$index) {
            $insert->execute([json_encode(['source' => $index % 2 ? 'csv' : 'athlinks', 'athlinks_result_id' => [99]])]);
        }
        $insert->execute(['{"source":"athlinks","athlinks_result_id":"123","athlinks_race_id":11}']);
        self::assertFalse($this->sync([['resultId' => 123] + self::RESULT])['success']);
        self::assertSame([], $GLOBALS['created']);
        self::assertTrue($this->sync()['success']);
        self::assertCount(1, $this->saved());
    }

    public function test_global_identity_cannot_be_reused_across_profiles_and_races(): void {
        $this->legacy();
        $before = $this->saved(42);
        $this->queue(['results' => [['athleteId' => 78, 'resultId' => 123] + self::OTHER]]);
        self::assertFalse($this->client->sync_athlete_results(6, 78)['success']);
        self::assertNull($this->client->get_linked_athlinks_id(6));
        self::assertSame($before, $this->saved(42));
        self::assertSame([], $GLOBALS['created']);
        add_option('pausatf_athlinks_history_write', '1');
        self::assertFalse($this->sync()['success']);
        self::assertNull($this->client->get_linked_athlinks_id(5));
        self::assertTrue(delete_option('pausatf_athlinks_history_write'));
        self::assertTrue($this->sync()['success']);
    }

    public function test_athlete_withdrawal_stops_the_next_race_and_the_final_timestamp(): void {
        update_post_meta(5, '_pausatf_athlinks_synced', '2025-01-01 00:00:00');
        $GLOBALS['import_listener'] = static function () {
            $GLOBALS['local_athletes'][5]->post_status = 'draft';
        };
        $answer = $this->sync([self::RESULT, self::OTHER]);
        self::assertFalse($answer['success']);
        self::assertSame(1, $answer['imported']);
        self::assertCount(1, $GLOBALS['created']);
        self::assertSame('2025-01-01 00:00:00', get_post_meta(5, '_pausatf_athlinks_synced', true));
        $GLOBALS['local_athletes'][5]->post_status = 'publish';
        $retry = $this->sync([self::RESULT, self::OTHER]);
        self::assertFalse($retry['success']);
        self::assertSame(1, $retry['skipped']);
        self::assertSame(1, $retry['imported']);
        self::assertSame('2025-01-01 00:00:00', get_post_meta(5, '_pausatf_athlinks_synced', true));
    }

    public function test_lost_link_during_import_prevents_sync_timestamp(): void {
        $GLOBALS['import_listener'] = static function () {
            \PAUSATF\Results\delete_post_meta(5, '_pausatf_athlinks_id');
        };
        $answer = $this->sync([self::RESULT, self::OTHER]);
        self::assertCount(1, $GLOBALS['created']);
        self::assertFalse($answer['success']);
        self::assertSame(1, $answer['imported']);
        self::assertFalse(get_post_meta(5, '_pausatf_athlinks_synced', true));
        unset($GLOBALS['import_listener']);
        self::assertSame(1, $this->sync()['skipped']);
        self::assertSame(77, $this->client->get_linked_athlinks_id(5));
        self::assertCount(1, $this->imported());
    }

    public function test_moved_or_unlinked_result_is_not_recreated(): void {
        $this->legacy();
        $original = $this->saved(42);
        self::assertFalse($this->sync([self::OTHER, ['raceId' => 9, 'resultId' => 123] + self::RESULT])['success']);
        \PAUSATF\Results\delete_post_meta(42, '_pausatf_athlinks_race_id');
        self::assertFalse($this->sync([['resultId' => '123'] + self::RESULT])['success']);
        self::assertSame([], $GLOBALS['created']);
        self::assertSame($original, $this->saved(42));
        self::assertNull($this->client->get_linked_athlinks_id(5));
    }

    public function test_replay_accepts_decimal_id_strings_and_rejects_another_race(): void {
        self::assertTrue($this->sync()['success']);
        $original = $this->saved();
        $retry = $this->sync([['resultId' => '12', 'raceId' => '10'] + self::RESULT]);
        self::assertTrue($retry['success']);
        self::assertSame(1, $retry['skipped']);
        self::assertFalse($this->sync([['raceId' => 11] + self::RESULT])['success']);
        self::assertSame($original, $this->saved());
        self::assertCount(1, $GLOBALS['created']);
        self::assertCount(1, $this->imported());
    }

    public function test_locked_append_checks_distance_competition_day_and_ambiguous_metadata(): void {
        $this->legacy();
        $before = $this->saved(42);
        update_post_meta(42, '_pausatf_event_distance', '10K');
        self::assertFalse($this->sync()['success']);
        update_post_meta(42, '_pausatf_event_distance', '5K');
        update_post_meta(42, '_pausatf_event_start', '1999-02-14 00:00:00');
        self::assertFalse($this->sync()['success']);
        update_post_meta(42, '_pausatf_event_start', '1998-02-14 00:00:00');
        $this->db->exec("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (42, '_pausatf_event_distance', '5K')");
        self::assertFalse($this->sync()['success']);
        self::assertSame($before, $this->saved(42));
        self::assertSame([], $this->imported());
        update_post_meta(42, '_pausatf_event_distance', '5K');
        self::assertTrue($this->sync()['success']);
    }

    public function test_explicit_nonfinish_keeps_status_without_a_scoring_time(): void {
        $dnf = ['raceDate' => '2/14/1998', 'overallPlace' => null, 'gunTime' => null, 'chipTime' => null,
            'gunTimeFormatted' => 'DNF', 'chipTimeFormatted' => ''] + self::RESULT;
        self::assertFalse($this->sync([['chipTimeFormatted' => 'DNS'] + $dnf])['success']);
        self::assertFalse($this->sync([['overallPlace' => 3] + $dnf])['success']);
        self::assertTrue($this->sync([$dnf])['success']);
        self::assertSame('1998-02-14', get_post_meta(43, '_pausatf_event_date', true));
        self::assertNull($this->saved()[0]['time_seconds']);
        self::assertSame('DNF', $this->saved()[0]['time_display']);
    }

    public function test_conflicting_profile_links_and_unpublished_athletes_are_refused(): void {
        self::assertFalse($this->client->sync_athlete_results(42, 77)['success']);
        $GLOBALS['local_athletes'][5]->post_status = 'draft';
        self::assertFalse($this->client->sync_athlete_results(5, 77)['success']);
        $GLOBALS['local_athletes'][5]->post_status = 'publish';
        update_post_meta(6, '_pausatf_athlinks_id', '77');
        self::assertFalse($this->client->sync_athlete_results(5, 77)['success']);
        self::assertFalse($this->client->sync_athlete_results(6, 78)['success']);
        self::assertSame([], $GLOBALS['requests']);
        $this->queue(['athlete' => ['athleteId' => 79]]);
        self::assertFalse($this->client->link_athlete(5, 78));
        $this->queue(['athlete' => ['athleteId' => 78, 'name' => "O'Brien"]]);
        self::assertTrue($this->client->link_athlete(5, 78));
        self::assertSame(78, $this->client->get_linked_athlinks_id(5));
        self::assertSame("O'Brien", json_decode(get_post_meta(5, '_pausatf_athlinks_profile', true), true)['name']);
    }
}
