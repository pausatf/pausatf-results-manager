<?php
/** [pausatf_results] belongs to PAUSATF Site when it has registered the tag. */

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Shortcodes;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ResultsShortcodeTagsTest extends TestCase {
    protected function setUp(): void {
        require_once __DIR__ . '/fixtures/shortcode-registry.php';
    }

    public function test_an_existing_results_tag_is_left_alone(): void {
        $GLOBALS['shortcodes'] = ['pausatf_results' => 'pausatf_results_shortcode'];

        require_once __DIR__ . '/../public/class-shortcodes.php';

        self::assertSame('pausatf_results_shortcode', $GLOBALS['shortcodes']['pausatf_results']);
        self::assertSame([Shortcodes::instance(), 'render_results'], $GLOBALS['shortcodes']['pausatf_event_results']);
    }

    public function test_both_tags_render_results_when_the_name_is_free(): void {
        $GLOBALS['shortcodes'] = [];

        require_once __DIR__ . '/../public/class-shortcodes.php';

        $handler = [Shortcodes::instance(), 'render_results'];
        self::assertSame($handler, $GLOBALS['shortcodes']['pausatf_results']);
        self::assertSame($handler, $GLOBALS['shortcodes']['pausatf_event_results']);
    }
}
