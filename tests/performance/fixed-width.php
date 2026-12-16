<?php
/**
 * Run with php tests/performance/fixed-width.php on each checkout.
 * Times cover parsing only. A dropped or reordered performance fails the run.
 */
declare(strict_types=1);

use PAUSATF\Results\Parsers\ParserPre;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../includes/parsers/class-parser-pre.php';

$html = "<pre>Winter 5K\nApril 24, 1996\nPlace   Name                        Bib   Time   Place   Div    Place     Pace\n";
$expected = hash_init('sha256');
for ($place = 1; $place <= 5000; ++$place) {
    $name = 'Runner ' . chr(65 + intdiv($place, 676)) . chr(65 + intdiv($place, 26) % 26) . chr(65 + $place % 26);
    $bib = sprintf('%05d', $place);
    $elapsed = 840 + intdiv($place, 2);
    $display = sprintf('%d:%02d', intdiv($elapsed, 60), $elapsed % 60);
    $html .= sprintf("%5d. %-26s %5s   %5s %5d   W40-44 %5d     5:00 \n", $place, $name, $bib, $display, $place, $place);
    hash_update($expected, serialize([$place, $name, $bib, $display, $elapsed, 'W', '5:00']));
}
$html .= '</pre>';
$expected = hash_final($expected);
$parser = new ParserPre();
$times = [];
for ($i = 0; $i <= 20; ++$i) {
    $start = hrtime(true);
    $parsed = $parser->parse($html);
    $ms = (hrtime(true) - $start) / 1e6;
    if ($parsed->has_errors() || $parsed->get_result_count() !== 5000) {
        throw new RuntimeException($parsed->errors[0] ?? 'Unexpected finisher count.');
    }
    $actual = hash_init('sha256');
    foreach ($parsed->results as $row) {
        hash_update($actual, serialize([$row['place'], $row['athlete_name'], $row['bib'], $row['time_display'],
            $row['time_seconds'], $row['sex'], $row['pace']]));
    }
    if (hash_final($actual) !== $expected) {
        throw new RuntimeException('A stored performance differs from its printed result.');
    }
    if ($i > 0) {
        $times[] = $ms;
    }
    unset($parsed);
}
sort($times);
echo json_encode([
    'php' => PHP_VERSION, 'rows' => 5000, 'sha256' => $expected, 'peak_bytes' => memory_get_peak_usage(true),
    'median_ms' => ($times[9] + $times[10]) / 2, 'p95_ms' => $times[18], 'samples_ms' => $times,
], JSON_THROW_ON_ERROR) . PHP_EOL;
