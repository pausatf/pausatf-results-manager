<?php
/** WordPress boundaries for the CSV tests, loaded in an isolated process. */
namespace PAUSATF\Results;

function get_option($key, $default = null) {
    return $key === ListedSex::SCHEMA_OPTION ? ListedSex::SCHEMA_VERSION : $default;
}
function get_current_user_id() { return 17; }
function add_option($key, $value, $deprecated, $autoload) {
    if (isset($GLOBALS['locks'][$key])) {
        return false;
    }
    $GLOBALS['locks'][$key] = $value;
    return true;
}
function delete_option($key) { unset($GLOBALS['locks'][$key]); }
function get_posts($args) {
    $q = $GLOBALS['wpdb']->db->prepare('SELECT post_id FROM wp_postmeta WHERE meta_key = ? AND meta_value = ?');
    $q->execute([$args['meta_key'], $args['meta_value']]);
    return $q->fetchAll(\PDO::FETCH_COLUMN);
}
function get_post_meta($id, $key, $single) {
    $q = $GLOBALS['wpdb']->db->prepare('SELECT meta_value FROM wp_postmeta WHERE post_id = ? AND meta_key = ?');
    $q->execute([$id, $key]);
    return $q->fetchColumn();
}
function delete_post_meta($id, $key) {
    $GLOBALS['wpdb']->db->prepare('DELETE FROM wp_postmeta WHERE post_id = ? AND meta_key = ?')->execute([$id, $key]);
}
function update_post_meta($id, $key, $value) {
    delete_post_meta($id, $key);
    return $GLOBALS['wpdb']->db->prepare('INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, ?, ?)')
        ->execute([$id, $key, $value]);
}
function current_time($type) { return '2026-12-15 00:00:00'; }
function is_wp_error($value) { return false; }
function wp_insert_post($args, $error = false) {
    $GLOBALS['created'][] = $args;
    $GLOBALS['wpdb']->db->prepare('INSERT INTO wp_posts VALUES (43, ?, ?)')->execute([$args['post_type'], $args['post_status']]);
    foreach ($args['meta_input'] as $key => $value) {
        update_post_meta(43, $key, $value);
    }
    return 43;
}
function wp_update_post($args, $error = false) {
    if (!empty($GLOBALS['reject_publish'])) {
        return 0;
    }
    $GLOBALS['wpdb']->db->prepare('UPDATE wp_posts SET post_status = ? WHERE ID = ?')->execute([$args['post_status'], $args['ID']]);
    return $args['ID'];
}
function get_post_status($id) {
    $query = $GLOBALS['wpdb']->db->prepare('SELECT post_status FROM wp_posts WHERE ID = ?');
    $query->execute([$id]);
    return $query->fetchColumn();
}
function do_action(...$args) { $GLOBALS['notifications'][] = $args; }

function check_ajax_referer($action, $field) {
    if (($_POST[$field] ?? null) !== $action) {
        throw new UploadResponse(false, 'nonce', 403);
    }
}
function user_can($user, $cap) { return $GLOBALS['director'] && $cap === 'pausatf_race_director'; }
function current_user_can($cap) { return $GLOBALS['upload'] && $cap === 'upload_files'; }
function get_post($id) {
    return (object) [
        'post_author' => $id === 7 ? 16 : 17, 'post_type' => $id === 9 ? 'post' : 'pausatf_event',
        'post_status' => $id === 8 ? 'trash' : 'publish',
    ];
}
function is_uploaded_file($path) { return ($GLOBALS['uploaded_file'] ?? null) === $path; }
final class UploadResponse extends \RuntimeException {
    public function __construct(public bool $success, string $message, ?int $status = null) {
        parent::__construct($message, $status ?? 200);
    }
}
function wp_send_json_error($message, $code = null) { throw new UploadResponse(false, $message, $code); }
function wp_send_json_success($response) { throw new UploadResponse(true, $response['message']); }
function _n($one, $many, $count, $domain) { return $count === 1 ? $one : $many; }
function wp_unslash($s) { return stripslashes($s); }
