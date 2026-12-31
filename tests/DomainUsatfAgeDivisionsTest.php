<?php
/**
 * Pins docs/domain-checks/usatf-age-divisions.md.
 */

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Rules\USATFAgeDivisions;
use PAUSATF\Results\Rules\USATFRecordCategories;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/rules/class-usatf-age-divisions.php';
require_once __DIR__ . '/../includes/rules/class-usatf-record-categories.php';

class DomainUsatfAgeDivisionsTest extends TestCase {
    public function test_youth_bands_are_the_numeric_bands_of_rule_300_1(): void {
        $bands = [];
        foreach ([8, 9, 11, 13, 15, 17, 18] as $age) {
            $division = USATFAgeDivisions::get_youth_division_for_birth_year(2026 - $age, 2026, 'F');
            $bands[] = [$division['min_age'], $division['max_age']];
        }
        self::assertSame([[0, 8], [9, 10], [11, 12], [13, 14], [15, 16], [17, 18], [17, 18]], $bands);
    }

    public function test_youth_championships_require_age_seven_on_december_31(): void {
        self::assertTrue(USATFAgeDivisions::meets_youth_championship_age(2019, 2026));
        self::assertFalse(USATFAgeDivisions::meets_youth_championship_age(2020, 2026));
    }

    public function test_an_athlete_still_18_at_the_junior_olympics_stays_in_17_18(): void {
        $final_day = new \DateTimeImmutable('2026-07-26');
        $turns_19_later = new \DateTimeImmutable('2007-09-01');
        self::assertSame(18, USATFAgeDivisions::get_youth_division_for_birth_date($turns_19_later, $final_day, 'M')['max_age']);
        self::assertNull(USATFAgeDivisions::get_youth_division_for_birth_date($turns_19_later, $final_day, 'M', 'cross_country'));
        $already_19 = new \DateTimeImmutable('2007-07-01');
        self::assertNull(USATFAgeDivisions::get_youth_division_for_birth_date($already_19, $final_day, 'M'));
    }

    public function test_masters_competition_hurdle_heights_for_men_25_to_49(): void {
        foreach ([25, 39, 49] as $age) {
            self::assertSame(0.991, USATFRecordCategories::get_hurdle_specs('110m Hurdles', $age, 'M', true)['height']);
            self::assertSame(0.991, USATFRecordCategories::get_hurdle_specs('60m Hurdles', $age, 'M', true)['height']);
            self::assertSame(0.914, USATFRecordCategories::get_hurdle_specs('400m Hurdles', $age, 'M', true)['height']);
        }
    }

    public function test_minimum_ages_and_masters_start(): void {
        $rules = USATFAgeDivisions::AGE_RULES;
        self::assertSame([14, 35], [$rules['track_field']['open_min'], $rules['track_field']['masters_min']]);
        self::assertSame([14, 35], [$rules['race_walk']['open_min'], $rules['race_walk']['masters_min']]);
        self::assertSame([16, 40], [$rules['road']['open_min'], $rules['road']['masters_min']]);
        self::assertSame([16, 40], [$rules['cross_country']['open_min'], $rules['cross_country']['masters_min']]);
        self::assertSame('first_day_of_meet', $rules['track_field']['masters_age_on']);
        self::assertSame('competition_day', $rules['road']['masters_age_on']);
    }

    public function test_u20_and_long_event_minimum_ages(): void {
        $day = new \DateTimeImmutable('2026-06-01');
        self::assertTrue(USATFAgeDivisions::is_u20(new \DateTimeImmutable('2012-06-01'), $day));
        self::assertFalse(USATFAgeDivisions::is_u20(new \DateTimeImmutable('2006-12-31'), $day));
        self::assertNull(USATFAgeDivisions::minimum_age_for_event(21097.5));
        self::assertSame(16, USATFAgeDivisions::minimum_age_for_event(42195.0));
        self::assertSame(18, USATFAgeDivisions::minimum_age_for_event(50000.0));
        self::assertSame(16, USATFAgeDivisions::minimum_age_for_event(null, 3601.0));
        self::assertSame(18, USATFAgeDivisions::minimum_age_for_event(null, 7201.0));
    }

    public function test_masters_meet_groups_are_five_years_from_25(): void {
        self::assertSame('M25', USATFAgeDivisions::get_division_by_code('M25', 2026)['code']);
        self::assertSame(29, USATFAgeDivisions::get_masters_meet_division(29, 'M')['max_age']);
        self::assertSame(100, USATFAgeDivisions::get_masters_meet_division(104, 'F')['min_age']);
    }

    public function test_youth_band_names_are_the_former_usatf_names(): void {
        $names = [];
        foreach ([8, 10, 12, 14, 16, 18] as $age) {
            $names[] = USATFAgeDivisions::get_youth_division_for_birth_year(2026 - $age, 2026, 'M')['name'];
        }
        self::assertSame(['Sub-Bantam', 'Bantam', 'Midget', 'Youth', 'Intermediate', 'Young'], $names);
    }
}
