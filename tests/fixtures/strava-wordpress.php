<?php
/** WordPress doubles for Strava OAuth callback tests. */

use PAUSATF\Results\Integrations\StravaSync;

require_once __DIR__ . '/../../includes/integrations/class-strava-sync.php';

$GLOBALS['strava_user_id'] = 42;
$GLOBALS['strava_http_requests'] = [];
$GLOBALS['strava_stop_at_http'] = false;
$GLOBALS['strava_http_response'] = [
    'body' => json_encode([
        'access_token' => 'access-token',
        'refresh_token' => 'refresh-token',
        'expires_at' => 1234567890,
        'athlete' => ['id' => 123],
    ]),
];
$GLOBALS['pausatf_test_options'] = [];
$GLOBALS['pausatf_test_options']['pausatf_strava_client_id'] = 'client-id';
$GLOBALS['pausatf_test_options']['pausatf_strava_client_secret'] = 'client-secret';

function get_option($name, $default = false) {
    return $GLOBALS['pausatf_test_options'][$name] ?? $default;
}

function get_current_user_id(): int {
    return $GLOBALS['strava_user_id'];
}

function wp_create_nonce($action): string {
    return 'nonce:' . $action;
}

function wp_verify_nonce($nonce, $action): int|false {
    return $nonce === wp_create_nonce($action) ? 1 : false;
}

function wp_unslash($value) {
    return is_string($value) ? stripslashes($value) : $value;
}

function esc_html__($text, $domain = 'default'): string {
    return esc_html(__($text, $domain));
}

function wp_die($message = '', $title = '', $args = []): never {
    throw new StravaWpDie($message, $args['response'] ?? 500);
}

function wp_remote_post($url, $args = []): array|WP_Error {
    $GLOBALS['strava_http_requests'][] = [$url, $args];
    if ($GLOBALS['strava_stop_at_http']) {
        throw new StravaTokenExchangeStarted();
    }
    return $GLOBALS['strava_http_response'];
}

function is_wp_error($response): bool {
    return $response instanceof WP_Error;
}

function wp_remote_retrieve_body($response): string {
    return $response['body'] ?? '';
}

final class StravaWpDie extends RuntimeException {}
final class StravaTokenExchangeStarted extends RuntimeException {}
