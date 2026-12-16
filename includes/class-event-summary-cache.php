<?php
/** Short-lived counts and division labels for the interactive event table. */
declare(strict_types=1);

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

final class EventSummaryCache {
    private const GROUP = 'pausatf_results';
    private const SITE = 'summary-generation';
    private const TTL = 60;

    /**
     * The caller must resolve the public event on every request. Never store
     * athlete rows, search terms, rendered HTML, or arbitrary filter variants.
     *
     * @param \WP_Post $event
     * @param string|null $key Check this key after reading the page of results.
     * @return array{total:int,divisions:list<string>}
     */
    public static function for_event(object $event, string $division, ?string &$key = null): array {
        $id = (int) $event->ID;
        $key = $division === '' ? self::summary_key($id, true) : null;
        if ($key === null) {
            return PublicResults::table_summary($id, $division);
        }

        $cached = wp_cache_get($key, self::GROUP);
        if (is_array($cached) && isset($cached['total'], $cached['divisions'])) {
            return $cached;
        }

        $summary = PublicResults::table_summary($id, '');
        // An empty response may also mean a database error or withdrawn event.
        if ($summary['total'] > 0 && count($summary['divisions']) <= 128) {
            wp_cache_set($key, $summary, self::GROUP, self::TTL);
            // A replacement can change the labels without changing the count.
            if (!self::is_current($id, $key)) {
                // Keep the old key so a paged caller retries both reads.
                return PublicResults::table_summary($id, '');
            }
        }
        return $summary;
    }

    public static function is_current(int $id, ?string $key): bool {
        return $key === null || $key === self::summary_key($id, false);
    }

    private static function summary_key(int $id, bool $create): ?string {
        // Bypass request-local copies when another process has committed a write.
        $keys = [self::SITE, "event:$id"];
        $versions = wp_cache_get_multiple($keys, self::GROUP, true) ?: [];
        foreach ($keys as $key) {
            if (isset($versions[$key]) && is_string($versions[$key]) && $versions[$key] !== '') {
                continue;
            }
            if (!$create) {
                return null;
            }
            // A new generation must not revive an evicted summary. If another
            // request wins the add, use SQL for this request.
            $versions[$key] = bin2hex(random_bytes(12));
            if (!wp_cache_add($key, $versions[$key], self::GROUP, 2 * self::TTL)) {
                return null;
            }
        }
        return 'summary:' . $versions[self::SITE] . ':' . $id . ':' . $versions["event:$id"];
    }

    public static function invalidate(int $event_id): void {
        wp_cache_delete("event:$event_id", self::GROUP);
    }

    public static function clear(): void {
        // A group flush can clear other sites or groups on some cache backends.
        wp_cache_delete(self::SITE, self::GROUP);
    }
}
