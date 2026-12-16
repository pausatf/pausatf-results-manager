<?php
/**
 * Athlete Database - Manages athlete records and cross-event tracking
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Athlete database management class
 */
class AthleteDatabase {
    public function __construct(private readonly bool $public_only = false) {}

    /** @return list<array<string, mixed>> */
    public function search(string $query, int $limit = 20, string $club = '', int $offset = 0): array {
        global $wpdb;

        $where = [];
        $params = [];
        if ($query !== '') {
            $where[] = 'r.athlete_name LIKE %s';
            $params[] = '%' . $wpdb->esc_like($query) . '%';
        }
        if ($club !== '') {
            $where[] = 'r.club LIKE %s';
            $params[] = '%' . $wpdb->esc_like($club) . '%';
        }
        $params[] = $limit;
        $params[] = $offset;

        $join = $this->public_only ? PublicResults::event_join() : '';
        // A substring filter cannot seek by name. On MySQL, scan results once
        // and check the post only for matches, avoiding a range scan per event.
        $order = $this->public_only ? '/*+ JOIN_ORDER(r, p) */ ' : '';
        $filters = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        return $wpdb->get_results($wpdb->prepare(
            "SELECT {$order}r.athlete_name, r.athlete_id,
                    COUNT(DISTINCT r.event_id) as event_count,
                    MIN(r.athlete_age) as min_age,
                    MAX(r.athlete_age) as max_age
             FROM {$wpdb->prefix}pausatf_results r {$join}
             {$filters}
             GROUP BY r.athlete_name, r.athlete_id
             ORDER BY event_count DESC, r.athlete_name, r.athlete_id
             LIMIT %d OFFSET %d",
            ...$params
        ), ARRAY_A);
    }

