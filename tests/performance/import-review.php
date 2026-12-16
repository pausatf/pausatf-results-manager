<?php
/** CLI-only SQLite check for a long import log and a large field. No network or site access. */
declare(strict_types=1);

use PAUSATF\Results\Parsers\ParsedResults;
use PAUSATF\Results\Storage\ResultsRepository;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../fixtures/review-sources.php';

$db = $wpdb->db;
$db->beginTransaction();
$db->exec('DELETE FROM wp_pausatf_imports');
$add = $db->prepare("INSERT INTO wp_pausatf_imports (source_url, status, records_imported) VALUES (?, 'completed', 250)");
for ($i = 0; $i < 50000; ++$i) {
    $add->execute([PAUSATF_LEGACY_SOURCE_URL . (1994 + $i % 30) . '/race-' . intdiv($i, 60) . '.html']);
}
$db->exec('DELETE FROM wp_pausatf_results');
$add = $db->prepare("INSERT INTO wp_pausatf_results (event_id, athlete_name, place, time_display, club)
    VALUES (9, ?, ?, '19:45.75', 'Field Club')");
$source = new ParsedResults();
for ($i = 1; $i <= 10000; ++$i) {
    $name = 'Runner ' . $i;
    $add->execute([$name, $i]);
    $source->add_result(['athlete_name' => $name, 'place' => $i, 'time_display' => '19:45.75', 'club' => 'Field Club']);
}
$db->commit();
// Include selectivity statistics for the source and status indexes.
$db->exec('ANALYZE');
$repository = new ResultsRepository();
$before = $db->query('SELECT total_changes()')->fetchColumn();
// Reference implementation groups the whole log before applying the page boundary.
// Check the indexed query against it even when a newer attempt is beyond the cursor.
$reference = $db->prepare("SELECT id FROM (
    SELECT MAX(id) AS id FROM wp_pausatf_imports
    WHERE status = 'completed' AND source_url <> '' GROUP BY HEX(source_url)
) latest WHERE id < ? ORDER BY id DESC LIMIT 20");
$timings = ['grouped_first_page' => [], 'first_page' => [], 'grouped_older_page' => [], 'older_page' => [], 'compare' => []];
$memory = 0;
for ($i = 0; $i < 11; ++$i) {
    foreach (['first_page' => 0, 'older_page' => 9990] as $operation => $cursor) {
        $start = hrtime(true);
        $reference->bindValue(1, $cursor ?: PHP_INT_MAX, PDO::PARAM_INT);
        $reference->execute();
        $expected = $reference->fetchAll(PDO::FETCH_COLUMN);
        $timings['grouped_' . $operation][] = (hrtime(true) - $start) / 1e6;
        $start = hrtime(true);
        $history = $repository->review_sources('completed', $cursor);
        $timings[$operation][] = (hrtime(true) - $start) / 1e6;
        if (count($expected) !== 20 || array_column($history['rows'], 'id') !== $expected) {
            throw new RuntimeException('Page differs from the latest entry per source.');
        }
    }
    memory_reset_peak_usage();
    $base = memory_get_usage();
    $start = hrtime(true);
    $comparison = $repository->compare_source(PAUSATF_LEGACY_SOURCE_URL . '2001/Spring.html', $source);
    $timings['compare'][] = (hrtime(true) - $start) / 1e6;
    $memory = max($memory, memory_get_peak_usage() - $base);
    if ($comparison !== ['live_only' => 0, 'source_only' => 0]) {
        throw new RuntimeException('Expected identical performances.');
    }
}
if ($wpdb->queries !== 33 || $db->query('SELECT total_changes()')->fetchColumn() !== $before) {
    throw new RuntimeException('Unexpected query count or writes during preview.');
}
foreach ($timings as $operation => $samples) {
    sort($samples);
    printf("%s median %.3f ms\n", $operation, $samples[5]);
}
printf("Comparison peak above loaded fixture: %.2f MiB\n", $memory / 1048576);
