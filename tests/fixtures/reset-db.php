<?php
/** Real SQLite writes and rollback. Simulate only MySQL metadata and connection locks. */
namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Storage\CorrectionDb;

require_once __DIR__ . '/correction-db.php';

final class ResetDb extends CorrectionDb {
    public string $usermeta = 'wp_usermeta';
    public bool $keep_meta = false;
    public bool $unsafe_engine = false;
    public array $locks = [];
    public string $options = 'wp_options';
    public array $deleted = [];
    public array $queries = [];
    public ?\Closure $before_delete = null;
    public ?\Closure $before_lock = null;

    public function __construct(\Pdo\Sqlite $db) {
        parent::__construct($db);
        $db->createFunction('IS_FREE_LOCK', fn($key) => (int) !isset($this->locks[$key]));
        $db->createFunction('GET_LOCK', function ($key) {
            $this->locks[$key] = 17;
            return 1;
        });
        $db->createFunction('RELEASE_LOCK', function ($key) {
            unset($this->locks[$key]);
            return 1;
        });
        $db->createFunction('CONNECTION_ID', static fn() => 17);
        $db->createFunction('IS_USED_LOCK', fn($key) => $this->locks[$key] ?? null);
        $db->exec("CREATE TABLE wp_usermeta (user_id INTEGER, meta_key TEXT, meta_value TEXT);
            CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT);
            CREATE TABLE IF NOT EXISTS wp_pausatf_imports (id INTEGER PRIMARY KEY);
            CREATE TABLE IF NOT EXISTS wp_pausatf_results (id INTEGER PRIMARY KEY AUTOINCREMENT);
            CREATE TABLE IF NOT EXISTS wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT);
            CREATE TABLE IF NOT EXISTS wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT)");
    }

    public function prepare(string $sql, string $table, ...$values): string {
        if (!$values) {
            return parent::prepare($sql, $table);
        }
        return vsprintf(str_replace('%s', "%s ESCAPE '\\'", $sql), array_map($this->db->quote(...), [$table, ...$values]));
    }

    public function esc_like(string $text): string {
        return addcslashes($text, '_%\\');
    }

    public function query(string $sql): bool|object {
        $this->queries[] = $sql;
        if ($sql === $this->fail) {
            return false;
        }
        if (str_starts_with($sql, 'DELETE FROM')) {
            return $this->db->exec($sql) !== false;
        }
        if (str_starts_with($sql, 'SELECT 1 FROM')) {
            return $this->execute_query($sql, []);
        }
        if (str_contains($sql, 'FOR UPDATE NOWAIT')) {
            if ($this->before_lock) {
                ($this->before_lock)();
            }
            return $this->execute_query(str_replace(' FOR UPDATE NOWAIT', '', $sql), []);
        }
        return parent::query($sql);
    }

    public function execute_query(string $sql, array $params): bool|object {
        if (str_contains($sql, 'information_schema.tables')) {
            $engine = $this->unsafe_engine ? 'MyISAM' : 'InnoDB';
            $sql = "SELECT '$engine' AS ENGINE, 1 AS automatic FROM sqlite_master WHERE type='table' AND name = ?";
        }
        return parent::execute_query($sql, $params);
    }
}

namespace PAUSATF\Results\Admin;

function add_filter($hook, $callback, $priority) {
    $GLOBALS['pausatf_test_filters'][$hook] = $callback;
}

function remove_filter($hook, $callback, $priority) {
    if (($GLOBALS['pausatf_test_filters'][$hook] ?? null) === $callback) {
        unset($GLOBALS['pausatf_test_filters'][$hook]);
    }
}

function get_option($key) {
    return $GLOBALS['effective_owner'] ?? 'pausatf-results';
}

function get_post_stati($args) {
    return $args['exclude_from_search'] ? ['trash', 'auto-draft', 'inherit'] : [];
}

function wp_delete_post($id, $force) {
    global $wpdb;
    if (!$force || $wpdb->db->inTransaction()) {
        throw new \RuntimeException('Unexpected post cleanup scope');
    }
    if ($wpdb->before_delete && ($result = ($wpdb->before_delete)($id)) !== null) {
        return $result;
    }
    if (!$wpdb->keep_meta) {
        $meta = apply_filters('query', "DELETE FROM {$wpdb->postmeta} WHERE post_id = ?");
        $wpdb->db->prepare($meta)->execute([$id]);
    }
    $sql = apply_filters('query', "DELETE FROM {$wpdb->posts} WHERE ID = ?");
    $wpdb->deleted[] = $id;
    return $wpdb->db->prepare($sql)->execute([$id]);
}

function wp_verify_nonce($token, $action) { return $token === $action; }
function wp_send_json_error($message) { throw new \RuntimeException($message); }
function wp_send_json_success($data) { $GLOBALS['success'] = $data; }
