<?php
/**
 * USATF Championship Rules
 *
 * Rules specific to various championship types
 *
 * @package PAUSATF\Results\Rules
 */

namespace PAUSATF\Results\Rules;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-usatf-competition-rules.php';

/**
 * Championship-specific rules
 */
class USATFChampionshipRules {
    /**
     * Championship types
     */
    public const CHAMPIONSHIP_TYPES = [
        'outdoor_nationals' => 'USATF Outdoor Championships',
        'indoor_nationals' => 'USATF Indoor Championships',
        'masters_outdoor' => 'USATF Masters Outdoor Championships',
        'masters_indoor' => 'USATF Masters Indoor Championships',
        'junior_olympics' => 'USATF Junior Olympics',
        'youth_outdoor' => 'USATF Youth Outdoor Championships',
        'xc_nationals' => 'USATF Cross Country Championships',
        'club_xc' => 'USATF Club Cross Country Championships',
        'road_championships' => 'USATF Road Running Championships',
        'marathon_championships' => 'USATF Marathon Championships',
        'association' => 'Association Championships',
    ];

    /**
     * Rule 7.3 team points for places 1-4.
     */
    private const TRACK_TEAM_POINTS = [5, 3, 2, 1];

    /**
     * Association Championship rules (PA-USATF)
     */
    private const ASSOCIATION_RULES = [
        'membership_required' => true,
        'residence_requirement' => [
            'primary' => 'Must reside in association territory',
            'exception' => 'May compete for association where USATF club is registered',
        ],
        // Rule 141.1: age on the day of competition; youth by year of birth (300.1(b)).
        'age_determination' => 'competition_day',
        'youth_age_determination' => 'year_of_birth',
        'awards' => [
            'individual' => [1, 2, 3], // Places awarded
            'age_group' => [1, 2, 3],
            'team' => [1, 2, 3],
        ],
    ];

    /**
     * Cross Country Championship rules. Open and U20 distances: Rules 15.5-15.6 (p. 25).
     * Masters distances are from USATF event pages, not the rule book (see
     * docs/domain-checks/usatf-championships.md). Club cross country has its own distances.
     */
    private const XC_RULES = [
        'course' => [
            'terrain' => 'natural_grass_preferred',
            'loops' => 'allowed',
            'obstacles' => 'natural_only',
        ],
        'distances' => [
            'open_men' => 10000, // meters
            'open_women' => 10000,
            'masters_men' => 8000,
            'masters_women' => 6000,
            'junior_men' => 8000,
            'junior_women' => 6000,
        ],
        'team_scoring' => [
            'scorers' => 5, // Open, Rule 15.6
            'max_team_size' => 8,
            'low_score_wins' => true,
            'tiebreaker' => 'last_scorer_place', // Rule 7.9(b): last scoring member nearer first
            // Declared and scoring runners: Rules 15.6 and 341.1 (p. 200).
            'divisions' => [
                'open' => ['declare' => 8, 'score' => 5],
                'u20' => ['declare' => 6, 'score' => 4],
                'masters_men_40' => ['declare' => 9, 'score' => 5],
                'masters_men_50' => ['declare' => 9, 'score' => 5],
                'masters_men_60' => ['declare' => 5, 'score' => 3],
                'masters_women' => ['declare' => 5, 'score' => 3],
            ],
        ],
    ];

    /**
     * Club cross country distances, from the USATF club championship event pages for
     * 2025-26 and 2026-27 (not the rule book). Masters men run 10 km from age 40 and 8 km
     * from age 60; the 2026-27 page adds U20 races. The scoring rules are the shared ones.
     */
    private const CLUB_XC_DISTANCES = [
        'open_men' => 10000, // meters
        'open_women' => 6000,
        'masters_men' => 10000,
        'masters_men_60' => 8000,
        'masters_women' => 6000,
        'junior_men' => 8000,
        'junior_women' => 6000,
    ];

    /**
     * Road running championship rules
     */
    private const ROAD_RULES = [
        'championship_distances' => [
            '5K', '10K', '15K', '10 Miles', '20K',
            'Half Marathon', '25K', '30K', 'Marathon',
        ],
        'course_requirements' => [
            'certified' => true,
            'record_eligible' => [
                // Rule 265.4: point-to-point courses qualify within these limits.
                'loop_course' => true,
                'point_to_point' => true,
                'max_drop' => USATFCompetitionRules::ROAD_RECORD_MAX_DROP_PER_KM, // meter per km
                'max_separation' => USATFCompetitionRules::ROAD_RECORD_MAX_SEPARATION_PERCENT, // percent of distance
            ],
        ],
        // Rules 16 and 20 (p. 26-27): most open championships score five men, three at 30 km,
        // the marathon and one hour, and three women. Masters road teams score three of five
        // (Rule 341.1).
        'team_scoring' => [
            'open_men' => 5,
            'open_men_30k_marathon_hour' => 3,
            'open_women' => 3,
            'masters' => 3,
            'grand_masters' => 3,
        ],
    ];

    /**
     * Track & Field Championship rules
     */
    private const TRACK_RULES = [
        'qualifying' => [
            'methods' => ['time_standard', 'ranking', 'descending_order'],
            'declaration_deadline' => 'day_before',
        ],
        'rounds' => [
            'sprints' => ['heats', 'semifinals', 'final'],
            'distance' => ['heats', 'final'],
            'field' => ['qualifying', 'final'],
        ],
        'finals' => [
            'track_finalists' => 8,
            'field_qualifying_standard' => 12, // Advance to final
            'field_finalists' => 8, // After 3 rounds
            'field_final_attempts' => 3, // After qualifying cut
        ],
    ];

