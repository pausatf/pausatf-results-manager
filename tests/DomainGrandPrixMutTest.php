<?php
/**
 * Pins docs/domain-checks/grand-prix-mut.md.
 */

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\CSVImporter;
use PAUSATF\Results\GrandPrixRules;
use PAUSATF\Results\GrandPrixStandings;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/class-grand-prix-standings.php';

class DomainGrandPrixMutTest extends TestCase {
    /** @return array<string, mixed> */
    private static function runner(string $name, int $place, ?int $metres): array {
        return ['event_id' => 1, 'athlete_name' => $name, 'athlete_id' => null, 'sex' => 'M', 'athlete_age' => 25,
            'place' => $place, 'time_seconds' => 86400, 'club' => '', 'division' => '',
            'raw_data' => json_encode($metres === null ? [] : ['distance_covered_m' => $metres])];
    }

    /** @return array<string, float> Name => division points. */
    private static function points(array $results, array $event = []): array {
        $event += ['event_id' => 1, 'multiplier' => 1.0, 'event_date' => '2026-05-01', 'is_duration' => 1];
        $out = [];
        foreach (GrandPrixStandings::compute(GrandPrixRules::get(GrandPrixRules::MUT), [$event], $results, 2026) as $row) {
            if ($row['entry_type'] === 'individual') {
                $out[$row['name']] = $row['total_points'];
            }
        }
        return $out;
    }

    public function test_mut_values(): void {
        $rules = GrandPrixRules::get(GrandPrixRules::MUT);
        self::assertSame([40, 31, 24, 19, 16, 14, 12, 11, 10, 9, 8, 7, 6, 5, 4, 3, 2, 1], GrandPrixRules::MUT_POINTS);
        self::assertSame(['type' => 'mut', 'count' => 7, 'max_above_one' => 4, 'max_at_two' => 1], $rules['selection']);
        self::assertSame(['OPEN' => 16, '30' => 30, '40' => 40, '50' => 50, '60' => 60, '70' => 70, '80' => 80], $rules['divisions']);
    }

    public function test_a_duration_race_ranks_by_distance_covered(): void {
        $results = [self::runner('Near', 1, 150000), self::runner('Far', 2, 160000)];

        self::assertSame(['Far' => 40.0, 'Near' => 31.0], self::points($results));
    }

    public function test_a_missing_distance_keeps_the_printed_places(): void {
        $results = [self::runner('First', 1, null), self::runner('Second', 2, 160000)];

        self::assertSame(['First' => 40.0, 'Second' => 31.0], self::points($results));
    }

    public function test_csv_import_keeps_the_distance_covered(): void {
        require_once __DIR__ . '/../includes/class-csv-importer.php';
        $parse = new \ReflectionMethod(CSVImporter::class, 'parse_row');
        $row = $parse->invoke((new \ReflectionClass(CSVImporter::class))->newInstanceWithoutConstructor(),
            ['Far', '160,000'], ['athlete_name' => 0, 'distance_covered_m' => 1], 2);

        self::assertSame(160000, $row['distance_covered_m']);
    }

    public function test_teams_are_the_top_three_and_divisions_are_men_and_women(): void {
        $results = [];
        foreach (['F' => 'Club F', 'M' => 'Club M'] as $sex => $club) {
            for ($i = 1; $i <= 4; $i++) {
                $results[] = ['sex' => $sex, 'club' => $club, 'time_seconds' => 3600 * $i] + self::runner($sex . $i, $i, null);
            }
        }
        $event = ['event_id' => 1, 'multiplier' => 1.5, 'event_date' => '2026-05-01'];
        $teams = [];
        foreach (GrandPrixStandings::compute(GrandPrixRules::get(GrandPrixRules::MUT), [$event], $results, 2026) as $row) {
            if ($row['entry_type'] === 'team') {
                $teams[$row['division']][$row['name']] = $row['total_points'];
            }
        }
        // Rule 4 points times the rule 5 factor; Overall sums a club's divisions.
        self::assertSame(['Club M' => 60.0], $teams['MEN']);
        self::assertSame(['Club F' => 60.0], $teams['WOMEN']);
        self::assertArrayNotHasKey('MIXED', $teams);
        self::assertSame(60.0, $teams['OVERALL']['Club M']);
    }

