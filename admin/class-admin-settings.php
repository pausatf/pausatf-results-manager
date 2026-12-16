<?php
/**
 * Admin Settings Handler
 *
 * Handles AJAX operations for admin tools and settings.
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results\Admin;

use PAUSATF\Results\AthleteDatabase;
use PAUSATF\Results\EventSummaryCache;
use PAUSATF\Results\FeatureManager;
use PAUSATF\Results\SyncScheduler;
use PAUSATF\Results\Storage\ResultCorrections;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin Settings class
 */
class AdminSettings {

    /**
     * Initialize admin settings
     */
    public static function init(): void {
        // Register AJAX handlers
        add_action('wp_ajax_pausatf_bulk_create_athletes', [self::class, 'ajax_bulk_create_athletes']);
        add_action('wp_ajax_pausatf_reparse_all', [self::class, 'ajax_reparse_all']);
        add_action('wp_ajax_pausatf_scan_records', [self::class, 'ajax_scan_records']);
        add_action('wp_ajax_pausatf_regenerate_rankings', [self::class, 'ajax_regenerate_rankings']);
        add_action('wp_ajax_pausatf_repair_tables', [self::class, 'ajax_repair_tables']);
        add_action('wp_ajax_pausatf_clear_cache', [self::class, 'ajax_clear_cache']);
        add_action('wp_ajax_pausatf_delete_all', [self::class, 'ajax_delete_all']);
    }

    /** Bind the form to the saved preferences and the controls this server can display. */
    public static function feature_revision(): string {
        $values = [get_option('pausatf_features', []), FeatureManager::feature_controls()];
        return wp_hash(wp_get_session_token() . "\0" . serialize($values), 'nonce');
    }

    /**
     * @param array<string, mixed> $input Slashed form data.
     * @return array{type: string, message: string}
     */
    public static function save_features(array $input): array {
        if (!current_user_can('manage_options') || !is_string($input['_wpnonce'] ?? null)
            || !wp_verify_nonce($input['_wpnonce'], 'pausatf_features')) {
            return ['type' => 'error', 'message' => __('Could not verify this request. Reload the page and try again.', 'pausatf-results')];
        }
        return self::save_options($input, self::apply_feature_changes(...));
    }

    /**
     * @param array<string, mixed> $input
     * @return array{type: string, message: string}
     */
    private static function apply_feature_changes(array $input): array {
        $values = $input['features'] ?? null;
        $controls = FeatureManager::feature_controls();
        $fixed = array_filter($controls, static fn($toggleable) => !$toggleable);
        if (!is_array($values) || !is_string($input['feature_revision'] ?? null)
            || !hash_equals(self::feature_revision(), $input['feature_revision'])
            || array_diff_key($values, $controls) || array_diff_key($fixed, $values)
            || array_filter($values, static fn($value) => $value !== '1')) {
            return ['type' => 'error', 'message' => __('The feature list changed or the submission was incomplete. Reload the page and try again.', 'pausatf-results')];
        }

        // Only rendered checkboxes can indicate an intentional opt-out by omission.
        $states = FeatureManager::sanitize_features($values + array_fill_keys(array_keys($controls), false));
        $effective = FeatureManager::resolve_states($states);
        foreach (array_keys($values) as $id) {
            foreach (FeatureManager::get_dependencies($id) as $dependency) {
                if (empty($effective[$dependency])) {
                    /* translators: 1: Selected feature. 2: Required feature. */
                    return ['type' => 'error', 'message' => sprintf(__('%1$s requires %2$s. No changes were saved.', 'pausatf-results'),
                        FeatureManager::get_feature($id)['name'] ?? $id,
                        FeatureManager::get_feature($dependency)['name'] ?? $dependency)];
                }
            }
        }
        update_option('pausatf_features', $states);
        FeatureManager::clear_cache();
        if (get_option('pausatf_features') !== $states) {
            return ['type' => 'error', 'message' => __('Could not save feature settings. Review the current values and try again.', 'pausatf-results')];
        }
        return ['type' => 'success', 'message' => __('Feature settings saved. Reload the page to load the selected features.', 'pausatf-results')];
    }

