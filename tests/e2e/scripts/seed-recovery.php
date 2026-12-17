<?php
/** Seed only a disposable WordPress E2E database, after the empty-state API checks. */
use PAUSATF\Results\CanonicalEventService;
use PAUSATF\Results\Storage\ResultCorrections;

if (!defined('WP_CLI') || !WP_CLI || PHP_SAPI !== 'cli') {
    exit(1);
}
global $wpdb;
if (DB_NAME !== 'wordpress_test' || $wpdb->prefix !== 'wp_'
    || !in_array(DB_HOST, ['db:3306', '127.0.0.1'], true)
    || !in_array(home_url(), ['http://wordpress', 'http://localhost:8080'], true)
    || $wpdb->get_var('SELECT DATABASE()') !== DB_NAME
    || $wpdb->get_var('SELECT COUNT(*) FROM wp_pausatf_results') !== '0') {
    WP_CLI::error('A fresh, empty WordPress E2E database is required.');
}

$service = new CanonicalEventService();
foreach ([1996, 2006, 2026] as $year) {
    $rows = [];
    for ($bib = 1; $bib <= 120; ++$bib) {
        $time = 960 + intdiv($bib, 2) * 12;
        $rows[] = [
            'athlete_name' => $bib === 1 ? 'María O’Neil' : sprintf('Fixture Runner %03d', $bib),
            'bib' => sprintf('%04d', $bib),
            'sex' => ['W', 'M', 'X'][$bib % 3],
            'club' => $bib % 2 ? "Runners' Club" : 'Valley A & B',
            'division' => $bib % 3 ? 'Open' : 'Masters',
            'place' => $bib === 120 ? null : $bib,
            'time_seconds' => $bib === 120 ? null : $time,
            'time_display' => $bib === 120 ? 'DNF' : sprintf('%d:%02d', intdiv($time, 60), $time % 60),
            'source_line' => $bib + 1,
        ];
    }
    $event = $service->import([
        'event_uid' => "restore-5k-{$year}",
        'name' => "Fixture 5K {$year}",
        'date' => "{$year}-03-17",
        'results' => $rows,
    ], true);
    if (is_wp_error($event) || $event['results_imported'] !== count($rows) || $event['status'] !== 'publish') {
        WP_CLI::error("Could not import the complete {$year} fixture.");
    }
    $id = $event['event_id'];
    if ((int) get_post_meta($id, '_pausatf_result_count', true) !== count($rows) || !get_permalink($id)) {
        WP_CLI::error("Incomplete metadata for {$year}.");
    }
    if ($year === 1996) {
        wp_set_current_user(1);
        $result_id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d ORDER BY id LIMIT 1", $id
        ));
        $preview = ResultCorrections::preview($id, $result_id);
        if (!$preview || $preview['row']['time_display'] !== '16:00'
            || ResultCorrections::change($id, $result_id, $preview['version'], 'time_display', '16:01', 'Recovery fixture correction') !== 'saved') {
            WP_CLI::error('Could not seed correction history for the recovery fixture.');
        }
        $preview = ResultCorrections::preview($id, $result_id);
        if (!$preview || ResultCorrections::change($id, $result_id, $preview['version'], 'undo', '', 'Recovery fixture reversal') !== 'saved'
            || count(ResultCorrections::history($id) ?? []) !== 2) {
            WP_CLI::error('Could not reverse the recovery fixture correction.');
        }
    }
}
WP_CLI::success('Seeded 360 results across three seasons and one corrected and reversed result.');
