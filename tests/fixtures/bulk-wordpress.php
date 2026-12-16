<?php
/** Post hooks and AJAX boundaries for isolated bulk profile tests. */
namespace PAUSATF\Results;

function get_current_user_id() { return 17; }
function wp_set_object_terms($id, $terms, $taxonomy) {
    $GLOBALS['profile_terms'][$id][$taxonomy] = array_values($terms);
    return [1];
}
function wp_get_object_terms($id, $taxonomy, $args) {
    if ($args['fields'] !== 'tt_ids') {
        throw new \RuntimeException();
    }
    return empty($GLOBALS['drop_terms']) && !empty($GLOBALS['profile_terms'][$id][$taxonomy]) ? [1] : [];
}
function add_filter(...$args) {}
function current_user_can($cap, $id) {
    return $cap === 'edit_post' && $id !== ($GLOBALS['denied_event'] ?? null);
}
function wp_insert_post($args, $error) {
    global $wpdb;
    if (!empty($GLOBALS['fail_insert'])) {
        return new \WP_Error('insert');
    }
    $stmt = $wpdb->db->prepare('INSERT INTO wp_posts(post_title,post_type,post_status,post_author) VALUES (?,?,?,?)');
    $stmt->execute([stripslashes($args['post_title']), $args['post_type'], $args['post_status'], $args['post_author']]);
    $id = (int) $wpdb->db->lastInsertId();
    if (isset($GLOBALS['after_draft'])) {
        $GLOBALS['after_draft']($id);
    }
    return $id;
}
function wp_update_post($args, $error) {
    global $wpdb;
    if (!empty($GLOBALS['fail_publish'])) {
        return new \WP_Error('publish');
    }
    $wpdb->db->prepare('UPDATE wp_posts SET post_status=? WHERE ID=?')->execute([$args['post_status'], $args['ID']]);
    $GLOBALS['profile_meta'][$args['ID']] = $args['meta_input'];
    $save = $wpdb->db->prepare('INSERT INTO wp_postmeta VALUES (?, ?, ?)');
    foreach ($args['meta_input'] as $key => $value) {
        $save->execute([$args['ID'], $key, $value]);
    }
    if (isset($GLOBALS['after_publish'])) {
        $GLOBALS['after_publish']($args['ID']);
    }
    return $args['ID'];
}

namespace PAUSATF\Results\Admin;

function wp_verify_nonce($token, $action) { return $token === $action; }
function get_post_type_object($type) {
    return (object) ['cap' => (object) ['create_posts' => 'edit_posts', 'publish_posts' => 'publish_posts']];
}
function get_option($name, $default) { return '2'; }
function wp_send_json_error($message) {
    $GLOBALS['bulk_error'] = $message;
    throw new \RuntimeException('rejected');
}
function wp_send_json_success($data) {
    $GLOBALS['bulk_response'] = $data;
    throw new \RuntimeException('success');
}
