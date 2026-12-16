<?php
/** Minimal WordPress hooks and rendering helpers for isolated download tests. */
namespace PAUSATF\Results;

function did_action($hook): int {
    return in_array($hook, ['init', 'plugins_loaded'], true) ? 1 : 0;
}

function add_filter(...$args): void {}

function wp_enqueue_style(...$args): void {}

function wp_enqueue_script(...$args): void {}

function wp_unique_id($prefix): string {
    return $prefix . '1';
}

function absint($value): int {
    return abs((int) $value);
}

function header($value, $replace = true): void {
    $GLOBALS['download_headers'][] = $value;
}

function nocache_headers(): void {
    header('Cache-Control: no-cache');
}

function sanitize_file_name($value): string {
    return str_replace(' ', '-', $value);
}

function wp_die($message, $title = '', $args = []): never {
    throw new \RuntimeException($message, $args['response'] ?? 500);
}

function wp_unslash($value): string {
    return stripslashes($value);
}

function wp_verify_nonce($nonce, $action): bool {
    return $nonce === 'test-' . $action;
}

function home_url($path = ''): string {
    return 'https://example.test' . $path;
}

function wp_create_nonce($action): string {
    return 'test-' . $action;
}

function add_query_arg(array $args, string $url): string {
    return $url . '?' . http_build_query($args);
}

function esc_url($url): string {
    return esc_attr($url);
}

function language_attributes(): void {
    echo 'lang="fr-FR"';
}

function wp_date($format): string {
    return '2026-12-15';
}

function get_option($name, $default = false): string {
    return 'Y-m-d';
}

function admin_url($path = ''): string {
    return home_url('/wp-admin/' . $path);
}

function sanitize_key($key): string {
    return strtolower($key);
}

function wp_json_encode($value): string {
    return json_encode($value, JSON_THROW_ON_ERROR);
}

function update_meta_cache($type, $ids): array {
    global $wpdb;
    $rows = $wpdb->get_results('SELECT * FROM wp_postmeta ORDER BY rowid', ARRAY_A);
    foreach ($rows as $row) {
        if (in_array($row['post_id'], $ids, true)) {
            $GLOBALS['results_test_meta'][$row['post_id']][$row['meta_key']] ??= $row['meta_value'];
        }
    }
    return $GLOBALS['results_test_meta'] ?? [];
}
