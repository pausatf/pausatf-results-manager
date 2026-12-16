<?php
/** Audited changes to live result rows. */
declare(strict_types=1);

namespace PAUSATF\Results\Storage;

use PAUSATF\Results\EventSummaryCache;

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__) . '/class-event-summary-cache.php';

final class ActiveResultCorrection extends \RuntimeException {}

final class ResultCorrections {
    private const META = '_pausatf_result_change';
    private const TEXT = ['bib' => 20, 'club' => 100, 'division' => 50, 'pace' => 20];
    private const PLACES = ['place', 'division_place'];

    public static function allowed(int $event): bool {
        return $event > 0 && current_user_can('manage_options') && current_user_can('edit_post', $event)
            && get_post_type($event) === 'pausatf_event' && !in_array(get_post_status($event), ['trash', 'auto-draft'], true);
    }

    /** @return list<string> */
    private static function columns(string $field): array {
        return match (true) {
            isset(self::TEXT[$field]), in_array($field, self::PLACES, true) => [$field],
            $field === 'time_display' => ['time_display', 'time_seconds', 'pace'],
            default => throw new \InvalidArgumentException(),
        };
    }

    /**
     * Detect incomplete or damaged history before using it for undo or replacement.
     *
     * @param array<string,mixed> $entry
     */
    private static function validate_entry(array $entry, int $event): void {
        $checksum = $entry['checksum'] ?? null;
        unset($entry['checksum']);
        if (($entry['event'] ?? null) !== $event || !is_int($entry['result'] ?? null) || $entry['result'] < 1
            || !isset($entry['field'], $entry['actor'], $entry['reason'], $entry['time'], $entry['source'], $entry['undo'])
            || $checksum !== hash('sha256', json_encode($entry, JSON_THROW_ON_ERROR))) {
            throw new \RuntimeException();
        }
        $keys = self::columns($entry['field']);
        foreach (['before', 'after'] as $side) {
            if (count($entry[$side]) !== count($keys) || array_diff($keys, array_keys($entry[$side]))) {
                throw new \RuntimeException();
            }
        }
    }

    /**
     * Rebuild the undo stack from immutable entries. All writers hold the parent
     * post lock before reading history, even when there are no entries yet.
     *
     * @param \mysqli $db
     * @return array{entries:array<int,array<string,mixed>>,active:array<int,list<int>>}
     */
    private static function journal(object $db, int $event, bool $lock): array {
        global $wpdb;
        $query = $db->execute_query(
            "SELECT meta_id, meta_value FROM `{$wpdb->postmeta}` WHERE post_id = ? AND meta_key = ?
             ORDER BY meta_id" . ($lock ? ' FOR UPDATE' : ''), [$event, self::META]
        );
        if (!is_object($query)) {
            throw new \RuntimeException();
        }
        $entries = $active = [];
        foreach ($query->fetch_all(MYSQLI_ASSOC) as $item) {
            $key = (int) $item['meta_id'];
            $entry = json_decode($item['meta_value'], true, 16, JSON_THROW_ON_ERROR);
            self::validate_entry($entry, $event);
            $id = $entry['result'];
            if ($entry['undo'] === 0) {
                $active[$id][] = $key;
            } else {
                $prior = $entries[$entry['undo']] ?? null;
                if (!$prior || empty($active[$id]) || array_pop($active[$id]) !== $entry['undo']
                    || $prior['field'] !== $entry['field'] || $prior['source'] !== $entry['source']
                    || $prior['before'] !== $entry['after'] || $prior['after'] !== $entry['before']) {
                    throw new \RuntimeException();
                }
            }
            $entries[$key] = $entry;
        }
        return compact('entries', 'active');
    }

