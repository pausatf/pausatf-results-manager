<?php
namespace PAUSATF\Results;

define('PAUSATF_RESULTS_URL', '/plugin/');
define('PAUSATF_RESULTS_VERSION', 'test');

final class DirectorReply extends \RuntimeException {
    public function __construct(string $message, int $code, public bool $success = false) {
        parent::__construct($message, $code);
    }
}
function wp_send_json_error($message, $code = null) { throw new DirectorReply($message, $code ?? 200); }
function wp_send_json_success($data) { $GLOBALS['reply'] = $data; throw new DirectorReply($data['message'], 200, true); }
function wp_die($message, $title, $args) { throw new DirectorReply($message, $args['response']); }
function check_ajax_referer($action, $key) {
    if (!wp_verify_nonce($_POST[$key], $action)) {
        throw new DirectorReply('nonce', 403);
    }
}
function check_admin_referer($action, $key) { check_ajax_referer($action, $key); }
function wp_verify_nonce($token, $action) { return $token === wp_create_nonce($action); }
function wp_create_nonce($action) { return hash('sha256', $action); }
function _n($one, $many, $count, $domain) { return $count === 1 ? $one : $many; }
function wp_get_referer() { return '/portal'; }
function wp_referer_field() { echo '<input type="hidden" name="_wp_http_referer" value="/portal">'; }
function wp_enqueue_script(...$args) { $GLOBALS['scripts'][] = $args; }
function wp_enqueue_style(...$args) {}
function wp_localize_script(...$args) {}
function wp_unique_id($prefix) { static $i = 0; return $prefix . ++$i; }
function get_current_user_id() { return 17; }
function current_user_can($cap) { return $GLOBALS['access'][$cap] ?? false; }
function user_can($id, $cap) { return $id === 17 && current_user_can($cap); }
function is_user_logged_in() { return $GLOBALS['logged_in']; }
function home_url($path) { return $path; }
function wp_login_url($path) { return '/login'; }
function admin_url($path) { return '/wp-admin/' . $path; }
function remove_query_arg($args) { return '/portal'; }
function add_query_arg($name, $id, $base) { return $base . '?' . $name . '=' . $id; }
function get_edit_post_link($id, $context) { return null; }
function get_permalink($id = 0) { return '/events/' . $id; }
function esc_html__($text, $domain) { return esc_html($text); }
function esc_html_e($text, $domain) { echo esc_html($text); }
function esc_attr_e($text, $domain) { echo esc_attr($text); }
function esc_url($url) { return esc_attr($url); }
function esc_url_raw($url, $schemes) { return $url; }
function selected($a, $b) { if ($a === $b) { echo 'selected'; } }
function number_format_i18n($value) { return number_format($value); }
function sanitize_textarea_field($s) { return sanitize_text_field($s); }
function wp_specialchars_decode($text, $mode) { return htmlspecialchars_decode($text, $mode); }
function wp_unslash($s) { return stripslashes($s); }
function wp_slash($value) { return is_array($value) ? array_map(__FUNCTION__, $value) : (is_string($value) ? addslashes($value) : $value); }
function get_post($id) { return $GLOBALS['events'][$id] ?? null; }
function get_posts($args) {
    $GLOBALS['event_queries'][] = $args;
    return array_values($GLOBALS['events']);
}
function get_post_meta($id, $key, $single) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function get_the_terms($id, $taxonomy) { return $id === 1 ? false : [(object) ['name' => 'Track & Field']]; }
function is_wp_error($result) { return $result instanceof \Exception; }
function wp_insert_post($args, $error) {
    $GLOBALS['writes'][] = $args;
    $GLOBALS['meta'][99] = $args['meta_input'];
    $GLOBALS['events'][99] = (object) (['ID' => 99, 'post_title' => str_replace('&', '&amp;', stripslashes($args['post_title']))] + $args);
    return $GLOBALS['insert_return'] ?? 99;
}
function wp_update_post($args, $error) {
    $GLOBALS['writes'][] = $args;
    if (!isset($GLOBALS['update_return'])) {
        $GLOBALS['events'][$args['ID']]->post_title = str_replace('&', '&amp;', stripslashes($args['post_title']));
        $GLOBALS['events'][$args['ID']]->post_status = $args['post_status'];
    }
    return $GLOBALS['update_return'] ?? $args['ID'];
}
function wp_set_object_terms($id, $value, $key) {
    $GLOBALS['terms'][$key] = $value;
    return $GLOBALS['term_return'] ?? [1];
}
