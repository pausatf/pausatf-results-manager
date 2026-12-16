<?php
namespace {
    if (!class_exists('WP_Error')) {
        class WP_Error {}
    }
}
namespace PAUSATF\Results\Integrations {

function get_option($name, $default = false) { return 'fixture'; }
function wp_remote_get($url, $args = []) {
    $GLOBALS['requests'][] = [$url, $args];
    return array_shift($GLOBALS['http']) ?? ['response' => ['code' => 503], 'body' => ''];
}
function wp_remote_retrieve_response_code($response) { return $response['response']['code']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function is_wp_error($value) { return $value instanceof \WP_Error; }
}

namespace PAUSATF\Results {
function wp_set_object_terms($id, $term, $taxonomy) {
    if (empty($GLOBALS['drop_terms'])) {
        $GLOBALS['race_terms'][$id][$taxonomy] = [$term];
    }
    return [7];
}
function wp_get_object_terms($id, $taxonomy, $args) {
    return array_map('crc32', $GLOBALS['race_terms'][$id][$taxonomy] ?? []);
}
function term_exists($term, $taxonomy) {
    return ['term_id' => (string) crc32($term)];
}
}
