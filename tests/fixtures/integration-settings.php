<?php
/** WordPress doubles for the process-isolated settings view tests. */

use PAUSATF\Results\FeatureManager;

require_once __DIR__ . '/../../includes/class-feature-manager.php';
require_once __DIR__ . '/../../admin/class-admin-settings.php';

$GLOBALS['settings_admin'] = true;
$GLOBALS['pausatf_test_options'] = [];
$GLOBALS['settings_writes'] = [];
FeatureManager::init();

$GLOBALS['wpdb'] = new class {
    public string $options = 'wp_options';

    public function prepare(string $sql, string $lock): string {
        return sprintf($sql, $lock);
    }

    public function get_var(string $sql): string {
        return '1';
    }
};

function get_option($name, $default = false) {
    return $GLOBALS['pausatf_test_options'][$name] ?? $default;
}

function update_option($name, $value, $autoload = null) {
    $GLOBALS['settings_writes'][] = $name;
    if (isset($GLOBALS['during_setting_update'])) {
        $callback = $GLOBALS['during_setting_update'];
        unset($GLOBALS['during_setting_update']);
        $callback();
    }
    if ($name === ($GLOBALS['settings_fail'] ?? null)) {
        return false;
    }
    $GLOBALS['pausatf_test_options'][$name] = $value;
    return true;
}

function wp_parse_args($args, $defaults) {
    return $args + $defaults;
}

function wp_unslash($value) {
    return stripslashes($value);
}

function current_user_can($permission) {
    return $GLOBALS['settings_admin'] && $permission === 'manage_options';
}

function wp_die($message, $title, $options) {
    throw new RuntimeException($message, $options['response']);
}

function wp_get_session_token() {
    return 'test-session';
}

function wp_hash($data, $scheme) {
    return hash_hmac('sha256', $data, $scheme);
}

function wp_create_nonce($action) {
    return wp_hash($action, 'nonce');
}

function wp_verify_nonce($nonce, $action) {
    return wp_create_nonce($action) === $nonce;
}

function wp_nonce_field($action) {
    echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce($action)) . '">';
}

function admin_url($path) {
    return 'https://example.test/wordpress/wp-admin/' . $path;
}

function add_query_arg($key, $value) {
    return '?' . $key . '=' . $value;
}

function sanitize_key($key) {
    return strtolower($key);
}

function esc_html__($text, $domain) {
    return esc_html($text);
}

function esc_html_e($text, $domain) {
    echo esc_html__($text, $domain);
}

function esc_url($url) {
    return esc_attr($url);
}

function esc_js($text) {
    return addslashes($text);
}

function render_integration_settings(array $submission = [], ?string $template = null): string {
    $_GET = ['tab' => 'integrations'];
    $_SERVER['REQUEST_METHOD'] = $submission ? 'POST' : 'GET';
    $_POST = wp_slash($submission);
    ob_start();
    try {
        require $template ?? __DIR__ . '/../../admin/views/settings.php';
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}
