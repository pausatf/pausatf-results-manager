<?php
/** Run with php tests/performance/import-matching.php. No WordPress site or archive is contacted. */
declare(strict_types=1);

use PAUSATF\Results\Storage\ResultsRepository;
use PAUSATF\Results\Tests\PublicResultsWpdb;
use function PAUSATF\Results\Tests\matching_database;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../fixtures/results-query-db.php';
require __DIR__ . '/../fixtures/import-matching.php';
$db = matching_database();
$reader = new PublicResultsWpdb($db);
$writer = $wpdb;
$wpdb = new class($reader, $writer) {
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public object $dbh;
    public int $reads = 0;

    public function __construct(private object $reader, private object $writer) {
        $this->dbh = $this;
    }

    public function prepare($sql, ...$values) {
        return $this->reader->prepare($sql, ...$values);
    }

    public function get_var($sql) {
        if (!str_contains($sql, 'information_schema.tables')) {
            ++$this->reads;
        }
        return $this->reader->get_var($sql);
    }

    public function __get($key) { return $this->writer->$key; }
    public function query($sql) { return $this->writer->query($sql); }
    public function execute_query($sql, $params) {
        if (str_starts_with($sql, 'SELECT p.ID')) {
            ++$this->reads;
        }
        return $this->writer->execute_query($sql, $params);
    }
};

$db->beginTransaction();
$profile = $db->prepare("INSERT INTO wp_posts(ID,post_type,post_status,post_title) VALUES(?,'pausatf_athlete','publish',?)");
$meta = $db->prepare("INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES(?,'_pausatf_name_normalized',?)");
for ($i = 1; $i <= 5000; ++$i) {
    $profile->execute([$i + 100, "Runner $i"]);
    $meta->execute([$i + 100, "runner $i"]);
}
$db->commit();

$report = ['php' => PHP_VERSION, 'sqlite' => $db->getAttribute(PDO::ATTR_SERVER_VERSION), 'profiles' => 5000];
$repository = new ResultsRepository();
foreach ([3, 200, 2000] as $count) {
    $results = [];
    for ($i = 1; $i <= $count; ++$i) {
        $results[] = ['athlete_name' => "Runner $i", 'place' => $i, 'bib' => (string) $i];
    }
    $samples = [];
    for ($round = 0; $round < 6; ++$round) {
        $wpdb->reads = 0;
        $start = hrtime(true);
        $saved = $repository->store_upload(42, $results, true, 'html');
        $samples[] = (hrtime(true) - $start) / 1e6;
        $valid = $db->query('SELECT COUNT(*) FROM wp_pausatf_results WHERE athlete_id = place + 100')->fetchColumn();
        if ($saved !== 42 || $valid !== $count) {
            throw new RuntimeException('Unexpected athlete assignment.');
        }
    }
    array_shift($samples);
    sort($samples);
    $report[$count] = ['median_ms' => round($samples[2], 3), 'profile_reads' => $wpdb->reads];
}
echo json_encode($report, JSON_THROW_ON_ERROR) . PHP_EOL;
