<?php
/** Reset the plugin's tables and WordPress posts in separate, verifiable phases. */
declare(strict_types=1);

namespace PAUSATF\Results\Admin;

use PAUSATF\Results\EventSummaryCache;
use PAUSATF\Results\Storage\ResultCorrections;
use PAUSATF\Results\Storage\ResultsRepository;

if (!defined('ABSPATH')) {
    exit;
}

/** @internal Called by AdminSettings after the administrator confirms the reset. */
final class ResultsReset {
    private const OWNER = 'pausatf_results_event_type_owner';

    /**
     * @return array{tables:list<string>,post_types:list<string>,blocked?:bool,failure?:string}
     */
    public static function run(): array {
        global $wpdb;
        static $running = false;
        $empty = ['tables' => [], 'post_types' => []];
        if ($running) {
            return $empty + ['failure' => 'busy'];
        }

        $running = true;
        $held = [];
        $transaction = false;
        $phase = 'tables';
        $report = $empty;
        /** @var \mysqli $db */
        $db = $wpdb->dbh;
        $key = ResultsRepository::reset_lock();
        try {
            foreach ([$wpdb->posts, $wpdb->postmeta, $wpdb->options, $wpdb->usermeta, $wpdb->prefix . 'pausatf_results'] as $name) {
                if (!preg_match('/^[a-zA-Z0-9_]+$/D', $name)) {
                    throw new \RuntimeException();
                }
            }
            foreach ([$key, ResultsRepository::claim_lock(), ResultsRepository::bulk_lock()] as $name) {
                $lock = $db->execute_query(
                    'SELECT CASE WHEN IS_FREE_LOCK(?) = 1 THEN GET_LOCK(?, 0) ELSE 0 END AS acquired', [$name, $name]
                );
                if (!is_object($lock) || (int) ($lock->fetch_assoc()['acquired'] ?? 0) !== 1) {
                    return $empty + ['failure' => 'busy'];
                }
                $held[] = $name;
            }
            // Resolve filters before starting the transaction. They can invoke
            // other plugins, change the active site or use another connection.
            $event_owner = get_option(self::OWNER) === 'pausatf-results';
            $excluded = get_post_stati(['exclude_from_search' => true]);
            self::check_site($db, $key);
            $tables = self::tables($db);
            // START alone would commit a caller's transaction.
            if (!$db->query('SET TRANSACTION READ WRITE') || !$db->query('START TRANSACTION')) {
                throw new \RuntimeException();
            }
            $transaction = true;
            $posts = self::lock_posts($db, $event_owner, $excluded);
            self::check_site($db, $key);
            $blocked = ResultCorrections::deletion_blocked($db);
            if ($blocked || self::has_claims($db)) {
                if (!$db->query('ROLLBACK')) {
                    throw new \RuntimeException();
                }
                return $empty + ($blocked ? ['blocked' => true] : ['failure' => 'claims']);
            }
            // TRUNCATE commits implicitly and can reuse IDs in surviving Site journals.
            foreach ($tables as $table) {
                if (!$db->query("DELETE FROM `{$wpdb->prefix}{$table}`")) {
                    throw new \RuntimeException();
                }
            }
            $phase = 'unknown';
            if (!$db->query('COMMIT')) {
                throw new \RuntimeException();
            }
            $transaction = false;
            $report['tables'] = $tables;
            $phase = 'posts';
            EventSummaryCache::clear();
            self::check_site($db, $key);
            // A WordPress deletion can run third-party hooks. Never replay a table
            // reset or claim it rolled back if a later hook refuses a deletion.
            self::clean_posts($db, $key, $posts);
            $phase = 'unknown';
            foreach ($tables as $table) {
                $remaining = $db->query("SELECT 1 FROM `{$wpdb->prefix}{$table}` LIMIT 1");
                if (!is_object($remaining) || $remaining->fetch_assoc()) {
                    throw new \RuntimeException();
                }
            }
            $report['post_types'] = array_keys($posts);
        } catch (\Throwable) {
            $report['failure'] = $phase;
            if ($transaction) {
                try {
                    if (!$db->query('ROLLBACK')) {
                        $report['failure'] = 'unknown';
                    }
                } catch (\Throwable) {
                    $report['failure'] = 'unknown';
                }
            }
        } finally {
            foreach (array_reverse($held) as $name) {
                try {
                    $released = $db->execute_query('SELECT RELEASE_LOCK(?) AS released', [$name]);
                    if (!is_object($released) || (int) ($released->fetch_assoc()['released'] ?? 0) !== 1) {
                        $report['failure'] = 'unknown';
                    }
                } catch (\Throwable) {
                    $report['failure'] = 'unknown';
                }
            }
            $running = false;
        }
        return $report;
    }

