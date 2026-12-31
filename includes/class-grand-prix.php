<?php
/**
 * Grand Prix Scoring System
 *
 * Multi-race series point tracking for seasonal competitions
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-athlete-identity.php';

require_once __DIR__ . '/class-grand-prix-scoring.php';

require_once __DIR__ . '/class-grand-prix-standings.php';

require_once __DIR__ . '/class-public-results.php';

require_once __DIR__ . '/class-event-date.php';

/**
 * Grand Prix series management
 */
class GrandPrix {
    /**
     * Grand Prix table
     */
    private string $series_table {
        get {
            global $wpdb;
            return $wpdb->prefix . 'pausatf_grand_prix_series';
        }
    }
    private string $standings_table {
        get {
            global $wpdb;
            return $wpdb->prefix . 'pausatf_grand_prix_standings';
        }
    }

    /** Option holding the GP schema revision, so upgrades run without a version bump. */
    public const SCHEMA_OPTION = 'pausatf_results_gp_schema';
    public const SCHEMA = 3;

    public static function instance(): self {
        static $instance = null;
        return $instance ??= new self();
    }

    public function __construct() {
        add_shortcode('pausatf_grand_prix', [$this, 'shortcode_standings']);
        // Importers fire pausatf_results_imported; pausatf_result_imported stays for sites that fire it themselves.
        add_action('pausatf_results_imported', [$this, 'update_standings_for_event'], 10, 2);
        add_action('pausatf_result_corrected', [$this, 'update_standings_for_event'], 10, 2);
        add_action('pausatf_result_imported', [$this, 'update_standings_for_event'], 10, 2);
        add_action('pausatf_results_deleted', [$this, 'update_standings_for_event'], 10, 2);
        // Also fires when a scheduled event publishes and when only the password changes.
        add_action('wp_after_insert_post', [$this, 'on_event_saved'], 10, 4);
        // Series membership is removed during deletion, so it is read before and scored after.
        add_action('before_delete_post', [$this, 'on_before_event_deleted'], 10, 1);
        add_action('after_delete_post', [$this, 'on_event_deleted'], 10, 1);
        add_action('admin_init', [self::class, 'maybe_upgrade']);
    }

    /** Apply schema changes on sites that upgraded the plugin without reactivating it. */
    public static function maybe_upgrade(): void {
        if ((int) get_option(self::SCHEMA_OPTION, 0) < self::SCHEMA) {
            self::create_tables();
        }
    }

    /**
     * Create Grand Prix tables
     */
    public static function create_tables(): bool {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        // Series configuration table
        $series_table = $wpdb->prefix . 'pausatf_grand_prix_series';
        $sql_series = "CREATE TABLE {$series_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            slug varchar(100) NOT NULL,
            season_year int NOT NULL,
            description text DEFAULT NULL,
            scoring_system enum('place','time','age_graded','custom') DEFAULT 'place',
            place_points text DEFAULT NULL,
            min_races int DEFAULT 0,
            max_races int DEFAULT NULL,
            drop_worst int DEFAULT 0,
            bonus_points text DEFAULT NULL,
            divisions text DEFAULT NULL,
            ruleset varchar(32) DEFAULT NULL,
            series_part varchar(10) DEFAULT NULL,
            scheduled_races int unsigned DEFAULT NULL,
            status enum('active','completed','archived') DEFAULT 'active',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY slug_year (slug, season_year),
            KEY season (season_year),
            KEY status (status)
        ) {$charset_collate};";

