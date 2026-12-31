<?php

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\Integrations\StravaSync;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class StravaOAuthTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/strava-wordpress.php';
        $_GET = [];
        $_POST = [];
    }

    public function testCallbackIsOnlyRegisteredForAuthenticatedRequests(): void
    {
        // Loading the file is all an admin-ajax request does before the action fires.
        self::assertTrue(class_exists(StravaSync::class));
        self::assertArrayHasKey('wp_ajax_pausatf_strava_callback', $GLOBALS['pausatf_test_hooks']);
        self::assertArrayNotHasKey('wp_ajax_nopriv_pausatf_strava_callback', $GLOBALS['pausatf_test_hooks']);
    }

    public function testLoggedOutCallbackDoesNotExchangeAuthorizationCode(): void
    {
        $GLOBALS['strava_user_id'] = 0;
        $_GET = ['code' => 'attacker-code', 'state' => 'attacker-state'];

        try {
            (new StravaSync())->handle_oauth_callback();
            self::fail('Expected the logged-out callback to be rejected.');
        } catch (\StravaWpDie $error) {
            self::assertSame(403, $error->getCode());
        }

        self::assertSame([], $GLOBALS['strava_http_requests']);
    }

    public function testMissingOrInvalidStateDoesNotExchangeAuthorizationCode(): void
    {
        foreach ([
            ['code' => 'attacker-code'],
            ['code' => 'attacker-code', 'state' => 'attacker-state'],
            ['code' => 'attacker-code', 'state' => wp_create_nonce('pausatf_strava_41')],
            ['code' => 'attacker-code', 'state' => ['malformed']],
            ['code' => ['malformed'], 'state' => wp_create_nonce('pausatf_strava_42')],
            ['code' => '', 'state' => wp_create_nonce('pausatf_strava_42')],
        ] as $query) {
            $_GET = $query;

            try {
                (new StravaSync())->handle_oauth_callback();
                self::fail('Expected an invalid callback to be rejected.');
            } catch (\StravaWpDie $error) {
                self::assertSame(403, $error->getCode());
            }
        }

        self::assertSame([], $GLOBALS['strava_http_requests']);
    }

    public function testValidStateReachesTheTokenEndpoint(): void
    {
        $GLOBALS['strava_stop_at_http'] = true;
        $_GET = [
            'code' => 'valid-code',
            'state' => wp_create_nonce('pausatf_strava_42'),
        ];

        try {
            (new StravaSync())->handle_oauth_callback();
            self::fail('Expected the valid callback to reach the token endpoint.');
        } catch (\StravaTokenExchangeStarted) {
        }

        self::assertCount(1, $GLOBALS['strava_http_requests']);
        self::assertSame('https://www.strava.com/oauth/token', $GLOBALS['strava_http_requests'][0][0]);
        self::assertSame('valid-code', $GLOBALS['strava_http_requests'][0][1]['body']['code']);
    }
}
