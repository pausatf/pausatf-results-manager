<?php
/** Shared rules for anonymous result reads. */

declare(strict_types=1);

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

final class PublicResults {
    /** Finishing order. Legacy zero-place and NULL rows, such as DNF, come last. */
    public const PLACE_ORDER = 'r.place IS NULL OR r.place <= 0, r.place, r.id';

    /** Use alias p for the event post. */
    public const PUBLIC_EVENT = "p.post_type = 'pausatf_event' AND p.post_status = 'publish' AND LENGTH(p.post_password) = 0";

    // Older installations may not have sex or sex_listed until the next admin visit.
    private const FIELDS = [
        'id', 'event_id', 'athlete_id', 'athlete_name', 'sex', 'sex_listed', 'athlete_age',
        'place', 'division', 'division_place', 'time_seconds', 'time_display', 'points',
        'payout', 'club', 'bib', 'pace', 'created_at',
    ];

    /** @return list<array<string, mixed>> */
    public static function project(array $rows, bool $history = false): array {
        $fields = array_fill_keys(self::FIELDS, null);
        if ($history) {
            $fields += ['event_name' => null, 'event_date' => null];
        }
        foreach ($rows as &$row) {
            // Keep the legacy key but never expose the imported source data.
            $row = array_intersect_key($row, $fields) + $fields + ['raw_data' => null];
        }
        return $rows;
    }

    /** @return \WP_Post|null */
    public static function post(int $id, string $type = 'pausatf_event'): ?object {
        // In WordPress get_post(0) can return the current post.
        $post = $id > 0 ? get_post($id) : null;
        return is_object($post) && self::is_public($post, $type) ? $post : null;
    }

    public static function is_public(object $post, string $type = 'pausatf_event'): bool {
        return $post->post_type === $type && $post->post_status === 'publish' && $post->post_password === '';
    }

    /**
     * Recheck query results because some collations ignore trailing spaces.
     *
     * @param list<\WP_Post> $posts
     * @return list<\WP_Post>
     */
    public static function filter_posts(array $posts, string $type = 'pausatf_event'): array {
        return array_values(array_filter($posts, static fn($post) => self::is_public($post, $type)));
    }

