<?php
/**
 * Pins docs/domain-checks/usatf-championships.md.
 */

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Rules\USATFChampionshipRules;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/rules/class-usatf-championship-rules.php';

class DomainUsatfChampionshipsTest extends TestCase {
    public function test_cross_country_distances(): void {
        $distances = USATFChampionshipRules::get_rules('xc_nationals', 2026)['distances'];
        self::assertSame(10000, $distances['open_men']);
        self::assertSame(10000, $distances['open_women']);
        self::assertSame(8000, $distances['junior_men']);
        self::assertSame(6000, $distances['junior_women']);
    }

    public function test_cross_country_declared_and_scoring_runners(): void {
        $divisions = USATFChampionshipRules::get_team_scoring_rules('cross_country', 2026)['divisions'];
        self::assertSame(['declare' => 8, 'score' => 5], $divisions['open']);
        self::assertSame(['declare' => 6, 'score' => 4], $divisions['u20']);
        self::assertSame(['declare' => 9, 'score' => 5], $divisions['masters_men_40']);
        self::assertSame(['declare' => 9, 'score' => 5], $divisions['masters_men_50']);
        self::assertSame(['declare' => 5, 'score' => 3], $divisions['masters_men_60']);
        self::assertSame(['declare' => 5, 'score' => 3], $divisions['masters_women']);
        self::assertSame(10, USATFChampionshipRules::calculate_xc_team_score([1, 2, 3, 4], 'u20'));
        self::assertNull(USATFChampionshipRules::calculate_xc_team_score([1, 2, 3, 4]));
    }

    public function test_the_track_team_points_of_rule_7_3(): void {
        self::assertSame([5, 3, 2, 1], USATFChampionshipRules::get_team_scoring_rules('track', 2026)['scoring_places']);
    }

    public function test_masters_championships_may_be_held_from_25(): void {
        $athlete = ['age' => 25, 'gender' => 'M', 'usatf_member' => true];
        $issues = USATFChampionshipRules::check_eligibility('masters_outdoor', $athlete, 2026)['issues'];
        self::assertNotContains('Must be 25 or older for masters championships', $issues);
        $issues = USATFChampionshipRules::check_eligibility('masters_outdoor', ['age' => 24] + $athlete, 2026)['issues'];
        self::assertContains('Must be 25 or older for masters championships', $issues);
    }

    public function test_road_team_scorers_and_unverified_masters_distances(): void {
        $teams = USATFChampionshipRules::get_team_scoring_rules('road', 2026);
        self::assertSame([5, 3, 3, 3], [$teams['open_men'], $teams['open_men_30k_marathon_hour'], $teams['open_women'], $teams['masters']]);
        $distances = USATFChampionshipRules::get_rules('xc_nationals', 2026)['distances'];
        self::assertSame([8000, 6000], [$distances['masters_men'], $distances['masters_women']]);
    }

    public function test_club_cross_country_uses_the_club_event_page_distances(): void {
        $club = USATFChampionshipRules::get_rules('club_xc', 2026);
        self::assertSame(
            [
                'open_men' => 10000, 'open_women' => 6000, 'masters_men' => 10000, 'masters_men_60' => 8000,
                'masters_women' => 6000, 'junior_men' => 8000, 'junior_women' => 6000,
            ],
            $club['distances']
        );
        // Scoring is shared with the national championships.
        self::assertSame(
            USATFChampionshipRules::get_rules('xc_nationals', 2026)['team_scoring'],
            $club['team_scoring']
        );
    }

    public function test_cross_country_tie_break_and_masters_program_age(): void {
        self::assertSame('last_scorer_place', USATFChampionshipRules::get_team_scoring_rules('cross_country', 2026)['tiebreaker']);
        self::assertSame(35, (new \ReflectionClassConstant(USATFChampionshipRules::class, 'MASTERS_RULES'))->getValue()['age_minimum']);
    }
}
