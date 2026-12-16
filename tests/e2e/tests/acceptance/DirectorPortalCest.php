<?php
declare(strict_types=1);

namespace Tests\Acceptance;

use AcceptanceTester;

final class DirectorPortalCest
{
    private ?int $uploadEvent = null;

    public function _after(AcceptanceTester $I): void
    {
        if ($this->uploadEvent !== null) {
            $I->removeDirectorUploadFixture($this->uploadEvent);
            $this->uploadEvent = null;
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
        $I->selectOption('[data-year-filter]', '1979');
        $I->selectOption('[data-status-filter]', 'Published');
        $I->see('No matching events.', '[data-count][role="status"]');
        $I->seeElement('[data-next][aria-disabled="true"]');
        $I->selectOption('[data-status-filter]', 'Draft');
        $I->see('Events 1–10 of 11', '[data-count]');
        $I->see("$prefix day 11", '.events-table');
        $I->pressKey('[data-next]', \Facebook\WebDriver\WebDriverKeys::ENTER);
        $I->seeElement(['css' => '[data-next]:focus[aria-disabled="true"]']);
        $I->see('Events 11–11 of 11', '[data-count]');
        $I->pressKey('[data-prev]', \Facebook\WebDriver\WebDriverKeys::ENTER);
        $I->seeElement(['css' => '[data-prev]:focus[aria-disabled="true"]']);
        $I->see('Events 1–10 of 11', '[data-count]');
        $I->pressKey('[data-next]', \Facebook\WebDriver\WebDriverKeys::ENTER);
        $I->click('.events-table tr:not([hidden]) a[href*="rd_upload="]');
        $I->waitForElementVisible('.upload-form', 10);
        $I->see("$prefix day 1", ['css' => '.upload-form option:checked']);
        $I->seeElement('.upload-form[method="post"][enctype="multipart/form-data"]');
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
