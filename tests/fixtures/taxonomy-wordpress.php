<?php
/** Isolated taxonomy registry for loading the plugin file. */
namespace PAUSATF\Results;

defined('ABSPATH') || define('ABSPATH', '/wordpress/');

function add_action(...$args): void {}
function add_filter(...$args): void {}
function register_activation_hook(...$args): void {}
function plugin_dir_path(string $file): string { return dirname($file) . '/'; }
function plugin_dir_url(string $file): string { return '/plugin/'; }
function plugin_basename(string $file): string { return basename($file); }
function taxonomy_exists(string $taxonomy): bool { return isset($GLOBALS['taxonomies'][$taxonomy]); }
function register_taxonomy(string $taxonomy, array|string $types, array $args): void {
    $GLOBALS['taxonomies'][$taxonomy] = ['object_type' => (array) $types, 'args' => $args];
}
function register_taxonomy_for_object_type(string $taxonomy, string $type): void {
    $GLOBALS['taxonomies'][$taxonomy]['object_type'][] = $type;
}
