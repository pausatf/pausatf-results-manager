<?php
/** Shared rules for anonymous result reads. */

declare(strict_types=1);

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

final class PublicResults {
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

    public static function post(int $id, string $type = 'pausatf_event'): ?object {
        // In WordPress get_post(0) can return the current post.
        $post = $id > 0 ? get_post($id) : null;
        return $post && self::is_public($post, $type) ? $post : null;
    }

    private static function is_public(object $post, string $type): bool {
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
        return "INNER JOIN {$wpdb->posts} p ON p.ID = r.event_id
            AND p.post_type = 'pausatf_event' AND p.post_status = 'publish' AND LENGTH(p.post_password) = 0";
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
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return [$day, 'xsd:date'];
        }
        if (preg_match('/^[a-z]+ \d{1,2}, \d{4}$/iD', $day)) {
            $date = \DateTimeImmutable::createFromFormat('!F j, Y', $day);
            if ($date && !\DateTimeImmutable::getLastErrors() && $date->format('Y') !== '0000') {
                return [$date->format('Y-m-d'), 'xsd:date'];
            }
        }
        return [$day, null];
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
        $params[] = $limit;
        $params[] = $offset;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT r.* FROM {$wpdb->prefix}pausatf_results r "
            . self::event_join() . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY r.place, r.id LIMIT %d OFFSET %d',
            ...$params
        ), ARRAY_A);
        return self::project($rows);
    }
}
