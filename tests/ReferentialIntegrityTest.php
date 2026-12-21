<?php
/**
 * Referential integrity tests for record approvals, series event links, and post/user deletions.
 */

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\AthleteClaim;
use PAUSATF\Results\RecordsDatabase;
use PAUSATF\Results\ReferentialIntegrity;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

final class SqliteIntegrityWpdb {
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public string $usermeta = 'wp_usermeta';
    public string $last_error = '';
    public int $insert_id = 0;
    /** @var list<string> */
    public array $queries = [];
    public ?string $fail_operation = null;

    public function __construct(public \PDO $db) {}

    public function esc_like(string $text): string {
        return addcslashes($text, '_%\\');
    }

    public function prepare(string $sql, ...$args): string {
        $sql = str_replace('LIKE %s', "LIKE %s ESCAPE '\\'", $sql);
        $index = 0;
        return (string) preg_replace_callback('/%[dsf]/', function (array $match) use (&$index, $args): string {
            $value = $args[$index++];
            return match ($match[0]) {
                '%d' => (string) (int) $value,
                '%f' => (string) (float) $value,
                default => $this->db->quote((string) $value),
            };
        }, $sql);
    }

    public function query(string $sql): int|bool {
        $this->queries[] = $sql;
        $this->last_error = '';
        $trimmed = trim($sql);
        if ($trimmed === 'START TRANSACTION') {
            if ($this->fail_operation === 'start') {
                return false;
            }
            return $this->db->beginTransaction() ? 0 : false;
        }
        if ($trimmed === 'COMMIT') {
            if ($this->fail_operation === 'commit') {
                return false;
            }
            return $this->db->commit() ? 0 : false;
        }
        if ($trimmed === 'ROLLBACK') {
            return $this->db->inTransaction() && $this->db->rollBack() ? 0 : false;
        }
        try {
            $affected = $this->db->exec($sql);
            return $affected === false ? false : $affected;
        } catch (\PDOException $e) {
            $this->last_error = $e->getMessage();
            return false;
        }
    }

    /** @return list<mixed> */
    public function get_col(string $sql): array {
        $this->queries[] = $sql;
        $this->last_error = '';
        $trimmed = trim($sql);
        if (str_starts_with($trimmed, 'SHOW TABLES LIKE ')) {
            $sql = "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE "
                . substr($trimmed, strlen('SHOW TABLES LIKE '));
        } elseif (preg_match('/^SHOW COLUMNS FROM `?(\w+)`?$/i', $trimmed, $m)) {
            $table_check = $this->db->query(
                'SELECT name FROM sqlite_master WHERE type = \'table\' AND name = ' . $this->db->quote($m[1])
            )->fetchColumn();
            if (!$table_check) {
                $this->last_error = "Table '{$m[1]}' doesn't exist";
                return [];
            }
            $sql = 'SELECT name FROM pragma_table_info(' . $this->db->quote($m[1]) . ')';
        }
        try {
            return $this->db->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\PDOException $e) {
            $this->last_error = $e->getMessage();
            return [];
        }
    }

    /** @return list<array<string, mixed>|object> */
    public function get_results(string $sql, $mode = OBJECT): array {
        $this->queries[] = $sql;
        $this->last_error = '';
        try {
            return $this->db->query($sql)->fetchAll($mode === ARRAY_A ? \PDO::FETCH_ASSOC : \PDO::FETCH_OBJ);
        } catch (\PDOException $e) {
            $this->last_error = $e->getMessage();
            return [];
        }
    }

    public function get_row(string $sql, $mode = OBJECT): array|object|null {
        return $this->get_results($sql, $mode)[0] ?? null;
    }

    public function get_var(string $sql): mixed {
        $this->queries[] = $sql;
        $this->last_error = '';
        try {
            $value = $this->db->query($sql)->fetchColumn();
            return $value === false ? null : $value;
        } catch (\PDOException $e) {
            $this->last_error = $e->getMessage();
            return null;
        }
    }

