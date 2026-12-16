<?php
/**
 * Run with php tests/performance/public-queries.php. For a baseline comparison,
 * copy the benchmark and its fixtures/results-query-db.php adapter into a clean
 * checkout of the previous version. SQLite timings do not predict MySQL latency.
 */
declare(strict_types=1);

use PAUSATF\Results\AthleteDatabase;
use PAUSATF\Results\Tests\PublicResultsWpdb;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../fixtures/results-query-db.php';
require __DIR__ . '/../../includes/class-event-date.php';
require __DIR__ . '/../../includes/class-athlete-database.php';
$public = __DIR__ . '/../../includes/class-public-results.php';
if (is_file($public)) {
    require $public;
}
$db = new Pdo\Sqlite('sqlite::memory:');
$wpdb = new PublicResultsWpdb($db);
$db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_password TEXT);
    CREATE TABLE wp_postmeta (post_id INTEGER, meta_key TEXT, meta_value TEXT);
    CREATE INDEX post_id ON wp_postmeta(post_id);
    CREATE TABLE wp_pausatf_results (id INTEGER PRIMARY KEY, event_id INTEGER, athlete_id INTEGER,
        athlete_name TEXT, athlete_age INTEGER, division TEXT, place INTEGER, points INTEGER);
    CREATE INDEX event_id ON wp_pausatf_results(event_id);
    CREATE INDEX athlete_name ON wp_pausatf_results(athlete_name);
    CREATE INDEX athlete_id ON wp_pausatf_results(athlete_id);
    CREATE INDEX division ON wp_pausatf_results(division);
    CREATE INDEX place ON wp_pausatf_results(place)");
$db->beginTransaction();
$add = $db->prepare("INSERT INTO wp_pausatf_results VALUES (NULL, ?, ?, ?, ?, 'Open', ?, ?)");
for ($event = 1; $event <= 180; ++$event) {
    $year = 1996 + intdiv($event - 1, 6);
    $db->exec("INSERT INTO wp_posts VALUES ($event, 'pausatf_event', 'publish', '');
        INSERT INTO wp_postmeta VALUES ($event, '_pausatf_event_date', '$year-03-01')");
    for ($place = 1; $place <= 200; ++$place) {
        $id = ($event * 13 + $place) % 1500;
        $add->execute([$event, $id, sprintf('Runner %04d', $id), 20 + $id % 60, $place, 201 - $place]);
    }
}
$db->commit();

$athletes = is_file($public) ? new AthleteDatabase(public_only: true) : new AthleteDatabase();
$report = ['php' => PHP_VERSION, 'sqlite' => $db->getAttribute(PDO::ATTR_SERVER_VERSION), 'rows' => 36000];
foreach ([
    'search' => static fn() => $athletes->search('Runner 00', 20),
    'leaders' => static fn() => $athletes->get_leaderboard(null, null, 50),
] as $name => $query) {
    $samples = [];
    $before = $wpdb->queries;
    for ($i = 0; $i <= 30; ++$i) {
        $start = hrtime(true);
        $rows = $query();
        $samples[] = (hrtime(true) - $start) / 1e6;
        if (count($rows) !== ($name === 'search' ? 20 : 50)) {
            throw new RuntimeException('Unexpected result count');
        }
    }
    if ($wpdb->queries - $before !== 31) {
        throw new RuntimeException('Expected one query per request');
    }
    $first = array_shift($samples);
    sort($samples);
    $report[$name] = [
        'first_ms' => round($first, 3),
        'median_ms' => round(($samples[14] + $samples[15]) / 2, 3),
        'p95_ms' => round($samples[28], 3),
        'plan' => $db->query('EXPLAIN QUERY PLAN ' . $wpdb->last_query)->fetchAll(PDO::FETCH_COLUMN, 3),
    ];
}
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