    /** @return array<string, string> */
    public static function sync_frequencies(): array {
        return [
            'hourly' => __('Hourly', 'pausatf-results'),
            'twicedaily' => __('Twice Daily', 'pausatf-results'),
            'daily' => __('Daily', 'pausatf-results'),
            'weekly' => __('Weekly', 'pausatf-results'),
        ];
    }

    /**
     * @param array<string, mixed> $input Slashed form data.
     * @return array{type: string, message: string, field?: string}
     */
    public static function save_general(array $input): array {
        if (!current_user_can('manage_options') || !is_string($input['_wpnonce'] ?? null)
            || !wp_verify_nonce($input['_wpnonce'], 'pausatf_settings')) {
            return ['type' => 'error', 'message' => __('Could not verify this request. Reload the page and try again.', 'pausatf-results')];
        }

        $frequency = $input['sync_frequency'] ?? null;
        $minimum = $input['min_events'] ?? null;
        if (!is_string($frequency) || !isset(self::sync_frequencies()[$frequency])) {
            return ['type' => 'error', 'field' => 'sync_frequency', 'message' => __('Select a listed sync frequency.', 'pausatf-results')];
        }
        if (!is_string($minimum) || !preg_match('/^(?:[1-9]|1[0-9]|20)$/D', $minimum)) {
            return ['type' => 'error', 'field' => 'min_events', 'message' => __('Minimum Events must be a whole number from 1 to 20.', 'pausatf-results')];
        }
        foreach (['sync_enabled', 'auto_create_athletes'] as $checkbox) {
            if (array_key_exists($checkbox, $input) && $input[$checkbox] !== '1') {
                return ['type' => 'error', 'message' => __('Invalid checkbox value. Reload the page and try again.', 'pausatf-results')];
            }
        }

        // Disable first or enable last so the option hooks never start a job at an interim frequency.
        $sync = ['pausatf_sync_frequency' => $frequency, 'pausatf_sync_enabled' => (int) isset($input['sync_enabled'])];
        $options = (isset($input['sync_enabled']) ? $sync : array_reverse($sync)) + [
            'pausatf_auto_create_athletes' => (int) isset($input['auto_create_athletes']),
            'pausatf_min_events_for_athlete' => (int) $minimum,
        ];
        foreach ($options as $key => $value) {
            update_option($key, $value);
            $stored = get_option($key, null);
            if (!is_scalar($stored) || (string) $stored !== (string) $value) {
                return ['type' => 'error', 'message' => __('Some settings could not be saved. Review the current values and try again.', 'pausatf-results')];
            }
        }

        // Unchanged options do not fire hooks. Saving again can restore a missing job.
        if (!SyncScheduler::reconcile_schedule()) {
            return ['type' => 'error', 'message' => __('Settings saved, but WordPress could not update the sync schedule. Check WP-Cron and save again.', 'pausatf-results')];
        }
        return ['type' => 'success', 'message' => __('Settings saved.', 'pausatf-results')];
    }

    /**
     * Only the supported providers and options belong to this form.
     *
     * @return array<string, array{name: string, icon: string, fields: array<string, string>}>
     */
    public static function integration_groups(): array {
        $labels = [
            'runsignup_api_key' => __('API Key', 'pausatf-results'),
            'runsignup_api_secret' => __('API Secret', 'pausatf-results'),
            'athlinks_api_key' => __('API Key', 'pausatf-results'),
            'usatf_api_key' => __('API Key', 'pausatf-results'),
            'usatf_api_secret' => __('API Secret', 'pausatf-results'),
            'strava_client_id' => __('Client ID', 'pausatf-results'),
            'strava_client_secret' => __('Client Secret', 'pausatf-results'),
        ];
        $enabled = FeatureManager::get_all_states();
        $groups = [];
        foreach (['runsignup_integration', 'athlinks_integration', 'usatf_verification', 'strava_sync'] as $id) {
            $feature = FeatureManager::get_feature($id);
            if ($feature && !empty($enabled[$id])) {
                $groups[$id] = [
                    'name' => $feature['name'],
                    'icon' => $feature['icon'],
                    'fields' => array_intersect_key($labels, array_flip($feature['settings'])),
                ];
            }
        }
        return $groups;
    }

