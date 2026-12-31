<?php
/** Run only in the fresh WordPress fixture created by wordpress-bootstrap.php. */
declare(strict_types=1);

use PAUSATF\Results\Admin\AdminImport;
use PAUSATF\Results\Admin\AdminSettings;
use PAUSATF\Results\Integrations\USATFVerification;
use PAUSATF\Results\ResultsImporter;
use PAUSATF\Results\AthleteClaim;
use PAUSATF\Results\AthleteDashboard;
use PAUSATF\Results\PublicResults;
use PAUSATF\Results\EventSummaryCache;
use PAUSATF\Results\FeatureManager;
use PAUSATF\Results\CSVImporter;
use PAUSATF\Results\Integrations\HyTekImporter;
use PAUSATF\Results\Storage\ImportLocks;
use PAUSATF\Results\Storage\ResultCorrections;

$root = getenv('PAUSATF_ARCHIVE_WP_TEST_PATH');
$db = getenv('PAUSATF_ARCHIVE_WP_TEST_DB');
if (PHP_SAPI !== 'cli' || !$root || !$db || !str_starts_with($db, 'archive_wordpress_test_')) {
    throw new RuntimeException('An isolated WordPress CLI fixture is required.');
}
require $root . '/wp-load.php';
if (DB_NAME !== $db || wp_get_environment_type() !== 'local' || !get_option('pausatf_archive_test_fixture')
    || !str_starts_with(home_url(), 'http://127.0.0.1:')) {
    throw new RuntimeException('Unexpected WordPress environment.');
}

function check_import(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function import_event(array $record): WP_REST_Response {
    $request = new WP_REST_Request('POST', '/pausatf/v1/events/import');
    $request->set_header('Content-Type', 'application/json');
    $request->set_body(json_encode($record, JSON_THROW_ON_ERROR));
    return rest_do_request($request);
}

$record = [
    'event_uid' => 'fixture-' . wp_generate_uuid4(),
    'name' => 'Winter 5K',
    'description' => 'Original race description',
    'startDate' => '1996-12-01T09:00:00-08:00',
    'endDate' => '1996-12-01T11:00:00-08:00',
    'eventStatus' => 'cancelled',
    'location' => ['name' => 'North Park', 'address' => ['addressLocality' => 'Auburn'], 'hasMap' => 'https://example.invalid/map?q=Winter%205K&ref=1%2B2'],
    'organizer' => ['name' => 'Local Club', 'url' => 'https://example.invalid/Local%20Club'],
    'registration_url' => 'https://example.invalid/register%2F5K',
    'import_confidence' => 0.875,
    'date' => '1996-12-01',
    'publish' => true,
    'results' => [
        ['athlete_name' => 'María Runner', 'bib' => '003', 'sex' => 'W', 'place' => 1, 'time_seconds' => 990],
        ['athlete_name' => 'Alex Runner', 'bib' => '004', 'sex' => 'X', 'place' => 2, 'time_seconds' => 1020],
    ],
];
wp_set_current_user(get_user_by('login', 'archive-subscriber')->ID);
check_import(import_event($record)->get_status() === 403, 'Subscriber import must be denied.');
wp_set_current_user(get_user_by('login', 'archive-producer')->ID);
$response = import_event($record);
check_import($response->get_status() === 200 && $response->get_data()['results_imported'] === 2, 'Initial import failed.');
$id = (int) $response->get_data()['event_id'];
$partial = array_intersect_key($record, array_flip(['name', 'event_uid', 'publish']));
$partial['registration_url'] = 'Closed';
$updated = import_event($partial);
check_import($updated->get_status() === 200 && (int) $updated->get_data()['event_id'] === $id, 'Partial reimport failed.');
check_import(sanitize_meta('_pausatf_registration_url', 'Closed', 'post', 'pausatf_event') === '', 'Label became a URL.');
check_import(get_post_field('post_content', $id) === $record['description'], 'Partial update cleared description.');
foreach ([
    'start_datetime' => $record['startDate'],
    'end_datetime' => $record['endDate'],
    'event_status' => 'cancelled',
    'venue_name' => 'North Park',
    'address_locality' => 'Auburn',
    'registration_status' => 'closed',
    'organizer_name' => 'Local Club',
    'map_url' => $record['location']['hasMap'],
    'organizer_url' => $record['organizer']['url'],
    'registration_url' => $record['registration_url'],
    'import_confidence' => '0.875',
] as $key => $expected) {
    check_import(get_post_meta($id, '_pausatf_' . $key, true) === $expected, "Changed event field $key.");
}
$producer = get_current_user_id();
$subscriber = get_user_by('login', 'archive-subscriber')->ID;
wp_set_current_user($subscriber);
check_import(user_can($producer, 'edit_post_meta', $id, '_pausatf_map_url'), 'Delegated producer check failed.');
check_import(!current_user_can('edit_post_meta', $id, '_pausatf_map_url'), 'Subscriber can edit metadata.');
wp_set_current_user($producer);
check_import(import_event(array_replace($record, ['import_confidence' => 1.5]))->get_status() === 400, 'Invalid confidence accepted.');
check_import(get_post_meta($id, '_pausatf_import_confidence', true) === '0.875', 'Rejected confidence was stored.');
$rows = static function () use ($wpdb, $id): array {
    return $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d ORDER BY id", $id
    ), ARRAY_A);
};
$before = $rows();
check_import(count($before) === 2 && $before[0]['bib'] === '003' && $before[1]['sex_listed'] === 'X', 'Source data changed.');
check_import(json_decode($before[0]['raw_data'], true)['athlete_name'] === 'María Runner', 'Raw name did not round-trip.');
$before_actions = did_action('pausatf_results_imported');
$original_hash = get_post_meta($id, '_pausatf_source_hash', true);

$record['publish'] = false;
$record['name'] = 'Uncommitted title';
$record['results'][] = $record['results'][0];
check_import(import_event($record)->get_status() === 400, 'Duplicate row was accepted.');

// The first INSERT succeeds. Force the second to exceed the actual VARCHAR(100) column.
$html = '<h1>Replacement</h1><table><tr><th>Place</th><th>Name</th><th>Club</th></tr>'
    . '<tr><td>1</td><td>New Runner</td><td>Club A</td></tr>'
    . '<tr><td>2</td><td>Second Runner</td><td>' . str_repeat('x', 101) . '</td></tr></table>';
$result = (new ResultsImporter())->import_from_html($html, ['event_id' => $id]);
check_import(!$result['success'], 'Truncated result was accepted.');
check_import($rows() === $before, 'Replacement changed original IDs, raw rows or timestamps.');
check_import(get_post_status($id) === 'publish' && get_the_title($id) === 'Winter 5K', 'Failed import changed the post.');
check_import(get_post_meta($id, '_pausatf_source_hash', true) === $original_hash, 'Failed import changed provenance.');
check_import((int) get_post_meta($id, '_pausatf_result_count', true) === 2, 'Stored result count changed.');
check_import(did_action('pausatf_results_imported') === $before_actions, 'Failed import notified listeners.');

// Reject the whole replacement when the second printed section is incomplete.
$printed = "<pre>Winter 5K\nPlace Name Bib Time\n1. María Runner   003  14:13.01</pre>"
    . "<pre>Place Name Bib Time\n2. 李 明   004  14:91</pre>";
$first_page = "<pre>Winter 5K\nPlace Name Bib Time\n1. Ana Runner  003  15:00</pre>";
foreach ([
    $printed,
    $first_page . "<pre>8 km Results\nPlace Name Bib Time\n1. Bob Runner  004  28:00</pre>",
    $first_page . "<pre>Place\tName\tBib\tTime\tPace\n2\tJo Li\t004\t\t5:10</pre>",
    $first_page . "<pre>Place Name Bib Time\n2. Jo Li  004  16:00   3. Bob Runner  005</pre>",
] as $invalid_printout) {
    $rejected = (new ResultsImporter())->import_from_html($invalid_printout, ['event_id' => $id]);
    check_import(!$rejected['success'] && $rejected['parser'] === 'pre', 'Invalid second section accepted.');
}
check_import($rows() === $before && get_the_title($id) === 'Winter 5K', 'A partial printout changed the event.');
check_import(did_action('pausatf_results_imported') === $before_actions, 'Partial printout notified listeners.');

// A failed fetch or parse must remain eligible for the next scheduled sync.
foreach ([503 => $html, 200 => '<p>Results pending</p>'] as $code => $body) {
    $url = 'https://example.invalid/' . wp_generate_uuid4() . '.html';
    $response_filter = static fn() => ['response' => ['code' => $code], 'body' => $body];
    add_filter('pre_http_request', $response_filter);
    try {
        $failed = (new ResultsImporter())->import_from_url($url, ['event_id' => $id]);
    } finally {
        remove_filter('pre_http_request', $response_filter);
    }
    $status = $wpdb->get_var($wpdb->prepare(
        "SELECT status FROM {$wpdb->prefix}pausatf_imports WHERE source_url = %s", $url
    ));
    check_import(!$failed['success'] && $status === 'failed' && $rows() === $before, 'Invalid URL import was marked complete.');
}

$corrected = '<h1>Replacement</h1><table><tr><th>Place</th><th>Name</th><th>City</th><th>State</th><th>Club</th></tr>'
    . '<tr><td>1</td><td>New Runner</td><td>San Jos&eacute;</td><td>CA</td><td>Club A</td></tr>'
    . '<tr><td>2</td><td>Second Runner</td><td></td><td></td><td>Club B</td></tr></table>';
$result_id = (int) $before[0]['id'];
$original_url = get_permalink($id);
$version = ResultCorrections::preview($id, $result_id)['version'];
wp_set_current_user(get_user_by('login', 'archive-subscriber')->ID);
check_import(ResultCorrections::preview($id, $result_id) === null, 'Subscriber saw history.');
check_import(ResultCorrections::change($id, $result_id, $version, 'club', 'ABC', 'Review') === 'denied', 'Subscriber wrote a result.');
wp_set_current_user(get_user_by('login', 'archive-producer')->ID);
// Another writer owns this event. A timed-out correction must leave no partial history.
$writer = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$timeout = (int) $wpdb->get_var('SELECT @@SESSION.innodb_lock_wait_timeout');
try {
    check_import($writer->query('START TRANSACTION') !== false, 'Could not start second transaction.');
    check_import((int) $writer->get_var($writer->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $id
    )) === $id, 'Could not lock the fixture event.');
    check_import($wpdb->query('SET SESSION innodb_lock_wait_timeout = 1') !== false, 'Could not set lock timeout.');
    check_import(ResultCorrections::change($id, $result_id, $version, 'club', 'ABC', 'Busy') === 'failed', 'Ignored event lock.');
    check_import($rows() === $before && ResultCorrections::history($id) === [], 'Lock timeout left a partial correction.');
} finally {
    $writer->query('ROLLBACK');
    $writer->close();
    $wpdb->query("SET SESSION innodb_lock_wait_timeout = $timeout");
}
check_import(ResultCorrections::change($id, $result_id, $version, 'club', 'ABC', 'Team sheet') === 'saved', 'Correction failed.');
require_once dirname(__DIR__, 2) . '/includes/integrations/class-strava-sync.php';
$strava = new \PAUSATF\Results\Integrations\StravaSync();
check_import(!$strava->link_result_to_activity($result_id, 781), 'Activity link invalidated a pending correction.');
$expected = $before;
$expected[0]['club'] = 'ABC';
check_import($rows() === $expected, 'Correction changed source data or another row.');
check_import(count(get_post_meta($id, '_pausatf_result_change')) === 1, 'Journal cache was stale.');
check_import(ResultCorrections::change($id, $result_id, $version, 'club', 'DEF', 'Old form') === 'stale', 'Stale form accepted.');
$blocked = (new ResultsImporter())->import_from_html($corrected, ['event_id' => $id]);
check_import(!$blocked['success'] && $rows() === $expected, 'Replacement overwrote a correction.');
$version = ResultCorrections::preview($id, $result_id)['version'];
check_import(ResultCorrections::change($id, $result_id, $version, 'undo', '', 'Reviewed') === 'saved', 'Undo failed.');
check_import($rows() === $before && get_permalink($id) === $original_url, 'Undo changed result identity or URL.');
check_import(count(get_post_meta($id, '_pausatf_result_change')) === 2, 'Undo removed history.');
check_import(did_action('pausatf_result_corrected') === 2, 'Wrong change notification count.');
check_import(did_action('pausatf_results_imported') === $before_actions, 'Corrections sent import notifications.');