    /** @param mixed $values All stored values of an ID field. */
    public static function unique_id(mixed $values): ?int {
        if (!is_array($values) || count($values) !== 1) {
            return null;
        }
        $value = reset($values);
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    /** Only a reciprocal link to an available profile grants dashboard access. */
    public static function linked_athlete(int $user_id): ?int {
        if ($user_id < 1) {
            return null;
        }
        $id = self::unique_id(get_user_meta($user_id, '_pausatf_athlete_id'));
        if (!$id || !self::post($id, 'pausatf_athlete')) {
            return null;
        }
        $owner = self::unique_id(get_post_meta($id, '_pausatf_claimed_by'));
        return $owner === $user_id ? $id : null;
    }

    /**
     * Fetch one extra group so paging needs no second count query.
     * The legacy GET form accepts single-character names. REST keeps its
     * two-character minimum. Club-only searches always require two.
     *
     * @return array{athletes:list<array<string,mixed>>,count:int,page:int,has_more:bool}|array{errors:array<string,string>}
     */
    public static function athlete_page(
        ?string $name,
        ?string $club,
        int $page,
        int $limit = 20,
        bool $legacy_form = false
    ): array {
        $errors = [];
        if ($page < 1 || $page > intdiv(PHP_INT_MAX, 500) || $limit < 1) {
            $errors['page'] = __('Invalid results page. Submit the search again to start on page one.', 'pausatf-results');
        }
        $name = self::search_term($name);
        $club = self::search_term($club);
        if ($name === null) {
            $errors['name'] = __('Enter an athlete name as text.', 'pausatf-results');
        } elseif (mb_strlen($name) > 255) {
            $errors['name'] = __('Use 255 characters or fewer for the athlete name.', 'pausatf-results');
        } elseif (!$legacy_form && $name !== '' && mb_strlen($name) < 2) {
            $errors['name'] = __('Enter at least two characters for the athlete name.', 'pausatf-results');
        }
        if ($club === null) {
            $errors['club'] = __('Enter a club name as text.', 'pausatf-results');
        } elseif (mb_strlen($club) > 100) {
            $errors['club'] = __('Use 100 characters or fewer for the club name.', 'pausatf-results');
        } elseif ($name === '' && mb_strlen($club) < 2) {
            $errors['club'] = __('Enter an athlete name or at least two characters of a club name.', 'pausatf-results');
        }
        if ($errors || $club === null || $name === null) {
            return ['errors' => $errors];
        }

        $limit = min($limit, 50);
        $results = (new AthleteDatabase(public_only: true))->search($name, $limit + 1, $club, ($page - 1) * $limit);
        return [
            'athletes' => array_slice($results, 0, $limit),
            'count' => min(count($results), $limit),
            'page' => $page,
            'has_more' => count($results) > $limit,
        ];
    }

    private static function search_term(?string $term): ?string {
        // Match browser trimming, including non-breaking and ideographic spaces.
        return $term === null ? null : preg_replace('/(?:\A[\s\x{FEFF}]+)|(?:[\s\x{FEFF}]+\z)/u', '', $term);
    }

    /** Use alias r for result rows. Apply before grouping, sorting and paging. */
    public static function event_join(): string {
        global $wpdb;
        return "INNER JOIN {$wpdb->posts} p ON p.ID = r.event_id AND " . self::PUBLIC_EVENT;
    }

    /** An empty page has no joined post to confirm visibility. Bypass stale post objects. */
    public static function event_is_public(int $id): bool {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$wpdb->posts} p WHERE p.ID = %d AND " . self::PUBLIC_EVENT,
            $id
        ));
    }

    /**
     * Site retains legacy migration counts even after a reset. Count live rows
     * by indexed event ID and recheck visibility in the same statement. A
     * public event with no finishers has zero rows. A withdrawn event is absent.
     *
     * @param list<int> $ids
     * @return array<int,int>
     */
    public static function event_counts(array $ids): array {
        global $wpdb;
        $counts = [];
        foreach (array_chunk(array_unique($ids), 250) as $batch) {
            $placeholders = implode(',', array_fill(0, count($batch), '%d'));
            $rows = self::select_rows(
                "SELECT p.ID AS event_id,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}pausatf_results r WHERE r.event_id = p.ID) AS total
                 FROM {$wpdb->posts} p WHERE p.ID IN ($placeholders) AND " . self::PUBLIC_EVENT,
                $batch
            );
            foreach ($rows as $row) {
                $counts[(int) $row['event_id']] = (int) $row['total'];
            }
        }
        return $counts;
    }

    /** @return list<\WP_Post> */
    public static function linked_posts(string $type): array {
        $posts = get_posts([
            'post_type' => $type,
            'posts_per_page' => -1,
            'post_status' => 'publish',
            'has_password' => false,
        ]);
        return self::filter_posts($posts, $type);
    }

    public static function linked_data_location(int $id): string {
        $location = get_post_meta($id, '_pausatf_event_location', true);
        if (!is_string($location) || trim($location) === '') {
            $location = get_post_meta($id, '_event_location', true);
        }
        return is_string($location) ? $location : '';
    }

    /** Project only linked data fields. Keep the printed result if there is no public profile. */
    public static function linked_data_select(): string {
        global $wpdb;
        return "SELECT r.id, r.event_id, a.ID AS athlete_id, r.athlete_name, r.place, r.division,
                r.division_place, r.time_seconds, r.time_display, r.athlete_age, r.club, r.bib,
                r.points, r.pace, r.created_at
            FROM {$wpdb->prefix}pausatf_results r " . self::event_join() . "
            LEFT JOIN {$wpdb->posts} a ON a.ID = r.athlete_id
                AND a.post_type = 'pausatf_athlete' AND a.post_status = 'publish' AND LENGTH(a.post_password) = 0";
    }

    /** @return array{string, ?string} Calendar day and RDF datatype, or the original historical label. */
    public static function linked_data_date(int $id): array {
        $day = EventDate::get($id);
        if ($day === '') {
            $legacy = get_post_meta($id, '_event_date', true);
            $day = is_string($legacy) ? trim($legacy) : '';
        }
        $date = EventDate::calendar_day($day);
        return $date === '' ? [$day, null] : [$date, 'xsd:date'];
    }

    /** Preserve plain permalink routing when GET forms replace the query string. */
    public static function route_fields(): void {
        // WordPress uses page for a split post, separately from athlete_page.
        $page = filter_var($_GET['page'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($page !== false) {
            printf('<input type="hidden" name="page" value="%d">', $page);
        }
        foreach (['page_id', 'p', 'pagename', 'post_type', 'name', 'lang'] as $key) {
            $value = $_GET[$key] ?? '';
            if (is_string($value) && $value !== '') {
                printf('<input type="hidden" name="%s" value="%s">', esc_attr($key), esc_attr(wp_unslash($value)));
            }
        }
    }

    /** @return array{total:int,divisions:list<string>} */
    public static function table_summary(int $event_id, string $division): array {
        [$from, $params] = self::row_query($event_id, $division, '', '');
        $groups = self::select_rows(
            "SELECT r.division, COUNT(*) AS total $from GROUP BY r.division
                ORDER BY MIN(CASE WHEN r.place > 0 THEN r.place END) IS NULL,
                    MIN(CASE WHEN r.place > 0 THEN r.place END), MIN(r.id)",
            $params
        );
        $divisions = [];
        $total = 0;
        foreach ($groups as $group) {
            $total += (int) $group['total'];
            if (($group['division'] ?? '') !== '') {
                $divisions[] = (string) $group['division'];
            }
        }
        return ['total' => $total, 'divisions' => $divisions];
    }

    /**
     * Avoid reading original imports for tables. A stable row ID breaks ties on every page.
     *
     * @return list<array<string, mixed>>
     */
    public static function table_rows(
        int $event_id,
        string $division = '',
        string $search = '',
        int $limit = 500,
        int $offset = 0,
        string $sort = ''
    ): array {
        [$from, $params] = self::row_query($event_id, $division, $search, '');
        $column = match (ltrim($sort, '-')) {
            'place' => 'r.place',
            'name' => 'r.athlete_name',
            'points' => 'r.points',
            'time' => 'elapsed',
            default => '',
        };
        // Imported whole seconds can be rounded or truncated. Parse printed clock
        // values for sorting only, retaining the stored value when no clock exists.
        $elapsed = $column === 'elapsed' ? ",
            CASE WHEN TRIM(r.time_display) REGEXP '^[0-9]+(:[0-9]+){0,2}([.][0-9]+)?$' THEN
                CAST(SUBSTRING_INDEX(r.time_display, ':', -1) AS DECIMAL(32,12))
                + CASE WHEN INSTR(r.time_display, ':') > 0
                    THEN 60 * SUBSTRING_INDEX(SUBSTRING_INDEX(r.time_display, ':', -2), ':', 1) ELSE 0 END
                + CASE WHEN LENGTH(r.time_display) - LENGTH(REPLACE(r.time_display, ':', '')) = 2
                    THEN 3600 * SUBSTRING_INDEX(r.time_display, ':', 1) ELSE 0 END
            WHEN TRIM(COALESCE(r.time_display, '')) = '' AND r.time_seconds > 0 THEN r.time_seconds END AS elapsed" : '';
        $order = $sort === 'division' ? 'r.division, ' . self::PLACE_ORDER : self::PLACE_ORDER;
        if ($column !== '') {
            $direction = str_starts_with($sort, '-') ? 'DESC' : 'ASC';
            $order = "$column IS NULL, $column $direction, " . self::PLACE_ORDER;
        }
        $params[] = $limit;
        $params[] = $offset;
        $rows = self::select_rows(
            "SELECT r.place, r.athlete_name, r.athlete_age, r.division, r.time_display, r.time_seconds, r.points, r.club $elapsed
             $from ORDER BY $order LIMIT %d OFFSET %d",
            $params
        );
        return self::display_times($rows);
    }

    /**
     * Retain printed clocks, including fractional marks and non-finishes.
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function display_times(array $rows, bool $keep_seconds = false): array {
        foreach ($rows as &$row) {
            $seconds = (int) ($row['time_seconds'] ?? 0);
            if (trim((string) ($row['time_display'] ?? '')) === '' && $seconds > 0) {
                $row['time_display'] = sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
            }
            if (!$keep_seconds) {
                unset($row['time_seconds'], $row['elapsed']);
            }
        }
        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public static function rows(
        int $event_id,
        string $division = '',
        string $search = '',
        string $club = '',
        int $limit = 500,
        int $offset = 0
    ): array {
        [$from, $params] = self::row_query($event_id, $division, $search, $club);
        $params[] = $limit;
        $params[] = $offset;
        $rows = self::select_rows(
            "SELECT r.* $from ORDER BY " . self::PLACE_ORDER . ' LIMIT %d OFFSET %d',
            $params
        );
        return self::project($rows);
    }

    /**
     * @param list<int|string> $params
     * @return list<array<string,mixed>>
     */
    private static function select_rows(string $sql, array $params): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);
    }

    /** @return array{string, list<int|string>} */
    private static function row_query(int $event_id, string $division, string $search, string $club): array {
        global $wpdb;

        $where = ['r.event_id = %d'];
        $params = [$event_id];
        if ($division !== '') {
            $where[] = 'r.division = %s';
            $params[] = $division;
        }
        if ($search !== '') {
            $where[] = '(r.athlete_name LIKE %s OR r.club LIKE %s)';
            $like = '%' . $wpdb->esc_like($search) . '%';
            $params[] = $like;
            $params[] = $like;
        }
        if ($club !== '') {
            $where[] = 'r.club LIKE %s';
            $params[] = '%' . $wpdb->esc_like($club) . '%';
        }
        $from = "FROM {$wpdb->prefix}pausatf_results r " . self::event_join() . ' WHERE ' . implode(' AND ', $where);
        return [$from, $params];
    }
}
