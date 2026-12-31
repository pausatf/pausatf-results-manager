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