    /**
     * Bind each edit to the whole provider, including its unchanged fields.
     *
     * @param array<string, string> $fields Field names and labels.
     */
    public static function integration_revision(array $fields): string {
        $values = [];
        foreach ($fields as $field => $label) {
            $values[$field] = get_option('pausatf_' . $field, '');
        }
        return wp_hash(wp_get_session_token() . "\0" . serialize($values), 'nonce');
    }

    /**
     * @param array<string, mixed> $input Slashed form data.
     * @return array{type: string, message: string, field?: string}
     */
    public static function save_integrations(array $input): array {
        if (!current_user_can('manage_options') || !is_string($input['_wpnonce'] ?? null)
            || !wp_verify_nonce($input['_wpnonce'], 'pausatf_integrations')) {
            return ['type' => 'error', 'message' => __('Could not verify this request. Reload the page and try again.', 'pausatf-results')];
        }

        return self::save_options($input, self::apply_integration_changes(...));
    }

    /**
     * Feature and provider forms both depend on the active feature list.
     *
     * @param array<string, mixed> $input
     * @param callable(array<string, mixed>): array{type: string, message: string, field?: string} $apply
     * @return array{type: string, message: string, field?: string}
     */
    private static function save_options(array $input, callable $apply): array {
        // Serialize form saves across requests. MySQL lets the same connection re-enter a lock.
        global $wpdb;
        static $busy = false;
        $lock = 'pausatf-options-' . substr(hash('sha256', (defined('DB_NAME') ? DB_NAME : '') . ':' . $wpdb->options), 0, 48);
        if ($busy || (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
            return ['type' => 'error', 'message' => __('Settings are being updated. Reload the page and try again.', 'pausatf-results')];
        }
        $busy = true;
        try {
            // WordPress may have cached the previous settings before this request acquired the lock.
            foreach (['alloptions', 'notoptions', 'pausatf_features'] as $key) {
                wp_cache_delete($key, 'options');
            }
            FeatureManager::clear_cache();
            return $apply($input);
        } finally {
            $busy = false;
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /**
     * @param array<string, mixed> $input Slashed form data.
     * @return array{type: string, message: string, field?: string}
     */
    private static function apply_integration_changes(array $input): array {
        $remove = $input['pausatf_remove'] ?? [];
        $revisions = $input['pausatf_revision'] ?? [];
        if (!is_array($remove) || !is_array($revisions)) {
            return ['type' => 'error', 'message' => __('Invalid integration form. Reload the page and try again.', 'pausatf-results')];
        }

        // Validate all requested edits before writing any options.
        $changes = [];
        $original = [];
        foreach (self::integration_groups() as $id => $group) {
            $edits = [];
            $before = [];
            foreach ($group['fields'] as $field => $label) {
                $option = 'pausatf_' . $field;
                wp_cache_delete($option, 'options');
                $before[$option] = get_option($option, '');
                $raw = $input[$field] ?? '';
                $clear = isset($remove[$field]);
                $value = is_string($raw) ? trim(wp_unslash($raw), ' ') : '';
                if (!is_string($raw) || ($clear && ($remove[$field] !== '1' || $value !== ''))
                    || preg_match('/[\s\p{C}]/u', $value) !== 0) {
                    return [
                        'type' => 'error',
                        'field' => $field,
                        'message' => sprintf(
                            /* translators: 1: Integration name. 2: Field name. */
                            __('%1$s (%2$s) needs a value without spaces or control characters. To remove it, leave it blank and select Remove.', 'pausatf-results'),
                            $group['name'], $label
                        ),
                    ];
                }
                if (!$clear && $value === '') {
                    continue;
                }
                $saved = $before[$option];
                if (!is_string($saved)) {
                    return ['type' => 'error', 'field' => $field, 'message' => __('Could not read the saved integration setting.', 'pausatf-results')];
                }
                if ($saved !== $value) {
                    $edits[$option] = $value;
                }
            }
            if (!$edits) {
                continue;
            }
            if (!is_string($revisions[$id] ?? null)
                || !hash_equals(self::integration_revision($group['fields']), $revisions[$id])) {
                return ['type' => 'error', 'message' => __('Integration settings changed. Review the current settings and try again.', 'pausatf-results')];
            }
            $original += $before;
            $changes += $edits;
        }

        if (!$changes) {
            return ['type' => 'info', 'message' => __('No integration settings changed.', 'pausatf-results')];
        }
        $written = [];
        foreach ($changes as $option => $value) {
            if (get_option($option, '') !== $original[$option] || !self::write_integration_option($option, $value)) {
                break;
            }
            $written[$option] = $value;
        }

        // Option hooks can change a companion field, even while saving another provider.
        if ($written === $changes && self::integration_values_match($changes + $original)) {
            return ['type' => 'success', 'message' => __('Integration settings saved.', 'pausatf-results')];
        }
        // WordPress writes options separately. Restore only values that still match our edits.
        foreach ($written as $option => $value) {
            if (get_option($option, '') === $value) {
                self::write_integration_option($option, $original[$option]);
            }
        }
        return ['type' => 'error', 'message' => __('Some changes could not be saved. Review each integration before retrying.', 'pausatf-results')];
    }

    /** @param array<string, mixed> $expected */
    private static function integration_values_match(array $expected): bool {
        foreach ($expected as $option => $value) {
            if (get_option($option, '') !== $value) {
                return false;
            }
        }
        return true;
    }

    private static function write_integration_option(string $option, string $value): bool {
        if ($value === '') {
            delete_option($option);
        } else {
            update_option($option, $value, false);
        }
        return get_option($option, '') === $value;
    }

    /**
     * Verify AJAX nonce
     *
     * @return true
     */
    private static function verify_nonce(): true {
        if (!is_string($_POST['_wpnonce'] ?? null) || !wp_verify_nonce($_POST['_wpnonce'], 'pausatf_ajax')) {
            wp_send_json_error(__('Security check failed.', 'pausatf-results'));
        }

        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Permission denied.', 'pausatf-results'));
        }

        return true;
    }

    /**
     * Bulk create athlete profiles
     */
    public static function ajax_bulk_create_athletes(): void {
        if (!self::verify_nonce()) {
            return;
        }

        $type = get_post_type_object('pausatf_athlete');
        if (!$type || !current_user_can($type->cap->create_posts) || !current_user_can($type->cap->publish_posts)) {
            wp_send_json_error(__('Permission denied.', 'pausatf-results'));
        }
        $result = (new AthleteDatabase())->bulk_create_athletes((int) get_option('pausatf_min_events_for_athlete', 3));
        /* translators: 1: published profiles, 2: skipped names, 3: names meeting the event threshold. */
        $result['message'] = sprintf(
            __('Profiles published: %1$d. Skipped: %2$d. Names meeting the threshold: %3$d.', 'pausatf-results'),
            $result['created'], $result['skipped'], $result['total_eligible']
        );
        if ($result['errors']) {
            $result['message'] .= ' ' . implode(' ', array_unique($result['errors']));
            wp_send_json_error($result);
        }
        wp_send_json_success($result);
    }

    /** Retain the AJAX action. Each request now checks one source without changing the log. */
    public static function ajax_reparse_all(): void {
        self::verify_nonce();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_send_json_error(__('Submit the review form to check a source.', 'pausatf-results'));
        }
        if (!isset($_POST['pausatf_check_source'])) {
            wp_send_json_success([
                'message' => __('Open Review import sources on the Import page to check completed imports.', 'pausatf-results'),
                'review_url' => admin_url('admin.php?page=pausatf-results-import&review=completed'),
            ]);
        }
        $result = AdminImport::check_source($_POST['pausatf_check_source']);
        if (!$result['success']) {
            wp_send_json_error($result);
        }
        wp_send_json_success($result);
    }

    /**
     * Scan for potential records
     */
    public static function ajax_scan_records(): void {
        if (!self::verify_nonce()) {
            return;
        }

        if (!FeatureManager::is_enabled('records_database')) {
            wp_send_json_error(__('Records Database feature is not enabled.', 'pausatf-results'));
        }

        if (class_exists('PAUSATF\\Results\\RecordsDatabase')) {
            $records_db = new \PAUSATF\Results\RecordsDatabase();
            $records = $records_db->scan_for_records((int) date('Y'));
            wp_send_json_success([
                'message' => sprintf(
                    __('Found %d potential new records. Review them in the Records section.', 'pausatf-results'),
                    count($records)
                ),
            ]);
        } else {
            wp_send_json_error(__('RecordsDatabase class not found.', 'pausatf-results'));
        }
    }

    /**
     * Regenerate all rankings
     */
    public static function ajax_regenerate_rankings(): void {
        if (!self::verify_nonce()) {
            return;
        }

        if (!FeatureManager::is_enabled('ranking_system')) {
            wp_send_json_error(__('Ranking System feature is not enabled.', 'pausatf-results'));
        }

        if (class_exists('PAUSATF\\Results\\RankingSystem')) {
            $ranking = new \PAUSATF\Results\RankingSystem();
            $year = (int) date('Y');

            // Generate every event/sex/division ranking for the current season.
            $ranking->regenerate_all($year);

            wp_send_json_success([
                'message' => sprintf(
                    __('Rankings regenerated for %d.', 'pausatf-results'),
                    $year
                ),
            ]);
        } else {
            wp_send_json_error(__('RankingSystem class not found.', 'pausatf-results'));
        }
    }

    /**
     * Repair database tables
     */
    public static function ajax_repair_tables(): void {
        if (!self::verify_nonce()) {
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $tables_created = [];

        // Core tables
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        // Results table
        $table_results = $wpdb->prefix . 'pausatf_results';
        $sql_results = "CREATE TABLE $table_results (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_id bigint(20) unsigned NOT NULL,
            athlete_id bigint(20) unsigned DEFAULT NULL,
            athlete_name varchar(255) NOT NULL,
            athlete_age smallint unsigned DEFAULT NULL,
            place smallint unsigned DEFAULT NULL,
            division varchar(50) DEFAULT NULL,
            division_place smallint unsigned DEFAULT NULL,
            time_seconds int unsigned DEFAULT NULL,
            time_display varchar(20) DEFAULT NULL,
            points decimal(10,2) DEFAULT NULL,
            payout decimal(10,2) DEFAULT NULL,
            club varchar(100) DEFAULT NULL,
            bib varchar(20) DEFAULT NULL,
            pace varchar(20) DEFAULT NULL,
            raw_data text DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY event_id (event_id),
            KEY athlete_id (athlete_id),
            KEY athlete_name (athlete_name(100)),
            KEY division (division),
            KEY place (place)
        ) $charset_collate;";
        dbDelta($sql_results);
        $tables_created[] = 'pausatf_results';

        // Imports table
        $table_imports = $wpdb->prefix . 'pausatf_imports';
        $sql_imports = "CREATE TABLE $table_imports (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            source_url varchar(500) NOT NULL,
            source_file varchar(255) DEFAULT NULL,
            status enum('pending','processing','completed','failed') DEFAULT 'pending',
            records_imported int unsigned DEFAULT 0,
            error_message text DEFAULT NULL,
            imported_at datetime DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY source_url (source_url(255)),
            KEY status (status)
        ) $charset_collate;";
        dbDelta($sql_imports);
        $tables_created[] = 'pausatf_imports';

        // Feature-specific tables
        if (FeatureManager::is_enabled('records_database') && class_exists('PAUSATF\\Results\\RecordsDatabase')) {
            \PAUSATF\Results\RecordsDatabase::create_table();
            $tables_created[] = 'pausatf_records';
        }

        if (FeatureManager::is_enabled('ranking_system') && class_exists('PAUSATF\\Results\\RankingSystem')) {
            \PAUSATF\Results\RankingSystem::create_table();
            $tables_created[] = 'pausatf_rankings';
        }

        if (FeatureManager::is_enabled('grand_prix') && class_exists('PAUSATF\\Results\\GrandPrix')) {
            \PAUSATF\Results\GrandPrix::create_tables();
            $tables_created[] = 'pausatf_grand_prix';
            $tables_created[] = 'pausatf_grand_prix_events';
            $tables_created[] = 'pausatf_grand_prix_points';
        }

        if (FeatureManager::is_enabled('webhooks') && class_exists('PAUSATF\\Results\\Webhooks')) {
            \PAUSATF\Results\Webhooks::create_tables();
            $tables_created[] = 'pausatf_webhooks';
            $tables_created[] = 'pausatf_webhook_deliveries';
        }

        wp_send_json_success([
            'message' => sprintf(
                __('Repaired %d database tables: %s', 'pausatf-results'),
                count($tables_created),
                implode(', ', $tables_created)
            ),
        ]);
    }

