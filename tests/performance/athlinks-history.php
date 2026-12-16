<?php
/**
 * Measure legacy Athlinks identity checks in a disposable MySQL 8.4 database.
 * Run with the same PAUSATF_ARCHIVE_TEST_MYSQL_* variables as ArchiveDatabaseTest.
 */
declare(strict_types=1);

use PAUSATF\Results\Storage\ResultsRepository;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../includes/storage/class-results-repository.php';

$host = (string) getenv('PAUSATF_ARCHIVE_TEST_MYSQL_HOST');
$database = (string) getenv('PAUSATF_ARCHIVE_TEST_MYSQL_DATABASE');
if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)
    || !preg_match('/\A[A-Za-z0-9_]*test[A-Za-z0-9_]*\z/', $database)) {
    throw new RuntimeException('Use a local disposable archive test database.');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(
    $host, (string) getenv('PAUSATF_ARCHIVE_TEST_MYSQL_USER'),
    (string) getenv('PAUSATF_ARCHIVE_TEST_MYSQL_PASSWORD'), $database,
    (int) (getenv('PAUSATF_ARCHIVE_TEST_MYSQL_PORT') ?: 3306)
);
$db->set_charset('utf8mb4');
$wpdb = (object) ['prefix' => 'bench_', 'posts' => 'bench_posts', 'postmeta' => 'bench_meta', 'dbh' => $db];
$repo = new ResultsRepository();
$db->query("CREATE TEMPORARY TABLE bench_pausatf_results (
    id bigint unsigned auto_increment PRIMARY KEY, event_id bigint unsigned, athlete_id bigint unsigned,
    raw_data TEXT, KEY(athlete_id), KEY(event_id)) ENGINE=InnoDB");
$db->query("CREATE TEMPORARY TABLE bench_meta (
    post_id bigint unsigned, meta_key VARCHAR(191), meta_value TEXT, KEY(post_id)) ENGINE=InnoDB");
$db->query("INSERT INTO bench_meta VALUES (42, '_pausatf_athlinks_race_id', '77')");
$db->query('SET SESSION cte_max_recursion_depth = 50000');
$report = ['php' => PHP_VERSION, 'mysql' => $db->server_info];
foreach ([[0, 10000], [10000, 50000], [50000, 50000]] as [$start, $end]) {
    if ($start === $end) {
        $db->query("INSERT INTO bench_meta (post_id, meta_key, meta_value)
            WITH RECURSIVE seq AS (SELECT 1 n UNION ALL SELECT n+1 FROM seq WHERE n < 20000)
            SELECT 100+FLOOR(n/10), CONCAT('_pausatf_key_', n%10), CONCAT('record', n) FROM seq");
    } else {
        // Every twentieth row is a legacy Athlinks result.
        $db->execute_query("INSERT INTO bench_pausatf_results (event_id, athlete_id, raw_data)
            WITH RECURSIVE seq AS (SELECT CAST(? AS UNSIGNED)+1 n UNION ALL SELECT n+1 FROM seq WHERE n < ?)
            SELECT 42, n+50, IF(MOD(n,20)=0,
                JSON_OBJECT('athlinks_result_id', n, 'athlinks_race_id', 77, 'source', 'athlinks'),
                JSON_OBJECT('athlete_name', CONCAT('Runner ', n), 'time_display', '1:27:09', 'bib', n,
                    'event_id', 42, 'division', 'M40-44', 'pace', '7:52', 'place', n)) FROM seq", [$start, $end]);
    }
    $metadata = $start === $end ? 20001 : 1;
    if ((int) $db->query('SELECT COUNT(*) FROM bench_pausatf_results')->fetch_row()[0] !== $end
        || (int) $db->query('SELECT COUNT(*) FROM bench_meta')->fetch_row()[0] !== $metadata) {
        throw new RuntimeException('Unexpected test dataset size.');
    }
    $samples = [];
    for ($i = 0; $i <= 21; ++$i) {
        $before = hrtime(true);
        if (!$repo->compatible_athlinks_history(70, 99, [20 => 77, 99999 => 77])) {
            throw new RuntimeException('Rejected an existing performance and a new result.');
        }
        if ($i > 0) {
            $samples[] = (hrtime(true) - $before) / 1e6;
        }
    }
    if ($repo->compatible_athlinks_history(70, 99, [$end => 77])) {
        throw new RuntimeException('Missed a different athlete at the end of the scan.');
    }
    sort($samples);
    $report['checks'][] = [
        'results' => $end, 'metadata' => $metadata,
        'median_ms' => round($samples[10], 3), 'p95_ms' => round($samples[19], 3),
    ];
}
// Result 5120 is the 256th matching row. Both metadata entries must be read.
$db->query("INSERT INTO bench_meta VALUES (42, '_pausatf_athlinks_race_id', '77')");
if ($repo->compatible_athlinks_history(5170, 99, [5120 => 77])) {
    throw new RuntimeException('Missed duplicate race metadata at the page boundary.');
}
$db->close();
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
