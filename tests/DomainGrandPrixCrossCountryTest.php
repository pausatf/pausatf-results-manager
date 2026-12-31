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
}