check_import($strava->link_result_to_activity($result_id, 781), 'Activity link failed after undo.');
$linked = json_decode($rows()[0]['raw_data'], true, flags: JSON_THROW_ON_ERROR);
check_import($linked['strava_activity_id'] === 781, 'Activity link was not stored.');
unset($linked['strava_activity_id']);
check_import($linked === json_decode($before[0]['raw_data'], true), 'Link changed other source fields.');

$reject_update = static fn(bool $empty, array $post): bool => $empty || (int) ($post['ID'] ?? 0) === $id;
add_filter('wp_insert_post_empty_content', $reject_update, 10, 2);
try {
    $partial = (new ResultsImporter())->import_from_html($corrected, ['event_id' => $id]);
} finally {
    remove_filter('wp_insert_post_empty_content', $reject_update);
}
$pending = get_post_meta($id, '_pausatf_pending_result_update', true);
check_import(!$partial['success'] && ($pending['rows'] ?? 0) === 2, 'Failed post update was not recorded.');
check_import(did_action('pausatf_results_imported') === $before_actions, 'Partial import notified listeners.');

$retry = (new ResultsImporter())->import_from_html($corrected, ['event_id' => $id]);
check_import(!metadata_exists('post', $id, '_pausatf_pending_result_update'), 'Successful retry left a pending update.');
check_import($retry['success'] && array_column($rows(), 'club') === ['Club A', 'Club B'], 'Corrected retry failed.');
check_import(did_action('pausatf_results_imported') === $before_actions + 1, 'Retry must notify listeners once.');
$city_source = json_decode($rows()[0]['raw_data'], true, flags: JSON_THROW_ON_ERROR);
check_import($city_source['city_raw'] === 'San José' && $city_source['state_raw'] === 'CA', 'Printed home fields changed.');
check_import(PublicResults::project($rows())[0]['raw_data'] === null, 'Imported source evidence became public.');
$csv = tempnam(sys_get_temp_dir(), 'pausatf-fixture');
check_import($csv !== false, 'Could not create a temporary CSV.');
try {
    $csv_importer = new CSVImporter();
    $existing = $rows();
    $count = get_post_meta($id, '_pausatf_result_count', true);
    file_put_contents($csv, "Place,Name,Division Place,Bib,Sex,Time\n3,Zoë Runner,1,008,W,18:30\n4,,2,009,F,18:40\n");
    check_import(!$csv_importer->import_from_file($csv, ['event_id' => $id, 'replace' => true])['success'], 'Malformed CSV accepted.');
    check_import($rows() === $existing && get_post_meta($id, '_pausatf_result_count', true) === $count, 'Invalid CSV mutated event.');
    $source = "Place,Name,Division Place,Bib,Sex,Time\n";
    for ($i = 3; $i <= 305; ++$i) {
        $source .= sprintf("%d,Zoë Runner,%d,%05d,W,18:30\n", $i, $i - 2, $i);
    }
    file_put_contents($csv, $source);
    $event_post = PublicResults::post($id);
    check_import($event_post !== null, 'Event is unavailable before append.');
    $summary = EventSummaryCache::for_event($event_post, '');
    check_import($summary['total'] === 2, 'Incorrect initial summary.');
    $queries = $wpdb->num_queries;
    check_import(EventSummaryCache::for_event($event_post, '') === $summary && $queries === $wpdb->num_queries,
        'Repeated table summary missed the WordPress object cache.');
    $added = $csv_importer->import_from_file($csv, ['event_id' => $id]);
    $all = $rows();
    check_import($added['success'] && $added['imported'] === 303 && count($all) === 305, 'CSV append failed.');
    check_import(array_slice($all, 0, 2) === $existing && $all[2]['bib'] === '00003', 'CSV changed original IDs or bib.');
    check_import((int) $all[2]['place'] === 3 && (int) $all[2]['division_place'] === 1, 'CSV lost division place.');
    check_import((int) get_post_meta($id, '_pausatf_result_count', true) === 305, 'CSV count cache stale.');
    check_import(EventSummaryCache::for_event($event_post, '')['total'] === 305, 'CSV summary cache stale.');

    // The reader still has the published post in its local WordPress object cache.
    $writer = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $previous_query = $_GET;
    try {
        check_import($writer->update($wpdb->posts, ['post_status' => 'draft'], ['ID' => $id]) === 1,
            'Could not withdraw the event.');
        $_GET = ['pausatf_table_' . $id => ['page' => '2']];
        $withdrawn = do_shortcode('[pausatf_results_table event_id="' . $id . '"]');
        check_import(str_contains($withdrawn, 'Event not found') && !str_contains($withdrawn, 'pausatf-total-count'),
            'A withdrawn event still disclosed a cached summary.');
    } finally {
        $_GET = $previous_query;
        $writer->update($wpdb->posts, ['post_status' => 'publish'], ['ID' => $id]);
        $writer->close();
        clean_post_cache($id);
    }
    file_put_contents($csv, "Name,Bib,Place,Time,Sex,Division Place\nZoë Runner,00305,305,18:30,W,303\n");
    check_import(!$csv_importer->import_from_file($csv, ['event_id' => $id])['success'], 'Duplicate past first page accepted.');
    check_import($rows() === $all && did_action('pausatf_results_imported') === $before_actions + 2, 'Failed replay changed rows or notified listeners.');
    check_import(get_permalink($id) === $original_url, 'CSV changed event URL.');
} finally {
    unlink($csv);
}

// Director uploads must use the current event owner, even if get_post() is cached.
$director = (int) get_post_field('post_author', $id);
check_import($director > 0, 'Fixture needs an event owner.');
$options = ['event_id' => $id, 'results_only' => true, 'director_id' => $director];
$other = (int) get_user_by('login', 'archive-subscriber')->ID;
$notice_count = did_action('pausatf_results_imported');
$portal_html = str_replace('New Runner', 'Portal Runner', $corrected);
$parser = new ResultsImporter();
check_import($wpdb->update($wpdb->posts, ['post_author' => $other], ['ID' => $id]) === 1, 'Could not transfer fixture.');
try {
    $denied = $parser->import_from_html($portal_html, $options + ['replace' => true]);
    check_import(!$denied['success'] && $rows() === $all, 'Previous owner replaced results.');
} finally {
    check_import($wpdb->update($wpdb->posts, ['post_author' => $director], ['ID' => $id]) === 1, 'Could not restore owner.');
    clean_post_cache($id);
}
check_import($parser->import_from_html($portal_html, $options)['success'], 'Director HTML append failed.');
$appended = $rows();
check_import(count($appended) === 307 && array_slice($appended, 0, 305) === $all, 'HTML changed earlier rows.');
check_import(!$parser->import_from_html($portal_html, $options)['success'] && $rows() === $appended, 'HTML replay changed rows.');
$path = tempnam(sys_get_temp_dir(), 'pausatf-meet');
check_import($path !== false, 'Could not create meet fixture.');
try {
    $meet = sprintf("D1%-12s%-20s%-20s%-6sF01011990 36\n D3%-12s%-4s%-8s%-4s\n",
        '007', 'Runner', 'Kay', 'PAC', '007', '105', '4:30.00', '1');
    $hytek = new HyTekImporter();
    file_put_contents($path, $meet . "\tE2relay\n");
    check_import(!$hytek->import($path, $options + ['replace' => true])['success'] && $rows() === $appended,
        'A partial meet replaced results.');
    file_put_contents($path, $meet);
    check_import($hytek->import($path, $options + ['replace' => true])['success'], 'Meet replacement failed.');
    $finish = $rows();
    check_import(count($finish) === 1 && $finish[0]['athlete_name'] === 'Kay Runner'
        && (int) $finish[0]['time_seconds'] === 270 && $finish[0]['athlete_id'] === null
        && json_decode($finish[0]['raw_data'], true)['athlete_id'] === '007', 'Meet identity or time changed.');
    check_import(!$hytek->import($path, $options)['success'] && $rows() === $finish, 'Meet replay changed rows.');
} finally {
    unlink($path);
}
check_import((int) get_post_meta($id, '_pausatf_result_count', true) === 1
    && did_action('pausatf_results_imported') === $notice_count + 2, 'Wrong director count or notifications.');
check_import(get_permalink($id) === $original_url && get_the_title($id) === 'Winter 5K'
    && get_post_status($id) === 'publish', 'Director upload changed the calendar post.');

// Ranked age groups must fit the original MySQL age column and retain their source spelling.
$group_event = wp_insert_post(['post_type' => 'pausatf_event', 'post_title' => 'Age group fixture', 'post_status' => 'draft'], true);
check_import(is_int($group_event) && $group_event > 0, 'Could not create age group fixture.');
$group_options = ['event_id' => $group_event, 'results_only' => true];
$group_html = '<table><tr><td>Place</td><td>Name</td><td>Age</td><td>Age Group</td><td>Time</td><td>Pace</td></tr>'
    . '<tr><td>13</td><td>Group Fixture</td><td>47</td><td>3 F 45- 49</td><td>17:15</td><td>5:33</td></tr></table>';
$group_import = new ResultsImporter();
check_import($group_import->import_from_html($group_html, $group_options)['success'], 'Ranked age group rejected.');
$group_rows = static fn() => $wpdb->get_results($wpdb->prepare(
    "SELECT * FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d", $group_event
), ARRAY_A);
$group_saved = $group_rows();
check_import(count($group_saved) === 1 && (int) $group_saved[0]['athlete_age'] === 47
    && $group_saved[0]['sex_listed'] === 'F' && (int) $group_saved[0]['division_place'] === 3
    && json_decode($group_saved[0]['raw_data'], true)['age_group_raw'] === '3 F 45- 49', 'Age or group changed.');
check_import(!$group_import->import_from_html($group_html, $group_options)['success'], 'Ranked result duplicated.');
$bad_group = str_replace('3 F 45- 49', '3 F 45-', $group_html);
check_import(!$group_import->import_from_html($bad_group, $group_options + ['replace' => true])['success']
    && $group_saved === $group_rows(), 'Invalid band replaced an event.');


// No credentials or live network. Exercise WordPress publication and cache
// invalidation with the same provider client and repository as site code.
// These integrations are off by default, so the plugin has not loaded them.
foreach (['timing-systems', 'ultrasignup-import', 'runsignup-integration'] as $integration) {
    require_once dirname(__DIR__, 2) . "/includes/integrations/class-{$integration}.php";
}
$timing = new class extends \PAUSATF\Results\Integrations\WebscorerClient {
    public function get_race(string $race_id): ?array {
        return ['id' => $race_id, 'name' => 'Winter 10K', 'date' => '1998-02-14'];
    }

    public function get_results(string $race_id): array {
        return [
            ['name' => 'Zoë Runner', 'bib' => '003', 'time' => '35:42', 'gender' => 'X'],
            ['name' => 'Kai Runner', 'bib' => '007', 'time' => 'DNF'],
        ];
    }
};
$notices = did_action('pausatf_results_imported');
$reject_publish = static fn(bool $empty, array $post): bool => $empty
    || ($post['post_type'] === 'pausatf_event' && $post['post_status'] === 'publish');
add_filter('wp_insert_post_empty_content', $reject_publish, 10, 2);
try {
    $failed = $timing->import_race('winter-98');
} finally {
    remove_filter('wp_insert_post_empty_content', $reject_publish);
}
$race = (int) ($failed['event_id'] ?? 0);
check_import(!$failed['success'] && $race > 0 && get_post_status($race) === 'draft', 'Failed timing publication lost its draft.');
check_import(get_post_meta($race, '_pausatf_event_date', true) === '1998-02-14', 'Race date changed.');
check_import((int) get_post_meta($race, '_pausatf_result_count', true) === 2, 'Timing count missing.');
check_import(did_action('pausatf_results_imported') === $notices, 'Draft notified listeners.');
$read_race = static fn(): array => $wpdb->get_results($wpdb->prepare(
    "SELECT * FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d ORDER BY id", $race
), ARRAY_A);
$stored = $read_race();
check_import(count($stored) === 2 && $stored[0]['bib'] === '003', 'Timing result lost.');
check_import(json_decode($stored[0]['raw_data'], true) === $timing->get_results('winter-98')[0], 'Timing source changed.');
$retry = $timing->import_race('winter-98');
check_import($retry['success'] && $retry['event_id'] === $race && get_post_status($race) === 'publish', 'Timing retry failed.');
check_import(!metadata_exists('post', $race, '_pausatf_provider_pending'), 'Publication left a pending marker.');
$race_url = get_permalink($race);
$again = $timing->import_race('winter-98');
check_import(!$again['success'] && $again['event_id'] === $race, 'Timing replay created another event.');
check_import($read_race() === $stored && get_permalink($race) === $race_url, 'Timing retry changed IDs, sources or URL.');
check_import(did_action('pausatf_results_imported') === $notices + 1, 'Timing retry sent the wrong number of notices.');

