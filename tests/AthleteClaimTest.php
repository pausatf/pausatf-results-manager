<?php
namespace PAUSATF\Results\Tests;

use PAUSATF\Results\AthleteClaim;
use PAUSATF\Results\AthleteDashboard;
use PAUSATF\Results\PublicResults;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AthleteClaimTest extends TestCase {
    private AthleteClaim $claims;
    private \PDO $db;

    protected function setUp(): void {
        if (!class_exists(\Pdo\Sqlite::class)) {
            self::markTestSkipped('Requires pdo_sqlite');
        }
        require __DIR__ . '/fixtures/results-query-db.php';
        require __DIR__ . '/fixtures/results-rest-doubles.php';
        require __DIR__ . '/fixtures/search-doubles.php';
        require __DIR__ . '/fixtures/claim-wordpress.php';
        require __DIR__ . '/../includes/class-public-results.php';
        require __DIR__ . '/../includes/class-event-date.php';
        require __DIR__ . '/../includes/class-athlete-database.php';
        require __DIR__ . '/../public/class-shortcodes.php';
        require __DIR__ . '/../includes/storage/class-results-repository.php';
        require __DIR__ . '/../includes/class-athlete-claim.php';
        require __DIR__ . '/../includes/class-athlete-dashboard.php';
        $db = new \Pdo\Sqlite('sqlite::memory:');
        $db->createFunction('LEFT', static fn($s, $n) => $s === null ? null : substr($s, 0, $n), 2);
        $db->createFunction('IS_FREE_LOCK', static fn() => (int) empty($GLOBALS['locked']), 1);
        $db->createFunction('GET_LOCK', static function () {
            if (!empty($GLOBALS['locked'])) {
                return 0;
            }
            $GLOBALS['locked'] = true;
            return 1;
        }, 2);
        $db->createFunction('RELEASE_LOCK', static function () {
            $GLOBALS['locked'] = false;
            return 1;
        }, 1);
        $db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_title TEXT, post_type TEXT,
            post_status TEXT, post_password TEXT DEFAULT '');
            INSERT INTO wp_posts VALUES
                (10,'Spring 5K','pausatf_event','publish',''),(11,'Private 5K','pausatf_event','draft',''),
                (40,'Lee <Runner>','pausatf_athlete','publish',''),(41,'Lee <Runner>','pausatf_athlete','publish',''),
                (42,'Lee Draft','pausatf_athlete','draft',''),(43,'Lee Protected','pausatf_athlete','publish','locked');
            CREATE TABLE wp_usermeta (user_id INTEGER,meta_key TEXT,meta_value TEXT);
            CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER,meta_key TEXT,meta_value TEXT);
            INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES (10,'_pausatf_event_date','2019-11-04');
            CREATE TABLE wp_pausatf_results(id INTEGER PRIMARY KEY,event_id INTEGER,athlete_id INTEGER,
                athlete_name TEXT,place INTEGER,division TEXT,time_seconds INTEGER,time_display TEXT,
                points INTEGER,payout INTEGER,athlete_age INTEGER,raw_data TEXT,club TEXT);
            INSERT INTO wp_pausatf_results VALUES
                (1,10,40,'Lee <Runner>',1,'Open',901,'15:01',10,0,31,'source',NULL),
                (2,10,41,'Lee <Runner>',2,'Open',902,'15:02',9,0,34,'source',NULL),
                (3,10,NULL,'Lee <Runner>',3,'Open',903,'15:03',8,0,39,'source',NULL),
                (4,11,40,'Lee <Runner>',1,'Open',899,'14:59',10,0,31,'source',NULL)");
        $this->db = $db;
        $GLOBALS['wpdb'] = new PublicResultsWpdb($db);
        $GLOBALS['profile_actions'] = $GLOBALS['profile_mail'] = $GLOBALS['results_test_meta'] = [];
        $GLOBALS['actor'] = 2;
        $_GET = $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->claims = AthleteClaim::instance();
    }

    private function response(callable $handler, int $status): string {
        try {
            $handler();
            self::fail('Expected response');
        } catch (\RuntimeException $reply) {
            self::assertSame($status, $reply->getCode());
            return $reply->getMessage();
        }
    }

    public function test_registration_and_profile_lookup_exclude_unpublished_namesakes(): void {
        self::assertSame('manage_options', $GLOBALS['profile_types']['pausatf_claim']['capabilities']['edit_posts']);
        self::assertArrayHasKey('pausatf_claim_form', $GLOBALS['profile_shortcodes']);
        self::assertArrayHasKey('admin_post_pausatf_review_claim', $GLOBALS['pausatf_test_hooks']);
        $_GET = ['claim_search' => 'Lee', 'page_id' => '5'];
        $html = $this->claims->render_claim_form('');
        self::assertStringContainsString('Lee &lt;Runner&gt; (#40)', $html);
        self::assertStringContainsString('value="claim_41"', $html);
        self::assertStringContainsString('name="page_id" value="5"', $html);
        self::assertStringNotContainsString('Lee Draft', $html);
        self::assertStringNotContainsString('Lee Protected', $html);
        self::assertStringNotContainsString('<script', $html);
        foreach ([0, 10, 42, 43, 99] as $id) {
            self::assertFalse($this->claims->submit_claim(2, $id)['success']);
        }
        self::assertFalse($this->claims->submit_claim(3, 40)['success']);
        self::assertSame([], $GLOBALS['profile_mail']);
        $_GET['claim_search'] = ['Lee'];
        self::assertStringContainsString('role="alert"', $this->claims->render_claim_form());
        $GLOBALS['actor'] = 0;
        self::assertStringContainsString('log in', $this->claims->render_my_results(''));
    }

    public function test_approving_a_claim_fires_once_and_preserves_every_result(): void {
        $before = $this->db->query('SELECT * FROM wp_pausatf_results')->fetchAll();
        $id = $this->claims->submit_claim(2, 40)['claim_id'];
        self::assertSame($id, $this->claims->submit_claim(2, 40)['claim_id']);
        self::assertCount(1, $GLOBALS['profile_mail']);
        self::assertFalse($this->claims->approve_claim($id)['success']);
        self::assertFalse($this->claims->deny_claim($id)['success']);
        $GLOBALS['actor'] = 3;
        $other = $this->claims->submit_claim(3, 40)['claim_id'];
        $GLOBALS['actor'] = 1;
        self::assertTrue($this->claims->approve_claim($id)['success']);
        foreach ([$id, $other, 10, 999] as $invalid) {
            self::assertFalse($this->claims->approve_claim($invalid)['success']);
        }
        self::assertFalse($this->claims->deny_claim($id)['success']);
        self::assertSame([['pausatf_athlete_claimed', 40, 2]], $GLOBALS['profile_actions']);
        self::assertSame($before, $this->db->query('SELECT * FROM wp_pausatf_results')->fetchAll());
        self::assertSame(40, PublicResults::linked_athlete(2));
        self::assertNull(PublicResults::linked_athlete(3));
        $GLOBALS['actor'] = 2;
        $html = $this->claims->render_my_results('');
        self::assertStringContainsString('15:01', $html);
        foreach (['15:02','15:03','14:59'] as $time) {
            self::assertStringNotContainsString($time, $html);
        }
        self::assertFalse($this->claims->unclaim(2, 41)['success']);
        self::assertTrue($this->claims->unclaim(2, 40)['success']);
        self::assertNull(PublicResults::linked_athlete(2));
        self::assertSame($before, $this->db->query('SELECT * FROM wp_pausatf_results')->fetchAll());
    }

    public function test_an_invalid_claim_fires_nothing_even_after_contention_and_write_failures(): void {
        $GLOBALS['locked'] = true;
        self::assertFalse($this->claims->submit_claim(2, 40)['success']);
        $GLOBALS['locked'] = false;
        $GLOBALS['insert_error'] = true;
        self::assertFalse($this->claims->submit_claim(2, 40)['success']);
        $GLOBALS['insert_error'] = false;
        $id = $this->claims->submit_claim(2, 40)['claim_id'];
        $GLOBALS['actor'] = 1;
        foreach (['_pausatf_claimed_by', '_pausatf_claimed_at', '_pausatf_approved_at', 'status'] as $failure) {
            $GLOBALS['fail_meta'] = $failure;
            $GLOBALS['update_error'] = $failure === 'status';
            self::assertFalse($this->claims->approve_claim($id)['success']);
            self::assertNull($this->claims->get_athlete_owner(40));
            self::assertNull($this->claims->get_user_athlete(2));
            self::assertFalse($GLOBALS['locked']);
        }
        self::assertSame([], $GLOBALS['profile_actions']);
        $GLOBALS['update_error'] = false;
        self::assertTrue($this->claims->approve_claim($id)['success']);
        $GLOBALS['fail_delete'] = '_pausatf_claimed_by';
        self::assertFalse($this->claims->unclaim(2)['success']);
        self::assertSame(40, PublicResults::linked_athlete(2));
    }

    public function test_unlink_failure_keeps_the_pair_for_retry_and_legacy_links_need_no_date(): void {
        $GLOBALS['results_test_meta'][40]['_pausatf_email'] = 'user2@example.test';
        self::assertSame('approved', $this->claims->submit_claim(2, 40, 'auto')['status']);
        $GLOBALS['fail_delete'] = '_pausatf_claimed_at';
        self::assertFalse($this->claims->unclaim(2)['success']);
        self::assertSame(40, PublicResults::linked_athlete(2));
        unset($GLOBALS['fail_delete']);
        self::assertTrue($this->claims->unclaim(2)['success']);
        self::assertTrue($this->claims->can_claim(2, 40));
        $GLOBALS['results_test_meta'][40]['_pausatf_claimed_by'] = 2;
        $GLOBALS['profile_users'][2]['_pausatf_athlete_id'] = 40;
        self::assertTrue($this->claims->unclaim(2)['success']);
        self::assertTrue($this->claims->can_claim(2, 40));
    }

    public function test_approval_preserves_incomplete_legacy_links_and_timestamps(): void {
        $id = $this->claims->submit_claim(2, 40)['claim_id'];
        $GLOBALS['actor'] = 1;
        foreach ([
            'wp_postmeta' => "(post_id,meta_key,meta_value) VALUES (41,'_pausatf_claimed_by','2')",
            'wp_usermeta' => "(user_id,meta_key,meta_value) VALUES (3,'_pausatf_athlete_id','40')",
        ] as $table => $insert) {
            $this->db->exec("INSERT INTO $table $insert");
            self::assertFalse($this->claims->approve_claim($id)['success']);
            self::assertFalse($this->claims->submit_claim(2, 40)['success']);
            $this->db->exec("DELETE FROM $table WHERE meta_key IN ('_pausatf_claimed_by','_pausatf_athlete_id')");
        }
        foreach ([40 => '_pausatf_claimed_at', $id => '_pausatf_approved_at'] as $post => $key) {
            $GLOBALS['results_test_meta'][$post][$key] = '2003-03-04 05:06:07';
            $GLOBALS['update_error'] = true;
            self::assertFalse($this->claims->approve_claim($id)['success']);
            self::assertSame('2003-03-04 05:06:07', $GLOBALS['results_test_meta'][$post][$key] ?? null);
            $GLOBALS['update_error'] = false;
            self::assertFalse($this->claims->approve_claim($id)['success']);
            unset($GLOBALS['results_test_meta'][$post][$key]);
        }
        self::assertSame([], $GLOBALS['profile_actions']);
        self::assertNull($this->claims->get_user_athlete(2));
        self::assertTrue($this->claims->approve_claim($id)['success']);
    }

    public function test_approval_rechecks_profile_and_user_links(): void {
        $first = $this->claims->submit_claim(2, 40)['claim_id'];
        $second = $this->claims->submit_claim(2, 41)['claim_id'];
        $GLOBALS['actor'] = 1;
        $this->db->exec("UPDATE wp_posts SET post_password='locked' WHERE ID=40");
        self::assertFalse($this->claims->approve_claim($first)['success']);
        self::assertTrue($this->claims->approve_claim($second)['success']);
        $this->db->exec("UPDATE wp_posts SET post_password='' WHERE ID=40");
        self::assertFalse($this->claims->approve_claim($first)['success']);
        self::assertSame(41, PublicResults::linked_athlete(2));
        self::assertTrue($this->claims->deny_claim($first, 'Duplicate')['success']);
        self::assertFalse($this->claims->approve_claim($first)['success']);
        self::assertFalse($this->claims->deny_claim($first)['success']);
    }

    public function test_email_confirmation_requires_pending_claimant_post_and_fresh_proof(): void {
        $GLOBALS['results_test_meta'][40]['_pausatf_email'] = 'User2@example.test';
        $claim = $this->claims->submit_claim(2, 40, 'email');
        self::assertSame('pending_email', $claim['status']);
        $id = $claim['claim_id'];
        parse_str(parse_url(explode("\n\n", $GLOBALS['profile_mail'][0][2])[1], PHP_URL_QUERY), $_GET);
        $meta = &$GLOBALS['results_test_meta'][$id];
        self::assertNotSame($_GET['token'], $meta['_pausatf_verify_token']);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->response([$this->claims, 'verification_prompt'], 200);
        self::assertSame([], $GLOBALS['profile_actions']);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $_GET;
        $verify = [$this->claims, 'ajax_verify_claim'];
        $this->response($verify, 403);
        $_POST['nonce'] = 'pausatf_claim';
        $GLOBALS['actor'] = 3;
        $this->response($verify, 403);
        $GLOBALS['actor'] = 2;
        $expires = $meta['_pausatf_token_expires'];
        $meta['_pausatf_token_expires'] = time() - 1;
        $this->response($verify, 403);
        self::assertLessThan(time(), $meta['_pausatf_token_expires']);
        $meta['_pausatf_token_expires'] = $expires;
        $_POST['token'] = 'wrong';
        $this->response($verify, 403);
        $_POST['token'] = $_GET['token'];
        $this->response($verify, 303);
        self::assertArrayNotHasKey('_pausatf_verify_token', $meta);
        $this->response($verify, 403);
        self::assertSame([['pausatf_athlete_claimed', 40, 2]], $GLOBALS['profile_actions']);
    }

    public function test_delivery_retries_during_mail_do_not_replace_a_verifier_or_duplicate_review(): void {
        $GLOBALS['during_mail'] = function () {
            self::assertSame('pending_review', $this->claims->submit_claim(2, 40)['status']);
        };
        $this->claims->submit_claim(2, 40);
        self::assertCount(1, $GLOBALS['profile_mail']);
        $GLOBALS['results_test_meta'][41]['_pausatf_email'] = 'user2@example.test';
        $GLOBALS['fail_mail'] = true;
        self::assertFalse($this->claims->submit_claim(2, 41, 'email')['success']);
        $GLOBALS['fail_mail'] = false;
        $GLOBALS['during_mail'] = function () {
            self::assertSame('pending_email', $this->claims->submit_claim(2, 41, 'email')['status']);
        };
        $response = $this->claims->submit_claim(2, 41, 'email');
        self::assertSame('pending_email', $response['status']);
        self::assertArrayNotHasKey('token', $response);
        self::assertCount(3, $GLOBALS['profile_mail']);
        parse_str(parse_url(explode("\n\n", $GLOBALS['profile_mail'][2][2])[1], PHP_URL_QUERY), $link);
        $meta = &$GLOBALS['results_test_meta'][$response['claim_id']];
        self::assertSame(hash('sha256', $link['token']), $meta['_pausatf_verify_token']);
        // Simulate the same valid link issued before the digest storage change.
        $meta['_pausatf_verify_token'] = $link['token'];
        $_POST = $link + ['nonce' => 'pausatf_claim'];
        $this->response([$this->claims, 'ajax_verify_claim'], 303);
        self::assertSame(41, PublicResults::linked_athlete(2));
    }

    public function test_pending_claim_retries_same_request_after_write_failure(): void {
        $GLOBALS['results_test_meta'][40]['_pausatf_email'] = 'user2@example.test';
        $GLOBALS['update_error'] = true;
        self::assertFalse($this->claims->submit_claim(2, 40, 'auto')['success']);
        $GLOBALS['update_error'] = false;
        $result = $this->claims->submit_claim(2, 40, 'auto');
        self::assertSame('approved', $result['status']);
        self::assertEquals(1, $this->db->query("SELECT COUNT(*) FROM wp_posts WHERE post_type='pausatf_claim'")->fetchColumn());
        self::assertSame([['pausatf_athlete_claimed', 40, 2]], $GLOBALS['profile_actions']);
    }

    public function test_ambiguous_metadata_and_failed_hooks_do_not_report_success(): void {
        $id = $this->claims->submit_claim(2, 40)['claim_id'];
        $GLOBALS['actor'] = 1;
        $GLOBALS['results_test_meta'][$id]['_pausatf_athlete_id'] = [40,41];
        self::assertFalse($this->claims->approve_claim($id)['success']);
        $GLOBALS['results_test_meta'][$id]['_pausatf_athlete_id'] = 40;
        $GLOBALS['drop_owner'] = true;
        self::assertFalse($this->claims->approve_claim($id)['success']);
        self::assertNull(PublicResults::linked_athlete(2));
        self::assertSame([], $GLOBALS['profile_actions']);
        self::assertCount(1, $GLOBALS['profile_mail']);
        $GLOBALS['fail_meta'] = '_pausatf_denial_reason';
        self::assertFalse($this->claims->deny_claim($id, 'Mismatched')['success']);
        self::assertCount(1, $GLOBALS['profile_mail']);
        unset($GLOBALS['fail_meta']);
        self::assertTrue($this->claims->deny_claim($id, 'Mismatched')['success']);
        self::assertCount(2, $GLOBALS['profile_mail']);
        $GLOBALS['profile_users'][2]['_pausatf_athlete_id'] = [40, 41];
        $GLOBALS['results_test_meta'][40]['_pausatf_claimed_by'] = 2;
        self::assertNull(PublicResults::linked_athlete(2));
        self::assertFalse($this->claims->unclaim(2)['success']);
        $GLOBALS['profile_users'][2]['_pausatf_athlete_id'] = 40;
        $GLOBALS['results_test_meta'][40]['_pausatf_claimed_by'] = [2, 3];
        self::assertNull(PublicResults::linked_athlete(2));
        self::assertFalse($this->claims->unclaim(2)['success']);
    }

    public function test_native_forms_bind_decisions_to_claim_and_profile(): void {
        $handler = [$this->claims, 'handle_form'];
        $_POST = ['action' => 'pausatf_claim_athlete', 'athlete_id' => '40', '_wpnonce' => 'claim_41'];
        $this->response($handler, 403);
        $_POST['_wpnonce'] = 'claim_40';
        self::assertStringContainsString('pending_review', $this->response($handler, 303));
        $id = (int) $this->db->lastInsertId();
        $review = [$this->claims, 'review_claim'];
        $_POST = ['claim' => $id, 'decision' => 'approve', 'pausatf_review_nonce' => 'pausatf_review_' . $id];
        $this->response($review, 409);
        $GLOBALS['actor'] = 1;
        $_POST['decision'] = '';
        $this->response($review, 409);
        $_POST['decision'] = 'approve';
        $this->response($review, 303);
        $GLOBALS['actor'] = 2;
        $_POST = ['action' => 'pausatf_unclaim_athlete', 'athlete_id' => '40', '_wpnonce' => 'unclaim_40'];
        $this->response($handler, 400);
        $_POST['confirm'] = '1';
        $this->response($handler, 303);
        self::assertNull(PublicResults::linked_athlete(2));
    }

    public function test_paging_skips_claimed_profiles_and_preserves_literal_filters(): void {
        $this->db->exec("INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES (40,'_pausatf_claimed_by','3')");
        $_GET = ['claim_search' => 'Lee'];
        $html = $this->claims->render_claim_form();
        self::assertStringNotContainsString('claim_40', $html);
        self::assertStringContainsString('claim_41', $html);
        for ($i = 1; $i <= 21; ++$i) {
            $this->db->exec("INSERT INTO wp_posts(post_title,post_type,post_status) VALUES ('A_100%','pausatf_athlete','publish')");
        }
        $_GET = ['claim_search' => '_100%'];
        self::assertSame(20, substr_count($this->claims->render_claim_form(), 'class="pausatf-btn pausatf-claim-btn"'));
        $_GET['claim_page'] = '2';
        self::assertSame(1, substr_count($this->claims->render_claim_form(), 'class="pausatf-btn pausatf-claim-btn"'));
    }

    public function test_personal_records_distinguish_half_marathons_from_ambiguous_races(): void {
        $GLOBALS['results_test_meta'][40]['_pausatf_email'] = 'user2@example.test';
        self::assertSame('approved', $this->claims->submit_claim(2, 40, 'auto')['status']);
        $event = $this->db->prepare("INSERT INTO wp_posts VALUES (?,?,'pausatf_event','publish','')");
        $result = $this->db->prepare("INSERT INTO wp_pausatf_results
            (event_id,athlete_id,time_seconds,time_display) VALUES (?,40,?,?)");
        $titles = [
            '5/10K' => 0, '5 & 10K' => 0, 'Half & Full Marathon' => 0, 'Marathon Relay' => 0,
            'Half  Marathon' => 4, "Half\u{00A0}Marathon" => 5, 'Marathon' => 6, '5K + Mile' => 0,
            "Half\u{2011}Marathon" => 2, 'Park 10K 10/19/2025' => 9, '5-10K' => 0, '5–10K' => 0,
        ];
        $event_id = 50;
        foreach ($titles as $title => $seconds) {
            $event->execute([$event_id, $title]);
            $result->execute([$event_id, 3600 + $seconds, "1:00:0$seconds"]);
            $event_id++;
        }
        $prs = (new AthleteDashboard())->get_dashboard_data(40)['prs'];
        self::assertSame(['5K', 'Half Marathon', 'Marathon', '10K'], array_keys($prs));
        self::assertSame('1:00:02', $prs['Half Marathon']['time_display']);
        self::assertSame('1:00:06', $prs['Marathon']['time_display']);
        self::assertSame('1:00:09', $prs['10K']['time_display']);
    }

    public function test_dashboard_uses_one_local_day_per_result_and_unambiguous_distances(): void {
        $GLOBALS['results_test_meta'][40]['_pausatf_email'] = 'user2@example.test';
        self::assertSame('approved', $this->claims->submit_claim(2, 40, 'auto')['status']);
        $this->db->exec("INSERT INTO wp_posts VALUES
            (12,'City 5K and 1 Mile','pausatf_event','publish',''),
            (13,'Bay 13.1 km','pausatf_event','publish',''),
            (14,'Park 10K','pausatf_event','publish',''),
            (15,'Spring 5K','pausatf_event','publish','');
            INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES
            (10,'_pausatf_event_date','2026-01-03'),
            (14,'_pausatf_event_start','2026-01-02T02:00:00Z'),
            (14,'_pausatf_event_timezone','America/Los_Angeles');
            INSERT INTO wp_pausatf_results (id,event_id,athlete_id,time_seconds,time_display) VALUES
            (5,12,40,300,'5:00'),(6,13,40,610,'10:10'),(7,14,40,2100,''),(8,15,40,40,'DNF')");
        $data = (new AthleteDashboard())->get_dashboard_data(40);
        self::assertSame([7, 1, 8, 6, 5], array_column($data['recent_results'], 'id'));
        self::assertSame('2026-01-01', $data['recent_results'][0]['event_date']);
        self::assertSame('0:35:00', $data['recent_results'][0]['time_display']);
        self::assertSame('DNF', $data['recent_results'][2]['time_display']);
        self::assertSame(['5K', '10K'], array_keys($data['prs']));
        self::assertSame('15:01', $data['prs']['5K']['time_display']);
        self::assertSame('0:35:00', $data['prs']['10K']['time_display']);
        self::assertSame('2026-01-01', $data['prs']['10K']['date']);
        $this->db->exec("INSERT INTO wp_pausatf_results (id,event_id,athlete_id,time_seconds,time_display) VALUES
            (9,14,40,2099,'34:59.89'),(10,14,40,2099,'34:59.21')");
        $data = (new AthleteDashboard())->get_dashboard_data(40);
        self::assertSame('34:59.21', $data['prs']['10K']['time_display']);
    }

    public function test_auto_and_dashboard_require_matching_links_and_visible_events(): void {
        $GLOBALS['results_test_meta'][40]['_pausatf_email'] = 'user2@example.test';
        $dashboard = new AthleteDashboard();
        self::assertSame([], $dashboard->get_dashboard_data(40));
        $_POST = ['nonce' => 'pausatf_claim', 'athlete_id' => '40'];
        $this->response([$this->claims, 'ajax_claim_athlete'], 200);
        self::assertSame('approved', $GLOBALS['claim_reply']['status']);
        $data = $dashboard->get_dashboard_data(40);
        self::assertSame(1, $data['total_races']);
        self::assertSame([1], array_column($data['recent_results'], 'id'));
        self::assertNull($data['recent_results'][0]['raw_data']);
        self::assertSame('15:01', $data['prs']['5K']['time_display']);
        self::assertSame([], $dashboard->get_dashboard_data(41));
        $this->db->exec("INSERT INTO wp_posts VALUES (12,'Road 15K','pausatf_event','publish',''),
            (13,'Winter 25 km','pausatf_event','publish',''),(14,'5K and 10K','pausatf_event','publish','');
            INSERT INTO wp_pausatf_results (id,event_id,athlete_id,time_seconds,time_display) VALUES
                (5,12,40,600,'10:00'),(6,13,40,610,'10:10'),(7,14,40,620,'10:20'),(8,10,40,0,'DNF')");
        $data = $dashboard->get_dashboard_data(40);
        self::assertSame(4, $data['total_races']);
        self::assertSame(['5K'], array_keys($data['prs']));
        self::assertSame('15:01', $data['prs']['5K']['time_display']);
        $this->db->exec("INSERT INTO wp_posts VALUES (15,'Half Moon Bay Classic','pausatf_event','publish',''),
            (16,'Half Moon Bay 5K','pausatf_event','publish',''),(17,'Spring Half Marathon','pausatf_event','publish','');
            INSERT INTO wp_pausatf_results (id,event_id,athlete_id,time_seconds,time_display) VALUES
                (9,15,40,500,'8:20'),(10,16,40,900,'15:00'),(11,17,40,3600,'1:00:00')");
        $data = $dashboard->get_dashboard_data(40);
        self::assertSame(['5K', 'Half Marathon'], array_keys($data['prs']));
        self::assertSame('Half Moon Bay 5K', $data['prs']['5K']['event_name']);
        self::assertSame('Spring Half Marathon', $data['prs']['Half Marathon']['event_name']);
        $html = $dashboard->render_dashboard('');
        self::assertStringContainsString('Spring 5K', $html);
        self::assertStringNotContainsString('Private 5K', $html);
        self::assertStringNotContainsString('<form', $html);
        self::assertStringNotContainsString('<canvas', $html);
        $GLOBALS['actor'] = 3;
        $_POST['nonce'] = 'pausatf_dashboard';
        $this->response([$dashboard, 'ajax_get_dashboard_data'], 403);
        $GLOBALS['actor'] = 2;
        unset($GLOBALS['results_test_meta'][40]['_pausatf_claimed_by']);
        self::assertSame([], $dashboard->get_dashboard_data(40));
    }
}