    /** @param array<string, mixed> $data */
    public function insert(string $table, array $data): int|false {
        if ($this->fail_operation === 'insert:' . $table) {
            $this->insert_id = 0;
            $this->last_error = 'Simulated insert failure';
            return false;
        }
        $columns = array_keys($data);
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $col_list = '`' . implode('`, `', $columns) . '`';
        $sql = "INSERT INTO `{$table}` ({$col_list}) VALUES ({$placeholders})";
        $this->queries[] = $sql;
        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute(array_values($data));
            $this->insert_id = (int) $this->db->lastInsertId();
            return $stmt->rowCount();
        } catch (\PDOException $e) {
            $this->insert_id = 0;
            $this->last_error = $e->getMessage();
            return false;
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     */
    public function update(string $table, array $data, array $where): int|false {
        if ($this->fail_operation === 'update:' . $table) {
            $this->last_error = 'Simulated update failure';
            return false;
        }
        $sets = [];
        $params = [];
        foreach ($data as $column => $value) {
            $sets[] = "`{$column}` = ?";
            $params[] = $value;
        }
        $wheres = [];
        foreach ($where as $column => $value) {
            if ($value === null) {
                $wheres[] = "`{$column}` IS NULL";
            } else {
                $wheres[] = "`{$column}` = ?";
                $params[] = $value;
            }
        }
        $sql = "UPDATE `{$table}` SET " . implode(', ', $sets) . ' WHERE ' . implode(' AND ', $wheres);
        $this->queries[] = $sql;
        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            return $stmt->rowCount();
        } catch (\PDOException $e) {
            $this->last_error = $e->getMessage();
            return false;
        }
    }

