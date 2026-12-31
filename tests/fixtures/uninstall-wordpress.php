<?php
/** Records what uninstall.php removes. */

$GLOBALS['deleted_meta'] = $GLOBALS['removed_roles'] = [];

if (!function_exists('delete_metadata')) {
    function delete_metadata($type, $id, $key, $value = '', $all = false): void { $GLOBALS['deleted_meta'][] = [$type, $key]; }
}
if (!function_exists('remove_role')) {
    function remove_role($role): void { $GLOBALS['removed_roles'][] = $role; }
}
if (!function_exists('is_multisite')) {
    function is_multisite(): bool { return false; }
}

$GLOBALS['wpdb'] = new class {
    public string $prefix = 'wp_';
    /** @var list<string> */
    public array $queries = [];
    public function esc_like(string $value): string { return $value; }
    public function prepare(string $sql, ...$args): string { return $args[0]; }
    public function get_var(string $sql): string { return $sql; }
    public function query(string $sql): int { $this->queries[] = $sql; return 1; }
};
