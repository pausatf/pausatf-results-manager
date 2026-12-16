<?php
/** WordPress boundaries for the file and provider tests, loaded in an isolated process. */
namespace PAUSATF\Results;

function get_option($key, $default = null) {
    return $key === ListedSex::SCHEMA_OPTION ? ListedSex::SCHEMA_VERSION : $default;
}
function get_current_user_id() { return $GLOBALS['provider_user'] ?? 17; }
function add_option($key, $value, $deprecated, $autoload) {
    if (isset($GLOBALS['locks'][$key])) {
        return false;
    }
    $GLOBALS['locks'][$key] = $value;
    return true;
}
function delete_option($key) { unset($GLOBALS['locks'][$key]); }
function get_post_stati() { return ['draft', 'publish', 'trash']; }
function update_meta_cache($type, $ids) { $GLOBALS['primed_meta'][] = $ids; }
function get_posts($args) {
    $q = $GLOBALS['wpdb']->db->prepare('SELECT post_id FROM wp_postmeta WHERE meta_key = ? AND meta_value = ?');
    $q->execute([$args['meta_key'], $args['meta_value']]);
    $ids = $q->fetchAll(\PDO::FETCH_COLUMN);
    return array_values(array_filter($ids, static fn($id) => get_post_status($id) !== 'trash'
        || (is_array($args['post_status']) && in_array('trash', $args['post_status'], true))));
}
function get_post_meta($id, $key, $single) {
    $q = $GLOBALS['wpdb']->db->prepare('SELECT meta_value FROM wp_postmeta WHERE post_id = ? AND meta_key = ?');
    $q->execute([$id, $key]);
    return $single ? $q->fetchColumn() : $q->fetchAll(\PDO::FETCH_COLUMN);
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
    $id = 43 + count($GLOBALS['created']);
    $GLOBALS['created'][] = $args;
    $GLOBALS['wpdb']->db->prepare('INSERT INTO wp_posts VALUES (?, ?, ?)')->execute([$id, $args['post_type'], $args['post_status']]);
    foreach ($args['meta_input'] as $key => $value) {
        if (($GLOBALS['drop_meta'] ?? '') !== $key) {
            update_post_meta($id, $key, $value);
        }
    }
    return $id;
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
function do_action(...$args) {
    $GLOBALS['notifications'][] = $args;
    if (isset($GLOBALS['import_listener']) && $args[0] === 'pausatf_results_imported') {
        ($GLOBALS['import_listener'])();
    }
}

function check_ajax_referer($action, $field) {
    if (($_POST[$field] ?? null) !== $action) {
        throw new UploadResponse(false, 'nonce', 403);
    }
}
function user_can($user, $cap) { return $GLOBALS['director'] && $cap === 'pausatf_race_director'; }
function current_user_can($cap) { return $GLOBALS['upload'] && $cap === 'upload_files'; }
function wp_specialchars_decode($text, $mode) { return htmlspecialchars_decode($text, $mode); }
function get_post($id) {
    if ($id >= 43 && isset($GLOBALS['created'][$id - 43])) {
        return (object) [
            'post_author' => 17, 'post_type' => 'pausatf_event', 'post_status' => get_post_status($id),
            'post_title' => stripslashes($GLOBALS['created'][$id - 43]['post_title']), 'post_content' => '', 'post_excerpt' => '',
        ];
    }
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

namespace PAUSATF\Results\Tests;

function create_import_tables(\PDO $db): void {
    $db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT);
        INSERT INTO wp_posts VALUES (42,'pausatf_event','publish'), (9,'post','publish'), (8,'pausatf_event','trash');
        CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT);
        CREATE TABLE wp_pausatf_results (id INTEGER PRIMARY KEY AUTOINCREMENT, event_id INTEGER, athlete_id INTEGER,
            athlete_name TEXT, athlete_age INTEGER, bib TEXT, place INTEGER, time_seconds INTEGER, time_display TEXT,
            pace TEXT, club TEXT, division TEXT, division_place INTEGER, sex TEXT, sex_listed TEXT, points NUMERIC,
            payout NUMERIC, created_at TEXT DEFAULT CURRENT_TIMESTAMP, raw_data TEXT);
        INSERT INTO wp_pausatf_results (id, event_id, athlete_name, raw_data) VALUES (1,42,'Original Runner','{}');
        INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (42,'_pausatf_result_count','1');");
}
