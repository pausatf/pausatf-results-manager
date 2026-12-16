<?php
/** Measure the GraphQL event collection before and after live results are cleared. */
declare(strict_types=1);

use PAUSATF\Results\GraphQLAPI;
use PAUSATF\Results\Tests\PublicResultsWpdb;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../fixtures/results-query-db.php';
require __DIR__ . '/../fixtures/linked-data-doubles.php';
require __DIR__ . '/../../includes/class-event-date.php';
require __DIR__ . '/../../includes/class-public-results.php';
require __DIR__ . '/../../includes/class-feature-manager.php';
require __DIR__ . '/../../includes/class-graphql-api.php';

$db = new Pdo\Sqlite('sqlite::memory:');
$wpdb = new PublicResultsWpdb($db);
$db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_password TEXT, post_title TEXT);
    CREATE TABLE wp_pausatf_results (id INTEGER PRIMARY KEY, event_id INTEGER);
    CREATE INDEX events ON wp_pausatf_results (event_id);
    WITH RECURSIVE e(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM e WHERE i<100)
        INSERT INTO wp_posts SELECT i,'pausatf_event','publish','','Race '||i FROM e;
    WITH RECURSIVE r(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM r WHERE i<500)
        INSERT INTO wp_pausatf_results(event_id) SELECT ID FROM wp_posts CROSS JOIN r;");
foreach (range(1, 100) as $id) {
    $GLOBALS['linked_meta'][$id]['_pausatf_result_count'] = '500';
}
$api = new GraphQLAPI();
$resolve = new ReflectionMethod($api, 'resolve_events');
foreach ([500, 0] as $expected) {
    if (!$expected) {
        $db->exec('DELETE FROM wp_pausatf_results');
    }
    $samples = [];
    $wpdb->queries = 0;
    for ($i = 0; $i < 21; ++$i) {
        $start = hrtime(true);
        $events = $resolve->invoke($api, ['limit' => 100], []);
        $samples[] = (hrtime(true) - $start) / 1e6;
        $totals = array_column($events, 'resultCount', 'id');
        ksort($totals);
        if ($totals !== array_fill(1, 100, $expected) || $wpdb->queries !== 2 * ($i + 1)) {
            throw new RuntimeException('Incorrect live totals or unexpected query count.');
        }
    }
    sort($samples);
    printf("%d results per event, two SQLite queries, median %.3f ms, p95 %.3f ms\n", $expected, $samples[10], $samples[19]);
}
