<?php
/** WordPress installer boundary for the process-isolated repair tests. */
require_once __DIR__ . '/integration-settings.php';

function plugin_dir_path($file) { return dirname($file) . '/'; }
function plugin_dir_url($file) { return 'https://example.test/results/'; }
function plugin_basename($file) { return basename($file); }
function register_activation_hook($file, $handler) {}
function register_deactivation_hook($file, $handler) {}
function wp_doing_ajax() { return true; }
function wp_send_json_success($result) {
    $GLOBALS['repair_response'] = $result;
    throw new RuntimeException('success');
}
function wp_send_json_error($result) { throw new RuntimeException($result); }

function dbDelta($sql) {
    global $wpdb;
    preg_match('/CREATE TABLE (\w+)/', $sql, $table);
    preg_match_all('/^ +([a-z_]+) (?:var|big|small|tiny|int|decimal|text|datetime|date|enum)/m', $sql, $fields);
    if ($wpdb->fail_table === $table[1]) {
        return;
    }
    $wpdb->tables[$table[1]] = array_diff($fields[1], [$wpdb->missing]);
}

$GLOBALS['wpdb'] = new class {
    public string $prefix = 'wp_7_';
    public string $last_error = '';
    public string $missing = '';
    public string $fail_table = '';
    public array $tables = [];

    public function get_charset_collate(): string { return ''; }
    public function prepare(string $sql, ...$args): string { return $sql; }
    public function get_var(string $query): mixed { return null; }
    public function query(string $query): int|bool { return 1; }
    public function get_col(string $query): array {
        preg_match('/SHOW COLUMNS FROM `(\w+)`/', $query, $matches);
        return $this->tables[$matches[1]] ?? [];
    }
};
require_once dirname(__DIR__, 2) . '/includes/class-listed-sex.php';
require_once dirname(__DIR__, 2) . '/pausatf-results.php';
