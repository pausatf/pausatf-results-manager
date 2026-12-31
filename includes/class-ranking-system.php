<?php
/**
 * Ranking System
 *
 * Generates seasonal and all-time rankings by event type
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

use PAUSATF\Results\Rules\USATFRulesEngine;
use PAUSATF\Results\Rules\USATFAgeDivisions;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-grand-prix-scoring.php';
require_once __DIR__ . '/class-public-results.php';
require_once __DIR__ . '/class-athlete-identity.php';

/**
 * Ranking system for athletes
 */
class RankingSystem {
    private const SCHEMA = 1;
    private const SCHEMA_OPTION = 'pausatf_results_rankings_schema';

    /**
     * Results table
     */
    private string $results_table;

    /**
     * Rankings table
     */
    private string $rankings_table;

    /**
     * Rules engine
     */
    private USATFRulesEngine $rules;

    public function __construct() {
        global $wpdb;
        $this->results_table = $wpdb->prefix . 'pausatf_results';
        $this->rankings_table = $wpdb->prefix . 'pausatf_rankings';
        $this->rules = new USATFRulesEngine();
    }

    /**
     * Create rankings table
     */
    public static function create_table(): bool {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $table = $wpdb->prefix . 'pausatf_rankings';

        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ranking_type enum('seasonal','all_time','age_graded') NOT NULL,
            season_year int DEFAULT NULL,
            event varchar(100) NOT NULL,
            venue_type varchar(20) NOT NULL DEFAULT 'outdoor',
            gender enum('M','F') NOT NULL,
            division_code varchar(20) NOT NULL,
            rank_position int NOT NULL,
            athlete_id bigint(20) unsigned DEFAULT NULL,
            athlete_name varchar(255) NOT NULL,
            athlete_key varchar(191) DEFAULT NULL,
            best_performance decimal(15,4) NOT NULL,
            best_performance_display varchar(50) NOT NULL,
            best_result_id bigint(20) unsigned DEFAULT NULL,
            best_date date DEFAULT NULL,
            performances_count int DEFAULT 1,
            age_graded_score decimal(8,4) DEFAULT NULL,
            age_grade_edition varchar(64) DEFAULT NULL,
            points decimal(10,2) DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_ranking_athlete (ranking_type, season_year, event, venue_type, gender, division_code, athlete_key),
            KEY season_lookup (season_year, event, gender),
            KEY athlete_lookup (athlete_id),
            KEY rank_position (rank_position)
        ) {$charset_collate};";

        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        dbDelta($sql);

        $columns = $wpdb->get_col("SHOW COLUMNS FROM `{$table}`");
        if ($wpdb->last_error !== '' || !is_array($columns) || array_diff(['age_grade_edition', 'athlete_key'], $columns)) {
            return false;
        }

        // The old unique key on printed name rejects two athletes who share one. dbDelta
        // never drops indexes; only the index goes, ranking rows are untouched.
        $old_index = $wpdb->get_var($wpdb->prepare("SHOW INDEX FROM {$table} WHERE Key_name = %s", 'unique_ranking'));
        if ($old_index !== null && $wpdb->query("ALTER TABLE {$table} DROP INDEX unique_ranking") === false) {
            return false;
        }

