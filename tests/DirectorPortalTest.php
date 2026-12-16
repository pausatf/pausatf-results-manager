<?php
namespace PAUSATF\Results\Tests;

use PAUSATF\Results\DirectorReply;
use PAUSATF\Results\RaceDirectorPortal;
use PHPUnit\Framework\TestCase;
use function PAUSATF\Results\wp_create_nonce;

#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class DirectorPortalTest extends TestCase {
    private RaceDirectorPortal $portal;

    protected function setUp(): void {
        require_once __DIR__ . '/fixtures/director-wordpress.php';
        require_once __DIR__ . '/../includes/class-event-date.php';
        require_once __DIR__ . '/../includes/class-race-director-portal.php';
        $this->portal = new RaceDirectorPortal();
        $GLOBALS['access'] = ['upload_files' => true, 'pausatf_race_director' => true];
        $GLOBALS['logged_in'] = true;
        $GLOBALS['writes'] = $GLOBALS['event_queries'] = [];
        $_GET = $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
    }

    public function dashboard(): string {
        if (!class_exists(\Pdo\Sqlite::class)) {
            self::markTestSkipped('Requires pdo_sqlite');
        }
        require_once __DIR__ . '/fixtures/results-query-db.php';
        $db = new \Pdo\Sqlite('sqlite::memory:');
        $GLOBALS['wpdb'] = new PublicResultsWpdb($db);
        $db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_author INTEGER, post_type TEXT, post_status TEXT,
                post_title TEXT, post_modified_gmt TEXT);
            CREATE TABLE wp_pausatf_imports (id INTEGER, event_id INTEGER, created_at TEXT, status TEXT);
            CREATE TABLE wp_postmeta (post_id INTEGER, meta_key TEXT, meta_value TEXT);
            CREATE TABLE wp_pausatf_results (event_id INTEGER);
            INSERT INTO wp_posts VALUES (1,17,'pausatf_event','draft','Spring <Series>','a'),
                (2,17,'pausatf_event','publish','Autumn','b'), (3,18,'pausatf_event','draft','Other director','a'),
                (4,17,'page','publish','Other post','b'), (5,17,'pausatf_event','trash','Removed','c');
            INSERT INTO wp_pausatf_results VALUES (1),(1),(2),(3),(4),(5);
            INSERT INTO wp_pausatf_imports VALUES (9,1,'direct','pending'), (10,NULL,'legacy','pending'),
                (11,3,'wrong-owner','pending'), (12,4,'wrong-type','pending'), (13,5,'trashed','pending'),
                (14,1,'finished','completed'), (15,NULL,'ambiguous','pending');
            INSERT INTO wp_postmeta VALUES (1,'_pausatf_import_id','10'),(1,'_pausatf_import_id','11'),
                (1,'_pausatf_import_id','15'),(3,'_pausatf_import_id','15');");
        for ($id = 6; $id <= 18; $id++) {
            $db->exec("INSERT INTO wp_posts VALUES ($id,17,'pausatf_event','pending','Winter $id','2025-12-20')");
            $GLOBALS['meta'][$id]['_pausatf_event_date'] = '2025-12-20';
        }
        $GLOBALS['meta'][1] = ['_pausatf_event_start' => '1989-04-01 12:00:00', '_pausatf_result_count' => 56];
        foreach ($db->query('SELECT * FROM wp_posts')->fetchAll(\PDO::FETCH_OBJ) as $post) {
            $GLOBALS['events'][$post->ID] = $post;
        }
        $_GET = ['rd_edit' => '1', 'rd_upload' => '2'];
        return $this->portal->render_portal('');
    }

    public function test_receipt_binds_the_skipped_heading_count_to_the_upload(): void {
        $this->dashboard();
        $_GET = ['rd_upload' => '2', 'rd_saved' => '3', 'rd_headings' => '1',
            'rd_receipt' => wp_create_nonce('pausatf_rd_headings_2_1_3')];
        $html = $this->portal->render_portal();
        self::assertStringContainsString('role="status"', $html);
        self::assertStringContainsString('Imported 3 results. Skipped 1 repeated table heading.', $html);
        $_GET['rd_headings'] = '2';
        self::assertStringNotContainsString('Imported 3 results.', $this->portal->render_portal());
        unset($_GET['rd_headings']);
        self::assertStringNotContainsString('Imported 3 results.', $this->portal->render_portal());
        $_GET['rd_receipt'] = wp_create_nonce('pausatf_rd_saved_2_3');
        $legacy = $this->portal->render_portal();
        self::assertStringContainsString('Imported 3 results.', $legacy);
        self::assertStringNotContainsString('repeated table heading', $legacy);
    }

    public function test_owned_events_counts_and_pending_uploads_in_both_schemas(): void {
        $html = $this->dashboard();
        self::assertCount(1, $GLOBALS['event_queries']);
        self::assertSame(17, $GLOBALS['event_queries'][0]['author']);
        self::assertSame(3, $GLOBALS['wpdb']->queries);
        foreach (['Spring &lt;Series&gt;', '1989-04-01', 'value="1989"', '(direct)', '(legacy)', 'value="2" selected',
            '<dt>Results</dt><dd>3</dd>', 'multipart/form-data', 'name="update_nonce"', 'method="post"'] as $expected) {
            self::assertStringContainsString($expected, $html);
        }
        // Without JS, the link must move keyboard focus to the scroll region.
        self::assertSame(1, preg_match('/class="rd-table-link" href="#([^"]+)"/', $html, $target));
        self::assertStringContainsString('id="' . $target[1] . '" class="rd-scroll" tabindex="-1" role="region"', $html);
        foreach (['Other director', 'Other post', 'Removed', 'wrong-owner', 'wrong-type', 'trashed', 'ambiguous',
            'finished', '<td>56</td>', '.hy3', '.csv', 'Hy-Tek'] as $unexpected) {
            self::assertStringNotContainsString($unexpected, $html);
        }
        $GLOBALS['wpdb']->db->exec('ALTER TABLE wp_pausatf_imports DROP COLUMN event_id');
        $GLOBALS['access']['upload_files'] = false;
        $second = $this->portal->render_portal();
        self::assertStringContainsString('(legacy)', $second);
        self::assertStringNotContainsString('(direct)', $second);
        self::assertStringNotContainsString('results_file', $second);
        self::assertCount(1, $GLOBALS['scripts']);
        preg_match_all('/\bid="([^"]+)"/', str_replace('data-id=', 'data-key=', $html . $second), $ids);
        self::assertSame($ids[1], array_unique($ids[1]));
    }

    public function test_access_and_native_error_link(): void {
        $GLOBALS['logged_in'] = false;
        self::assertStringContainsString('Log in', $this->portal->render_portal());
        $GLOBALS['logged_in'] = true;
        $GLOBALS['access'] = [];
        self::assertStringContainsString('Contact us', $this->portal->render_portal());
        self::assertSame([], $GLOBALS['event_queries']);
        foreach (['upload', 'create_event', 'update_event'] as $action) {
            self::assertIsCallable($GLOBALS['pausatf_test_hooks']['wp_ajax_pausatf_rd_' . $action][0][0]);
            self::assertIsCallable($GLOBALS['pausatf_test_hooks']['admin_post_pausatf_rd_' . $action][0][0]);
        }
        $this->expectException(DirectorReply::class);
        $this->expectExceptionCode(403);
        $this->expectExceptionMessage('href="/portal"');
        $GLOBALS['pausatf_test_hooks']['admin_post_pausatf_rd_create_event'][0][0]();
    }

    private function submit(array $post, string $method = 'ajax_create_event'): array {
        $_POST = $post + ['create_nonce' => wp_create_nonce('pausatf_rd_create'),
            'event_name' => "Runner\\'s Day", 'event_date' => '2028-02-29'];
        try {
            $this->portal->$method();
            self::fail('Missing JSON reply.');
        } catch (DirectorReply $reply) {
            return [$reply->success, $reply->getCode()];
        }
    }

    public function test_create_validates_before_saving_and_preserves_ajax_contract(): void {
        foreach (['event_date' => '2027-02-29', 'event_name' => [], 'event_type' => 'unknown',
            'event_website' => 'ftp://example.org', 'usatf_sanctioned' => '9'] as $key => $value) {
            self::assertSame([false, 200], $this->submit([$key => $value]));
        }
        self::assertSame([false, 403], $this->submit(['create_nonce' => 'wrong']));
        $_SERVER['REQUEST_METHOD'] = 'GET';
        self::assertSame([false, 403], $this->submit([]));
        $_SERVER['REQUEST_METHOD'] = 'POST';
        self::assertSame([], $GLOBALS['writes']);
        foreach (['draft' => ['save_draft' => '1'], 'pending' => []] as $status => $post) {
            self::assertSame([true, 200], $this->submit($post + ['event_type' => 'track', 'post_status' => 'publish']));
            self::assertSame($status, $GLOBALS['reply']['status']);
            self::assertSame(99, $GLOBALS['reply']['event_id']);
            self::assertSame($status, $GLOBALS['events'][99]->post_status);
            self::assertSame(17, $GLOBALS['events'][99]->post_author);
            self::assertSame("Runner's Day", $GLOBALS['events'][99]->post_title);
            self::assertSame(['pausatf_event_type' => 'Track & Field', 'pausatf_season' => '2028'], $GLOBALS['terms']);
        }
        self::assertSame([true, 200], $this->submit(['event_name' => 'Track & Field']));
        self::assertSame('Track &amp; Field', $GLOBALS['events'][99]->post_title);
        $GLOBALS['term_return'] = new \Exception();
        self::assertSame([false, 200], $this->submit([]));
        $GLOBALS['insert_return'] = 0;
        self::assertSame([false, 200], $this->submit([]));
    }

    public function test_only_current_owned_unpublished_event_can_be_renamed_and_submitted(): void {
        preg_match('/name="update_nonce" value="([^"]+)"/', $this->dashboard(), $match);
        $form = ['update_nonce' => $match[1], 'event_id' => '1', 'submit_review' => '1', 'post_status' => 'publish'];
        foreach (['2', '3', '4', '5', '1x', ['1']] as $id) {
            self::assertSame([false, 403], $this->submit(['event_id' => $id] + $form, 'ajax_update_event'));
        }
        $GLOBALS['events'][1]->post_title = 'Changed';
        self::assertSame([false, 403], $this->submit($form, 'ajax_update_event'));
        self::assertSame([], $GLOBALS['writes']);
        $GLOBALS['events'][1]->post_title = 'Spring <Series>';
        $GLOBALS['update_return'] = 1;
        self::assertSame([false, 200], $this->submit($form, 'ajax_update_event'));
        unset($GLOBALS['update_return']);
        self::assertSame([true, 200], $this->submit($form, 'ajax_update_event'));
        self::assertSame(['ID' => 1, 'post_title' => "Runner\\'s Day", 'post_status' => 'pending'], $GLOBALS['writes'][1]);
        self::assertSame([false, 403], $this->submit($form, 'ajax_update_event'));
    }
}
