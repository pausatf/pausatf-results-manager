<?php
/** WordPress boundaries for isolated claim and dashboard tests. No mail leaves the fixture. */
namespace PAUSATF\Results;

const EP_PAGES = 4096;
const DAY_IN_SECONDS = 86400;

function has_post_thumbnail($id) { return false; }
function esc_attr__($text, $domain) { return esc_attr($text); }
function did_action($hook) { return $hook === 'init' ? 1 : 0; }
function add_filter(...$args) {}
function add_rewrite_endpoint(...$args) {}
function register_post_type($type, $args) { $GLOBALS['profile_types'][$type] = $args; }
function add_shortcode($tag, $callback) { $GLOBALS['profile_shortcodes'][$tag] = $callback; }
function do_action($name, ...$args) { $GLOBALS['profile_actions'][] = [$name, ...$args]; }
function current_time($type) { return '2026-01-01 12:00:00'; }
function clean_post_cache($id) {}
function get_current_user_id() { return $GLOBALS['actor']; }
function current_user_can($cap) { return $cap === 'manage_options' && get_current_user_id() === 1; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function get_user_by($field, $id) {
    return in_array($id, [1, 2, 3], true)
        ? (object) ['user_login' => 'user' . $id, 'user_email' => "user$id@example.test"] : false;
}
function get_option($key) { return 'admin@example.test'; }
function is_email($value) { return filter_var($value, FILTER_VALIDATE_EMAIL); }
function get_user_meta($id, $key, $single = false) {
    $values = (array) ($GLOBALS['profile_users'][$id][$key] ?? []);
    return $single ? ($values[0] ?? '') : $values;
}
function add_user_meta($id, $key, $value, $unique) {
    if (isset($GLOBALS['profile_users'][$id][$key])) {
        return false;
    }
    $GLOBALS['profile_users'][$id][$key] = $value;
    return 1;
}
function delete_user_meta($id, $key, $value) {
    if (get_user_meta($id, $key, true) !== $value) {
        return false;
    }
    unset($GLOBALS['profile_users'][$id][$key]);
    return true;
}
function update_post_meta($id, $key, $value) {
    if (($GLOBALS['fail_meta'] ?? '') === $key) {
        return false;
    }
    $GLOBALS['results_test_meta'][$id][$key] = $value;
    return true;
}
function add_post_meta($id, $key, $value, $unique) {
    return !isset($GLOBALS['results_test_meta'][$id][$key]) && update_post_meta($id, $key, $value);
}
function delete_post_meta($id, $key, $value = '') {
    if (($GLOBALS['fail_delete'] ?? '') === $key
        || ($value !== '' && get_post_meta($id, $key, true) !== (string) $value)) {
        return false;
    }
    unset($GLOBALS['results_test_meta'][$id][$key]);
    return true;
}
function wp_insert_post($args, $wp_error) {
    global $wpdb;
    if (!empty($GLOBALS['insert_error'])) {
        return 0;
    }
    $insert = $wpdb->db->prepare('INSERT INTO wp_posts(post_title,post_type,post_status) VALUES (?,?,?)');
    $insert->execute([$args['post_title'], $args['post_type'], $args['post_status']]);
    $id = (int) $wpdb->db->lastInsertId();
    $GLOBALS['results_test_meta'][$id] = $args['meta_input'];
    return $id;
}
function get_posts($args) {
    $pending = [];
    foreach ($GLOBALS['results_test_meta'] as $id => $meta) {
        $post = get_post($id);
        if (!$post || $post->post_type !== $args['post_type'] || $post->post_status !== $args['post_status']) {
            continue;
        }
        foreach ($args['meta_query'] as $test) {
            if (($meta[$test['key']] ?? null) !== $test['value']) {
                continue 2;
            }
        }
        $pending[] = $id;
    }
    return $pending;
}
function get_post_status($id) { return get_post($id)->post_status; }
function wp_update_post($args, $wp_error) {
    global $wpdb;
    if (!empty($GLOBALS['update_error'])) {
        return 0;
    }
    $wpdb->db->prepare('UPDATE wp_posts SET post_status=? WHERE ID=?')->execute([$args['post_status'], $args['ID']]);
    if (!empty($GLOBALS['drop_owner']) && $args['post_status'] === 'publish') {
        unset($GLOBALS['results_test_meta'][40]['_pausatf_claimed_by']);
    }
    return $args['ID'];
}
function wp_generate_password($size, $special) { return bin2hex(random_bytes(intdiv($size, 2))); }
function wp_mail($recipient, $subject, $body) {
    $GLOBALS['profile_mail'][] = [$recipient, $subject, $body];
    if (isset($GLOBALS['during_mail'])) {
        $operation = $GLOBALS['during_mail'];
        unset($GLOBALS['during_mail']);
        $operation();
    }
    return empty($GLOBALS['fail_mail']);
}
function get_page_by_path($path) { return null; }
function get_permalink($id = 0) { return "/athletes/$id"; }
function home_url($path = '') { return 'https://example.test' . $path; }
function admin_url($path) { return home_url('/wp-admin/' . $path); }
function esc_url($url) { return esc_attr($url); }
function add_query_arg($key, $value, $url = null) {
    return is_array($key) ? $value . '?' . http_build_query($key) : $url . '?' . http_build_query([$key => $value]);
}
function wp_create_nonce($action) { return $action; }
function wp_referer_field() {}
function wp_nonce_field($action, $name = '_wpnonce', $referer = true, $echo = true) {
    $field = '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($action) . '">';
    if ($echo) {
        echo $field;
    }
    return $field;
}
function check_admin_referer($action, $key = '_wpnonce') {
    if ($action !== ($_POST[$key] ?? null)) {
        throw new \RuntimeException('nonce', 403);
    }
}
function check_ajax_referer($action, $key) { check_admin_referer($action, $key); }
function nocache_headers() {}
function wp_die($message, $title, $args) { throw new \RuntimeException($message, $args['response']); }
function wp_safe_redirect($url, $status) { throw new \RuntimeException($url, $status); }
function wp_get_referer() { return '/my-results/'; }
function wp_send_json_error($message, $status) { throw new \RuntimeException($message, $status); }
function wp_send_json($data) { $GLOBALS['claim_reply'] = $data; throw new \RuntimeException('ajax', 200); }