    /**
     * Disabled modules may have no tables. Verify all present engines before writing.
     *
     * @param \mysqli $db
     * @return list<string>
     */
    private static function tables(object $db): array {
        global $wpdb;
        $tables = [];
        foreach (array_merge([$wpdb->posts, $wpdb->postmeta], array_map(
            static fn(string $suffix): string => $wpdb->prefix . $suffix, AdminSettings::DATA_TABLES
        )) as $name) {
            $result = $db->execute_query(
                'SELECT ENGINE, @@session.autocommit AS automatic FROM information_schema.tables
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$name]
            );
            if (!is_object($result)) {
                throw new \RuntimeException();
            }
            $row = $result->fetch_assoc();
            $suffix = substr($name, strlen($wpdb->prefix));
            $plugin = in_array($suffix, AdminSettings::DATA_TABLES, true);
            if (!$row && $plugin && !in_array($suffix, ['pausatf_results', 'pausatf_imports'], true)) {
                continue;
            }
            if (!$row || $row['ENGINE'] !== 'InnoDB' || (int) $row['automatic'] !== 1) {
                throw new \RuntimeException();
            }
            if ($plugin) {
                $tables[] = $suffix;
            }
        }
        return $tables;
    }

    /** @param \mysqli $db */
    private static function has_claims(object $db): bool {
        global $wpdb;
        // Never remove a user link from shared multisite usermeta. Stop even
        // for a one-sided link so it can be reviewed on the owning site.
        foreach ([[$wpdb->postmeta, 'm.post_id = p.ID', '_pausatf_claimed_by'],
                  [$wpdb->postmeta, 'm.post_id = p.ID', '_pausatf_claimed_at'],
                  [$wpdb->usermeta, 'CAST(m.meta_value AS UNSIGNED) = p.ID', '_pausatf_athlete_id']] as [$table, $join, $key]) {
            $check = $db->execute_query(
                "SELECT p.ID FROM `{$wpdb->posts}` p JOIN `{$table}` m ON $join
                 WHERE p.post_type = 'pausatf_athlete' AND m.meta_key = ? LIMIT 1", [$key]
            );
            if (!is_object($check) || $check->fetch_assoc()) {
                return true;
            }
        }
        return false;
    }

    /** @param \mysqli $db */
    private static function check_site(object $db, string $key): void {
        global $wpdb;
        if ($wpdb->dbh !== $db || ResultsRepository::reset_lock() !== $key) {
            throw new \RuntimeException();
        }
    }

    /** @param \mysqli $db */
    private static function owns_events(object $db): bool {
        global $wpdb;
        $owner = $db->execute_query("SELECT option_value FROM `{$wpdb->options}` WHERE option_name = ?", [self::OWNER]);
        if (!is_object($owner)) {
            throw new \RuntimeException();
        }
        return ($owner->fetch_assoc()['option_value'] ?? '') === 'pausatf-results';
    }

    /**
     * Acquire every event lock before checking corrections, including Site events.
     * Preserve the status exclusions used by WP_Query with post_status = any.
     *
     * @param \mysqli $db
     * @param array<string,string> $excluded
     * @return array<string,list<int>>
     */
    private static function lock_posts(object $db, bool $event_owner, array $excluded): array {
        global $wpdb;
        $targets = ['pausatf_athlete' => [], 'pausatf_claim' => []];
        if ($event_owner && self::owns_events($db)) {
            $targets['pausatf_event'] = [];
        }
        $rows = $db->query(
            "SELECT ID, post_type, post_status FROM `{$wpdb->posts}`
             WHERE post_type IN ('pausatf_event','pausatf_athlete','pausatf_claim') FOR UPDATE NOWAIT"
        );
        if (!is_object($rows)) {
            throw new \RuntimeException();
        }
        while ($row = $rows->fetch_assoc()) {
            $type = $row['post_type'];
            if (isset($targets[$type]) && !in_array($row['post_status'], $excluded, true)) {
                $targets[$type][] = (int) $row['ID'];
            }
        }
        return $targets;
    }

    /**
     * A before_delete_post callback can switch blogs before core builds the
     * DELETE, even on the same connection. Guard wpdb during the call itself.
     *
     * @param \mysqli $db
     * @param array<string,list<int>> $posts
     */
    private static function clean_posts(object $db, string $key, array $posts): void {
        foreach ($posts as $type => $ids) {
            $guard = static function (string $sql) use ($db, $key, $type): string {
                self::check_site($db, $key);
                // An event hook can transfer ownership after the initial post check.
                if ($type === 'pausatf_event' && !self::owns_events($db)) {
                    throw new \RuntimeException();
                }
                return $sql;
            };
            add_filter('query', $guard, PHP_INT_MAX);
            try {
                foreach ($ids as $id) {
                    self::delete_post($db, $key, $type, $id);
                }
            } finally {
                remove_filter('query', $guard, PHP_INT_MAX);
            }
        }
    }

    /** @param \mysqli $db */
    private static function delete_post(object $db, string $key, string $type, int $id): void {
        global $wpdb;
        self::check_site($db, $key);
        $row = $db->execute_query(
            "SELECT post_type, post_status, IS_USED_LOCK(?) = CONNECTION_ID() AS owned
             FROM `{$wpdb->posts}` WHERE ID = ?", [$key, $id]
        );
        $post = is_object($row) ? $row->fetch_assoc() : null;
        if (!$post || $post['post_type'] !== $type || (int) $post['owned'] !== 1
            || in_array($post['post_status'], get_post_stati(['exclude_from_search' => true]), true)
            || ($type === 'pausatf_event' && (get_option(self::OWNER) !== 'pausatf-results' || !self::owns_events($db)))) {
            throw new \RuntimeException();
        }
        self::check_site($db, $key);
        if (!wp_delete_post($id, true)) {
            throw new \RuntimeException();
        }
        self::check_site($db, $key);
        // Metadata filters can veto deletion even when WordPress removes the post.
        $remaining = $db->execute_query(
            "SELECT ID FROM `{$wpdb->posts}` WHERE ID = ?
             UNION ALL SELECT post_id FROM `{$wpdb->postmeta}` WHERE post_id = ? LIMIT 1", [$id, $id]
        );
        if (!is_object($remaining) || $remaining->fetch_assoc()) {
            throw new \RuntimeException();
        }
    }
}
