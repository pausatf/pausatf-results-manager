<?php
/**
 * Club Manager - Club profiles and team standings
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-grand-prix-scoring.php';

/**
 * Manages club profiles, rosters, and team standings
 */
class ClubManager {
    private static ?ClubManager $instance = null;

    public static function instance(): ClubManager {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('init', [$this, 'register_post_type']);
    }

    /**
     * Register Club post type
     */
    public function register_post_type(): void {
        // Membership owns the directory and its rewrite rules when installed.
        if (post_type_exists('pausatf_club')) {
            return;
        }
        register_post_type('pausatf_club', [
            'labels' => [
                'name' => __('Clubs', 'pausatf-results'),
                'singular_name' => __('Club', 'pausatf-results'),
                'add_new' => __('Add New Club', 'pausatf-results'),
                'add_new_item' => __('Add New Club', 'pausatf-results'),
                'edit_item' => __('Edit Club', 'pausatf-results'),
                'view_item' => __('View Club', 'pausatf-results'),
                'search_items' => __('Search Clubs', 'pausatf-results'),
            ],
            'public' => true,
            'has_archive' => true,
            'rewrite' => ['slug' => 'clubs'],
            'supports' => ['title', 'editor', 'thumbnail', 'custom-fields'],
            'menu_icon' => 'dashicons-groups',
            'show_in_rest' => true,
        ]);

        if (taxonomy_exists('pausatf_region')) {
            return;
        }
        register_taxonomy('pausatf_region', 'pausatf_club', [
            'labels' => [
                'name' => __('Regions', 'pausatf-results'),
                'singular_name' => __('Region', 'pausatf-results'),
            ],
            'hierarchical' => true,
            'public' => true,
            'show_in_rest' => true,
            'rewrite' => ['slug' => 'region'],
        ]);
    }

    /**
     * Find or create a club by name
     *
     * @param string $name Club name
     * @return int|null Club post ID
     */
    public function find_or_create_club(string $name): ?int {
        $name = trim($name);
        if (empty($name)) {
            return null;
        }

        // Normalize common abbreviations
        $name = $this->normalize_club_name($name);

        // Check if exists
        $existing = get_page_by_title($name, OBJECT, 'pausatf_club');
        if ($existing) {
            return $existing->ID;
        }

        // Create new club
        $club_id = wp_insert_post([
            'post_type' => 'pausatf_club',
            'post_title' => $name,
            'post_status' => 'publish',
        ]);

        return $club_id ?: null;
    }

    /**
     * Normalize club name abbreviations
     */
    private function normalize_club_name(string $name): string {
        $replacements = [
            '/\bTC\b/i' => 'Track Club',
            '/\bRC\b/i' => 'Running Club',
            '/\bAC\b/i' => 'Athletic Club',
            '/\bWVTC\b/i' => 'West Valley Track Club',
            '/\bIMPALA\b/i' => 'Impala Racing Team',
            '/\bTAMALPA\b/i' => 'Tamalpa Runners',
            '/\bPAMACELERS\b/i' => 'Pamakids',
        ];

        foreach ($replacements as $pattern => $replacement) {
            $name = preg_replace($pattern, $replacement, $name);
        }

        return $name;
    }

