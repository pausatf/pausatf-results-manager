<?php
/** SQLite adapter for the public query tests and local benchmark. */
namespace PAUSATF\Results\Tests;

final class PublicResultsWpdb {
    public int $queries = 0;
    public ?\Closure $before_results = null;
    public string $last_error = '';
    public object $dbh;
    public string $last_query = '';
    public int $insert_id = 0;
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public string $usermeta = 'wp_usermeta';

    public function __construct(public \PDO $db) {
        // SQLite before 3.44 lacks CONCAT. Club grouping passes non-null fields.
        if ($db instanceof \Pdo\Sqlite && version_compare($db->getAttribute(\PDO::ATTR_SERVER_VERSION), '3.44', '<')) {
            $db->createFunction('concat', static fn(...$values) => implode('', $values));
        }
    }

    public function esc_like(string $term): string {
        return addcslashes($term, '_%\\');
    }

    public function prepare(string $sql, ...$args): string {
        // SQLite needs the MySQL default LIKE escape character specified explicitly.
        $sql = str_replace('LIKE %s', "LIKE %s ESCAPE '\\'", $sql);
        $i = 0;
        return preg_replace_callback('/%[ds]/', function ($m) use (&$i, $args) {
            $arg = $args[$i++];
            return $m[0] === '%d' ? (string) (int) $arg : $this->db->quote($arg);
        }, $sql);
    }

    public function get_results(string $sql, $mode = 'OBJECT'): array {
        ++$this->queries;
        $this->last_query = $sql;
        if ($this->before_results !== null) {
            ($this->before_results)($sql);
        }
        if ($this->last_error !== '') {
            return [];
        }
        return $this->db->query($sql)->fetchAll($mode === ARRAY_A ? \PDO::FETCH_ASSOC : \PDO::FETCH_OBJ);
    }

    public function get_col(string $sql): array {
        ++$this->queries;
        return $this->db->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function get_var(string $sql): mixed {
        ++$this->queries;
        if (str_starts_with($sql, 'SELECT ENGINE FROM information_schema.tables')) {
            return 'InnoDB';
        }
        if ($sql === "SHOW COLUMNS FROM wp_pausatf_imports LIKE 'event_id'") {
            return $this->db->query("SELECT name FROM pragma_table_info('wp_pausatf_imports') WHERE name='event_id'")->fetchColumn();
        }
        return $this->db->query($sql)->fetchColumn();
    }

    public function query(string $sql): int|false {
        return $this->db->exec($sql === 'START TRANSACTION' ? 'BEGIN' : $sql);
    }

    public function insert(string $table, array $data): int|false {
        $statement = $this->db->prepare("INSERT INTO {$table} (" . implode(',', array_keys($data))
            . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')');
        if (!$statement->execute(array_values($data))) {
            return false;
        }
        $this->insert_id = (int) $this->db->lastInsertId();
        return 1;
    }

    public function delete(string $table, array $where): int|false {
        $clauses = [];
        foreach ($where as $column => $value) {
            $clauses[] = $value === null ? "{$column} IS NULL" : "{$column} = " . $this->db->quote((string) $value);
        }
        return $this->db->exec("DELETE FROM {$table} WHERE " . implode(' AND ', $clauses));
    }

    public function get_row(string $sql, $mode = 'OBJECT'): array|object|null {
        return $this->get_results($sql, $mode)[0] ?? null;
    }
}
