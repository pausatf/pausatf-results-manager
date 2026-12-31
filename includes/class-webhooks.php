<?php
/**
 * Webhook System
 *
 * Notifies external systems about events
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-jetpack-shell.php';

/**
 * Webhook management and delivery
 */
class Webhooks {
    /**
     * Webhook events
     */
    public const EVENTS = [
        'result.created' => 'When new results are imported',
        'event.created' => 'When a new event is created',
        'event.updated' => 'When an event is modified',
        'record.created' => 'When a new record is set',
        'record.approved' => 'When a record is verified',
        'athlete.claimed' => 'When an athlete profile is claimed',
        'ranking.updated' => 'When rankings are recalculated',
    ];

    /**
     * Webhooks table
     */
    private string $table {
        get {
            global $wpdb;
            return $wpdb->prefix . 'pausatf_webhooks';
        }
    }

    /**
     * Delivery log table
     */
    private string $log_table {
        get {
            global $wpdb;
            return $wpdb->prefix . 'pausatf_webhook_logs';
        }
    }

    public function __construct() {
        // Register hooks for events
        add_action('pausatf_results_imported', [$this, 'on_results_imported'], 10, 2);
        // Not save_post: it cannot tell a draft being published from an edit, and imports
        // always publish a draft.
        add_action('wp_after_insert_post', [$this, 'on_event_saved'], 10, 4);
        add_action('pausatf_new_record', [$this, 'on_new_record'], 10, 2);
        add_action('pausatf_record_approved', [$this, 'on_record_approved'], 10, 3);
        add_action('pausatf_athlete_claimed', [$this, 'on_athlete_claimed'], 10, 2);
        add_action('pausatf_rankings_updated', [$this, 'on_rankings_updated'], 10, 2);

        // Admin menu
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_init', [self::class, 'maybe_install_tables']);
        add_action('admin_post_pausatf_save_webhook', [$this, 'save_admin_webhook']);
        add_action('admin_post_pausatf_toggle_webhook', [$this, 'toggle_admin_webhook']);
    }

    /**
     * Create webhook tables
     */
    public static function create_tables(): bool {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $webhooks_table = $wpdb->prefix . 'pausatf_webhooks';
        $sql_webhooks = "CREATE TABLE {$webhooks_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            url varchar(500) NOT NULL,
            secret varchar(255) DEFAULT NULL,
            events text NOT NULL,
            is_active tinyint(1) DEFAULT 1,
            created_by bigint(20) unsigned DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY is_active (is_active)
        ) {$charset_collate};";

