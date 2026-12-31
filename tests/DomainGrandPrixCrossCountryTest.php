<?php
/**
 * Pins docs/domain-checks/grand-prix-cross-country.md.
 */

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\GrandPrixRules;
use PAUSATF\Results\XCTeamScoring;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/class-grand-prix-rules.php';
require_once __DIR__ . '/../includes/class-xc-team-scoring.php';

class DomainGrandPrixCrossCountryTest extends TestCase {
    /**
     * @param array<int, string> $teams Finishing place => team.
     * @return list<array<string, mixed>>
     */
    private static function race(array $teams): array {
        $out = [];
        foreach ($teams as $place => $team) {
            $out[] = ['id' => $place, 'place' => $place, 'team' => $team, 'eligible' => true];
        }
        return $out;
    }

    public function test_cross_country_values(): void {
        $rules = GrandPrixRules::get(GrandPrixRules::XC);
        self::assertSame(['type' => 'best_plus_championship', 'best' => 5], $rules['selection']);
        self::assertSame([15.0, 13.5, 12.0, 10.5, 9.0, 7.5, 6.0, 4.5, 3.0, 1.5], XCTeamScoring::TEAM_POINTS);
        foreach ([['M', 'OPEN', 5, 4], ['M', '40', 5, 4], ['F', 'OPEN', 5, 4], ['M', '50', 4, 3], ['F', '40', 3, null],
            ['M', '60', 3, null]] as [$sex, $division, $scorers, $short]) {
            $size = XCTeamScoring::division_rules($sex, $division);
            self::assertSame([$scorers, $short], [$size['scorers'], $size['short_min']], $sex . $division);
        }
    }

    public function test_a_complete_b_team_takes_a_place_and_scores_nothing(): void {
        // Club A fills an A team, two displacers and a full B team ahead of club C.
        $teams = array_fill(1, 12, 'A') + array_fill_keys(range(13, 17), 'C');

        $scored = XCTeamScoring::score(self::race($teams), XCTeamScoring::division_rules('M', 'OPEN'));

        self::assertSame([['A', false, 1, 15.0], ['A', true, 2, 0.0], ['C', false, 3, 12.0]],
            array_map(static fn(array $t): array => [$t['team'], $t['b_team'], $t['place'], $t['points']], $scored));
    }

    /**
     * One published team table, scored from its runners' places.
     *
     * @param array<string, list<int>> $clubs Club => every published place, A and B together.
     * @return list<array{string, bool, int, int, float}> Club, B team, place, score, points.
     */
    private static function published(array $clubs, string $division): array {
        $teams = [];
        foreach ($clubs as $club => $places) {
            $teams += array_fill_keys($places, $club);
        }
        return array_map(static fn(array $t): array => [$t['team'], $t['b_team'], $t['place'], $t['score'], $t['points']],
            XCTeamScoring::score(self::race($teams), XCTeamScoring::division_rules('M', $division)));
    }

    public function test_short_b_teams_as_published(): void {
        // 2026 Golden Gate, 50+ men: three B teams, two of them one runner short.
        self::assertSame([
            ['A', false, 1, 16, 15.0], ['B', false, 2, 29, 13.5], ['C', false, 3, 69, 12.0],
            ['D', false, 4, 96, 10.5], ['E', false, 5, 132, 9.0], ['C', true, 6, 150, 0.0],
            ['F', false, 7, 42, 6.0], ['A', true, 8, 58, 0.0], ['G', false, 9, 90, 3.0], ['B', true, 10, 122, 0.0],
        ], self::published([
            'A' => [2, 3, 5, 6, 7, 10, 14, 21, 23], 'B' => [1, 8, 9, 11, 12, 16, 38, 40, 44],
            'C' => [15, 17, 18, 19, 24, 32, 34, 36, 39, 41, 42], 'D' => [20, 22, 26, 28],
            'E' => [27, 33, 35, 37, 43], 'F' => [4, 13, 25], 'G' => [29, 30, 31],
        ], '50'));
    }

    public function test_a_b_team_has_its_own_displacers_as_published(): void {
        // 2026 championship, 50+ men: each B team's fifth and sixth runners take places.
        self::assertSame([
            ['A', false, 1, 14, 15.0], ['B', false, 2, 43, 13.5], ['A', true, 3, 54, 0.0],
            ['C', false, 4, 69, 10.5], ['D', false, 5, 86, 9.0], ['E', false, 6, 114, 7.5],
            ['C', true, 7, 122, 0.0], ['F', false, 8, 111, 4.5],
        ], self::published([
            'A' => [2, 3, 4, 5, 6, 7, 10, 13, 15, 16, 21, 25], 'B' => [1, 11, 14, 17],
            'C' => [12, 18, 19, 20, 22, 24, 27, 29, 32, 34, 38, 41], 'D' => [9, 23, 26, 28, 31, 33],
            'E' => [8, 30, 37, 39], 'F' => [35, 36, 40],
        ], '50'));
    }

    public function test_runners_on_neither_team_take_no_place(): void {
        // Club A has two runners past its A team, too few for a B team.
        $teams = array_fill(1, 9, 'A') + array_fill_keys(range(10, 14), 'C');

        $scored = XCTeamScoring::score(self::race($teams), XCTeamScoring::division_rules('M', 'OPEN'));

        // C places 8 to 12, not 10 to 14.
        self::assertSame([15, 50], array_column($scored, 'score'));
    }

    public function test_individual_points_divisions_and_team_size_limits(): void {
        $rules = GrandPrixRules::get(GrandPrixRules::XC);
        self::assertSame(GrandPrixRules::PA_2026_POINTS, $rules['points']);
        self::assertSame(['OPEN' => 16, '40' => 40, '50' => 50, '60' => 60, '70' => 70, '80' => 80], $rules['divisions']);
        self::assertTrue($rules['carry_over']);
        self::assertTrue($rules['age_plus']);
        self::assertSame(['method' => 'xc', 'season' => 'best_plus_championship'], $rules['team']);
        foreach ([['M', 'OPEN', 7], ['M', '50', 6], ['M', '60', 5]] as [$sex, $division, $a_team]) {
            $size = XCTeamScoring::division_rules($sex, $division);
            self::assertSame($a_team, $size['a_team']);
        }
    }

    public function test_a_score_tie_goes_to_the_better_last_scorer(): void {
        $teams = [1 => 'A', 2 => 'B', 3 => 'A', 4 => 'B', 5 => 'C', 6 => 'B', 7 => 'C', 8 => 'A', 9 => 'C'];

        $scored = XCTeamScoring::score(self::race($teams), XCTeamScoring::division_rules('M', '60'));

        // A and B both score 12; B's last scorer is sixth, A's eighth.
        self::assertSame(['B', 'A', 'C'], array_column($scored, 'team'));
        self::assertSame([12, 12], array_slice(array_column($scored, 'score'), 0, 2));
    }

    public function test_the_older_divisions_score_three(): void {
        foreach ([['F', '50'], ['F', '60'], ['F', '70'], ['F', '80'], ['M', '70'], ['M', '80']] as [$sex, $division]) {
            self::assertSame(3, XCTeamScoring::division_rules($sex, $division)['scorers'], $sex . $division);
        }
    }
}
