<?php
/**
 * calculate_standings() against an in-memory $wpdb double.
 */

namespace PAUSATF\Results\Tests;

use PHPUnit\Framework\TestCase;

/** Minimal wpdb double: canned SELECT results, recorded writes. */
final class StandingsWpdbDouble {
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    /** @var array<string, mixed> */
    public array $series = [];
    /** @var list<array<string, mixed>> */
    public array $events = [];
    /** @var list<array<string, mixed>> */
    public array $results = [];
    /** @var list<array<string, mixed>> */
    public array $inserted = [];

    public function prepare(string $sql, ...$args): string {
        return $sql;
    }
    public function get_row(string $sql, $output = null): ?array {
        return str_contains($sql, 'grand_prix_series') ? $this->series : null;
    }
    public function get_results(string $sql, $output = null): array {
        return str_contains($sql, 'grand_prix_events') ? $this->events : $this->results;
    }
    public function query(string $sql): int {
        return 0;
    }
    public function delete(string $table, array $where): int {
        return 0;
    }
    public function insert(string $table, array $data): int {
        $this->inserted[] = $data;
        return 1;
    }
    public function get_charset_collate(): string {
        return '';
    }
}

class GrandPrixStandingsTest extends TestCase {
    private StandingsWpdbDouble $db;

    protected function setUp(): void {
        global $wpdb;
        $this->db = new StandingsWpdbDouble();
        $wpdb = $this->db;
        require_once __DIR__ . '/fixtures/grand-prix-shortcode.php';
        require_once __DIR__ . '/../includes/class-event-date.php';
        require_once __DIR__ . '/../includes/class-grand-prix.php';
        $this->db->series = [
            'id' => 7, 'place_points' => json_encode(\PAUSATF\Results\GrandPrixScoring::PA_ROAD_POINTS_A),
            'bonus_points' => '{}', 'divisions' => json_encode(['OPEN']), 'min_races' => 0, 'max_races' => null, 'drop_worst' => 0,
        ];
        $this->db->events = [
            ['event_id' => 1, 'multiplier' => 1.0, 'event_name' => 'A', 'event_date' => '2005-01-01'],
            ['event_id' => 2, 'multiplier' => 1.0, 'event_name' => 'B', 'event_date' => '2005-02-01'],
        ];
    }

    /** @param array<string, mixed> $extra */
    private function row(string $name, string $sex, int $event, int $place, array $extra = []): array {
        return $extra + ['athlete_name' => $name, 'athlete_id' => null, 'division' => 'OPEN', 'sex' => $sex,
            'event_id' => $event, 'event_name' => "E{$event}", 'place' => $place, 'time_display' => '30:00'];
    }

    /** @return array<string, array<string, mixed>> */
    private function standings(): array {
        $grand_prix = new \PAUSATF\Results\GrandPrix();
        $grand_prix->calculate_standings(7);
        $out = [];
        foreach ($this->db->inserted as $row) {
            $out[$row['athlete_name'] . '|' . $row['gender']] = $row;
        }
        return $out;
    }

    public function test_open_women_are_ranked_as_women_and_not_merged_with_men(): void {
        $this->db->results = [
            $this->row('Pat Lee', 'M', 1, 1),
            $this->row('Pat Lee', 'F', 1, 1),
        ];
        $rows = $this->standings();
        self::assertSame('F', $rows['Pat Lee|F']['gender']);
        self::assertSame(100.0, (float) $rows['Pat Lee|F']['total_points']);
        self::assertSame(100.0, (float) $rows['Pat Lee|M']['total_points']);
    }

    public function test_single_race_athletes_are_ranked_and_ties_share_a_rank(): void {
        $this->db->results = [
            $this->row('A', 'M', 1, 2), $this->row('A', 'M', 2, 2),   // 90 + 90
            $this->row('B', 'M', 1, 1), $this->row('B', 'M', 2, 3),   // 100 + 81 = 181
            $this->row('C', 'M', 1, 3), $this->row('C', 'M', 2, 1),   // 81 + 100 = 181
            $this->row('D', 'M', 1, 51),                                 // beyond 50th: 0
        ];
        $rows = $this->standings();
        self::assertSame(1, $rows['B|M']['rank_position']);
        self::assertSame(1, $rows['C|M']['rank_position']);
        self::assertSame(3, $rows['A|M']['rank_position']);
        self::assertSame(0.0, (float) $rows['D|M']['total_points']);
        self::assertArrayHasKey('D|M', $rows, 'No PA rule sets a minimum number of races.');
    }