    /** @return list<array<string, mixed>> */
    public function get_athlete_results(string $name, ?int $athlete_id = null): array {
        global $wpdb;

        $join = $this->public_only ? PublicResults::event_join() : "LEFT JOIN {$wpdb->posts} p ON r.event_id = p.ID";
        $filter = $athlete_id ? 'r.athlete_id = %d' : 'r.athlete_name = %s';
        $date = EventDate::sql_expr('m');

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT r.*, p.post_title as event_name, {$date} as event_date
             FROM {$wpdb->prefix}pausatf_results r {$join}
             " . EventDate::sql_join('r.event_id', 'm') . "
             WHERE {$filter}
             ORDER BY {$date} DESC, r.id",
            $athlete_id ?: $name
        ), ARRAY_A);
        return $this->public_only ? PublicResults::project($rows, history: true) : $rows;
    }

    /**
     * Get athlete statistics
     *
     * @param string $name Athlete name
     * @return array Statistics
     */
    public function get_athlete_stats(string $name, ?int $athlete_id = null): array {
        global $wpdb;

        $results_table = $wpdb->prefix . 'pausatf_results';

        $join = $this->public_only ? PublicResults::event_join() : '';
        $filter = $athlete_id ? 'r.athlete_id = %d' : 'r.athlete_name = %s';
        $events = $this->public_only ? 'COUNT(DISTINCT r.event_id)' : 'COUNT(*)';
        $stats = $wpdb->get_row($wpdb->prepare(
            "SELECT
                {$events} as total_events,
                COUNT(DISTINCT division) as divisions_competed,
                MIN(place) as best_place,
                AVG(place) as avg_place,
                SUM(CASE WHEN place = 1 THEN 1 ELSE 0 END) as wins,
                SUM(CASE WHEN place <= 3 THEN 1 ELSE 0 END) as podiums,
                MIN(time_seconds) as best_time,
                SUM(COALESCE(points, 0)) as total_points,
                SUM(COALESCE(payout, 0)) as total_earnings
             FROM {$results_table} r {$join}
             WHERE {$filter}",
            $athlete_id ?: $name
        ), ARRAY_A);

        return $stats ?: [];
    }

    /**
     * Create athlete post from results data
     *
     * @param string $name Athlete name
     * @return int|\WP_Error Athlete post ID or error
     */
    public function create_athlete(string $name): int|\WP_Error {
        // Check if already exists
        $existing = get_page_by_title($name, OBJECT, 'pausatf_athlete');
        if ($existing) {
            return $existing->ID;
        }

        // Get stats for this athlete
        $stats = $this->get_athlete_stats($name);
        $results = $this->get_athlete_results($name);

        // Determine divisions
        $divisions = array_unique(array_filter(array_column($results, 'division')));

        $athlete_id = wp_insert_post([
            'post_type' => 'pausatf_athlete',
            'post_title' => $name,
            'post_status' => 'publish',
            'meta_input' => [
                '_pausatf_name_normalized' => $this->normalize_name($name),
                '_pausatf_total_events' => $stats['total_events'] ?? 0,
                '_pausatf_wins' => $stats['wins'] ?? 0,
                '_pausatf_podiums' => $stats['podiums'] ?? 0,
                '_pausatf_total_points' => $stats['total_points'] ?? 0,
                '_pausatf_total_earnings' => $stats['total_earnings'] ?? 0,
                '_pausatf_best_place' => $stats['best_place'] ?? null,
            ],
        ], true);

        if (!is_wp_error($athlete_id) && !empty($divisions)) {
            wp_set_object_terms($athlete_id, $divisions, 'pausatf_division');
        }

        return $athlete_id;
    }

    private function normalize_name(string $name): string {
        $name = remove_accents(wp_strip_all_tags($name));
        return trim(strtolower(preg_replace('/[^a-z0-9]+/', ' ', $name) ?: ''));
    }

    /**
     * Bulk create athletes from results
     *
     * @param int $min_events Minimum events to qualify for athlete record
     * @return array Creation results
     */
    public function bulk_create_athletes(int $min_events = 3): array {
        global $wpdb;

        $results_table = $wpdb->prefix . 'pausatf_results';

        // Get athletes with minimum event count
        $athletes = $wpdb->get_results($wpdb->prepare(
            "SELECT athlete_name, COUNT(*) as event_count
             FROM {$results_table}
             WHERE athlete_id IS NULL
             AND athlete_name != ''
             GROUP BY athlete_name
             HAVING event_count >= %d
             ORDER BY event_count DESC",
            $min_events
        ), ARRAY_A);

        $created = 0;
        $errors = [];

        foreach ($athletes as $athlete) {
            $result = $this->create_athlete($athlete['athlete_name']);

            if (is_wp_error($result)) {
                $errors[] = $athlete['athlete_name'] . ': ' . $result->get_error_message();
            } else {
                // Update results with athlete ID
                $wpdb->update(
                    $results_table,
                    ['athlete_id' => $result],
                    ['athlete_name' => $athlete['athlete_name']]
                );
                $created++;
            }
        }

        return [
            'created' => $created,
            'errors' => $errors,
            'total_eligible' => count($athletes),
        ];
    }

    /**
     * Get leaderboard by points
     *
     * @param string|null $division Optional division filter
     * @param string|null $season Optional year/season filter
     * @param int         $limit Max results
     * @return array Leaderboard
     */
    public function get_leaderboard(?string $division = null, ?string $season = null, int $limit = 50): array {
        global $wpdb;

        $results_table = $wpdb->prefix . 'pausatf_results';

        $where = ['1=1'];
        $params = [];

        if ($division !== null && $division !== '') {
            $where[] = 'r.division = %s';
            $params[] = $division;
        }

        if ($season) {
            $where[] = 'YEAR(' . EventDate::sql_expr('m') . ') = %d';
            $params[] = (int) $season;
        }

        $where_clause = implode(' AND ', $where);

        $join = $this->public_only ? PublicResults::event_join() : '';
        $events = $this->public_only ? 'COUNT(DISTINCT r.event_id)' : 'COUNT(*)';
        $date_join = $season ? EventDate::sql_join('r.event_id', 'm') : '';
        $query = "SELECT
                    r.athlete_name,
                    r.athlete_id,
                    SUM(r.points) as total_points,
                    {$events} as events,
                    SUM(CASE WHEN r.place = 1 THEN 1 ELSE 0 END) as wins,
                    MIN(r.place) as best_finish
                  FROM {$results_table} r {$join}
                  {$date_join}
                  WHERE {$where_clause}
                  AND r.points IS NOT NULL
                  GROUP BY r.athlete_name, r.athlete_id
                  ORDER BY total_points DESC, r.athlete_name, r.athlete_id
                  LIMIT %d";

        $params[] = $limit;

        return $wpdb->get_results($wpdb->prepare($query, ...$params), ARRAY_A);
    }
}
