<?php

namespace PAUSATF\Results\Tests;

use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class IntegrationSettingsTest extends TestCase
{
    private const PROVIDERS = [
        'runsignup_integration' => ['runsignup_api_key', 'runsignup_api_secret'],
        'athlinks_integration' => ['athlinks_api_key'],
        'usatf_verification' => ['usatf_api_key', 'usatf_api_secret'],
        'strava_sync' => ['strava_client_id', 'strava_client_secret'],
    ];

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/integration-settings.php';
        // As a site whose own code calls the other providers.
        $GLOBALS['pausatf_test_filters']['pausatf_results_integration_settings'] = static fn() => array_keys(self::PROVIDERS);
        $GLOBALS['pausatf_test_options']['pausatf_features'] = ['runsignup_integration' => true];
        foreach (self::PROVIDERS as $fields) {
            foreach ($fields as $field) {
                $GLOBALS['pausatf_test_options']['pausatf_' . $field] = bin2hex(random_bytes(16));
            }
        }
    }

    private function form(): array
    {
        $document = HTMLDocument::createFromString('<!doctype html>' . render_integration_settings(), LIBXML_NOERROR);
        $data = ['pausatf_save_integrations' => ''];
        foreach ($document->querySelectorAll('input[type=hidden]') as $input) {
            $data[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        parse_str(http_build_query($data), $post);
        return $post;
    }

    public function testTabLinksAndRefererKeepTheSettingsPage(): void
    {
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=pausatf-results-settings&tab=integrations';
        $doc = HTMLDocument::createFromString('<!doctype html>' . render_integration_settings(), LIBXML_NOERROR);
        $tabs = $doc->querySelectorAll('nav a');
        self::assertCount(4, $tabs);
        foreach ($tabs as $link) {
            parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $args);
            self::assertSame('pausatf-results-settings', $args['page'] ?? null);
            self::assertSame(strtolower(trim($link->textContent)), $args['tab']);
        }
        self::assertSame($_SERVER['REQUEST_URI'], $this->form()['_wp_http_referer']);
    }

    public function testEachProviderRendersAndUpdatesOnlyItsOwnSettings(): void
    {
        foreach (self::PROVIDERS as $id => $fields) {
            $enabled = array_fill_keys(array_keys(self::PROVIDERS), false);
            $enabled[$id] = true;
            $GLOBALS['pausatf_test_options']['pausatf_features'] = $enabled;
            $html = render_integration_settings();
            $doc = HTMLDocument::createFromString('<!doctype html>' . $html, LIBXML_NOERROR);
            self::assertCount(count($fields), $doc->querySelectorAll('input[type=password]'));
            self::assertNotNull($doc->querySelector('nav a[aria-current=page]'));
            if ($id === 'strava_sync') {
                self::assertStringContainsString(admin_url('admin-ajax.php?action=pausatf_strava_callback'), $html);
            }
            $expected = $GLOBALS['pausatf_test_options'];
            $post = $this->form();
            foreach (self::PROVIDERS as $provider => $names) {
                foreach ($names as $name) {
                    self::assertFalse(str_contains($html, $expected['pausatf_' . $name]));
                    $post[$name] = bin2hex(random_bytes(8)) . "%21+/'\\=";
                    if ($provider !== $id) {
                        self::assertNull($doc->getElementById($name));
                        continue;
                    }
                    $expected['pausatf_' . $name] = $post[$name];
                    $input = $doc->getElementById($name);
                    self::assertSame('new-password', $input->getAttribute('autocomplete'));
                    self::assertFalse($input->hasAttribute('value'));
                    self::assertNotNull($doc->querySelector('label[for="' . $name . '"]'));
                    foreach (explode(' ', $input->getAttribute('aria-describedby')) as $description) {
                        self::assertNotNull($doc->getElementById($description));
                    }
                }
            }
            $post['pausatf_remove']['nonexistent'] = '1';
            $response = render_integration_settings($post);
            self::assertStringContainsString('Integration settings saved.', $response);
            self::assertTrue($expected === $GLOBALS['pausatf_test_options']);
        }
    }

    public function testOnlyProvidersThatRunByThemselvesAskForKeys(): void
    {
        unset($GLOBALS['pausatf_test_filters']['pausatf_results_integration_settings']);
        $GLOBALS['pausatf_test_options']['pausatf_features'] = array_fill_keys(array_keys(self::PROVIDERS), true);
        self::assertSame(['strava_sync'], array_keys(\PAUSATF\Results\Admin\AdminSettings::integration_groups()));
    }

    public function testAllProvidersShareOneValidationPass(): void
    {
        $GLOBALS['pausatf_test_options']['pausatf_features'] = array_fill_keys(array_keys(self::PROVIDERS), true);
        $expected = $GLOBALS['pausatf_test_options'];
        $post = $this->form();
        self::assertCount(4, $post['pausatf_revision']);
        foreach (self::PROVIDERS as $fields) {
            $post[$fields[0]] = bin2hex(random_bytes(8));
        }

        $invalid = ['strava_client_secret' => []] + $post;
        self::assertStringContainsString('role="alert"', render_integration_settings($invalid));
        self::assertSame([], $GLOBALS['settings_writes']);
        self::assertTrue($expected === $GLOBALS['pausatf_test_options']);

        foreach (self::PROVIDERS as $fields) {
            $expected['pausatf_' . $fields[0]] = $post[$fields[0]];
        }
        self::assertStringContainsString('Integration settings saved.', render_integration_settings($post));
        self::assertCount(4, $GLOBALS['settings_writes']);
        self::assertTrue($expected === $GLOBALS['pausatf_test_options']);
    }

    public function testBlankOmittedDisabledAndRemovedValuesAreDistinct(): void
    {
        $before = $GLOBALS['pausatf_test_options'];
        $post = $this->form();
        $post['runsignup_api_key'] = '  ';
        $post['pausatf_remove']['usatf_api_key'] = '1';
        self::assertStringContainsString('No integration settings changed.', render_integration_settings($post));
        self::assertTrue($before === $GLOBALS['pausatf_test_options']);
        self::assertSame([], $GLOBALS['settings_writes']);
        $post['pausatf_remove']['runsignup_api_secret'] = '1';
        $response = render_integration_settings($post);
        unset($before['pausatf_runsignup_api_secret']);
        self::assertTrue($before === $GLOBALS['pausatf_test_options']);
        self::assertStringContainsString('Not saved', $response);
        self::assertStringNotContainsString('name="pausatf_remove[runsignup_api_secret]"', $response);
        $new = bin2hex(random_bytes(12));
        render_integration_settings($this->form() + ['runsignup_api_secret' => $new]);
        self::assertTrue(get_option('pausatf_runsignup_api_secret') === $new);
    }

    public function testInvalidRequestsNeverWriteEvenTheFirstField(): void
    {
        $before = $GLOBALS['pausatf_test_options'];
        $post = $this->form() + ['runsignup_api_key' => bin2hex(random_bytes(8))];
        foreach ([
            ['_wpnonce' => []], ['_wpnonce' => 'expired'],
            ['pausatf_revision' => []], ['pausatf_revision' => ['runsignup_integration' => []]],
            ['pausatf_remove' => '1'], ['pausatf_remove' => ['runsignup_api_secret' => []]],
            ['pausatf_remove' => ['runsignup_api_key' => '1']],
            ['runsignup_api_secret' => []], ['runsignup_api_secret' => "\xff"],
            ['runsignup_api_secret' => "abc\r\n"], ['runsignup_api_secret' => 'two words'],
        ] as $bad) {
            $response = render_integration_settings($bad + $post);
            self::assertStringContainsString('role="alert"', $response);
            self::assertFalse(str_contains($response, $post['runsignup_api_key']));
            self::assertTrue($before === $GLOBALS['pausatf_test_options']);
            self::assertSame([], $GLOBALS['settings_writes']);
        }
        self::assertStringContainsString('aria-invalid="true"', $response);
        self::assertStringContainsString('pausatf-integration-help pausatf-integration-notice', $response);
    }

    public function testOldFormCannotReplaceOrRemoveHalfOfARotatedPair(): void
    {
        $post = $this->form();
        $GLOBALS['pausatf_test_options']['pausatf_runsignup_api_key'] = bin2hex(random_bytes(8));
        $before = $GLOBALS['pausatf_test_options'];
        foreach ([
            ['runsignup_api_secret' => bin2hex(random_bytes(8))],
            ['pausatf_remove' => ['runsignup_api_key' => '1']],
        ] as $edit) {
            self::assertStringContainsString('Integration settings changed.', render_integration_settings($edit + $post));
            self::assertTrue($before === $GLOBALS['pausatf_test_options']);
        }
    }

    public function testOverlappingSubmissionsCannotMixProviderValues(): void
    {
        $GLOBALS['pausatf_test_options']['pausatf_features'] = ['runsignup_integration' => true, 'usatf_verification' => true];
        $originalKey = get_option('pausatf_usatf_api_key');
        $form = $this->form();
        $secret = bin2hex(random_bytes(8));
        $nested = null;
        $GLOBALS['during_setting_update'] = static function () use ($form, &$nested): void {
            $nested = \PAUSATF\Results\Admin\AdminSettings::save_integrations($form + [
                'usatf_api_key' => bin2hex(random_bytes(8)),
                'usatf_api_secret' => bin2hex(random_bytes(8)),
            ]);
        };
        $response = render_integration_settings($form + [
            'runsignup_api_key' => bin2hex(random_bytes(8)),
            'usatf_api_secret' => $secret,
        ]);

        self::assertSame('error', $nested['type']);
        self::assertStringContainsString('Integration settings saved.', $response);
        self::assertTrue(get_option('pausatf_usatf_api_key') === $originalKey);
        self::assertTrue(get_option('pausatf_usatf_api_secret') === $secret);
    }

    public function testChangedCompanionValueDuringWriteRestoresTheSubmittedField(): void
    {
        $original = get_option('pausatf_runsignup_api_secret');
        $replacement = bin2hex(random_bytes(8));
        $GLOBALS['during_setting_update'] = static function () use ($replacement): void {
            update_option('pausatf_runsignup_api_key', $replacement);
        };
        $response = render_integration_settings($this->form() + ['runsignup_api_secret' => bin2hex(random_bytes(8))]);

        self::assertStringContainsString('could not be saved', $response);
        self::assertTrue(get_option('pausatf_runsignup_api_key') === $replacement);
        self::assertTrue(get_option('pausatf_runsignup_api_secret') === $original);
    }

    public function testFailedProviderRestoresEarlierProviderChanges(): void
    {
        $GLOBALS['pausatf_test_options']['pausatf_features'] = ['runsignup_integration' => true, 'usatf_verification' => true];
        $GLOBALS['settings_fail'] = 'pausatf_usatf_api_secret';
        $before = $GLOBALS['pausatf_test_options'];
        $response = render_integration_settings($this->form() + [
            'runsignup_api_key' => bin2hex(random_bytes(8)),
            'usatf_api_secret' => bin2hex(random_bytes(8)),
        ]);
        self::assertStringContainsString('could not be saved', $response);
        self::assertTrue($before === $GLOBALS['pausatf_test_options']);
    }

    public function testFailedSecondWriteRestoresTheFirstField(): void
    {
        $GLOBALS['settings_fail'] = 'pausatf_runsignup_api_secret';
        $before = $GLOBALS['pausatf_test_options'];
        $response = render_integration_settings($this->form() + [
            'runsignup_api_key' => bin2hex(random_bytes(8)),
            'runsignup_api_secret' => bin2hex(random_bytes(8)),
        ]);
        self::assertStringContainsString('could not be saved', $response);
        self::assertTrue($before === $GLOBALS['pausatf_test_options']);
        self::assertCount(3, $GLOBALS['settings_writes']);
    }

    public function testDisabledSinceDisplayAndNoProviders(): void
    {
        $post = $this->form() + ['pausatf_remove' => ['runsignup_api_key' => '1']];
        $GLOBALS['pausatf_test_options']['pausatf_features'] = ['runsignup_integration' => false];
        $before = $GLOBALS['pausatf_test_options'];
        $response = render_integration_settings($post);
        self::assertTrue($before === $GLOBALS['pausatf_test_options']);
        self::assertStringContainsString('Enable integrations in Features', $response);
        self::assertStringNotContainsString('pausatf_save_integrations', $response);
    }

    public function testOnlyAdministratorsMayAccessTheForm(): void
    {
        $post = $this->form();
        $GLOBALS['settings_admin'] = false;
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(403);
        render_integration_settings($post);
    }
}
