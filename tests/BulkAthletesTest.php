<?php
namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Admin\AdminSettings;
use PAUSATF\Results\AthleteDatabase;
use PAUSATF\Results\AthleteIdentity;
use PAUSATF\Results\Storage\CorrectionDb;
use PAUSATF\Results\SyncScheduler;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BulkAthletesTest extends TestCase {
    private \PDO $db;
    private AthleteDatabase $athletes;

    protected function setUp(): void {
        if (!class_exists(\Pdo\Sqlite::class) || !defined('MYSQLI_ASSOC')) {
            self::markTestSkipped('Requires pdo_sqlite and mysqli.');
        }
        require __DIR__ . '/fixtures/correction-db.php';
        require __DIR__ . '/fixtures/results-query-db.php';
        require __DIR__ . '/fixtures/results-rest-doubles.php';
        require __DIR__ . '/fixtures/site-archive-doubles.php';
        require __DIR__ . '/fixtures/bulk-wordpress.php';
        require __DIR__ . '/../includes/class-public-results.php';
        require __DIR__ . '/../includes/class-athlete-database.php';
        require __DIR__ . '/../includes/class-athlete-identity.php';
        require __DIR__ . '/../includes/storage/class-results-repository.php';
        require __DIR__ . '/../cron/class-sync-scheduler.php';
        require __DIR__ . '/../admin/class-admin-settings.php';
        $db = $this->db = new \Pdo\Sqlite('sqlite::memory:');
        $db->createFunction('GET_LOCK', static fn() => empty($GLOBALS['busy']) ? 1 : 0);
        $db->createFunction('RELEASE_LOCK', static fn() => $GLOBALS['released'] = 1);
        $GLOBALS['wpdb'] = new PublicResultsWpdb($db);
        $GLOBALS['wpdb']->dbh = new CorrectionDb($db);
        $GLOBALS['manager'] = true;
        $GLOBALS['profile_caps'] = ['edit_posts' => true, 'publish_posts' => true];
        $GLOBALS['pausatf_test_hooks'] = [];
        $db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT,
                   post_password TEXT DEFAULT '', post_title TEXT COLLATE NOCASE);
            INSERT INTO wp_posts VALUES (1,'pausatf_event','publish','','First'),(2,'pausatf_event','publish','','Second'),
                (3,'pausatf_event','draft','','Hidden'), (4,'pausatf_event','publish','locked','Locked'),
                (5,'page','publish','','Other');
            ALTER TABLE wp_posts ADD COLUMN post_author INTEGER DEFAULT 17;
            CREATE TABLE wp_postmeta (post_id INTEGER, meta_key TEXT, meta_value TEXT);
            CREATE TABLE wp_usermeta (user_id INTEGER, meta_key TEXT, meta_value TEXT);
            CREATE TABLE wp_pausatf_results (id INTEGER PRIMARY KEY, event_id INTEGER, athlete_id INTEGER,
                athlete_name TEXT COLLATE NOCASE, raw_data TEXT DEFAULT 'original', bib TEXT, division TEXT DEFAULT 'Open',
                place INTEGER DEFAULT 1, time_seconds INTEGER, points INTEGER DEFAULT 5, payout INTEGER);
            INSERT INTO wp_pausatf_results (event_id, athlete_name) VALUES (1,'María O''Neil'), (2,'María O''Neil')");
        AthleteIdentity::set_lookup(null);
        $this->athletes = new AthleteDatabase();
    }

    private function links(): array {
        return $this->db->query('SELECT athlete_id FROM wp_pausatf_results ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function test_counts_distinct_public_events_preserves_sources_and_retries(): void {
        $this->db->exec("INSERT INTO wp_pausatf_results (event_id, athlete_name) VALUES
            (3,'María O''Neil'), (4,'María O''Neil'), (5,'María O''Neil'), (99,'María O''Neil'),
            (1,'Repeat'), (1,'Repeat'), (3,'Repeat'), (4,'Repeat'), (1,' '), (2,' ')");
        $this->db->exec("UPDATE wp_pausatf_results SET division='Hidden',points=200 WHERE event_id > 2");
        $source = 'SELECT id, event_id, athlete_name, raw_data FROM wp_pausatf_results ORDER BY id';
        $before = $this->db->query($source)->fetchAll();
        self::assertSame(0, $this->athletes->bulk_create_athletes(3)['total_eligible']);
        $result = $this->athletes->bulk_create_athletes(2);
        self::assertSame(['created' => 1, 'errors' => [], 'total_eligible' => 1, 'skipped' => 0], $result);
        self::assertSame(['Open'], $GLOBALS['profile_terms'][6]['pausatf_division']);
        self::assertSame(2, $GLOBALS['profile_meta'][6]['_pausatf_total_events']);
        self::assertSame(10, $GLOBALS['profile_meta'][6]['_pausatf_total_points']);
        self::assertNotEmpty($GLOBALS['profile_meta'][6]['_pausatf_name_normalized']);
        self::assertSame([6, 6, ...array_fill(0, 10, null)], $this->links());
        self::assertSame("María O'Neil", $this->db->query("SELECT post_title FROM wp_posts WHERE ID=6 AND post_status='publish'")->fetchColumn());
        self::assertSame(0, $this->athletes->bulk_create_athletes(2)['created']);
        self::assertSame($before, $this->db->query($source)->fetchAll());
        self::assertSame(1, $GLOBALS['released']);
    }

    public function test_ambiguous_archive_existing_profile_collation_and_prior_links_are_preserved(): void {
        AthleteIdentity::set_lookup(static fn($key) => $key === 'pat-smith'
            ? ['athlete_key' => $key, 'people' => ['a','b']] : null);
        $this->db->exec("INSERT INTO wp_posts (ID, post_type, post_status, post_password, post_title) VALUES (6,'pausatf_athlete','draft','','Known');
            INSERT INTO wp_pausatf_results (event_id, athlete_name, athlete_id) VALUES
                (3,'María O''Neil',42), (1,'Known',NULL),(2,'Known',NULL),
                (1,'Pat Smith',NULL), (2,'Pat Smith',NULL), (1,'Lee',NULL), (2,'LEE',NULL)");
        $before = $this->links();
        self::assertSame(4, $this->athletes->bulk_create_athletes(2)['skipped']);
        self::assertSame($before, $this->links());
        self::assertSame(6, $this->db->query('SELECT COUNT(*) FROM wp_posts')->fetchColumn());
    }

    public function test_distinct_ids_existing_owners_or_conflicting_bibs_block_a_name_match(): void {
        $update = $this->db->prepare('UPDATE wp_pausatf_results SET raw_data=? WHERE id=?');
        foreach (['athlete_uid', 'athlete_source_id'] as $field) {
            $update->execute([json_encode([$field => 'athlete:1']), 1]);
            $update->execute([json_encode([$field => 'athlete:2']), 2]);
            self::assertSame(1, $this->athletes->bulk_create_athletes(2)['skipped']);
        }
        $this->db->exec("INSERT INTO wp_postmeta VALUES (44,'_pausatf_athlete_uid','athlete:1')");
        $update->execute([json_encode(['athlete_source_id' => 'athlete:1']), 2]);
        self::assertSame(1, $this->athletes->bulk_create_athletes(2)['skipped']);
        $this->db->exec("UPDATE wp_pausatf_results SET raw_data=NULL,bib='003';
            INSERT INTO wp_pausatf_results(event_id,athlete_name,bib) VALUES(1,'María O''Neil','004')");
        self::assertSame(1, $this->athletes->bulk_create_athletes(2)['skipped']);
        self::assertSame([null, null, null], $this->links());
    }

    public function test_shared_source_id_across_spellings_blocks_both_names_and_an_existing_link(): void {
        $this->db->exec("INSERT INTO wp_pausatf_results(event_id,athlete_name) VALUES(1,'Other Name'),(2,'Other Name');
            UPDATE wp_pausatf_results SET raw_data='{\"athlete_uid\":\"athlete:1\"}'");
        self::assertSame(2, $this->athletes->bulk_create_athletes(2)['skipped']);
        self::assertSame([null, null, null, null], $this->links());
        $this->db->exec("UPDATE wp_pausatf_results SET athlete_id=77 WHERE id>2;
            UPDATE wp_pausatf_results SET raw_data='{\"athlete_source_id\":\"123\"}'");
        self::assertSame(1, $this->athletes->bulk_create_athletes(2)['skipped']);
        self::assertSame([null, null, 77, 77], $this->links());
        self::assertSame(5, $this->db->query('SELECT COUNT(*) FROM wp_posts')->fetchColumn());
    }

    public function test_cross_page_identity_and_intervening_import_stop_profile_creation(): void {
        $this->db->exec("UPDATE wp_pausatf_results SET raw_data='{\"athlete_uid\":\"one\"}';
            WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i < 128)
            INSERT INTO wp_pausatf_results(event_id,athlete_name,athlete_id,raw_data)
                SELECT 2,'Other ' || i,77,'{\"athlete_uid\":\"other\"}' FROM n");
        $insert = "INSERT INTO wp_pausatf_results(event_id,athlete_name,athlete_id,raw_data)
                       VALUES(1,'Different spelling',88,'{\"athlete_uid\":\"one\"}')";
        $this->db->exec($insert);
        self::assertSame(1, $this->athletes->bulk_create_athletes(2)['skipped']);
        $this->db->exec("DELETE FROM wp_pausatf_results WHERE athlete_id=88");
        $this->db->exec("INSERT INTO wp_pausatf_results(event_id,athlete_name) VALUES(1,'ZZ Later'),(2,'ZZ Later')");
        $GLOBALS['after_draft'] = fn() => $this->db->exec($insert);
        $report = $this->athletes->bulk_create_athletes(2);
        self::assertCount(1, $report['errors']);
        self::assertSame(0, $report['created']);
        self::assertSame([null, null], array_slice($this->links(), 0, 2));
        self::assertSame([null, null, 88], array_slice($this->links(), -3));
        self::assertSame(6, $this->db->query('SELECT COUNT(*) FROM wp_posts')->fetchColumn());
    }

    public function test_aliases_of_the_same_archive_identity_require_review(): void {
        $this->db->exec("UPDATE wp_pausatf_results SET athlete_name='Kiernan, Russ';
            INSERT INTO wp_pausatf_results(event_id,athlete_name) VALUES(1,'Russ J. Kiernan'),(2,'Russ J. Kiernan')");
        AthleteIdentity::set_lookup(static fn($key) => ['athlete_key' => 'russ-kiernan', 'people' => []]);
        self::assertSame(2, $this->athletes->bulk_create_athletes(2)['skipped']);
        self::assertSame([null, null, null, null], $this->links());
    }

    public function test_draft_hook_changes_to_source_evidence_prevent_linking(): void {
        $GLOBALS['after_draft'] = function () {
            $this->db->exec("UPDATE wp_pausatf_results SET raw_data='{\"athlete_uid\":\"changed\"}' WHERE id=2");
        };
        self::assertCount(1, $this->athletes->bulk_create_athletes(2)['errors']);
        self::assertSame([null, null], $this->links());
    }

    public function test_new_draft_already_linked_to_an_account_cannot_receive_results(): void {
        $GLOBALS['after_draft'] = fn($id) => $this->db->exec(
            "INSERT INTO wp_usermeta VALUES (17, '_pausatf_athlete_id', '$id')"
        );
        self::assertCount(1, $this->athletes->bulk_create_athletes(2)['errors']);
        self::assertSame([null, null], $this->links());
    }

    public function test_source_conflict_survives_a_malformed_sibling_field(): void {
        $this->db->exec("UPDATE wp_pausatf_results SET raw_data='{\"athlete_uid\":\"runner-1\"}';
            INSERT INTO wp_pausatf_results(event_id, athlete_name, raw_data)
            VALUES(1, 'Other runner', '{\"athlete_uid\":\"runner-1\",\"athlete_source_id\":[]}')");
        self::assertSame(1, $this->athletes->bulk_create_athletes(2)['skipped']);
        self::assertSame([null, null, null], $this->links());
    }

    public function test_draft_with_a_conflicting_source_owner_is_left_for_review(): void {
        $this->db->exec("UPDATE wp_pausatf_results SET raw_data='{\"athlete_uid\":\"runner-1\"}'");
        $GLOBALS['after_draft'] = fn($id) => $this->db->exec(
            "INSERT INTO wp_postmeta VALUES ($id, '_pausatf_athlete_uid', 'runner-2')"
        );
        $report = $this->athletes->bulk_create_athletes(2);
        self::assertCount(1, $report['errors']);
        self::assertSame([null, null], $this->links());
        self::assertSame('draft', $this->db->query('SELECT post_status FROM wp_posts WHERE ID=6')->fetchColumn());
    }

    public function test_draft_hook_retitling_an_existing_profile_to_an_archive_alias_stops_the_link(): void {
        $this->db->exec("UPDATE wp_pausatf_results SET athlete_name='Pat Smith';
            INSERT INTO wp_posts (ID,post_type,post_status,post_title) VALUES(6,'pausatf_athlete','publish','Other')");
        AthleteIdentity::set_lookup(static fn($key) => $key === 'pat-smith'
            ? ['athlete_key' => $key, 'people' => []] : null);
        $GLOBALS['after_draft'] = fn() => $this->db->exec("UPDATE wp_posts SET post_title='Smith, Pat' WHERE ID=6");
        self::assertCount(1, $this->athletes->bulk_create_athletes(2)['errors']);
        self::assertSame([null, null], $this->links());
    }

    public function test_account_link_added_during_publication_requires_review(): void {
        $GLOBALS['after_publish'] = fn($id) => $this->db->exec(
            "INSERT INTO wp_usermeta VALUES (17, '_pausatf_athlete_id', '$id')"
        );
        $report = $this->athletes->bulk_create_athletes(2);
        self::assertSame(0, $report['created']);
        self::assertStringContainsString('profile #6', $report['errors'][0]);
        self::assertSame([6, 6], $this->links());
    }

    public function test_new_archive_alias_during_publication_requires_review(): void {
        $this->db->exec("UPDATE wp_pausatf_results SET athlete_name='Pat Smith'");
        AthleteIdentity::set_lookup(static fn($key) => ['athlete_key' => 'pat-smith', 'people' => []]);
        $GLOBALS['after_publish'] = fn() => $this->db->exec(
            "INSERT INTO wp_posts (ID,post_type,post_status,post_title) VALUES(7,'pausatf_athlete','publish','Smith, Pat')"
        );
        $report = $this->athletes->bulk_create_athletes(2);
        self::assertSame(0, $report['created']);
        self::assertStringContainsString('profile #6', $report['errors'][0]);
    }

    public function test_post_save_reassignment_is_reported_and_never_overwritten(): void {
        $GLOBALS['after_publish'] = fn() => $this->db->exec('UPDATE wp_pausatf_results SET athlete_id=88 WHERE id=1');
        $report = $this->athletes->bulk_create_athletes(2);
        self::assertSame(0, $report['created']);
        self::assertStringContainsString('profile #6', $report['errors'][0]);
        self::assertSame([88, 6], $this->links());
    }

    public function test_missing_saved_statistics_require_review(): void {
        $GLOBALS['after_publish'] = fn() => $this->db->exec("DELETE FROM wp_postmeta WHERE meta_key='_pausatf_wins'");
        $report = $this->athletes->bulk_create_athletes(2);
        self::assertSame(0, $report['created']);
        self::assertStringContainsString('profile #6', $report['errors'][0]);
    }

    public function test_missing_saved_division_requires_review(): void {
        $GLOBALS['drop_terms'] = true;
        $report = $this->athletes->bulk_create_athletes(2);
        self::assertSame(0, $report['created']);
        self::assertStringContainsString('profile #6', $report['errors'][0]);
    }

    public function test_post_save_identity_change_is_reported_with_profile_id(): void {
        $GLOBALS['after_publish'] = fn() => $this->db->exec("UPDATE wp_posts SET post_title='Other',post_author=99 WHERE ID=6");
        $report = $this->athletes->bulk_create_athletes(2);
        self::assertSame(0, $report['created']);
        self::assertStringContainsString('profile #6', $report['errors'][0]);
    }

    public function test_concurrent_link_is_never_replaced(): void {
        $GLOBALS['after_draft'] = fn() => $this->db->exec('UPDATE wp_pausatf_results SET athlete_id=88 WHERE id=2');
        $result = $this->athletes->bulk_create_athletes(2);
        self::assertSame([null, 88], $this->links());
        self::assertStringContainsString('#6', $result['errors'][0]);
        self::assertSame('draft', $this->db->query('SELECT post_status FROM wp_posts WHERE ID=6')->fetchColumn());
    }

    public function test_withdrawal_during_insert_leaves_no_public_profile(): void {
        $GLOBALS['after_draft'] = fn() => $this->db->exec("UPDATE wp_posts SET post_status='private' WHERE ID=2");
        self::assertCount(1, $this->athletes->bulk_create_athletes(2)['errors']);
        self::assertSame([null, null], $this->links());
        self::assertSame('draft', $this->db->query('SELECT post_status FROM wp_posts WHERE ID=6')->fetchColumn());
    }

    public function test_commit_failure_rolls_back_both_links_and_releases_lock(): void {
        $GLOBALS['after_draft'] = static function () {
            $GLOBALS['wpdb']->dbh->fail = 'COMMIT';
        };
        self::assertCount(1, $this->athletes->bulk_create_athletes(2)['errors']);
        self::assertSame([null, null], $this->links());
        self::assertFalse($this->db->inTransaction());
        self::assertSame(1, $GLOBALS['released']);
    }

    public function test_busy_insert_failure_and_publication_failure_are_reported(): void {
        $GLOBALS['busy'] = true;
        self::assertCount(1, $this->athletes->bulk_create_athletes(2)['errors']);
        self::assertArrayNotHasKey('released', $GLOBALS);
        $GLOBALS['busy'] = false;
        $GLOBALS['fail_insert'] = true;
        self::assertCount(1, $this->athletes->bulk_create_athletes(2)['errors']);
        self::assertSame([null, null], $this->links());
        $GLOBALS['fail_insert'] = false;
        $GLOBALS['fail_publish'] = true;
        $report = $this->athletes->bulk_create_athletes(2);
        self::assertSame(0, $report['created']);
        self::assertStringContainsString('athlete profile #6', $report['errors'][0]);
        self::assertSame([6, 6], $this->links());
        self::assertSame(0, $this->athletes->bulk_create_athletes(2)['created']);
    }

    public function test_single_ajax_owner_rechecks_nonce_capabilities_and_event_access(): void {
        AdminSettings::init();
        SyncScheduler::instance();
        $callbacks = $GLOBALS['pausatf_test_hooks']['wp_ajax_pausatf_bulk_create_athletes'];
        self::assertCount(1, $callbacks);
        $submit = static function () use ($callbacks) {
            try {
                $callbacks[0][0]();
            } catch (\RuntimeException $response) {
                return $response->getMessage();
            }
            self::fail('No JSON response');
        };
        $_POST = ['_wpnonce' => ['malformed']];
        self::assertSame('rejected', $submit());
        $_POST = ['_wpnonce' => 'pausatf_ajax'];
        $GLOBALS['manager'] = false;
        self::assertSame('rejected', $submit());
        $GLOBALS['manager'] = true;
        $GLOBALS['profile_caps']['publish_posts'] = false;
        self::assertSame('rejected', $submit());
        $GLOBALS['profile_caps']['publish_posts'] = true;
        $GLOBALS['denied_event'] = 2;
        self::assertSame('success', $submit());
        self::assertSame(1, $GLOBALS['bulk_response']['skipped']);
        self::assertSame([null, null], $this->links());
        unset($GLOBALS['denied_event']);
        self::assertSame('success', $submit());
        self::assertSame(1, $GLOBALS['bulk_response']['created']);
        self::assertSame([6, 6], $this->links());
    }
}
