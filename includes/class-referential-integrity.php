<?php
/**
 * Referential integrity cleanup for deleted WordPress posts and users.
 *
 * @package PAUSATF\Results
 */

declare(strict_types=1);

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-event-summary-cache.php';

final class ReferentialIntegrity {
    /**
     * Multisite claim owners captured in before_delete_post before core deletes postmeta.
     *
     * @var array<int, array<int, array<int, true>>>
     */
    private static array $multisite_athlete_owners = [];

    public static function register(): void {
        add_action('before_delete_post', [self::class, 'on_before_delete_post'], 10, 2);
        add_action('delete_post', [self::class, 'on_delete_post'], 10, 2);
        add_action('deleted_user', [self::class, 'on_deleted_user'], 10, 1);
    }

    public static function on_before_delete_post(int $post_id, ?object $post = null): void {
        if ($post_id <= 0 || !self::is_multisite_active()) {
            return;
        }

        if (self::resolve_post_type($post_id, $post) !== 'pausatf_athlete') {
            return;
        }

        $blog_id = function_exists('get_current_blog_id') ? get_current_blog_id() : 1;
        self::$multisite_athlete_owners[$blog_id][$post_id] = self::read_athlete_claim_owners($post_id);
    }

    public static function on_delete_post(int $post_id, ?object $post = null): void {
        if ($post_id <= 0) {
            return;
        }

        $post_type = self::resolve_post_type($post_id, $post);

        if ($post_type === 'pausatf_event') {
            self::clean_deleted_event($post_id);
        } elseif ($post_type === 'pausatf_athlete') {
            self::clean_deleted_athlete($post_id);
        }
    }

    public static function on_deleted_user(int $user_id): void {
        if ($user_id <= 0) {
            return;
        }

        if (
            self::is_multisite_active()
            && function_exists('get_sites')
            && function_exists('switch_to_blog')
            && function_exists('restore_current_blog')
        ) {
            foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $blog_id) {
                switch_to_blog((int) $blog_id);
                try {
                    self::clean_deleted_user_on_current_site($user_id);
                } finally {
                    restore_current_blog();
                }
            }
            return;
        }