        $logs_table = $wpdb->prefix . 'pausatf_webhook_logs';
        $sql_logs = "CREATE TABLE {$logs_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            webhook_id bigint(20) unsigned NOT NULL,
            event varchar(50) NOT NULL,
            payload text NOT NULL,
            response_code int DEFAULT NULL,
            response_body text DEFAULT NULL,
            duration_ms int DEFAULT NULL,
            status enum('pending','success','failed') DEFAULT 'pending',
            attempts int DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            delivered_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            KEY webhook_id (webhook_id),
            KEY status (status),
            KEY created_at (created_at)
        ) {$charset_collate};";

        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        dbDelta($sql_webhooks);
        dbDelta($sql_logs);

        foreach ([$webhooks_table, $logs_table] as $created_table) {
            $columns = $wpdb->get_col("SHOW COLUMNS FROM `{$created_table}`");
            if ($wpdb->last_error !== '' || !$columns) {
                return false;
            }
        }

        return true;
    }

    /** Install missing webhook tables after the feature is enabled. */
    public static function maybe_install_tables(): void {
        if (!current_user_can('manage_options')) {
            return;
        }

        global $wpdb;
        $webhook_prefix = $wpdb->prefix . 'pausatf_webhook';
        $existing_tables = $wpdb->get_col($wpdb->prepare(
            'SHOW TABLES LIKE %s',
            $wpdb->esc_like($webhook_prefix) . '%'
        ));
        if ($wpdb->last_error !== '' || !is_array($existing_tables)) {
            return;
        }

        foreach ([$wpdb->prefix . 'pausatf_webhooks', $wpdb->prefix . 'pausatf_webhook_logs'] as $table) {
            if (!in_array($table, $existing_tables, true)) {
                self::create_tables();
                return;
            }
        }
    }

    /**
     * Register a webhook
     *
     * @param array $data Webhook configuration
     * @return int|false Webhook ID or false
     */
    public function register_webhook(array $data): int|false {
        global $wpdb;

        $url = is_string($data['url'] ?? null) ? trim($data['url']) : '';
        $events = self::validated_events($data['events'] ?? null);
        $active = $data['is_active'] ?? 1;
        if ($url === '' || !$events || !wp_http_validate_url($url)
            || !in_array($active, [0, 1, '0', '1', true, false], true)) {
            return false;
        }

        $secret = $data['secret'] ?? null;
        if ($secret !== null && (!is_string($secret) || $secret === '' || strlen($secret) > 255 || preg_match('/[\x00-\x1F\x7F]/', $secret))) {
            return false;
        }

        $result = $wpdb->insert($this->table, [
            'name' => sanitize_text_field(is_string($data['name'] ?? null) ? $data['name'] : 'Webhook'),
            'url' => esc_url_raw($url, ['http', 'https']),
            'secret' => $secret ?? wp_generate_password(32, false),
            'events' => wp_json_encode($events),
            'is_active' => (int) $active,
            'created_by' => get_current_user_id(),
        ]);

        return $result ? $wpdb->insert_id : false;
    }

    /**
     * Update webhook
     */
    public function update_webhook(int $webhook_id, array $data): bool {
        global $wpdb;

        $update_data = [];

        if (isset($data['name'])) {
            $update_data['name'] = sanitize_text_field($data['name']);
        }

        if (isset($data['url'])) {
            if (!is_string($data['url']) || !wp_http_validate_url(trim($data['url']))) {
                return false;
            }
            $update_data['url'] = esc_url_raw(trim($data['url']), ['http', 'https']);
        }

        if (isset($data['events'])) {
            $events = self::validated_events($data['events']);
            if (!$events) {
                return false;
            }
            $update_data['events'] = wp_json_encode($events);
        }

        if (array_key_exists('secret', $data)) {
            if (!is_string($data['secret']) || $data['secret'] === '' || strlen($data['secret']) > 255
                || preg_match('/[\x00-\x1F\x7F]/', $data['secret'])) {
                return false;
            }
            $update_data['secret'] = $data['secret'];
        }

        if (isset($data['is_active'])) {
            if (!in_array($data['is_active'], [0, 1, '0', '1'], true)) {
                return false;
            }
            $update_data['is_active'] = (int) $data['is_active'];
        }

        if (empty($update_data)) {
            return false;
        }

        return (bool) $wpdb->update($this->table, $update_data, ['id' => $webhook_id]);
    }

    /** @return list<string>|null */
    private static function validated_events(mixed $events): ?array {
        if (is_string($events)) {
            $events = [$events];
        }
        if (!is_array($events) || $events === []) {
            return null;
        }
        foreach ($events as $event) {
            if (!is_string($event) || !isset(self::EVENTS[$event])) {
                return null;
            }
        }
        return array_values(array_unique($events));
    }

    /**
     * Delete webhook
     */
    public function delete_webhook(int $webhook_id): bool {
        global $wpdb;

        // Delete logs first
        $wpdb->delete($this->log_table, ['webhook_id' => $webhook_id]);

        return (bool) $wpdb->delete($this->table, ['id' => $webhook_id]);
    }

    /**
     * Get all webhooks
     */
    public function get_webhooks(bool $active_only = false): array {
        global $wpdb;

        $sql = "SELECT * FROM {$this->table}";

        if ($active_only) {
            $sql .= " WHERE is_active = 1";
        }

        $sql .= " ORDER BY name";

        $webhooks = $wpdb->get_results($sql, ARRAY_A);

        foreach ($webhooks as &$webhook) {
            $webhook['events'] = json_decode($webhook['events'], true);
        }

        return $webhooks;
    }

    /**
     * Get webhook by ID
     */
    public function get_webhook(int $id): ?array {
        global $wpdb;

        $webhook = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->table} WHERE id = %d",
            $id
        ), ARRAY_A);

        if ($webhook) {
            $webhook['events'] = json_decode($webhook['events'], true);
        }

        return $webhook;
    }

    /**
     * Trigger webhook event
     *
     * @param string $event Event name
     * @param array $payload Event data
     */
    public function trigger(string $event, array $payload): void {
        // Get all active webhooks subscribed to this event
        $webhooks = $this->get_webhooks_for_event($event);

        foreach ($webhooks as $webhook) {
            $this->queue_delivery($webhook, $event, $payload);
        }
    }

    /**
     * Get webhooks for event
     */
    private function get_webhooks_for_event(string $event): array {
        global $wpdb;

        $webhooks = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table} WHERE is_active = 1 AND events LIKE %s",
            '%"' . $event . '"%'
        ), ARRAY_A);

        foreach ($webhooks as &$webhook) {
            $webhook['events'] = json_decode($webhook['events'], true);
        }

        return $webhooks;
    }

    /**
     * Queue webhook delivery
     */
    private function queue_delivery(array $webhook, string $event, array $payload): int {
        global $wpdb;

        $full_payload = [
            'event' => $event,
            'timestamp' => current_time('c'),
            'data' => $payload,
        ];

        $wpdb->insert($this->log_table, [
            'webhook_id' => $webhook['id'],
            'event' => $event,
            'payload' => json_encode($full_payload),
            'status' => 'pending',
            'attempts' => 0,
        ]);

        $log_id = $wpdb->insert_id;

        // Schedule immediate delivery
        wp_schedule_single_event(time(), 'pausatf_deliver_webhook', [$log_id]);

        return $log_id;
    }

    /**
     * Deliver webhook
     */
    public function deliver(int $log_id): bool {
        global $wpdb;

        $log = $wpdb->get_row($wpdb->prepare(
            "SELECT l.*, w.url, w.secret, w.is_active FROM {$this->log_table} l
             INNER JOIN {$this->table} w ON l.webhook_id = w.id
             WHERE l.id = %d",
            $log_id
        ), ARRAY_A);

        if (!$log) {
            return false;
        }

        // Deliveries queued or waiting to retry must stop when a webhook is paused.
        // Uninstall blanks secrets, so a row without one must not send an unsigned payload.
        if (empty($log['is_active']) || $log['secret'] === '') {
            $wpdb->update($this->log_table, [
                'status' => 'failed',
                'response_body' => 'Webhook is paused.',
            ], ['id' => $log_id]);
            return false;
        }

        // Update attempts
        $wpdb->update($this->log_table, ['attempts' => $log['attempts'] + 1], ['id' => $log_id]);

        // Prepare request
        $payload = $log['payload'];
        $signature = hash_hmac('sha256', $payload, $log['secret']);

        $start_time = microtime(true);

        // Destinations are configurable, so validate the request and every redirect.
        $response = wp_safe_remote_post($log['url'], [
            'timeout' => 30,
            'headers' => [
                'Content-Type' => 'application/json',
                'X-PAUSATF-Event' => $log['event'],
                'X-PAUSATF-Signature' => 'sha256=' . $signature,
                'X-PAUSATF-Delivery' => $log_id,
            ],
            'body' => $payload,
        ]);

        $duration = (int) ((microtime(true) - $start_time) * 1000);

        // Process response
        if (is_wp_error($response)) {
            $wpdb->update($this->log_table, [
                'status' => 'failed',
                'response_body' => $response->get_error_message(),
                'duration_ms' => $duration,
            ], ['id' => $log_id]);

            // Retry logic
            $this->maybe_retry($log_id, $log['attempts'] + 1);

            return false;
        }

        $response_code = wp_remote_retrieve_response_code($response);
        $response_body = wp_remote_retrieve_body($response);

        $success = $response_code >= 200 && $response_code < 300;

        $wpdb->update($this->log_table, [
            'status' => $success ? 'success' : 'failed',
            'response_code' => $response_code,
            'response_body' => substr($response_body, 0, 1000),
            'duration_ms' => $duration,
            'delivered_at' => $success ? current_time('mysql') : null,
        ], ['id' => $log_id]);

        if (!$success) {
            $this->maybe_retry($log_id, $log['attempts'] + 1);
        }

        return $success;
    }

    /**
     * Maybe schedule retry
     */
    private function maybe_retry(int $log_id, int $attempts): void {
        $max_attempts = 5;
        $retry_delays = [60, 300, 1800, 7200, 21600]; // 1m, 5m, 30m, 2h, 6h

        if ($attempts >= $max_attempts) {
            return;
        }

        $delay = $retry_delays[$attempts - 1] ?? 21600;
        wp_schedule_single_event(time() + $delay, 'pausatf_deliver_webhook', [$log_id]);
    }

    /**
     * Event handlers
     */
    public function on_results_imported(int $event_id, int $count): void {
        $event = get_post($event_id);

        $this->trigger('result.created', [
            'event_id' => $event_id,
            'event_name' => $event ? $event->post_title : '',
            'results_count' => $count,
            'event_date' => EventDate::get((int) $event_id),
        ]);
    }

    public function on_event_saved(int $post_id, \WP_Post $post, bool $update, ?\WP_Post $before): void {
        if ($post->post_type !== 'pausatf_event' || $post->post_status !== 'publish') {
            return;
        }

        $event = $before?->post_status === 'publish' ? 'event.updated' : 'event.created';

        $this->trigger($event, [
            'event_id' => $post_id,
            'event_name' => $post->post_title,
            'event_date' => EventDate::get((int) $post_id),
            'event_location' => get_post_meta($post_id, '_pausatf_event_location', true),
        ]);
    }

    public function on_new_record(int $record_id, array $record): void {
        $this->trigger('record.created', [
            'record_id' => $record_id,
            'event' => $record['event'],
            'division' => $record['division_code'],
            'performance' => $record['performance_display'],
            'athlete_name' => $record['athlete_name'],
            'record_date' => $record['record_date'],
        ]);
    }

    public function on_record_approved(int $record_id, array $record, int $pending_id): void {
        $this->trigger('record.approved', [
            'record_id' => $record_id,
            'pending_id' => $pending_id,
            'event' => $record['event'],
            'division' => $record['division_code'],
            'performance' => $record['performance_display'],
            'athlete_name' => $record['athlete_name'],
            'record_date' => $record['record_date'],
            'verified_by' => (int) $record['verified_by'],
        ]);
    }

    public function on_athlete_claimed(int $athlete_id, int $user_id): void {
        $athlete = get_post($athlete_id);

        $this->trigger('athlete.claimed', [
            'athlete_id' => $athlete_id,
            'athlete_name' => $athlete ? $athlete->post_title : '',
            'user_id' => $user_id,
        ]);
    }

    public function on_rankings_updated(string $event, int $count): void {
        $this->trigger('ranking.updated', [
            'event' => $event,
            'athletes_ranked' => $count,
        ]);
    }

    private static function admin_redirect(string $notice): never {
        wp_safe_redirect(add_query_arg(
            ['page' => 'pausatf-webhooks', 'notice' => $notice],
            admin_url('admin.php')
        ));
        exit;
    }

    private static function authorize_admin_action(string $nonce, string $nonce_field = '_wpnonce'): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You cannot manage webhooks.', 'pausatf-results'), '', ['response' => 403]);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('Submit the webhook form to make this change.', 'pausatf-results'), '', ['response' => 405]);
        }
        check_admin_referer($nonce, $nonce_field);
    }

    /** Save a new webhook or its editable settings. */
    public function save_admin_webhook(): void {
        self::authorize_admin_action('pausatf_save_webhook', 'pausatf_save_webhook_nonce');

        $id = filter_var($_POST['webhook_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $name = is_string($_POST['name'] ?? null) ? trim(sanitize_text_field(wp_unslash($_POST['name']))) : '';
        $url = is_string($_POST['url'] ?? null) ? trim(wp_unslash($_POST['url'])) : '';
        $secret = is_string($_POST['secret'] ?? null) ? trim(wp_unslash($_POST['secret'])) : '';
        $events = $_POST['events'] ?? null;
        $active = $_POST['is_active'] ?? null;
        $name_length = preg_match_all('/./us', $name);

        if ($id === false || $name === '' || $name_length === false || $name_length > 255 || ($id === 0 && $secret === '')
            || strlen($secret) > 255
            || !is_array($events) || !self::validated_events($events) || !in_array($active, ['0', '1'], true)
            || !wp_http_validate_url($url)) {
            self::admin_redirect('invalid');
        }

        $data = [
            'name' => $name,
            'url' => $url,
            'events' => $events,
            'is_active' => $active,
        ];
        if ($id > 0) {
            $existing = $this->get_webhook($id);
            if (!$existing) {
                self::admin_redirect('missing');
            }
            if ($secret !== '') {
                $data['secret'] = $secret;
            }
            $changed = $this->update_webhook($id, $data);
            $saved = $this->get_webhook($id);
            if (!$saved || ($changed === false && (
                $saved['name'] !== $name || $saved['url'] !== esc_url_raw($url, ['http', 'https'])
                || $saved['events'] !== self::validated_events($events)
                || (string) $saved['is_active'] !== $active
                || (isset($data['secret']) && $saved['secret'] !== $secret)
            ))) {
                self::admin_redirect('failed');
            }
            self::admin_redirect('updated');
        }

        if (!$this->register_webhook($data + ['secret' => $secret])) {
            self::admin_redirect('failed');
        }
        self::admin_redirect('created');
    }

    /** Pause or resume deliveries without deleting their configuration or history. */
    public function toggle_admin_webhook(): void {
        $id = filter_var($_POST['webhook_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            self::authorize_admin_action('pausatf_toggle_webhook_0', 'pausatf_toggle_webhook_nonce_0');
            self::admin_redirect('missing');
        }
        self::authorize_admin_action('pausatf_toggle_webhook_' . $id, 'pausatf_toggle_webhook_nonce_' . $id);

        $webhook = $this->get_webhook($id);
        if (!$webhook) {
            self::admin_redirect('missing');
        }
        $active = empty($webhook['is_active']) ? 1 : 0;
        $updated = $this->update_webhook($id, ['is_active' => $active]);
        $saved = $this->get_webhook($id);
        if (!$saved || (string) $saved['is_active'] !== (string) $active) {
            self::admin_redirect('failed');
        }
        self::admin_redirect($updated ? ($active ? 'activated' : 'paused') : 'failed');
    }

    /**
     * Add admin menu
     */
    public function add_admin_menu(): void {
        add_submenu_page(
            'pausatf-results',
            'Webhooks',
            'Webhooks',
            'manage_options',
            'pausatf-webhooks',
            [$this, 'render_admin_page']
        );
    }

    /**
     * Render admin page
     */
    public function render_admin_page(): void {
        $webhooks = $this->get_webhooks();
        $editing_id = filter_var($_GET['edit'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $editing = is_int($editing_id) && $editing_id > 0 ? $this->get_webhook($editing_id) : null;
        $values = $editing ?? ['id' => 0, 'name' => '', 'url' => '', 'events' => [], 'is_active' => 1];
        $notice = is_string($_GET['notice'] ?? null) ? sanitize_key(wp_unslash($_GET['notice'])) : '';
        $notices = [
            'created' => ['status', __('Webhook added.', 'pausatf-results')],
            'updated' => ['status', __('Webhook settings saved.', 'pausatf-results')],
            'activated' => ['status', __('Webhook activated. New deliveries will be sent.', 'pausatf-results')],
            'paused' => ['status', __('Webhook paused. Its delivery history is retained.', 'pausatf-results')],
            'invalid' => ['alert', __('Check the name, HTTP or HTTPS URL, signing secret and selected events.', 'pausatf-results')],
            'missing' => ['alert', __('Webhook not found. Reload the page and try again.', 'pausatf-results')],
            'failed' => ['alert', __('The webhook change could not be confirmed. Check its current settings before retrying.', 'pausatf-results')],
        ];

        JetpackShell::open_page(
            'pausatf-webhooks',
            __('Webhooks', 'pausatf-results'),
            __('Signed HTTP event notifications and delivery management', 'pausatf-results'),
            'pausatf-webhooks'
        );
        ?>
            <?php if (isset($notices[$notice])) : ?>
                <div class="notice notice-<?php echo $notices[$notice][0] === 'status' ? 'success' : 'error'; ?>">
                    <p role="<?php echo esc_attr($notices[$notice][0]); ?>"><?php echo esc_html($notices[$notice][1]); ?></p>
                </div>
            <?php endif; ?>

            <div class="pausatf-section">
            <h2><?php esc_html_e('Registered Webhooks', 'pausatf-results'); ?></h2>

            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th scope="col"><?php esc_html_e('Name', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('URL', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Events', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Status', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Actions', 'pausatf-results'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($webhooks as $webhook): ?>
                        <tr data-webhook-id="<?php echo esc_attr((string) $webhook['id']); ?>">
                            <td><?php echo esc_html($webhook['name']); ?></td>
                            <td><code><?php echo esc_html($webhook['url']); ?></code></td>
                            <td><?php echo esc_html(implode(', ', $webhook['events'])); ?></td>
                            <td>
                                <?php if ($webhook['is_active']): ?>
                                    <span class="status-active"><?php esc_html_e('Active', 'pausatf-results'); ?></span>
                                <?php else: ?>
                                    <span class="status-inactive"><?php esc_html_e('Paused', 'pausatf-results'); ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <a class="edit-webhook" href="<?php echo esc_url(add_query_arg(
                                    ['page' => 'pausatf-webhooks', 'edit' => (int) $webhook['id']], admin_url('admin.php')
                                )); ?>"><?php esc_html_e('Edit', 'pausatf-results'); ?></a>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                    <input type="hidden" name="action" value="pausatf_toggle_webhook">
                                    <input type="hidden" name="webhook_id" value="<?php echo esc_attr((string) $webhook['id']); ?>">
                                    <?php wp_nonce_field(
                                        'pausatf_toggle_webhook_' . (int) $webhook['id'],
                                        'pausatf_toggle_webhook_nonce_' . (int) $webhook['id']
                                    ); ?>
                                    <button class="button-link" type="submit">
                                        <?php echo $webhook['is_active']
                                            ? esc_html__('Pause', 'pausatf-results')
                                            : esc_html__('Activate', 'pausatf-results'); ?>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (empty($webhooks)): ?>
                        <tr>
                            <td colspan="5"><?php esc_html_e('No webhooks registered.', 'pausatf-results'); ?></td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
            </div>

            <div class="pausatf-section">
            <h2><?php echo $editing ? esc_html__('Edit Webhook', 'pausatf-results') : esc_html__('Add New Webhook', 'pausatf-results'); ?></h2>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="pausatf_save_webhook">
                <input type="hidden" name="webhook_id" value="<?php echo esc_attr((string) $values['id']); ?>">
                <?php wp_nonce_field('pausatf_save_webhook', 'pausatf_save_webhook_nonce'); ?>

                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="webhook-name"><?php esc_html_e('Name', 'pausatf-results'); ?></label></th>
                        <td><input type="text" id="webhook-name" name="name" class="regular-text" maxlength="255" required
                            value="<?php echo esc_attr($values['name']); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="webhook-url"><?php esc_html_e('URL', 'pausatf-results'); ?></label></th>
                        <td><input type="url" id="webhook-url" name="url" class="regular-text" maxlength="500" required
                            value="<?php echo esc_attr($values['url']); ?>">
                            <p class="description"><?php esc_html_e('Use an HTTP or HTTPS endpoint. WordPress checks the destination again before each delivery.', 'pausatf-results'); ?></p></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Signing secret', 'pausatf-results'); ?></th>
                        <td>
                            <label for="webhook-secret" class="screen-reader-text"><?php esc_html_e('Signing secret', 'pausatf-results'); ?></label>
                            <input type="text" id="webhook-secret" name="secret" class="regular-text" maxlength="255"
                                autocomplete="new-password" value="<?php echo esc_attr($editing ? '' : wp_generate_password(32, false)); ?>"
                                <?php echo $editing ? '' : 'required'; ?>>
                            <p class="description"><?php echo $editing
                                ? esc_html__('Leave blank to keep the current secret. Enter a new value to rotate it.', 'pausatf-results')
                                : esc_html__('Copy this secret to the receiving service. It signs each webhook payload.', 'pausatf-results'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Events', 'pausatf-results'); ?></th>
                        <td>
                            <fieldset>
                                <legend class="screen-reader-text"><?php esc_html_e('Select webhook events', 'pausatf-results'); ?></legend>
                            <?php foreach (self::EVENTS as $index => $description): ?>
                                <?php $event = $index; $checkbox_id = 'pausatf-webhook-event-' . sanitize_html_class($event); ?>
                                <label>
                                    <input type="checkbox" id="<?php echo esc_attr($checkbox_id); ?>" name="events[]"
                                        value="<?php echo esc_attr($event); ?>" <?php checked(in_array($event, $values['events'], true)); ?>>
                                    <code><?php echo esc_html($event); ?></code> - <?php echo esc_html($description); ?>
                                </label><br>
                            <?php endforeach; ?>
                            </fieldset>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Delivery', 'pausatf-results'); ?></th>
                        <td>
                            <input type="hidden" name="is_active" value="0">
                            <label><input type="checkbox" name="is_active" value="1" <?php checked((string) $values['is_active'] === '1'); ?>>
                                <?php esc_html_e('Send new matching events to this endpoint', 'pausatf-results'); ?></label>
                        </td>
                    </tr>
                </table>

                <p class="submit">
                    <button type="submit" class="button button-primary"><?php echo $editing
                        ? esc_html__('Save Webhook', 'pausatf-results')
                        : esc_html__('Add Webhook', 'pausatf-results'); ?></button>
                    <?php if ($editing) : ?>
                        <a class="button" href="<?php echo esc_url(add_query_arg('page', 'pausatf-webhooks', admin_url('admin.php'))); ?>">
                            <?php esc_html_e('Cancel', 'pausatf-results'); ?>
                        </a>
                    <?php endif; ?>
                </p>
            </form>
            </div>

            <div class="pausatf-section">
            <h2><?php esc_html_e('Available Events', 'pausatf-results'); ?></h2>

            <table class="wp-list-table widefat fixed">
                <thead>
                    <tr>
                        <th scope="col"><?php esc_html_e('Event', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Description', 'pausatf-results'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (self::EVENTS as $event => $description): ?>
                        <tr>
                            <td><code><?php echo esc_html($event); ?></code></td>
                            <td><?php echo esc_html($description); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php
        JetpackShell::close_page();
    }

    /**
     * Get delivery logs
     */
    public function get_logs(int $webhook_id = 0, int $limit = 50): array {
        global $wpdb;

        $sql = "SELECT * FROM {$this->log_table}";

        if ($webhook_id) {
            $sql .= $wpdb->prepare(" WHERE webhook_id = %d", $webhook_id);
        }

        $sql .= " ORDER BY created_at DESC LIMIT " . (int) $limit;

        return $wpdb->get_results($sql, ARRAY_A);
    }
}

// Reuse the listener so each delivery does not register another set of hooks.
add_action('pausatf_deliver_webhook', [new Webhooks(), 'deliver']);