check_import((bool) wp_trash_post($race), 'Could not trash the test race.');
$trashed = $timing->import_race('winter-98');
check_import(!$trashed['success'] && $trashed['event_id'] === $race, 'Trashed race was duplicated.');
check_import((bool) wp_untrash_post($race) && $read_race() === $stored, 'Restored race lost results.');

// Calendar listeners can change the competition day after the rows commit.
$move_race = static function ($meta_id, $event_id, $key): void {
    if ($key === '_pausatf_result_count') {
        update_post_meta($event_id, '_pausatf_event_start', '2026-10-11 08:00:00');
    }
};
add_action('added_post_meta', $move_race, 10, 3);
try {
    $moved = $timing->import_race('rescheduled');
} finally {
    remove_action('added_post_meta', $move_race);
}
$moved_id = (int) ($moved['event_id'] ?? 0);
check_import(!$moved['success'] && $moved_id > 0 && get_post_status($moved_id) === 'draft', 'Published a rescheduled race.');
check_import((int) get_post_meta($moved_id, '_pausatf_result_count', true) === 2, 'Lost the rescheduled results.');
check_import(!$timing->import_race('rescheduled')['success'], 'Retry published on a different day.');
check_import(did_action('pausatf_results_imported') === $notices + 1, 'Rescheduled draft notified listeners.');

$trail = new \PAUSATF\Results\Integrations\UltraSignupImport();
$fixture = static function ($pre, $args, $url) {
    if ($url !== 'https://ultrasignup.com/results_event.aspx?did=72') {
        return $pre;
    }
    return [
        'response' => ['code' => 200],
        'body' => '<h1>Winter 50 km</h1>February 14, 1998<br>Location: Auburn, CA'
            . '<table id="list"><tr><th>Place</th><th>Runner</th><th>Bib</th><th>Time</th></tr>'
            . '<tr><th scope="row">1</th><td>Zoë Runner</td><td>0003</td><td>5:04:59.1</td></tr></table>',
    ];
};
// A calendar listener can change the season after the batch commits.
$change_season = static function ($meta_id, $event_id, $key): void {
    if ($key === '_pausatf_result_count') {
        wp_set_object_terms($event_id, '1999', 'pausatf_season');
    }
};
add_filter('pre_http_request', $fixture, 10, 3);
try {
    add_action('added_post_meta', $change_season, 10, 3);
    try {
        $changed = $trail->import_race(72);
    } finally {
        remove_action('added_post_meta', $change_season);
    }
    $trail_id = (int) ($changed['event_id'] ?? 0);
    check_import(!$changed['success'] && $trail_id > 0 && get_post_status($trail_id) === 'draft', 'Published under a different season.');
    check_import(!$trail->import_race(72)['success'] && has_term('1999', 'pausatf_season', $trail_id), 'Retry replaced an edited season.');
    $read_trail = static fn(): array => $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d ORDER BY id", $trail_id
    ), ARRAY_A);
    $original_trail = $read_trail();
    check_import(count($original_trail) === 1 && $original_trail[0]['bib'] === '0003', 'Trail draft lost its result.');
    wp_set_object_terms($trail_id, '1998', 'pausatf_season');
    $first = $trail->import_race(72);
    $repeat = $trail->import_race(72);
} finally {
    remove_filter('pre_http_request', $fixture);
}
check_import($first['success'] && $first['imported'] === 1, 'Trail race import failed.');
check_import($first['event_id'] === $trail_id && $read_trail() === $original_trail, 'Trail retry replaced saved results.');
check_import(!$repeat['success'] && $repeat['event_id'] === $trail_id, 'Trail race duplicated.');
check_import(get_post_meta($trail_id, '_pausatf_event_date', true) === '1998-02-14', 'Trail date changed.');
check_import(has_term('1998', 'pausatf_season', $trail_id), 'Trail season missing.');
check_import(has_term('Mountain/Ultra/Trail', 'pausatf_event_type', $trail_id), 'Trail event type missing.');
check_import(did_action('pausatf_results_imported') === $notices + 2, 'Trail notice did not fire once.');

// Two editions share a race ID. The provider's event ID is not a WordPress ID.
$client_option = static fn() => 'offline-fixture';
$feed = static function ($pre, $args, $url) {
    if (wp_parse_url($url, PHP_URL_HOST) !== 'api.runsignup.com') {
        return $pre;
    }
    parse_str(wp_parse_url($url, PHP_URL_QUERY), $params);
    $event = (int) ($params['event_id'] ?? 0);
    $set = [
        'individual_result_set_id' => $event + 100, 'public_results' => 'T',
        'preliminary_results' => 'F', 'num_finishers' => 1,
    ];
    $payload = match (wp_parse_url($url, PHP_URL_PATH)) {
        '/rest/race/22' => ['race' => [
            'race_id' => 22, 'name' => 'Winter Road Race', 'is_private_race' => 'F', 'is_draft_race' => 'F',
            'next_date' => '03/02/2027', 'events' => [
                ['event_id' => 33, 'name' => '5K', 'start_time' => '02/14/1998 08:00'],
                ['event_id' => 34, 'name' => '5K', 'start_time' => '02/13/1999 08:00'],
            ],
        ]],
        '/rest/race/22/results/get-result-sets' => ['individual_results_sets' => [$set]],
        '/rest/race/22/results/get-results' => ['individual_results_sets' => [$set + ['results' => [[
            'result_id' => 1000 + $event, 'first_name' => 'Rae', 'last_name' => 'Runner',
            'user' => ['first_name' => 'Rae', 'last_name' => 'Runner', 'age' => 66],
            'clock_time' => '18:12.4', 'place' => 1, 'dob' => '1960-03-01', 'bib' => '', 'bib_num' => '0007',
        ]]]]],
        default => throw new RuntimeException('Unexpected RunSignup endpoint.'),
    };
    return ['response' => ['code' => 200], 'body' => wp_json_encode($payload)];
};
add_filter('pre_option_pausatf_runsignup_api_key', $client_option);
add_filter('pre_option_pausatf_runsignup_api_secret', $client_option);
add_filter('pre_http_request', $feed, 10, 3);
try {
    $registration = new \PAUSATF\Results\Integrations\RunSignUpIntegration();
    $edition = $registration->import_race_results(22, ['event_id' => 33]);
    $next = $registration->import_race_results(22, ['event_id' => 34]);
    check_import($edition['success'] && $next['success'] && $edition['event_id'] !== $next['event_id'], 'Editions conflated.');
    $earlier = $edition['event_id'];
    check_import(get_post_meta($earlier, '_pausatf_event_date', true) === '1998-02-14', 'RunSignup history changed.');
    check_import(get_post_meta($next['event_id'], '_pausatf_event_date', true) === '1999-02-13', 'Incorrect edition date.');
    $original = $wpdb->get_row($wpdb->prepare(
        "SELECT id, bib, time_seconds, athlete_age FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d", $earlier
    ), ARRAY_A);
    check_import($original['bib'] === '0007' && (int) $original['time_seconds'] === 1093, 'RunSignup time or bib lost.');
    check_import((int) $original['athlete_age'] === 37, 'RunSignup used the wrong age for the 1998 edition.');
    check_import((int) $wpdb->get_var($wpdb->prepare(
        "SELECT athlete_age FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d", $next['event_id']
    )) === 38, 'RunSignup used the wrong age for the 1999 edition.');
    check_import((bool) wp_trash_post($earlier), 'Could not test recoverable event.');
    $again = $registration->import_race_results(22, ['event_id' => 33]);
    check_import(!$again['success'] && $again['event_id'] === $earlier, 'Trashed race duplicated.');
    check_import((bool) wp_untrash_post($earlier), 'Could not restore event.');
    check_import((int) $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d", $earlier
    )) === (int) $original['id'], 'Restoring the race changed its result.');
    check_import(did_action('pausatf_results_imported') === $notices + 4, 'Unexpected edition notices.');
} finally {
    remove_filter('pre_http_request', $feed);
    remove_filter('pre_option_pausatf_runsignup_api_key', $client_option);
    remove_filter('pre_option_pausatf_runsignup_api_secret', $client_option);
}

// The optional integration stays disabled. Intercept its HTTP calls locally.
require_once dirname(__DIR__, 2) . '/includes/integrations/class-athlinks-integration.php';
$local = wp_insert_post(['post_type' => 'pausatf_athlete', 'post_status' => 'publish', 'post_title' => 'History Fixture'], true);
check_import(is_int($local) && $local > 0, 'Could not create the athlete fixture.');
$results = [[
    'raceId' => 10, 'athleteId' => 77, 'resultId' => 123, 'raceName' => 'Winter History',
    'raceDate' => '1998-02-14T23:30:00-08:00', 'distance' => '5K', 'gunTime' => 1012001,
]];
$history_feed = static function ($pre, $args, $url) use (&$results) {
    if (wp_parse_url($url, PHP_URL_HOST) !== 'api.athlinks.com') {
        return $pre;
    }
    check_import(wp_parse_url($url, PHP_URL_PATH) === '/v1/athletes/77/results', 'Unexpected history request.');
    return ['response' => ['code' => 200], 'body' => wp_json_encode(['results' => $results])];
};
add_filter('pre_option_pausatf_athlinks_api_key', $client_option);
add_filter('pre_http_request', $history_feed, 10, 3);
try {
    $history = new \PAUSATF\Results\Integrations\AthlinksIntegration();
    $first = $history->sync_athlete_results($local, 77);
    check_import($first['success'] && $first['imported'] === 1, 'Initial history import failed.');
    $history_rows = static function () use ($wpdb, $local) {
        return $wpdb->get_results($wpdb->prepare(
            "SELECT id, event_id, raw_data FROM {$wpdb->prefix}pausatf_results WHERE athlete_id = %d ORDER BY id", $local
        ), ARRAY_A);
    };
    $initial = $history_rows();
    check_import(count($initial) === 1, 'History did not link the athlete.');
    $event = (int) $initial[0]['event_id'];
    $results[] = ['resultId' => 12, 'gunTime' => 1013000] + $results[0];
    $second = $history->sync_athlete_results($local, 77);
    check_import($second['success'] && $second['imported'] === 1 && $second['skipped'] === 1, 'History append failed.');
    $again = $history->sync_athlete_results($local, 77);
    check_import($again['success'] && $again['skipped'] === 2, 'History retry changed results.');
    $after = $history_rows();
    check_import(count($after) === 2 && $after[0] === $initial[0] && (int) $after[1]['event_id'] === $event, 'History changed.');
    check_import(get_post_meta($event, '_pausatf_result_count', true) === '2', 'Incorrect history count.');
    check_import(did_action('pausatf_results_imported') === $notices + 6, 'Unexpected history notices.');

    $previous = '2020-01-01 00:00:00';
    update_post_meta($local, '_pausatf_athlinks_synced', $previous);
    $results = [
        ['resultId' => 456, 'raceId' => 11, 'raceName' => 'Winter 5K'] + $results[0],
        ['resultId' => 789, 'raceId' => 12, 'raceName' => 'Spring 5K'] + $results[0],
    ];
    // Simulate another request withdrawing the athlete while this request
    // still has the published post in its local WordPress object cache.
    $withdraw = static function () use ($local, $wpdb) {
        get_post($local);
        $wpdb->update($wpdb->posts, ['post_status' => 'draft'], ['ID' => $local]);
    };
    add_action('pausatf_results_imported', $withdraw);
    try {
        $partial = $history->sync_athlete_results($local, 77);
    } finally {
        remove_action('pausatf_results_imported', $withdraw);
        clean_post_cache($local);
        wp_update_post(['ID' => $local, 'post_status' => 'publish']);
    }
    check_import(!$partial['success'] && $partial['imported'] === 1, 'History continued after athlete withdrawal.');
    check_import(count($history_rows()) === 3, 'Withdrawal changed the wrong number of results.');
    check_import(get_post_meta($local, '_pausatf_athlinks_synced', true) === $previous, 'Partial sync moved the timestamp.');
    $resumed = $history->sync_athlete_results($local, 77);
    check_import($resumed['success'] && $resumed['skipped'] === 1 && $resumed['imported'] === 1, 'History resume failed.');
    check_import(did_action('pausatf_results_imported') === $notices + 8, 'Unexpected withdrawal or resume notices.');
    check_import(count($history_rows()) === 4 && $history_rows()[0] === $initial[0], 'Resume replaced historical results.');
} finally {
    remove_filter('pre_http_request', $history_feed);
    remove_filter('pre_option_pausatf_athlinks_api_key', $client_option);
}

