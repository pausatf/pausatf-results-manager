<?php
/** Protect event lookup and creation before a post exists to row-lock. */
declare(strict_types=1);

namespace PAUSATF\Results\Storage;

use PAUSATF\Results\EventDate;

if (!defined('ABSPATH')) {
    exit;
}

/** @internal */
final class ImportLocks {
    /** @var list<string> */
    private array $held = [];

    /** @param \mysqli $connection */
    private function __construct(private readonly object $connection, private readonly string $site) {}

    public static function name(string $kind, string $value): string {
        global $wpdb;
        $site = (defined('DB_NAME') ? DB_NAME : '') . ':' . $wpdb->posts;
        if ($kind === 'day') {
            $value = EventDate::calendar_day($value) ?: $value;
        }
        $value = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
        return 'pa-import-' . substr(hash('sha256', $site . "\0" . $kind . "\0" . $value), 0, 48);
    }

    public static function busy(): \WP_Error {
        return new \WP_Error('import_busy', __('Could not reserve the event for import. Check for another import and try again.', 'pausatf-results'));
    }

    /**
     * MySQL permits recursive GET_LOCK on one connection. Test availability
     * first so WordPress callbacks cannot re-enter the same import.
     *
     * @param array<string,string|list<string>|null> $identifiers
     * @param callable(self):(int|\WP_Error) $write
     */
    public static function run(array $identifiers, callable $write): int|\WP_Error {
        global $wpdb;
        if (!is_object($wpdb->dbh)) {
            return self::busy();
        }
        /** @var \mysqli $connection */
        $connection = $wpdb->dbh;
        $locks = new self($connection, $wpdb->posts);
        $names = [];
        foreach ($identifiers as $kind => $values) {
            foreach ((array) $values as $value) {
                if (!is_string($value)) {
                    return self::busy();
                }
                if ($value !== '') {
                    $names[] = self::name($kind, $value);
                }
            }
        }
        $names = array_unique($names);
        sort($names, SORT_STRING);
        try {
            foreach ($names as $name) {
                if (!$locks->acquire($name)) {
                    return self::busy();
                }
            }
            $result = $write($locks);
            return is_int($result) && !$locks->owned() ? self::interrupted($result) : $result;
        } finally {
            foreach (array_reverse($locks->held) as $name) {
                if (!$locks->query('SELECT RELEASE_LOCK(?) AS released', [$name], 'released')) {
                    error_log('PAUSATF Results: could not confirm release of an import lock.');
                }
            }
        }
    }

    private function acquire(string $name): bool {
        if (!$this->query(
            'SELECT CASE WHEN IS_FREE_LOCK(?) = 1 THEN GET_LOCK(?, 0) ELSE 0 END AS acquired',
            [$name, $name], 'acquired'
        )) {
            return false;
        }
        $this->held[] = $name;
        return true;
    }

    /** Different sources can resolve to the same post. Hold it through publication. */
    public function reserve_event(int $id): bool {
        return $this->owned() && $this->acquire(self::name('event', (string) $id));
    }

    /** @param \mysqli $connection */
    public static function available(object $connection, int $event_id): bool {
        $result = $connection->execute_query('SELECT IS_FREE_LOCK(?) AS available', [
            self::name('event', (string) $event_id),
        ]);
        return is_object($result) && (int) ($result->fetch_assoc()['available'] ?? 0) === 1;
    }

    public static function interrupted(int $id): \WP_Error {
        return new \WP_Error('import_interrupted', sprintf(
            /* translators: %d is the WordPress event ID. */
            __('The import was interrupted. Check what was saved for event %d on the original site before retrying.', 'pausatf-results'),
            $id
        ));
    }

    /**
     * WordPress may reconnect during a read. Check the captured session before writing.
     * @phpstan-impure
     */
    public function owned(): bool {
        global $wpdb;
        if ($wpdb->dbh !== $this->connection || $wpdb->posts !== $this->site || !$this->held) {
            return false;
        }
        $checks = array_fill(0, count($this->held), 'IS_USED_LOCK(?) = CONNECTION_ID()');
        return $this->query('SELECT ' . implode(' AND ', $checks) . ' AS owned', $this->held, 'owned');
    }

    /** @param list<string> $params */
    private function query(string $sql, array $params, string $key): bool {
        try {
            $result = $this->connection->execute_query($sql, $params);
            return is_object($result) && (int) ($result->fetch_assoc()[$key] ?? 0) === 1;
        } catch (\Throwable) {
            return false;
        }
    }
}
