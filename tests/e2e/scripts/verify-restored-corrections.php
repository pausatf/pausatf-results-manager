<?php
/** Exercise the immutable correction journal against the isolated restored database. */
use PAUSATF\Results\Storage\ResultCorrections;

if (!defined('WP_CLI') || !WP_CLI || PHP_SAPI !== 'cli') {
    exit(1);
}
global $wpdb;
$expected = getenv('RESTORE_DATABASE') ?: '';
if (!preg_match('/^rm_restore_[a-f0-9]{16}$/D', $expected) || DB_NAME !== $expected
    || !in_array(DB_HOST, ['db:3306', '127.0.0.1'], true)
    || $wpdb->get_var('SELECT DATABASE()') !== $expected) {
    WP_CLI::error('Correction recovery must run against its isolated restored database.');
}

$event_id = (int) $wpdb->get_var($wpdb->prepare(
    "SELECT p.ID FROM {$wpdb->posts} p
     INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_pausatf_event_uid'
     WHERE m.meta_value = %s AND p.post_type = 'pausatf_event' AND p.post_status = 'publish'",
    'restore-5k-1996'
));
$result_id = (int) $wpdb->get_var($wpdb->prepare(
    "SELECT id FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d ORDER BY id LIMIT 1",
    $event_id
));
wp_set_current_user(1);
$history = ResultCorrections::history($event_id);
$preview = ResultCorrections::preview($event_id, $result_id);
if ($event_id < 1 || $result_id < 1 || !is_array($history) || count($history) !== 2
    || !$preview || $preview['row']['time_display'] !== '16:00' || (int) $preview['row']['time_seconds'] !== 960) {
    WP_CLI::error('Restored correction history or original result values are unavailable.');
}

if (ResultCorrections::change(
    $event_id, $result_id, $preview['version'], 'time_display', '16:02', 'Post-restore correction check'
) !== 'saved') {
    WP_CLI::error('Could not correct a result after restoring its history.');
}
$preview = ResultCorrections::preview($event_id, $result_id);
if (!$preview || $preview['row']['time_display'] !== '16:02' || (int) $preview['row']['time_seconds'] !== 962
    || ResultCorrections::change($event_id, $result_id, $preview['version'], 'undo', '', 'Post-restore reversal check') !== 'saved') {
    WP_CLI::error('Could not reverse a correction after restoring its history.');
}
$history = ResultCorrections::history($event_id);
$preview = ResultCorrections::preview($event_id, $result_id);
if (!is_array($history) || count($history) !== 4 || !$preview
    || $preview['row']['time_display'] !== '16:00' || (int) $preview['row']['time_seconds'] !== 960) {
    WP_CLI::error('Post-restore correction history did not retain the original result values.');
}
WP_CLI::success('Restored correction history remained readable and reversible.');