    /**
     * Clear event summaries and Results Manager transient rows.
     */
    public static function ajax_clear_cache(): void {
        if (!self::verify_nonce()) {
            return;
        }

        self::delete_transients();

        EventSummaryCache::clear();

        wp_send_json_success([
            'message' => __('Cleared event summaries and Results Manager database transients.', 'pausatf-results'),
        ]);
    }

    /**
     * Tables that hold RM's results data, as the installers create them. The bundled
     * archive tables are left out because PAUSATF Site's Archive uses the same
     * pausatf_archive_ prefix, and the retired sanctions tables are kept by design.
     */
    public const DATA_TABLES = [
        'pausatf_results',
        'pausatf_imports',
        'pausatf_records',
        'pausatf_pending_records',
        'pausatf_rankings',
        'pausatf_grand_prix_series',
        'pausatf_grand_prix_events',
        'pausatf_grand_prix_standings',
        'pausatf_webhooks',
        'pausatf_webhook_logs',
    ];

    /** Transients RM sets (USATF membership lookups, certificate rate limits). PAUSATF Site also uses pausatf_ transients. */
    public const TRANSIENT_PREFIXES = ['pausatf_usatf_', 'pausatf_cert_gen_'];

    /**
     * Delete all data
     */
    public static function ajax_delete_all(): void {
        if (!self::verify_nonce()) {
            return;
        }

        $deleted = self::delete_all_data();
        if (!empty($deleted['blocked'])) {
            wp_send_json_error(__('Review active corrections and verify correction history before deleting results.', 'pausatf-results'));
            return;
        }

        wp_send_json_success([
            'message' => __('All results data has been deleted.', 'pausatf-results'),
        ]);
    }

