<?php

namespace PAUSATF\Results\Tests;

use Dom\HTMLDocument;
use PAUSATF\Results\Admin\AdminSettings;
use PAUSATF\Results\FeatureManager;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FeatureSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/feature-settings.php';
        FeatureManager::register_settings();
    }

    private function form(): array
    {
        $document = HTMLDocument::createFromString('<!doctype html>' . render_results_admin('features'), LIBXML_NOERROR);
        $data = ['pausatf_save_features' => ''];
        foreach ($document->querySelectorAll('input[type=hidden], input[checked]') as $input) {
            $data[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        parse_str(http_build_query($data), $post);
        return $post;
    }

    public function testRegisteredExtensionsCanUpdateHiddenPreferencesAndSupplyDependencies(): void
    {
        FeatureManager::register_feature('vendor', []);
        FeatureManager::register_feature('visible_addon', ['category' => 'integration', 'depends_on' => ['vendor']]);
        $post = $this->form();
        self::assertArrayNotHasKey('vendor', $post['features']);
        self::assertArrayHasKey('visible_addon', $post['features']);
        self::assertSame('success', AdminSettings::save_features($post)['type']);
        self::assertTrue(FeatureManager::disable_feature('vendor'));
        self::assertFalse(FeatureManager::is_enabled('vendor'));
        self::assertFalse(FeatureManager::is_enabled('visible_addon'));
        $post = $this->form();
        $post['features']['visible_addon'] = '1';
        self::assertSame('error', AdminSettings::save_features($post)['type']);
        self::assertTrue(FeatureManager::enable_feature('vendor'));
        self::assertTrue(FeatureManager::is_enabled('vendor'));
        $GLOBALS['feature_gd'] = false;
        self::assertTrue(FeatureManager::disable_feature('certificates'));
        self::assertFalse(get_option('pausatf_features')['certificates']);
    }

    public function testUnavailableAndHiddenSettingsSurviveAnUnrelatedChange(): void
    {
        $GLOBALS['feature_gd'] = false;
        $GLOBALS['pausatf_test_options']['pausatf_features'] = ['certificates' => true, 'site_extension' => true];
        $post = $this->form();
        self::assertArrayNotHasKey('certificates', $post['features']);
        self::assertFalse(FeatureManager::is_enabled('certificates'));
        self::assertTrue(FeatureManager::is_enabled('rest_api'));
        unset($post['features']['rest_api']);
        $html = render_results_admin('features', $post);
        self::assertStringContainsString('Feature settings saved.', $html);
        self::assertFalse(FeatureManager::is_enabled('rest_api'));
        $saved = get_option('pausatf_features');
        self::assertTrue($saved['certificates']);
        self::assertTrue($saved['site_extension']);
        self::assertSame($saved, FeatureManager::sanitize_features($saved));
        $GLOBALS['feature_gd'] = true;
        FeatureManager::clear_cache();
        self::assertTrue(FeatureManager::is_enabled('certificates'));
    }

    public function testRepeatedSanitizationKeepsLegacyValuesOfUnavailableFeatures(): void
    {
        $GLOBALS['feature_gd'] = false;
        foreach (['0', 1] as $preference) {
            $GLOBALS['pausatf_test_options']['pausatf_features'] = ['certificates' => $preference];
            $post = $this->form();
            unset($post['features']['rest_api']);
            self::assertSame('success', AdminSettings::save_features($post)['type']);
            self::assertSame($preference, get_option('pausatf_features')['certificates']);
            self::assertFalse(FeatureManager::is_enabled('rest_api'));
        }
    }

    public function testUnavailableDefaultRemainsUnsetAcrossBulkDisableAndRetry(): void
    {
        $GLOBALS['feature_gd'] = false;
        $post = $this->form();
        $post['features'] = ['core_athletes' => '1', 'core_results' => '1'];
        self::assertSame('success', AdminSettings::save_features($post)['type']);
        self::assertArrayNotHasKey('certificates', get_option('pausatf_features'));
        self::assertSame('success', AdminSettings::save_features($this->form())['type']);
        self::assertTrue(FeatureManager::is_enabled('core_results'));
        self::assertFalse(FeatureManager::is_enabled('ranking_system'));
        $GLOBALS['feature_gd'] = true;
        self::assertTrue(FeatureManager::get_all_states()['certificates']);
    }

    public function testUnavailableDependencyKeepsTheEntireChainAcrossSaves(): void
    {
        $GLOBALS['feature_gd'] = false;
        $GLOBALS['pausatf_test_options']['pausatf_features'] = ['certificates' => true, 'awards' => true, 'print_awards' => true];
        FeatureManager::register_feature('awards', ['category' => 'integration', 'depends_on' => ['certificates']]);
        FeatureManager::register_feature('print_awards', ['category' => 'integration', 'depends_on' => ['awards']]);
        $post = $this->form();
        unset($post['features']['rest_api']);
        self::assertSame('success', AdminSettings::save_features($post)['type']);
        self::assertTrue(get_option('pausatf_features')['print_awards']);
        self::assertFalse(FeatureManager::is_enabled('print_awards'));
        self::assertArrayNotHasKey('print_awards', FeatureManager::feature_controls());
        $GLOBALS['feature_gd'] = true;
        FeatureManager::clear_cache();
        self::assertTrue(FeatureManager::is_enabled('print_awards'));
    }

    public function testUnavailableFixedExtensionDoesNotBlockOtherPreferences(): void
    {
        $GLOBALS['feature_gd'] = false;
        FeatureManager::register_feature('fixed_extension', [
            'category' => 'integration', 'toggleable' => false, 'requirements' => ['gd'],
        ]);
        FeatureManager::register_feature('badge', [
            'category' => 'integration', 'toggleable' => false, 'depends_on' => ['certificates'],
        ]);
        $post = $this->form();
        self::assertArrayNotHasKey('fixed_extension', $post['features']);
        self::assertArrayNotHasKey('badge', $post['features']);
        unset($post['features']['rest_api']);
        self::assertSame('success', AdminSettings::save_features($post)['type']);
        self::assertFalse(FeatureManager::is_enabled('rest_api'));
        self::assertFalse(FeatureManager::is_enabled('fixed_extension'));
    }

    public function testLateDependenciesResolveAndCyclesNeverEnable(): void
    {
        FeatureManager::register_feature('addon', ['category' => 'api', 'depends_on' => ['vendor']]);
        self::assertFalse(FeatureManager::is_enabled('addon'));
        FeatureManager::register_feature('vendor', ['category' => 'api']);
        self::assertTrue(FeatureManager::is_enabled('addon'));
        $post = $this->form();
        self::assertSame('1', $post['features']['addon']);
        self::assertSame('success', AdminSettings::save_features($post)['type']);
        self::assertTrue(FeatureManager::is_enabled('addon'));
        FeatureManager::register_feature('vendor', ['category' => 'api', 'depends_on' => ['addon']]);
        self::assertFalse(FeatureManager::is_enabled('vendor'));
        self::assertFalse(FeatureManager::is_enabled('addon'));
        self::assertArrayNotHasKey('addon', FeatureManager::feature_controls());
    }

    public function testFeatureApiUpdatesNestedRequirementsAndDependents(): void
    {
        self::assertTrue(FeatureManager::disable_feature('usatf_rules_engine'));
        self::assertTrue(FeatureManager::enable_feature('age_graded_rankings'));
        self::assertTrue(FeatureManager::is_enabled('age_graded_rankings'));
        self::assertTrue(FeatureManager::disable_feature('usatf_rules_engine'));
        self::assertFalse(get_option('pausatf_features')['age_graded_rankings']);
    }

    public function testNestedFormSaveCannotChangeTheSameOptions(): void
    {
        $post = $this->form();
        $nested = null;
        $GLOBALS['during_setting_update'] = static function () use ($post, &$nested): void {
            unset($post['features']['rest_api']);
            $nested = AdminSettings::save_features($post);
        };
        self::assertSame('success', AdminSettings::save_features($post)['type']);
        self::assertSame('error', $nested['type']);
        self::assertSame(['pausatf_features'], $GLOBALS['settings_writes']);
        self::assertTrue(FeatureManager::is_enabled('rest_api'));
    }

    public function testStaleOrTruncatedFormCannotResetFeatures(): void
    {
        $post = $this->form();
        $GLOBALS['feature_gd'] = false;
        self::assertSame('error', AdminSettings::save_features($post)['type']);
        $GLOBALS['feature_gd'] = true;
        $GLOBALS['pausatf_test_options']['pausatf_features'] = ['webhooks' => true];
        self::assertSame('error', AdminSettings::save_features($post)['type']);
        $post = $this->form();
        unset($post['feature_revision']);
        self::assertSame('error', AdminSettings::save_features($post)['type']);
        self::assertTrue(FeatureManager::is_enabled('webhooks'));
        self::assertSame([], $GLOBALS['settings_writes']);
    }

    public function testPermissionNonceAndCheckboxValidationPrecedeAnyWrite(): void
    {
        $post = $this->form();
        $GLOBALS['settings_admin'] = false;
        self::assertSame('error', AdminSettings::save_features($post)['type']);
        $GLOBALS['settings_admin'] = true;
        foreach ([['_wpnonce' => []], ['_wpnonce' => wp_create_nonce('pausatf_settings')],
            ['feature_revision' => []], ['features' => '1'], ['features' => []],
            ['features' => ['extra' => '1'] + $post['features']],
            ['features' => ['rest_api' => ['1']] + $post['features']],
            ['features' => ['core_results' => '0'] + $post['features']]] as $bad) {
            self::assertSame('error', AdminSettings::save_features($bad + $post)['type']);
        }
        self::assertSame([], $GLOBALS['settings_writes']);
    }

    public function testNativeFormReportsMissingRequirementsAndFailedWrites(): void
    {
        $post = $this->form();
        $post['features']['age_graded_rankings'] = '1';
        unset($post['features']['ranking_system']);
        $html = render_results_admin('features', $post);
        self::assertStringContainsString('Age-Graded Rankings requires Ranking System.', $html);
        self::assertStringContainsString('role="alert"', $html);
        self::assertSame([], $GLOBALS['settings_writes']);
        $post['features']['ranking_system'] = '1';
        $GLOBALS['settings_fail'] = 'pausatf_features';
        $html = render_results_admin('features', $post);
        self::assertStringContainsString('Could not save feature settings.', $html);
        self::assertStringNotContainsString('Feature settings saved.', $html);
        self::assertFalse(FeatureManager::is_enabled('age_graded_rankings'));
        unset($GLOBALS['settings_fail']);
        self::assertSame('success', AdminSettings::save_features($post)['type']);
        self::assertTrue(FeatureManager::is_enabled('age_graded_rankings'));
    }

    public function testNativeCategoryControlsAndRequirementsAreAccessibleWithoutScripts(): void
    {
        $dom = HTMLDocument::createFromString('<!doctype html>' . render_results_admin('features'), LIBXML_NOERROR);
        $groups = $dom->querySelectorAll('details[open] > summary');
        self::assertCount(count(FeatureManager::get_features_by_category()), $groups);
        self::assertNotNull($dom->querySelector('.pausatf-bulk-actions[hidden]'));
        self::assertNull($dom->querySelector('.core input[type=checkbox]'));
        foreach ($dom->querySelectorAll('input[type=checkbox]') as $box) {
            self::assertNotSame('', trim($box->parentElement->textContent));
        }
        $box = $dom->querySelector('[data-feature=age_graded_rankings] input');
        self::assertStringContainsString('Ranking System', $dom->getElementById($box->getAttribute('aria-describedby'))->textContent);
    }
}
