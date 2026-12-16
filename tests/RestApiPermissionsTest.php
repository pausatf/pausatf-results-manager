<?php

declare(strict_types=1);

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\RestAPI;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RestApiPermissionsTest extends TestCase {
    private RestAPI $api;

    protected function setUp(): void {
        require_once __DIR__ . '/fixtures/rest-permissions.php';
        require_once dirname(__DIR__) . '/public/class-rest-api.php';
        $this->api = RestAPI::instance();
        $this->api->register_routes();
    }

    public function test_import_routes_require_manage_options(): void {
        foreach (['/import', '/events/import'] as $route) {
            $permission = $GLOBALS['rest_permission_routes'][$route]['permission_callback'];
            self::assertSame([$this->api, 'can_import'], $permission);

            $GLOBALS['rest_permission_capabilities'] = [];
            self::assertFalse(($permission[0])->{$permission[1]}());

            $GLOBALS['rest_permission_capabilities'] = ['manage_options'];
            self::assertTrue(($permission[0])->{$permission[1]}());
        }
    }

    public function test_public_read_routes_remain_public(): void {
        foreach ([
            '/events/(?P<id>\d+)/results',
            '/athletes/search',
            '/athletes/(?P<name>.+)/results',
            '/leaderboard',
            '/divisions',
            '/seasons',
        ] as $route) {
            self::assertSame('__return_true', $GLOBALS['rest_permission_routes'][$route]['permission_callback']);
        }
    }
}