$print_notices = did_action('pausatf_results_imported');
$fixed_id = wp_insert_post(['post_type' => 'pausatf_event', 'post_status' => 'publish', 'post_title' => 'Historical Printout'], true);
check_import(is_int($fixed_id) && $fixed_id > 0, 'Failed to create the printout fixture.');
$fixed_url = get_permalink($fixed_id);
$upload = ['event_id' => $fixed_id, 'results_only' => true, 'replace' => false];
$complete = str_replace('14:91', '14:14', $printed);
$fixed = (new ResultsImporter())->import_from_html($complete, $upload);
check_import($fixed['success'] && $fixed['records_imported'] === 2, 'Incomplete fixed-width upload.');
$repeat = (new ResultsImporter())->import_from_html(str_replace('   004', '      004', $complete), $upload);
check_import(!$repeat['success'] && get_permalink($fixed_id) === $fixed_url, 'Reformatted upload duplicated a row or changed the URL.');
$print_rows = $wpdb->get_results($wpdb->prepare(
    "SELECT athlete_name, bib, time_seconds, raw_data FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d ORDER BY id", $fixed_id
), ARRAY_A);
check_import(count($print_rows) === 2 && $print_rows[0]['bib'] === '003' && (int) $print_rows[0]['time_seconds'] === 854,
    'Fixed-width time, count or bib changed.');
check_import($print_rows[1]['athlete_name'] === '李 明'
    && json_decode($print_rows[1]['raw_data'], true)['source_line'] === '2. 李 明   004  14:14', 'Printed row changed.');
check_import(did_action('pausatf_results_imported') === $print_notices + 1, 'Wrong number of printout notices.');

// The division printout has no bib. Compare the original row on partial
// appends and reject a damaged later page before replacing any stored data.
$pace_heading = "      DIV PL                                                     PACE\n"
    . "PLACE /TOTAL   NAME                AGE S TOWN            TIME    /MILE\n";
$pace_first = '    1   1/42   Avery  North         37 F Bay Town          23:04  5:46 ';
$pace_next = '    2          Alex Runner             m                   40:12 10:03 ';
$pace_html = "<pre>$pace_heading$pace_first\n$pace_next</pre>";
$pace_importer = new ResultsImporter();
$pace_upload = ['event_id' => $fixed_id, 'results_only' => true, 'replace' => true];
$pace_import = $pace_importer->import_from_html($pace_html, $pace_upload);
check_import($pace_import['success'] && $pace_import['records_imported'] === 2, 'Division report was not stored.');
$pace_rows = static fn() => $wpdb->get_results($wpdb->prepare(
    "SELECT * FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d ORDER BY id", $fixed_id
), ARRAY_A);
$saved_pace = $pace_rows();
check_import(count($saved_pace) === 2 && (int) $saved_pace[0]['time_seconds'] === 1384
    && $saved_pace[0]['pace'] === '5:46' && (int) $saved_pace[0]['division_place'] === 1
    && $saved_pace[1]['athlete_age'] === null && $saved_pace[1]['division_place'] === null
    && $saved_pace[1]['sex_listed'] === 'm'
    && json_decode($saved_pace[0]['raw_data'], true, flags: JSON_THROW_ON_ERROR)['source_line'] === $pace_first,
    'Division source, times or blank fields changed.');
$pace_notices = did_action('pausatf_results_imported');
$partial = '<pre>' . $pace_heading . rtrim($pace_first) . '</pre>';
$mixed = '<table><tr><th>Place</th><th>Name</th><th>Time</th></tr>'
    . '<tr><td>1</td><td>Ada Runner</td><td>12:34</td></tr></table>' . $pace_html;
foreach ([
    [$partial, $upload],
    [$pace_html . '<pre>' . $pace_next . '</pre>', $pace_upload],
    [str_replace('40:12', '40:75', $pace_html), $pace_upload],
    [$mixed, $pace_upload],
    [str_replace("\n", '<br>', $mixed), $pace_upload],
    ['<meta charset="windows-1252">' . str_replace('Avery', "Andr\xe9", $mixed), $pace_upload],
    [str_replace(' F ', ' f ', $partial), $upload],
] as [$input, $settings]) {
    $attempt = $pace_importer->import_from_html($input, $settings);
    check_import(!$attempt['success'] && $pace_rows() === $saved_pace && get_permalink($fixed_id) === $fixed_url
        && did_action('pausatf_results_imported') === $pace_notices, 'Partial printout mutated the event.');
}

// Use the same isolated WordPress installation to check actual post capabilities,
// named locks, object caches and claim ownership without delivering any mail.
add_filter('pre_wp_mail', static fn(): bool => true);
$claims = AthleteClaim::instance();
$subscriber = get_user_by('login', 'archive-subscriber')->ID;
$reviewer = get_user_by('login', 'archive-verifier')->ID;
$athletes = [];
foreach ([1, 2] as $runner) {
    $athlete = wp_insert_post(['post_type' => 'pausatf_athlete', 'post_status' => 'publish', 'post_title' => 'Claim Fixture'], true);
    check_import(is_int($athlete) && $athlete > 0, 'Unable to create claim fixture.');
    $athletes[] = $athlete;
    check_import($wpdb->insert($wpdb->prefix . 'pausatf_results', [
        'event_id' => $fixed_id, 'athlete_name' => 'Claim Fixture', 'athlete_id' => $athlete,
        'club' => 'Local Fixture', 'place' => 10 + $runner, 'time_seconds' => 1200 + $runner, 'time_display' => '20:0' . $runner,
        'raw_data' => wp_json_encode(['printed' => 'Claim Fixture', 'place' => 10 + $runner]),
    ]) === 1, 'Unable to seed namesake result.');
}

// The standalone test site has no Membership plugin to register the directory.
check_import(class_exists(\PAUSATF\Results\ClubManager::class, false) && shortcode_exists('pausatf_club_profile'),
    'Club feature did not load.');
\PAUSATF\Results\ClubManager::instance()->register_post_type();
check_import(post_type_exists('pausatf_club'), 'Club fixture registration failed.');
foreach (['draft', 'publish'] as $status) {
    $club_id = wp_insert_post(['post_type' => 'pausatf_club', 'post_title' => 'Local Fixture', 'post_status' => $status], true);
    check_import(is_int($club_id) && $club_id > 0, 'Unable to create club fixture.');
}
$card = do_shortcode('[pausatf_club_profile name="Local Fixture"]');
check_import($card === do_shortcode('[pausatf_club_profile id="' . $club_id . '"]')
    && substr_count($card, 'Claim Fixture') === 2 && str_contains($card, '>2</strong>'), 'Club namesake count changed.');

$manager = \PAUSATF\Results\ClubManager::instance();
$format_title = static fn($title) => 'Formatted ' . $title;
add_filter('the_title', $format_title);
try {
    check_import(count($manager->get_club_members($club_id)) === 2
        && (int) $manager->get_club_stats($club_id)['total_athletes'] === 2
        && count($manager->get_club_results($club_id)) === 2, 'A display filter changed club matching.');
} finally {
    remove_filter('the_title', $format_title);
}
$upper = wp_insert_post(['post_type' => 'pausatf_club', 'post_title' => 'LOCAL FIXTURE', 'post_status' => 'publish'], true);
check_import($manager->public_club_id('LOCAL FIXTURE') === $upper, 'A case variant hid the matching club.');
check_import($manager->get_club_members($upper) === [] && $manager->get_club_results($upper) === []
    && (int) $manager->get_club_stats($upper)['total_athletes'] === 0
    && !str_contains(do_shortcode('[pausatf_club_profile name="LOCAL FIXTURE"]'), 'Claim Fixture'),
    'Two directory clubs that differ in case shared the same performances.');
check_import(count($manager->get_club_members($club_id)) === 2, 'The original club lost its results.');

$claim_rows = static fn(): array => $wpdb->get_results($wpdb->prepare(
    "SELECT * FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d ORDER BY id", $fixed_id
), ARRAY_A);
$originals = $claim_rows();
wp_set_current_user($subscriber);
check_import(shortcode_exists('pausatf_claim_form') && shortcode_exists('pausatf_my_results'), 'Claim hooks missing.');
check_import(!current_user_can(get_post_type_object('pausatf_claim')->cap->edit_posts), 'Subscriber can review claims.');
$lock = 'pausatf-claims-' . substr(hash('sha256', (defined('DB_NAME') ? DB_NAME : '') . ':' . $wpdb->usermeta), 0, 48);
$writer = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
try {
    check_import((int) $writer->get_var($writer->prepare('SELECT GET_LOCK(%s, 0)', $lock)) === 1,
        'Second connection could not acquire claim lock.');
    check_import(!$claims->submit_claim($subscriber, $athletes[0])['success'], 'A competing claim bypassed the lock.');
    check_import(!get_posts(['post_type' => 'pausatf_claim', 'post_status' => 'pending']), 'Busy claim left a request.');
} finally {
    $writer->close();
}
// Closing the socket can return before MySQL processes the disconnect.
// Wait for the lock itself, then leave it free for the nonblocking application call.
check_import((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $lock)) === 1
    && (int) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock)) === 1,
    'Claim lock did not become available after disconnect.');
$claim = $claims->submit_claim($subscriber, $athletes[0]);
check_import(($claim['status'] ?? '') === 'pending_review', 'Claim did not reach review.');
$claim_id = $claim['claim_id'];
check_import($claims->submit_claim($subscriber, $athletes[0])['claim_id'] === $claim_id, 'Duplicate pending request.');
check_import(!$claims->approve_claim($claim_id)['success'], 'Subscriber approved a claim.');
wp_set_current_user($reviewer);
check_import(current_user_can(get_post_type_object('pausatf_claim')->cap->edit_posts), 'Reviewer cannot open claim list.');
$competing = $claims->submit_claim($reviewer, $athletes[0]);
check_import(($competing['status'] ?? '') === 'pending_review', 'Competing request missing.');
check_import(add_post_meta($athletes[1], '_pausatf_claimed_by', $subscriber, true)
    && !$claims->approve_claim($claim_id)['success'], 'An orphan profile link was ignored.');
delete_post_meta($athletes[1], '_pausatf_claimed_by', $subscriber);
check_import(add_user_meta($reviewer, '_pausatf_athlete_id', $athletes[0], true)
    && !$claims->approve_claim($claim_id)['success'], 'An orphan account link was ignored.');
delete_user_meta($reviewer, '_pausatf_athlete_id', $athletes[0]);
$hooks = did_action('pausatf_athlete_claimed');
check_import($claims->approve_claim($claim_id)['success'], 'Review failed.');
check_import(!$claims->approve_claim($claim_id)['success'] && did_action('pausatf_athlete_claimed') === $hooks + 1,
    'Approval was applied more than once.');
check_import(!$claims->approve_claim($competing['claim_id'])['success']
    && $claims->deny_claim($competing['claim_id'], 'Already linked')['success']
    && !PublicResults::linked_athlete($reviewer), 'Competing request changed the assigned user.');
check_import(PublicResults::linked_athlete($subscriber) === $athletes[0], 'Reciprocal ownership missing.');
wp_set_current_user($subscriber);
$mine = do_shortcode('[pausatf_my_results]');
check_import(str_contains($mine, '20:01') && !str_contains($mine, '20:02'), 'Namesake histories mixed.');
$performance = [
    'event' => '5K', 'venue_type' => 'road', 'gender' => 'F', 'division_code' => 'Open',
    'athlete_id' => $athletes[0], 'athlete_name' => 'Claim Fixture',
];
foreach ([2025, 2026] as $year) {
    check_import($wpdb->insert($wpdb->prefix . 'pausatf_rankings', $performance + [
        'ranking_type' => 'seasonal', 'season_year' => $year, 'rank_position' => 2,
        'best_performance' => 1201, 'best_performance_display' => '20:01',
    ]) === 1, 'Could not seed seasonal ranking.');
}
foreach (['meet' => 0, 'association' => 1] as $type => $verified) {
    check_import($wpdb->insert($wpdb->prefix . 'pausatf_records', $performance + [
        'record_type' => $type, 'verified' => $verified, 'record_date' => '2026-03-21',
        'performance' => 1201, 'performance_display' => '20:01', 'notes' => 'Review notes',
    ]) === 1, 'Could not seed record.');
}
$dashboard = new AthleteDashboard();
$summary = $dashboard->get_dashboard_data($athletes[0]);
check_import(array_map('intval', array_column($summary['rankings'], 'season_year')) === [2025, 2026]
    && $summary['rankings'][0]['ranking_type'] === 'seasonal'
    && $summary['rankings'][0]['venue_type'] === 'road', 'Ranking context lost.');