    /**
     * @param list<array{string, string, float}> $runners Team, sex, time in seconds.
     * @param array<string, mixed> $event
     * @return array<string, array<string, float>> Division => club => points.
     */
    private static function teams(array $runners, array $event = []): array {
        $results = [];
        foreach ($runners as $i => [$club, $sex, $time]) {
            $results[] = ['sex' => $sex, 'club' => $club, 'time_seconds' => $time] + self::runner("Runner {$i}", $i + 1, null);
        }
        $event += ['event_id' => 1, 'multiplier' => 1.0, 'event_date' => '2026-05-01'];
        $teams = [];
        foreach (GrandPrixStandings::compute(GrandPrixRules::get(GrandPrixRules::MUT), [$event], $results, 2026) as $row) {
            if ($row['entry_type'] === 'team') {
                $teams[$row['division']][$row['name']] = $row['total_points'];
            }
        }
        ksort($teams);
        return $teams;
    }

    public function test_the_published_duration_race_with_its_team_sheets(): void {
        // 2026 SF Half Day (factor 1.5): team, sex and published distance of every team runner.
        $sheets = [
            'Club E' => ['MEN' => [['M', 76.0], ['M', 69.9], ['M', 54.5]]],
            'Club P' => ['MEN' => [['M', 43.2], ['M', 45.2], ['M', 40.1]],
                'WOMEN' => [['F', 52.4], ['F', 31.85], ['F', 32.9]],
                'MIXED' => [['F', 55.5], ['M', 46.2], ['M', 51.4]]],
            'Club Q' => ['MEN' => [['M', 31.9], ['M', 34.9], ['M', 40.1]],
                'MIXED' => [['M', 58.6], ['M', 62.7], ['F', 43.2]]],
        ];
        $results = [];
        $declared = [];
        foreach ($sheets as $club => $divisions) {
            foreach ($divisions as $division => $runners) {
                foreach ($runners as [$sex, $distance]) {
                    $name = 'Runner ' . (count($results) + 1);
                    $declared[$name] = $division;
                    $results[] = ['sex' => $sex, 'club' => $club] + self::runner($name, count($results) + 1, (int) round($distance * 1000));
                }
            }
        }
        $GLOBALS['pausatf_test_filters']['pausatf_results_gp_mut_team'] = static fn($team, array $row): string => $declared[$row['athlete_name']];
        try {
            $event = ['event_id' => 1, 'multiplier' => 1.5, 'event_date' => '2026-06-13', 'is_duration' => 1];
            $teams = [];
            foreach (GrandPrixStandings::compute(GrandPrixRules::get(GrandPrixRules::MUT), [$event], $results, 2026) as $row) {
                if ($row['entry_type'] === 'team') {
                    $teams[$row['division']][$row['name']] = $row['total_points'];
                }
            }
        } finally {
            unset($GLOBALS['pausatf_test_filters']['pausatf_results_gp_mut_team']);
        }

        self::assertEquals(['Club E' => 60.0, 'Club P' => 46.5, 'Club Q' => 36.0], $teams['MEN']);
        self::assertEquals(['Club P' => 60.0], $teams['WOMEN']);
        self::assertEquals(['Club Q' => 60.0, 'Club P' => 46.5], $teams['MIXED']);
        // The published Total row for the race.
        self::assertEquals(['Club E' => 60.0, 'Club P' => 153.0, 'Club Q' => 96.0], $teams['OVERALL']);
    }

