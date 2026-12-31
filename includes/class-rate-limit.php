<?php
/**
 * Per-address request caps for the public query endpoints.
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

final class RateLimit {
    /** Whether this address may make another request in the current window. */
    public static function allow(string $bucket, int $limit, int $window = 60): bool {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        // The window number is part of the key: rewriting a transient restarts its expiry, so
        // steady traffic would otherwise never get a fresh count.
        $key = 'pausatf_rate_' . $bucket . '_' . intdiv(time(), $window) . '_' . hash('sha256', $ip);

        // Atomic with a persistent object cache, so concurrent requests cannot pass the cap.
        if (wp_using_ext_object_cache()) {
            wp_cache_add($key, 0, 'pausatf', $window);
            $count = wp_cache_incr($key, 1, 'pausatf');
            return is_int($count) && $count <= $limit;
        }

        // A small race is acceptable for a load guard.
        $count = (int) get_transient($key);
        if ($count >= $limit) {
            return false;
        }
        set_transient($key, $count + 1, $window);
        return true;
    }
}