    public function test_two_printed_forms_of_one_archive_athlete_are_one_standing(): void {
        require_once __DIR__ . '/fixtures/site-archive-doubles.php';
        \PAUSATF\Results\AthleteIdentity::set_lookup(static fn(string $key): ?array =>
            $key === 'russ-kiernan' ? ['athlete_key' => 'russ-kiernan', 'people' => []] : null);
        try {
            $this->db->results = [$this->row('Russ Kiernan', 'M', 1, 1), $this->row('Kiernan, Russ', 'M', 2, 1)];
            $rows = $this->standings();
        } finally {
            \PAUSATF\Results\AthleteIdentity::reset();
        }
        self::assertCount(1, $rows);
        self::assertSame(200.0, (float) reset($rows)['total_points']);
    }

    public function test_series_with_a_2026_ruleset_stores_division_age_plus_and_team_rows(): void {
        $this->db->series += ['ruleset' => 'pa_road_2026', 'season_year' => 2026];
        $this->db->results = [];
        foreach (range(1, 5) as $i) {
            $this->db->results[] = $this->row("R{$i}", 'M', 1, $i, ['athlete_age' => 40 + $i, 'club' => 'Club R', 'time_seconds' => 1800 + $i]);
        }
        $grand_prix = new \PAUSATF\Results\GrandPrix();
        $grand_prix->calculate_standings(7);

        $by = [];
        foreach ($this->db->inserted as $row) {
            $by["{$row['entry_type']}|{$row['standing_type']}|{$row['division']}|{$row['athlete_name']}"] = $row;
        }
        self::assertSame(150.0, (float) $by['individual|division|40|R1']['total_points']);
        self::assertSame(135.0, (float) $by['individual|age_plus|OPEN|R2']['total_points']);
        self::assertSame('name:r1', $by['individual|division|40|R1']['athlete_key']);
        self::assertSame(0, $by['individual|division|40|R1']['verified']);
        self::assertSame(10.0, (float) $by['team|team|40|Club R']['total_points']);
    }

    public function test_road_series_part_rejects_events_of_the_wrong_length(): void {
        $grand_prix = new \PAUSATF\Results\GrandPrix();
        // Only the road rule set splits Short and Long series.
        $this->db->series['ruleset'] = 'pa_xc_2026';
        self::assertTrue($grand_prix->add_event_to_series(7, 5, ['series_part' => 'short', 'distance_m' => 15000]));
        $this->db->series['ruleset'] = 'pa_road_2026';
        self::assertTrue($grand_prix->add_event_to_series(7, 6, ['series_part' => 'short', 'distance_m' => 15000, 'team_only' => true]));
        self::assertFalse($grand_prix->add_event_to_series(7, 3, ['series_part' => 'short', 'distance_m' => 15000]));
        self::assertTrue($grand_prix->add_event_to_series(7, 3, ['series_part' => 'long', 'distance_m' => 15000, 'championship' => true]));
        self::assertSame(1, end($this->db->inserted)['is_championship']);
        // The part is read from the series when the caller does not pass it.
        $this->db->series['series_part'] = 'short';
        self::assertFalse($grand_prix->add_event_to_series(7, 4, ['distance_m' => 21097]));
    }

