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

    public function test_a_short_b_team_is_not_counted(): void {
        $teams = array_fill(1, 11, 'A') + array_fill_keys(range(12, 16), 'C');

        $scored = XCTeamScoring::score(self::race($teams), XCTeamScoring::division_rules('M', 'OPEN'));

        self::assertSame([false, false], array_column($scored, 'b_team'));
    }

    public function test_individual_points_divisions_and_team_size_limits(): void {
        $rules = GrandPrixRules::get(GrandPrixRules::XC);
        self::assertSame(GrandPrixRules::PA_2026_POINTS, $rules['points']);
        self::assertSame(['OPEN' => 16, '40' => 40, '50' => 50, '60' => 60, '70' => 70, '80' => 80], $rules['divisions']);
        self::assertTrue($rules['carry_over']);
        self::assertTrue($rules['age_plus']);
        self::assertSame(['method' => 'xc', 'season' => 'best_plus_championship'], $rules['team']);
        foreach ([['M', 'OPEN', 7, 12], ['M', '50', 6, 11], ['M', '60', 5, 10]] as [$sex, $division, $a_team, $b_last]) {
            $size = XCTeamScoring::division_rules($sex, $division);
            self::assertSame([$a_team, $b_last], [$size['a_team'], $size['b_team_last']]);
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