    /** Use the stored title, before WordPress applies display formatting. */
    public function public_club_id(string $name): int {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_type = 'pausatf_club' AND post_status = 'publish'
             AND LENGTH(post_password) = 0 AND post_title = %s
             ORDER BY (HEX(post_title) = HEX(%s)) DESC, ID LIMIT 1",
            $name, $name
        ));
    }

    private function club_title(int $club_id): string {
        $post = PublicResults::post($club_id, 'pausatf_club');
        return $post && trim($post->post_title) !== '' ? $post->post_title : '';
    }

    /**
     * Keep legacy collation matching unless another published club has a
     * different spelling that MySQL considers equal. Bind the title at the caller.
     */
    private function club_match(string $name): string {
        global $wpdb;
        $distinct = $wpdb->get_var($wpdb->prepare(
            "SELECT NOT EXISTS (SELECT 1 FROM {$wpdb->posts}
             WHERE post_type = 'pausatf_club' AND post_status = 'publish' AND LENGTH(post_password) = 0
             AND post_title = %s AND HEX(post_title) <> HEX(%s))",
            $name, $name
        ));
        return (int) $distinct === 1 ? 'r.club = %s' : 'HEX(r.club) = HEX(%s)';
    }

    /** @return array{stats:array<string,mixed>,members:list<array<string,mixed>>} */
    public function profile(string $club_name): array {
        global $wpdb;
        $match = $this->club_match($club_name);
        $stats = $this->stats($club_name, $match);
        // The card displays only ten names. Skip calendar metadata and the full roster.
        $members = $wpdb->get_results($wpdb->prepare(
            "SELECT r.athlete_name, r.athlete_id, COUNT(DISTINCT r.event_id) AS event_count
             FROM {$wpdb->prefix}pausatf_results r " . PublicResults::event_join() . "
             WHERE $match
             GROUP BY r.athlete_name, r.athlete_id
             ORDER BY event_count DESC, r.athlete_name, r.athlete_id LIMIT 10",
            $club_name
        ), 'ARRAY_A');
        return ['stats' => $stats, 'members' => $members ?: []];
    }

    /** @return list<array<string,mixed>> */
    public function get_club_members(int $club_id): array {
        global $wpdb;
        $name = $this->club_title($club_id);
        if ($name === '') {
            return [];
        }
        $match = $this->club_match($name);
        // Use the database collation for the same groups and tie order as the preview.
        $entries = $wpdb->get_results($wpdb->prepare(
            "SELECT r.athlete_name, r.athlete_id, r.event_id,
                    COUNT(*) OVER (PARTITION BY r.athlete_name, r.athlete_id) AS event_count,
                    DENSE_RANK() OVER (ORDER BY r.athlete_name, r.athlete_id) AS member_number
             FROM {$wpdb->prefix}pausatf_results r " . PublicResults::event_join() . "
             WHERE $match
             GROUP BY r.athlete_name, r.athlete_id, r.event_id
             ORDER BY event_count DESC, member_number, r.event_id",
            $name
        ), 'ARRAY_A') ?: [];
        $days = $this->competition_days($entries);
        $members = [];
        foreach ($entries as $row) {
            $key = $row['member_number'];
            $members[$key] ??= [
                'athlete_name' => $row['athlete_name'], 'athlete_id' => $row['athlete_id'],
                'event_count' => $row['event_count'], 'last_event_date' => null,
            ];
            $members[$key]['last_event_date'] = max($members[$key]['last_event_date'], $days[$row['event_id']] ?? null);
        }
        return array_values($members);
    }

    /**
     * Resolve the first value per calendar key once per event. A UTC start can
     * fall on the previous local day, and duplicate keys must not repeat results.
     * @param list<array<string,mixed>> $entries
     * @return array<int,string>
     */
    private function competition_days(array $entries): array {
        global $wpdb;
        $days = [];
        foreach (array_chunk(array_unique(array_column($entries, 'event_id')), 500) as $ids) {
            $slots = implode(',', array_fill(0, count($ids), '%d'));
            $records = $wpdb->get_results($wpdb->prepare(
                "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
                 WHERE meta_key IN (%s, %s, %s) AND post_id IN ($slots) ORDER BY meta_id",
                EventDate::START_META, EventDate::LEGACY_META, EventDate::TIMEZONE_META, ...$ids
            ), 'ARRAY_A');
            $values = [];
            foreach ($records as $record) {
                $values[$record['post_id']][$record['meta_key']] ??= (string) $record['meta_value'];
            }
            foreach ($values as $id => $meta) {
                $days[$id] = EventDate::from_meta(
                    $meta[EventDate::START_META] ?? '', $meta[EventDate::LEGACY_META] ?? '', $meta[EventDate::TIMEZONE_META] ?? ''
                );
            }
        }
        return $days;
    }

    /** @return array<string,mixed> */
    public function get_club_stats(int $club_id): array {
        $name = $this->club_title($club_id);
        return $name === '' ? [] : $this->stats($name, $this->club_match($name));
    }

    /** @return array<string,mixed> */
    private function stats(string $club_name, string $match): array {
        global $wpdb;
        $table = $wpdb->prefix . 'pausatf_results';

        // Match the roster grouping, including unlinked names and distinct namesakes.
        return $wpdb->get_row($wpdb->prepare(
            "SELECT
                COUNT(DISTINCT CONCAT(COALESCE(r.athlete_id, ''), ':', r.athlete_name)) as total_athletes,
                COUNT(DISTINCT r.event_id) as events_participated,
                SUM(CASE WHEN r.place = 1 THEN 1 ELSE 0 END) as total_wins,
                SUM(CASE WHEN r.place BETWEEN 1 AND 3 THEN 1 ELSE 0 END) as total_podiums,
                SUM(COALESCE(r.points, 0)) as total_points
             FROM {$table} r
             " . PublicResults::event_join() . "
             WHERE $match",
            $club_name
        ), 'ARRAY_A') ?: [];
    }

    /**
     * Cross country team standings for one race, per division, by the PA XC Grand Prix
     * rules (XCTeamScoring). Runners are eligible through GPEligibility's filters; rows say
     * whether every scorer was verified.
     *
     * @param int $event_id Event post ID
     * @return list<array<string, mixed>> One row per team per division, best first.
     */
    public function get_event_team_standings(int $event_id): array {
        global $wpdb;
        $table = $wpdb->prefix . 'pausatf_results';

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, athlete_id, athlete_name, place, sex, athlete_age, division, club, time_display
             FROM {$table}
             WHERE event_id = %d AND place IS NOT NULL AND place > 0
             ORDER BY place ASC",
            $event_id
        ), ARRAY_A);

        $groups = [];
        $by_id = [];
        foreach ($rows ?: [] as $row) {
            $sex = $row['sex'] ?? null;
            $division = XCTeamScoring::team_division($row);
            if (($sex !== 'M' && $sex !== 'F') || $division === null || !GrandPrixScoring::is_finisher($row)) {
                continue;
            }
            $check = GPEligibility::check($row);
            $by_id[(string) $row['id']] = $row + ['verified' => $check['verified']];
            $groups[$sex][$division][] = [
                'id' => (int) $row['id'],
                'place' => (int) $row['place'],
                'team' => $row['club'] ?? null,
                'eligible' => $check['eligible'],
            ];
        }

        $standings = [];
        foreach ($groups as $sex => $divisions) {
            foreach ($divisions as $division => $finishers) {
                $rules = XCTeamScoring::division_rules($sex, (string) $division);
                if ($rules === null) {
                    continue;
                }
                foreach (XCTeamScoring::score($finishers, $rules) as $team) {
                    $scorers = array_map(static fn($id) => $by_id[(string) $id], $team['scorers']);
                    $standings[] = [
                        'club' => $team['team'],
                        'sex' => $sex,
                        'division' => (string) $division,
                        'team_place' => $team['place'],
                        'total_score' => $team['score'],
                        'team_points' => $team['points'],
                        'complete' => $team['complete'],
                        'b_team' => $team['b_team'],
                        'finishers' => count($team['scorers']),
                        'best_finish' => (int) ($scorers[0]['place'] ?? 0),
                        'top_runners' => implode(', ', array_column($scorers, 'athlete_name')),
                        'scorer_ids' => $team['scorers'],
                        'displacer_ids' => $team['displacers'],
                        'verified' => !in_array(false, array_column($scorers, 'verified'), true),
                    ];
                }
            }
        }

        return $standings;
    }

    /**
     * Get season team standings
     *
     * @param string      $season Year
     * @param string|null $event_type Optional event type filter
     * @return array Season standings
     */
    public function get_season_team_standings(string $season, ?string $event_type = null): array {
        global $wpdb;
        $table = $wpdb->prefix . 'pausatf_results';

        $join = "";
        $where = "";
        $params = [$season];

        if ($event_type) {
            $join = "LEFT JOIN {$wpdb->term_relationships} tr ON r.event_id = tr.object_id
                     LEFT JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
                     LEFT JOIN {$wpdb->terms} t ON tt.term_id = t.term_id";
            $where = "AND t.name = %s";
            $params[] = $event_type;
        }

        $params[] = 50; // limit

        return $wpdb->get_results($wpdb->prepare(
            "SELECT
                r.club,
                COUNT(DISTINCT r.event_id) as events,
                COUNT(DISTINCT r.athlete_name) as athletes,
                SUM(CASE WHEN r.place = 1 THEN 1 ELSE 0 END) as wins,
                SUM(COALESCE(r.points, 0)) as total_points,
                AVG(r.place) as avg_place
             FROM {$table} r
             " . EventDate::sql_join('r.event_id', 'm') . "
             {$join}
             WHERE YEAR(" . EventDate::sql_expr('m') . ") = %s
             AND r.club IS NOT NULL
             AND r.club != ''
             {$where}
             GROUP BY r.club
             ORDER BY total_points DESC
             LIMIT %d",
            ...$params
        ), ARRAY_A);
    }

    /** @return list<array<string,mixed>> */
    public function get_club_results(int $club_id, int $limit = 100): array {
        global $wpdb;
        $name = $this->club_title($club_id);
        if ($name === '' || $limit < 1) {
            return [];
        }
        $match = $this->club_match($name);
        $from = "FROM {$wpdb->prefix}pausatf_results r " . PublicResults::event_join() . " WHERE $match";
        $entries = $wpdb->get_results($wpdb->prepare(
            "SELECT r.id, r.event_id $from ORDER BY " . PublicResults::PLACE_ORDER, $name
        ), 'ARRAY_A') ?: [];
        $days = $this->competition_days($entries);
        // A stable sort retains place and result ID order for ties on the same day.
        usort($entries, static fn($a, $b) => ($days[$b['event_id']] ?? '') <=> ($days[$a['event_id']] ?? ''));
        $results = [];
        foreach (array_chunk(array_slice($entries, 0, $limit), 500) as $page) {
            $slots = implode(',', array_fill(0, count($page), '%d'));
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT r.*, p.post_title AS event_name $from AND r.id IN ($slots)",
                $name, ...array_column($page, 'id')
            ), 'ARRAY_A');
            $details = array_column($rows ?: [], null, 'id');
            foreach ($page as $entry) {
                $row = $details[$entry['id']] ?? null;
                if ($row && $row['event_id'] === $entry['event_id']) {
                    $row['event_date'] = $days[$entry['event_id']] ?? null;
                    $results[] = $row;
                }
            }
        }
        return $results;
    }

    /**
     * Bulk extract and create clubs from results
     *
     * @return array Creation results
     */
    public function bulk_create_clubs(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'pausatf_results';

        $clubs = $wpdb->get_col(
            "SELECT DISTINCT club FROM {$table}
             WHERE club IS NOT NULL AND club != ''
             ORDER BY club"
        );

        $created = 0;
        $existing = 0;

        foreach ($clubs as $club_name) {
            $result = $this->find_or_create_club($club_name);
            if ($result) {
                $existing_post = get_page_by_title($club_name, OBJECT, 'pausatf_club');
                if ($existing_post && $existing_post->ID === $result) {
                    $existing++;
                } else {
                    $created++;
                }
            }
        }

        return [
            'created' => $created,
            'existing' => $existing,
            'total' => count($clubs),
        ];
    }
}

// Initialize
add_action('plugins_loaded', function() {
    ClubManager::instance();
});
