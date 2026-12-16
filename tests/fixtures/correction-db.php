<?php
/** WordPress and connection doubles for the isolated correction tests. */
namespace PAUSATF\Results\Storage;

function current_user_can($cap, ...$args) {
    return $cap === 'manage_options' ? $GLOBALS['manager'] : ($cap === 'edit_post' && $args === [42]);
}
function get_post_type($event) { return 'pausatf_event'; }
function get_post_status($event) { return 'publish'; }
function get_current_user_id() { return 17; }
function wp_cache_delete(...$args) { $GLOBALS['notifications'][] = $args; }
function do_action(...$args) { $GLOBALS['notifications'][] = $args; }

class CorrectionDb {
    public bool $reset_busy = false;
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public int $insert_id = 0;
    public int $result_inserts = 0;
    public int $affected_rows = 0;
    public int $warning_count = 0;
    public string $last_error = '';
    public function get_col(string $key): array {
        $stmt = $this->db->prepare('SELECT DISTINCT post_id FROM wp_postmeta WHERE meta_key = ?');
        $stmt->execute([$key]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }
    public string $fail = '';
    public object $dbh;

    public function __construct(public \PDO $db) {
        $this->dbh = $this;
        if ($db instanceof \Pdo\Sqlite) {
            $db->createFunction('IS_FREE_LOCK', fn($key) => (int) !$this->reset_busy);
        }
    }

    public function prepare(string $sql, string $table): string {
        return $table;
    }

    public function get_var(string $table): string {
        return $table === $this->fail ? 'MyISAM' : 'InnoDB';
    }

    public function query(string $sql): bool|object {
        if ($this->fail === $sql) {
            return false;
        }
        return match ($sql) {
            'SET TRANSACTION READ WRITE' => !$this->db->inTransaction(),
            'START TRANSACTION' => $this->db->beginTransaction(),
            'ROLLBACK' => $this->db->rollBack(),
            'COMMIT' => $this->db->commit(),
        };
    }

    public function execute_query(string $sql, array $params): bool|object {
        if ($this->fail !== '' && str_starts_with($sql, $this->fail)) {
            return false;
        }
        if (str_starts_with($sql, 'INSERT INTO `wp_pausatf_results`')) {
            ++$this->result_inserts;
        }
        $stmt = $this->db->prepare(str_replace([' FOR UPDATE', ' LOCK IN SHARE MODE'], '', $sql));
        $stmt->execute($params);
        $this->affected_rows = $stmt->rowCount();
        $this->insert_id = (int) $this->db->lastInsertId();
        if (!str_starts_with($sql, 'SELECT')) {
            return true;
        }
        return new class($stmt) {
            public function __construct(private \PDOStatement $stmt) {}
            public function fetch_assoc() { return $this->stmt->fetch(\PDO::FETCH_ASSOC); }
            public function fetch_all(int $mode) { return $this->stmt->fetchAll(\PDO::FETCH_ASSOC); }
        };
    }
}

namespace PAUSATF\Results\Admin;

function wp_unslash($str) { return stripslashes($str); }
function check_admin_referer($action) {
    if ($action !== ($_POST['_wpnonce'] ?? null)) {
        throw new \RuntimeException('invalid nonce');
    }
}
function admin_url($path) { return 'https://example.invalid/wp-admin/' . $path; }
function add_query_arg($args, $url) {
    $parts = [];
    foreach ($args as $key => $value) {
        $parts[] = "$key=$value";
    }
    return $url . '?' . implode('&', $parts);
}
function wp_safe_redirect($url) { throw new \RuntimeException($url); }
function current_user_can($cap, ...$args) {
    return $GLOBALS['profile_caps'][$cap] ?? \PAUSATF\Results\Storage\current_user_can($cap, ...$args);
}
function esc_html__($value, $domain) { return esc_html($value); }
function esc_html_e($value, $domain) { echo esc_html($value); }
function esc_url($url) { return esc_attr($url); }
function get_the_title($event) { return 'Winter 5K'; }
function wp_nonce_field($action) {
    echo '<input type="hidden" name="_wpnonce" value="' . esc_attr($action) . '">';
}
function submit_button($text) { echo '<button type="submit">' . esc_html($text) . '</button>'; }