        // Series events mapping
        $events_table = $wpdb->prefix . 'pausatf_grand_prix_events';
        $sql_events = "CREATE TABLE {$events_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            series_id bigint(20) unsigned NOT NULL,
            event_id bigint(20) unsigned NOT NULL,
            event_order int DEFAULT 0,
            multiplier decimal(3,2) DEFAULT 1.00,
            is_required tinyint(1) DEFAULT 0,
            team_multiplier decimal(3,2) DEFAULT NULL,
            is_championship tinyint(1) DEFAULT 0,
            distance_m int unsigned DEFAULT NULL,
            team_only tinyint(1) DEFAULT 0,
            is_duration tinyint(1) DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY series_event (series_id, event_id),
            KEY series_id (series_id),
            KEY event_id (event_id)
        ) {$charset_collate};";

        // Standings table
        $standings_table = $wpdb->prefix . 'pausatf_grand_prix_standings';
        $sql_standings = "CREATE TABLE {$standings_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            series_id bigint(20) unsigned NOT NULL,
            athlete_id bigint(20) unsigned DEFAULT NULL,
            athlete_name varchar(255) NOT NULL,
            athlete_key varchar(191) NOT NULL DEFAULT '',
            entry_type varchar(20) NOT NULL DEFAULT 'individual',
            standing_type varchar(20) NOT NULL DEFAULT 'division',
            verified tinyint(1) NOT NULL DEFAULT 0,
            division varchar(50) DEFAULT 'OPEN',
            gender enum('M','F','X') NOT NULL,
            total_points decimal(10,2) DEFAULT 0,
            races_completed int DEFAULT 0,
            rank_position int DEFAULT NULL,
            results_data text DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY series_entry (series_id, entry_type, standing_type, division, gender),
            KEY series_division (series_id, division, gender),
            KEY rank_position (rank_position)
        ) {$charset_collate};";

        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        dbDelta($sql_series);
        dbDelta($sql_events);
        dbDelta($sql_standings);

        foreach ([
            $series_table => ['ruleset', 'series_part', 'scheduled_races'],
            $events_table => ['team_multiplier', 'distance_m', 'is_championship', 'team_only', 'is_duration'],
            $standings_table => ['athlete_key', 'entry_type', 'standing_type', 'verified'],
        ] as $created_table => $required) {
            $columns = $wpdb->get_col("SHOW COLUMNS FROM `{$created_table}`");
            if ($wpdb->last_error !== '' || !$columns || array_diff($required, $columns)) {
                return false;
            }
        }

        // The old unique key on printed name merged homonyms and blocks the same athlete in a
        // division and an age+ standing. dbDelta never drops indexes, so drop it here.
        // Only the index goes; standings rows are untouched.
        $old_index = $wpdb->get_var($wpdb->prepare(
            "SHOW INDEX FROM {$standings_table} WHERE Key_name = %s",
            'series_athlete'
        ));
        if ($old_index !== null && $wpdb->query("ALTER TABLE {$standings_table} DROP INDEX series_athlete") === false) {
            return false;
        }

        update_option(self::SCHEMA_OPTION, self::SCHEMA);
        return true;
    }

    /**
     * Create a new Grand Prix series
     *
     * @param array $data Series configuration. `ruleset` is required: without one a new series
     *        would silently score on the superseded place table.
     * @return int|false Series ID or false
     */
    public function create_series(array $data): int|false {
        global $wpdb;

        $defaults = GrandPrixScoring::series_defaults();

        $data = array_merge($defaults, $data);

        if (empty($data['name']) || GrandPrixRules::get((string) ($data['ruleset'] ?? '')) === null) {
            return false;
        }

        if (empty($data['slug'])) {
            $data['slug'] = sanitize_title($data['name']);
        }

        $result = $wpdb->insert($this->series_table, $data);

        return $result ? $wpdb->insert_id : false;
    }

    /**
     * Add event to series
     *
     * @param int $series_id Series ID
     * @param int $event_id Event post ID
     * @param array $options Event options
     * @return bool Success
     */
    public function add_event_to_series(int $series_id, int $event_id, array $options = []): bool {
        if ($series_id <= 0 || $event_id <= 0) {
            return false;
        }

        $series = $this->get_series($series_id);
        if (!$series || get_post_type($event_id) !== 'pausatf_event') {
            return false;
        }

        global $wpdb;
        $events_table = $wpdb->prefix . 'pausatf_grand_prix_events';

        $distance_m = isset($options['distance_m']) ? (int) $options['distance_m'] : null;
        $part = $options['series_part'] ?? ($distance_m !== null ? ($series['series_part'] ?? null) : null);
        $team_only = !empty($options['team_only']);
        if (($series['ruleset'] ?? null) === GrandPrixRules::ROAD && !$team_only
            && $distance_m !== null && !empty($part) && GrandPrixRules::road_series_part($distance_m) !== $part) {
            return false; // A Short series race is 10K or shorter; a Long series race 12K or longer.
        }

        $data = [
            'series_id' => $series_id,
            'event_id' => $event_id,
            'event_order' => $options['order'] ?? 0,
            'multiplier' => $options['multiplier'] ?? 1.0,
            'is_required' => $options['required'] ?? 0,
            'team_multiplier' => $options['team_multiplier'] ?? null,
            'is_championship' => !empty($options['championship']) ? 1 : 0,
            'distance_m' => $distance_m,
            'team_only' => $team_only ? 1 : 0,
            'is_duration' => !empty($options['duration']) ? 1 : 0,
        ];

        return (bool) $wpdb->insert($events_table, $data);
    }

    /** `wp pausatf-results grand-prix create|add-event|calculate`. */
    public static function register_cli(): void {
        if (!defined('WP_CLI') || !WP_CLI || !class_exists('\WP_CLI')) {
            return;
        }
        \WP_CLI::add_command('pausatf-results grand-prix create', static function (array $args, array $options): void {
            $name = trim((string) ($options['name'] ?? ''));
            $year = (int) ($options['year'] ?? 0);
            $ruleset = (string) ($options['ruleset'] ?? '');
            if ($name === '' || $year <= 0 || $ruleset === '') {
                \WP_CLI::error('Pass --name, --year and --ruleset.');
            }
            if (GrandPrixRules::get($ruleset) === null) {
                \WP_CLI::error("Unknown rule set: {$ruleset}");
            }
            $races = $options['races'] ?? null;
            if ($races !== null && (!ctype_digit((string) $races) || (int) $races < 1)) {
                \WP_CLI::error('--races must be a positive whole number.');
            }
            self::maybe_upgrade();
            $id = self::instance()->create_series([
                'name' => $name,
                'season_year' => $year,
                'slug' => (string) ($options['slug'] ?? ''),
                'ruleset' => $ruleset,
                'series_part' => $options['series-part'] ?? null,
                'scheduled_races' => $races === null ? null : (int) $races,
            ]);
            if ($id === false) {
                \WP_CLI::error('The series was not created. A slug can be used once per season.');
            }
            \WP_CLI::success("Created series {$id}.");
        });
        \WP_CLI::add_command('pausatf-results grand-prix add-event', static function (array $args, array $options): void {
            $settings = [];
            foreach (['order' => 'order', 'multiplier' => 'multiplier', 'team-multiplier' => 'team_multiplier', 'distance-m' => 'distance_m'] as $flag => $key) {
                if (isset($options[$flag])) {
                    if (!is_numeric($options[$flag]) || $options[$flag] < 0) {
                        \WP_CLI::error("--{$flag} must be a number.");
                    }
                    $settings[$key] = $options[$flag];
                }
            }
            $settings['championship'] = !empty($options['championship']);
            $settings['team_only'] = !empty($options['team-only']);
            $settings['duration'] = !empty($options['duration']);
            self::maybe_upgrade();
            if (!self::instance()->add_event_to_series((int) ($args[0] ?? 0), (int) ($args[1] ?? 0), $settings)) {
                \WP_CLI::error('The event was not added. Check both IDs and, for a road Short or Long series, the distance.');
            }
            \WP_CLI::success('Added the event. Run grand-prix calculate to update standings.');
        });
        \WP_CLI::add_command('pausatf-results grand-prix calculate', static function (array $args): void {
            $series_id = (int) ($args[0] ?? 0);
            self::maybe_upgrade();
            if (self::instance()->get_series($series_id) === null) {
                \WP_CLI::error('Series not found.');
            }
            $stored = self::instance()->calculate_standings($series_id);
            if ($stored === false) {
                \WP_CLI::error('Standings could not be saved. The previous ones are unchanged.');
            }
            \WP_CLI::success(sprintf('Stored %d standing rows.', $stored));
        });
    }

    /**
     * Get series by ID or slug. Without a year, a slug means the latest season that has it.
     */
    public function get_series($identifier, ?int $year = null): ?array {
        global $wpdb;

        if (is_numeric($identifier)) {
            $series = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->series_table} WHERE id = %d",
                $identifier
            ), ARRAY_A);
        } else {
            $series = $wpdb->get_row($year === null
                ? $wpdb->prepare("SELECT * FROM {$this->series_table} WHERE slug = %s ORDER BY season_year DESC LIMIT 1", $identifier)
                : $wpdb->prepare("SELECT * FROM {$this->series_table} WHERE slug = %s AND season_year = %d", $identifier, $year), ARRAY_A);
        }

        if ($series) {
            $series['place_points'] = json_decode($series['place_points'], true);
            $series['bonus_points'] = json_decode($series['bonus_points'], true);
            $series['divisions'] = json_decode($series['divisions'], true);
        }

        return $series;
    }

    /**
     * Get events in a series
     */
    public function get_series_events(int $series_id): array {
        global $wpdb;
        $events_table = $wpdb->prefix . 'pausatf_grand_prix_events';

        return $wpdb->get_results($wpdb->prepare(
            "SELECT gpe.*, p.post_title as event_name, " . EventDate::sql_expr('pm') . " as event_date
             FROM {$events_table} gpe
             INNER JOIN {$wpdb->posts} p ON gpe.event_id = p.ID
             " . EventDate::sql_join('p.ID', 'pm') . "
             WHERE gpe.series_id = %d AND " . PublicResults::PUBLIC_EVENT . "
             ORDER BY gpe.event_order, " . EventDate::sql_expr('pm'),
            $series_id
        ), ARRAY_A);
    }

    /**
     * Calculate points for a place
     */
    public function calculate_place_points(int $place, array $series): float {
        // PA scores nothing beyond the last listed place.
        return GrandPrixScoring::points_for_place($place, $series['place_points'] ?? []);
    }

    /**
     * Calculate standings for a series. The road Short and Long series of a season share one
     * team table, so calculating either one recalculates both.
     *
     * @param int $series_id Series ID
     * @return int|false Rows stored for this series, false when the old ones were kept.
     */
    public function calculate_standings(int $series_id): int|false {
        $series = $this->get_series($series_id);
        if (!$series) {
            return 0;
        }
        $stored = $this->store_standings($series);
        foreach ($this->road_sibling_ids($series) as $sibling_id) {
            $sibling = $sibling_id === $series_id ? null : $this->get_series($sibling_id);
            if ($sibling && $this->store_standings($sibling) === false) {
                $stored = false;
            }
        }
        return $stored;
    }

    /**
     * Series that share a road team table: LDR 12.3 and the published team standings cover
     * every team-scored road event, while individuals are split Short and Long.
     *
     * @param array<string, mixed> $series
     * @return list<int> Includes the series itself; empty when it shares nothing.
     */
    private function road_sibling_ids(array $series): array {
        global $wpdb;
        if (($series['ruleset'] ?? null) !== GrandPrixRules::ROAD || empty($series['series_part'])) {
            return [];
        }
        return array_values(array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$this->series_table}
             WHERE ruleset = %s AND season_year = %d AND series_part IN ('short', 'long') ORDER BY id",
            GrandPrixRules::ROAD,
            (int) $series['season_year']
        ))));
    }

    /**
     * @param list<int|string> $event_ids
     * @return list<array<string, mixed>>
     */
    private function series_results(array $event_ids): array {
        global $wpdb;
        if (empty($event_ids)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($event_ids), '%d'));
        $sql = "SELECT r.*, p.post_title as event_name
                FROM {$wpdb->prefix}pausatf_results r
                " . PublicResults::event_join() . "
                WHERE r.event_id IN ({$placeholders})
                ORDER BY r.athlete_name, r.event_id";
        return $wpdb->get_results($wpdb->prepare($sql, ...$event_ids), ARRAY_A);
    }

    /**
     * The combined road team rows across sibling series.
     *
     * @param array<string, mixed> $rules
     * @param list<int> $series_ids
     * @return list<array<string, mixed>>
     */
    private function road_team_rows(array $rules, array $series_ids, int $season_year): array {
        $events = [];
        $scheduled = 0;
        $any_scheduled = false;
        $links = 0;
        foreach ($series_ids as $id) {
            $linked = $this->get_series_events($id);
            $count = (int) ($this->get_series($id)['scheduled_races'] ?? 0);
            $any_scheduled = $any_scheduled || $count > 0;
            $scheduled += $count > 0 ? $count : count($linked);
            $links += count($linked);
            foreach ($linked as $event) {
                $events[(int) $event['event_id']] ??= $event;
            }
        }
        $rows = GrandPrixStandings::compute($rules, array_values($events), $this->series_results(array_keys($events)),
            // A race linked to both series, such as a relay, is one race.
            $season_year, $any_scheduled ? $scheduled - ($links - count($events)) : null);
        return array_values(array_filter($rows, static fn(array $row): bool => $row['entry_type'] === 'team'));
    }

    /**
     * @param array<string, mixed> $series
     * @return int|false Rows stored, false when the old ones were kept.
     */
    private function store_standings(array $series): int|false {
        $series_id = (int) $series['id'];

        // Get all events in series
        $events = $this->get_series_events($series_id);
        $event_ids = array_column($events, 'event_id');
        $event_multipliers = array_column($events, 'multiplier', 'event_id');

        $rules = GrandPrixRules::get((string) ($series['ruleset'] ?? ''));
        $siblings = $this->road_sibling_ids($series);

        if (empty($event_ids) && !$siblings) {
            // Every event may have been withdrawn since the last calculation.
            return $this->replace_standings($series_id, []);
        }

        // Get all results for series events
        $results = $this->series_results($event_ids);

        if ($rules !== null) {
            $season_year = (int) ($series['season_year'] ?? gmdate('Y'));
            $scheduled = empty($series['scheduled_races']) ? null : (int) $series['scheduled_races'];
            $rows = GrandPrixStandings::compute($rules, $events, $results, $season_year, $scheduled);
            if ($siblings) {
                $rows = array_merge(
                    array_values(array_filter($rows, static fn(array $row): bool => $row['entry_type'] !== 'team')),
                    $this->road_team_rows($rules, $siblings, $season_year)
                );
            }
            return $this->replace_standings($series_id, array_map(self::rule_row(...), $rows));
        }

        // Group results by athlete
        $athletes = [];
        foreach ($results as $result) {
            if (!GrandPrixScoring::is_finisher($result)) {
                continue;
            }
            $gender = GrandPrixScoring::resolve_gender($result['sex'] ?? null, $result['division'] ?? null);
            // Same person across events by the site archive's identity, not by printed name.
            $identity = AthleteIdentity::resolve((string) $result['athlete_name'], isset($result['athlete_id']) ? (int) $result['athlete_id'] : null);
            $key = $identity['key'] . '|' . ($result['division'] ?? 'OPEN') . '|' . $gender;
            if (!isset($athletes[$key])) {
                $athletes[$key] = [
                    'name' => $result['athlete_name'],
                    'identity' => $identity,
                    'athlete_id' => $result['athlete_id'],
                    'division' => $result['division'] ?? 'OPEN',
                    'gender' => $gender,
                    'results' => [],
                    'total_points' => 0,
                    'races_completed' => 0,
                    'verified' => $identity['verified'],
                ];
            }
            // Verified needs both a settled identity and a known membership, as under a rule set.
            $athletes[$key]['verified'] = $athletes[$key]['verified'] && GPEligibility::member($result)['verified'];

            $multiplier = $event_multipliers[$result['event_id']] ?? 1.0;
            $points = $this->calculate_place_points($result['place'] ?? 0, $series) * $multiplier;

            // Add bonus points
            $bonus = 0;
            // Could check for PR, records, etc.

            $athletes[$key]['results'][] = [
                'event_id' => $result['event_id'],
                'event_name' => $result['event_name'],
                'place' => $result['place'],
                'points' => $points,
                'bonus' => $bonus,
                'time' => $result['time_display'],
            ];
        }

        // Calculate totals with drop rules
        foreach ($athletes as &$athlete) {
            $points_list = array_column($athlete['results'], 'points');

            // Sort descending and drop worst
            rsort($points_list);

            if ($series['drop_worst'] > 0 && count($points_list) > max((int) $series['drop_worst'], (int) $series['min_races'])) {
                $points_list = array_slice($points_list, 0, -$series['drop_worst']);
            }

            // Apply max races limit
            if ($series['max_races'] && count($points_list) > $series['max_races']) {
                $points_list = array_slice($points_list, 0, $series['max_races']);
            }

            $athlete['total_points'] = array_sum($points_list);
            $athlete['races_completed'] = count($athlete['results']);
        }
        // Break the reference: a later foreach over $athlete would otherwise overwrite the last athlete.
        unset($athlete);

        // Insert new standings by division
        $divisions = $series['divisions'] ?? ['OPEN'];
        $rows = [];

        foreach ($divisions as $division) {
            // 'X' holds results whose sex is neither recorded nor printed in the division.
            foreach (['M', 'F', 'X'] as $gender) {
                $division_athletes = array_values(array_filter($athletes, function ($a) use ($division, $gender, $series) {
                    return $a['division'] === $division && $a['gender'] === $gender
                        && $a['races_completed'] >= (int) $series['min_races'];
                }));

                usort($division_athletes, fn($a, $b) => $b['total_points'] <=> $a['total_points']);
                $ranks = GrandPrixScoring::competition_ranks(array_column($division_athletes, 'total_points'));

                foreach ($division_athletes as $index => $athlete) {
                    $rows[] = [
                        'athlete_id' => $athlete['athlete_id'],
                        'athlete_name' => $athlete['name'],
                        'athlete_key' => $athlete['identity']['key'],
                        'verified' => $athlete['verified'] ? 1 : 0,
                        'division' => $division,
                        'gender' => $gender,
                        'total_points' => $athlete['total_points'],
                        'races_completed' => $athlete['races_completed'],
                        'rank_position' => $ranks[$index],
                        'results_data' => json_encode($athlete['results']),
                    ];
                }
            }
        }

        return $this->replace_standings($series_id, $rows);
    }

    /**
     * @param array<string, mixed> $row A GrandPrixStandings::compute() row.
     * @return array<string, mixed>
     */
    private static function rule_row(array $row): array {
        return [
            'athlete_id' => $row['athlete_id'],
            'athlete_name' => $row['name'],
            'athlete_key' => $row['key'],
            'entry_type' => $row['entry_type'],
            'standing_type' => $row['standing_type'],
            'verified' => $row['verified'] ? 1 : 0,
            'division' => $row['division'],
            'gender' => $row['gender'],
            'total_points' => $row['total_points'],
            'races_completed' => $row['races_completed'],
            'rank_position' => $row['rank_position'],
            'results_data' => json_encode($row['races']),
        ];
    }

    /**
     * Swap a series' stored standings in one transaction, so a failed write keeps the old ones.
     *
     * @param list<array<string, mixed>> $rows
     * @return int|false Rows stored, false when the old ones were kept.
     */
    private function replace_standings(int $series_id, array $rows): int|false {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        if ($wpdb->delete($this->standings_table, ['series_id' => $series_id]) === false) {
            $wpdb->query('ROLLBACK');
            return false;
        }
        foreach ($rows as $row) {
            if (!$wpdb->insert($this->standings_table, ['series_id' => $series_id] + $row)) {
                $wpdb->query('ROLLBACK');
                return false;
            }
        }
        $wpdb->query('COMMIT');
        return count($rows);
    }

    /**
     * Get standings for a series
     *
     * @param int $series_id Series ID
     * @param array $filters Optional filters
     * @return array Standings
     */
    public function get_standings(int $series_id, array $filters = []): array {
        global $wpdb;

        $where = ['series_id = %d'];
        $params = [$series_id];

        // Division standings by default; 'age_plus' and 'team' select the others.
        $type = $filters['type'] ?? 'division';
        if ($type === 'team') {
            $where[] = 'entry_type = %s';
            $params[] = 'team';
        } else {
            $where[] = 'entry_type = %s AND standing_type = %s';
            $params[] = 'individual';
            $params[] = $type === 'age_plus' ? 'age_plus' : 'division';
        }

        if (!empty($filters['division'])) {
            $where[] = 'division = %s';
            $params[] = $filters['division'];
        }

        if (!empty($filters['gender'])) {
            $where[] = 'gender = %s';
            $params[] = $filters['gender'];
        }

        $limit = $filters['limit'] ?? 100;
        $params[] = $limit;

        $where_sql = implode(' AND ', $where);

        $standings = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->standings_table}
             WHERE {$where_sql}
             ORDER BY division, gender, rank_position
             LIMIT %d",
            ...$params
        ), ARRAY_A);

        foreach ($standings as &$standing) {
            $standing['results_data'] = json_decode($standing['results_data'], true);
        }

        return $standings;
    }

    /**
     * Update standings when new results are imported
     */
    public function update_standings_for_event(int $event_id, int $results_count): void {
        global $wpdb;
        $events_table = $wpdb->prefix . 'pausatf_grand_prix_events';

        // Find series containing this event
        $series_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT series_id FROM {$events_table} WHERE event_id = %d",
            $event_id
        ));

        foreach ($series_ids as $series_id) {
            $this->calculate_standings((int) $series_id);
        }
    }

    /** @var array<int, list<int>> Series of events being deleted, keyed by event. */
    private array $deleting = [];

    public function on_before_event_deleted(int $post_id): void {
        global $wpdb;
        if (get_post_type($post_id) !== 'pausatf_event') {
            return;
        }
        $this->deleting[$post_id] = array_values(array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT series_id FROM {$wpdb->prefix}pausatf_grand_prix_events WHERE event_id = %d",
            $post_id
        ))));
    }

    public function on_event_deleted(int $post_id): void {
        foreach ($this->deleting[$post_id] ?? [] as $series_id) {
            $this->calculate_standings($series_id);
        }
        unset($this->deleting[$post_id]);
    }

    /** A withdrawn, protected or newly published event changes what its series may show. */
    public function on_event_saved(int $post_id, \WP_Post $post, bool $update, ?\WP_Post $before): void {
        if ($post->post_type !== 'pausatf_event'
            || PublicResults::is_public($post) === ($before !== null && PublicResults::is_public($before))) {
            return;
        }
        $this->update_standings_for_event($post_id, 0);
    }

    /**
     * Shortcode for Grand Prix standings
     */
    public function shortcode_standings(array $atts): string {
        $atts = shortcode_atts([
            'series' => '',
            'year' => '',
            'division' => '',
            'gender' => '',
            'type' => 'division',
            'limit' => 50,
        ], $atts);

        if (empty($atts['series'])) {
            return '<p>' . esc_html(__('Please specify a series.', 'pausatf-results')) . '</p>';
        }

        $series = $this->get_series($atts['series'], $atts['year'] === '' ? null : (int) $atts['year']);
        if (!$series) {
            return '<p>' . esc_html(__('Series not found.', 'pausatf-results')) . '</p>';
        }

        $standings = $this->get_standings($series['id'], [
            'division' => $atts['division'],
            'gender' => $atts['gender'],
            'type' => $atts['type'],
            'limit' => (int) $atts['limit'],
        ]);

        $events = $this->get_series_events($series['id']);

        ob_start();
        ?>
        <div class="pausatf-grand-prix">
            <h2><?php echo esc_html($series['name']); ?> - <?php echo esc_html($series['season_year']); ?></h2>

            <?php if ($series['description']): ?>
                <p class="series-description"><?php echo esc_html($series['description']); ?></p>
            <?php endif; ?>

            <div class="series-info">
                <span><?php echo esc_html(__('Events:', 'pausatf-results')); ?> <?php echo esc_html((string) count($events)); ?></span>
                <span><?php echo esc_html(__('Min Races:', 'pausatf-results')); ?> <?php echo esc_html($series['min_races']); ?></span>
                <?php if ($series['drop_worst']): ?>
                    <span><?php echo esc_html(__('Drop Worst:', 'pausatf-results')); ?> <?php echo esc_html($series['drop_worst']); ?></span>
                <?php endif; ?>
            </div>

            <?php if (empty($standings)): ?>
                <p><?php echo esc_html(__('No standings available yet.', 'pausatf-results')); ?></p>
            <?php else: ?>
                <?php
                // Group by division
                $by_division = [];
                foreach ($standings as $standing) {
                    $key = $standing['gender'] . '_' . $standing['division'];
                    $by_division[$key][] = $standing;
                }
                ?>

                <?php foreach ($by_division as $key => $division_standings): ?>
                    <?php
                    $first = $division_standings[0];
                    $label = trim(self::sex_label((string) $first['gender'], (string) $first['division']) . ' ' . $first['division']);
                    ?>
                    <div class="division-standings">
                        <h3><?php echo esc_html($label); ?></h3>
                        <table class="standings-table">
                            <thead>
                                <tr>
                                    <th scope="col"><?php echo esc_html(__('Rank', 'pausatf-results')); ?></th>
                                    <th scope="col"><?php echo esc_html(__('Athlete', 'pausatf-results')); ?></th>
                                    <th scope="col"><?php echo esc_html(__('Races', 'pausatf-results')); ?></th>
                                    <th scope="col"><?php echo esc_html(__('Points', 'pausatf-results')); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($division_standings as $standing): ?>
                                    <tr>
                                        <th scope="row"><?php echo esc_html($standing['rank_position']); ?></th>
                                        <td>
                                            <?php if ($standing['athlete_id']): ?>
                                                <a href="<?php echo get_permalink($standing['athlete_id']); ?>">
                                                    <?php echo esc_html($standing['athlete_name']); ?>
                                                </a>
                                            <?php else: ?>
                                                <?php echo esc_html($standing['athlete_name']); ?>
                                            <?php endif; ?>
                                            <?php if (empty($standing['verified'])): ?>
                                                <span class="provisional"><?php echo esc_html(__('(provisional)', 'pausatf-results')); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo esc_html($standing['races_completed']); ?></td>
                                        <td><strong><?php echo number_format($standing['total_points'], 1); ?></strong></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endforeach; ?>
                <?php if (array_filter($standings, static fn($standing) => empty($standing['verified']))): ?>
                    <p class="standings-note"><?php echo esc_html(__('Provisional: membership or identity has not been verified.', 'pausatf-results')); ?></p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /** Heading word for a standings group's sex. X rows have no listed sex and are not called Men. */
    public static function sex_label(string $gender, string $division = ''): string {
        return match (true) {
            $gender === 'M' => __('Men', 'pausatf-results'),
            $gender === 'F' => __('Women', 'pausatf-results'),
            $division === 'OVERALL' || $division === 'MIXED' => '',
            default => __('Sex not listed', 'pausatf-results'),
        };
    }

    /**
     * Get active series
     */
    public function get_active_series(?int $year = null): array {
        global $wpdb;

        $year = $year ?? (int) date('Y');

        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->series_table}
             WHERE season_year = %d AND status = 'active'
             ORDER BY name",
            $year
        ), ARRAY_A);
    }
}

// Initialize
GrandPrix::instance();
GrandPrix::register_cli();
