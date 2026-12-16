<?php
namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Admin\AdminSettings;
use PAUSATF\Results\Admin\CorrectionsPage;
use PAUSATF\Results\Storage\CorrectionDb;
use PAUSATF\Results\Storage\ResultCorrections;
use PAUSATF\Results\Storage\ResultsRepository;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class ResultCorrectionsTest extends TestCase {
    private \PDO $db;
    private CorrectionDb $wpdb;

    protected function setUp(): void {
        if (!class_exists(\Pdo\Sqlite::class) || !defined('MYSQLI_ASSOC')) {
            self::markTestSkipped('These tests use pdo_sqlite and mysqli.');
        }
        require_once __DIR__ . '/fixtures/correction-db.php';
        require_once __DIR__ . '/../includes/storage/class-results-repository.php';
        require_once __DIR__ . '/../admin/class-admin-settings.php';
        require_once __DIR__ . '/../admin/class-corrections-page.php';
        $GLOBALS['manager'] = true;
        $GLOBALS['notifications'] = [];
        $this->db = new \Pdo\Sqlite('sqlite::memory:');
        $GLOBALS['wpdb'] = $this->wpdb = new CorrectionDb($this->db);
        $this->db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT);
            INSERT INTO wp_posts VALUES (42, 'pausatf_event', 'publish');
            CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT);
            CREATE TABLE wp_pausatf_results (id INTEGER PRIMARY KEY, event_id INTEGER, athlete_id INTEGER,
                athlete_name TEXT, bib TEXT, place INTEGER, time_seconds INTEGER, time_display TEXT, pace TEXT,
                club TEXT, division TEXT, division_place INTEGER, created_at TEXT, raw_data TEXT);
            INSERT INTO wp_pausatf_results VALUES
            (7,42,33,'María Runner','003',1,990,'16:30','5:19',NULL,'Open',1,'1996-12-01','{\"bib\":\"003\"}'),
            (8,42,44,'Ann Runner','004',2,1030,'17:10',NULL,'East','Open',2,'1996-12-01','{}')");
    }

    private function rows(): array {
        return $this->db->query('SELECT * FROM wp_pausatf_results ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function change(string $field, string $value = '', int $id = 7): string {
        return ResultCorrections::change(42, $id, ResultCorrections::preview(42, $id)['version'], $field, $value, 'Timing review');
    }

    public function test_editor_identifies_the_result_and_renders_a_labelled_undo_with_escaped_history(): void {
        self::assertSame('saved', $this->change('club', 'AC & Run'));
        $_GET = ['event_id' => '42', 'result_id' => '7', 'runner' => 'María & Ann', 'paged' => '2'];
        ob_start();
        try {
            CorrectionsPage::render();
        } finally {
            $html = ob_get_clean();
        }
        self::assertStringContainsString('María Runner', $html);
        self::assertStringContainsString('Club (AC &amp; Run)', $html);
        self::assertStringContainsString('Undo correction #1', $html);
        self::assertStringContainsString('runner=Mar%C3%ADa%20%26%20Ann&amp;paged=2', $html);
        self::assertStringContainsString('pausatf_correct_result_42:7:' . ResultCorrections::preview(42, 7)['version'], $html);
        $dom = \Dom\HTMLDocument::createFromString('<!doctype html><html lang="en"><title>Test</title><body>' . $html . '</body></html>', 0, 'UTF-8');
        foreach ($dom->querySelectorAll('select, input:not([type=hidden])') as $control) {
            self::assertNotNull($dom->querySelector('label[for="' . $control->id . '"]'));
        }
    }

    public function test_save_requires_the_matching_nonce_and_an_explicit_value(): void {
        $version = ResultCorrections::preview(42, 7)['version'];
        $form = [
            'event_id' => '42', 'result_id' => '7', 'field' => 'bib', 'reason' => 'Reviewed', 'version' => $version,
            '_wpnonce' => 'pausatf_correct_result_42:7:' . $version, 'runner' => 'A&B+#', 'paged' => '2',
        ];
        foreach ([['_wpnonce' => 'invalid', 'value' => '99'], [], ['value' => ['99']]] as $bad) {
            $_POST = $bad + $form;
            try {
                CorrectionsPage::save();
                self::fail('Expected failure.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString(isset($bad['_wpnonce']) ? 'invalid nonce' : 'outcome=invalid', $error->getMessage());
            }
            self::assertSame('003', $this->rows()[0]['bib']);
            self::assertSame([], ResultCorrections::history(42));
        }
        $_POST = ['value' => ''] + $form;
        try {
            CorrectionsPage::save();
            self::fail('Expected redirect.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('outcome=saved', $error->getMessage());
            self::assertStringContainsString('runner=A%26B%2B%23&paged=2', $error->getMessage());
        }
        self::assertNull($this->rows()[0]['bib']);
        self::assertCount(1, ResultCorrections::history(42));
    }

    public function test_active_corrections_block_delete_all_before_any_tables_are_emptied(): void {
        require_once __DIR__ . '/fixtures/reset-db.php';
        $GLOBALS['wpdb'] = $this->wpdb = new ResetDb($this->db);
        self::assertFalse(ResultCorrections::deletion_blocked());
        self::assertSame('saved', $this->change('club', 'ABC'));
        self::assertSame(['tables' => [], 'post_types' => [], 'blocked' => true], AdminSettings::delete_all_data());
        self::assertSame('saved', $this->change('undo'));
        self::assertFalse(ResultCorrections::deletion_blocked());
    }

    public function test_reset_excludes_corrections_and_replacements_until_post_cleanup_finishes(): void {
        $before = $this->rows();
        $this->wpdb->reset_busy = true;
        self::assertNotSame('saved', $this->change('club', 'Deferred'));
        self::assertSame(0, (new ResultsRepository())->delete_results(42));
        self::assertSame($before, $this->rows());
        self::assertSame([], ResultCorrections::history(42));
        self::assertFalse($this->db->inTransaction());
        $this->wpdb->reset_busy = false;
        self::assertSame('saved', $this->change('club', 'Deferred'));
    }

    public function test_undo_preserves_source_identity_history_and_concurrent_changes(): void {
        $before = $this->rows();
        $version = ResultCorrections::preview(42, 7)['version'];
        self::assertSame('saved', $this->change('club', 'Équipe'));
        self::assertSame([ [42, 'post_meta'], ['pausatf_result_corrected', 42, 7] ], $GLOBALS['notifications']);
        self::assertSame('Équipe', $this->rows()[0]['club']);
        self::assertSame('saved', $this->change('time_display', '100:01:02'));
        self::assertSame(360062, $this->rows()[0]['time_seconds']);
        self::assertNull($this->rows()[0]['pace']);
        self::assertSame('saved', $this->change('bib', '0007', 8));
        self::assertSame('saved', $this->change('undo'));
        self::assertSame('5:19', $this->rows()[0]['pace']);
        self::assertSame('saved', $this->change('undo'));
        self::assertSame($before[0], $this->rows()[0]);
        self::assertSame('0007', $this->rows()[1]['bib']);
        self::assertSame('stale', ResultCorrections::change(42, 7, $version, 'place', '4', 'Stale form'));
        self::assertSame('stale', $this->change('undo'));
        $history = ResultCorrections::history(42);
        self::assertCount(5, $history);
        self::assertSame(17, $history[1]['actor']);
        self::assertSame('Timing review', $history[1]['reason']);
        self::assertSame(2, $history[4]['undo']);
        self::assertSame(1, $history[5]['undo']);
        self::assertSame(0, (new ResultsRepository())->delete_results(42));
        self::assertSame('saved', $this->change('undo', '', 8));
        self::assertSame($before, $this->rows());
        self::assertSame(2, (new ResultsRepository())->delete_results(42));
        self::assertCount(6, ResultCorrections::history(42));
    }

    public function test_rejects_bad_input_and_stale_or_unauthorized_changes(): void {
        $before = $this->rows();
        $version = ResultCorrections::preview(42, 7)['version'];
        foreach ([['id', '4'], ['raw_data', '{}'], ['club', str_repeat('a', 101)], ['bib', '  '],
            ['place', '0'], ['division_place', '65536'], ['undo', '003'], ['time_display', '1:60'],
            ['time_display', '00:00'], ['time_display', '9999999:00:00']] as [$field, $value]) {
            self::assertSame('invalid', $this->change($field, $value), $field);
        }
        self::assertSame('unchanged', $this->change('bib', '003'));
        self::assertSame('unchanged', $this->change('time_display', '16:30'));
        self::assertSame('reason', ResultCorrections::change(42, 7, $version, 'bib', '5', '  '));
        self::assertSame('stale', ResultCorrections::change(42, 8, $version, 'bib', '5', 'Other row'));
        self::assertSame('denied', ResultCorrections::change(43, 7, $version, 'bib', '5', 'Other event'));
        $GLOBALS['manager'] = false;
        self::assertNull(ResultCorrections::preview(42, 7));
        self::assertNull(ResultCorrections::history(42));
        self::assertSame('denied', ResultCorrections::change(42, 7, $version, 'bib', '5', 'Unauthorized'));
        self::assertSame($before, $this->rows());
        self::assertSame([], $GLOBALS['notifications']);
    }

    public function test_failure_never_leaves_an_unlogged_change_or_commits_a_callers_transaction(): void {
        $before = $this->rows();
        foreach (['UPDATE', 'INSERT', 'COMMIT', 'wp_postmeta', 'wp_posts'] as $failure) {
            $this->wpdb->fail = $failure;
            self::assertSame('failed', $this->change('place', '2'), $failure);
            self::assertSame([], ResultCorrections::history(42));
            self::assertSame($before, $this->rows());
        }
        $this->wpdb->fail = '';
        $this->db->beginTransaction();
        self::assertSame('failed', $this->change('bib', '6'));
        self::assertTrue($this->db->inTransaction());
        $this->db->rollBack();
        self::assertSame([], $GLOBALS['notifications']);
    }

    public function test_undo_rejects_changed_source_or_a_different_value_even_from_a_fresh_form(): void {
        self::assertSame('saved', $this->change('bib', '0007'));
        $this->db->exec("UPDATE wp_pausatf_results SET bib = '7' WHERE id = 7");
        self::assertSame('stale', $this->change('undo'));
        $this->db->exec("UPDATE wp_pausatf_results SET bib = '0007', raw_data = 'other' WHERE id = 7");
        self::assertSame('stale', $this->change('undo'));
        self::assertSame('0007', $this->rows()[0]['bib']);
    }

    public function test_damaged_history_blocks_restore_and_deletion(): void {
        self::assertSame('saved', $this->change('place', '2'));
        $version = ResultCorrections::preview(42, 7)['version'];
        $entry = ResultCorrections::history(42)[1];
        $this->db->exec("UPDATE wp_postmeta SET meta_value = REPLACE(meta_value, 'Timing review', 'Unconfirmed')");
        self::assertNull(ResultCorrections::history(42));
        $entry['after'] = [];
        unset($entry['checksum']);
        $entry['checksum'] = hash('sha256', json_encode($entry));
        $this->db->prepare('UPDATE wp_postmeta SET meta_value = ?')->execute([json_encode($entry)]);
        self::assertNull(ResultCorrections::preview(42, 7));
        self::assertSame('failed', ResultCorrections::change(42, 7, $version, 'undo', '', 'Review'));
        self::assertSame(0, (new ResultsRepository())->delete_results(42));
        self::assertSame(2, $this->rows()[0]['place']);
    }

    public function test_history_requires_a_true_inverse_before_replacement(): void {
        self::assertSame('saved', $this->change('division_place', '3'));
        self::assertSame('saved', $this->change('undo'));
        $entry = ResultCorrections::history(42)[2];
        $entry['after']['division_place'] = 5;
        unset($entry['checksum']);
        $entry['checksum'] = hash('sha256', json_encode($entry));
        $this->db->prepare('UPDATE wp_postmeta SET meta_value = ? WHERE meta_id = 2')->execute([json_encode($entry)]);
        self::assertNull(ResultCorrections::history(42));
        self::assertSame(0, (new ResultsRepository())->delete_results(42));
        self::assertCount(2, $this->rows());
    }
}
