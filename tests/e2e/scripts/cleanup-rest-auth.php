<?php

declare(strict_types=1);

$json = getenv('WP_REST_AUTH_JSON');
$credentials = is_string($json) ? json_decode($json, true) : null;
if (!is_array($credentials)) {
    return;
}

require_once ABSPATH . 'wp-admin/includes/user.php';

foreach (['administrator', 'subscriber'] as $role) {
    $user = $credentials[$role] ?? null;
    if (!is_array($user) || !isset($user['id'], $user['uuid'])) {
        continue;
    }
    WP_Application_Passwords::delete_application_password((int) $user['id'], (string) $user['uuid']);
    if ($role === 'subscriber') {
        wp_delete_user((int) $user['id']);
    }
}
