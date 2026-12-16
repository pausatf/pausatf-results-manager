<?php
/**
 * Run with php tests/performance/athlete-history.php in each checkout.
 * Copy this script to the earlier checkout to compare the same fixture.
 * SQLite and WordPress doubles measure local rendering, not MySQL latency.
 */
declare(strict_types=1);

use PAUSATF\Results\Shortcodes;
use PAUSATF\Results\Tests\PublicResultsWpdb;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../fixtures/results-query-db.php';
require __DIR__ . '/../fixtures/results-rest-doubles.php';
require __DIR__ . '/../fixtures/search-doubles.php';
require __DIR__ . '/../../includes/class-event-date.php';
require __DIR__ . '/../../includes/class-athlete-database.php';
require __DIR__ . '/../../includes/class-public-results.php';
require __DIR__ . '/../../public/class-shortcodes.php';

$db = new Pdo\Sqlite('sqlite::memory:');
$db->createFunction('LEFT', static fn($v, $n) => $v === null ? null : substr($v, 0, $n), 2);
$wpdb = new PublicResultsWpdb($db);
$db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_password TEXT, post_title TEXT);
    CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT);
    CREATE INDEX post_id ON wp_postmeta(post_id);
    CREATE TABLE wp_pausatf_results (id INTEGER PRIMARY KEY, event_id INTEGER, athlete_id INTEGER, athlete_name TEXT,
        athlete_age INTEGER, division TEXT, place INTEGER, points INTEGER, payout INTEGER, club TEXT,
        time_seconds INTEGER, time_display TEXT, raw_data TEXT);
    CREATE INDEX event_id ON wp_pausatf_results(event_id);
    CREATE INDEX athlete_name ON wp_pausatf_results(athlete_name);
    CREATE INDEX athlete_id ON wp_pausatf_results(athlete_id)");
$db->beginTransaction();
$add = $db->prepare("INSERT INTO wp_pausatf_results VALUES
    (NULL, ?, ?, ?, ?, 'Open', ?, 1, 0, 'East', 1200, '20:00', ?)");
for ($event = 1; $event <= 360; ++$event) {
    $month = sprintf('%04d-%02d', 1996 + intdiv($event - 1, 12), 1 + ($event - 1) % 12);
    $db->exec("INSERT INTO wp_posts VALUES ($event, 'pausatf_event', 'publish', '', 'Race $event');
        INSERT INTO wp_postmeta VALUES (NULL, $event, '_pausatf_event_date', '$month-01')");
    for ($place = 1; $place <= 100; ++$place) {
        $add->execute([$event, $place, "Runner $place", 20 + intdiv($event - 1, 12), $place, str_repeat('x', 256)]);
    }
}
$db->commit();

$display = Shortcodes::instance();
$paged = method_exists(\PAUSATF\Results\AthleteDatabase::class, 'history_page');
$samples = [];
for ($i = 0; $i <= 30; ++$i) {
    $start = hrtime(true);
    $html = $display->render_athlete(['name' => 'Runner 1']);
    $samples[] = (hrtime(true) - $start) / 1e6;
}
$calls = $wpdb->queries / 31;
$first = array_shift($samples);
sort($samples);
$rows = substr_count($html, '<tr>') - 1;
if ($calls !== ($paged ? 3 : 2) || $rows !== ($paged ? 50 : 360) || !str_contains($html, '>360</strong>')) {
    throw new RuntimeException('Unexpected query count, history size or statistics.');
}
if ($paged) {
    if (!preg_match('/name="(pausatf_history_[^"]+)" value="2"/', $html, $match)) {
        throw new RuntimeException('Missing next page.');
    }
    $all = [];
    for ($page = 1; $page <= 8; ++$page) {
        $_GET = [$match[1] => (string) $page];
        $part = $display->render_athlete(['name' => 'Runner 1']);
        preg_match_all('/<th scope="row">Race (\d+)<\/th>/', $part, $races);
        array_push($all, ...array_map('intval', $races[1]));
    }
    if ($all !== range(360, 1) || str_contains($part, 'Next page')) {
        throw new RuntimeException('Missing, duplicated or misordered performances.');
    }
}
$report = [
    'php' => PHP_VERSION, 'sqlite' => $db->getAttribute(PDO::ATTR_SERVER_VERSION), 'results' => 36000,
    'rows' => $rows, 'bytes' => strlen($html), 'queries' => $calls,
    'first_ms' => round($first, 3), 'median_ms' => round(($samples[14] + $samples[15]) / 2, 3),
    'p95_ms' => round($samples[28], 3),
];
echo json_encode($report, JSON_THROW_ON_ERROR) . PHP_EOL;
