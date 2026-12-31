<?php
/** Uninstall leaves no usable secret, role or one-sided claim behind. */

namespace {
    if (!function_exists('get_role')) {
        function get_role($role) {
            return null;
        }
    }
}

namespace PAUSATF\Results\Tests {

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class UninstallTest extends TestCase {
    public function test_secrets_roles_and_both_sides_of_a_claim_are_removed(): void {
        require __DIR__ . '/fixtures/uninstall-wordpress.php';
        define('WP_UNINSTALL_PLUGIN', true);
        $GLOBALS['pausatf_test_options']['pausatf_results_schema'] = 1;

        require __DIR__ . '/../uninstall.php';

        self::assertSame(["UPDATE `wp_pausatf_webhooks` SET secret = '', is_active = 0"], $GLOBALS['wpdb']->queries);
        self::assertContains(['post', '_pausatf_claimed_by'], $GLOBALS['deleted_meta']);
        self::assertContains(['user', '_pausatf_athlete_id'], $GLOBALS['deleted_meta']);
        self::assertArrayNotHasKey('pausatf_results_schema', $GLOBALS['pausatf_test_options']);
        self::assertSame(['race_director'], $GLOBALS['removed_roles']);
    }
}
}
