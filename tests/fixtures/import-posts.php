<?php
/** Shared post state for the importer contract tests. */
if (!function_exists('get_post_meta')) {
    function get_post_meta($post_id, $key = '', $single = false) {
        return $GLOBALS['pausatf_test_post_meta'][$post_id][$key] ?? '';
    }
}
if (!function_exists('update_post_meta')) {
    function update_post_meta($post_id, $key, $value) {
        $GLOBALS['pausatf_test_post_meta'][$post_id][$key] = $value;
        return true;
    }
}
if (!function_exists('wp_insert_post')) {
    // Each new post gets the next ID from 100, so tests can tell events apart.
    function wp_insert_post($args, $wp_error = false) {
        $GLOBALS['pausatf_test_inserted_posts'][] = $args;
        return 99 + count($GLOBALS['pausatf_test_inserted_posts']);
    }
}
if (!function_exists('wp_update_post')) {
    function wp_update_post($args, $wp_error = false) {
        $GLOBALS['pausatf_test_updated_posts'][] = $args;
        if (!empty($GLOBALS['pausatf_test_update_failed'])) {
            return new WP_Error('update_failed', 'Failed to update');
        }
        $GLOBALS['pausatf_test_post_status'][$args['ID']] = $GLOBALS['pausatf_test_forced_status'] ?? $args['post_status'] ?? 'publish';
        return (int) ($args['ID'] ?? 0);
    }
}
if (!function_exists('get_post_status')) {
    function get_post_status($post = null) {
        return $GLOBALS['pausatf_test_post_status'][$post] ?? 'publish';
    }
}
if (!function_exists('get_post')) {
    function get_post($post_id) {
        return null;
    }
}
