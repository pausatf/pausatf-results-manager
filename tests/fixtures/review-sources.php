<?php
/** Local, read-only source checks using the repair-era imports table. */
use PAUSATF\Results\Tests\PublicResultsWpdb;

require_once __DIR__ . '/sync-options.php';
require_once __DIR__ . '/results-query-db.php';
require_once __DIR__ . '/../../includes/parsers/interface-parser.php';
require_once __DIR__ . '/../../includes/parsers/class-parser-detector.php';
require_once __DIR__ . '/../../includes/parsers/class-parser-table.php';
require_once __DIR__ . '/../../includes/parsers/class-parser-pre.php';
require_once __DIR__ . '/../../includes/parsers/class-parser-word.php';
require_once __DIR__ . '/../../includes/class-results-importer.php';
require_once __DIR__ . '/../../admin/class-admin-import.php';

$GLOBALS['review_requests'] = [];
$GLOBALS['review_response'] = [
    'response' => ['code' => 200],
    'body' => '<h1>Spring 5K</h1><table><tr><th>Place</th><th>Name</th><th>Time</th></tr>'
        . '<tr><td>1</td><td>Ann Runner</td><td>17:00</td></tr>'
        . '<tr><td>2</td><td>Bea Runner</td><td>17:30</td></tr></table>',
];
$GLOBALS['wpdb'] = new PublicResultsWpdb(new PDO('sqlite::memory:'));
$GLOBALS['wpdb']->db->exec("
    CREATE TABLE wp_pausatf_imports (id INTEGER PRIMARY KEY, source_url TEXT COLLATE NOCASE, status TEXT,
        records_imported INTEGER, created_at TEXT DEFAULT '2025-03-15 10:00:00');
    CREATE INDEX source_url ON wp_pausatf_imports(source_url);
    CREATE INDEX status ON wp_pausatf_imports(status);
    CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_status TEXT, post_type TEXT, post_password TEXT COLLATE RTRIM);
    CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT COLLATE NOCASE);
    CREATE TABLE wp_pausatf_results (id INTEGER PRIMARY KEY, event_id INTEGER, athlete_name TEXT,
        bib TEXT, division TEXT, place INTEGER, time_display TEXT, club TEXT, division_place INTEGER,
        athlete_age INTEGER, time_seconds INTEGER, pace TEXT, points TEXT, payout TEXT);
    CREATE INDEX event_id ON wp_pausatf_results(event_id);
    INSERT INTO wp_pausatf_imports (id, source_url, status, records_imported) VALUES
        (1, 'https://example.test/data/2001/Spring.html', 'completed', 3),
        (2, 'https://example.test/data/2001/Spring.html', 'completed', 2),
        (3, 'https://example.test/data/2001/spring.html', 'failed', 0),
        (4, 'https://example.test/data/2002/Old.htm', 'pending', 2);
    INSERT INTO wp_posts VALUES (9, 'publish', 'pausatf_event', '');
    INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (9, '_pausatf_source_url', 'https://example.test/data/2001/Spring.html');
    INSERT INTO wp_pausatf_results (id, event_id, athlete_name, bib, division, place, time_display, club, time_seconds) VALUES
        (1, 9, 'Bea Runner', NULL, 'Open', 2, '17:30', NULL, 1050),
        (2, 9, 'Ann Runner', NULL, 'Open', 1, '17:00', NULL, 1020);
");

function update_meta_cache($type, $ids) { return []; }
function get_post_meta($id, $key, $single = false) {
    global $wpdb;
    $rows = $wpdb->get_col($wpdb->prepare('SELECT meta_value FROM wp_postmeta WHERE post_id = %d AND meta_key = %s', $id, $key));
    return $single ? ($rows[0] ?? '') : $rows;
}
function wp_safe_remote_get($url, $args = []) {
    $GLOBALS['review_requests'][] = [$url, $args];
    return $GLOBALS['review_response'];
}
function is_wp_error($thing) { return $thing instanceof WP_Error; }
function wp_remote_retrieve_response_code($response) { return $response['response']['code']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function wp_send_json_success($value = null, $status_code = null, $flags = 0): never {
    $GLOBALS['review_json'] = $value;
    throw new RuntimeException('sent');
}
function wp_send_json_error($value = null, $status_code = null, $flags = 0): never {
    $GLOBALS['review_json'] = $value;
    throw new RuntimeException('rejected');
}
function review_screen(array $query = [], array $post = []): string {
    return render_results_admin('import', $post, __DIR__ . '/../../admin/views/import.php', $query + ['review' => 'completed']);
}
