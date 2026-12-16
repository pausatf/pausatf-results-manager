<?php
/** WordPress object cache double, including eviction, scoped flush and an overlapping writer. */
namespace PAUSATF\Results {
    function wp_cache_get($key, $group = '', $force = false, &$found = null) {
        $item = $GLOBALS['event_cache'][$group][$key] ?? null;
        $found = $item !== null && $item['until'] > ($GLOBALS['cache_clock'] ?? 0);
        return $found ? $item['value'] : false;
    }

    function wp_cache_get_multiple($keys, $group = '', $force = false): array {
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = wp_cache_get($key, $group, $force);
        }
        return $values;
    }

    function wp_cache_set($key, $value, $group = '', $expire = 0): bool {
        if (isset($GLOBALS['before_summary_store']) && is_array($value)) {
            $writer = $GLOBALS['before_summary_store'];
            unset($GLOBALS['before_summary_store']);
            $writer();
        }
        $GLOBALS['event_cache'][$group][$key] = [
            'value' => $value,
            'until' => $expire ? ($GLOBALS['cache_clock'] ?? 0) + $expire : PHP_INT_MAX,
        ];
        return true;
    }

    function wp_cache_add($key, $value, $group = '', $expire = 0): bool {
        wp_cache_get($key, $group, false, $found);
        return !$found && empty($GLOBALS['cache_add_disabled']) && wp_cache_set($key, $value, $group, $expire);
    }

    function wp_cache_delete($key, $group = ''): bool {
        unset($GLOBALS['event_cache'][$group][$key]);
        return true;
    }
}

namespace {
    function wp_cache_supports($feature): bool {
        return $feature === 'flush_group' && !empty($GLOBALS['cache_groups']);
    }

    function wp_cache_flush_group($group): bool {
        if (!wp_cache_supports('flush_group')) {
            throw new RuntimeException('Unsupported cache group flush');
        }
        $GLOBALS['cache_flushes'][] = $group;
        unset($GLOBALS['event_cache'][$group]);
        return true;
    }
}
