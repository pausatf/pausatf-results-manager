<?php

declare(strict_types=1);

namespace Tests\Acceptance;

use AcceptanceTester;
use Facebook\WebDriver\WebDriverKeys;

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

    public function previewUsesTheRecordedPageWithoutResettingHistory(AcceptanceTester $I): void
    {
        $row = [
            'source_url' => 'https://www.pausatf.org/data/2001/e2e-review.html',
            'records_imported' => 3,
            'status' => 'completed',
        ];
        $id = $I->haveInDatabase('wp_pausatf_imports', $row);
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-settings&tab=tools');
        $I->click('Review import sources');
        $I->waitForText('2001/e2e-review.html', 10, '#pausatf-source-review');
        $I->dontSeeElement('.pausatf-review-scroll[tabindex="0"]');
        $I->executeJS('document.querySelector(".pausatf-review-scroll").style.width = "140px";');
        $I->waitForElementVisible('.pausatf-review-scroll[tabindex="0"]', 5);
        $I->waitForJS(<<<'JS'
            const region = document.querySelector('.pausatf-review-scroll');
            region.focus();
            return region.scrollWidth > region.clientWidth && document.activeElement === region;
            JS, 3);
        $I->executeJS('document.querySelector(".pausatf-review-scroll").style.width = "";');
        $I->waitForElementNotVisible('.pausatf-review-scroll[tabindex="0"]', 5);
        $I->pressKey('.pausatf-source-form button', WebDriverKeys::ENTER);
        $I->waitForText('Source rows: 2.', 10, '.pausatf-source-result');
        $I->seeInDatabase('wp_pausatf_imports', ['id' => $id] + $row);
        $I->fillField('#import_url', $row['source_url']);
        $I->click('Analyze Only');
        $I->waitForText('Preview found 2 results.', 10, '[role="status"]');
        $I->seeNumRecords(1, 'wp_pausatf_imports', ['source_url' => $row['source_url']]);
    }

    public function reviewCanStopAndResumeAfterAnUnavailableSource(AcceptanceTester $I): void
    {
        $url = 'https://www.pausatf.org/data/2001/e2e-review';
        $rows = [];
        foreach (['.html', '-unavailable.html'] as $suffix) {
            $row = ['source_url' => $url . $suffix, 'status' => 'failed', 'records_imported' => 0];
            $rows[] = ['id' => $I->haveInDatabase('wp_pausatf_imports', $row)] + $row;
        }
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-import&review=failed');
        $I->seeElement('a[aria-current="page"][href$="review=failed"]');
        $I->waitForElementVisible('#pausatf-check-page', 10);
        // Stop before the first response arrives, even on a fast local server.
        $I->executeJS(<<<'JS'
            const button = document.getElementById('pausatf-check-page');
            button.focus();
            button.click();
            button.click();
            JS);
        $I->waitForText('Stopped.', 10, '#pausatf-review-progress[role="status"]');
        $I->see('Could not retrieve', 'tbody tr:first-child .pausatf-source-result');
        $I->dontSee('Source rows:', '#pausatf-source-review');
        $I->waitForJS('return document.activeElement === document.getElementById("pausatf-check-page");', 3);
        $I->pressKey('#pausatf-check-page', WebDriverKeys::ENTER);
        $I->waitForText('Finished this page.', 10, '#pausatf-review-progress');
        $I->see('Source rows: 2.', 'tbody tr:nth-child(2) .pausatf-source-result');
        foreach ($rows as $row) {
            $I->seeInDatabase('wp_pausatf_imports', $row);
        }
    }

    public function keyboardControlsRevealDependenciesWithoutSaving(AcceptanceTester $I): void
    {
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-settings&tab=features');
        $summary = 'details[data-category="analytics"] > summary';
        $I->pressKey($summary, WebDriverKeys::ENTER);
        $I->dontSeeElement('details[data-category="analytics"][open]');
        $I->pressKey($summary, WebDriverKeys::ENTER);
        $I->seeElement('details[data-category="analytics"][open]');
        // WebDriver can align a button above the current viewport beneath the fixed admin bar.
        $I->waitForJS(<<<'JS'
            const button = document.getElementById('pausatf-disable-optional');
            button.scrollIntoView({block: 'center'});
            const rect = button.getBoundingClientRect();
            return document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2) === button;
            JS, 3);
        $I->click('#pausatf-disable-optional');
        $I->pressKey('[data-feature="age_graded_rankings"] input', WebDriverKeys::SPACE);
        $I->seeCheckboxIsChecked('[data-feature="ranking_system"] input');
        $I->seeCheckboxIsChecked('[data-feature="usatf_rules_engine"] input');
        $I->see('5 of', '#pausatf-feature-progress[role="status"]');
        $I->waitForJS(<<<'JS'
            const box = document.querySelector('[data-feature="age_graded_rankings"] input');
            const slider = box.nextElementSibling;
            return box === document.activeElement && getComputedStyle(slider).outlineStyle !== 'none'
                && box.offsetHeight >= 24 && box.offsetWidth >= 24;
            JS, 3);
        $I->pressKey('[data-feature="usatf_rules_engine"] input', WebDriverKeys::SPACE);
        $I->dontSeeCheckboxIsChecked('[data-feature="age_graded_rankings"] input');
        $I->see('2 of', '#pausatf-feature-progress');
        $I->pressKey('#pausatf-reset-defaults', WebDriverKeys::ENTER);
        $I->seeCheckboxIsChecked('[data-feature="ranking_system"] input');
        $I->dontSeeCheckboxIsChecked('[data-feature="age_graded_rankings"] input');
        $I->waitForJS(<<<'JS'
            const form = document.querySelector('.pausatf-features-form');
            form.style.maxWidth = '320px';
            return [form, ...form.querySelectorAll('details, .pausatf-feature-card')]
                .every(element => element.scrollWidth <= element.clientWidth + 1);
            JS, 3);
    }

    public function coreFeaturesCannotBeDisabled(AcceptanceTester $I): void
    {
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-settings&tab=features');
        $I->seeElement('.pausatf-feature-card.core');
        $I->dontSeeElement('.pausatf-feature-card.core input[type="checkbox"]');
    }
}
