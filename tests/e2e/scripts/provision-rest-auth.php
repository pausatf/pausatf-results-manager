<?php

$admin_login = getenv('WP_ADMIN_USERNAME') ?: 'admin';
$admin = get_user_by('login', $admin_login);
if (!$admin instanceof WP_User) {
    WP_CLI::error('Could not find the E2E administrator.');
}

$login = 'rm-rest-subscriber-' . wp_generate_password(8, false, false);
$subscriber_id = wp_insert_user([
    'user_login' => $login,
    'user_pass' => wp_generate_password(32),
    'user_email' => $login . '@example.invalid',
    'role' => 'subscriber',
]);
if (is_wp_error($subscriber_id)) {
    WP_CLI::error('Could not create the E2E subscriber.');
}

$director_role = get_role('race_director');
if (!$director_role || !$director_role->has_cap('pausatf_race_director')) {
    WP_CLI::error('The plugin did not register the E2E race director role.');
}

$director_login = 'rm-rest-director-' . wp_generate_password(8, false, false);
$director_id = wp_insert_user([
    'user_login' => $director_login,
    'user_pass' => wp_generate_password(32),
    'user_email' => $director_login . '@example.invalid',
    'role' => 'race_director',
]);
if (is_wp_error($director_id)) {
    WP_CLI::error('Could not create the E2E race director.');
}

$credentials = [];
foreach ([
    'administrator' => ['id' => $admin->ID, 'username' => $admin_login],
    'subscriber' => ['id' => $subscriber_id, 'username' => $login],
    'race_director' => ['id' => $director_id, 'username' => $director_login],
] as $role => $user) {
    $application_password = WP_Application_Passwords::create_new_application_password(
        $user['id'],
        ['name' => 'Results Manager E2E ' . $role]
    );
    if (!is_array($application_password) || !isset($application_password[0])) {
        WP_CLI::error('Could not create the E2E application password.');
    }
    $credentials[$role] = [
        'id' => $user['id'],
        'username' => $user['username'],
        'password' => $application_password[0],
        'uuid' => $application_password[1]['uuid'] ?? null,
    ];
}

if (empty($credentials['administrator']['uuid']) || empty($credentials['subscriber']['uuid'])
    || empty($credentials['race_director']['uuid'])) {
    WP_CLI::error('Could not identify the E2E application passwords for cleanup.');
}

echo wp_json_encode($credentials, JSON_THROW_ON_ERROR);
