<?php

declare(strict_types=1);

namespace Tests\Acceptance;

use AcceptanceTester;

/** Verify the plugin's registered admin pages render for an administrator. */
class AdminPagesCest
{
    public function _before(AcceptanceTester $I): void
    {
        $I->loginToWordPress();
    }

    public function dashboardLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results');
        $I->see('PAUSATF Results Manager', 'h1');
    }

    public function importPageLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-import');
        $I->see('Import Results', 'h1');
    }

    public function filePreviewUsesLocalizedLabelAndSizeUnit(AcceptanceTester $I): void
    {
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-import');
        $I->waitForJS('return !!window.pausatfResults?.selectedFile', 10);
        $I->executeJS(<<<'JS'
            window.pausatfResults.selectedFile = 'Sélection : %1$s (%2$s)';
            window.pausatfResults.fileSizeUnits[0] = 'octets';
            const transfer = new DataTransfer();
            transfer.items.add(new File(['x'], 'résultat-$&.csv', {type: 'text/csv'}));
            const input = document.querySelector('#results_file');
            input.files = transfer.files;
            input.dispatchEvent(new Event('change', {bubbles: true}));
            JS);
        $I->waitForText('Sélection : résultat-$&.csv (1 octets)', 5, '.file-info');
    }

    public function settingsPageLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-settings');
        $I->see('PAUSATF Results Settings', 'h1');
    }

    public function semanticWebPageLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-semantic');
        $I->see('Semantic Web (RDF/SPARQL)', 'h1');
    }

    public function bulkProfilesConfirmAndSubmitOnce(AcceptanceTester $I): void
    {
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-settings&tab=tools');
        $I->waitForJS('return !!document.querySelector("#pausatf-bulk-create-athletes ~ [role=status]")', 10);
        // Observe both scripts without writing to any fixture profiles.
        $I->executeJS(<<<'JS'
            window.bulkCalls = [];
            window.confirm = () => false;
            window.alert = () => {};
            jQuery.post = (url, data) => {
                window.bulkCalls.push(data.action);
                return jQuery.Deferred().resolve({success:true, data:{message:'Saved <b>one</b>'}}).promise();
            };
        JS);
        $I->click('#pausatf-bulk-create-athletes');
        \PHPUnit\Framework\Assert::assertSame(0, $I->executeJS('return window.bulkCalls.length'));
        $I->executeJS('window.confirm = () => true;');
        $I->click('#pausatf-bulk-create-athletes');
        \PHPUnit\Framework\Assert::assertSame(['pausatf_bulk_create_athletes'], $I->executeJS('return window.bulkCalls'));
        $I->see('Saved <b>one</b>', '#pausatf-bulk-create-athletes ~ [role="status"]');
        $I->dontSeeElement('#pausatf-bulk-create-athletes:disabled');
    }

    public function settingsTabsNavigate(AcceptanceTester $I): void
    {
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-settings');
        $I->seeElement('.pausatf-feature-grid');

        foreach (['general', 'integrations', 'tools'] as $tab) {
            $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-settings&tab=' . $tab);
            $I->see('PAUSATF Results Settings', 'h1');
            $I->seeElement('.nav-tab-active');
        }
    }

    public function pluginAdminScreensExposeNamedControls(AcceptanceTester $I): void
    {
        $screens = [
            ['Dashboard', '/wp-admin/admin.php?page=pausatf-results', 'h1'],
            ['Import', '/wp-admin/admin.php?page=pausatf-results-import', 'h1'],
            ['Import review', '/wp-admin/admin.php?page=pausatf-results-import&review=failed', '#pausatf-source-review'],
            ['Settings features', '/wp-admin/admin.php?page=pausatf-results-settings&tab=features', 'h1'],
            ['Settings general', '/wp-admin/admin.php?page=pausatf-results-settings&tab=general', 'h1'],
            ['Settings integrations', '/wp-admin/admin.php?page=pausatf-results-settings&tab=integrations', 'h1'],
            ['Settings tools', '/wp-admin/admin.php?page=pausatf-results-settings&tab=tools', 'h1'],
            ['Semantic web', '/wp-admin/admin.php?page=pausatf-results-semantic', 'h1'],
            ['Result corrections', '/wp-admin/admin.php?page=pausatf-results-corrections', 'h1'],
        ];
        foreach ($screens as [$name, $url, $marker]) {
            $I->amOnPage($url);
            $I->assertVisibleControlsAreAccessible('#wpbody-content > .wrap', $marker, $name);
        }
    }
}
