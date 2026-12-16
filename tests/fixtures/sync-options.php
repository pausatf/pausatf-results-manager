<?php
/** Isolated cron and settings screen boundaries. */
require_once __DIR__ . '/integration-settings.php';
require_once __DIR__ . '/../../cron/class-sync-scheduler.php';

defined('PAUSATF_LEGACY_SOURCE_URL') || define('PAUSATF_LEGACY_SOURCE_URL', 'https://example.test/data/');
$GLOBALS['sync_events'] = [];
$GLOBALS['sync_writes'] = [];
$GLOBALS['batch_jobs'] = [];

function wp_date($format, $timestamp = null, $timezone = null) {
    return $format === 'Y' ? '2029' : 'Site local time';
}

function checked($checked, $current = true) {
    if ((string) $checked === (string) $current) {
        echo 'checked';
    }
}

function selected($selected, $current = true) {
    if ((string) $selected === (string) $current) {
        echo 'selected';
    }
}

function wp_get_schedules() {
    return array_fill_keys(['hourly', 'twicedaily', 'daily', 'weekly'], []);
}

function sync_event_key($hook, $args) {
    return $args ? $hook . ':' . serialize($args) : $hook;
}

function wp_get_scheduled_event($hook, $args = [], $timestamp = null) {
    if ($args && isset($GLOBALS['batch_jobs'][$hook][$args[0]])) {
        return (object) ['timestamp' => $GLOBALS['batch_jobs'][$hook][$args[0]]];
    }
    $events = $GLOBALS['sync_events'][sync_event_key($hook, $args)] ?? [];
    ksort($events);
    return $timestamp === null ? reset($events) : ($events[$timestamp] ?? false);
}

function wp_schedule_event($timestamp, $recurrence, $hook, $args = [], $wp_error = false) {
    $GLOBALS['sync_writes'][] = $recurrence;
    if (!empty($GLOBALS['reject_schedule'])) {
        return false;
    }
    if (empty($GLOBALS['ignore_schedule'])) {
        $key = sync_event_key($hook, $args);
        $GLOBALS['sync_events'][$key][$timestamp] = (object) ['timestamp' => $timestamp, 'schedule' => $recurrence];
    }
    return true;
}

function wp_unschedule_event($timestamp, $hook) {
    if (($GLOBALS['reject_removal'] ?? null) === $timestamp) {
        return false;
    }
    unset($GLOBALS['sync_events'][$hook][$timestamp]);
    return true;
}

function wp_clear_scheduled_hook($hook) {
    if (!empty($GLOBALS['reject_clear'])) {
        return false;
    }
    $count = count($GLOBALS['sync_events'][$hook] ?? []);
    unset($GLOBALS['sync_events'][$hook]);
    return $count;
}

function wp_next_scheduled($hook, $args = []) {
    return $GLOBALS['batch_jobs'][$hook][$args[0]] ?? false;
}

function wp_schedule_single_event($timestamp, $hook, $args = []) {
    if (!empty($GLOBALS['reject_schedule'])) {
        return false;
    }
    $GLOBALS['batch_jobs'][$hook][$args[0]] = $timestamp;
    return true;
}

function render_import_screen(array $post = []): string {
    return render_results_admin('import', $post, __DIR__ . '/../../admin/views/import.php');
}