        update_option(self::SCHEMA_OPTION, self::SCHEMA);
        return true;
    }

    public static function maybe_upgrade(): bool {
        return (int) get_option(self::SCHEMA_OPTION, 0) >= self::SCHEMA || self::create_table();
    }

    /**
     * Generate rankings for an event
     *
     * @param string $event Event name (e.g., '5K', '10K')
     * @param string $gender M or F
     * @param string $division_code Division code
     * @param int|null $season Year for seasonal rankings
     * @param string $venue_type Venue type
     * @return int Number of athletes ranked
     */
    public function generate_rankings(
        string $event,
        string $gender,
        string $division_code,
        ?int $season = null,
        string $venue_type = 'road'
    ): int {
        global $wpdb;

        // WP-CLI can get here before admin_init; deleting a list that cannot be refilled empties it.
        if (!self::maybe_upgrade()) {
            return 0;
        }

        $ranking_type = $season ? 'seasonal' : 'all_time';

        // One row per printed name and profile: the row holding the best time, so the event, date and result id
        // belong to that performance (MIN() with non-aggregated columns returned an arbitrary row).
        [$event_pattern, $event_exclude] = self::event_title_filter($event);
        $where = ["r.time_seconds IS NOT NULL", "r.time_seconds > 0", "p.post_title REGEXP %s"];
        $params = [$event_pattern];
        if ($event_exclude !== null) {
            $where[] = "p.post_title NOT REGEXP %s";
            $params[] = $event_exclude;
        }
        if ($gender === 'M' || $gender === 'F') {
            $where[] = "r.sex = %s";
            $params[] = $gender;
        }
        $division_pattern = self::division_filter($division_code);
        if ($division_pattern !== null) {
            $where[] = "r.division REGEXP %s";
            $params[] = $division_pattern;
        }
        if ($season) {
            $where[] = "YEAR(" . EventDate::sql_expr('pm') . ") = %d";
            $params[] = $season;
        }

        $sql = "SELECT athlete_name, athlete_id, best_time, time_display, result_id, event_name, event_date, race_count
                FROM (
                    SELECT r.athlete_name, r.athlete_id, r.time_seconds AS best_time, r.time_display, r.id AS result_id,
                           p.post_title AS event_name, " . EventDate::sql_expr('pm') . " AS event_date,
                           ROW_NUMBER() OVER (PARTITION BY r.athlete_name, r.athlete_id ORDER BY r.time_seconds, " . EventDate::sql_expr('pm') . ", r.id) AS best_row,
                           COUNT(*) OVER (PARTITION BY r.athlete_name, r.athlete_id) AS race_count
                    FROM {$this->results_table} r
                    " . PublicResults::event_join() . "
                    " . EventDate::sql_join('p.ID', 'pm') . "
                    WHERE " . implode(' AND ', $where) . "
                ) ranked
                WHERE best_row = 1
                ORDER BY best_time ASC, athlete_name ASC";

        // The list is cut after merging, so one athlete's spellings take one place.
        $results = array_slice(self::merge_athletes($wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A)), 0, 1000);

        // Clear existing rankings for this event/division/season
        $delete_where = [
            'ranking_type' => $ranking_type,
            'event' => $event,
            'venue_type' => $venue_type,
            'gender' => $gender,
            'division_code' => $division_code,
        ];

        if ($season) {
            $delete_where['season_year'] = $season;
        }

        $wpdb->delete($this->rankings_table, $delete_where);

        // Insert new rankings; equal best times share a rank.
        $ranks = GrandPrixScoring::competition_ranks(array_map('floatval', array_column($results, 'best_time')));
        $rank = 0;
        foreach ($results as $index => $result) {
            $rank = $ranks[$index];

            $wpdb->insert($this->rankings_table, [
                'ranking_type' => $ranking_type,
                'season_year' => $season,
                'event' => $event,
                'venue_type' => $venue_type,
                'gender' => $gender,
                'division_code' => $division_code,
                'rank_position' => $rank,
                'athlete_id' => $result['athlete_id'],
                'athlete_name' => $result['athlete_name'],
                'athlete_key' => $result['athlete_key'],
                'best_performance' => $result['best_time'],
                'best_performance_display' => $this->format_time($result['best_time']),
                'best_result_id' => $result['result_id'],
                'best_date' => $result['event_date'],
                'performances_count' => $result['race_count'],
            ]);
        }

        return count($results);
    }

    /**
     * Keeps each athlete's first (best) row and adds up race counts, under the same
     * identity Grand Prix uses.
     *
     * @param list<array<string, mixed>> $rows Ordered best first.
     * @return list<array<string, mixed>>
     */
    private static function merge_athletes(array $rows): array {
        $keys = [];
        $profiles = [];
        foreach ($rows as $index => $row) {
            $athlete_id = isset($row['athlete_id']) ? (int) $row['athlete_id'] : null;
            $keys[$index] = AthleteIdentity::resolve((string) $row['athlete_name'], $athlete_id)['key'];
            if (str_starts_with($keys[$index], 'rm:')) {
                $profiles[AthleteIdentity::normalize((string) $row['athlete_name'])][$keys[$index]] = true;
            }
        }

        $athletes = [];
        foreach ($rows as $index => $row) {
            $key = $keys[$index];
            // Rows imported before a profile existed are not linked to it. Join them only
            // when one profile has the name, so namesakes stay apart.
            $named = $profiles[AthleteIdentity::normalize((string) $row['athlete_name'])] ?? [];
            if (str_starts_with($key, 'name:') && count($named) === 1) {
                $key = (string) array_key_first($named);
            }
            if (!isset($athletes[$key])) {
                $athletes[$key] = $row + ['athlete_key' => $key];
                continue;
            }
            $athletes[$key]['athlete_id'] ??= $row['athlete_id'] ?? null;
            if (isset($row['race_count'])) {
                $athletes[$key]['race_count'] += $row['race_count'];
            }
        }
        return array_values($athletes);
    }

    /**
     * MySQL REGEXP filters matching an event name as a whole token in an event title:
     * "5K" must not match "15K" or "25K", and "Marathon" must not match "Half Marathon".
     *
     * @return array{0: string, 1: ?string} [include pattern, exclude pattern]
     */
    public static function event_title_filter(string $event): array {
        $event = trim($event);
        if (preg_match('/^(\d+(?:\.\d+)?)\s*K$/i', $event, $m) === 1) {
            return ['(^|[^0-9.])' . preg_quote($m[1], '/') . ' ?[Kk][Mm]?([^0-9A-Za-z]|$)', null];
        }
        if (preg_match('/^(\d+(?:\.\d+)?)\s*Miles?$/i', $event, $m) === 1) {
            return ['(^|[^0-9.])' . preg_quote($m[1], '/') . '[ -]?[Mm]i(les?)?([^A-Za-z]|$)', null];
        }
        if (strcasecmp($event, 'Marathon') === 0) {
            return ['(^|[^A-Za-z])[Mm]arathon', '[Hh]alf[ -]?[Mm]arathon'];
        }
        return ['(^|[^A-Za-z0-9])' . preg_quote($event, '/') . '([^A-Za-z0-9]|$)', null];
    }

    /**
     * Division filter: the code must be a whole leading token ("M40" matches "M40" and
     * "M40-44" but not "M45"); null means all divisions.
     */
    public static function division_filter(string $division_code): ?string {
        $division_code = trim($division_code);
        if ($division_code === '' || strcasecmp($division_code, 'all') === 0) {
            return null;
        }
        return '^' . preg_quote($division_code, '/') . '([^0-9A-Za-z]|$)';
    }

    /**
     * Generate age-graded rankings
     *
     * @param string $event Event name
     * @param string $gender M or F
     * @param int|null $season Year for seasonal
     * @return int Number ranked
     */
    public function generate_age_graded_rankings(
        string $event,
        string $gender,
        ?int $season = null
    ): int {
        global $wpdb;

        $ranking_type = 'age_graded';

        // No factor table, no age-graded rankings (AgeGrading ships none).
        $table = AgeGrading::table();
        if ($table === null || !self::maybe_upgrade()) {
            return 0;
        }

        // Get all performances with age
        [$event_pattern, $event_exclude] = self::event_title_filter($event);
        $title_filter = 'p.post_title REGEXP %s' . ($event_exclude === null ? '' : ' AND p.post_title NOT REGEXP %s');
        $sql = "SELECT
                    r.*,
                    " . EventDate::sql_expr('pm') . " as event_date
                FROM {$this->results_table} r
                " . PublicResults::event_join() . "
                " . EventDate::sql_join('p.ID', 'pm') . "
                WHERE r.time_seconds IS NOT NULL
                  AND r.time_seconds > 0
                  AND r.athlete_age >= %d
                  AND r.sex = %s
                  AND {$title_filter}";

        $params = [AgeGrading::MIN_AGE, $gender, $event_pattern];
        if ($event_exclude !== null) {
            $params[] = $event_exclude;
        }

        if ($season) {
            $sql .= " AND YEAR(" . EventDate::sql_expr('pm') . ") = %d";
            $params[] = $season;
        }

        $results = $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);

        // Calculate age-graded scores
        $scored_results = [];
        foreach ($results as $result) {
            $age_grade = AgeGrading::grade($event, (float) $result['time_seconds'], (int) $result['athlete_age'], $gender, $table);

            if ($age_grade) {
                $scored_results[] = array_merge($result, [
                    'age_graded_score' => $age_grade['percentage'],
                    'age_graded_time' => $age_grade['age_graded_time'],
                ]);
            }
        }

        // Sort by age-graded percentage (higher is better)
        usort($scored_results, fn($a, $b) => $b['age_graded_score'] <=> $a['age_graded_score']);

        // Keep best per athlete
        $best_results = self::merge_athletes($scored_results);

        // Clear existing
        $delete_where = [
            'ranking_type' => $ranking_type,
            // All-time rows have no season, and must not take the seasonal ones with them.
            'season_year' => $season,
            'event' => $event,
            'gender' => $gender,
        ];
        $wpdb->delete($this->rankings_table, $delete_where);

        // Insert ranked
        $rank = 0;
        foreach ($best_results as $result) {
            $rank++;

            $division = isset($result['athlete_age'])
                ? $this->rules->get_division_for_age((int) $result['athlete_age'], $gender, 'road')
                : null;

            $wpdb->insert($this->rankings_table, [
                'ranking_type' => $ranking_type,
                'season_year' => $season,
                'event' => $event,
                'venue_type' => 'road',
                'gender' => $gender,
                'division_code' => $division['code'] ?? 'OPEN',
                'rank_position' => $rank,
                'athlete_id' => $result['athlete_id'],
                'athlete_name' => $result['athlete_name'],
                'athlete_key' => $result['athlete_key'],
                'best_performance' => $result['time_seconds'],
                'best_performance_display' => $this->format_time($result['time_seconds']),
                'best_result_id' => $result['id'],
                'best_date' => $result['event_date'],
                'age_graded_score' => $result['age_graded_score'],
                'age_grade_edition' => $table['edition'],
            ]);
        }

        return $rank;
    }

    /**
     * Rankings are stored snapshots, so an event that stops being public has to be taken
     * out of the lists it appears in.
     */
    public static function on_event_saved(int $post_id, \WP_Post $post, bool $update, ?\WP_Post $before): void {
        if ($post->post_type === 'pausatf_event' && $before !== null
            && PublicResults::is_public($before) && !PublicResults::is_public($post)) {
            (new self())->remove_event($post_id);
        }
    }

    /** A permanent delete that skips the trash never changes the status. */
    public static function on_event_deleted(int $post_id, \WP_Post $post): void {
        if ($post->post_type === 'pausatf_event') {
            (new self())->remove_event($post_id);
        }
    }

    public function remove_event(int $event_id): void {
        global $wpdb;
        // A replacement import gives results new ids, so a row pointing at none may be this event's.
        $in_event = "(best_result_id IN (SELECT id FROM {$this->results_table} WHERE event_id = %d)
            OR (best_result_id IS NOT NULL AND best_result_id NOT IN (SELECT id FROM {$this->results_table})))";
        $lists = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT ranking_type, season_year, event, venue_type, gender, division_code
             FROM {$this->rankings_table} WHERE {$in_event}
             ORDER BY season_year",
            $event_id
        ), ARRAY_A);
        if (!$lists) {
            return;
        }
        self::maybe_upgrade();
        // Remove first: a list that cannot be rebuilt must not keep the withdrawn result.
        $wpdb->query($wpdb->prepare("DELETE FROM {$this->rankings_table} WHERE {$in_event}", $event_id));
        foreach ($lists as $list) {
            $season = $list['season_year'] === null ? null : (int) $list['season_year'];
            if ($list['ranking_type'] === 'age_graded') {
                $this->generate_age_graded_rankings($list['event'], $list['gender'], $season);
            } else {
                $this->generate_rankings($list['event'], $list['gender'], $list['division_code'], $season, $list['venue_type']);
            }
        }
    }

    /**
     * Get rankings
     *
     * @param array $filters Filter criteria
     * @param int $limit Number of results
     * @param int $offset Offset for pagination
     * @return array Rankings
     */
    public function get_rankings(array $filters, int $limit = 100, int $offset = 0): array {
        global $wpdb;

        $where = ['1=1'];
        $params = [];

        if (!empty($filters['ranking_type'])) {
            $where[] = 'ranking_type = %s';
            $params[] = $filters['ranking_type'];
        }

        if (!empty($filters['season'])) {
            $where[] = 'season_year = %d';
            $params[] = $filters['season'];
        }

        if (!empty($filters['event'])) {
            $where[] = 'event = %s';
            $params[] = $filters['event'];
        }

        if (!empty($filters['gender'])) {
            $where[] = 'gender = %s';
            $params[] = $filters['gender'];
        }

        if (!empty($filters['division'])) {
            $where[] = 'division_code = %s';
            $params[] = $filters['division'];
        }

        [$visible, $visible_params] = AgeGrading::rankings_where();
        $where[] = $visible;
        array_push($params, ...$visible_params);

        $where_sql = implode(' AND ', $where);
        $params[] = $limit;
        $params[] = $offset;

        $sql = "SELECT * FROM {$this->rankings_table}
                WHERE {$where_sql}
                ORDER BY rank_position ASC
                LIMIT %d OFFSET %d";

        return $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);
    }

    /**
     * Get athlete's rankings across events
     */
    public function get_athlete_rankings(int $athlete_id, ?int $season = null): array {
        global $wpdb;

        [$visible, $params] = AgeGrading::rankings_where();
        $sql = "SELECT * FROM {$this->rankings_table}
                WHERE athlete_id = %d AND {$visible}";
        array_unshift($params, $athlete_id);

        if ($season) {
            $sql .= " AND (season_year = %d OR ranking_type = 'all_time')";
            $params[] = $season;
        }

        $sql .= " ORDER BY event, ranking_type";

        return $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);
    }

    /**
     * Regenerate all rankings
     */
    public function regenerate_all(?int $season = null): array {
        $events = ['5K', '10K', '15K', '10 Miles', 'Half Marathon', 'Marathon'];
        $genders = ['M', 'F'];
        $divisions = ['OPEN', 'M40', 'M50', 'M60', 'M70', 'W40', 'W50', 'W60', 'W70'];

        $results = [];

        foreach ($events as $event) {
            $ranked = 0;
            foreach ($genders as $gender) {
                if (AgeGrading::rankings_enabled()) {
                    $count = $this->generate_age_graded_rankings($event, $gender, $season);
                    $ranked += $count;
                    $results[] = "Age-graded {$event} {$gender}: {$count} ranked";
                }

                // Division rankings
                foreach ($divisions as $division) {
                    // OPEN for both sexes; M* divisions for men, W* for women.
                    if (($gender === 'M' && strpos($division, 'W') === 0) ||
                        ($gender === 'F' && strpos($division, 'M') === 0)) {
                        continue;
                    }

                    $count = $this->generate_rankings($event, $gender, $division, $season);
                    $ranked += $count;
                    if ($count > 0) {
                        $results[] = "{$event} {$gender} {$division}: {$count} ranked";
                    }
                }
            }

            // The count is ranking rows written for the event; an athlete can rank in OPEN and a masters list.
            do_action('pausatf_rankings_updated', $event, $ranked);
        }

        return $results;
    }

    /**
     * Format time in seconds to display string
     */
    private function format_time(int $seconds): string {
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $secs = $seconds % 60;

        if ($hours > 0) {
            return sprintf('%d:%02d:%02d', $hours, $minutes, $secs);
        }

        return sprintf('%d:%02d', $minutes, $secs);
    }
}
