<?php
/**
 * WordPress boundaries for process-isolated referential integrity tests.
 */

defined('EP_PAGES') || define('EP_PAGES', 4096);
defined('DAY_IN_SECONDS') || define('DAY_IN_SECONDS', 86400);

if (!function_exists('current_time')) {
    function current_time($type) {
        return '2026-06-01 10:00:00';
    }
}
if (!function_exists('do_action')) {
    function do_action($hook, ...$args) {
        $GLOBALS['pausatf_test_actions'][] = [$hook, ...$args];
    }
}
if (!function_exists('did_action')) {
    function did_action($hook) {
        return $hook === 'init' ? 1 : 0;
    }
}
if (!function_exists('add_rewrite_endpoint')) {
    function add_rewrite_endpoint(...$args) {}
}
if (!function_exists('register_post_type')) {
    function register_post_type(...$args) {}
}
if (!function_exists('add_filter')) {
    function add_filter(...$args) {}
}
if (!function_exists('wp_cache_get_multiple')) {
    function wp_cache_get_multiple(array $keys, string $group = '', bool $force = false): array {
        return [];
    }
}
if (!function_exists('clean_post_cache')) {
    function clean_post_cache($post_id) {}
}
if (!function_exists('get_current_user_id')) {
    function get_current_user_id() {
        return $GLOBALS['pausatf_test_actor'] ?? 1;
    }
}
if (!function_exists('current_user_can')) {
    function current_user_can($cap) {
        return $cap === 'manage_options' && get_current_user_id() === 1;
    }
}
if (!function_exists('get_user_by')) {
    function get_user_by($field, $id) {
        $users = $GLOBALS['pausatf_test_users'] ?? [];
        return $users[(int) $id] ?? false;
    }
}
if (!function_exists('get_post')) {
    function get_post($post_id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID = %d", (int) $post_id));
    }
}
if (!function_exists('get_post_type')) {
    function get_post_type($post_id = null) {
        $post = get_post((int) $post_id);
        return is_object($post) ? $post->post_type : false;
    }
}
if (!function_exists('get_post_meta')) {
    function get_post_meta($post_id, $key = '', $single = false) {
        global $wpdb;
        $values = $wpdb->get_col($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id",
            (int) $post_id,
            (string) $key
        ));
        return $single ? ($values[0] ?? '') : $values;
    }
}
if (!function_exists('delete_post_meta')) {
    function delete_post_meta($post_id, $key, $value = '') {
        global $wpdb;
        $unslashed = is_string($value) ? stripslashes($value) : (string) $value;
        if ($value === '') {
            return $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
                (int) $post_id,
                (string) $key
            )) > 0;
        }
        return $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND meta_value = %s",
            (int) $post_id,
            (string) $key,
            $unslashed
        )) > 0;
    }
}
if (!function_exists('get_user_meta')) {
    function get_user_meta($user_id, $key = '', $single = false) {
        global $wpdb;
        $values = $wpdb->get_col($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id",
            (int) $user_id,
            (string) $key
        ));
        return $single ? ($values[0] ?? '') : $values;
    }
}
if (!function_exists('delete_user_meta')) {
    function delete_user_meta($user_id, $key, $value = '') {
        global $wpdb;
        $unslashed = is_string($value) ? stripslashes($value) : (string) $value;
        if ($value === '') {
            return $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
                (int) $user_id,
                (string) $key
            )) > 0;
        }
        return $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s AND meta_value = %s",
            (int) $user_id,
            (string) $key,
            $unslashed
        )) > 0;
    }
}
if (!function_exists('is_multisite')) {
    function is_multisite(): bool {
        return !empty($GLOBALS['pausatf_test_multisite']);
    }
}
if (!function_exists('get_current_blog_id')) {
    function get_current_blog_id(): int {
        return (int) ($GLOBALS['pausatf_test_blog_id'] ?? 1);
    }
}
if (!function_exists('get_sites')) {
    function get_sites(array $args = []): array {
        return $GLOBALS['pausatf_test_site_ids'] ?? [1];
    }
}
if (!function_exists('switch_to_blog')) {
    function switch_to_blog(int $blog_id): bool {
        global $wpdb;
        $GLOBALS['pausatf_test_blog_stack'][] = get_current_blog_id();
        $GLOBALS['pausatf_test_blog_id'] = $blog_id;
        $prefix = $blog_id === 1 ? 'wp_' : "wp_{$blog_id}_";
        $wpdb->prefix = $prefix;
        $wpdb->posts = $prefix . 'posts';
        $wpdb->postmeta = $prefix . 'postmeta';
        return true;
    }
}
if (!function_exists('restore_current_blog')) {
    function restore_current_blog(): bool {
        global $wpdb;
        $previous = array_pop($GLOBALS['pausatf_test_blog_stack']) ?: 1;
        $GLOBALS['pausatf_test_blog_id'] = $previous;
        $prefix = $previous === 1 ? 'wp_' : "wp_{$previous}_";
        $wpdb->prefix = $prefix;
        $wpdb->posts = $prefix . 'posts';
        $wpdb->postmeta = $prefix . 'postmeta';
        return true;
    }
}
