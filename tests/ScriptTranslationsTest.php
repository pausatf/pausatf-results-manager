<?php
/** Strings rendered by scripts are supplied through WordPress's translation API. */

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\FrontendDisplay;
use PAUSATF\Results\Plugin;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ScriptTranslationsTest extends TestCase {
    public function test_frontend_configuration_supplies_translated_search_and_status_messages(): void {
        require __DIR__ . '/fixtures/script-translations.php';
        defined('PAUSATF_RESULTS_URL') || define('PAUSATF_RESULTS_URL', '/plugin/');
        defined('PAUSATF_RESULTS_VERSION') || define('PAUSATF_RESULTS_VERSION', 'test');
        require_once __DIR__ . '/../public/class-frontend-display.php';
        $display = (new \ReflectionClass(FrontendDisplay::class))->newInstanceWithoutConstructor();
        $display->enqueue_assets();

        $messages = $GLOBALS['pausatf_localized_scripts']['pausatfFrontend'];
        self::assertSame('Could not refresh results. Please try again.', $messages['filterError']);
        self::assertSame('No athletes found.', $messages['searchMessages']['empty']);
        self::assertSame('Events: %s', $messages['searchMessages']['eventsCount']);
        self::assertSame('Link copied!', $messages['copiedLink']);
    }

    public function test_admin_configuration_supplies_translated_file_preview_labels(): void {
        require __DIR__ . '/fixtures/script-translations.php';
        defined('ABSPATH') || define('ABSPATH', '/wordpress/');
        require_once __DIR__ . '/../pausatf-results.php';
        $plugin = (new \ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
        $plugin->admin_assets('toplevel_page_pausatf-results');

        $messages = $GLOBALS['pausatf_localized_scripts']['pausatfResults'];
        self::assertSame('Selected: %1$s (%2$s)', $messages['selectedFile']);
        self::assertSame(['Bytes', 'KB', 'MB', 'GB'], $messages['fileSizeUnits']);
    }
}
