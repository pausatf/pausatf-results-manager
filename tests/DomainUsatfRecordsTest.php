<?php
/**
 * Pins docs/domain-checks/usatf-records.md.
 */

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Rules\USATFCompetitionRules;
use PAUSATF\Results\Rules\USATFRecordCategories;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/rules/class-usatf-record-categories.php';

class DomainUsatfRecordsTest extends TestCase {
    public function test_wind_limit_is_inclusive_and_covers_rule_262_4_events(): void {
        self::assertSame(2.0, USATFCompetitionRules::get_wind_rules('100m', 2026)['max_legal']);
        // Rule 163.10 measurement periods, in seconds.
        $periods = ['100m' => 10, '80m Hurdles' => 10, '100m Hurdles' => 13, '110m Hurdles' => 13,
            '200m' => 10, '200m Hurdles' => 10, 'Long Jump' => 5, 'Triple Jump' => 5];
        foreach ($periods as $event => $seconds) {
            self::assertSame($seconds, USATFCompetitionRules::get_wind_rules($event, 2026)['measurement_period'], $event);
        }
        foreach (['60m', '100m', '200m', '100m Hurdles', '110m Hurdles', '200m Hurdles', 'Long Jump', 'Triple Jump'] as $event) {
            self::assertTrue(USATFRecordCategories::requires_wind_reading($event), $event);
        }
        foreach (['400m', '400m Hurdles', 'Shot Put'] as $event) {
            self::assertFalse(USATFRecordCategories::requires_wind_reading($event), $event);
        }
        self::assertFalse(USATFRecordCategories::requires_wind_reading('200m', 'indoor'));
    }

    public function test_hand_times_have_no_conversion(): void {
        self::assertFalse(method_exists(USATFCompetitionRules::class, 'hand_to_fat'));
    }

    public function test_a_road_course_must_not_be_short(): void {
        $course = USATFCompetitionRules::get_road_certification_rules(2026)['course_measurement'];
        self::assertSame(0.001, $course['added_length']);
        self::assertFalse($course['may_be_short']);
    }

    public function test_road_times_round_up_and_record_claims_use_gun_time(): void {
        $road = (new \ReflectionClassConstant(USATFCompetitionRules::class, 'TIMING_RULES'))->getValue()['road_racing'];
        self::assertSame(1, $road['precision']);
        self::assertSame(['gun', 'net', 'combination'], $road['placement_basis']);
        self::assertSame('gun_time_except_masters', $road['records']);
    }

    public function test_national_categories_and_road_distances(): void {
        self::assertSame(
            ['american', 'american_u20', 'american_masters', 'all_comers', 'masters_all_comers', 'american_youth'],
            array_keys(USATFRecordCategories::NATIONAL_CATEGORIES)
        );
        $events = USATFRecordCategories::ROAD_EVENTS;
        foreach (['5K', '8K', '10K', '12K', '15K', '20K', '25K', '30K', '50K', '100K', '200K', 'Road Mile', '4 Miles',
            '10 Miles', '50 Miles', '100 Miles', 'Half Marathon', 'Marathon', '12 Hours', '24 Hours', '48 Hours', '144 Hours', '1000 Miles'] as $event) {
            self::assertArrayHasKey($event, $events);
        }
    }

    public function test_road_record_course_limits(): void {
        self::assertSame(1.0, USATFCompetitionRules::ROAD_RECORD_MAX_DROP_PER_KM);
        self::assertTrue(USATFCompetitionRules::road_course_meets_record_limits(10000, 5000, 10.0));
        self::assertFalse(USATFCompetitionRules::road_course_meets_record_limits(10000, 5001, 0.0));
    }

    public function test_gun_time_is_the_fallback(): void {
        self::assertSame('gun', (new \ReflectionClassConstant(USATFCompetitionRules::class, 'TIMING_RULES'))->getValue()['road_racing']['default_basis']);
    }

    public function test_a_wind_over_the_limit_is_not_a_record(): void {
        require_once __DIR__ . '/../includes/class-records-database.php';
        $records = (new \ReflectionClass(\PAUSATF\Results\RecordsDatabase::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(\PAUSATF\Results\RecordsDatabase::class, 'rules'))
            ->setValue($records, new \PAUSATF\Results\Rules\USATFRulesEngine());

        $check = $records->check_record('100m', 11.0, 'M', 25, 'outdoor', 2.1);

        self::assertFalse($check['is_record']);
        self::assertSame('Wind-assisted (> 2.0 m/s)', $check['reason']);
    }

    public function test_an_event_stating_no_basis_places_by_gun_time(): void {
        require_once __DIR__ . '/../includes/class-placement-time.php';

        self::assertSame(\PAUSATF\Results\PlacementTime::GUN, \PAUSATF\Results\PlacementTime::basis(0));
    }
}
