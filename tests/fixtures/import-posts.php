<?php
/** Shared post state for the importer contract tests. */
if (!function_exists('wp_insert_post')) {
    // Each new post gets the next ID from 100, so tests can tell events apart.
    function wp_insert_post($args, $wp_error = false, $fire_after_hooks = true) {
        if (!empty($GLOBALS['pausatf_test_insert_failed'])) {
            return $wp_error ? new WP_Error('insert_failed', 'Failed to insert') : 0;
        }
        $GLOBALS['pausatf_test_inserted_posts'][] = $args;
        $id = 99 + count($GLOBALS['pausatf_test_inserted_posts']);
        unset($GLOBALS['pausatf_test_terms'][$id]);
        $GLOBALS['pausatf_test_post_status'][$id] = $args['post_status'] ?? 'draft';
        foreach (($args['meta_input'] ?? []) as $key => $value) {
            $GLOBALS['pausatf_test_post_meta'][$id][$key] = $value;
        }
        return $id;
    }
}
if (!function_exists('wp_update_post')) {
    function wp_update_post($args = [], $wp_error = false, $fire_after_hooks = true) {
        $GLOBALS['pausatf_test_updated_posts'][] = $args;
        if (!empty($GLOBALS['pausatf_test_update_failed'])) {
            return $wp_error ? new WP_Error('update_failed', 'Failed to update') : 0;
        }
        $GLOBALS['pausatf_test_post_status'][$args['ID']] = $GLOBALS['pausatf_test_forced_status'] ?? $args['post_status'] ?? get_post_status($args['ID']);
        return (int) ($args['ID'] ?? 0);
    }
}
if (!function_exists('get_post_type')) {
    function get_post_type($post = null) {
        return 'pausatf_event';
    }
}
if (!function_exists('get_post_status')) {
    function get_post_status($post = null) {
        return $GLOBALS['pausatf_test_post_status'][$post] ?? 'publish';
    }
}
if (!function_exists('wp_set_object_terms')) {
    function wp_set_object_terms($id, $term, $taxonomy) {
        $GLOBALS['pausatf_test_terms'][$id][$taxonomy] = array_map('crc32', (array) $term);
        return [7];
    }
}
if (!function_exists('wp_get_object_terms')) {
    function wp_get_object_terms($id, $taxonomy, $args = []) {
        return $GLOBALS['pausatf_test_terms'][$id][$taxonomy] ?? [];
    }
}
if (!function_exists('term_exists')) {
    function term_exists($term, $taxonomy = '') {
        return ['term_id' => (string) crc32($term)];
    }
}
if (!function_exists('get_post_stati')) {
    function get_post_stati($args = []) {
        return !empty($args['exclude_from_search']) ? ['trash'] : ['draft', 'publish', 'trash'];
    }
}
if (!function_exists('update_meta_cache')) {
    function update_meta_cache($type, $ids) {
        return ($GLOBALS['wpdb']->fail_on ?? '') === 'metadata' ? false : [];
    }
}

require_once __DIR__ . '/post-queries.php';
if (!function_exists('get_post_meta')) {
    function get_post_meta($post_id, $key = '', $single = false) {
        $value = $GLOBALS['pausatf_test_post_meta'][$post_id][$key] ?? null;
        return $single ? ($value ?? '') : ($value === null ? [] : [$value]);
    }
}
if (!function_exists('update_post_meta')) {
    function update_post_meta($post_id, $key, $value) {
        $GLOBALS['pausatf_test_post_meta'][$post_id][$key] = $value;
        return true;
    }
}
if (!function_exists('get_current_user_id')) {
    function get_current_user_id() { return 17; }
}
if (!function_exists('wp_specialchars_decode')) {
    function wp_specialchars_decode($text, $mode) { return htmlspecialchars_decode($text, $mode); }
}
if (!function_exists('get_post')) {
    function get_post($post_id) {
        $post = $GLOBALS['pausatf_test_inserted_posts'][$post_id - 100] ?? null;
        if ($post === null) {
            return $post_id === 5 ? (object) [
                'ID' => 5, 'post_title' => 'Pat Runner', 'post_type' => 'pausatf_athlete', 'post_status' => 'publish',
            ] : null;
        }
        return (object) (['ID' => $post_id, 'post_status' => get_post_status($post_id)] + $post + [
            'post_author' => 17, 'post_password' => '', 'post_content' => '', 'post_excerpt' => '',
        ]);
    }
}
