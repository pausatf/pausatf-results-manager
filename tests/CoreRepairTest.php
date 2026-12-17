<?php
namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Admin\AdminSettings;
use PAUSATF\Results\ListedSex;
use PAUSATF\Results\Plugin;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CoreRepairTest extends TestCase
{
    protected function setUp(): void
    {
        require __DIR__ . '/fixtures/core-repair.php';
        $_POST['_wpnonce'] = wp_create_nonce('pausatf_ajax');
    }

    private function repair(): string
    {
        try {
            AdminSettings::ajax_repair_tables();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        self::fail('Expected a JSON response.');
    }

    public function testRepairRecreatesMissingTablesDespiteCurrentVersionFlag(): void
    {
        global $wpdb;
        $GLOBALS['pausatf_test_options'][ListedSex::SCHEMA_OPTION] = ListedSex::SCHEMA_VERSION;
        self::assertSame('success', $this->repair());
        self::assertContains('sex', $wpdb->tables['wp_7_pausatf_results']);
        self::assertContains('sex_listed', $wpdb->tables['wp_7_pausatf_results']);
        foreach (['parser', 'updated_at', 'event_id'] as $field) {
            self::assertContains($field, $wpdb->tables['wp_7_pausatf_imports']);
        }
        $tables = $wpdb->tables;
        self::assertSame('success', $this->repair());
        self::assertSame($tables, $wpdb->tables);
    }

    public function testFailedColumnCreationDoesNotAdvanceUpgradeOrReportSuccess(): void
    {
        global $wpdb;
        foreach (['sex_listed', 'event_id'] as $missing) {
            $wpdb->missing = $missing;
            Plugin::instance()->maybe_upgrade();
            self::assertFalse(ListedSex::schema_ready());
            self::assertFalse(get_option('pausatf_results_version'));
            self::assertStringContainsString('Could not verify', $this->repair());
        }
        $wpdb->missing = '';
        Plugin::instance()->maybe_upgrade();
        self::assertTrue(ListedSex::schema_ready());
        self::assertSame(PAUSATF_RESULTS_VERSION, get_option('pausatf_results_version'));
    }

    public function testFailedRepairInvalidatesStaleFlagAndNextAdminVisitRetries(): void
    {
        global $wpdb;
        $GLOBALS['pausatf_test_options'][ListedSex::SCHEMA_OPTION] = ListedSex::SCHEMA_VERSION;
        $GLOBALS['pausatf_test_options']['pausatf_results_version'] = PAUSATF_RESULTS_VERSION;
        $wpdb->missing = 'sex_listed';
        self::assertStringContainsString('Could not verify', $this->repair());
        self::assertFalse(ListedSex::schema_ready());
        $wpdb->missing = '';
        Plugin::instance()->maybe_upgrade();
        self::assertTrue(ListedSex::schema_ready());
        self::assertContains('sex_listed', $wpdb->tables['wp_7_pausatf_results']);
    }

    public function testRepairNeedsBothNonceAndCapability(): void
    {
        global $wpdb;
        $GLOBALS['settings_admin'] = false;
        self::assertSame('Permission denied.', $this->repair());
        $GLOBALS['settings_admin'] = true;
        $_POST['_wpnonce'] = 'invalid';
        self::assertSame('Security check failed.', $this->repair());
        self::assertSame([], $wpdb->tables);
    }

    public function testEveryAdminAjaxMutationRejectsNonAdministratorsBeforeRunning(): void
    {
        global $wpdb;
        $GLOBALS['settings_admin'] = false;
        $_SERVER['REQUEST_METHOD'] = 'POST';

        foreach ([
            'ajax_bulk_create_athletes',
            'ajax_reparse_all',
            'ajax_scan_records',
            'ajax_regenerate_rankings',
            'ajax_repair_tables',
            'ajax_clear_cache',
            'ajax_delete_all',
        ] as $action) {
            try {
                AdminSettings::$action();
                self::fail($action . ' must reject users without manage_options.');
            } catch (\RuntimeException $error) {
                self::assertSame('Permission denied.', $error->getMessage(), $action);
            }
        }

        self::assertSame([], $wpdb->tables);
        self::assertSame([], $GLOBALS['pausatf_test_options']);
    }
}
