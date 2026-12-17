<?php

declare(strict_types=1);

namespace Tests\Acceptance;

use AcceptanceTester;

/** Verify the plugin's registered admin pages render for an administrator. */
class AdminPagesCest
{
    private function assertVisibleControlsAreNamed(AcceptanceTester $I, string $marker, string $screen): void
    {
        $I->waitForElementVisible($marker, 10);
        $issues = $I->executeJS(<<<'JS'
            const root = document.querySelector('#wpbody-content > .wrap');
            if (!root) return {rootFound: false, unnamed: [], hidden: [], duplicateIds: []};

            const visible = element => element.getClientRects().length > 0
                && getComputedStyle(element).visibility !== 'hidden';
            const controls = [...root.querySelectorAll(
                'a, button, input, select, textarea, [role="button"], [role="link"], [role="tab"]'
            )].filter(element => visible(element) && element.type !== 'hidden');
            const accessibleName = element => {
                const labelledBy = (element.getAttribute('aria-labelledby') || '').split(/\s+/)
                    .map(id => {
                        const label = document.getElementById(id);
                        return label?.getAttribute('aria-label') || label?.textContent || '';
                    }).join(' ').trim();
                const labels = [...(element.labels || [])].map(label => label.textContent).join(' ').trim();
                const type = (element.getAttribute('type') || '').toLowerCase();
                const value = element instanceof HTMLInputElement && ['button', 'submit', 'reset'].includes(type)
                    ? element.value : '';
                const imageAlt = element.getAttribute('alt') || element.querySelector('img[alt]')?.alt || '';
                const content = [...element.childNodes]
                    .filter(node => node.nodeType === Node.TEXT_NODE || (node.nodeType === Node.ELEMENT_NODE
                        && !node.matches('[aria-hidden="true"], .dashicons')))
                    .map(node => node.textContent).join(' ').trim();
                return [labelledBy, element.getAttribute('aria-label'), labels, imageAlt, value, content,
                    element.getAttribute('title')].some(name => name?.trim());
            };
            const unnamed = controls.filter(element => !accessibleName(element))
                .map(element => element.outerHTML.slice(0, 160));
            const hidden = controls.filter(element => element.closest('[aria-hidden="true"]'))
                .map(element => element.outerHTML.slice(0, 160));
            const ids = [...document.querySelectorAll('[id]')].map(element => element.id);
            const duplicateIds = [...new Set([...root.querySelectorAll('[id]')].map(element => element.id))]
                .filter(id => ids.filter(candidate => candidate === id).length > 1);
            return {rootFound: true, unnamed, hidden, duplicateIds};
            JS);

        \PHPUnit\Framework\Assert::assertTrue($issues['rootFound'], $screen . ' must render its plugin screen root.');
        \PHPUnit\Framework\Assert::assertSame([], $issues['unnamed'], $screen . ' has visible controls without accessible names.');
        \PHPUnit\Framework\Assert::assertSame([], $issues['hidden'], $screen . ' has focusable controls hidden from assistive technology.');
        \PHPUnit\Framework\Assert::assertSame([], $issues['duplicateIds'], $screen . ' has duplicate IDs that can break labels and ARIA references.');
    }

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
            $this->assertVisibleControlsAreNamed($I, $marker, $name);
        }
    }
}
