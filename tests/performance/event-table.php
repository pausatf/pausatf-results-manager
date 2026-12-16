<?php
/**
 * Run with php tests/performance/event-table.php. Compare under the same PHP
 * and SQLite versions. These timings exclude WordPress bootstrap and MySQL.
 */
declare(strict_types=1);

use PAUSATF\Results\FrontendDisplay;
use PAUSATF\Results\Tests\PublicResultsWpdb;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../fixtures/results-query-db.php';
require __DIR__ . '/../fixtures/results-rest-doubles.php';
require __DIR__ . '/../fixtures/download-doubles.php';
require __DIR__ . '/../fixtures/event-cache.php';
require __DIR__ . '/../../includes/class-public-results.php';
require __DIR__ . '/../../public/class-frontend-display.php';

$db = new Pdo\Sqlite('sqlite::memory:');
$wpdb = new PublicResultsWpdb($db);
$db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_title TEXT, post_type TEXT, post_status TEXT, post_password TEXT);
    INSERT INTO wp_posts VALUES (1,'Small','pausatf_event','publish',''), (2,'Large','pausatf_event','publish','');
    CREATE TABLE wp_pausatf_results (id INTEGER PRIMARY KEY, event_id INTEGER, place INTEGER,
        athlete_name TEXT, athlete_age INTEGER, club TEXT, division TEXT, time_seconds INTEGER,
        time_display TEXT, points INTEGER, raw_data TEXT);
    CREATE INDEX event_id ON wp_pausatf_results(event_id);
    CREATE INDEX division ON wp_pausatf_results(division);
    CREATE INDEX place ON wp_pausatf_results(place)");
$insert = $db->prepare("INSERT INTO wp_pausatf_results VALUES (NULL,?,?,?,?,?,?,?,?,?,?)");
$source = json_encode(['source' => str_repeat('x', 2048)], JSON_THROW_ON_ERROR);
$report = ['php' => PHP_VERSION, 'sqlite' => $db->getAttribute(PDO::ATTR_SERVER_VERSION)];
foreach ([1 => 200, 2 => 5000] as $event => $count) {
    $db->beginTransaction();
    for ($i = 1; $i <= $count; ++$i) {
        $insert->execute([$event, $i, sprintf('Runner %04d', $i), 20 + $i % 60, 'Club_' . ($i % 25),
            'Division ' . ($i % 8), 900 + $i, gmdate('H:i:s', 900 + $i), max(0, 101 - $i), $source]);
    }
    $db->commit();
    $samples = [];
    $before = $wpdb->queries;
    for ($run = 0; $run <= 30; ++$run) {
        $start = hrtime(true);
        $html = FrontendDisplay::instance()->render_interactive_table(['event_id' => $event]);
        $samples[] = (hrtime(true) - $start) / 1e6;
        if (!$run) {
            $cold_queries = $wpdb->queries - $before;
            $cold_html = $html;
        } elseif ($html !== $cold_html) {
            throw new RuntimeException('Repeated render changed the results.');
        }
    }
    $first = array_shift($samples);
    sort($samples);
    $report[$count] = [
        'first_ms' => round($first, 3),
        'median_ms' => round(($samples[14] + $samples[15]) / 2, 3),
        'p95_ms' => round($samples[28], 3),
        'cold_queries' => $cold_queries,
        'warm_queries' => ($wpdb->queries - $before - $cold_queries) / 30,
        'html_bytes' => strlen($html),
        'rows' => substr_count($html, '<tr data-division='),
        'plan' => $db->query('EXPLAIN QUERY PLAN ' . $wpdb->last_query)->fetchAll(PDO::FETCH_COLUMN, 3),
    ];
    $paged = $count > 500;
    if ($report[$count]['rows'] !== ($paged ? 50 : min($count, 500))
        || $cold_queries !== 3 || $report[$count]['warm_queries'] !== 2 || !str_contains($html, 'Runner 0001')) {
        throw new RuntimeException('Unexpected row count, query budget or first place.');
    }
    if ($paged) {
        $_GET = ['pausatf_table_' . $event => ['page' => '100']];
        $last = FrontendDisplay::instance()->render_interactive_table(['event_id' => $event]);
        if (!str_contains($last, 'Runner 5000') || str_contains($last, 'Next page')) {
            throw new RuntimeException('Incomplete last page.');
        }
        $_GET = [];
    }
}
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
