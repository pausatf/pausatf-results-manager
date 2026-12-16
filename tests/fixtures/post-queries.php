<?php
/** Shared post lookups for importer and cleanup tests. */
if (!function_exists('get_posts')) {
    function get_posts($args = []) {
        $GLOBALS['pausatf_test_post_queries'][] = $args;
        if (($args['meta_key'] ?? '') === '_pausatf_athlinks_id') {
            $matches = array_filter($GLOBALS['pausatf_test_post_meta'] ?? [], static fn($meta) =>
                ($meta['_pausatf_athlinks_id'] ?? null) === $args['meta_value']);
            return array_keys($matches);
        }
        return $GLOBALS['pausatf_test_posts_by_type'][$args['post_type'] ?? ''] ?? [];
    }
}
