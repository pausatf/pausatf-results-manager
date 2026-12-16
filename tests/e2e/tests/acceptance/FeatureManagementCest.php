<?php

declare(strict_types=1);

namespace Tests\Acceptance;

use AcceptanceTester;

/** Verify feature settings use the currently registered controls. */
class FeatureManagementCest
{
    public function _before(AcceptanceTester $I): void
    {
        $I->loginToWordPress();
    }

    public function featureControlsAreDisplayed(AcceptanceTester $I): void
    {
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-settings&tab=features');
        $I->see('PAUSATF Results Settings', 'h1');
        $I->seeElement('.pausatf-feature-grid');
        $I->see('Core Feature');
    }

    public function blankIntegrationFormShowsNoChangeNotice(AcceptanceTester $I): void
    {
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-settings&tab=integrations');
        $I->see('Integrations', 'nav a[aria-current="page"]');
        $I->seeElement('label[for="runsignup_api_key"]');
        $I->seeElement('#runsignup_api_key[type="password"][aria-describedby~="pausatf-integration-help"]');
        $I->seeInField('#runsignup_api_secret', '');
        $I->click('label[for="runsignup_api_key"]');
        $I->waitForJS(<<<'JS'
            const field = document.getElementById('runsignup_api_key');
            const section = field.closest('.pausatf-integration');
            section.style.maxWidth = '320px';
            return document.activeElement === field && section.scrollWidth <= section.clientWidth;
            JS, 3);
        $I->click('Save Integration Settings');
        $I->waitForText('No integration settings changed.', 10, '#pausatf-integration-notice[role="status"]');
    }

    public function syncSettingsLinkAndBounds(AcceptanceTester $I): void
    {
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-import');
        $I->see('Automatic sync is disabled.');
        $I->click('Configure Sync Settings');
        $I->see('General', 'nav a[aria-current="page"]');
        $I->seeElement('#sync_frequency');
        $I->seeElement('#min_events[required][min="1"][max="20"][aria-describedby="minimum-help"]');
        $I->click('Save Settings');
        $I->waitForText('Settings saved.', 10, '#pausatf-general-notice[role="status"]');
    }

    public function coreFeaturesCannotBeDisabled(AcceptanceTester $I): void
    {
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-settings&tab=features');
        $I->seeElement('.pausatf-feature-card.core');
        $I->dontSeeElement('.pausatf-feature-card.core input[type="checkbox"]');
    }
}
