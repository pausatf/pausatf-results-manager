<?php
/**
 * Unit tests for the unified JetpackShell admin masthead, tab scoping, and asset hooks.
 *
 * @package PAUSATF\Results\Tests
 */

declare(strict_types=1);

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\FeatureManager;
use PAUSATF\Results\JetpackShell;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class JetpackShellAdminTest extends TestCase
{
    public function test_is_shell_hook_matches_all_eight_admin_screens_and_rejects_unrelated_hooks(): void
    {
        require_once __DIR__ . '/fixtures/integration-settings.php';
        require_once __DIR__ . '/../includes/class-jetpack-shell.php';

        self::assertTrue(JetpackShell::is_shell_hook('toplevel_page_pausatf-results'));
        self::assertTrue(JetpackShell::is_shell_hook('toplevel_page_pausatf-rd-portal'));
        self::assertTrue(JetpackShell::is_shell_hook('pausatf-results_page_pausatf-results-import'));
        self::assertTrue(JetpackShell::is_shell_hook('pausatf-results_page_pausatf-results-settings'));
        self::assertTrue(JetpackShell::is_shell_hook('pausatf-results_page_pausatf-results-corrections'));
        self::assertTrue(JetpackShell::is_shell_hook('pausatf-results_page_pausatf-results-semantic'));
        self::assertTrue(JetpackShell::is_shell_hook('pausatf-results_page_pausatf-archive-review'));
        self::assertTrue(JetpackShell::is_shell_hook('pausatf-results_page_pausatf-rd-portal'));
        self::assertTrue(JetpackShell::is_shell_hook('pausatf-results_page_pausatf-webhooks'));

        self::assertFalse(JetpackShell::is_shell_hook('edit.php'));
        self::assertFalse(JetpackShell::is_shell_hook('toplevel_page_pausatf-site'));
    }

    public function test_open_page_and_close_page_render_masthead_chips_and_active_tab(): void
    {
        require_once __DIR__ . '/fixtures/integration-settings.php';
        require_once __DIR__ . '/../includes/class-jetpack-shell.php';

        FeatureManager::enable_feature('webhooks');
        ob_start();
        JetpackShell::open_page(
            'pausatf-webhooks',
            'Webhooks',
            'Signed HTTP event notifications',
            'pausatf-webhooks'
        );
        echo '<p>Webhook table</p>';
        JetpackShell::close_page();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('class="wrap pausatf-jp-shell pausatf-webhooks"', $html);
        self::assertStringContainsString('<h1>Webhooks</h1>', $html);
        self::assertStringContainsString('Signed HTTP event notifications', $html);
        self::assertStringContainsString('features active', $html);
        self::assertStringContainsString('aria-current="page"', $html);
        self::assertStringContainsString('class="wp-header-end"', $html);
    }

    public function test_race_director_without_edit_posts_or_manage_options_only_sees_rd_portal_controls(): void
    {
        eval('namespace { function menu_page_url(string $slug, bool $display = true): string { return "https://example.test/wp-admin/admin.php?page=" . $slug; } }');
        require_once __DIR__ . '/fixtures/director-wordpress.php';
        require_once __DIR__ . '/../includes/class-jetpack-shell.php';

        $GLOBALS['access'] = [
            'pausatf_race_director' => true,
            'upload_files' => true,
            'edit_posts' => false,
            'manage_options' => false,
        ];

        ob_start();
        JetpackShell::open_page('pausatf-rd-portal', 'Race Director Portal');
        JetpackShell::close_page();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('Race Director Portal', $html);
        self::assertStringContainsString('aria-current="page"', $html);
        self::assertStringNotContainsString('features active', $html);
        self::assertStringNotContainsString('Editor Start', $html);
        self::assertStringNotContainsString('Business Hub', $html);
        self::assertStringNotContainsString('pausatf-results-settings', $html);
        self::assertStringNotContainsString('pausatf-results-import', $html);
    }
}