check_import(array_column($summary['records'], 'record_type') === ['association']
    && !array_key_exists('notes', $summary['records'][0]), 'Unverified record or review notes returned.');
$panel = do_shortcode('[pausatf_athlete_dashboard]');
check_import(str_contains($panel, 'Seasonal · 2025') && str_contains($panel, 'Seasonal · 2026'),
    'Dashboard did not distinguish seasons.');
check_import(count($summary['recent_results']) === 1
    && !$dashboard->get_dashboard_data($athletes[1]), 'Dashboard ignored profile boundaries.');
check_import($claims->unclaim($subscriber)['success'] && !PublicResults::linked_athlete($subscriber),
    'Unlink failed.');
check_import($originals === $claim_rows(), 'Claim changed original results.');

// Exercise REST defaults and MySQL with repeated date keys in an old import.
add_post_meta($fixed_id, '_pausatf_event_date', '2000-02-01');
add_post_meta($fixed_id, '_pausatf_event_date', '2001-02-01');
$read_history = static function (array $args): WP_REST_Response {
    $request = new WP_REST_Request('GET', '/pausatf/v1/athletes/Claim%20Fixture/results');
    $request->set_query_params($args);
    return rest_do_request($request);
};
$all = $read_history([])->get_data();
check_import(($all['count'] ?? 0) === 2 && !isset($all['page']), 'Legacy history duplicated or paged by default.');
$first_page = $read_history(['limit' => '1'])->get_data();
$last_page = $read_history(['limit' => '1', 'page' => '2'])->get_data();
check_import($first_page['has_more'] && !$last_page['has_more'] && $last_page['page'] === 2
    && $all['results'] === array_merge($first_page['results'], $last_page['results'])
    && $all['stats'] === $last_page['stats'], 'History page mismatch.');
check_import($read_history(['page' => '0'])->get_status() === 400, 'Invalid history page accepted.');
check_import($read_history(['limit' => 'invalid'])->get_status() === 400, 'Invalid history limit accepted.');

// Commit a calendar correction between selection and detail reads.
$writer = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$changed = false;
$correct_date = static function (string $sql) use ($writer, $wpdb, $fixed_id, &$changed): string {
    if (!$changed && str_contains($sql, 'r.id IN') && str_contains($sql, 'Claim Fixture')) {
        $changed = true;
        check_import($writer->insert($wpdb->postmeta, [
            'post_id' => $fixed_id, 'meta_key' => '_pausatf_event_start', 'meta_value' => '2026-03-21 08:00:00',
        ]) === 1, 'Could not commit date correction.');
    }
    return $sql;
};
add_filter('query', $correct_date);
try {
    $corrected_page = $read_history(['limit' => '1'])->get_data();
} finally {
    remove_filter('query', $correct_date);
    $writer->close();
}
check_import($changed && $corrected_page['results'][0]['event_date'] === '2026-03-21'
    && $corrected_page['results'][0] === $read_history([])->get_data()['results'][0],
    'Paged history missed a concurrent calendar correction.');
wp_set_current_user(get_user_by('login', 'archive-producer')->ID);

// Exercise prepared directory lookups and locking reads with actual WordPress metadata.
$match_event = wp_insert_post(['post_type' => 'pausatf_event', 'post_title' => 'Identity fixture', 'post_status' => 'publish'], true);
check_import(is_int($match_event) && $match_event > 0, 'Could not create matching event.');
$profiles = [];
foreach (['publish', 'publish', 'draft', 'publish'] as $n => $status) {
    $profile = wp_insert_post([
        'post_type' => 'pausatf_athlete', 'post_title' => $n === 2 ? 'Pending profile' : 'Same Name',
        'post_status' => $status, 'meta_input' => ['_pausatf_athlete_uid' => 'match-' . $n],
    ], true);
    check_import(is_int($profile) && $profile > 0, 'Could not create matching profile.');
    if ($n === 3) {
        check_import($wpdb->update($wpdb->posts, ['post_password' => ' '], ['ID' => $profile]) === 1,
            'Could not set a nonempty profile password.');
    }
    $profiles[] = $profile;
}
$padded = wp_insert_post([
    'post_type' => 'pausatf_athlete', 'post_title' => 'Different spelling', 'post_status' => 'publish',
    'meta_input' => ['_pausatf_athlete_uid' => "\tmatch-0\r\n"],
], true);
check_import(is_int($padded) && $padded > 0, 'Could not seed conflicting legacy metadata.');
$matching = new \PAUSATF\Results\Storage\ResultsRepository();
$performances = [
    ['athlete_name' => 'Same Name', 'bib' => '01'],
    ['athlete_name' => 'Earlier Spelling', 'athlete_uid' => 'match-1'],
    ['athlete_name' => 'Pending profile', 'athlete_uid' => 'match-2'],
    ['athlete_name' => 'Different Source', 'athlete_source_id' => 'match-0'],
    ['athlete_name' => 'Protected', 'athlete_uid' => 'match-3'],
    ['athlete_name' => 'Conflicting UID', 'athlete_uid' => 'match-0'],
];
$written = $matching->store_results($match_event, $performances);
$read_matches = static fn(): array => $wpdb->get_results($wpdb->prepare(
    "SELECT id, athlete_id, raw_data FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d ORDER BY id", $match_event
), ARRAY_A);
$before_match = $read_matches();
check_import($written->is_success() && array_map('intval', array_column($before_match, 'athlete_id')) === [0, $profiles[1], 0, 0, 0, 0]
    && array_column($before_match, 'raw_data') === array_map('wp_json_encode', $performances), 'Identity or source mismatch.');
$writer = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$withdraw = static function () use ($writer, $wpdb, $profiles): void {
    check_import($writer->update($wpdb->posts, ['post_status' => 'draft'], ['ID' => $profiles[1]]) === 1,
        'Second connection could not withdraw a matched profile.');
};
add_filter('pausatf_find_athlete', $withdraw);
try {
    $changed = $matching->store_results($match_event, [$performances[1], ['athlete_name' => 'Unmatched filter fixture']]);
} finally {
    remove_filter('pausatf_find_athlete', $withdraw);
    $writer->close();
    clean_post_cache($profiles[1]);
}
check_import(!$changed->is_success() && $before_match === $read_matches(), 'A stale identity replaced saved results.');

// Existing and incoming rows must use the same WordPress accent rules.
$accent = wp_insert_post([
    'post_type' => 'pausatf_athlete', 'post_title' => 'Jose', 'post_status' => 'publish',
    'meta_input' => ['_pausatf_athlete_uid' => 'accent-1'],
], true);
check_import(is_int($accent) && $accent > 0, 'Could not seed an accented name.');
$known = ['athlete_name' => 'José', 'bib' => '003', 'athlete_uid' => 'accent-1'];
$weak = ['athlete_name' => 'Jose', 'bib' => '003'];
check_import($matching->store_results($match_event, [$known, $weak])->is_success()
    && array_column($read_matches(), 'athlete_id') === [(string) $accent, null], 'Ambiguous name linked in one batch.');
check_import($matching->store_results($match_event, [$known])->is_success()
    && $matching->store_results($match_event, [$weak], false)->is_success()
    && array_column($read_matches(), 'athlete_id') === [(string) $accent, null], 'Ambiguous name linked on append.');

// Run last. The tool processes all eligible names on this isolated site.
$bulk = new \PAUSATF\Results\AthleteDatabase();
$bulk_table = $wpdb->prefix . 'pausatf_results';
$bulk_name = "D'Arcy Fixture";
$bulk_links = static fn(): array => $wpdb->get_col($wpdb->prepare(
    "SELECT athlete_id FROM {$bulk_table} WHERE athlete_name = %s ORDER BY id", $bulk_name
));
$bulk_races = [];
foreach (['publish', 'publish', 'draft', 'publish'] as $index => $status) {
    $race = wp_insert_post([
        'post_type' => 'pausatf_event', 'post_title' => 'Bulk event ' . $index, 'post_status' => $status,
    ], true);
    check_import(is_int($race) && $race > 0, 'Could not create bulk event.');
    if ($index < 2) {
        $bulk_races[] = $race;
    } elseif ($index === 3) {
        check_import($wpdb->update($wpdb->posts, ['post_password' => ' '], ['ID' => $race]) === 1,
            'Could not set a nonempty event password.');
    }
    foreach ([$bulk_name, 'Claim Fixture'] as $name) {
        check_import($wpdb->insert($bulk_table, ['event_id' => $race, 'athlete_name' => $name,
            'division' => 'Bulk Division ' . $index]) === 1, 'Could not create bulk performance.');
    }
}
$prior = $wpdb->get_results("SELECT * FROM {$bulk_table} WHERE athlete_name = 'Claim Fixture' ORDER BY id", ARRAY_A);
// Another request holds the site lock. Do not create any drafts until it leaves.
$writer = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$bulk_lock = 'pausatf-bulk-' . substr(hash('sha256', DB_NAME . ':' . $wpdb->posts), 0, 48);
try {
    check_import((int) $writer->get_var($writer->prepare('SELECT GET_LOCK(%s, 0)', $bulk_lock)) === 1,
        'Second connection could not acquire the bulk lock.');
    $busy = $bulk->bulk_create_athletes(2);
    check_import($busy['created'] === 0 && count($busy['errors']) === 1 && $bulk_links() === [null, null, null, null],
        'A competing bulk run changed results while the lock was held.');
} finally {
    $writer->get_var($writer->prepare('SELECT RELEASE_LOCK(%s)', $bulk_lock));
    $writer->close();
}
$bulk_report = $bulk->bulk_create_athletes(2);
$linked = $bulk_links();
check_import(!$bulk_report['errors'] && count($linked) === 4 && (int) $linked[0] > 0 && $linked[0] === $linked[1]
    && $linked[2] === null && $linked[3] === null
    && wp_get_object_terms((int) $linked[0], 'pausatf_division', ['fields' => 'names']) === ['Bulk Division 0', 'Bulk Division 1']
    && PublicResults::post((int) $linked[0], 'pausatf_athlete')?->post_title === $bulk_name,
    'Bulk creation lost an eligible performance or linked a nonpublic result.');
check_import($bulk->bulk_create_athletes(2)['created'] === 0 && $linked === $bulk_links(), 'Bulk retry changed links.');
check_import($prior === $wpdb->get_results("SELECT * FROM {$bulk_table} WHERE athlete_name = 'Claim Fixture' ORDER BY id", ARRAY_A),
    'Bulk creation reassigned a namesake or modified a linked result.');

// Draft hooks run outside the transaction. A second connection can commit
// an assignment during the save. Leave its winner and all other rows intact.
$contested = 'Contested Bulk Fixture';
foreach ($bulk_races as $race) {
    check_import($wpdb->insert($bulk_table, ['event_id' => $race, 'athlete_name' => $contested]) === 1,
        'Could not seed competing profile.');
}
$writer = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$winner = (int) $linked[0];
$assign = static function (int $id, WP_Post $post) use ($writer, $winner, $contested, $bulk_table, $bulk_races): void {
    if ($post->post_title === $contested && $post->post_status === 'draft') {
        check_import($writer->update($bulk_table, ['athlete_id' => $winner],
            ['event_id' => $bulk_races[0], 'athlete_name' => $contested]) === 1, 'Competing link failed.');
    }
};
add_action('save_post_pausatf_athlete', $assign, 10, 2);
try {
    $stopped = $bulk->bulk_create_athletes(2);
} finally {
    remove_action('save_post_pausatf_athlete', $assign);
    $writer->close();
}
$after = $wpdb->get_col($wpdb->prepare(
    "SELECT athlete_id FROM {$bulk_table} WHERE athlete_name = %s ORDER BY id", $contested
));
check_import($stopped['created'] === 0 && count($stopped['errors']) === 1 && $after === [(string) $winner, null],
    'Bulk publication missed a competing assignment or left partial links.');

