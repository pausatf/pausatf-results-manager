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

    /** Use alias r for result rows. Apply before grouping, sorting and paging. */
    public static function event_join(): string {
        global $wpdb;
        return "INNER JOIN {$wpdb->posts} p ON p.ID = r.event_id
            AND p.post_type = 'pausatf_event' AND p.post_status = 'publish' AND LENGTH(p.post_password) = 0";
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
