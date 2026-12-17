<?php
declare(strict_types=1);

namespace Tests\Acceptance;

use AcceptanceTester;

final class DirectorPortalCest
{
    private ?int $uploadEvent = null;
    private ?int $publicPage = null;
    private ?int $publicEvent = null;

    public function _after(AcceptanceTester $I): void
    {
        if ($this->uploadEvent !== null) {
            $I->removeDirectorUploadFixture($this->uploadEvent);
            $this->uploadEvent = null;
        }
        if ($this->publicEvent !== null) {
            $I->removeDirectorUploadFixture($this->publicEvent);
        }
        if ($this->publicPage !== null || $this->publicEvent !== null) {
            $I->removePublicShortcodeFixtures(
                $this->publicPage === null ? [] : [$this->publicPage],
                $this->publicEvent === null ? [] : [$this->publicEvent],
                [],
                null
            );
            $this->publicPage = $this->publicEvent = null;
        }
    }

    public function publicShortcodeLoadsAccessiblePortal(AcceptanceTester $I): void
    {
        $date = gmdate('Y-m-d H:i:s', time() - 60);
        $this->publicPage = $I->haveInDatabase('wp_posts', [
            'post_type' => 'page',
            'post_status' => 'publish',
            'post_title' => 'Race director shortcode',
            'post_name' => 'director-shortcode-' . bin2hex(random_bytes(5)),
            'post_content' => '[pausatf_rd_portal]',
            'post_date' => $date,
            'post_date_gmt' => $date,
            'post_modified' => $date,
            'post_modified_gmt' => $date,
            'post_excerpt' => '',
            'post_content_filtered' => '',
            'to_ping' => '',
            'pinged' => '',
        ]);

        $url = '/?page_id=' . $this->publicPage;
        $I->amOnPage($url);
        $I->see('Log in to the Race Director Portal', '.pausatf-login-required');
        $I->assertNoAxeViolations('.pausatf-login-required', 'a', 'Race director sign-in prompt');

        $director = $I->loginAsRaceDirector();
        $this->publicEvent = $I->haveInDatabase('wp_posts', [
            'post_author' => $director,
            'post_type' => 'pausatf_event',
            'post_status' => 'draft',
            'post_title' => 'Public portal event',
            'post_name' => 'public-portal-event-' . bin2hex(random_bytes(5)),
            'post_content' => '',
            'post_date' => $date,
            'post_date_gmt' => $date,
            'post_modified' => $date,
            'post_modified_gmt' => $date,
            'post_excerpt' => '',
            'post_content_filtered' => '',
            'to_ping' => '',
            'pinged' => '',
        ]);
        $I->haveInDatabase('wp_postmeta', [
            'post_id' => $this->publicEvent,
            'meta_key' => '_pausatf_event_date',
            'meta_value' => '2026-06-01',
        ]);
        $I->amOnPage($url);
        $I->waitForElementVisible('.pausatf-rd-portal [data-year-filter]', 10);
        $I->see('Public portal event', '.pausatf-rd-portal');
        $I->assertVisibleControlsAreAccessible('.pausatf-rd-portal', '[data-year-filter]', 'Public race director portal');
        $I->assertNoAxeViolations('.pausatf-rd-portal', '[data-year-filter]', 'Public race director portal');
        $I->waitForJS("return !!window.pausatfRD?.nonce && !!document.querySelector('script[src*=\\\"rd-portal\\\"]') && !!document.querySelector('link[href*=\\\"rd-portal.css\\\"]')", 5);
        $I->resizeWindow(320, 720);
        try {
            $I->waitForJS(<<<'JS'
                const region = document.querySelector('.pausatf-rd-portal .rd-scroll');
                return region.tabIndex === 0 && region.scrollWidth > region.clientWidth
                    && document.documentElement.scrollWidth <= window.innerWidth;
                JS, 5);
            $I->seeElement('.pausatf-rd-portal .rd-scroll[role="region"][tabindex="0"][aria-labelledby]');
        } finally {
            $I->resizeWindow(1920, 1080);
        }
    }