// Verify the option names and slashing against WordPress and the real client without making a provider request.
require_once PAUSATF_RESULTS_DIR . 'admin/class-admin-settings.php';
require_once PAUSATF_RESULTS_DIR . 'includes/integrations/class-usatf-verification.php';
check_import(get_option('pausatf_usatf_api_key') === false && get_option('pausatf_usatf_api_secret') === false,
    'Expected an empty provider fixture.');
$enable_usatf = static fn() => ['usatf_verification' => true, 'runsignup_integration' => false];
add_filter('pre_option_pausatf_features', $enable_usatf);
add_filter('pausatf_results_integration_settings', static fn() => ['usatf_verification']);
$administrator = get_current_user_id();
try {
    $fields = AdminSettings::integration_groups()['usatf_verification']['fields'];
    $key = bin2hex(random_bytes(16));
    $secret = bin2hex(random_bytes(16)) . "%21+/'\\=";
    $submission = wp_slash([
        'pausatf_revision' => ['usatf_verification' => AdminSettings::integration_revision($fields)],
        'usatf_api_key' => $key,
        'usatf_api_secret' => $secret,
    ]);
    wp_set_current_user($subscriber);
    $denied = AdminSettings::save_integrations(['_wpnonce' => wp_create_nonce('pausatf_integrations')] + $submission);
    check_import($denied['type'] === 'error' && get_option('pausatf_usatf_api_key') === false
        && get_option('pausatf_usatf_api_secret') === false, 'Subscriber changed provider settings.');
    wp_set_current_user($administrator);
    $nonce = wp_create_nonce('pausatf_integrations');
    $settings_lock = 'pausatf-options-' . substr(hash('sha256', DB_NAME . ':' . $wpdb->options), 0, 48);
    $writer = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    try {
        check_import((int) $writer->get_var($writer->prepare('SELECT GET_LOCK(%s, 0)', $settings_lock)) === 1,
            'Could not simulate a competing settings save.');
        $busy = AdminSettings::save_integrations(['_wpnonce' => $nonce] + $submission);
        check_import($busy['type'] === 'error' && get_option('pausatf_usatf_api_key') === false,
            'A concurrent save changed the provider.');
    } finally {
        $writer->get_var($writer->prepare('SELECT RELEASE_LOCK(%s)', $settings_lock));
        $writer->close();
    }
    $result = AdminSettings::save_integrations(['_wpnonce' => $nonce] + $submission);
    check_import($result['type'] === 'success' && (new USATFVerification())->is_configured()
        && get_option('pausatf_usatf_api_secret') === $secret, 'Provider settings did not reach the client intact.');
    $unchanged = AdminSettings::save_integrations([
        '_wpnonce' => $nonce,
        'pausatf_revision' => ['usatf_verification' => AdminSettings::integration_revision($fields)],
        'usatf_api_key' => '',
        'usatf_api_secret' => '',
    ]);
    check_import($unchanged['type'] === 'info' && get_option('pausatf_usatf_api_key') === $key
        && get_option('pausatf_usatf_api_secret') === $secret, 'Blank submission changed saved credentials.');
    // Another request has committed since WordPress cached the key for this request.
    $revision = AdminSettings::integration_revision($fields);
    $key = bin2hex(random_bytes(16));
    $writer = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    try {
        check_import($writer->update($wpdb->options, ['option_value' => $key], ['option_name' => 'pausatf_usatf_api_key']) === 1,
            'Could not simulate a completed settings save.');
    } finally {
        $writer->close();
    }
    $stale = AdminSettings::save_integrations([
        '_wpnonce' => $nonce,
        'pausatf_revision' => ['usatf_verification' => $revision],
        'pausatf_remove' => ['usatf_api_secret' => '1'],
    ]);
    check_import($stale['type'] === 'error' && get_option('pausatf_usatf_api_secret') === $secret
        && get_option('pausatf_usatf_api_key') === $key, 'The settings form relied on stale option values.');

    $result = AdminSettings::save_integrations([
        '_wpnonce' => $nonce,
        'pausatf_revision' => ['usatf_verification' => AdminSettings::integration_revision($fields)],
        'pausatf_remove' => ['usatf_api_secret' => '1'],
    ]);
    check_import($result['type'] === 'success' && !(new USATFVerification())->is_configured()
        && get_option('pausatf_usatf_api_key') === $key, 'Provider removal affected the wrong option.');
} finally {
    wp_set_current_user($administrator);
    remove_filter('pre_option_pausatf_features', $enable_usatf);
    delete_option('pausatf_usatf_api_key');
    delete_option('pausatf_usatf_api_secret');
}

// An explicitly supplied UID must remain usable even when the HTML has no date or URL.
$uid_options = ['event_uid' => 'fixture-' . wp_generate_uuid4()];
$uid_page = '<h1>UID fixture</h1><table><tr><th>Place</th><th>Name</th><th>Time</th></tr>'
    . '<tr><td>1</td><td>Fixture Runner</td><td>17:02</td></tr></table>';
$uid_first = (new ResultsImporter())->import_from_html($uid_page, $uid_options);
$uid_again = (new ResultsImporter())->import_from_html($uid_page, $uid_options);
check_import($uid_first['success'] && $uid_again['success'] && $uid_first['event_id'] === $uid_again['event_id']
    && get_post_meta($uid_first['event_id'], '_pausatf_event_uid', true) === $uid_options['event_uid'],
    'A second import lost its supplied UID.');

// Do not let a results-only correction replace the venue with a finisher or a timing link.
$venue_options = ['event_uid' => 'venue-' . wp_generate_uuid4()];
$venue_report = '<title>2026 River Run - Overall Results</title><h2>River Run, San Jos&eacute;</h2>';
$venue_table = '<table><tr><th>Place</th><th>Name</th><th>Time</th></tr>'
    . '<tr><td>1</td><td>Robin Example</td><td>17:02</td></tr></table>';
$venue_first = (new ResultsImporter())->import_from_html($venue_report . $venue_table, $venue_options);
check_import($venue_first['success'] && get_post_meta($venue_first['event_id'], '_pausatf_event_location', true) === 'San José',
    'The printed competition city did not reach WordPress.');
$venue_correction = '<p>Results at the following link</p>' . str_replace('17:02', '16:59', $venue_table);
$venue_again = (new ResultsImporter())->import_from_html($venue_correction, ['event_id' => $venue_first['event_id']]);
check_import($venue_again['success'] && $venue_again['event_id'] === $venue_first['event_id']
    && get_post_meta($venue_first['event_id'], '_pausatf_event_location', true) === 'San José'
    && $wpdb->get_var($wpdb->prepare("SELECT time_display FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d",
        $venue_first['event_id'])) === '16:59', 'A results-only update lost the venue or failed to correct the time.');

// Combine two road printouts in a draft. A replay or a partial replacement must leave the draft intact.
$road_html = file_get_contents(__DIR__ . '/../fixtures/road-printout.html');
$road_women = str_replace('<pre>', '<h4 class="title">WOMENS RESULTS</h4><hr><pre>', preg_replace('/^ +2 Chris.*\n/m', '', $road_html));
$road_men = str_replace(['<pre>', "\n       2"], ['<h4>MENS RESULTS</h4><pre>', "\n\f       2"], preg_replace('/^ +[13] .*\n/m', '', $road_html));
$road_women = str_replace(['<title>Spring 12K</title>', 'h3>'], ['<title>12K Womens Results - 2003</title>', 'h1>'], $road_women);
$road_men = str_replace(['<title>Spring 12K</title>', 'h3>'], ['<title>12K Mens Results - 2003</title>', 'h1>'], $road_men);
$road_importer = new ResultsImporter();
$road_start = $road_importer->import_from_html($road_women, ['event_uid' => 'road-' . wp_generate_uuid4()]);
check_import($road_start['success'] && get_post_status($road_start['event_id']) === 'draft', 'A separate road list must start in draft.');
$road_id = $road_start['event_id'];
$road_target = ['event_id' => $road_id, 'results_only' => true];
$road_rows = static fn() => $wpdb->get_results($wpdb->prepare(
    "SELECT id, place, bib, time_seconds, raw_data FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d ORDER BY place", $road_id
), ARRAY_A);
$road_initial = $road_rows();
check_import(count($road_initial) === 2 && get_the_title($road_id) === 'Spring 12K'
    && !$road_importer->import_from_html(str_replace('Spring 12K', 'Winter 12K', $road_men), $road_target)['success']
    && !$road_importer->import_from_html(str_replace('12K Mens', '10K Mens', $road_men), $road_target)['success']
    && !$road_importer->import_from_html(str_replace('Mar 23', 'Mar 24', $road_men), $road_target)['success']
    && $road_rows() === $road_initial, 'A different race changed the draft.');
wp_update_post(['ID' => $road_id, 'post_status' => 'publish']);
check_import(get_post_status($road_id) === 'publish' && !$road_importer->import_from_html($road_men, $road_target)['success']
    && $road_rows() === $road_initial, 'The append changed a published event.');
wp_update_post(['ID' => $road_id, 'post_status' => 'draft']);
check_import($road_importer->import_from_html($road_men, $road_target)['success'], 'Could not append the complementary road list.');
$road_saved = $road_rows();
check_import(array_column($road_saved, 'bib') === ['007', '1519', '913']
    && array_map('intval', array_column($road_saved, 'time_seconds')) === [2700, 2700, 3671]
    && str_starts_with(json_decode($road_saved[1]['raw_data'], true)['source_line'], "\f")
    && json_decode($road_saved[0]['raw_data'], true)['club_or_special'] === 'Tribute'
    && get_post_status($road_id) === 'draft' && (int) get_post_meta($road_id, '_pausatf_result_count', true) === 3,
    'The road draft lost the original printout, times or count.');
foreach ([false, true] as $road_replace) {
    check_import(!$road_importer->import_from_html($road_men, $road_target + ['replace' => $road_replace])['success']
        && $road_rows() === $road_saved, 'A repeated list changed saved road results.');
}

// Simulate an independent writer after this request has cached the original source.
$warm_url = 'https://example.test/' . wp_generate_uuid4() . '.html';
$warm_id = wp_insert_post(['post_title' => 'Warm fixture', 'post_type' => 'pausatf_event', 'post_status' => 'private',
    'meta_input' => ['_pausatf_source_url' => $warm_url, '_pausatf_event_date' => 'March 1, 2026']]);
check_import($warm_id && get_post_meta($warm_id, '_pausatf_source_url', true) === $warm_url, 'Source cache setup failed.');
check_import($wpdb->update($wpdb->postmeta, ['meta_value' => $warm_url . '?moved'],
    ['post_id' => $warm_id, 'meta_key' => '_pausatf_source_url']) === 1, 'Source move failed.');
$warm_source = new \PAUSATF\Results\Parsers\ParsedResults();
$warm_source->event_name = 'Warm fixture';
$warm_source->event_date = '2026-03-01';
$warm_match = \PAUSATF\Results\Storage\ResultsRepository::resolve_event($warm_source, ['source_url' => $warm_url], hash('sha256', 'warm'));
check_import(is_wp_error($warm_match) && $warm_match->get_error_code() === 'event_review_needed', 'A stale URL allowed replacement.');

// A scheduled import must leave existing and concurrently edited competitions alone.
$background_results = static function (string $name): array {
    $page = '<h1>' . $name . '</h1><p>March 1, 2026</p>'
        . '<table><tr><th>Place</th><th>Name</th><th>Time</th></tr>'
        . '<tr><td>1</td><td>Fixture Finisher</td><td>17:02</td></tr></table>';
    return (new ResultsImporter())->import_from_html($page, [
        'source_url' => 'https://example.test/' . wp_generate_uuid4() . '.html',
        'background' => true,
    ]);
};
$problems = [];
foreach ([
    ['_pausatf_event_start' => '2026-03-02T01:00:00Z', '_pausatf_event_timezone' => 'America/Los_Angeles'],
    ['_pausatf_event_date' => 'March 1, 2026'],
] as $meta) {
    $title = 'Archived ' . array_key_first($meta) . ' Race';
    $hidden = wp_insert_post(['post_title' => $title, 'post_type' => 'pausatf_event', 'post_status' => 'private', 'meta_input' => $meta]);
    check_import($hidden > 0, 'Could not create a withdrawn competition.');
    $attempt = $background_results($title);
    $copies = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'pausatf_event' AND post_title = %s", $title));
    if ($attempt['success'] || (int) $copies !== 1 || get_post_status($hidden) !== 'private') {
        $problems[] = 'duplicate for ' . array_key_first($meta);
    }
}

