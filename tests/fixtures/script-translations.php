<?php
/** Isolated WordPress asset hooks for script translation tests. */
namespace PAUSATF\Results;

function did_action(string $hook): int { return 0; }
function add_action(...$args): void {}
function add_filter(...$args): void {}
function add_shortcode(...$args): void {}
function register_activation_hook(...$args): void {}
function plugin_dir_path(string $file): string { return dirname($file) . '/'; }
function plugin_dir_url(string $file): string { return '/plugin/'; }
function plugin_basename(string $file): string { return basename($file); }
function wp_enqueue_style(...$args): void {}
function wp_enqueue_script(...$args): void {}
function wp_register_style(...$args): void {}
function wp_register_script(...$args): void {}
function wp_create_nonce(string $action): string { return 'nonce-' . $action; }
function admin_url(string $path): string { return '/wp-admin/' . $path; }
function wp_localize_script(string $handle, string $object_name, array $data): void {
    $GLOBALS['pausatf_localized_scripts'][$object_name] = $data;
}