    public function browseDirectorDraftsAndChooseAnUpload(AcceptanceTester $I): void
    {
        $author = $I->loginAsRaceDirector();
        $prefix = 'Portal ' . bin2hex(random_bytes(4));
        $date = gmdate('Y-m-d H:i:s', time() - 60);
        for ($i = 1; $i <= 11; $i++) {
            $id = $I->haveInDatabase('wp_posts', [
                'post_author' => $author,
                'post_type' => 'pausatf_event',
                'post_status' => 'draft',
                'post_title' => "$prefix day $i",
                'post_date' => $date,
                'post_date_gmt' => $date,
                'post_modified' => $date,
                'post_modified_gmt' => $date,
                'post_content' => '',
                'post_excerpt' => '',
                'post_content_filtered' => '',
                'to_ping' => '',
                'pinged' => '',
            ]);
            if ($i === 1) {
                $this->uploadEvent = $id;
            }
            $I->haveInDatabase('wp_postmeta', [
                'post_id' => $id,
                'meta_key' => '_pausatf_event_date',
                'meta_value' => sprintf('1979-03-%02d', $i),
            ]);
        }
        $first = $this->uploadEvent;
        $I->dontSeeElement('#menu-settings');
        $I->click('#toplevel_page_pausatf-rd-portal > a');
        $I->waitForElementVisible('[data-year-filter]', 10);
        $accessibilityIssues = $I->executeJS(<<<'JS'
            const portal = document.querySelector('.pausatf-rd-portal');
            const visible = element => element.getClientRects().length > 0;
            const controls = [...portal.querySelectorAll('a, button, input, select, textarea')]
                .filter(element => visible(element) && element.type !== 'hidden');
            const names = controls.filter(element => {
                const labelledBy = element.getAttribute('aria-labelledby');
                const referencedName = labelledBy && labelledBy.split(/\s+/).some(id => {
                    const reference = document.getElementById(id);
                    return reference && (reference.textContent.trim() || reference.getAttribute('aria-label')?.trim());
                });
                const labelName = [...(element.labels || [])].some(label => label.textContent.trim());
                return !element.getAttribute('aria-label')?.trim() && !referencedName && !labelName
                    && !element.textContent.trim() && !element.value?.trim()
                    && !element.getAttribute('alt')?.trim() && !element.getAttribute('title')?.trim();
            }).map(element => element.outerHTML.slice(0, 160));
            const targets = controls.filter(element => {
                const target = ['checkbox', 'radio'].includes(element.type) ? element.labels?.[0] : element;
                const rect = target?.getBoundingClientRect();
                if (!rect) return true;
                return rect.width < 24 || rect.height < 24;
            }).map(element => {
                const target = ['checkbox', 'radio'].includes(element.type) ? element.labels?.[0] : element;
                const rect = target?.getBoundingClientRect();
                return `${element.tagName.toLowerCase()}[type=${element.type}] ${rect?.width ?? 0}x${rect?.height ?? 0}`;
            });
            const duplicateIds = [...portal.querySelectorAll('[id]')].map(element => element.id)
                .filter((id, index, ids) => ids.indexOf(id) === index
                    && [...document.querySelectorAll('[id]')].filter(candidate => candidate.id === id).length > 1);
            return {names, targets, duplicateIds};
        JS);
        \PHPUnit\Framework\Assert::assertSame([], $accessibilityIssues['names'], 'Every visible portal control needs an accessible name.');
        \PHPUnit\Framework\Assert::assertSame([], $accessibilityIssues['targets'], 'Visible portal controls need a 24 by 24 CSS pixel target.');
        \PHPUnit\Framework\Assert::assertSame([], $accessibilityIssues['duplicateIds'], 'Portal IDs used by labels and ARIA references must be unique.');
        $I->assertNoAxeViolations('.pausatf-rd-portal', '[data-year-filter]', 'Race director portal');
        $I->selectOption('[data-year-filter]', '1979');
        $I->selectOption('[data-status-filter]', 'Published');
        $I->see('No matching events.', '[data-count][role="status"]');
        $I->seeElement('[data-next][aria-disabled="true"]');
        $I->selectOption('[data-status-filter]', 'Draft');
        $I->see('Events 1–10 of 11', '[data-count]');
        $I->see("$prefix day 11", '.events-table');
        $I->pressKey('[data-next]', \Facebook\WebDriver\WebDriverKeys::ENTER);
        $I->seeElement(['css' => '[data-next]:focus[aria-disabled="true"]']);
        $focus = $I->executeJS(<<<'JS'
            const style = getComputedStyle(document.querySelector('[data-next]'));
            const [red, green, blue] = style.outlineColor.match(/[\d.]+/g).map(Number);
            const luminance = [red, green, blue].map(value => {
                value /= 255;
                return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
            }).reduce((total, value, index) => total + value * [0.2126, 0.7152, 0.0722][index], 0);
            return {outline: style.outlineStyle, width: parseFloat(style.outlineWidth), contrast: 1.05 / (luminance + 0.05)};
        JS);
        \PHPUnit\Framework\Assert::assertNotSame('none', $focus['outline'], 'Keyboard focus must have a visible outline.');
        \PHPUnit\Framework\Assert::assertGreaterThanOrEqual(3, $focus['width'], 'Keyboard focus outline must remain visible against surrounding colors.');
        \PHPUnit\Framework\Assert::assertGreaterThanOrEqual(3, $focus['contrast'], 'Keyboard focus outline must contrast with its white backing.');
        $I->see('Events 11–11 of 11', '[data-count]');
        $I->pressKey('[data-prev]', \Facebook\WebDriver\WebDriverKeys::ENTER);
        $I->seeElement(['css' => '[data-prev]:focus[aria-disabled="true"]']);
        $I->see('Events 1–10 of 11', '[data-count]');
        $I->pressKey('[data-next]', \Facebook\WebDriver\WebDriverKeys::ENTER);
        $I->click('.events-table tr:not([hidden]) a[href*="rd_upload="]');
        $I->waitForElementVisible('.upload-form', 10);
        $I->see("$prefix day 1", ['css' => '.upload-form option:checked']);
        $I->seeElement('.upload-form[method="post"][enctype="multipart/form-data"]');
        $I->see(
            'Uploads are not retained. Keep the original file in PAUSATF\'s controlled evidence storage.',
            '.upload-form p[id$="-limits"]'
        );
        $uploadDescription = $I->executeJS(<<<'JS'
            const input = document.querySelector('.upload-form input[type="file"]');
            const id = input?.getAttribute('aria-describedby');
            return Boolean(id && document.getElementById(id)?.textContent.includes(
                'Uploads are not retained'
            ));
        JS);
        \PHPUnit\Framework\Assert::assertTrue($uploadDescription, 'The upload retention notice must describe the file input.');
        $I->seeElement('.event-form button[name="save_draft"]');

        // Create a file in Chrome so remote Selenium and local ChromeDriver
        // submit identical multipart data without sharing a filesystem.
        $I->executeJS(<<<'JS'
            const upload = new DataTransfer();
            upload.items.add(new File(["Name,Bib,Time\nDirector Fixture,007,12:34\n"], "meet.csv", {type: "text/csv"}));
            document.querySelector('.upload-form input[type=file]').files = upload.files;
        JS);
        $I->click('.upload-form button[type=submit]');
        $I->waitForElementVisible('.rd-notice', 10);
        $I->see('Imported 1 result.', '.rd-notice');
        $I->seeInDatabase('wp_pausatf_results', [
            'event_id' => $first, 'athlete_name' => 'Director Fixture', 'bib' => '007', 'time_seconds' => 754,
        ]);
        $I->seeInDatabase('wp_posts', ['ID' => $first, 'post_status' => 'draft', 'post_author' => $author]);
        $I->reloadPage();
        $I->seeNumRecords(1, 'wp_pausatf_results', ['event_id' => $first]);

        // The same native POST and redirect must also work with JS enhancements loaded.
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-rd-portal&rd_edit=' . $first);
        $I->fillField('form.rd-edit input[name="event_name"]', "$prefix Track & Field");
        $I->click('button[name="submit_review"]');
        $I->waitForElementVisible('.rd-notice', 10);
        $I->see('Event saved.', '.rd-notice');
        $I->see("$prefix Track & Field", ['css' => '.upload-form option:checked']);
        $I->seeInDatabase('wp_posts', ['ID' => $first, 'post_status' => 'pending', 'post_author' => $author]);

        $I->executeJS(<<<'JS'
            const file = new DataTransfer();
            const header = '<tr><th>Place</th><th>Name</th><th>Time</th></tr>';
            const report = '<table>' + header + '<tr><td>1</td><td>First Runner</td><td>18:00</td></tr>' + header + '</table>';
            file.items.add(new File([report], 'overall.html', {type: 'text/html'}));
            document.querySelector('.upload-form input[type=file]').files = file.files;
        JS);
        $I->click('.upload-form button[type=submit]');
        // Read the current DOM during the POST redirect instead of retaining an element that may be replaced.
        $I->waitForJS(<<<'JS'
            const notice = document.querySelector('.rd-notice[role="status"]');
            return !!notice && notice.textContent.includes('Imported 1 result. Skipped 1 repeated table heading.')
                && notice.getClientRects().length > 0;
        JS, 10);
        $I->seeInDatabase('wp_pausatf_results', ['event_id' => $first, 'athlete_name' => 'First Runner']);

        // Also exercise the AJAX contract with a second, disjoint result.
        $I->executeJS(<<<'JS'
            const body = new FormData(document.querySelector('.upload-form'));
            const header = '<tr><th>Place</th><th>Name</th><th>Time</th></tr>';
            const report = '<table>' + header + '<tr><td>2</td><td>Second Runner</td><td>18:05</td></tr>' + header + '</table>';
            body.set('results_file', new File([report], 'second.html', {type: 'text/html'}));
            fetch(window.pausatfRD.ajaxUrl, {method: 'POST', body})
                .then(response => response.json()).then(reply => { window.uploadReply = reply; });
        JS);
        $I->waitForJS('return !!window.uploadReply', 10);
        \PHPUnit\Framework\Assert::assertTrue($I->executeJS(
            'return window.uploadReply.success && window.uploadReply.data.skipped_headings === 1 && window.uploadReply.data.imported === 1'
        ));
        $I->seeNumRecords(3, 'wp_pausatf_results', ['event_id' => $first]);
        $I->seeInDatabase('wp_pausatf_results', ['event_id' => $first, 'athlete_name' => 'First Runner']);
        $I->seeInDatabase('wp_pausatf_results', ['event_id' => $first, 'athlete_name' => 'Second Runner']);
        $I->dontSeeInDatabase('wp_pausatf_results', ['event_id' => $first, 'athlete_name' => 'Name']);

        // Keep horizontal scrolling inside the table at a narrow viewport.
        $I->dontSeeElementInDOM('.rd-scroll[tabindex]');
        $I->resizeWindow(375, 800);
        try {
            $I->waitForJS(<<<'JS'
                const region = document.querySelector('.rd-scroll');
                return region.tabIndex === 0 && region.scrollWidth > region.clientWidth &&
                    document.documentElement.scrollWidth <= window.innerWidth;
            JS, 5);
            $I->seeElement('.rd-scroll[role="region"][tabindex="0"][aria-labelledby]');
            $I->seeElement('.upload-form input[type=file][aria-describedby]');
        } finally {
            $I->resizeWindow(1920, 1080);
        }
    }
}
