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
        return $this->history_rows($name, $athlete_id) ?? [];
    }

    /**
     * Read one extra performance to detect the last page without another count.
     *
     * @return array{results:list<array<string,mixed>>,count:int,page:int,has_more:bool}|\WP_Error
     */
    public function history_page(
        string $name,
        ?int $athlete_id,
        int $page,
        int $limit,
        bool $display_only = false
    ): array|\WP_Error {
        if ($page < 1 || $page > intdiv(PHP_INT_MAX, 500) || $limit < 1) {
            return new \WP_Error('rest_invalid_param', __('Check the history page number and result limit.', 'pausatf-results'), ['status' => 400]);
        }
        $limit = min(500, $limit);
        // A withdrawal or date correction can move the lookahead row. Retry once.
        $offset = ($page - 1) * $limit;
        $rows = $this->history_rows($name, $athlete_id, $limit + 1, $offset, $display_only);
        if ($rows === null) {
            $rows = $this->history_rows($name, $athlete_id, $limit + 1, $offset, $display_only);
        }
        if ($rows === null) {
            return new \WP_Error('pausatf_history_changed', __('Results changed. Reload this page to try again.', 'pausatf-results'), ['status' => 409]);
        }
        return [
            'results' => array_slice($rows, 0, $limit),
            'count' => min($limit, count($rows)),
            'page' => $page,
            'has_more' => count($rows) > $limit,
        ];
    }

    /** @return list<array<string,mixed>>|null Null means the selected IDs or dates changed before the detail read. */
    private function history_rows(
        string $name,
        ?int $athlete_id,
        ?int $limit = null,
        int $offset = 0,
        bool $display_only = false
    ): ?array {
        global $wpdb;

        $join = $this->public_only ? PublicResults::event_join() : "LEFT JOIN {$wpdb->posts} p ON r.event_id = p.ID";
        $filter = $athlete_id ? 'r.athlete_id = %d' : 'r.athlete_name = %s';
        $from = "FROM {$wpdb->prefix}pausatf_results r {$join} WHERE {$filter}";
        $key = $athlete_id ?: $name;
        // A start carrying an offset may cross midnight in the event timezone.
        // Resolve dates before paging, independently of the MySQL timezone tables.
        // Only IDs and date inputs are needed to order a paged request.
        $fields = $limit === null ? 'r.*, p.post_title AS event_name' : 'r.id, r.event_id';
        $index = $wpdb->get_results($wpdb->prepare(
            "SELECT {$fields}, " . EventDate::history_fields_sql() . " {$from} ORDER BY r.id",
            $key
        ), 'ARRAY_A') ?: [];
        $days = $order = [];
        foreach ($index as $i => $row) {
            $days[$i] = EventDate::from_meta(
                (string) $row['history_start'], (string) $row['history_legacy'], (string) $row['history_timezone']
            );
            $order[$i] = EventDate::calendar_day($days[$i]);
        }
        // Keep printed labels in the response and break calendar ties by result ID.
        arsort($order, SORT_STRING);
        $positions = array_keys($order);
        if ($limit !== null) {
            $positions = array_slice($positions, $offset, $limit);
            if (!$positions) {
                return [];
            }
            $ids = array_map(static fn($i) => $index[$i]['id'], $positions);
            $placeholders = implode(',', array_fill(0, count($ids), '%d'));
            $fields = $display_only
                ? 'r.id, r.event_id, r.place, r.athlete_name, r.athlete_age, r.division, r.club, r.time_display, r.time_seconds, r.points'
                : 'r.*';
            // Reapply visibility and identity checks if an event changes between reads.
            $details = $wpdb->get_results($wpdb->prepare(
                "SELECT {$fields}, p.post_title AS event_name, " . EventDate::history_fields_sql() . "
                 {$from} AND r.id IN ({$placeholders})",
                $key, ...$ids
            ), 'ARRAY_A') ?: [];
            $by_id = array_column($details, null, 'id');
        }
        $rows = [];
        foreach ($positions as $i) {
            $row = $index[$i];
            if ($limit !== null) {
                // Recheck the lookahead too. A corrected date can move it onto this page.
                $detail = $by_id[$row['id']] ?? null;
                if (!$detail || $detail['event_id'] !== $row['event_id']
                    || $detail['history_start'] !== $row['history_start']
                    || $detail['history_legacy'] !== $row['history_legacy']
                    || $detail['history_timezone'] !== $row['history_timezone']) {
                    return null;
                }
                $row = $detail;
            }
            unset($row['history_start'], $row['history_legacy'], $row['history_timezone']);
            $row['event_date'] = $days[$i] !== '' ? $days[$i] : null;
            $rows[] = $row;
        }
        if ($display_only) {
            return PublicResults::display_times($rows);
        }
        return $this->public_only ? PublicResults::project($rows, history: true) : $rows;
    }

    /**
     * Get athlete statistics
     *
     * @param string $name Athlete name
     * @return array<string,mixed> Statistics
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
                MIN(CASE WHEN place > 0 THEN place END) as best_place,
                AVG(CASE WHEN place > 0 THEN place END) as avg_place,
                SUM(CASE WHEN place = 1 THEN 1 ELSE 0 END) as wins,
                SUM(CASE WHEN place BETWEEN 1 AND 3 THEN 1 ELSE 0 END) as podiums,
                MIN(CASE WHEN time_seconds > 0 THEN time_seconds END) as best_time,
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
