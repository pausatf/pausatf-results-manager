<?php
namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Storage\CorrectionDb;
use PHPUnit\Framework\TestCase;

abstract class ProviderImportCase extends TestCase {
    protected \PDO $db;

    protected function setUp(): void {
        if (!class_exists(\Pdo\Sqlite::class) || !defined('MYSQLI_ASSOC')) {
            self::markTestSkipped('These tests use pdo_sqlite and mysqli.');
        }
        require_once __DIR__ . '/correction-db.php';
        require_once __DIR__ . '/csv-wordpress.php';
        require_once __DIR__ . '/provider-http.php';
        require_once __DIR__ . '/../../includes/class-event-date.php';
        require_once __DIR__ . '/../../includes/class-listed-sex.php';
        require_once __DIR__ . '/../../includes/class-placement-time.php';
        require_once __DIR__ . '/../../includes/storage/class-results-repository.php';
        $this->db = new \Pdo\Sqlite('sqlite::memory:');
        $GLOBALS['wpdb'] = new CorrectionDb($this->db);
        create_import_tables($this->db);
        $GLOBALS['notifications'] = $GLOBALS['created'] = $GLOBALS['requests'] = $GLOBALS['http'] = [];
    }

    protected function queue(array $body, int $status = 200): void {
        $GLOBALS['http'][] = ['response' => ['code' => $status], 'body' => json_encode($body, JSON_THROW_ON_ERROR)];
    }

    protected function saved(int $id = 43): array {
        $query = $this->db->prepare('SELECT * FROM wp_pausatf_results WHERE event_id=? ORDER BY id');
        $query->execute([$id]);
        return $query->fetchAll(\PDO::FETCH_ASSOC);
    }

    protected function imported(): array {
        return array_values(array_filter($GLOBALS['notifications'], static fn($entry) => $entry[0] === 'pausatf_results_imported'));
    }
}
