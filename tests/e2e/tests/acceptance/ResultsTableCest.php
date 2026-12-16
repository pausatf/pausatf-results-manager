<?php

declare(strict_types=1);

namespace Tests\Acceptance;

use AcceptanceTester;
use Facebook\WebDriver\WebDriverKeys;

class ResultsTableCest
{
    private function createPage(AcceptanceTester $I, string $content): array
    {
        $slug = 'e2e-results-' . bin2hex(random_bytes(5));
        $date = gmdate('Y-m-d H:i:s', time() - 60);
        $published = [
            'post_status' => 'publish',
            'post_date' => $date,
            'post_date_gmt' => $date,
            'post_modified' => $date,
            'post_modified_gmt' => $date,
            'post_excerpt' => '',
            'post_content_filtered' => '',
            'to_ping' => '',
            'pinged' => '',
        ];
        $event = $I->haveInDatabase('wp_posts', $published + [
            'post_type' => 'pausatf_event',
            'post_title' => 'Results fixture',
            'post_name' => $slug . '-event',
            'post_content' => '',
        ]);
        $page = $I->haveInDatabase('wp_posts', $published + [
            'post_type' => 'page',
            'post_title' => 'Results controls',
            'post_name' => $slug,
            'post_content' => str_replace('{event}', (string) $event, $content),
        ]);
        return [$page, $event];
    }

    public function searchByClubAndSelectAnAthleteWithTheKeyboard(AcceptanceTester $I): void
    {
        [$page, $event] = $this->createPage($I, '[pausatf_search]');
        $club = 'Club_' . bin2hex(random_bytes(4));
        for ($i = 1; $i <= 22; ++$i) {
            $I->haveInDatabase('wp_pausatf_results', [
                'event_id' => $event,
                'place' => $i,
                'athlete_name' => sprintf('Runner %02d', $i),
                'club' => $i === 1 ? 'Other' : $club,
            ]);
        }

        $I->amOnPage('/?page_id=' . $page);
        $name = '.pausatf-athlete-search[role="combobox"]';
        $I->waitForElementVisible($name, 10);
        $I->fillField('input[name="club_search"]', $club);
        $I->fillField($name, 'Runner');
        $I->waitForElementVisible('[role="listbox"] [role="option"]', 10);
        $I->pressKey($name, WebDriverKeys::ARROW_DOWN);
        $I->seeElement(['css' => $name . ':focus[aria-expanded="true"][aria-activedescendant]']);
        $I->see('Runner 02', '[role="option"][aria-selected="true"]');
        $I->pressKey($name, WebDriverKeys::ENTER);
        $I->seeInField($name, 'Runner 02');
        $I->seeElement(['css' => $name . ':focus[aria-expanded="false"]']);
        $I->fillField($name, '');
        $I->click('.pausatf-search button[type="submit"]');
        $I->waitForElementVisible('.pausatf-search-results', 10);
        $I->see('Runner 02', '.pausatf-search-results');
        $I->dontSee('Runner 22', '.pausatf-search-results');
        $I->click('button[name="athlete_page"][value="2"]');
        $I->waitForElementVisible('button[name="athlete_page"][value="1"]', 10);
        $I->see('Runner 22', '.pausatf-search-results');
        $I->dontSee('Runner 02', '.pausatf-search-results');
        $I->seeInField('input[type="text"][name="club_search"]', $club);
    }

    public function correctClubLengthWithTheKeyboard(AcceptanceTester $I): void
    {
        [$page] = $this->createPage($I, '[pausatf_search]');
        $I->amOnPage('/?page_id=' . $page . '&club_search=' . str_repeat('A', 101));
        $club = '.pausatf-search input[type="text"][name="club_search"]';
        $I->seeElement(['css' => $club . '[aria-invalid="true"]']);
        $I->see('100', '.pausatf-search [role="alert"]');
        $I->waitForJS(<<<'JS'
            const field = document.querySelector('input[name="club_search"]');
            return document.getElementById(field.getAttribute('aria-describedby'))?.role === 'alert';
            JS, 5);
        $I->fillField($club, 'Local Club');
        $I->pressKey($club, WebDriverKeys::ENTER);
        $I->waitForElementVisible('.pausatf-search-results', 10);
        $I->dontSeeElement('.pausatf-search [aria-invalid]');
        $I->seeInField($club, 'Local Club');
        $I->waitForJS(<<<'JS'
            const field = document.querySelector('input[name="club_search"]');
            return document.getElementById(field.getAttribute('aria-describedby'))?.textContent.includes('100');
            JS, 5);
    }

