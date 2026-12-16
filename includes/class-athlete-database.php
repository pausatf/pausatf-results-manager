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
            'meta_input' => self::profile_meta($name, $stats),
        ], true);

        if (!is_wp_error($athlete_id) && !empty($divisions)) {
            wp_set_object_terms($athlete_id, $divisions, 'pausatf_division');
        }

        return $athlete_id;
    }

    /**
     * @param array<string,mixed> $stats
     * @return array<string,mixed>
     */
    private static function profile_meta(string $name, array $stats): array {
        return [
            '_pausatf_name_normalized' => AthleteIdentity::normalize($name),
            '_pausatf_total_events' => $stats['total_events'] ?? 0,
            '_pausatf_wins' => $stats['wins'] ?? 0,
            '_pausatf_podiums' => $stats['podiums'] ?? 0,
            '_pausatf_total_points' => $stats['total_points'] ?? 0,
            '_pausatf_total_earnings' => $stats['total_earnings'] ?? 0,
            '_pausatf_best_place' => $stats['best_place'] ?? null,
        ];
    }

    /**
     * @return array{created:int,errors:list<string>,total_eligible:int,skipped:int}
     */
    public function bulk_create_athletes(int $min_events = 3): array {
        global $wpdb;
        static $busy = false;
        $report = ['created' => 0, 'errors' => [], 'total_eligible' => 0, 'skipped' => 0];
        $lock = Storage\ResultsRepository::bulk_lock();
        // GET_LOCK alone permits reentry on the connection running reset hooks.
        if ($busy || (int) $wpdb->get_var($wpdb->prepare(
            'SELECT CASE WHEN IS_FREE_LOCK(%s) = 1 THEN GET_LOCK(%s, 0) ELSE 0 END', $lock, $lock
        )) !== 1) {
            $report['errors'][] = __('Profile creation is busy. Please try again.', 'pausatf-results');
            return $report;
        }
        $busy = true;
        try {
            $table = $wpdb->prefix . 'pausatf_results';
            $minimum = max(1, $min_events);
            $candidates = self::bulk_rows($wpdb->prepare(
                "SELECT r.athlete_name, MIN(r.event_id) AS event_id FROM {$table} r " . PublicResults::event_join() . "
                 WHERE r.athlete_id IS NULL AND TRIM(r.athlete_name) <> ''
                 GROUP BY r.athlete_name HAVING COUNT(DISTINCT r.event_id) >= %d
                 ORDER BY r.athlete_name", $minimum
            ));
            $report['total_eligible'] = count($candidates);
            if (!$candidates) {
                return $report;
            }
            $profiles = self::bulk_rows("SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = 'pausatf_athlete'");
            $titles = array_column($profiles, 'post_title', 'ID');
            $last_id = (int) $wpdb->get_var("SELECT MAX(id) FROM {$table}");
            if (!$last_id) {
                throw new \RuntimeException();
            }
            $owners = self::source_owners((int) $candidates[0]['event_id'], $last_id);
            // Never make the first spelling encountered the owner of an alias.
            $keys = [];
            foreach (array_merge(array_column($candidates, 'athlete_name'), array_column($profiles, 'post_title')) as $name) {
                foreach (self::identity_keys($name) as $key) {
                    $keys[$key] = ($keys[$key] ?? 0) + 1;
                }
            }
            foreach ($candidates as $candidate) {
                $name = (string) $candidate['athlete_name'];
                foreach (self::identity_keys($name) as $key) {
                    if ($keys[$key] > 1) {
                        ++$report['skipped'];
                        continue 2;
                    }
                }
                $outcome = $this->link_missing_profile($name, $minimum, $owners, $last_id, $titles);
                if (is_int($outcome)) {
                    $titles[$outcome] = $name;
                    ++$report['created'];
                } elseif ($outcome === null) {
                    ++$report['skipped'];
                } else {
                    $report['errors'][] = $outcome->get_error_message();
                    // Do not leave a series of drafts after a stale preflight or storage failure.
                    break;
                }
            }
        } catch (\Throwable $error) {
            $report['errors'][] = __('Profile creation stopped. Review recent athlete drafts before retrying.', 'pausatf-results');
        } finally {
            $busy = false;
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        return $report;
    }

    /** @return array<int,array<string,mixed>> */
    private static function bulk_rows(string $query): array {
        global $wpdb;
        $rows = $wpdb->get_results($query, 'ARRAY_A');
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            throw new \RuntimeException();
        }
        return $rows;
    }

    /**
     * Reserve each stable source ID before publishing any profiles. Linked
     * histories may have no matching post meta. Page by ID to bound raw data.
     *
     * @return array<int|string,string|false> Printed name, or false for a conflict.
     */
    private static function source_owners(int $event, int $last_id): array {
        global $wpdb;
        $owners = [];
        $cursor = 0;
        $repository = new Storage\ResultsRepository();
        $table = $wpdb->prefix . 'pausatf_results';
        do {
            $rows = [];
            // An earlier auto-increment ID can commit after a later one. Wait
            // for pending inserts below the watermark, releasing each page's
            // shared locks before parsing. Imports above it abort the link.
            $repository->transaction($event, static function ($db) use ($table, $cursor, $last_id, &$rows): void {
                $read = $db->execute_query(
                    "SELECT id, athlete_name, CASE WHEN INSTR(raw_data, 'athlete_uid') > 0
                     OR INSTR(raw_data, 'athlete_source_id') > 0 THEN raw_data END AS raw_data
                     FROM {$table} WHERE id > ? AND id <= ? ORDER BY id LIMIT 128 LOCK IN SHARE MODE",
                    [$cursor, $last_id]
                );
                if (!is_object($read)) {
                    throw new \RuntimeException();
                }
                $rows = $read->fetch_all(MYSQLI_ASSOC);
            });
            foreach ($rows as $row) {
                $cursor = (int) $row['id'];
                if ($row['raw_data'] === null) {
                    continue;
                }
                foreach (self::source_values($row['raw_data'], true) ?? [] as $value) {
                    $owners[$value] ??= $row['athlete_name'];
                    if ($owners[$value] !== $row['athlete_name']) {
                        $owners[$value] = false;
                    }
                }
            }
        } while (count($rows) === 128);
        return $owners;
    }

    /** @return array<string,string>|null */
    private static function source_values(?string $data, bool $reserve = false): ?array {
        $raw = json_decode((string) $data, true, 512, JSON_BIGINT_AS_STRING);
        $ids = [];
        foreach (['athlete_uid', 'athlete_source_id'] as $field) {
            $value = $raw[$field] ?? '';
            if (!is_string($value) && !is_int($value)) {
                // Preserve valid claims in other fields of malformed legacy rows.
                if ($reserve) {
                    continue;
                }
                return null;
            }
            $value = trim((string) $value);
            if ($value !== '') {
                $ids[$field] = $value;
            }
        }
        return $ids;
    }

    /** @return list<string> */
    private static function identity_keys(string $name): array {
        $normalized = AthleteIdentity::normalize($name);
        $identity = AthleteIdentity::resolve($name);
        $keys = [$normalized === '' ? 'printed:' . $name : 'name:' . $normalized];
        if ($identity['verified']) {
            $keys[] = $identity['key'];
        }
        return $keys;
    }

    /**
     * Reject contradictory stable IDs or two different bibs in one race.
     * Preserve legacy rows without JSON or source identifiers.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return list<string>|null
     */
    private static function source_ids(array $rows): ?array {
        $ids = [];
        $bibs = [];
        foreach ($rows as $row) {
            $values = self::source_values($row['raw_data']);
            if ($values === null) {
                return null;
            }
            foreach ($values as $field => $value) {
                if (isset($ids[$field]) && $ids[$field] !== $value) {
                    return null;
                }
                $ids[$field] = $value;
            }
            $bib = trim((string) $row['bib']);
            if ($bib !== '') {
                $event = $row['event_id'];
                if (isset($bibs[$event]) && $bibs[$event] !== $bib) {
                    return null;
                }
                $bibs[$event] = $bib;
            }
        }
        return array_values($ids);
    }

    /**
     * Reject changes to the profile list after checking archive aliases.
     * @param \mysqli $db
     * @param array<int,string> $titles
     */
    private static function check_profiles(object $db, int $profile, array $titles): void {
        global $wpdb;
        // Avoid another archive lookup inside the transaction. New or renamed
        // profiles need a fresh preflight, even when their spelling differs.
        $profiles = $db->execute_query(
            "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = 'pausatf_athlete' AND ID <> ?", [$profile]
        );
        if (!is_object($profiles)) {
            throw new \RuntimeException();
        }
        while ($row = $profiles->fetch_assoc()) {
            if (($titles[(int) $row['ID']] ?? null) !== $row['post_title']) {
                throw new \RuntimeException();
            }
        }
        $user = $db->execute_query(
            "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = '_pausatf_athlete_id' AND meta_value = ? LIMIT 1",
            [(string) $profile]
        );
        if (!is_object($user) || $user->fetch_assoc()) {
            throw new \RuntimeException();
        }
    }

    /**
     * Return null when the name requires manual review.
     * @param array<int,string> $titles
     * @param array<int|string,string|false> $owners
     */
    private function link_missing_profile(string $name, int $minimum, array $owners, int $last_id, array $titles): int|\WP_Error|null {
        global $wpdb;
        if (trim($name) === '' || sanitize_text_field($name) !== $name || AthleteIdentity::resolve($name)['ambiguous']) {
            return null;
        }
        // Include unpublished profiles. A title match alone never authorizes
        // taking over a profile, even when the prior results are unlinked.
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'pausatf_athlete' AND post_title = %s", $name
        ));
        if ($existing === null) {
            throw new \RuntimeException();
        }
        if ((int) $existing !== 0) {
            return null;
        }
        $table = $wpdb->prefix . 'pausatf_results';
        // Keep nonpublic rows in the identity check, but never link them.
        $sql = "SELECT r.id, r.athlete_name, r.athlete_id, r.event_id, r.raw_data, r.bib, r.division, p.ID AS visible_event
                FROM {$table} r LEFT JOIN {$wpdb->posts} p ON p.ID = r.event_id
                AND p.post_type = 'pausatf_event' AND p.post_status = 'publish' AND LENGTH(p.post_password) = 0
                WHERE r.athlete_name = %s ORDER BY r.id";
        $rows = self::bulk_rows($wpdb->prepare($sql, $name));
        $ids = [];
        $events = [];
        $divisions = [];
        foreach ($rows as $row) {
            if ($row['athlete_id'] !== null || $row['athlete_name'] !== $name) {
                return null;
            }
            if ($row['visible_event'] !== null) {
                $event = (int) $row['visible_event'];
                if (!current_user_can('edit_post', $event)) {
                    return null;
                }
                if (($row['division'] ?? '') !== '') {
                    $divisions[] = (string) $row['division'];
                }
                $events[$event] = true;
                $ids[] = (int) $row['id'];
            }
        }
        if (count($events) < $minimum) {
            return null;
        }

        $sources = self::source_ids($rows);
        if ($sources === null) {
            return null;
        }
        foreach ($sources as $source) {
            if (($owners[$source] ?? null) !== $name) {
                return null;
            }
        }
        $claimed = "SELECT post_id FROM {$wpdb->postmeta} WHERE
            (meta_key = '_pausatf_name_normalized' AND meta_value = ? AND meta_value <> '')";
        if ($sources) {
            $places = implode(',', array_fill(0, count($sources), '?'));
            $claimed .= " OR (meta_key IN ('_pausatf_athlete_uid','_pausatf_source_athlete_id')
                          AND meta_value IN ({$places}))";
        }
        $claimed .= ' LIMIT 1';
        $params = [AthleteIdentity::normalize($name), ...$sources];
        if (self::bulk_rows($wpdb->prepare(str_replace('?', '%s', $claimed), ...$params))) {
            return null;
        }

        // WordPress save hooks run outside the result transaction. Keep a
        // recoverable draft until all selected links have committed together.
        $author = get_current_user_id();
        $profile = wp_insert_post(wp_slash([
            'post_author' => $author,
            'post_type' => 'pausatf_athlete',
            'post_status' => 'draft',
            'post_title' => $name,
        ]), true);
        if ($profile instanceof \WP_Error || !$profile) {
            return new \WP_Error('insert_failed', __('Could not create an athlete draft.', 'pausatf-results'));
        }
        $repository = new Storage\ResultsRepository();
        try {
            $repository->transaction((int) array_key_first($events), static function ($db) use (
                $rows, $ids, $profile, $table, $wpdb, $name, $sql, $author, $claimed, $params, $sources, $last_id, $titles
            ): void {
                $draft = $db->execute_query(
                    "SELECT post_title FROM {$wpdb->posts} WHERE ID = ? AND post_type = 'pausatf_athlete'
                     AND post_status = 'draft' AND post_author = ? AND LENGTH(post_password) = 0 FOR UPDATE", [$profile, $author]
                );
                if (!is_object($draft) || ($draft->fetch_assoc()['post_title'] ?? null) !== $name) {
                    throw new \RuntimeException();
                }
                self::check_profiles($db, $profile, $titles);
                $metadata = $db->execute_query(
                    "SELECT post_id FROM {$wpdb->postmeta} WHERE post_id = ? AND meta_key IN
                     ('_pausatf_name_normalized','_pausatf_athlete_uid','_pausatf_source_athlete_id',
                      '_pausatf_claimed_by','_pausatf_claimed_at') LIMIT 1 FOR UPDATE", [$profile]
                );
                $owner = $db->execute_query($claimed, $params);
                if (!is_object($metadata) || $metadata->fetch_assoc() || !is_object($owner) || $owner->fetch_assoc()) {
                    throw new \RuntimeException();
                }
                // Repository imports allocate new result IDs, including on
                // replacement. A new spelling may now own the same source ID.
                if ($sources) {
                    $new = $db->execute_query("SELECT id FROM {$table} WHERE id > ? LIMIT 1 FOR UPDATE", [$last_id]);
                    if (!is_object($new) || $new->fetch_assoc()) {
                        throw new \RuntimeException();
                    }
                }
                $locked = $db->execute_query(str_replace('%s', '?', $sql) . ' FOR UPDATE', [$name]);
                // wpdb returns numeric strings while mysqli prepared reads can
                // return integers. Compare IDs canonically, preserving nulls.
                if (!is_object($locked) || self::snapshot($locked->fetch_all(MYSQLI_ASSOC)) !== self::snapshot($rows)) {
                    throw new \RuntimeException();
                }
                $marks = implode(',', array_fill(0, count($ids), '?'));
                if (!$db->execute_query(
                    "UPDATE {$table} SET athlete_id = ? WHERE athlete_id IS NULL AND id IN ({$marks})",
                    [$profile, ...$ids]
                ) || $db->affected_rows !== count($ids)) {
                    throw new \RuntimeException();
                }
            });
        } catch (\Throwable $error) {
            return new \WP_Error('link_failed', sprintf(
                /* translators: %d: athlete post ID. */
                __('Check athlete draft #%d. The links could not be confirmed.', 'pausatf-results'), $profile
            ));
        }
        $stats = (new self(true))->get_athlete_stats($name, $profile);
        $draft = get_post($profile);
        if (!is_object($draft) || $draft->post_title !== $name || (int) $draft->post_author !== $author
            || $draft->post_type !== 'pausatf_athlete' || $draft->post_status !== 'draft'
            || $draft->post_password !== '' || (int) ($stats['total_events'] ?? 0) !== count($events)) {
            return self::review_profile($profile);
        }
        $meta = self::profile_meta($name, $stats);
        try {
            $published = wp_update_post(wp_slash([
                'ID' => $profile, 'post_status' => 'publish', 'meta_input' => $meta,
            ]), true);
            $post = PublicResults::post($profile, 'pausatf_athlete');
            if ($published !== $profile || !$post || $post->post_title !== $name || (int) $post->post_author !== $author
                || !self::save_divisions($profile, $divisions)
                || !self::saved_profile($profile, $name, $author, $ids, $meta)) {
                return self::review_profile($profile);
            }
            self::check_profiles($wpdb->dbh, $profile, $titles);
        } catch (\Throwable) {
            return self::review_profile($profile);
        }
        return $profile;
    }

    /**
     * Read back the committed values after WordPress save and taxonomy hooks.
     * Never try to undo another writer's edits.
     * @param list<int> $ids
     * @param array<string,mixed> $meta
     */
    private static function saved_profile(int $profile, string $name, int $author, array $ids, array $meta): bool {
        global $wpdb;
        $post = self::bulk_rows($wpdb->prepare(
            "SELECT post_title FROM {$wpdb->posts} WHERE ID = %d AND post_type = 'pausatf_athlete'
             AND post_author = %d AND post_status = 'publish' AND LENGTH(post_password) = 0", $profile, $author
        ));
        if (($post[0]['post_title'] ?? null) !== $name) {
            return false;
        }
        $rows = self::bulk_rows($wpdb->prepare(
            "SELECT r.id, r.athlete_name FROM {$wpdb->prefix}pausatf_results r " . PublicResults::event_join() . "
             WHERE r.athlete_id = %d ORDER BY r.id", $profile
        ));
        if (array_map('intval', array_column($rows, 'id')) !== $ids || array_unique(array_column($rows, 'athlete_name')) !== [$name]) {
            return false;
        }
        $saved = self::bulk_rows($wpdb->prepare(
            "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d", $profile
        ));
        $values = [];
        foreach ($saved as $row) {
            $values[$row['meta_key']][] = (string) $row['meta_value'];
        }
        if (array_intersect(['_pausatf_athlete_uid', '_pausatf_source_athlete_id', '_pausatf_claimed_by', '_pausatf_claimed_at'], array_keys($values))) {
            return false;
        }
        foreach ($meta as $key => $value) {
            if (($values[$key] ?? []) !== [(string) $value]) {
                return false;
            }
        }
        return true;
    }

    /** @param list<string> $divisions */
    private static function save_divisions(int $profile, array $divisions): bool {
        if (!$divisions) {
            return true;
        }
        $terms = wp_set_object_terms($profile, array_unique($divisions), 'pausatf_division');
        $saved = wp_get_object_terms($profile, 'pausatf_division', ['fields' => 'tt_ids']);
        if (!is_array($terms) || !$terms || !is_array($saved)) {
            return false;
        }
        $expected = array_unique(array_map('intval', $terms));
        $actual = array_map('intval', $saved);
        sort($expected);
        sort($actual);
        return $expected === $actual;
    }

    private static function review_profile(int $profile): \WP_Error {
        return new \WP_Error('publish_failed', sprintf(
            /* translators: %d: athlete post ID. */
            __('Results linked. Check the identity and publication of athlete profile #%d.', 'pausatf-results'), $profile
        ));
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return list<array{int,string,?string,?string,int,?string,?string,?string}>
     */
    private static function snapshot(array $rows): array {
        $snapshot = [];
        foreach ($rows as $row) {
            $snapshot[] = [
                (int) $row['id'], (string) $row['athlete_name'],
                $row['athlete_id'] === null ? null : (string) $row['athlete_id'],
                $row['visible_event'] === null ? null : (string) $row['visible_event'],
                (int) $row['event_id'], $row['raw_data'], $row['bib'], $row['division'],
            ];
        }
        return $snapshot;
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
