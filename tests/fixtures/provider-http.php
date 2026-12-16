<?php
namespace {
    if (!class_exists('WP_Error')) {
        class WP_Error {}
    }
}
namespace PAUSATF\Results\Integrations {

function get_post($id) {
    return $GLOBALS['local_athletes'][$id] ?? null;
}
function get_posts($args) { return \PAUSATF\Results\get_posts($args); }
function get_post_stati() { return \PAUSATF\Results\get_post_stati(); }
function get_post_meta($id, $key, $single) { return \PAUSATF\Results\get_post_meta($id, $key, $single); }
function update_post_meta($id, $key, $value) {
    return \PAUSATF\Results\update_post_meta($id, $key, is_string($value) ? stripslashes($value) : $value);
}
function current_time($type) { return \PAUSATF\Results\current_time($type); }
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