    /**
     * Masters-specific rules
     */
    private const MASTERS_RULES = [
        // Rule 330.2 (p. 190): the program is for 35 and over, and championships may also be
        // held for ages 25 to 34.
        'age_minimum' => 35,
        'championship_age_minimum' => 25,
        'age_groups' => '5_year',
        'implements' => 'age_graded', // Lighter implements for older ages
        'hurdle_heights' => 'age_graded',
        'combined_events' => [
            'throws_pentathlon' => true,
            'weight_pentathlon' => true,
        ],
    ];

    /**
     * Get rules for championship type
     */
    public static function get_rules(string $championship_type, int $year): array {
        $rules = [
            'type' => $championship_type,
            'name' => self::CHAMPIONSHIP_TYPES[$championship_type] ?? $championship_type,
            'year' => $year,
        ];

        switch ($championship_type) {
            case 'association':
                $rules = array_merge($rules, self::ASSOCIATION_RULES);
                break;

            case 'xc_nationals':
                $rules = array_merge($rules, self::XC_RULES);
                break;

            case 'club_xc':
                $rules = array_merge($rules, self::XC_RULES, ['distances' => self::CLUB_XC_DISTANCES]);
                break;

            case 'road_championships':
            case 'marathon_championships':
                $rules = array_merge($rules, self::ROAD_RULES);
                break;

            case 'outdoor_nationals':
            case 'indoor_nationals':
                $rules = array_merge($rules, self::TRACK_RULES);
                break;

            case 'masters_outdoor':
            case 'masters_indoor':
                $rules = array_merge($rules, self::MASTERS_RULES, self::TRACK_RULES);
                break;
        }

        return $rules;
    }

    /**
     * Get team scoring rules for event type
     */
    public static function get_team_scoring_rules(string $event_type, int $year): array {
        switch ($event_type) {
            case 'cross_country':
                return self::XC_RULES['team_scoring'];

            case 'road':
                return self::ROAD_RULES['team_scoring'];

            case 'track':
                // Rule 7.3 default; a meet's entry information may set another table (Rule 7.1).
                return [
                    'scoring_places' => self::TRACK_TEAM_POINTS,
                    'relay_scoring' => self::TRACK_TEAM_POINTS,
                ];

            default:
                return [];
        }
    }

    /**
     * Get XC team score
     *
     * @param array $places Array of finishing places for team members
     * @param string $division A key of the team scoring divisions.
     * @return int|null Team score (null if incomplete team or unknown division)
     */
    public static function calculate_xc_team_score(array $places, string $division = 'open'): ?int {
        $scorers = self::XC_RULES['team_scoring']['divisions'][$division]['score'] ?? null;

        if ($scorers === null || count($places) < $scorers) {
            return null; // Incomplete team
        }

        // Sort places ascending
        sort($places);

        // Sum first N scorers
        $score = 0;
        for ($i = 0; $i < $scorers; $i++) {
            $score += $places[$i];
        }

        return $score;
    }

    /**
     * Get track/field team score
     *
     * @param list<int> $points_by_place Points for places 1..n; defaults to Rule 7.3.
     */
    public static function calculate_tf_team_score(array $results, array $points_by_place = self::TRACK_TEAM_POINTS): int {
        $scoring = [];
        foreach (array_values($points_by_place) as $index => $points) {
            $scoring[$index + 1] = (int) $points;
        }
        $score = 0;

        foreach ($results as $result) {
            $place = $result['place'] ?? 0;
            if (isset($scoring[$place])) {
                $score += $scoring[$place];
            }
        }

        return $score;
    }

    /**
     * Get championship event schedule template
     */
    public static function get_schedule_template(string $championship_type): array {
        switch ($championship_type) {
            case 'association':
                return [
                    'day_1' => [
                        'track' => ['100m heats', '400m heats', '1500m', '5000m'],
                        'field' => ['Long Jump', 'Shot Put', 'High Jump'],
                    ],
                    'day_2' => [
                        'track' => ['100m final', '400m final', '200m', '800m', '3000m SC'],
                        'field' => ['Triple Jump', 'Discus', 'Pole Vault'],
                    ],
                ];

            case 'xc_nationals':
                return [
                    'saturday' => [
                        '09:00' => 'Junior Women 6K',
                        '09:45' => 'Junior Men 8K',
                        '10:45' => 'Masters Women 6K',
                        '11:30' => 'Masters Men 8K',
                        '13:00' => 'Open Women 10K',
                        '14:00' => 'Open Men 10K',
                    ],
                ];

            default:
                return [];
        }
    }

    /**
     * Check eligibility for championship
     */
    public static function check_eligibility(
        string $championship_type,
        array $athlete,
        int $year
    ): array {
        $issues = [];

        // Check membership
        if (!($athlete['usatf_member'] ?? false)) {
            $issues[] = 'USATF membership required';
        }

        // Check residence for association championships
        if ($championship_type === 'association') {
            if (empty($athlete['association'])) {
                $issues[] = 'Must be registered with an association';
            }
        }

        // Check age for masters
        if (in_array($championship_type, ['masters_outdoor', 'masters_indoor'])) {
            $age = $athlete['age'] ?? 0;
            if ($age < self::MASTERS_RULES['championship_age_minimum']) {
                $issues[] = 'Must be 25 or older for masters championships';
            }
        }

        return [
            'eligible' => empty($issues),
            'issues' => $issues,
        ];
    }
}
