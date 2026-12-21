<?php

declare(strict_types=1);

namespace Tests\Acceptance;

use AcceptanceTester;

/** Verify the plugin's registered admin pages render for an administrator. */
class AdminPagesCest
{
    private ?string $uploadedSourceFile = null;

    public function _before(AcceptanceTester $I): void
    {
        $I->loginToWordPress();
    }

    public function _after(AcceptanceTester $I): void
    {
        if ($this->uploadedSourceFile !== null) {
            $I->removeImportedHtmlFixture($this->uploadedSourceFile);
            $this->uploadedSourceFile = null;
        }
    }

    public function dashboardLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results');
        $I->see('PAUSATF Results Manager', 'h1');
        $I->seeElement('.pausatf-jp-masthead');
        $I->seeElement('.pausatf-jp-tab.is-active[aria-current="page"]');
    }

    public function importPageLoads(AcceptanceTester $I): void
    {
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-import');
        $I->see('Import Results', 'h1');
        $I->seeElement('.pausatf-jp-masthead');
        $I->seeElement('.pausatf-jp-tab.is-active[aria-current="page"]');
    }

    public function htmlUploadStoresTheSourceChecksumAndParsedResult(AcceptanceTester $I): void
    {
        $token = bin2hex(random_bytes(5));
        $this->uploadedSourceFile = 'results-' . $token . '.html';
        $eventName = 'Upload fixture ' . $token;
        $athlete = 'Source runner ' . $token;
        $html = '<html><body><h1>' . $eventName . '</h1><table>'
            . '<tr><th>Place</th><th>Name</th><th>Time</th></tr>'
            . '<tr><td>1</td><td>' . $athlete . '</td><td>12:34</td></tr>'
            . '</table></body></html>';
        $sourceHash = hash('sha256', $html);

        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-import');
        $I->executeJS(<<<'JS'
            const upload = new DataTransfer();
            upload.items.add(new File([arguments[0]], arguments[1], {type: 'text/html'}));
            document.querySelector('#results_file').files = upload.files;
            JS, [$html, $this->uploadedSourceFile]);
        $I->click('#pausatf-upload-form button[name="pausatf_upload_file"]');
        $I->waitForElementVisible('.notice-success[role="status"]', 10);
        $I->see($eventName, '.notice-success');

        $eventId = $I->grabFromDatabase('wp_postmeta', 'post_id', [
            'meta_key' => '_pausatf_source_file', 'meta_value' => $this->uploadedSourceFile,
        ]);
        \PHPUnit\Framework\Assert::assertIsNumeric($eventId, 'The uploaded source must resolve to its imported event.');
        \PHPUnit\Framework\Assert::assertGreaterThan(0, (int) $eventId);
        $I->seeInDatabase('wp_postmeta', [
            'post_id' => $eventId, 'meta_key' => '_pausatf_import_html_sha256', 'meta_value' => $sourceHash,
        ]);
        $I->seeInDatabase('wp_pausatf_results', [
            'event_id' => $eventId, 'place' => 1, 'athlete_name' => $athlete, 'time_display' => '12:34',
        ]);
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
            $I->assertNoAxeViolations('#wpbody-content > .wrap', $marker, $name);
        }
    }
}