    public function test_without_a_sheet_mixed_is_the_fastest_three_left_with_both_sexes(): void {
        // Club A: three men and three women make Men and Women teams; the rest, two men
        // ahead of a woman and a third man, make Mixed with the woman.
        $runners = [];
        foreach ([['M', 1], ['M', 2], ['M', 3], ['F', 4], ['F', 5], ['F', 6], ['M', 7], ['M', 8], ['M', 9], ['F', 10]] as [$sex, $hours]) {
            $runners[] = ['A', $sex, 3600 * $hours];
        }
        // Club B's mixed three is faster than what A has left; club C has no woman.
        array_push($runners, ['B', 'M', 3600 * 7], ['B', 'M', 3600 * 8], ['B', 'F', 3600 * 9]);
        array_push($runners, ['C', 'M', 3600], ['C', 'M', 3600], ['C', 'M', 3600], ['C', 'M', 3600]);

        $teams = self::teams($runners);

        // A's Mixed is 7 + 8 + 10 = 25 hours and B's 24; with 7 + 8 + 9 all men it would not count.
        self::assertSame(['B' => 40.0, 'A' => 31.0], $teams['MIXED']);
        self::assertSame(['A' => 40.0], $teams['WOMEN']);
        self::assertSame(102.0, $teams['OVERALL']['A']);
        self::assertArrayNotHasKey('C', $teams['MIXED']);
    }

    public function test_a_longer_mixed_sheet_still_takes_both_sexes(): void {
        $GLOBALS['pausatf_test_filters']['pausatf_results_gp_mut_team'] = static fn(): string => 'Mixed';
        try {
            $teams = self::teams([['A', 'M', 1.0], ['A', 'M', 2.0], ['A', 'M', 3.0], ['A', 'F', 4.0]]);
        } finally {
            unset($GLOBALS['pausatf_test_filters']['pausatf_results_gp_mut_team']);
        }

        self::assertSame(['MIXED' => ['A' => 40.0], 'OVERALL' => ['A' => 40.0]], $teams);
    }

    public function test_published_mixed_season_counts_seven_with_four_above_factor_one(): void {
        // One club's published 2026 Mixed row: ten scores, three shown as dropped, total 333.
        $factors = [1.0, 1.5, 1.5, 1.0, 1.5, 1.0, 1.0, 1.5, 1.0, 1.5];
        $points = [31.0, 60.0, 36.0, 40.0, 46.5, 40.0, 31.0, 46.5, 40.0, 60.0];
        $races = [];
        $events = [];
        foreach ($points as $i => $score) {
            $races[] = ['event_id' => $i, 'place' => 1, 'points' => $score, 'counted' => true];
            $events[$i] = ['multiplier' => $factors[$i], 'championship' => false];
        }
        $select = new \ReflectionMethod(GrandPrixStandings::class, 'select');

        $counted = array_filter($select->invoke(null, $races, 'mut', GrandPrixRules::get(GrandPrixRules::MUT), $events, 10),
            static fn(array $r): bool => $r['counted']);

        self::assertSame(333.0, array_sum(array_column($counted, 'points')));
        self::assertCount(7, $counted);
    }

    public function test_a_missing_distance_scores_no_team_and_no_unplaced_runner(): void {
        $results = [];
        foreach ([['A', 1, 160000], ['B', 2, 150000], ['C', 3, 140000], ['D', 0, null]] as [$name, $place, $metres]) {
            $results[] = ['club' => 'Club'] + self::runner($name, $place, $metres);
        }

        self::assertSame(['A' => 40.0, 'B' => 31.0, 'C' => 24.0], self::points($results));
        $event = ['event_id' => 1, 'multiplier' => 1.0, 'event_date' => '2026-05-01', 'is_duration' => 1];
        $rows = GrandPrixStandings::compute(GrandPrixRules::get(GrandPrixRules::MUT), [$event], $results, 2026);
        self::assertNotContains('team', array_column($rows, 'entry_type'));
        self::assertFalse(GrandPrixRules::get(GrandPrixRules::MUT)['carry_over']);
    }
}
