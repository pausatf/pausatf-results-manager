<?php
/**
 * Every selectable webhook event has a trigger. record.approved fires from
 * RecordsDatabase::approve_record(); result.updated is not offered because RM never edits a stored result.
 */

namespace {
    if (!class_exists('WP_Post')) {
        class WP_Post {
            public string $post_type = '';
            public string $post_status = '';
            public string $post_title = '';
            public function __construct(object $data) {
                foreach (get_object_vars($data) as $key => $value) {
                    $this->$key = $value;
                }
            }
        }
    }
    if (!function_exists('do_action')) {
        function do_action($hook, ...$args) {
            $GLOBALS['pausatf_test_actions'][] = [$hook, ...$args];
        }
    }
    if (!function_exists('current_time')) {
        function current_time($type) {
            return '2026-01-01 00:00:00';
        }
    }
    if (!function_exists('wp_schedule_single_event')) {
        function wp_schedule_single_event($timestamp, $hook, $args = []) {
            $GLOBALS['pausatf_test_scheduled'][] = [$hook, $args];
            return true;
        }
    }
    if (!function_exists('wp_safe_remote_post')) {
        function wp_safe_remote_post($url, $args = []) {
            $GLOBALS['pausatf_test_safe_posts'][] = [$url, $args];
            return ['response' => ['code' => 202], 'body' => 'accepted'];
        }
    }
}

namespace PAUSATF\Results\Tests {
    use PAUSATF\Results\RecordsDatabase;
    use PAUSATF\Results\Webhooks;
    use PHPUnit\Framework\TestCase;

    final class WebhookEventsFakeWpdb {
        public string $prefix = 'wp_';
        public int $insert_id = 0;
        /** @var list<array{string, array<string, mixed>}> */
        public array $inserts = [];
        /** @var array<string, mixed>|null */
        public ?array $delivery_log = null;
        /** @var array<string, mixed>|null */
        public ?array $pending = null;
        public string $subscribed = '["record.approved"]';
        public function prepare(string $sql, ...$args): string {
            return $sql;
        }
        public function get_row(string $sql, $output = null) {
            if (str_contains($sql, 'pausatf_webhook_logs')) {
                return $this->delivery_log;
            }
            return str_contains($sql, 'pausatf_pending_records') ? $this->pending : null;
        }
        /** The one webhook subscribed to the queried event. */
        public function get_results(string $sql, $output = null) {
            return str_contains($sql, 'is_active = 1')
                ? [['id' => 7, 'url' => 'https://example.test/hook', 'secret' => 's', 'events' => $this->subscribed]]
                : [];
        }
        public function query(string $sql) {
            return 0;
        }
        public function insert(string $table, array $data) {
            $this->inserts[] = [$table, $data];
            $this->insert_id = 40 + count($this->inserts);
            return 1;
        }
        public function update(string $table, array $data, array $where) {
            return 1;
        }
        public function delete(string $table, array $where) {
            return 1;
        }
    }

    final class WebhookEventsTest extends TestCase {
        private mixed $previous_wpdb = null;
        private WebhookEventsFakeWpdb $db;

        protected function setUp(): void {
            $this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
            $this->db = new WebhookEventsFakeWpdb();
            $GLOBALS['wpdb'] = $this->db;
            $GLOBALS['pausatf_test_actions'] = [];
            $GLOBALS['pausatf_test_hooks'] = [];
            $GLOBALS['pausatf_test_safe_posts'] = [];
            if (!defined('ARRAY_A')) {
                define('ARRAY_A', 'ARRAY_A');
            }
            foreach (['includes/rules/class-usatf-rules-engine.php', 'includes/rules/class-usatf-age-divisions.php',
                'includes/class-records-database.php', 'includes/class-webhooks.php'] as $file) {
                require_once dirname(__DIR__) . '/' . $file;
            }
        }

        protected function tearDown(): void {
            $GLOBALS['wpdb'] = $this->previous_wpdb;
            unset($GLOBALS['pausatf_test_actions'], $GLOBALS['pausatf_test_scheduled'], $GLOBALS['pausatf_test_safe_posts']);
        }

        public function test_result_updated_is_not_offered(): void {
            self::assertArrayNotHasKey('result.updated', Webhooks::EVENTS);
            self::assertArrayHasKey('record.approved', Webhooks::EVENTS);
        }

        public function test_register_rejects_unsupported_event_names(): void {
            $result = (new Webhooks())->register_webhook([
                'url' => 'https://example.test/hook',
                'events' => ['result.created', 'unknown.event'],
            ]);

            self::assertFalse($result);
            self::assertSame([], $this->db->inserts);
        }