    public function committedInputWinsOverAnOlderResponse(AcceptanceTester $I): void
    {
        [$page] = $this->createPage($I, '[pausatf_search]');
        $I->amOnPage('/?page_id=' . $page);
        $selector = '.pausatf-athlete-search[role="combobox"]';
        $I->waitForElementVisible($selector, 10);
        $I->executeJS(<<<'JS'
            const original = window.fetch;
            const response = name => ({
                ok: true,
                json: async () => ({ athletes: [{ athlete_name: name, event_count: 1 }] }),
            });
            // Simulate a transport that completes after cancellation.
            window.fetch = (url, options) => {
                const query = new URL(url, location.href).searchParams.get('q');
                if (query === 'Older') {
                    return new Promise(resolve => {
                        window.finishOldSearch = () => resolve(response('Older'));
                    });
                }
                if (query === '林雨') return Promise.resolve(response('林雨'));
                return original(url, options);
            };
            JS);
        $I->fillField($selector, 'Older');
        $I->waitForJS('return typeof window.finishOldSearch === "function"', 10);
        $I->executeJS(<<<'JS'
            const field = document.querySelector('.pausatf-athlete-search');
            field.dispatchEvent(new CompositionEvent('compositionstart'));
            field.value = '林雨';
            field.dispatchEvent(new InputEvent('input', { isComposing: true }));
            field.dispatchEvent(new CompositionEvent('compositionend', { data: field.value }));
            JS);
        $I->waitForText('林雨', 10, '.pausatf-search [role="option"]');
        $I->executeJS('window.finishOldSearch(); setTimeout(() => { window.oldSearchFinished = true; }, 0);');
        $I->waitForJS('return window.oldSearchFinished === true', 10);
        $I->see('林雨', '.pausatf-search [role="option"]');
        $I->dontSee('Older', '.pausatf-search [role="listbox"]');
    }

    public function narrowSearchSubmitsWhileSuggestionsAreOpen(AcceptanceTester $I): void
    {
        [$page, $event] = $this->createPage($I, '[pausatf_search]');
        $name = 'Runner ' . bin2hex(random_bytes(4));
        $I->haveInDatabase('wp_pausatf_results', [
            'event_id' => $event,
            'place' => 1,
            'athlete_name' => $name,
        ]);

        $I->resizeWindow(360, 720);
        try {
            $I->amOnPage('/?page_id=' . $page);
            $selector = '.pausatf-athlete-search[role="combobox"]';
            $I->waitForElementVisible($selector, 10);
            $I->fillField($selector, $name);
            $I->waitForElementVisible('.pausatf-search [role="option"]', 10);
            $I->click('.pausatf-search button[type="submit"]');
            $I->waitForElementVisible('.pausatf-search-results', 10);
            $I->see($name, '.pausatf-search-results');
        } finally {
            $I->resizeWindow(1920, 1080);
        }
    }

    public function sortableResultsStayPagedAndFilterable(AcceptanceTester $I): void
    {
        [$page, $event] = $this->createPage($I, '[pausatf_results_table event_id="{event}" per_page="1" exportable="false"]');
        foreach (['Open', 'Masters'] as $index => $division) {
            $I->haveInDatabase('wp_pausatf_results', [
                'event_id' => $event,
                'place' => $index + 1,
                'athlete_name' => $division . ' Runner',
                'division' => $index === 0 ? '0' : $division,
                'points' => 1 - $index,
            ]);
        }

        $I->amOnPage('/?page_id=' . $page);
        $points = '.pausatf-table th[data-sort="points"]';
        $more = '.pausatf-pagination [data-action="show-more"]';
        $I->waitForElementVisible($points . ' button', 10);
        $I->see('Open Runner', '.pausatf-table');
        $I->dontSee('Masters Runner', '.pausatf-table');
        $I->click($points . ' button');
        $I->seeElement($points . '[aria-sort="ascending"]');
        $I->see('Masters Runner', '.pausatf-table');
        $I->dontSee('Open Runner', '.pausatf-table');
        $I->click($more);
        $I->see('Open Runner', '.pausatf-table');
        $I->dontSeeElement($more);
        $I->selectOption('select[data-filter="division"]', '0');
        $I->see('Open Runner', '.pausatf-table');
        $I->dontSee('Masters Runner', '.pausatf-table');
        $I->see('1', '.pausatf-visible-count');
    }

    public function printRegionFollowsHorizontalOverflow(AcceptanceTester $I): void
    {
        [$page, $event] = $this->createPage($I, '[pausatf_results_table event_id="{event}" exportable="true"]');
        $I->haveInDatabase('wp_pausatf_results', [
            'event_id' => $event, 'athlete_name' => 'Open Runner', 'place' => 1,
        ]);
        $I->amOnPage('/?page_id=' . $page);
        $url = $I->grabAttributeFrom('a[href*="pausatf_export=pdf"]', 'href');
        $I->amOnPage('/?' . parse_url($url, PHP_URL_QUERY));
        $I->seeElement('.results-scroll[aria-labelledby="results-caption"] table');
        $I->dontSeeElementInDOM('.results-scroll[tabindex]');
        $I->executeJS("document.querySelector('.results-scroll').style.width = '160px'");
        $I->waitForElement('.results-scroll[tabindex="0"]', 5);
        $I->executeJS("document.querySelector('.results-scroll').style.removeProperty('width')");
        $I->waitForElementNotVisible('.results-scroll[tabindex]', 5);
        $I->seeElement('.results-scroll table');
    }
}