        self::clean_deleted_user_on_current_site($user_id);
    }

    private static function clean_deleted_user_on_current_site(int $user_id): void {
        global $wpdb;
        $target = (string) $user_id;
        $claims = $wpdb->get_results($wpdb->prepare(
            "SELECT pm.post_id, pm.meta_value
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE p.post_type = 'pausatf_athlete'
               AND pm.meta_key = '_pausatf_claimed_by'
               AND (pm.meta_value = %s OR pm.meta_value LIKE %s)",
            $target,
            '%' . $wpdb->esc_like($target) . '%'
        ), ARRAY_A);

        if (!is_array($claims)) {
            return;
        }

        $touched_athletes = [];
        foreach ($claims as $claim) {
            $raw = (string) ($claim['meta_value'] ?? '');
            if (filter_var(trim($raw), FILTER_VALIDATE_INT) !== $user_id) {
                continue;
            }
            $athlete_id = (int) ($claim['post_id'] ?? 0);
            if ($athlete_id <= 0) {
                continue;
            }
            if (!delete_post_meta($athlete_id, '_pausatf_claimed_by', wp_slash($raw))) {
                delete_post_meta($athlete_id, '_pausatf_claimed_by', $user_id);
            }
            $touched_athletes[$athlete_id] = true;
        }

        foreach (array_keys($touched_athletes) as $athlete_id) {
            wp_cache_delete($athlete_id, 'post_meta');
            // A lone claim timestamp without an owner blocks future profile claims.
            if (!get_post_meta($athlete_id, '_pausatf_claimed_by')) {
                delete_post_meta($athlete_id, '_pausatf_claimed_at');
            }
            if (function_exists('clean_post_cache')) {
                clean_post_cache($athlete_id);
            }
        }
    }

    private static function clean_deleted_event(int $event_id): void {
        global $wpdb;

        $existing_tables = self::plugin_tables();

        $gp_events_table = $wpdb->prefix . 'pausatf_grand_prix_events';
        if (isset($existing_tables[$gp_events_table])) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM `{$gp_events_table}` WHERE event_id = %d",
                $event_id
            ));
        }

        // pausatf_results.event_id is NOT NULL, so remove child result rows of a deleted event.
        $results_table = $wpdb->prefix . 'pausatf_results';
        if (isset($existing_tables[$results_table])) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM `{$results_table}` WHERE event_id = %d",
                $event_id
            ));
        }

        // pausatf_imports.event_id is nullable; retain import history while clearing the deleted post ID.
        $imports_table = $wpdb->prefix . 'pausatf_imports';
        if (isset($existing_tables[$imports_table]) && self::table_has_column($imports_table, 'event_id')) {
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$imports_table}` SET event_id = NULL WHERE event_id = %d",
                $event_id
            ));
        }

        EventSummaryCache::invalidate($event_id);
    }

    private static function clean_deleted_athlete(int $athlete_id): void {
        global $wpdb;

        $multisite = self::is_multisite_active();
        $allowed_users = null;
        if ($multisite) {
            $blog_id = function_exists('get_current_blog_id') ? get_current_blog_id() : 1;
            $captured = self::$multisite_athlete_owners[$blog_id][$athlete_id] ?? [];
            unset(self::$multisite_athlete_owners[$blog_id][$athlete_id]);
            if (empty(self::$multisite_athlete_owners[$blog_id])) {
                unset(self::$multisite_athlete_owners[$blog_id]);
            }
            // Shared multisite usermeta may hold the same post ID for a profile on another site.
            // Restrict shared usermeta cleanup to users who claimed this site's athlete profile.
            $allowed_users = $captured + self::read_athlete_claim_owners($athlete_id);
            if (!$allowed_users) {
                $allowed_users = [];
            }
        }

        $existing_tables = self::plugin_tables();
        foreach ([
            'pausatf_results',
            'pausatf_records',
            'pausatf_pending_records',
            'pausatf_grand_prix_standings',
            'pausatf_rankings',
        ] as $suffix) {
            $table = $wpdb->prefix . $suffix;
            if (isset($existing_tables[$table])) {
                $wpdb->query($wpdb->prepare(
                    "UPDATE `{$table}` SET athlete_id = NULL WHERE athlete_id = %d",
                    $athlete_id
                ));
            }
        }

        if ($allowed_users === []) {
            return;
        }

        $target = (string) $athlete_id;
        $links = $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, meta_value FROM {$wpdb->usermeta}
             WHERE meta_key = '_pausatf_athlete_id'
               AND (meta_value = %s OR meta_value LIKE %s)",
            $target,
            '%' . $wpdb->esc_like($target) . '%'
        ), ARRAY_A);

        if (!is_array($links)) {
            return;
        }

        foreach ($links as $link) {
            $raw = (string) ($link['meta_value'] ?? '');
            if (filter_var(trim($raw), FILTER_VALIDATE_INT) !== $athlete_id) {
                continue;
            }
            $user_id = (int) ($link['user_id'] ?? 0);
            if ($user_id <= 0 || ($allowed_users !== null && !isset($allowed_users[$user_id]))) {
                continue;
            }
            if (function_exists('delete_user_meta')) {
                if (!delete_user_meta($user_id, '_pausatf_athlete_id', wp_slash($raw))) {
                    delete_user_meta($user_id, '_pausatf_athlete_id', $athlete_id);
                }
            } else {
                $wpdb->query($wpdb->prepare(
                    "DELETE FROM {$wpdb->usermeta}
                     WHERE user_id = %d AND meta_key = '_pausatf_athlete_id' AND meta_value = %s",
                    $user_id,
                    $raw
                ));
            }
            wp_cache_delete($user_id, 'user_meta');
        }
    }

    private static function resolve_post_type(int $post_id, ?object $post): string {
        return is_object($post) && isset($post->post_type) && is_string($post->post_type)
            ? $post->post_type
            : (string) get_post_type($post_id);
    }

    private static function is_multisite_active(): bool {
        return function_exists('is_multisite') && is_multisite();
    }

    /** @return array<int, true> */
    private static function read_athlete_claim_owners(int $athlete_id): array {
        global $wpdb;
        $values = $wpdb->get_col($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta}
             WHERE post_id = %d AND meta_key = '_pausatf_claimed_by'",
            $athlete_id
        ));
        if (!is_array($values) || $wpdb->last_error !== '') {
            return [];
        }

        $owners = [];
        foreach ($values as $raw) {
            $owner = filter_var(trim((string) $raw), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (is_int($owner)) {
                $owners[$owner] = true;
            }
        }
        return $owners;
    }

    /** @return array<string, true> */
    private static function plugin_tables(): array {
        global $wpdb;
        $pattern = $wpdb->esc_like($wpdb->prefix . 'pausatf_') . '%';
        $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $pattern));
        if (!is_array($tables) || $wpdb->last_error !== '') {
            return [];
        }
        /** @var array<string, true> $found */
        $found = array_fill_keys(array_map('strval', $tables), true);
        return $found;
    }

    private static function table_has_column(string $table, string $column): bool {
        global $wpdb;
        $columns = $wpdb->get_col("SHOW COLUMNS FROM `{$table}`");
        return $wpdb->last_error === '' && is_array($columns) && in_array($column, $columns, true);
    }
}