$writer = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$results_table = $wpdb->prefix . 'pausatf_results';
try {
    foreach (['rows', 'before', 'after', 'title', 'date'] as $phase) {
        $target = 0;
        $intervene = static function (int $post_id) use (&$target, $writer, $wpdb, $phase, $results_table): void {
            if ($target) {
                return;
            }
            $target = $post_id;
            if ($phase === 'rows') {
                $changed = $writer->insert($results_table, ['event_id' => $post_id, 'athlete_name' => 'Earlier Finisher']);
            } elseif ($phase === 'title') {
                $changed = $writer->update($wpdb->posts, ['post_title' => 'Edited Draft'], ['ID' => $post_id]);
            } elseif ($phase === 'date') {
                $changed = $writer->update($wpdb->postmeta, ['meta_value' => '2026-04-05'], [
                    'post_id' => $post_id, 'meta_key' => '_pausatf_event_date',
                ]);
            } else {
                $changed = $writer->update($wpdb->posts, ['post_status' => 'private'], ['ID' => $post_id]);
            }
            check_import($changed === 1, 'The other writer could not update the fixture.');
        };
        $after_count = static function ($mid, $post_id, $key) use ($intervene): void {
            if ($key === '_pausatf_result_count') {
                $intervene($post_id);
            }
        };
        if (in_array($phase, ['after', 'title', 'date'], true)) {
            add_action('added_post_meta', $after_count, 10, 3);
        } else {
            add_action('save_post_pausatf_event', $intervene);
        }
        try {
            $attempt = $background_results('Concurrent ' . $phase . ' Race');
        } finally {
            remove_action('added_post_meta', $after_count);
            remove_action('save_post_pausatf_event', $intervene);
        }
        $names = $wpdb->get_col($wpdb->prepare("SELECT athlete_name FROM {$results_table} WHERE event_id = %d", $target));
        $expected = ['rows' => ['Earlier Finisher'], 'before' => []];
        $status = in_array($phase, ['before', 'after'], true) ? 'private' : 'draft';
        wp_cache_delete($target, 'posts');
        wp_cache_delete($target, 'post_meta');
        if (!$target || $attempt['success'] || get_post_status($target) !== $status
            || ($phase === 'title' && get_post_field('post_title', $target, 'raw') !== 'Edited Draft')
            || ($phase === 'date' && get_post_meta($target, '_pausatf_event_date', true) !== '2026-04-05')
            || $names !== ($expected[$phase] ?? ['Fixture Finisher'])) {
            $problems[] = $phase . ' (' . ($attempt['error'] ?? 'published') . ')';
        }
    }
} finally {
    $writer->close();
}
check_import(!$problems, 'Scheduled import changed existing data at ' . implode(', ', $problems));
$published = $background_results('New Scheduled Race');
check_import($published['success'] && get_post_status($published['event_id']) === 'publish'
    && $published['records_imported'] === 1, 'A new complete competition was not published.');

// Pause a writer between matching and its first INSERT. A different URL and
// different bytes must still contend on the supplied identifier alone.
$uid = 'overlap-' . wp_generate_uuid4();
$first_page = '<h1>Overlap</h1><table><tr><th>Place</th><th>Name</th><th>Time</th></tr>'
    . '<tr><td>1</td><td>First Runner</td><td>17:02</td></tr></table>';
$second_page = str_replace('17:02', '17:09', $first_page);
$peer_db = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$peer_db->set_prefix($wpdb->prefix);
$compete = static function (array $options) use ($wpdb, $peer_db, $second_page): array {
    $GLOBALS['wpdb'] = $peer_db;
    try {
        return (new ResultsImporter())->import_from_html($second_page, $options);
    } finally {
        $GLOBALS['wpdb'] = $wpdb;
    }
};
$by_uid = $by_post = $by_upload = $deleted_during_publish = null;
$before_insert = static function ($empty, $post) use ($uid, $compete, &$by_uid) {
    if ($post['post_type'] === 'pausatf_event' && $by_uid === null) {
        $by_uid = [];
        $by_uid = $compete(['event_uid' => $uid, 'source_url' => 'https://example.test/alternative']);
    }
    return $empty;
};
$after_rows = static function ($meta_id, $post_id, $key) use ($compete, &$by_post, &$by_upload, &$deleted_during_publish) {
    if ($key === '_pausatf_result_count' && $by_post === null) {
        $by_post = [];
        $by_post = $compete(['event_id' => $post_id, 'source_file' => 'revised.html']);
        $by_upload = $compete(['event_id' => $post_id, 'results_only' => true, 'replace' => true]);
        $deleted_during_publish = (new \PAUSATF\Results\Storage\ResultsRepository())->delete_results((int) $post_id);
    }
};
add_filter('wp_insert_post_empty_content', $before_insert, 10, 2);
add_action('added_post_meta', $after_rows, 10, 3);
try {
    $winner = (new ResultsImporter())->import_from_html($first_page, [
        'event_uid' => $uid, 'source_url' => 'https://example.test/first',
    ]);
} finally {
    remove_filter('wp_insert_post_empty_content', $before_insert);
    remove_action('added_post_meta', $after_rows);
    $peer_db->close();
}
check_import($winner['success'] && ($by_uid['success'] ?? true) === false && ($by_post['success'] ?? true) === false,
    'A second connection could import the same identifier or replace rows during publication.');
check_import(($by_upload['success'] ?? true) === false, 'An upload replaced the committed rows before publication.');
check_import($deleted_during_publish === 0, 'A callback removed the committed rows during publication.');
$winner_id = $winner['event_id'];
check_import((int) $wpdb->get_var($wpdb->prepare(
    "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_pausatf_event_uid' AND meta_value = %s", $uid
)) === 1 && $wpdb->get_var($wpdb->prepare(
    "SELECT time_display FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d", $winner_id
)) === '17:02' && get_post_meta($winner_id, '_pausatf_import_html_sha256', true) === hash('sha256', $first_page),
    'The saved source and finish no longer agree.');
check_import((new ResultsImporter())->import_from_html($first_page, ['event_uid' => $uid])['success'],
    'The competing writer left a reservation behind.');

// Serve a synthetic page through WordPress's HTTP API. Preview must leave all rows in place.
require_once PAUSATF_RESULTS_DIR . 'admin/class-admin-import.php';
$review_url = PAUSATF_LEGACY_SOURCE_URL . '2001/fixture%20race-' . wp_generate_uuid4() . '.html';
$review_page = '<h1>Review fixture</h1><table><tr><th>Place</th><th>Name</th><th>Time</th></tr>'
    . '<tr><td>1</td><td>Review Runner</td><td>15:30</td></tr></table>';
$serve_review = static function ($pre, $args, $url) use ($review_url, &$review_page) {
    return $url === $review_url ? ['response' => ['code' => 200], 'body' => $review_page] : new WP_Error('unexpected_request');
};
add_filter('pre_http_request', $serve_review, 10, 3);
try {
    // Use the same loopback endpoint as WordPress, including a random Docker port.
    check_import(preg_match('/\A127\.0\.0\.1:([1-9][0-9]{0,4})\z/', DB_HOST, $endpoint) === 1
        && (int) $endpoint[1] <= 65535, 'Expected a local fixture database port.');
    $peer = new mysqli('127.0.0.1', DB_USER, DB_PASSWORD, DB_NAME, (int) $endpoint[1]);
    $keys = [
        ImportLocks::name('url', $review_url),
        ImportLocks::name('html', hash('sha256', $review_page)),
        ImportLocks::name('uid', 'legacy-' . hash('sha256', strtolower($review_url))),
        ImportLocks::name('uid', \PAUSATF\Results\Storage\ResultsRepository::fallback_uids(
            new \PAUSATF\Results\Parsers\ParsedResults(), ['source_url' => $review_url]
        )[1]),
    ];
    $event_total = static fn() => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'pausatf_event'");
    $total = $event_total();
    try {
        $day = ImportLocks::name('day', '2026-04-02');
        $held = $peer->execute_query('SELECT GET_LOCK(?, 0) AS acquired', [$day]);
        check_import(is_object($held) && (int) $held->fetch_assoc()['acquired'] === 1, 'Unable to reserve competition day.');
        $dated = str_replace('</h1>', '</h1><p>April 2, 2026</p>', $review_page);
        $conflict = (new ResultsImporter())->import_from_html($dated, ['source_url' => $review_url]);
        check_import(!$conflict['success'] && $event_total() === $total, 'Day reservation allowed another import.');
        $freed = $peer->execute_query('SELECT RELEASE_LOCK(?) AS released', [$day]);
        check_import(is_object($freed) && (int) $freed->fetch_assoc()['released'] === 1, 'Competition day release failed.');
        foreach ($keys as $key) {
            $gate = $peer->execute_query('SELECT GET_LOCK(?, 0) AS acquired', [$key]);
            check_import(is_object($gate) && (int) $gate->fetch_assoc()['acquired'] === 1, 'Could not hold the source key.');
            $busy = (new ResultsImporter())->import_from_html($review_page, ['source_url' => $review_url]);
            check_import(!$busy['success'] && $event_total() === $total, 'Peer reservation allowed a duplicate event.');
            $released = $peer->execute_query('SELECT RELEASE_LOCK(?) AS released', [$key]);
            check_import(is_object($released) && (int) $released->fetch_assoc()['released'] === 1, 'Peer reservation was lost.');
        }
    } finally {
        $peer->close();
    }
    $original = (new ResultsImporter())->import_from_url($review_url);
    foreach ($keys as $key) {
        check_import((int) $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $key)) === 1, 'Import reservation leaked.');
    }
    check_import($original['success'], 'Could not create source review fixture.');
    $log_snapshot = static fn() => $wpdb->get_results("SELECT * FROM {$wpdb->prefix}pausatf_imports ORDER BY id DESC", ARRAY_A);
    $log = $log_snapshot();
    $review_id = (string) $log[0]['id'];
    $event = (int) $original['event_id'];
    $saved_rows = static fn() => $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}pausatf_results WHERE event_id = %d ORDER BY id", $event
    ), ARRAY_A);
    $saved = $saved_rows();
    $actions = did_action('pausatf_results_imported');
    $repository = new \PAUSATF\Results\Storage\ResultsRepository();
    $sources = $repository->review_sources('completed');
    check_import(!is_wp_error($sources) && (string) $sources['rows'][0]['id'] === $review_id, 'Missing latest completed source.');
    wp_set_current_user($subscriber);
    check_import(!AdminImport::check_source($review_id)['success'], 'Subscriber could review the import log.');
    wp_set_current_user($administrator);
    $unchanged = AdminImport::check_source($review_id);
    check_import($unchanged['success'] && str_contains($unchanged['message'], 'Source only: 0. Live only: 0.'), 'Unchanged source differed.');
    check_import($wpdb->update($wpdb->posts, ['post_password' => ' '], ['ID' => $event]) === 1, 'Could not protect review fixture.');
    check_import(str_contains(AdminImport::check_source($review_id)['message'], 'No unique public event'),
        'The review included a password-protected event.');
    check_import($wpdb->update($wpdb->posts, ['post_password' => ''], ['ID' => $event]) === 1, 'Could not restore review fixture.');
    $review_page = str_replace('15:30', '15:31', $review_page);
    $check = AdminImport::check_source($review_id);
    check_import($check['success'] && str_contains($check['message'], 'Source only: 1. Live only: 1.'), 'Changed performance missed.');
    check_import($log === $log_snapshot() && $saved === $saved_rows() && did_action('pausatf_results_imported') === $actions,
        'Source review modified history or notified listeners.');
    check_import(get_post_meta($event, '_pausatf_source_url', true) === $review_url, 'Encoded source URL changed.');
    $mirror = (new ResultsImporter())->import_from_html(str_replace('15:31', '15:30', $review_page), [
        'source_url' => str_replace('2001/', '2000/2001/', $review_url),
    ]);
    check_import(!$mirror['success'] && $saved === $saved_rows(), 'Mirror became a second event.');
    wp_update_post(['ID' => $event, 'post_status' => 'private']);
    $retry = (new ResultsImporter())->import_from_url($review_url);
    check_import($retry['success'] && $retry['event_id'] === $event && get_post_status($event) === 'private'
        && $saved_rows()[0]['time_display'] === '15:31', 'Private source replacement changed identity or status.');
    // A second writer can withdraw a post after the row commit, while this request
    // still has the previously published post in its local WordPress cache.
    wp_update_post(['ID' => $event, 'post_status' => 'publish']);
    $withdraw = static function ($meta_id, $post_id, $key) use ($wpdb, $event) {
        if ((int) $post_id === $event && $key === '_pausatf_result_count') {
            $wpdb->update($wpdb->posts, ['post_status' => 'private'], ['ID' => $event]);
        }
    };
    $review_page = str_replace('</table>', '<tr><td>2</td><td>Second Runner</td><td>16:10</td></tr></table>', $review_page);
    $notifications = did_action('pausatf_results_imported');
    add_action('updated_post_meta', $withdraw, 10, 3);
    try {
        $changed = (new ResultsImporter())->import_from_url($review_url);
    } finally {
        remove_action('updated_post_meta', $withdraw, 10);
    }
    wp_cache_delete($event, 'posts');
    check_import(!$changed['success'] && get_post_status($event) === 'private' && count($saved_rows()) === 2
        && did_action('pausatf_results_imported') === $notifications, 'A concurrent withdrawal was lost.');
    $marker = get_post_meta($event, '_pausatf_pending_result_update', true);
    check_import(($marker['requested_status'] ?? '') === 'publish', 'Withdrawal lost the pending review marker.');
    $pending_mirror = (new ResultsImporter())->import_from_html($review_page, ['source_url' => $review_url . '?mirror']);
    check_import(!$pending_mirror['success'] && get_post_meta($event, '_pausatf_pending_result_update', true) === $marker,
        'A mirror of the pending HTML created another event.');
    $blocked_retry = (new ResultsImporter())->import_from_url($review_url);
    check_import(!$blocked_retry['success'] && get_post_meta($event, '_pausatf_pending_result_update', true) === $marker,
        'A retry cleared the pending publication decision.');
    wp_update_post(['ID' => $event, 'post_status' => 'publish']);
    $approved_retry = (new ResultsImporter())->import_from_url($review_url);
    check_import($approved_retry['success'] && !metadata_exists('post', $event, '_pausatf_pending_result_update'),
        'Restored publication did not allow the reviewed retry.');
    $another = wp_insert_post([
        'post_type' => 'pausatf_event', 'post_status' => 'draft', 'post_title' => 'Another race',
        'meta_input' => ['_pausatf_source_url' => $review_url],
    ], true);
    check_import(!is_wp_error($another) && $another > 0, 'Ambiguous source fixture failed.');
    $snapshot = $saved_rows();
    $review_page = str_replace('15:31', '16:18', $review_page);
    $ambiguous = (new ResultsImporter())->import_from_url($review_url);
    check_import(!$ambiguous['success'] && $snapshot === $saved_rows() && get_post_status($another) === 'draft',
        'An ambiguous source selected a post.');
} finally {
    remove_filter('pre_http_request', $serve_review, 10);
    wp_set_current_user($administrator);
}