    public function test_add_event_to_series_requires_existing_series_and_event_post(): void {
        $grand_prix = new \PAUSATF\Results\GrandPrix();
        $GLOBALS['pausatf_test_post_types'] = [
            3 => 'pausatf_event',
            8 => 'pausatf_athlete',
            9 => 'page',
        ];
        try {
            self::assertFalse($grand_prix->add_event_to_series(0, 3));
            self::assertFalse($grand_prix->add_event_to_series(-1, 3));
            self::assertFalse($grand_prix->add_event_to_series(7, 0));
            self::assertFalse($grand_prix->add_event_to_series(7, -1));
            self::assertFalse($grand_prix->add_event_to_series(7, 999));
            self::assertFalse($grand_prix->add_event_to_series(7, 8));
            self::assertFalse($grand_prix->add_event_to_series(7, 9));

            $saved_series = $this->db->series;
            $this->db->series = [];
            self::assertFalse($grand_prix->add_event_to_series(7, 3));
            self::assertSame([], $this->db->inserted);

            $this->db->series = $saved_series;
            self::assertTrue($grand_prix->add_event_to_series(7, 3));
            self::assertCount(1, $this->db->inserted);
            self::assertSame(7, $this->db->inserted[0]['series_id']);
            self::assertSame(3, $this->db->inserted[0]['event_id']);
        } finally {
            unset($GLOBALS['pausatf_test_post_types']);
        }
    }

    public function test_headings_do_not_call_unlisted_sex_men(): void {
        self::assertSame('Men', \PAUSATF\Results\GrandPrix::sex_label('M'));
        self::assertSame('Women', \PAUSATF\Results\GrandPrix::sex_label('F'));
        self::assertSame('Sex not listed', \PAUSATF\Results\GrandPrix::sex_label('X'));
        self::assertSame('', \PAUSATF\Results\GrandPrix::sex_label('X', 'OVERALL'));
    }

    public function test_standings_shortcode_uses_the_plugin_translation_domain(): void {
        $this->db->series += [
            'name' => 'Spring Series', 'season_year' => 2026, 'description' => '',
        ];
        $this->db->series['drop_worst'] = 1;
        $this->db->events = [['event_id' => 1], ['event_id' => 2]];
        $this->db->results = [[
            'gender' => 'F', 'division' => 'OPEN', 'rank_position' => 1, 'athlete_id' => null,
            'athlete_name' => 'Runner', 'races_completed' => 2, 'total_points' => 200,
            'results_data' => '[]',
        ]];
        $GLOBALS['pausatf_test_translations'] = [
            'Events:' => 'Races total:', 'Min Races:' => 'Minimum races:', 'Drop Worst:' => 'Dropped races:',
            'Women' => 'Women translated', 'Rank' => 'Place', 'Athlete' => 'Runner name',
            'Races' => 'Starts', 'Points' => 'Score',
        ];
        try {
            $html = (new \PAUSATF\Results\GrandPrix())->shortcode_standings(['series' => '7', 'year' => 2026]);
        } finally {
            unset($GLOBALS['pausatf_test_translations']);
        }

        foreach (['Races total: 2', 'Minimum races: 0', 'Dropped races: 1', 'Women translated OPEN', 'Place', 'Runner name', 'Starts', 'Score'] as $text) {
            self::assertStringContainsString($text, $html);
        }
    }

    public function test_unverified_standings_are_marked_provisional(): void {
        $this->db->series += ['name' => 'Spring Series', 'season_year' => 2026, 'description' => ''];
        $this->db->results = [$this->row('Lee Kim', 'F', 1, 1)];
        $this->standings();
        self::assertSame(0, $this->db->inserted[0]['verified']);

        $row = $this->db->inserted[0];
        foreach ([0 => true, 1 => false] as $verified => $provisional) {
            $this->db->results = [['verified' => $verified] + $row];
            $html = (new \PAUSATF\Results\GrandPrix())->shortcode_standings(['series' => '7']);
            self::assertSame($provisional, str_contains($html, '(provisional)'));
        }
    }

    public function test_unlabelled_open_result_is_kept_as_unknown_sex(): void {
        $this->db->results = [$this->row('Lee Kim', '', 1, 4)];
        $rows = $this->standings();
        self::assertSame('X', $rows['Lee Kim|X']['gender']);
        self::assertSame(73.0, (float) $rows['Lee Kim|X']['total_points']);
    }
}
