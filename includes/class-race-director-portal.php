<?php
/**
 * Race Director Portal
 *
 * Self-service upload and management for race directors
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

use PAUSATF\Results\Integrations\HyTekImporter;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-jetpack-shell.php';

/**
 * Race Director Portal functionality
 */
class RaceDirectorPortal {
    /**
     * Race director role capability
     */
    private const CAPABILITY = 'pausatf_race_director';

    private const TYPES = [
        'road' => 'Road Race',
        'track' => 'Track & Field',
        'xc' => 'Cross Country',
        'trail' => 'Mountain/Ultra/Trail',
        'racewalk' => 'Race Walk',
    ];

    private bool $form = false;
    private bool $assets_loaded = false;

    public function register_hooks(): void {
        // The plugin loads this component during init at priority 10.
        add_action('init', [$this, 'register_capabilities'], 20);
        add_shortcode('pausatf_rd_portal', [$this, 'render_portal']);
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('wp_enqueue_scripts', function (): void {
            $post = get_post(null);
            if (is_object($post) && has_shortcode($post->post_content, 'pausatf_rd_portal') && $this->is_race_director()) {
                $this->enqueue_assets();
            }
        });

        foreach ([
            'pausatf_rd_upload' => [$this, 'ajax_upload_results'],
            'pausatf_rd_create_event' => [$this, 'ajax_create_event'],
            'pausatf_rd_update_event' => [$this, 'ajax_update_event'],
        ] as $action => $handler) {
            add_action("wp_ajax_$action", $handler);
            add_action("admin_post_$action", function () use ($handler): void {
                $this->form = true;
                $handler();
            });
        }
    }