$sync = 'pausatf_results_sync';
check_import(has_action($sync) && has_action('pausatf_batch_import'), 'Missing background import callbacks after init.');
check_import(!wp_next_scheduled($sync) && get_option('pausatf_sync_enabled') === false
    && get_option('pausatf_sync_frequency') === false, 'Expected fresh sync settings.');
// Exercise both callbacks without a logged-in user or a network request.
$year = (int) wp_date('Y');
$listing_url = PAUSATF_LEGACY_SOURCE_URL . $year . '/';
$page_url = $listing_url . 'fixture-race.html';
$requests = [];
$serve_listing = static function ($pre, $args, $url) use (&$requests, $listing_url, $page_url, $year) {
    $requests[] = $url;
    $body = match ($url) {
        $listing_url => '<a href="fixture-race.html">Results</a><a href="./fixture-race.html">Same</a>',
        $page_url => "<h1>Scheduled Fixture</h1><p>March 2, {$year}</p>"
            . '<table><tr><th>Place</th><th>Name</th><th>Time</th></tr>'
            . '<tr><td>1</td><td>Scheduled Runner</td><td>17:03</td></tr></table>',
        default => throw new RuntimeException('Unexpected fixture request.'),
    };
    return ['response' => ['code' => 200], 'body' => $body];
};
add_filter('pre_http_request', $serve_listing, 10, 3);
$due = time() + 3600;
try {
    wp_set_current_user(0);
    do_action($sync);
    check_import($requests === [], 'Disabled sync made an HTTP request.');
    update_option('pausatf_sync_frequency', 'weekly');
    update_option('pausatf_sync_enabled', 1);
    check_import(wp_get_schedule($sync) === 'weekly', 'First save missed the selected recurrence.');
    do_action($sync);
    do_action('pausatf_batch_import', $year);
    $completed = $wpdb->get_col($wpdb->prepare(
        "SELECT status FROM {$wpdb->prefix}pausatf_imports WHERE source_url = %s", $page_url
    ));
    check_import($requests === [$listing_url, $page_url, $listing_url] && $completed === ['completed'],
        'The scheduled import did not complete once or the batch repeated it.');
    $first = wp_next_scheduled($sync);
    wp_schedule_event($due, 'daily', $sync);
    wp_schedule_event($due, 'daily', $sync, [42]);
    \PAUSATF\Results\SyncScheduler::update_schedule();
    check_import(wp_next_scheduled($sync) === $first && !wp_get_scheduled_event($sync, [], $due)
        && wp_next_scheduled($sync, [42]) === $due, 'Sync cleanup changed an unrelated job or retained a duplicate.');
    update_option('pausatf_sync_frequency', 'hourly');
    check_import(wp_get_schedule($sync) === 'hourly', 'Sync interval change failed.');
    delete_option('pausatf_sync_frequency');
    check_import(wp_get_schedule($sync) === 'daily', 'Removing the interval did not restore daily sync.');
    delete_option('pausatf_sync_enabled');
    check_import(!wp_next_scheduled($sync), 'Removing the switch left sync running.');
} finally {
    delete_option('pausatf_sync_enabled');
    delete_option('pausatf_sync_frequency');
    wp_clear_scheduled_hook($sync);
    wp_clear_scheduled_hook($sync, [42]);
    remove_filter('pre_http_request', $serve_listing, 10);
    wp_set_current_user($administrator);
}
// Exercise the real option filter, including a registered extension outside the form.
check_import(get_option('pausatf_features', null) === null, 'Expected a fresh feature option.');
FeatureManager::register_feature('fixture_extension', []);
FeatureManager::register_settings();
try {
    check_import(FeatureManager::disable_feature('fixture_extension'), 'Extension preference was rejected.');
    $request = [
        '_wpnonce' => wp_create_nonce('pausatf_features'),
        'feature_revision' => AdminSettings::feature_revision(),
        'features' => ['core_results' => '1', 'core_athletes' => '1', 'webhooks' => '1'],
    ];
    $prior = get_option('pausatf_features');
    $writer = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    try {
        check_import((int) $writer->get_var($writer->prepare('SELECT GET_LOCK(%s, 0)', $settings_lock)) === 1,
            'Could not simulate concurrent feature submission.');
        check_import(AdminSettings::save_features($request)['type'] === 'error' && get_option('pausatf_features') === $prior,
            'Competing settings save was not respected.');
    } finally {
        $writer->get_var($writer->prepare('SELECT RELEASE_LOCK(%s)', $settings_lock));
        $writer->close();
    }
    // Commit a second administrator's choice after this request has read the previous value.
    $newer = ['ranking_system' => false] + $prior;
    $writer = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    try {
        check_import($writer->update($wpdb->options, ['option_value' => maybe_serialize($newer)],
            ['option_name' => 'pausatf_features']) === 1, 'Could not stage a newer feature selection.');
    } finally {
        $writer->close();
    }
    check_import(AdminSettings::save_features($request)['type'] === 'error' && get_option('pausatf_features') === $newer
        && !FeatureManager::is_enabled('ranking_system'), 'Stale feature save lost the newer settings.');
    $request['feature_revision'] = AdminSettings::feature_revision();
    check_import(AdminSettings::save_features($request)['type'] === 'success', 'Feature form failed to save.');
    check_import(FeatureManager::is_enabled('webhooks') && !FeatureManager::is_enabled('rest_api')
        && !FeatureManager::is_enabled('fixture_extension'), 'Settings filter lost a hidden or unchecked preference.');
    unset($request['features']['webhooks']);
    check_import(AdminSettings::save_features($request)['type'] === 'error' && FeatureManager::is_enabled('webhooks'),
        'Stale form changed a feature.');
} finally {
    unregister_setting('pausatf_features', 'pausatf_features');
    delete_option('pausatf_features');
    FeatureManager::clear_cache();
}

// The upload form supplies only a filename. A renamed retry has the same bytes.
$upload = str_replace('Replacement', 'Undated ' . wp_generate_uuid4(), $corrected);
$reject_existing = static fn(bool $empty, array $post): bool => $empty || !empty($post['ID']);
add_filter('wp_insert_post_empty_content', $reject_existing, 10, 2);
try {
    $failed_upload = (new ResultsImporter())->import_from_html($upload, ['source_file' => 'results.html']);
} finally {
    remove_filter('wp_insert_post_empty_content', $reject_existing);
}
check_import(!$failed_upload['success'], 'Expected the upload publication to fail.');
$draft = (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_type = 'pausatf_event'");
check_import(get_post_status($draft) === 'draft' && get_post_meta($draft, '_pausatf_pending_result_update', true)['rows'] === 2,
    'Failed upload did not preserve its draft.');
$lock_name = ImportLocks::name('html', hash('sha256', $upload));
$checked_under_lock = false;
$observe_pending = static function (string $query) use ($wpdb, $lock_name, &$checked_under_lock): string {
    if (str_contains($query, '_pausatf_pending_html_sha256')) {
        $owner = $wpdb->dbh->execute_query('SELECT IS_USED_LOCK(?) = CONNECTION_ID() AS owned', [$lock_name]);
        $checked_under_lock = is_object($owner) && (int) $owner->fetch_assoc()['owned'] === 1;
    }
    return $query;
};
add_filter('query', $observe_pending);
try {
    $again = (new ResultsImporter())->import_from_html($upload, ['source_file' => 'renamed.html']);
} finally {
    remove_filter('query', $observe_pending);
}
check_import($checked_under_lock, 'A competing upload could set a pending marker after lookup.');
check_import(!$again['success'] && str_contains($again['error'], (string) $draft), 'Upload retry did not identify the pending event.');
check_import($draft === (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_type = 'pausatf_event'"),
    'Upload retry created a second event.');
$held = (new ResultsImporter())->import_from_html($upload, ['event_id' => $draft]);
check_import(!$held['success'] && get_post_status($draft) === 'draft'
    && get_post_meta($draft, '_pausatf_pending_html_sha256', true) === hash('sha256', $upload),
    'An explicit retry bypassed publication review or lost its digest.');
wp_update_post(['ID' => $draft, 'post_status' => 'publish']);
$resolved = (new ResultsImporter())->import_from_html($upload, ['event_id' => $draft]);
check_import($resolved['success'] && $resolved['event_id'] === $draft && !metadata_exists('post', $draft, '_pausatf_pending_html_sha256'),
    'Explicit upload recovery did not clear the pending digest.');

// A metadata filter can report success without saving the upload digest.
$untracked = str_replace('Replacement', 'Untracked ' . wp_generate_uuid4(), $corrected);
$skip_digest = static fn($check, $object_id, $key) => $key === '_pausatf_pending_html_sha256' ? true : $check;
add_filter('wp_insert_post_empty_content', $reject_existing, 10, 2);
add_filter('update_post_metadata', $skip_digest, 10, 3);
try {
    $untracked_import = (new ResultsImporter())->import_from_html($untracked, ['source_file' => 'untracked.html']);
} finally {
    remove_filter('update_post_metadata', $skip_digest);
    remove_filter('wp_insert_post_empty_content', $reject_existing);
}
$untracked_id = (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_type = 'pausatf_event'");
check_import($untracked_id > $draft && !metadata_exists('post', $untracked_id, '_pausatf_pending_html_sha256'),
    'Expected a new event without an upload digest.');
check_import(!$untracked_import['success'] && str_contains($untracked_import['error'], "event ID $untracked_id")
    && str_contains($untracked_import['error'], 'duplicate'), 'Missing digest must warn against a blind retry.');
wp_update_post(['ID' => $untracked_id, 'post_status' => 'publish']);
$recovered = (new ResultsImporter())->import_from_html($untracked, ['event_id' => $untracked_id]);
check_import($recovered['success'] && $recovered['event_id'] === $untracked_id,
    'Recovery by event ID failed without an upload digest.');
echo "WordPress import and rollback checks passed.\n";