        public function test_approving_a_pending_record_fires_the_webhook_source_action(): void {
            $this->db->pending = [
                'id' => 5, 'record_type' => 'association', 'event' => '10K', 'venue_type' => 'road',
                'gender' => 'F', 'division_code' => 'W40', 'performance' => 2100.0,
                'performance_display' => '35:00', 'athlete_name' => 'Jane Runner', 'athlete_id' => null,
                'athlete_age' => 41, 'club' => null, 'location' => null, 'competition' => 'Test 10K',
                'record_date' => '2026-05-01', 'wind_reading' => null, 'source_result_id' => null,
            ];

            self::assertTrue((new RecordsDatabase())->approve_record(5, 9, 'ok'));

            $fired = array_values(array_filter(
                $GLOBALS['pausatf_test_actions'],
                static fn(array $a): bool => $a[0] === 'pausatf_record_approved'
            ));
            self::assertCount(1, $fired);
            [, $record_id, $record, $pending_id] = $fired[0];
            self::assertSame(41, $record_id);
            self::assertSame(5, $pending_id);
            self::assertSame('Jane Runner', $record['athlete_name']);
            self::assertSame(9, $record['verified_by']);
        }

        public function test_the_handler_queues_a_record_approved_delivery(): void {
            $webhooks = new Webhooks();
            self::assertContains(
                [$webhooks, 'on_record_approved'],
                array_column($GLOBALS['pausatf_test_hooks']['pausatf_record_approved'], 0)
            );

            $webhooks->on_record_approved(41, [
                'event' => '10K', 'division_code' => 'W40', 'performance_display' => '35:00',
                'athlete_name' => 'Jane Runner', 'record_date' => '2026-05-01', 'verified_by' => 9,
            ], 5);

            [$table, $row] = end($this->db->inserts);
            self::assertSame('wp_pausatf_webhook_logs', $table);
            self::assertSame('record.approved', $row['event']);
            $payload = json_decode($row['payload'], true);
            self::assertSame('record.approved', $payload['event']);
            self::assertSame(
                ['record_id' => 41, 'pending_id' => 5, 'event' => '10K', 'division' => 'W40', 'performance' => '35:00',
                    'athlete_name' => 'Jane Runner', 'record_date' => '2026-05-01', 'verified_by' => 9],
                $payload['data']
            );
        }

        public function test_publishing_a_draft_is_a_created_event_and_later_saves_are_updates(): void {
            require_once __DIR__ . '/../includes/class-event-date.php';
            $this->db->subscribed = '["event.created","event.updated"]';
            $post = static fn(string $status): \WP_Post => new \WP_Post((object) [
                'post_type' => 'pausatf_event', 'post_status' => $status, 'post_title' => 'Open 5K',
            ]);
            $webhooks = new Webhooks();

            $webhooks->on_event_saved(5, $post('draft'), false, null);
            self::assertSame([], $this->db->inserts);
            $webhooks->on_event_saved(5, $post('publish'), true, $post('draft'));
            $webhooks->on_event_saved(5, $post('publish'), true, $post('publish'));

            self::assertSame(['event.created', 'event.updated'], array_column(array_column($this->db->inserts, 1), 'event'));
        }

        public function test_a_paused_webhook_receives_no_queued_delivery(): void {
            $this->db->delivery_log = [
                'id' => 19, 'url' => 'https://example.test/hook', 'secret' => 'secret', 'is_active' => 0,
                'event' => 'result.created', 'payload' => '{}', 'attempts' => 1,
            ];

            self::assertFalse((new Webhooks())->deliver(19));
            self::assertSame([], $GLOBALS['pausatf_test_safe_posts'] ?? []);
        }

        public function test_delivery_uses_wordpress_safe_http_for_configured_urls(): void {
            $this->db->delivery_log = [
                'id' => 19, 'url' => 'https://example.test/hook', 'secret' => 'secret', 'is_active' => 1,
                'event' => 'result.created', 'payload' => '{"event":"result.created"}', 'attempts' => 0,
            ];

            self::assertTrue((new Webhooks())->deliver(19));
            self::assertSame('https://example.test/hook', $GLOBALS['pausatf_test_safe_posts'][0][0]);
            self::assertSame('application/json', $GLOBALS['pausatf_test_safe_posts'][0][1]['headers']['Content-Type']);
            self::assertSame('{"event":"result.created"}', $GLOBALS['pausatf_test_safe_posts'][0][1]['body']);
        }
    }
}