    /**
     * @return array<int,array<string,mixed>>|null
     */
    public static function history(int $event): ?array {
        global $wpdb;
        if (!self::allowed($event)) {
            return null;
        }
        try {
            return self::journal($wpdb->dbh, $event, false)['entries'];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * During reset, read current journals on the connection holding the event
     * locks. A reconnecting wpdb read could silently lose those locks.
     *
     * @param \mysqli|null $connection
     */
    public static function deletion_blocked(?object $connection = null): bool {
        global $wpdb;
        try {
            /** @var \mysqli $db */
            $db = $connection ?? $wpdb->dbh;
            $events = $db->execute_query(
                "SELECT post_id FROM `{$wpdb->postmeta}` WHERE meta_key = ?" . ($connection ? ' FOR UPDATE' : ''),
                [self::META]
            );
            if (!is_object($events)) {
                return true;
            }
            foreach (array_unique(array_column($events->fetch_all(MYSQLI_ASSOC), 'post_id')) as $event) {
                if (array_filter(self::journal($db, (int) $event, $connection !== null)['active'])) {
                    return true;
                }
            }
        } catch (\Throwable) {
            return true;
        }
        return false;
    }

    /**
     * @internal
     * @param \mysqli $db
     */
    public static function check_replacement(object $db, int $event, ?int $id = null): void {
        $active = self::journal($db, $event, true)['active'];
        if ($id === null ? array_filter($active) : !empty($active[$id])) {
            throw new ActiveResultCorrection();
        }
    }

    /** @param \mysqli $db
     *  @return array<string,mixed>
     */
    private static function row(object $db, int $event, int $id, bool $lock): array {
        global $wpdb;
        $result = $db->execute_query(
            "SELECT * FROM `{$wpdb->prefix}pausatf_results` WHERE event_id = ? AND id = ?" . ($lock ? ' FOR UPDATE' : ''),
            [$event, $id]
        );
        if (!is_object($result) || !($row = $result->fetch_assoc())) {
            throw new \RuntimeException();
        }
        return $row;
    }

    /** @param \mysqli $db
     *  @return array<string,mixed>
     */
    private static function snapshot(object $db, int $event, int $id, bool $lock): array {
        $row = self::row($db, $event, $id, $lock);
        $journal = self::journal($db, $event, $lock);
        $entries = array_filter($journal['entries'], static fn($entry) => $entry['result'] === $id);
        $active = $journal['active'][$id] ?? [];
        $latest = end($active) ?: 0;
        // An undo can restore identical values. Include the last revision in the form token.
        $version = hash('sha256', serialize([$row, array_key_last($entries)]));
        return compact('row', 'entries', 'latest', 'version');
    }

    /** @return array<string,mixed>|null */
    public static function preview(int $event, int $id): ?array {
        global $wpdb;
        if (!self::allowed($event) || $id < 1) {
            return null;
        }
        try {
            return self::snapshot($wpdb->dbh, $event, $id, false);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string,string|int|null> */
    private static function values(string $field, string $value): array {
        if (isset(self::TEXT[$field]) && sanitize_text_field($value) === $value
            && preg_match('/^.{0,' . self::TEXT[$field] . '}$/uD', $value)) {
            return [$field => $value === '' ? null : $value];
        }
        if (in_array($field, self::PLACES, true)
            && ($value === '' || (preg_match('/^[1-9]\d{0,4}$/D', $value) && (int) $value <= 65535))) {
            return [$field => $value === '' ? null : (int) $value];
        }
        if ($field === 'time_display' && preg_match('/^(?:(\d{1,7}):([0-5]\d)|(\d{1,8})):([0-5]\d)$/D', $value, $parts)) {
            $seconds = (int) $parts[1] * 3600 + ((int) $parts[2] + (int) $parts[3]) * 60 + (int) $parts[4];
            if ($seconds > 0 && $seconds <= 4294967295) {
                return ['time_display' => $value, 'time_seconds' => $seconds, 'pace' => null];
            }
        }
        throw new \InvalidArgumentException();
    }

    /**
     * @param \mysqli $db
     * @param list<mixed> $params
     */
    private static function write_one(object $db, string $sql, array $params): void {
        if (!$db->execute_query($sql, $params) || $db->affected_rows !== 1 || $db->warning_count > 0) {
            throw new \RuntimeException();
        }
    }

    /** The admin controller verifies the action nonce before calling this method. */
    public static function change(int $event, int $id, string $version, string $field, string $value, string $reason): string {
        global $wpdb;
        $actor = get_current_user_id();
        if (!$actor || !self::allowed($event)) {
            return 'denied';
        }
        $reason = sanitize_text_field($reason);
        if (!preg_match('/^.{1,500}$/uD', $reason)) {
            return 'reason';
        }
        if ($id < 1 || ($field === 'undo' && $value !== '') || ($value !== '' && trim($value) === '')) {
            return 'invalid';
        }
        try {
            $changes = $field === 'undo' ? null : self::values($field, trim($value));
            (new ResultsRepository())->transaction($event, static function ($db) use (
                $wpdb, $event, $id, $version, $field, $changes, $reason, $actor
            ): void {
                $state = self::snapshot($db, $event, $id, true);
                if (!hash_equals($state['version'], $version)) {
                    throw new \DomainException();
                }
                $row = $state['row'];
                $source = hash('sha256', serialize([$row['raw_data'], $row['created_at']]));
                $undo = 0;
                if ($changes === null) {
                    $undo = $state['latest'];
                    $prior = $state['entries'][$undo] ?? null;
                    if (!$prior || $source !== $prior['source'] || array_intersect_key($row, $prior['after']) !== $prior['after']) {
                        throw new \DomainException();
                    }
                    $field = $prior['field'];
                    $changes = $prior['before'];
                }
                $keys = self::columns($field);
                $before = array_intersect_key($row, $changes);
                if ($before === $changes || (!$undo && $field === 'time_display'
                    && $row['time_display'] === $changes['time_display'] && $row['time_seconds'] === $changes['time_seconds'])) {
                    throw new \UnexpectedValueException();
                }
                $set = implode(' = ?, ', $keys) . ' = ?';
                $params = array_map(static fn($key) => $changes[$key], $keys);
                self::write_one($db,
                    "UPDATE `{$wpdb->prefix}pausatf_results` SET $set WHERE event_id = ? AND id = ?", [...$params, $event, $id]
                );
                $after = self::row($db, $event, $id, true);
                if (array_replace($row, $changes) !== $after) {
                    throw new \RuntimeException();
                }
                $entry = [
                    'event' => $event, 'result' => $id, 'time' => gmdate('c'), 'actor' => $actor, 'reason' => $reason,
                    'source' => $source, 'field' => $field, 'before' => $before,
                    'after' => array_intersect_key($after, $changes), 'undo' => $undo,
                ];
                $entry['checksum'] = hash('sha256', json_encode($entry, JSON_THROW_ON_ERROR));
                self::write_one($db,
                    "INSERT INTO `{$wpdb->postmeta}` (post_id, meta_key, meta_value) VALUES (?, ?, ?)",
                    [$event, self::META, json_encode($entry, JSON_THROW_ON_ERROR)]
                );
            });
        } catch (\InvalidArgumentException) {
            return 'invalid';
        } catch (\UnexpectedValueException) {
            return 'unchanged';
        } catch (\DomainException) {
            return 'stale';
        } catch (\Throwable) {
            return 'failed';
        }
        EventSummaryCache::invalidate($event);
        wp_cache_delete($event, 'post_meta');
        do_action('pausatf_result_corrected', $event, $id);
        return 'saved';
    }
}
