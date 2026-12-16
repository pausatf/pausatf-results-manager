<?php
/** Club registration and localization doubles for isolated tests. */
namespace PAUSATF\Results;

function post_type_exists($type): bool {
    return isset($GLOBALS['club_types'][$type]);
}

function taxonomy_exists($taxonomy): bool {
    return isset($GLOBALS['club_taxonomies'][$taxonomy]);
}

function register_post_type($type, $args): void {
    $GLOBALS['club_types'][$type] = $args;
}

function register_taxonomy($taxonomy, $type, $args): void {
    $GLOBALS['club_taxonomies'][$taxonomy] = [$type, $args];
}

function _n($single, $plural, $count, $domain): string {
    return $count === 1 ? $single : $plural;
}
