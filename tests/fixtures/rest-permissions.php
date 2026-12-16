<?php
/** Isolated REST route registration doubles. */

$GLOBALS['rest_permission_capabilities'] = [];
$GLOBALS['rest_permission_routes'] = [];

function current_user_can(string $capability, mixed ...$args): bool {
    return in_array($capability, $GLOBALS['rest_permission_capabilities'], true);
}

function register_rest_route(string $namespace, string $route, array $args): bool {
    $GLOBALS['rest_permission_routes'][$route] = $args;
    return true;
}
