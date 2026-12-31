<?php
/** PAUSATF Site's discipline and series registrations must survive RM's init. */

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Plugin;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SharedTaxonomyTest extends TestCase {
    protected function setUp(): void {
        require_once __DIR__ . '/fixtures/taxonomy-wordpress.php';
        require_once __DIR__ . '/../pausatf-results.php';
    }

    private function register(): void {
        $plugin = (new \ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
        (new \ReflectionMethod(Plugin::class, 'register_taxonomies'))->invoke($plugin);
    }

    public function test_registered_taxonomies_keep_their_arguments_and_gain_the_event_type(): void {
        $site = ['object_type' => ['pausatf_result'], 'args' => ['hierarchical' => false, 'rewrite' => ['slug' => 'sport']]];
        $GLOBALS['taxonomies'] = ['pausatf_discipline' => $site, 'pausatf_series' => $site];

        $this->register();

        foreach (['pausatf_discipline', 'pausatf_series'] as $taxonomy) {
            self::assertSame($site['args'], $GLOBALS['taxonomies'][$taxonomy]['args']);
            self::assertSame(['pausatf_result', 'pausatf_event'], $GLOBALS['taxonomies'][$taxonomy]['object_type']);
        }
    }

    public function test_missing_taxonomies_are_registered_for_events(): void {
        $GLOBALS['taxonomies'] = [];

        $this->register();

        self::assertSame(['pausatf_event'], $GLOBALS['taxonomies']['pausatf_discipline']['object_type']);
        self::assertSame(['pausatf_event'], $GLOBALS['taxonomies']['pausatf_series']['object_type']);
    }
}
