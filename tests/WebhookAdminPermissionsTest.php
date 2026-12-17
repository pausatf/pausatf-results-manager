<?php

declare(strict_types=1);

namespace {
    if (!function_exists('current_user_can')) {
        function current_user_can($capability, ...$args) {
            return $GLOBALS['webhook_test_capabilities'][$capability] ?? false;
        }
    }

    if (!function_exists('esc_html__')) {
        function esc_html__($text, $domain = 'default') {
            return esc_html(__($text, $domain));
        }
    }

    if (!function_exists('wp_die')) {
        function wp_die($message = '', $title = '', $args = []) {
            throw new \RuntimeException((string) $message, (int) ($args['response'] ?? 0));
        }
    }
}

namespace PAUSATF\Results\Tests {
    use PAUSATF\Results\Webhooks;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class WebhookAdminPermissionsTest extends TestCase {
        protected function setUp(): void {
            $GLOBALS['webhook_test_capabilities'] = ['manage_options' => false];
            $_SERVER['REQUEST_METHOD'] = 'POST';
            require_once dirname(__DIR__) . '/includes/class-webhooks.php';
        }

        protected function tearDown(): void {
            unset($GLOBALS['webhook_test_capabilities'], $_SERVER['REQUEST_METHOD'], $_POST);
        }

        public function test_non_administrator_cannot_save_a_webhook(): void {
            $this->assertManageOptionsRequired(static fn() => (new Webhooks())->save_admin_webhook());
        }

        public function test_non_administrator_cannot_toggle_a_webhook(): void {
            $_POST['webhook_id'] = '12';
            $this->assertManageOptionsRequired(static fn() => (new Webhooks())->toggle_admin_webhook());
        }

        private function assertManageOptionsRequired(callable $action): void {
            try {
                $action();
                self::fail('The webhook handler must reject users without manage_options.');
            } catch (\RuntimeException $error) {
                self::assertSame(403, $error->getCode());
                self::assertSame('You cannot manage webhooks.', $error->getMessage());
            }
        }
    }
}
