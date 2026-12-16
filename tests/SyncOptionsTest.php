<?php

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Admin\AdminSettings;
use PAUSATF\Results\SyncScheduler;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SyncOptionsTest extends TestCase
{
    private const HOOK = 'pausatf_results_sync';

    protected function setUp(): void
    {
        require __DIR__ . '/fixtures/sync-options.php';
    }

    private function form(): array
    {
        return [
            'pausatf_save_settings' => '',
            '_wpnonce' => wp_create_nonce('pausatf_settings'),
            'min_events' => '20',
            'sync_enabled' => '1',
            'sync_frequency' => 'weekly',
            'auto_create_athletes' => '1',
        ];
    }

    public function testFirstEnableAndRepeatedSavesPreserveTheDueTime(): void
    {
        $form = $this->form();
        $html = render_results_admin('general', $form);
        self::assertStringContainsString('role="status"', $html);
        self::assertSame(20, get_option('pausatf_min_events_for_athlete'));
        self::assertSame(1, get_option('pausatf_auto_create_athletes'));
        self::assertSame(['weekly'], $GLOBALS['sync_writes']);
        self::assertSame('weekly', wp_get_scheduled_event(self::HOOK)->schedule);

        $due = time() + 500;
        wp_clear_scheduled_hook(self::HOOK);
        wp_schedule_event($due, 'weekly', self::HOOK);
        $GLOBALS['sync_writes'] = [];
        self::assertSame('success', AdminSettings::save_general($form)['type']);
        self::assertSame($due, wp_get_scheduled_event(self::HOOK)->timestamp);
        self::assertSame([], $GLOBALS['sync_writes']);

        $form['sync_frequency'] = 'twicedaily';
        $form['min_events'] = '1';
        self::assertSame('success', AdminSettings::save_general($form)['type']);
        self::assertSame(1, get_option('pausatf_min_events_for_athlete'));
        self::assertSame('twicedaily', wp_get_scheduled_event(self::HOOK)->schedule);
        self::assertCount(1, $GLOBALS['sync_events'][self::HOOK]);
        self::assertSame(['twicedaily'], $GLOBALS['sync_writes']);

        unset($form['sync_enabled'], $form['auto_create_athletes']);
        $form['sync_frequency'] = 'daily';
        self::assertSame('success', AdminSettings::save_general($form)['type']);
        self::assertFalse(wp_get_scheduled_event(self::HOOK));
        self::assertSame(0, get_option('pausatf_auto_create_athletes'));
        self::assertSame(['twicedaily'], $GLOBALS['sync_writes']);
        self::assertStringContainsString('Automatic sync is disabled.', render_import_screen());
    }

    public function testDirectOptionHooksAndRecoveryOnUnchangedSave(): void
    {
        update_option('pausatf_sync_enabled', 1);
        self::assertSame('daily', wp_get_scheduled_event(self::HOOK)->schedule);
        update_option('pausatf_sync_frequency', 'hourly');
        self::assertSame('hourly', wp_get_scheduled_event(self::HOOK)->schedule);
        update_option('pausatf_sync_frequency', 'weekly');
        self::assertSame('weekly', wp_get_scheduled_event(self::HOOK)->schedule);
        self::assertCount(1, $GLOBALS['sync_events'][self::HOOK]);
        wp_clear_scheduled_hook(self::HOOK);
        self::assertStringContainsString('Check WP-Cron', render_import_screen());
        self::assertSame('success', AdminSettings::save_general($this->form())['type']);
        self::assertSame('weekly', wp_get_scheduled_event(self::HOOK)->schedule);
        self::assertStringContainsString('Next scheduled sync: Site local time', render_import_screen());
    }

    public function testDuplicateSchedulesKeepTheFirstMatchingDueTime(): void
    {
        $GLOBALS['pausatf_test_options']['pausatf_sync_enabled'] = 1;
        $first = time() + 600;
        foreach ([$first - 60, $first, $first + 60, $first + 120] as $time) {
            wp_schedule_event($time, $time < $first ? 'weekly' : 'daily', self::HOOK);
            $GLOBALS['pausatf_test_options']['cron'][$time][self::HOOK] = [];
        }
        wp_schedule_event($first + 60, 'daily', 'other_hook');
        wp_schedule_event($first + 60, 'weekly', self::HOOK, [42]);
        self::assertTrue(SyncScheduler::reconcile_schedule());
        self::assertSame([$first], array_keys($GLOBALS['sync_events'][self::HOOK]));
        self::assertSame($first + 60, wp_get_scheduled_event('other_hook')->timestamp);
        self::assertSame('weekly', wp_get_scheduled_event(self::HOOK, [42], $first + 60)->schedule);
    }

    public function testMalformedOrUnauthorisedFormWritesNothing(): void
    {
        $form = $this->form();
        foreach (['0', '21', '-1', '1.5', '1e1', '7x', "1\n", [], null] as $bad) {
            $html = render_results_admin('general', ['min_events' => $bad] + $form);
            self::assertStringContainsString('role="alert"', $html);
            self::assertStringContainsString('aria-describedby="minimum-help pausatf-general-notice"', $html);
        }
        foreach ([
            ['_wpnonce' => []], ['_wpnonce' => 'expired'], ['sync_enabled' => '0'], ['auto_create_athletes' => []],
            ['sync_frequency' => 'minutely'], ['sync_frequency' => []], ['sync_frequency' => null],
        ] as $bad) {
            self::assertSame('error', AdminSettings::save_general($bad + $form)['type']);
        }
        $GLOBALS['settings_admin'] = false;
        self::assertSame('error', AdminSettings::save_general($form)['type']);
        self::assertSame([], $GLOBALS['settings_writes']);
        self::assertSame([], $GLOBALS['sync_writes']);
    }

    public function testSchedulingFailuresKeepThePriorJobAndTellTheAdministrator(): void
    {
        $GLOBALS['pausatf_test_options'] = ['pausatf_sync_enabled' => 1, 'pausatf_sync_frequency' => 'daily'];
        $due = time() + 2000;
        wp_schedule_event($due, 'daily', self::HOOK);
        foreach (['reject_schedule', 'ignore_schedule', 'reject_removal'] as $failure) {
            $GLOBALS[$failure] = $due;
            $html = render_results_admin('general', $this->form());
            self::assertStringContainsString('could not update the sync schedule', $html);
            self::assertSame($due, wp_get_scheduled_event(self::HOOK)->timestamp);
            self::assertCount(1, $GLOBALS['sync_events'][self::HOOK]);
            unset($GLOBALS[$failure]);
        }

        self::assertSame('success', AdminSettings::save_general($this->form())['type']);
        self::assertSame('weekly', wp_get_scheduled_event(self::HOOK)->schedule);
        $GLOBALS['reject_clear'] = true;
        $form = $this->form();
        unset($form['sync_enabled']);
        self::assertSame('error', AdminSettings::save_general($form)['type']);
        self::assertSame(0, get_option('pausatf_sync_enabled'));
        unset($GLOBALS['reject_clear']);
        self::assertSame('success', AdminSettings::save_general($form)['type']);
        self::assertFalse(wp_get_scheduled_event(self::HOOK));
    }

    public function testStorageFailureCannotEnableAtAnUnintendedInterval(): void
    {
        $GLOBALS['settings_fail'] = 'pausatf_sync_frequency';
        self::assertSame('error', AdminSettings::save_general($this->form())['type']);
        self::assertFalse(get_option('pausatf_sync_enabled'));
        self::assertFalse(wp_get_scheduled_event(self::HOOK));
    }

    public function testBatchQueueChecksYearPermissionDuplicatesAndStorage(): void
    {
        $form = ['_wpnonce' => wp_create_nonce('pausatf_import'), 'pausatf_batch_import' => '', 'batch_year' => '2029'];
        foreach (['1993', '2030', '2004abc', [], null] as $year) {
            self::assertStringContainsString('Select a listed year', render_import_screen(['batch_year' => $year] + $form));
        }
        self::assertStringContainsString('Could not verify', render_import_screen(['_wpnonce' => []] + $form));
        $GLOBALS['reject_schedule'] = true;
        self::assertStringContainsString('could not queue', render_import_screen($form));
        self::assertSame([], $GLOBALS['batch_jobs']);
        unset($GLOBALS['reject_schedule']);
        self::assertStringContainsString('queued for year 2029', render_import_screen($form));
        self::assertStringContainsString('already queued', render_import_screen($form));
        self::assertStringContainsString('queued for year 1994', render_import_screen(['batch_year' => '1994'] + $form));
        self::assertSame([2029, 1994], array_keys($GLOBALS['batch_jobs']['pausatf_batch_import']));
        $GLOBALS['settings_admin'] = false;
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(403);
        render_import_screen($form);
    }
}
