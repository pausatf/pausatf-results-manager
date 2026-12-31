<?php
/**
 * Pins docs/domain-checks/grand-prix-road.md.
 */

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\GrandPrix;
use PAUSATF\Results\GrandPrixRules;
use PAUSATF\Results\GrandPrixStandings;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Two road series of one season, each with its own events, and recorded standings writes. */
final class SiblingSeriesWpdb {
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public string $last_error = '';
    /** @var array<int, array<string, mixed>> */
    public array $series = [];
    /** @var array<int, list<array<string, mixed>>> */
    public array $events = [];
    /** @var list<array<string, mixed>> */
    public array $results = [];
    /** @var list<array<string, mixed>> */
    public array $inserted = [];

    public function prepare(string $sql, ...$args): string {
        return vsprintf(str_replace('%s', "'%s'", preg_replace('/%(?![sd])/', '%%', $sql)), $args);
    }
    public function get_row(string $sql, $output = null): ?array {
        return preg_match('/id = (\d+)/', $sql, $m) === 1 ? ($this->series[(int) $m[1]] ?? null) : null;
    }
    public function get_col(string $sql): array {
        return array_keys($this->series);
    }
    public function get_results(string $sql, $output = null): array {
        if (preg_match('/gpe\.series_id = (\d+)/', $sql, $m) === 1) {
            return $this->events[(int) $m[1]] ?? [];
        }
        preg_match('/r\.event_id IN \(([\d,]+)\)/', $sql, $m);
        $ids = array_map('intval', explode(',', $m[1] ?? ''));
        return array_values(array_filter($this->results, static fn(array $r): bool => in_array($r['event_id'], $ids, true)));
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
}

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class DomainGrandPrixRoadTest extends TestCase {
    protected function setUp(): void {
        require_once __DIR__ . '/fixtures/grand-prix-shortcode.php';
        require_once __DIR__ . '/../includes/class-event-date.php';
        require_once __DIR__ . '/../includes/class-grand-prix.php';
    }

    /** @return array<string, mixed> */
    private static function runner(int $event, string $name, int $place): array {
        return ['event_id' => $event, 'athlete_name' => $name, 'athlete_id' => null, 'sex' => 'M', 'athlete_age' => 25,
            'place' => $place, 'time_seconds' => 1000 + $place, 'club' => 'Club ' . substr($name, 0, 1), 'division' => ''];
    }

    /** @return list<array<string, mixed>> Five finishers of each club. */
    private static function race(int $event): array {
        $rows = [];
        for ($i = 1; $i <= 5; $i++) {
            $rows[] = self::runner($event, "A{$i}", $i);
            $rows[] = self::runner($event, "B{$i}", $i + 5);
        }
        return $rows;
    }

    /** @return array<string, mixed> */
    private static function event(int $id, array $extra = []): array {
        return $extra + ['event_id' => $id, 'multiplier' => 1.0, 'distance_m' => 10000, 'event_date' => sprintf('2026-%02d-01', $id)];
    }

    public function test_road_values(): void {
        $rules = GrandPrixRules::get(GrandPrixRules::ROAD);
        self::assertSame(['method' => 'time', 'season' => 'all_but_one'], $rules['team']);
        // LDR 12.1: ten for first down to one for tenth and beyond.
        self::assertSame([10.0, 9.0, 8.0, 7.0, 6.0, 5.0, 4.0, 3.0, 2.0, 1.0],
            array_map(GrandPrixRules::road_team_points(...), range(1, 10)));
        self::assertSame(['scorers' => 5, 'short_min' => 4], GrandPrixRules::road_team_size('F', 'OPEN', 10000));
        self::assertSame(['scorers' => 4, 'short_min' => 3], GrandPrixRules::road_team_size('M', '50', 10000));
        self::assertSame(['scorers' => 3, 'short_min' => null], GrandPrixRules::road_team_size('M', 'OPEN', 30000));
        self::assertSame('short', GrandPrixRules::road_series_part(10000));
        self::assertSame('long', GrandPrixRules::road_series_part(12000));
    }

    public function test_team_standings_combine_both_road_series_and_individuals_stay_split(): void {
        global $wpdb;
        $wpdb = new SiblingSeriesWpdb();
        foreach ([1 => 'short', 2 => 'long'] as $id => $part) {
            $wpdb->series[$id] = ['id' => $id, 'ruleset' => GrandPrixRules::ROAD, 'series_part' => $part, 'season_year' => 2026,
                'place_points' => '[]', 'bonus_points' => '{}', 'divisions' => '[]', 'scheduled_races' => null];
        }
        $wpdb->events = [1 => [self::event(1), self::event(2)], 2 => [self::event(3, ['distance_m' => 21097])]];
        $wpdb->results = array_merge(self::race(1), self::race(2), self::race(3));

        (new GrandPrix())->calculate_standings(1);

        $team = $individual = [];
        foreach ($wpdb->inserted as $row) {
            if ($row['entry_type'] === 'team') {
                $team[$row['series_id']][$row['athlete_name']] = [$row['total_points'], $row['races_completed']];
            } elseif ($row['athlete_name'] === 'A1' && $row['standing_type'] === 'division') {
                $individual[$row['series_id']] = $row['races_completed'];
            }
        }
        // Both series store the same table: three races, the lowest dropped.
        self::assertSame([20.0, 3], $team[1]['Club A']);
        self::assertSame($team[1], $team[2]);
        self::assertSame([1 => 2, 2 => 1], $individual);
    }

    public function test_a_scheduled_race_count_replaces_the_linked_count(): void {
        $results = self::race(1);
        $rules = GrandPrixRules::get(GrandPrixRules::ROAD);
        $events = [self::event(1), self::event(2)];
        $results = array_merge($results, self::race(2));
        $total = static function (array $rows): float {
            foreach ($rows as $row) {
                if ($row['entry_type'] === 'team' && $row['name'] === 'Club A') {
                    return $row['total_points'];
                }
            }
            return -1.0;
        };

        self::assertSame(10.0, $total(GrandPrixStandings::compute($rules, $events, $results, 2026)));
        self::assertSame(20.0, $total(GrandPrixStandings::compute($rules, $events, $results, 2026, 12)));
        // A count below the linked races must not drop more of them.
        $events[] = self::event(3);
        self::assertSame(20.0, $total(GrandPrixStandings::compute($rules, $events, array_merge($results, self::race(3)), 2026, 2)));
    }

    public function test_a_team_only_event_scores_teams_and_no_individuals(): void {
        $rows = GrandPrixStandings::compute(GrandPrixRules::get(GrandPrixRules::ROAD), [self::event(1, ['team_only' => 1])], self::race(1), 2026);

        self::assertSame(['team'], array_values(array_unique(array_column($rows, 'entry_type'))));
    }

    public function test_a_new_series_needs_a_rule_set(): void {
        global $wpdb;
        $wpdb = new SiblingSeriesWpdb();

        self::assertFalse((new GrandPrix())->create_series(['name' => 'Road']));
        self::assertSame([], $wpdb->inserted);
    }

    public function test_individual_points_divisions_and_selection(): void {
        $rules = GrandPrixRules::get(GrandPrixRules::ROAD);
        // LDR 11.1, places 1 to 100.
        self::assertSame([
            150, 135, 125, 120, 116, 113, 110, 108, 106, 104,
            102, 100, 98, 96, 94, 92, 90, 88, 86, 84,
            82, 80, 78, 77, 76, 75, 74, 73, 72, 71,
            70, 69, 68, 67, 66, 65, 64, 63, 62, 61,
            60, 59, 58, 57, 56, 55, 54, 53, 52, 51,
            50, 49, 48, 47, 46, 45, 44, 43, 42, 41,
            40, 39, 38, 37, 36, 35, 34, 33, 32, 31,
            30, 29, 28, 27, 26, 25, 24, 23, 22, 21,
            20, 19, 18, 17, 16, 15, 14, 13, 12, 11,
            10, 9, 8, 7, 6, 5, 4, 3, 2, 1,
        ], $rules['points']);
        self::assertSame(['OPEN' => 16, '40' => 40, '50' => 50, '60' => 60, '70' => 70, '80' => 80], $rules['divisions']);
        self::assertSame(16, GrandPrixRules::MIN_AGE);
        self::assertTrue($rules['carry_over']);
        self::assertTrue($rules['age_plus']);
        self::assertSame(['type' => 'all'], $rules['selection']);
        self::assertSame(['scorers' => 5, 'short_min' => 4], GrandPrixRules::road_team_size('M', '40', 25000));
        self::assertSame(['scorers' => 3, 'short_min' => null], GrandPrixRules::road_team_size('F', '40', 10000));
    }

    public function test_a_b_team_takes_a_place_and_scores_nothing(): void {
        $results = self::race(1);
        for ($i = 6; $i <= 10; $i++) {
            $results[] = self::runner(1, "A{$i}", $i);
        }
        foreach ($results as &$row) {
            // Club B finishes behind both of club A's squads.
            if ($row['club'] === 'Club B') {
                $row['time_seconds'] += 100;
            }
        }
        unset($row);

        $teams = [];
        foreach (GrandPrixStandings::compute(GrandPrixRules::get(GrandPrixRules::ROAD), [self::event(1)], $results, 2026) as $row) {
            if ($row['entry_type'] === 'team') {
                $teams[$row['name']] = $row['total_points'];
            }
        }

        self::assertSame(['Club A' => 10.0, 'Club B' => 8.0], $teams);
    }

    public function test_a_b_team_one_runner_short_as_published(): void {
        // 2026 8K, 50+ men: published times of each club's scorers, B team included.
        $clubs = ['A' => ['28:34', '28:47', '28:58', '29:05', '31:36', '32:13', '45:45'], 'B' => ['27:21', '28:40', '31:21', '31:30'],
            'C' => ['30:52', '35:14', '36:53', '38:22'], 'D' => ['32:56', '35:13', '35:59', '46:23'], 'E' => ['30:57', '32:28', '35:53'],
            // Not published: a slower club, so the B team's place shows in its points.
            'F' => ['50:00', '50:00', '50:00']];
        $results = [];
        foreach ($clubs as $club => $times) {
            foreach ($times as $i => $time) {
                [$minutes, $seconds] = array_map('intval', explode(':', $time));
                $results[] = ['athlete_age' => 55, 'time_seconds' => 60 * $minutes + $seconds, 'club' => "Club {$club}"]
                    + self::runner(1, "{$club}{$i}", count($results) + 1);
            }
        }

        $teams = [];
        foreach (GrandPrixStandings::compute(GrandPrixRules::get(GrandPrixRules::ROAD), [self::event(1, ['distance_m' => 8000])], $results, 2026) as $row) {
            if ($row['entry_type'] === 'team') {
                $teams[$row['name']] = $row['total_points'];
            }
        }

        // The three-runner B team is sixth, after three-runner Club E, and scores nothing.
        self::assertSame(['Club A' => 10.0, 'Club B' => 9.0, 'Club C' => 8.0, 'Club D' => 7.0, 'Club E' => 6.0, 'Club F' => 4.0], $teams);
        // Every published 2026 men's 60+ road team has three scorers.
        self::assertSame(['scorers' => 3, 'short_min' => null], GrandPrixRules::road_team_size('M', '60', 21097));
    }

    public function test_a_relay_linked_to_both_series_is_one_race(): void {
        global $wpdb;
        $wpdb = new SiblingSeriesWpdb();
        foreach ([1 => 'short', 2 => 'long'] as $id => $part) {
            $wpdb->series[$id] = ['id' => $id, 'ruleset' => GrandPrixRules::ROAD, 'series_part' => $part, 'season_year' => 2026,
                'place_points' => '[]', 'bonus_points' => '{}', 'divisions' => '[]', 'scheduled_races' => 2];
        }
        $relay = self::event(3, ['team_only' => 1]);
        $wpdb->events = [1 => [self::event(1), $relay], 2 => [self::event(2), $relay]];
        $wpdb->results = array_merge(self::race(1), self::race(2), self::race(3));

        (new GrandPrix())->calculate_standings(1);

        foreach ($wpdb->inserted as $row) {
            if ($row['entry_type'] === 'team' && $row['athlete_name'] === 'Club A') {
                // Three races of three scheduled: the lowest is dropped.
                self::assertSame(20.0, $row['total_points']);
                return;
            }
        }
        self::fail('No team row.');
    }
}
