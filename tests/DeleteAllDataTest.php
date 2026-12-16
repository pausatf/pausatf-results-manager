<?php
/** Delete All Data affects only RM tables and posts and reports partial cleanup. */
namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Admin\AdminSettings;
use PAUSATF\Results\Storage\ResultsRepository;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class DeleteAllDataTest extends TestCase {
    private ResetDb $wpdb;
    private \Pdo\Sqlite $db;

    protected function setUp(): void {
        if (!class_exists(\Pdo\Sqlite::class) || !defined('MYSQLI_ASSOC')) {
            self::markTestSkipped('Requires pdo_sqlite and mysqli.');
        }
        require __DIR__ . '/fixtures/reset-db.php';
        require_once __DIR__ . '/../includes/storage/class-results-repository.php';
        require_once __DIR__ . '/../admin/class-admin-settings.php';
        $GLOBALS['manager'] = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['_wpnonce'] = 'pausatf_ajax';
        $this->db = new \Pdo\Sqlite('sqlite::memory:');
        $GLOBALS['wpdb'] = $this->wpdb = new ResetDb($this->db);
        $this->db->exec("INSERT INTO wp_posts VALUES (11,'pausatf_event','publish'), (12,'pausatf_event','draft'),
            (21,'pausatf_athlete','publish'), (31,'pausatf_claim','private'), (41,'page','publish'),
            (51,'pausatf_athlete','trash');
            INSERT INTO wp_postmeta VALUES (1,11,'_pausatf_result_count','1');
            INSERT INTO wp_options VALUES ('_transient_pausatf_usatf_abc','1'),
            ('_transient_timeout_pausatf_cert_gen_def','1'), ('_transient_pausatf_site_archive_stats','1'),
            ('_transient_timeout_pausatf_site_archive_stats','1'), ('_transient_other_plugin_cache','1'),
            ('XtransientXpausatfXusatfXother','1')");
        foreach (array_merge(AdminSettings::DATA_TABLES, ['pausatf_archive_results','pausatf_sanctions']) as $table) {
            $this->db->exec("CREATE TABLE IF NOT EXISTS wp_{$table} (id INTEGER PRIMARY KEY);
                INSERT INTO wp_{$table} VALUES (7)");
        }
    }

    private function own_events(): void {
        $this->db->exec("INSERT INTO wp_options VALUES ('pausatf_results_event_type_owner','pausatf-results')");
    }

    private function intact(): void {
        foreach (AdminSettings::DATA_TABLES as $table) {
            self::assertSame([7], $this->db->query("SELECT id FROM wp_{$table}")->fetchAll(\PDO::FETCH_COLUMN));
        }
        self::assertSame([], $this->wpdb->deleted);
        self::assertSame(6, $this->db->query('SELECT COUNT(*) FROM wp_posts')->fetchColumn());
    }

    public function test_it_empties_every_table_rm_creates_and_no_other(): void {
        $root = dirname(__DIR__);
        $created = [];
        foreach (['pausatf-results.php', 'includes/class-grand-prix.php', 'includes/class-records-database.php',
            'includes/class-ranking-system.php', 'includes/class-webhooks.php'] as $file) {
            $source = (string) file_get_contents($root . '/' . $file);
            preg_match_all('/\$(\w+)\s*=\s*\$wpdb->prefix\s*\.\s*\'(pausatf_\w+)\'/', $source, $assignments, PREG_SET_ORDER);
            foreach ($assignments as [, $variable, $table]) {
                if (preg_match('/CREATE TABLE \{?\$' . $variable . '\b/', $source) === 1) {
                    $created[] = $table;
                }
            }
        }
        sort($created);
        $listed = AdminSettings::DATA_TABLES;
        sort($listed);

        self::assertSame(array_values(array_unique($created)), $listed);

        $done = AdminSettings::delete_all_data();
        self::assertSame(AdminSettings::DATA_TABLES, $done['tables']);
        foreach ($listed as $table) {
            self::assertSame(0, $this->db->query("SELECT COUNT(*) FROM wp_{$table}")->fetchColumn());
        }
        foreach (['pausatf_archive_results', 'pausatf_sanctions'] as $table) {
            self::assertSame(7, $this->db->query("SELECT id FROM wp_{$table}")->fetchColumn());
        }
        $this->db->exec('INSERT INTO wp_pausatf_results DEFAULT VALUES');
        self::assertGreaterThan(7, (int) $this->db->lastInsertId());
        self::assertSame([], $this->wpdb->locks);
    }

    public function test_site_owned_events_and_migration_metadata_are_untouched(): void {
        $this->db->exec("INSERT INTO wp_options VALUES ('pausatf_results_event_type_owner','pausatf-site')");
        $done = AdminSettings::delete_all_data();
        self::assertSame(['pausatf_athlete', 'pausatf_claim'], $done['post_types']);
        self::assertSame([21, 31], $this->wpdb->deleted);
        self::assertSame('1', $this->db->query('SELECT meta_value FROM wp_postmeta')->fetchColumn());
    }

    public function test_no_owner_or_disagreement_preserves_events(): void {
        AdminSettings::delete_all_data();
        self::assertSame([21, 31], $this->wpdb->deleted);
        $this->own_events();
        $GLOBALS['effective_owner'] = 'pausatf-site';
        AdminSettings::delete_all_data();
        self::assertSame([21, 31], $this->wpdb->deleted);
    }

    public function test_owned_events_and_optional_tables_use_existing_scope(): void {
        $this->own_events();
        $this->db->exec('DROP TABLE wp_pausatf_webhooks');
        $done = AdminSettings::delete_all_data();
        self::assertNotContains('pausatf_webhooks', $done['tables']);
        self::assertSame([21, 31, 11, 12], $this->wpdb->deleted);
        self::assertSame([41, 51], $this->db->query('SELECT ID FROM wp_posts ORDER BY ID')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function test_unsupported_engine_and_missing_core_table_stop_before_deletion(): void {
        $this->wpdb->unsafe_engine = true;
        self::assertSame('tables', AdminSettings::delete_all_data()['failure']);
        $this->intact();
        $this->wpdb->unsafe_engine = false;
        $this->db->exec('DROP TABLE wp_pausatf_imports');
        self::assertSame('tables', AdminSettings::delete_all_data()['failure']);
        self::assertSame([7], $this->db->query('SELECT id FROM wp_pausatf_results')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function test_owner_change_during_cleanup_keeps_the_event_and_stops(): void {
        $this->own_events();
        $this->wpdb->before_delete = function ($id) {
            if ($id !== 11) {
                return;
            }
            $this->db->exec("UPDATE wp_options SET option_value='pausatf-site' WHERE option_name='pausatf_results_event_type_owner'");
        };
        self::assertSame('posts', AdminSettings::delete_all_data()['failure']);
        self::assertSame([21, 31], $this->wpdb->deleted);
        self::assertSame('1', $this->db->query('SELECT meta_value FROM wp_postmeta WHERE post_id = 11')->fetchColumn());
    }

    public function test_repopulated_tables_cannot_report_a_successful_reset(): void {
        $this->wpdb->before_delete = function () {
            $this->db->exec('INSERT INTO wp_pausatf_imports DEFAULT VALUES');
        };
        self::assertSame('unknown', AdminSettings::delete_all_data()['failure']);
        self::assertSame([], $this->wpdb->locks);
    }

    public function test_failed_last_table_rolls_back_all_tables_and_releases_locks(): void {
        $this->wpdb->fail = 'DELETE FROM `wp_pausatf_webhook_logs`';
        self::assertSame('tables', AdminSettings::delete_all_data()['failure']);
        $this->intact();
        self::assertSame([], $this->wpdb->locks);
        self::assertFalse($this->db->inTransaction());
        $this->wpdb->fail = '';
        self::assertSame(AdminSettings::DATA_TABLES, AdminSettings::delete_all_data()['tables']);
    }

    public function test_uncertain_commit_and_caller_transaction_stop_before_posts(): void {
        $this->db->beginTransaction();
        self::assertSame('tables', AdminSettings::delete_all_data()['failure']);
        self::assertTrue($this->db->inTransaction());
        $this->db->rollBack();
        $this->wpdb->fail = 'COMMIT';
        self::assertSame('unknown', AdminSettings::delete_all_data()['failure']);
        $this->intact();
        self::assertSame([], $this->wpdb->locks);
    }

    public function test_busy_writers_block_reset_and_leave_the_other_connection_alone(): void {
        foreach ([ResultsRepository::reset_lock(), ResultsRepository::claim_lock(), ResultsRepository::bulk_lock()] as $key) {
            $this->wpdb->locks = [$key => 23];
            self::assertSame('busy', AdminSettings::delete_all_data()['failure']);
            self::assertSame([$key => 23], $this->wpdb->locks);
            $this->intact();
        }
    }

    public function test_changed_history_before_event_locks_is_checked_before_deletion(): void {
        $this->wpdb->before_lock = fn() => $this->db->exec("INSERT INTO wp_postmeta VALUES (2,11,'_pausatf_result_change','broken')");
        self::assertTrue(AdminSettings::delete_all_data()['blocked']);
        $this->intact();
    }

    public function test_claimed_profiles_including_one_sided_links_are_preserved(): void {
        foreach (['21', '+21', ' 21', "21\t"] as $link) {
            $this->db->prepare("INSERT INTO wp_usermeta VALUES (3,'_pausatf_athlete_id',?)")->execute([$link]);
            self::assertSame('claims', AdminSettings::delete_all_data()['failure']);
            $this->intact();
            $this->db->exec('DELETE FROM wp_usermeta');
        }
        $this->db->exec("INSERT INTO wp_postmeta VALUES (2,21,'_pausatf_claimed_at','2026-01-01')");
        self::assertSame('claims', AdminSettings::delete_all_data()['failure']);
        $this->intact();
        $this->db->exec("UPDATE wp_postmeta SET meta_key='_pausatf_claimed_by', meta_value='3' WHERE meta_id=2");
        self::assertSame('claims', AdminSettings::delete_all_data()['failure']);
        $this->intact();
        self::assertSame([], $this->wpdb->locks);
    }

    public function test_veto_or_false_success_stops_post_cleanup_after_commit(): void {
        foreach ([false, true] as $answer) {
            $this->wpdb->before_delete = static fn() => $answer;
            $done = AdminSettings::delete_all_data();
            self::assertSame('posts', $done['failure']);
            self::assertSame([], $done['post_types']);
            self::assertSame(AdminSettings::DATA_TABLES, $done['tables']);
            self::assertSame([], $this->wpdb->locks);
        }
    }

    public function test_vetoed_metadata_deletion_reports_partial_cleanup(): void {
        $this->wpdb->keep_meta = true;
        $this->db->exec("INSERT INTO wp_postmeta VALUES (2,21,'_pausatf_total_events','3')");
        self::assertSame('posts', AdminSettings::delete_all_data()['failure']);
        self::assertSame([21], $this->wpdb->deleted);
        self::assertSame('3', $this->db->query('SELECT meta_value FROM wp_postmeta WHERE post_id = 21')->fetchColumn());
        self::assertSame([], $this->wpdb->locks);
        self::assertFalse(has_filter('query'));
    }

    public function test_switched_site_stops_cleanup_before_the_next_post_or_transient(): void {
        $this->own_events();
        $this->db->exec('CREATE TABLE wp_2_posts AS SELECT * FROM wp_posts');
        $this->wpdb->before_delete = function () {
            $this->wpdb->prefix = 'wp_2_';
            $this->wpdb->posts = 'wp_2_posts';
        };
        self::assertSame('posts', AdminSettings::delete_all_data()['failure']);
        self::assertSame([], $this->wpdb->deleted);
        self::assertFalse(has_filter('query'));
        self::assertSame(6, $this->db->query('SELECT COUNT(*) FROM wp_2_posts')->fetchColumn());
        self::assertSame(7, $this->db->query('SELECT COUNT(*) FROM wp_options')->fetchColumn());
    }

    public function test_ajax_requires_post_permission_and_nonce_and_never_reports_failed_writes_as_success(): void {
        foreach ([['GET', true, 'pausatf_ajax'], ['POST', false, 'pausatf_ajax'], ['POST', true, 'invalid'],
            ['POST', true, 'pausatf_ajax']] as [$method, $manager, $nonce]) {
            $_SERVER['REQUEST_METHOD'] = $method;
            $GLOBALS['manager'] = $manager;
            $_POST['_wpnonce'] = $nonce;
            if ($method === 'POST' && $manager && $nonce === 'pausatf_ajax') {
                $this->wpdb->fail = 'DELETE FROM `wp_pausatf_imports`';
            }
            try {
                AdminSettings::ajax_delete_all();
                self::fail('Expected a JSON error');
            } catch (\RuntimeException $error) {
                self::assertNotSame('', $error->getMessage());
            }
            self::assertArrayNotHasKey('success', $GLOBALS);
            $this->intact();
        }
    }

    public function test_only_rm_transients_are_removed_by_either_action(): void {
        foreach (['ajax_clear_cache', 'ajax_delete_all'] as $action) {
            $this->db->exec("INSERT OR REPLACE INTO wp_options VALUES ('_transient_pausatf_usatf_abc','1'),
                ('_transient_timeout_pausatf_cert_gen_def','1')");
            unset($GLOBALS['success']);
            AdminSettings::$action();
            self::assertArrayHasKey('message', $GLOBALS['success']);
            self::assertSame(['_transient_pausatf_site_archive_stats', '_transient_timeout_pausatf_site_archive_stats',
                '_transient_other_plugin_cache', 'XtransientXpausatfXusatfXother'],
                $this->db->query('SELECT option_name FROM wp_options ORDER BY rowid')->fetchAll(\PDO::FETCH_COLUMN));
        }
    }
}