    /** @param array<string, mixed> $where */
    public function delete(string $table, array $where): int|false {
        if ($this->fail_operation === 'delete:' . $table) {
            $this->last_error = 'Simulated delete failure';
            return false;
        }
        $wheres = [];
        $params = [];
        foreach ($where as $column => $value) {
            if ($value === null) {
                $wheres[] = "`{$column}` IS NULL";
            } else {
                $wheres[] = "`{$column}` = ?";
                $params[] = $value;
            }
        }
        $sql = "DELETE FROM `{$table}` WHERE " . implode(' AND ', $wheres);
        $this->queries[] = $sql;
        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            return $stmt->rowCount();
        } catch (\PDOException $e) {
            $this->last_error = $e->getMessage();
            return false;
        }
    }
}

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReferentialIntegrityTest extends TestCase {
    private \PDO $pdo;
    private SqliteIntegrityWpdb $wpdb;

    protected function setUp(): void {
        if (!class_exists(\Pdo\Sqlite::class)) {
            self::markTestSkipped('Requires pdo_sqlite');
        }
        require __DIR__ . '/fixtures/referential-integrity.php';
        foreach ([
            'includes/rules/class-usatf-rules-engine.php',
            'includes/rules/class-usatf-age-divisions.php',
            'includes/rules/class-usatf-record-categories.php',
            'includes/class-public-results.php',
            'includes/class-records-database.php',
            'includes/class-athlete-claim.php',
            'includes/class-referential-integrity.php',
        ] as $file) {
            require_once dirname(__DIR__) . '/' . $file;
        }

        $this->pdo = new \Pdo\Sqlite('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->wpdb = new SqliteIntegrityWpdb($this->pdo);
        $GLOBALS['wpdb'] = $this->wpdb;
        $GLOBALS['pausatf_test_actions'] = [];
        $GLOBALS['pausatf_test_hooks'] = [];
        $GLOBALS['pausatf_test_users'] = [
            1 => (object) ['ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.test'],
            2 => (object) ['ID' => 2, 'user_login' => 'runner2', 'user_email' => 'runner2@example.test'],
            3 => (object) ['ID' => 3, 'user_login' => 'runner3', 'user_email' => 'runner3@example.test'],
            22 => (object) ['ID' => 22, 'user_login' => 'runner22', 'user_email' => 'runner22@example.test'],
        ];
        $GLOBALS['pausatf_test_actor'] = 2;

        $this->pdo->exec("
            CREATE TABLE wp_posts (
                ID INTEGER PRIMARY KEY AUTOINCREMENT,
                post_title TEXT NOT NULL DEFAULT '',
                post_type TEXT NOT NULL,
                post_status TEXT NOT NULL DEFAULT 'publish',
                post_password TEXT NOT NULL DEFAULT ''
            );
            CREATE TABLE wp_postmeta (
                meta_id INTEGER PRIMARY KEY AUTOINCREMENT,
                post_id INTEGER NOT NULL,
                meta_key TEXT NOT NULL,
                meta_value TEXT NOT NULL DEFAULT ''
            );
            CREATE TABLE wp_usermeta (
                umeta_id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                meta_key TEXT NOT NULL,
                meta_value TEXT NOT NULL DEFAULT ''
            );
            CREATE TABLE wp_pausatf_results (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_id INTEGER NOT NULL,
                athlete_id INTEGER DEFAULT NULL,
                athlete_name TEXT NOT NULL
            );
            CREATE TABLE wp_pausatf_imports (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                source_url TEXT NOT NULL,
                event_id INTEGER DEFAULT NULL,
                status TEXT DEFAULT 'completed',
                records_imported INTEGER DEFAULT 0
            );
            CREATE TABLE wp_pausatf_records (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                record_type TEXT NOT NULL DEFAULT 'association',
                event TEXT NOT NULL,
                venue_type TEXT NOT NULL,
                gender TEXT NOT NULL,
                division_code TEXT NOT NULL,
                performance REAL NOT NULL,
                performance_display TEXT NOT NULL,
                athlete_name TEXT NOT NULL,
                athlete_id INTEGER DEFAULT NULL,
                athlete_age INTEGER DEFAULT NULL,
                club TEXT DEFAULT NULL,
                location TEXT DEFAULT NULL,
                competition TEXT DEFAULT NULL,
                record_date TEXT NOT NULL,
                wind_reading REAL DEFAULT NULL,
                verified INTEGER DEFAULT 0,
                verified_by INTEGER DEFAULT NULL,
                verified_at TEXT DEFAULT NULL,
                previous_record_id INTEGER DEFAULT NULL,
                notes TEXT DEFAULT NULL,
                source_result_id INTEGER DEFAULT NULL,
                UNIQUE (record_type, event, venue_type, gender, division_code)
            );
            CREATE TABLE wp_pausatf_pending_records (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                record_type TEXT NOT NULL,
                event TEXT NOT NULL,
                venue_type TEXT NOT NULL,
                gender TEXT NOT NULL,
                division_code TEXT NOT NULL,
                performance REAL NOT NULL,
                performance_display TEXT NOT NULL,
                athlete_name TEXT NOT NULL,
                athlete_id INTEGER DEFAULT NULL,
                athlete_age INTEGER DEFAULT NULL,
                club TEXT DEFAULT NULL,
                location TEXT DEFAULT NULL,
                competition TEXT DEFAULT NULL,
                record_date TEXT NOT NULL,
                wind_reading REAL DEFAULT NULL,
                source_result_id INTEGER DEFAULT NULL,
                status TEXT DEFAULT 'pending',
                reviewed_by INTEGER DEFAULT NULL,
                reviewed_at TEXT DEFAULT NULL,
                review_notes TEXT DEFAULT NULL
            );
            CREATE TABLE wp_pausatf_grand_prix_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                series_id INTEGER NOT NULL,
                event_id INTEGER NOT NULL,
                UNIQUE (series_id, event_id)
            );
            CREATE TABLE wp_pausatf_grand_prix_standings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                series_id INTEGER NOT NULL,
                athlete_id INTEGER DEFAULT NULL,
                athlete_name TEXT NOT NULL,
                gender TEXT NOT NULL DEFAULT 'M'
            );
            CREATE TABLE wp_pausatf_rankings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event TEXT NOT NULL,
                gender TEXT NOT NULL,
                division_code TEXT NOT NULL,
                rank_position INTEGER NOT NULL,
                athlete_id INTEGER DEFAULT NULL,
                athlete_name TEXT NOT NULL,
                best_performance REAL NOT NULL,
                best_performance_display TEXT NOT NULL
            );
        ");
    }

    public function testApproveRecordSupersedesVerifiedAndUnverifiedRowsWithoutDanglingPreviousId(): void {
        $records = new RecordsDatabase();

        $this->pdo->exec("
            INSERT INTO wp_pausatf_records
                (id, record_type, event, venue_type, gender, division_code, performance, performance_display,
                 athlete_name, record_date, verified)
            VALUES
                (10, 'association', '10K', 'road', 'F', 'W40', 2200.0, '36:40', 'Prior Holder', '2024-04-01', 1);
            INSERT INTO wp_pausatf_pending_records
                (id, record_type, event, venue_type, gender, division_code, performance, performance_display,
                 athlete_name, athlete_id, athlete_age, record_date, status)
            VALUES
                (1, 'association', '10K', 'road', 'F', 'W40', 2100.0, '35:00', 'Jane Fast', 40, 42, '2026-05-01', 'pending');
        ");

        self::assertTrue($records->approve_record(1, 9, 'Certified course'));

        foreach ($this->wpdb->queries as $sql) {
            self::assertStringNotContainsString('Superseded by record ID', $sql);
        }

        $stored = $records->get_record('10K', 'F', 'W40', 'road', 'association');
        self::assertIsArray($stored);
        self::assertNotSame(10, (int) $stored['id']);
        self::assertSame('Jane Fast', $stored['athlete_name']);
        self::assertSame(1, (int) $stored['verified']);
        self::assertNull($stored['previous_record_id']);
        self::assertSame('Certified course', $stored['notes']);
        self::assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM wp_pausatf_records WHERE id = 10')->fetchColumn()
        );

        $history = $records->get_record_history('10K', 'F', 'W40', 'road');
        self::assertCount(1, $history);
        self::assertSame('Jane Fast', $history[0]['athlete_name']);

        // Corrupted cyclic previous_record_id chains (2-node cycle and self-loop) terminate cleanly.
        $this->pdo->exec("
            INSERT INTO wp_pausatf_records
                (id, record_type, event, venue_type, gender, division_code, performance, performance_display,
                 athlete_name, record_date, verified, previous_record_id)
            VALUES
                (901, 'association', '1500m', 'outdoor', 'F', 'OPEN', 250.0, '4:10.00', 'Cycle A', '2026-04-01', 1, 902),
                (902, 'chapter', '1500m', 'outdoor', 'F', 'OPEN', 252.0, '4:12.00', 'Cycle B', '2025-04-01', 1, 901),
                (903, 'association', '800m', 'outdoor', 'F', 'OPEN', 122.0, '2:02.00', 'Self Cycle', '2026-04-01', 1, 903);
        ");
        self::assertCount(2, $records->get_record_history('1500m', 'F', 'OPEN', 'outdoor'));
        self::assertCount(1, $records->get_record_history('800m', 'F', 'OPEN', 'outdoor'));

        $pending = $this->pdo->query('SELECT status, reviewed_by, review_notes FROM wp_pausatf_pending_records WHERE id = 1')
            ->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('approved', $pending['status']);
        self::assertSame(9, (int) $pending['reviewed_by']);
        self::assertSame('Certified course', $pending['review_notes']);

        // Pre-existing unverified (verified = 0) row for the same unique_record tuple must not block approval.
        $this->pdo->exec("
            INSERT INTO wp_pausatf_records
                (id, record_type, event, venue_type, gender, division_code, performance, performance_display,
                 athlete_name, record_date, verified)
            VALUES
                (20, 'association', '5K', 'road', 'M', 'M40', 960.0, '16:00', 'Unverified Seed', '2025-03-01', 0);
            INSERT INTO wp_pausatf_pending_records
                (id, record_type, event, venue_type, gender, division_code, performance, performance_display,
                 athlete_name, athlete_age, record_date, status)
            VALUES
                (2, 'association', '5K', 'road', 'M', 'M40', 930.0, '15:30', 'Alex Swift', 41, '2026-05-10', 'pending');
        ");
        self::assertNull($records->get_record('5K', 'M', 'M40', 'road', 'association'));
        self::assertTrue($records->approve_record(2, 9, 'Approved over unverified row'));

        $five_k = $records->get_record('5K', 'M', 'M40', 'road', 'association');
        self::assertIsArray($five_k);
        self::assertSame('Alex Swift', $five_k['athlete_name']);
        self::assertNull($five_k['previous_record_id']);
    }

    public function testApproveRecordRollsBackAndSuppressesActionsOnWriteFailures(): void {
        $records = new RecordsDatabase();

        $this->pdo->exec("
            INSERT INTO wp_pausatf_records
                (id, record_type, event, venue_type, gender, division_code, performance, performance_display,
                 athlete_name, record_date, verified)
            VALUES
                (10, 'association', '10K', 'road', 'F', 'W40', 2200.0, '36:40', 'Prior Holder', '2024-04-01', 1);
            INSERT INTO wp_pausatf_pending_records
                (id, record_type, event, venue_type, gender, division_code, performance, performance_display,
                 athlete_name, record_date, status)
            VALUES
                (3, 'association', '10K', 'road', 'F', 'W40', 2100.0, '35:00', 'Jane Fast', '2026-05-01', 'pending');
        ");

        $previous_error_log = ini_set('error_log', '/dev/null');
        try {
            foreach ([
                'delete:wp_pausatf_records',
                'insert:wp_pausatf_records',
                'update:wp_pausatf_pending_records',
                'commit',
            ] as $failure) {
                $GLOBALS['pausatf_test_actions'] = [];
                $this->wpdb->fail_operation = $failure;

                self::assertFalse($records->approve_record(3, 9, 'Should roll back'), $failure);
                self::assertFalse($this->pdo->inTransaction(), $failure);
                self::assertSame([], $GLOBALS['pausatf_test_actions'], $failure);

                $prior = $records->get_record('10K', 'F', 'W40', 'road', 'association');
                self::assertIsArray($prior, $failure);
                self::assertSame(10, (int) $prior['id'], $failure);
                self::assertSame('Prior Holder', $prior['athlete_name'], $failure);

                $status = $this->pdo->query('SELECT status FROM wp_pausatf_pending_records WHERE id = 3')->fetchColumn();
                self::assertSame('pending', $status, $failure);
            }
        } finally {
            if (is_string($previous_error_log)) {
                ini_set('error_log', $previous_error_log);
            }
        }

        $this->wpdb->fail_operation = null;
        self::assertTrue($records->approve_record(3, 9, 'Now succeeds'));
        self::assertCount(2, $GLOBALS['pausatf_test_actions']);
    }

    public function testDeletingEventCleansGrandPrixMappingsResultsAndNullsImportHistory(): void {
        ReferentialIntegrity::register();
        self::assertArrayHasKey('before_delete_post', $GLOBALS['pausatf_test_hooks']);
        self::assertArrayHasKey('delete_post', $GLOBALS['pausatf_test_hooks']);
        self::assertArrayHasKey('deleted_user', $GLOBALS['pausatf_test_hooks']);

        $this->pdo->exec("
            INSERT INTO wp_posts (ID, post_title, post_type, post_status) VALUES
                (100, 'Deleted 10K', 'pausatf_event', 'publish'),
                (101, 'Kept 5K', 'pausatf_event', 'publish'),
                (200, 'About Page', 'page', 'publish');
            INSERT INTO wp_pausatf_grand_prix_events (series_id, event_id) VALUES
                (1, 100), (2, 100), (1, 101);
            INSERT INTO wp_pausatf_results (event_id, athlete_id, athlete_name) VALUES
                (100, 40, 'Runner A'), (100, 41, 'Runner B'), (101, 40, 'Runner A');
            INSERT INTO wp_pausatf_imports (id, source_url, event_id, status, records_imported) VALUES
                (1, 'https://www.pausatf.org/data/2026/deleted.html', 100, 'completed', 2),
                (2, 'https://www.pausatf.org/data/2026/kept.html', 101, 'completed', 1);
        ");

        // Deleting a regular page leaves event tables untouched.
        ReferentialIntegrity::on_delete_post(200);
        self::assertSame(3, (int) $this->pdo->query('SELECT COUNT(*) FROM wp_pausatf_grand_prix_events')->fetchColumn());
        self::assertSame(3, (int) $this->pdo->query('SELECT COUNT(*) FROM wp_pausatf_results')->fetchColumn());

        // Deleting event 100 removes its GP mappings and NOT NULL result rows, while nulling imports.event_id.
        ReferentialIntegrity::on_delete_post(100);
        self::assertSame('', $this->wpdb->last_error);

        self::assertSame(
            [101],
            array_map('intval', $this->pdo->query('SELECT event_id FROM wp_pausatf_grand_prix_events')->fetchAll(\PDO::FETCH_COLUMN))
        );
        self::assertSame(
            [101],
            array_map('intval', $this->pdo->query('SELECT event_id FROM wp_pausatf_results')->fetchAll(\PDO::FETCH_COLUMN))
        );

        $imports = $this->pdo->query('SELECT id, source_url, event_id, records_imported FROM wp_pausatf_imports ORDER BY id')
            ->fetchAll(\PDO::FETCH_ASSOC);
        self::assertCount(2, $imports);
        self::assertNull($imports[0]['event_id']);
        self::assertSame(2, (int) $imports[0]['records_imported']);
        self::assertSame(101, (int) $imports[1]['event_id']);

        // Missing optional tables do not produce SQL errors on event deletion.
        $this->pdo->exec('DROP TABLE wp_pausatf_grand_prix_events');
        ReferentialIntegrity::on_delete_post(101);
        self::assertSame('', $this->wpdb->last_error);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM wp_pausatf_results')->fetchColumn());
    }

    public function testDeletingAthleteClearsTableForeignKeysAndUnlocksUserClaim(): void {
        $this->pdo->exec("
            INSERT INTO wp_posts (ID, post_title, post_type, post_status) VALUES
                (40, 'Deleted Athlete', 'pausatf_athlete', 'publish'),
                (41, 'Other Athlete', 'pausatf_athlete', 'publish'),
                (42, 'Unclaimed Athlete', 'pausatf_athlete', 'publish');
            INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES
                (40, '_pausatf_claimed_by', '2'),
                (40, '_pausatf_claimed_at', '2026-01-01 12:00:00'),
                (41, '_pausatf_claimed_by', '3'),
                (41, '_pausatf_claimed_at', '2026-01-01 12:00:00');
            INSERT INTO wp_usermeta (user_id, meta_key, meta_value) VALUES
                (2, '_pausatf_athlete_id', '40'),
                (3, '_pausatf_athlete_id', '41');
            INSERT INTO wp_pausatf_results (id, event_id, athlete_id, athlete_name) VALUES
                (1, 100, 40, 'Deleted Athlete'),
                (2, 100, 41, 'Other Athlete');
            INSERT INTO wp_pausatf_records
                (id, record_type, event, venue_type, gender, division_code, performance, performance_display,
                 athlete_name, athlete_id, record_date, verified)
            VALUES
                (1, 'association', '5K', 'road', 'F', 'W40', 1050.0, '17:30', 'Deleted Athlete', 40, '2025-05-01', 1),
                (2, 'association', '10K', 'road', 'F', 'W40', 2200.0, '36:40', 'Other Athlete', 41, '2025-05-01', 1);
            INSERT INTO wp_pausatf_pending_records
                (id, record_type, event, venue_type, gender, division_code, performance, performance_display,
                 athlete_name, athlete_id, record_date, status)
            VALUES
                (1, 'association', '5K', 'road', 'F', 'W45', 1100.0, '18:20', 'Deleted Athlete', 40, '2026-05-01', 'pending'),
                (2, 'association', '10K', 'road', 'F', 'W45', 2300.0, '38:20', 'Other Athlete', 41, '2026-05-01', 'pending');
            INSERT INTO wp_pausatf_grand_prix_standings (id, series_id, athlete_id, athlete_name, gender) VALUES
                (1, 7, 40, 'Deleted Athlete', 'F'),
                (2, 7, 41, 'Other Athlete', 'F');
            INSERT INTO wp_pausatf_rankings
                (id, event, gender, division_code, rank_position, athlete_id, athlete_name,
                 best_performance, best_performance_display)
            VALUES
                (1, '5K', 'F', 'W40', 1, 40, 'Deleted Athlete', 1050.0, '17:30'),
                (2, '5K', 'F', 'W40', 2, 41, 'Other Athlete', 1100.0, '18:20');
        ");

        $claims = AthleteClaim::instance();
        $GLOBALS['pausatf_test_actor'] = 2;
        self::assertNotTrue($claims->can_claim(2, 42));

        // Simulate permanent deletion of athlete post 40 in WordPress.
        ReferentialIntegrity::on_delete_post(40, (object) ['ID' => 40, 'post_type' => 'pausatf_athlete']);
        $this->pdo->exec('DELETE FROM wp_postmeta WHERE post_id = 40; DELETE FROM wp_posts WHERE ID = 40;');
        self::assertSame('', $this->wpdb->last_error);

        foreach ([
            'wp_pausatf_results',
            'wp_pausatf_records',
            'wp_pausatf_pending_records',
            'wp_pausatf_grand_prix_standings',
            'wp_pausatf_rankings',
        ] as $table) {
            $first = $this->pdo->query("SELECT athlete_id, athlete_name FROM {$table} WHERE id = 1")->fetch(\PDO::FETCH_ASSOC);
            $second = $this->pdo->query("SELECT athlete_id, athlete_name FROM {$table} WHERE id = 2")->fetch(\PDO::FETCH_ASSOC);
            self::assertNull($first['athlete_id'], $table);
            self::assertSame('Deleted Athlete', $first['athlete_name'], $table);
            self::assertSame(41, (int) $second['athlete_id'], $table);
        }

        self::assertSame([], get_user_meta(2, '_pausatf_athlete_id'));
        self::assertSame(['41'], get_user_meta(3, '_pausatf_athlete_id'));
        self::assertTrue($claims->can_claim(2, 42));
    }

    public function testDeletedUserClearsClaimedByAndClaimedAtOnAthleteProfile(): void {
        $this->pdo->exec("
            INSERT INTO wp_posts (ID, post_title, post_type, post_status) VALUES
                (40, 'Claimed By User 2', 'pausatf_athlete', 'publish'),
                (41, 'Claimed By User 22', 'pausatf_athlete', 'publish');
            INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES
                (40, '_pausatf_claimed_by', '2'),
                (40, '_pausatf_claimed_at', '2026-01-01 12:00:00'),
                (41, '_pausatf_claimed_by', '22'),
                (41, '_pausatf_claimed_at', '2026-01-01 12:00:00');
            INSERT INTO wp_usermeta (user_id, meta_key, meta_value) VALUES
                (2, '_pausatf_athlete_id', '40'),
                (22, '_pausatf_athlete_id', '41');
        ");

        $claims = AthleteClaim::instance();
        $GLOBALS['pausatf_test_actor'] = 3;
        self::assertNotTrue($claims->can_claim(3, 40));

        // Simulate wp_delete_user(2): core removes user 2's usermeta and fires deleted_user.
        $this->pdo->exec('DELETE FROM wp_usermeta WHERE user_id = 2');
        unset($GLOBALS['pausatf_test_users'][2]);
        ReferentialIntegrity::on_deleted_user(2);

        self::assertSame([], get_post_meta(40, '_pausatf_claimed_by'));
        self::assertSame([], get_post_meta(40, '_pausatf_claimed_at'));
        self::assertSame(['22'], get_post_meta(41, '_pausatf_claimed_by'));
        self::assertSame(['2026-01-01 12:00:00'], get_post_meta(41, '_pausatf_claimed_at'));
        self::assertTrue($claims->can_claim(3, 40));
    }

    public function testMultisiteAthleteAndUserDeletionPreservesOtherSiteLinksAndSweepsAllBlogs(): void {
        $GLOBALS['pausatf_test_multisite'] = true;
        $GLOBALS['pausatf_test_site_ids'] = [1, 2];
        $GLOBALS['pausatf_test_blog_id'] = 1;
        $GLOBALS['pausatf_test_blog_stack'] = [];

        $this->pdo->exec("
            CREATE TABLE wp_2_posts (
                ID INTEGER PRIMARY KEY AUTOINCREMENT,
                post_title TEXT NOT NULL DEFAULT '',
                post_type TEXT NOT NULL,
                post_status TEXT NOT NULL DEFAULT 'publish',
                post_password TEXT NOT NULL DEFAULT ''
            );
            CREATE TABLE wp_2_postmeta (
                meta_id INTEGER PRIMARY KEY AUTOINCREMENT,
                post_id INTEGER NOT NULL,
                meta_key TEXT NOT NULL,
                meta_value TEXT NOT NULL DEFAULT ''
            );
            CREATE TABLE wp_2_pausatf_results (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_id INTEGER NOT NULL,
                athlete_id INTEGER DEFAULT NULL,
                athlete_name TEXT NOT NULL
            );

            -- Site 1 has athlete 40 claimed by user 2.
            INSERT INTO wp_posts (ID, post_title, post_type, post_status) VALUES
                (40, 'Site 1 Athlete 40', 'pausatf_athlete', 'publish');
            INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES
                (40, '_pausatf_claimed_by', '2'),
                (40, '_pausatf_claimed_at', '2026-01-01 12:00:00');
            INSERT INTO wp_usermeta (user_id, meta_key, meta_value) VALUES
                (2, '_pausatf_athlete_id', '40'),
                (3, '_pausatf_athlete_id', '55');

            -- Site 2 has an UNCLAIMED athlete 40 (same site-local post ID!) and athlete 55 claimed by user 3.
            INSERT INTO wp_2_posts (ID, post_title, post_type, post_status) VALUES
                (40, 'Site 2 Unclaimed 40', 'pausatf_athlete', 'publish'),
                (55, 'Site 2 Claimed 55', 'pausatf_athlete', 'publish');
            INSERT INTO wp_2_postmeta (post_id, meta_key, meta_value) VALUES
                (55, '_pausatf_claimed_by', '3'),
                (55, '_pausatf_claimed_at', '2026-02-01 12:00:00');
            INSERT INTO wp_2_pausatf_results (id, event_id, athlete_id, athlete_name) VALUES
                (1, 200, 40, 'Site 2 Unclaimed 40'),
                (2, 200, 55, 'Site 2 Claimed 55');
        ");

        // Deleting unclaimed athlete 40 on Site 2 must NOT remove user 2's shared usermeta for Site 1's athlete 40.
        switch_to_blog(2);
        try {
            $post40 = (object) ['ID' => 40, 'post_type' => 'pausatf_athlete'];
            ReferentialIntegrity::on_before_delete_post(40, $post40);
            $this->pdo->exec('DELETE FROM wp_2_postmeta WHERE post_id = 40');
            ReferentialIntegrity::on_delete_post(40, $post40);
            $this->pdo->exec('DELETE FROM wp_2_posts WHERE ID = 40');
        } finally {
            restore_current_blog();
        }

        self::assertSame(['40'], get_user_meta(2, '_pausatf_athlete_id'));
        self::assertNull(
            $this->pdo->query('SELECT athlete_id FROM wp_2_pausatf_results WHERE id = 1')->fetchColumn()
        );

        // Deleting claimed athlete 55 on Site 2 follows core order: before_delete_post -> postmeta delete -> delete_post.
        switch_to_blog(2);
        try {
            $post55 = (object) ['ID' => 55, 'post_type' => 'pausatf_athlete'];
            ReferentialIntegrity::on_before_delete_post(55, $post55);
            $this->pdo->exec('DELETE FROM wp_2_postmeta WHERE post_id = 55');
            ReferentialIntegrity::on_delete_post(55, $post55);
            $this->pdo->exec('DELETE FROM wp_2_posts WHERE ID = 55');
        } finally {
            restore_current_blog();
        }

        self::assertSame([], get_user_meta(3, '_pausatf_athlete_id'));
        self::assertSame(['40'], get_user_meta(2, '_pausatf_athlete_id'));

        // Network-deleting user 2 while active on Site 2 must sweep Site 1's _pausatf_claimed_by/_pausatf_claimed_at.
        $this->pdo->exec("
            INSERT INTO wp_2_posts (ID, post_title, post_type, post_status) VALUES
                (60, 'Site 2 Claimed By User 2', 'pausatf_athlete', 'publish');
            INSERT INTO wp_2_postmeta (post_id, meta_key, meta_value) VALUES
                (60, '_pausatf_claimed_by', '2'),
                (60, '_pausatf_claimed_at', '2026-03-01 12:00:00');
        ");
        $this->pdo->exec('DELETE FROM wp_usermeta WHERE user_id = 2');
        ReferentialIntegrity::on_deleted_user(2);

        self::assertSame(1, get_current_blog_id());
        self::assertSame([], get_post_meta(40, '_pausatf_claimed_by'));
        self::assertSame([], get_post_meta(40, '_pausatf_claimed_at'));
        self::assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM wp_2_postmeta WHERE post_id = 60 AND meta_key IN ('_pausatf_claimed_by', '_pausatf_claimed_at')")->fetchColumn()
        );
    }
}
