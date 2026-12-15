<?php

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\GrandPrix;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class FeatureHooksTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSharedListenersUseTheCurrentBlogWithoutAddingHooks(): void
    {
        global $wpdb;
        $wpdb = new class {
            public string $prefix = 'wp_';
            public array $queries = [];

            public function prepare(string $sql, ...$args): string {
                return $sql;
            }

            public function get_row(string $sql, $output = null): ?array {
                $this->queries[] = $sql;
                return null;
            }
        };

        require_once __DIR__ . '/../includes/class-grand-prix.php';
        require_once __DIR__ . '/../includes/class-webhooks.php';
        $hooks = $GLOBALS['pausatf_test_hooks'];
        $deliver = $hooks['pausatf_deliver_webhook'][0][0];
        self::assertSame($hooks['pausatf_new_record'][0][0][0], $deliver[0]);
        self::assertCount(2, $hooks['pausatf_results_imported']);

        foreach (['wp_', 'wp_2_'] as $prefix) {
            $wpdb->prefix = $prefix;
            $wpdb->queries = [];
            self::assertNull(GrandPrix::instance()->get_series(1));
            self::assertFalse($deliver(1));
            self::assertStringContainsString("FROM {$prefix}pausatf_grand_prix_series ", $wpdb->queries[0]);
            self::assertStringContainsString("FROM {$prefix}pausatf_webhook_logs ", $wpdb->queries[1]);
            self::assertStringContainsString("JOIN {$prefix}pausatf_webhooks ", $wpdb->queries[1]);
        }
        self::assertSame($hooks, $GLOBALS['pausatf_test_hooks']);
    }
}
