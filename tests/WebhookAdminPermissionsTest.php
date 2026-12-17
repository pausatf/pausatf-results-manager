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

    if (!function_exists('check_admin_referer')) {
        function check_admin_referer($action = -1, $query_arg = '_wpnonce') {
            $GLOBALS['webhook_test_nonce'] = [$action, $query_arg];
            throw new \RuntimeException('nonce checked');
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
            unset($GLOBALS['webhook_test_capabilities'], $GLOBALS['webhook_test_nonce'], $_SERVER['REQUEST_METHOD'], $_POST);
        }

        public function test_non_administrator_cannot_save_a_webhook(): void {
            $this->assertManageOptionsRequired(static fn() => (new Webhooks())->save_admin_webhook());
        }

        public function test_non_administrator_cannot_toggle_a_webhook(): void {
            $_POST['webhook_id'] = '12';
            $this->assertManageOptionsRequired(static fn() => (new Webhooks())->toggle_admin_webhook());
        }

        public function test_save_uses_its_unique_nonce_field(): void {
            $GLOBALS['webhook_test_capabilities']['manage_options'] = true;

            try {
                (new Webhooks())->save_admin_webhook();
                self::fail('The save handler must verify its nonce.');
            } catch (\RuntimeException $error) {
                self::assertSame('nonce checked', $error->getMessage());
                self::assertSame(['pausatf_save_webhook', 'pausatf_save_webhook_nonce'], $GLOBALS['webhook_test_nonce']);
            }
        }

        public function test_toggle_uses_its_webhook_specific_nonce_field(): void {
            $GLOBALS['webhook_test_capabilities']['manage_options'] = true;
            $_POST['webhook_id'] = '12';

            try {
                (new Webhooks())->toggle_admin_webhook();
                self::fail('The toggle handler must verify its nonce.');
            } catch (\RuntimeException $error) {
                self::assertSame('nonce checked', $error->getMessage());
                self::assertSame(['pausatf_toggle_webhook_12', 'pausatf_toggle_webhook_nonce_12'], $GLOBALS['webhook_test_nonce']);
            }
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