    /**
     * Empty RM's data tables and delete the posts and transients RM owns.
     *
     * Event posts are deleted only while RM owns the pausatf_event type. When PAUSATF
     * Site's Events module owns it (see Plugin::register_post_types()), the events are
     * the site's and are left alone, as is an install that has not recorded an owner.
     *
     * @return array{tables: list<string>, post_types: list<string>, blocked?: bool} What was emptied.
     */
    public static function delete_all_data(): array {
        global $wpdb;

        if (ResultCorrections::deletion_blocked()) {
            return ['tables' => [], 'post_types' => [], 'blocked' => true];
        }

        $tables = [];
        foreach (self::DATA_TABLES as $table) {
            $full_table = $wpdb->prefix . $table;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($full_table))) === $full_table) {
                $wpdb->query("TRUNCATE TABLE `{$full_table}`");
                $tables[] = $table;
            }
        }

        EventSummaryCache::clear();
        $post_types = ['pausatf_athlete', 'pausatf_claim'];
        if (get_option('pausatf_results_event_type_owner') === 'pausatf-results') {
            $post_types[] = 'pausatf_event';
        }
        foreach ($post_types as $post_type) {
            $ids = get_posts([
                'post_type' => $post_type,
                'post_status' => 'any',
                'posts_per_page' => -1,
                'fields' => 'ids',
            ]);
            foreach ($ids as $id) {
                wp_delete_post($id, true);
            }
        }

        self::delete_transients();

        return ['tables' => $tables, 'post_types' => $post_types];
    }

    /** Delete the value and timeout rows of RM's transients only. */
    private static function delete_transients(): void {
        global $wpdb;

        foreach (self::TRANSIENT_PREFIXES as $prefix) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                $wpdb->esc_like('_transient_' . $prefix) . '%',
                $wpdb->esc_like('_transient_timeout_' . $prefix) . '%'
            ));
        }
    }
}

// Initialize admin settings
add_action('admin_init', [AdminSettings::class, 'init']);