    public function enqueue_assets(): void {
        if ($this->assets_loaded) {
            return;
        }
        $this->assets_loaded = true;
        wp_enqueue_style('pausatf-rd-portal', PAUSATF_RESULTS_URL . 'assets/css/rd-portal.css', [], PAUSATF_RESULTS_VERSION);
        wp_enqueue_script('pausatf-rd-portal', PAUSATF_RESULTS_URL . 'assets/js/rd-portal.js', [], PAUSATF_RESULTS_VERSION, true);
        wp_localize_script('pausatf-rd-portal', 'pausatfRD', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('pausatf_rd_nonce'),
        ]);
    }

    /**
     * Register race director capabilities
     */
    public function register_capabilities(): void {
        // Add capability to administrators
        $admin = get_role('administrator');
        if ($admin && !$admin->has_cap(self::CAPABILITY)) {
            $admin->add_cap(self::CAPABILITY);
        }

        // Create race director role if not exists
        if (!get_role('race_director')) {
            add_role('race_director', __('Race Director', 'pausatf-results'), [
                'read' => true,
                'upload_files' => true,
                self::CAPABILITY => true,
            ]);
        }
    }

    /**
     * Check if user is a race director
     */
    public function is_race_director(int $user_id = 0): bool {
        if (!$user_id) {
            $user_id = get_current_user_id();
        }

        return user_can($user_id, self::CAPABILITY);
    }

    public function add_admin_menu(): void {
        if (!current_user_can(self::CAPABILITY)) {
            return;
        }
        $title = __('Race Director Portal', 'pausatf-results');
        $menu = __('RD Portal', 'pausatf-results');
        $args = [$title, $menu, self::CAPABILITY, 'pausatf-rd-portal', [$this, 'render_admin_portal']];
        $page = current_user_can('manage_options') ? add_submenu_page('pausatf-results', ...$args) : add_menu_page(...$args);
        if ($page) {
            add_action("load-$page", function (): void {
                add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
            });
        }
    }

    public function render_admin_portal(): void {
        JetpackShell::open_page(
            'pausatf-rd-portal',
            __('Race Director Portal', 'pausatf-results'),
            __('Self-service event submissions and competition result uploads', 'pausatf-results')
        );
        echo '<div class="pausatf-section">';
        echo $this->render_portal();
        echo '</div>';
        JetpackShell::close_page();
    }

    /** @param array<string,mixed>|string $atts */
    public function render_portal(array|string $atts = []): string {
        if (!is_user_logged_in()) {
            return '<p class="pausatf-login-required"><a href="' . esc_url(wp_login_url(get_permalink() ?: '')) . '">'
                . esc_html__('Log in to the Race Director Portal', 'pausatf-results') . '</a></p>';
        }
        if (!$this->is_race_director()) {
            return '<p class="pausatf-access-denied"><a href="' . esc_url(home_url('/contact')) . '">'
                . esc_html__('Contact us to request race director access', 'pausatf-results') . '</a></p>';
        }
        $this->enqueue_assets();
        $user = get_current_user_id();
        $events = $this->get_director_events($user);
        $pending = $this->get_pending_uploads($user);
        $total = array_sum(array_column($events, 'result_count'));
        $can_upload = current_user_can('upload_files');
        $uid = wp_unique_id('pausatf-rd-');
        $statuses = [
            'publish' => __('Published', 'pausatf-results'),
            'draft' => __('Draft', 'pausatf-results'),
            'pending' => __('Pending review', 'pausatf-results'),
        ];
        $years = [];
        foreach ($events as $event) {
            if (preg_match('/^\d{4}-/', $event['event_date'])) {
                $years[] = substr($event['event_date'], 0, 4);
            }
        }
        $years = array_unique($years);
        rsort($years);
        $selected = self::positive_id($_GET['rd_upload'] ?? null);
        $editing = self::positive_id($_GET['rd_edit'] ?? null);
        $edit = $editing ? $this->owned_event($editing) : null;
        $base = remove_query_arg(['rd_upload', 'rd_edit', 'rd_saved', 'rd_receipt', 'rd_headings']);
        $notice = $this->notice();
        ob_start();
        require __DIR__ . '/../public/director-portal.php';
        return (string) ob_get_clean();
    }

    /** @return list<array{id:int,title:string,status:string,event_date:string,location:string,event_type:string,result_count:int}> */
    public function get_director_events(int $user_id): array {
        if ($user_id < 1) {
            return [];
        }
        /** @var \WP_Post[] $events */
        $events = get_posts(EventDate::order_query([
            'post_type' => 'pausatf_event',
            'posts_per_page' => -1,
            'author' => $user_id,
            'post_status' => ['publish', 'draft', 'pending'],
        ]));
        $counts = $this->get_result_counts($user_id);
        $rows = [];
        foreach ($events as $event) {
            if ((int) $event->post_author !== $user_id || $event->post_type !== 'pausatf_event'
                || !in_array($event->post_status, ['publish', 'draft', 'pending'], true)) {
                continue;
            }
            $types = get_the_terms($event->ID, 'pausatf_event_type');
            $rows[] = [
                'id' => $event->ID,
                'title' => $event->post_title,
                'status' => $event->post_status,
                'event_date' => EventDate::get($event->ID),
                'location' => (string) get_post_meta($event->ID, '_pausatf_event_location', true),
                'event_type' => is_array($types) ? ($types[0]->name ?? '') : '',
                'result_count' => (int) ($counts[$event->ID] ?? 0),
            ];
        }
        return $rows;
    }

    /** @return array<int,int|string> */
    private function get_result_counts(int $user_id): array {
        global $wpdb;
        return array_column($wpdb->get_results($wpdb->prepare(
            "SELECT r.event_id, COUNT(*) AS total FROM {$wpdb->prefix}pausatf_results r
             INNER JOIN {$wpdb->posts} p ON p.ID = r.event_id
             WHERE p.post_type = 'pausatf_event' AND p.post_author = %d
               AND p.post_status IN ('publish','draft','pending') GROUP BY r.event_id",
            $user_id
        )) ?: [], 'total', 'event_id');
    }

    /** @return array<int,object> */
    private function get_pending_uploads(int $user_id): array {
        global $wpdb;
        $table = $wpdb->prefix . 'pausatf_imports';
        // The older repair tool could create an imports table without event_id.
        $legacy = "(SELECT MIN(m.post_id) FROM {$wpdb->postmeta} m
                    WHERE m.meta_key = '_pausatf_import_id' AND m.meta_value = CAST(i.id AS CHAR)
                    HAVING COUNT(DISTINCT m.post_id) = 1)";
        $event = $wpdb->get_var("SHOW COLUMNS FROM {$table} LIKE 'event_id'")
            ? "COALESCE(NULLIF(i.event_id, 0), {$legacy})" : $legacy;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT p.post_title AS event_name, i.created_at
             FROM {$table} i INNER JOIN {$wpdb->posts} p ON p.ID = {$event}
             WHERE i.status = 'pending' AND p.post_type = 'pausatf_event' AND p.post_author = %d
               AND p.post_status IN ('publish','draft','pending')
             ORDER BY i.created_at DESC, i.id DESC",
            $user_id
        )) ?: [];
    }

    private static function positive_id(mixed $input): int {
        return is_string($input) && preg_match('/^[1-9][0-9]*$/D', $input)
            ? (int) filter_var($input, FILTER_VALIDATE_INT) : 0;
    }

    /** @return \WP_Post|null */
    private function owned_event(int $id, bool $published = false): ?object {
        $event = $id ? get_post($id) : null;
        if (!is_object($event) || $event->post_type !== 'pausatf_event' || (int) $event->post_author !== get_current_user_id()
            || !in_array($event->post_status, $published ? ['draft', 'pending', 'publish'] : ['draft', 'pending'], true)) {
            return null;
        }
        return $event;
    }

    private function authorize(string $action, string $field): void {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$this->is_race_director() || !is_string($_POST[$field] ?? null)) {
            $this->fail(__('Access denied.', 'pausatf-results'), 403);
        }
        if ($this->form) {
            check_admin_referer($action, $field);
        } else {
            check_ajax_referer($action, $field);
        }
    }

    private function fail(string $message, ?int $status = null): never {
        if ($this->form) {
            $return = wp_get_referer() ?: admin_url('admin.php?page=pausatf-rd-portal');
            $link = '<a href="' . esc_url($return) . '">' . esc_html__('Return to the portal', 'pausatf-results') . '</a>';
            wp_die(esc_html($message) . ' ' . $link, esc_html__('Race Director Portal', 'pausatf-results'),
                ['response' => $status ?? 400]);
        }
        wp_send_json_error($message, $status);
    }

    /** @param array{message:string,event_id:int,imported?:int,skipped_headings?:int,status?:string} $data */
    private function success(array $data): never {
        if (!$this->form) {
            wp_send_json_success($data);
        }
        $id = $data['event_id'];
        $target = wp_get_referer() ?: admin_url('admin.php?page=pausatf-rd-portal');
        $saved = isset($data['imported']) ? (string) $data['imported'] : 'event';
        $headings = $data['skipped_headings'] ?? 0;
        $target = add_query_arg([
            'rd_saved' => $saved, 'rd_upload' => $id,
            'rd_headings' => $headings ?: false,
            'rd_receipt' => wp_create_nonce(self::receipt_action($id, $saved, $headings)),
        ], remove_query_arg('rd_edit', $target));
        wp_safe_redirect($target, 303);
        exit;
    }

    private static function receipt_action(int $id, string $saved, int $headings): string {
        // Preserve existing receipts. Bind any heading count to this upload.
        return $headings ? "pausatf_rd_headings_{$id}_{$headings}_{$saved}" : "pausatf_rd_saved_{$id}_{$saved}";
    }

    private function notice(): string {
        $saved = $_GET['rd_saved'] ?? null;
        $token = $_GET['rd_receipt'] ?? null;
        $id = self::positive_id($_GET['rd_upload'] ?? null);
        $headings = self::positive_id($_GET['rd_headings'] ?? null);
        if (!$id || !is_string($saved) || !is_string($token)
            || !wp_verify_nonce($token, self::receipt_action($id, $saved, $headings))) {
            return '';
        }
        return $saved === 'event' ? __('Event saved.', 'pausatf-results') : self::imported_message((int) $saved, $headings);
    }

    private static function imported_message(int $count, int $headings): string {
        $message = sprintf(
            /* translators: %d is the number of imported results. */
            _n('Imported %d result.', 'Imported %d results.', $count, 'pausatf-results'), $count
        );
        if ($headings) {
            $message .= ' ' . sprintf(
                /* translators: %d is the number of repeated headings omitted from the results. */
                _n('Skipped %d repeated table heading. Check the finisher count.',
                    'Skipped %d repeated table headings. Check the finisher count.', $headings, 'pausatf-results'), $headings
            );
        }
        return $message;
    }

    public function ajax_upload_results(): void {
        $this->authorize('pausatf_rd_upload', 'rd_nonce');
        $event_id = self::positive_id($_POST['event_id'] ?? null);
        if (!current_user_can('upload_files') || !$this->owned_event($event_id, true)) {
            $this->fail(__('Select one of your events.', 'pausatf-results'), 403);
        }

        $file = $_FILES['results_file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK
            || !is_string($file['name'] ?? null) || !is_string($file['tmp_name'] ?? null)
            || !is_uploaded_file($file['tmp_name'])) {
            $this->fail(__('Upload a complete results file.', 'pausatf-results'));
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $format = match ($ext) {
            'csv' => 'csv',
            'htm', 'html' => 'html',
            'hy3', 'cl2', 'hyv', 'zip' => 'hytek',
            default => '',
        };
        if ($format === '' || !in_array($_POST['format'] ?? 'auto', ['auto', $format], true)) {
            $this->fail(__('Select the format that matches your results file.', 'pausatf-results'));
        }
        $size = filesize($file['tmp_name']);
        if (!$size || $size > 10 * 1024 * 1024) {
            $this->fail(__('The file is empty or larger than 10 MB.', 'pausatf-results'));
        }

        if ($format !== 'html') {
            if (!class_exists(\finfo::class)) {
                $this->fail(__('File content inspection is unavailable.', 'pausatf-results'));
            }
            $type = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            if (!$type || in_array($type, ['text/html', 'text/x-php', 'application/x-php', 'application/xhtml+xml',
                'image/svg+xml', 'text/javascript', 'application/javascript'], true)) {
                $this->fail(__('Check the type of the uploaded file.', 'pausatf-results'));
            }
        }

        if (isset($_POST['replace_existing']) && $_POST['replace_existing'] !== '1') {
            $this->fail(__('Check the replacement option.', 'pausatf-results'));
        }

        $options = [
            'event_id' => $event_id,
            'format' => $format,
            'extension' => $ext,
            'results_only' => true,
            'director_id' => get_current_user_id(),
            'replace' => ($_POST['replace_existing'] ?? null) === '1',
        ];

        if ($ext === 'csv') {
            if (!class_exists(CSVImporter::class, false)) {
                $this->fail(__('CSV import is disabled.', 'pausatf-results'));
            }
            // The importer consumes PHP's temporary file. Do not publish the spreadsheet.
            $result = (new CSVImporter())->import_from_upload($file, $options);
        } elseif ($format === 'hytek') {
            if (!class_exists(HyTekImporter::class, false)) {
                $this->fail(__('Hy-Tek import is disabled.', 'pausatf-results'));
            }
            $result = (new HyTekImporter())->import($file['tmp_name'], $options);
        } else {
            $html = file_get_contents($file['tmp_name']);
            if ($html === false || strlen($html) !== $size) {
                $this->fail(__('Could not read the uploaded results.', 'pausatf-results'));
            }
            $result = (new ResultsImporter())->import_from_html($html, $options);
        }

        if (!empty($result['success'])) {
            $imported = (int) ($result['imported'] ?? $result['records_imported'] ?? 0);
            $headings = (int) ($result['skipped_headings'] ?? 0);
            $this->success([
                'message' => self::imported_message($imported, $headings),
                'skipped_headings' => $headings,
                'imported' => $imported,
                'event_id' => $event_id,
            ]);
        } else {
            $this->fail($result['error'] ?? __('Import failed.', 'pausatf-results'));
        }
    }

    /** @param \WP_Post $event */
    private static function update_action(object $event): string {
        // A title or workflow change invalidates an already open form.
        $version = hash('sha256', serialize([$event->post_title, $event->post_status, $event->post_modified_gmt]));
        return "pausatf_rd_update_{$event->ID}_{$version}";
    }

    private function field(string $name, string $default = ''): string {
        $value = $_POST[$name] ?? $default;
        if (!is_string($value)) {
            $this->fail(__('Check the event fields.', 'pausatf-results'));
        }
        return trim(wp_unslash($value));
    }

    private function title(): string {
        $title = sanitize_text_field($this->field('event_name'));
        if ($title === '') {
            $this->fail(__('Enter an event name.', 'pausatf-results'));
        }
        return $title;
    }

    private function saved_as(int $id, string $title, string $status): bool {
        // WordPress may encode ampersands in titles saved by a contributor.
        $post = $this->owned_event($id);
        return $post && $post->post_status === $status
            && wp_specialchars_decode($post->post_title, ENT_QUOTES) === wp_specialchars_decode($title, ENT_QUOTES);
    }

    public function ajax_update_event(): void {
        $id = self::positive_id($_POST['event_id'] ?? null);
        $event = $this->owned_event($id);
        if (!$event || !$this->is_race_director()) {
            $this->fail(__('Choose one of your drafts or pending events.', 'pausatf-results'), 403);
        }
        $this->authorize(self::update_action($event), 'update_nonce');
        $title = $this->title();
        $status = $event->post_status;
        if ($status === 'draft' && $this->field('submit_review') === '1') {
            $status = 'pending';
        }
        // Keep the event owner's dates, URL, description, terms and metadata intact.
        $saved = wp_update_post(wp_slash(['ID' => $id, 'post_title' => $title, 'post_status' => $status]), true);
        if (is_wp_error($saved) || $saved !== $id || !$this->saved_as($id, $title, $status)) {
            $this->fail(__('The event could not be updated. Reload the portal and try again.', 'pausatf-results'));
        }
        $this->success(['message' => __('Event saved.', 'pausatf-results'), 'event_id' => $id, 'status' => $status]);
    }

    public function ajax_create_event(): void {
        $this->authorize('pausatf_rd_create', 'create_nonce');
        $name = $this->title();
        $date = $this->field('event_date');
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $this->fail(__('Enter a valid event date.', 'pausatf-results'));
        }
        $type = $this->field('event_type', 'road');
        $sanctioned = $this->field('usatf_sanctioned', '0');
        if (!isset(self::TYPES[$type]) || !in_array($sanctioned, ['0', '1'], true)) {
            $this->fail(__('Check the event type and sanction status.', 'pausatf-results'));
        }
        $url = $this->field('event_website');
        if ($url !== '' && (!preg_match('~^https?://~i', $url) || !filter_var($url, FILTER_VALIDATE_URL))) {
            $this->fail(__('Enter a full website address beginning with https:// or http://.', 'pausatf-results'));
        }

        $status = isset($_POST['save_draft']) ? 'draft' : 'pending';
        $id = wp_insert_post(wp_slash([
            'post_type' => 'pausatf_event',
            'post_author' => get_current_user_id(),
            'post_title' => $name,
            'post_content' => sanitize_textarea_field($this->field('event_description')),
            'post_status' => $status,
            'meta_input' => [
                EventDate::LEGACY_META => $date,
                '_pausatf_event_location' => sanitize_text_field($this->field('event_location')),
                '_pausatf_event_distance' => sanitize_text_field($this->field('event_distance')),
                '_pausatf_event_website' => esc_url_raw($url, ['http', 'https']),
                '_pausatf_usatf_sanctioned' => (int) $sanctioned,
            ],
        ]), true);
        if (is_wp_error($id) || !$id) {
            $this->fail(__('The event could not be created.', 'pausatf-results'));
        }

        if (!$this->saved_as($id, $name, $status)
            || is_wp_error(wp_set_object_terms($id, self::TYPES[$type], 'pausatf_event_type'))
            || is_wp_error(wp_set_object_terms($id, $parts[1], 'pausatf_season'))
            || EventDate::get($id) !== $date) {
            $this->fail(sprintf(
                /* translators: %d is the saved WordPress post ID. */
                __('Event %d was saved with incomplete details. Ask an administrator to check it before creating another event.', 'pausatf-results'), $id
            ));
        }
        $this->success(['message' => __('Event created successfully', 'pausatf-results'), 'event_id' => $id, 'status' => $status]);
    }
}

(new RaceDirectorPortal())->register_hooks();
