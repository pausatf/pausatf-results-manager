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
    $previous = get_option($name);
    if (isset($GLOBALS['settings_sanitize'][$name])) {
        $value = $GLOBALS['settings_sanitize'][$name]($value);
        if ($previous === false) {
            $value = $GLOBALS['settings_sanitize'][$name]($value);
        }
    }
    if ($value === $previous) {
        return false;
    }
    $GLOBALS['pausatf_test_options'][$name] = $value;
    $hook = ($previous === false ? 'add_option_' : 'update_option_') . $name;
    foreach ($GLOBALS['pausatf_test_hooks'][$hook] ?? [] as [$callback]) {
        $callback();
    }
    return true;
}

function register_setting($option_group, $option_name, $args = []) {
    $GLOBALS['settings_sanitize'][$option_name] = $args['sanitize_callback'] ?? null;
}

function wp_parse_args($args, $defaults) {
    return $args + $defaults;
}

function wp_unslash($value) {
    return stripslashes($value);
}

function current_user_can($permission, ...$args) {
    return $GLOBALS['settings_admin'] && $permission === 'manage_options';
}

function wp_die($message = '', $title = '', $args = []) {
    $status = is_int($args) ? $args : ($args['response'] ?? 500);
    throw new RuntimeException($message, is_int($title) ? $title : $status);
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

function checked($checked, $current = true, $display = true) {
    $attribute = (string) $checked === (string) $current ? ' checked="checked"' : '';
    if ($display) {
        echo $attribute;
    }
    return $attribute;
}

function wp_nonce_field($action = -1, $name = '_wpnonce', $referer = true, $display = true) {
    $html = '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr(wp_create_nonce($action)) . '">';
    if ($referer) {
        $html .= '<input type="hidden" name="_wp_http_referer" value="' . esc_attr($_SERVER['REQUEST_URI'] ?? '') . '">';
    }
    if ($display) {
        echo $html;
    }
    return $html;
}

function admin_url($path) {
    return 'https://example.test/wordpress/wp-admin/' . $path;
}

function add_query_arg(...$args) {
    $changes = is_array($args[0]) ? $args[0] : [$args[0] => $args[1]];
    $url = $args[is_array($args[0]) ? 1 : 2] ?? false;
    $uri = $url === false ? ($_SERVER['REQUEST_URI'] ?? '') : $url;
    [$path, $query] = array_pad(explode('?', $uri, 2), 2, '');
    parse_str($query, $current);
    $params = array_filter(array_replace($current, $changes), static fn($value) => $value !== false);
    return $params ? $path . '?' . http_build_query($params) : $path;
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
    return render_results_admin('integrations', $submission, $template);
}

function render_results_admin(string $tab, array $submission = [], ?string $template = null, array $query = []): string {
    $_GET = ['tab' => $tab] + $query;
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
