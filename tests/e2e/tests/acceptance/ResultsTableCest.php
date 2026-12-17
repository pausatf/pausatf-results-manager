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

    public function athleteHistoryKeepsTheRaceAndDateOnNarrowScreens(AcceptanceTester $I): void
    {
        $name = 'History ' . bin2hex(random_bytes(5));
        [$page, $event] = $this->createPage($I, '[pausatf_athlete name="' . $name . '" per_page="1"]');
        $I->haveInDatabase('wp_postmeta', [
            'post_id' => $event, 'meta_key' => '_pausatf_event_date', 'meta_value' => '1999-01-31',
        ]);
        foreach (['18:10', '19:25'] as $time) {
            $I->haveInDatabase('wp_pausatf_results', [
                'event_id' => $event, 'athlete_name' => $name, 'time_display' => $time, 'club' => 'West',
            ]);
        }

        $I->resizeWindow(320, 720);
        try {
            $I->amOnPage('/?page_id=' . $page);
            $table = '.pausatf-athlete-profile [role="region"][tabindex="0"]';
            $I->waitForElementVisible($table, 10);
            $I->assertVisibleControlsAreAccessible('.pausatf-athlete-profile', $table, 'Athlete history');
            $I->assertNoAxeViolations('.pausatf-athlete-profile', $table, 'Athlete history');
            $I->waitForJS(<<<'JS'
                const region = document.querySelector('.pausatf-athlete-profile [role="region"]');
                return region.scrollWidth > region.clientWidth && document.documentElement.scrollWidth <= window.innerWidth;
                JS, 5);
            $I->see('Results fixture', $table . ' th[scope="row"]');
            $I->see('1999-01-31', $table);
            $I->see('18:10', $table);
            $I->dontSee('19:25', $table);
            // Both pages have the same table selector. Wait for the opposite
            // button so WebDriver never reads the departing table during navigation.
            $next = '.pausatf-history-pages button[value="2"]';
            $previous = '.pausatf-history-pages button[value="1"]';
            $I->pressKey($next, WebDriverKeys::ENTER);
            $I->waitForElementVisible($previous, 10);
            $I->waitForText('19:25', 10, $table);
            $I->see('West', $table);
            $I->dontSee('18:10', $table);
            $I->click($previous);
            $I->waitForElementVisible($next, 10);
            $I->waitForText('18:10', 10, $table);
            $I->dontSee('19:25', $table);
            $I->resizeWindow(1920, 1080);
            $I->waitForJS(<<<'JS'
                const region = document.querySelector('.pausatf-athlete-profile [role="region"]');
                return region.hasAttribute('tabindex') === (region.scrollWidth > region.clientWidth);
                JS, 5);
        } finally {
            $I->resizeWindow(1920, 1080);
        }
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
        $I->assertVisibleControlsAreAccessible('.pausatf-search', $name, 'Athlete and club search');
        $I->assertNoAxeViolations('.pausatf-search', $name, 'Athlete and club search');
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
        $I->assertVisibleControlsAreAccessible('.pausatf-search', '.pausatf-search-results', 'Athlete search results');
        $I->assertNoAxeViolations('.pausatf-search', '.pausatf-search-results', 'Athlete search results');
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
            window.pausatfFrontend.searchMessages.eventsCount = 'Épreuves : %s';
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
        $I->see('Épreuves : 1', '.pausatf-search [role="option"] .pausatf-athlete-meta');
        $I->executeJS('window.finishOldSearch(); setTimeout(() => { window.oldSearchFinished = true; }, 0);');
        $I->waitForJS('return window.oldSearchFinished === true', 10);
        $I->see('林雨', '.pausatf-search [role="option"]');
        $I->dontSee('Older', '.pausatf-search [role="listbox"]');
    }

    public function clubProfileHandlesNamesakesAndNarrowScreens(AcceptanceTester $I): void
    {
        $club = 'Club ' . bin2hex(random_bytes(4));
        $date = gmdate('Y-m-d H:i:s', time() - 60);
        $I->haveInDatabase('wp_posts', [
            'post_type' => 'pausatf_club', 'post_status' => 'publish', 'post_title' => $club,
            'post_name' => str_replace(' ', '-', $club), 'post_date' => $date, 'post_date_gmt' => $date,
            'post_modified' => $date, 'post_modified_gmt' => $date, 'post_content' => '',
            'post_excerpt' => '', 'post_content_filtered' => '', 'to_ping' => '', 'pinged' => '',
        ]);
        [$page, $event] = $this->createPage($I, '[pausatf_club_profile name="' . $club . '"]');
        $name = 'Álex-' . str_repeat('R', 72);
        foreach (range(1, 12) as $place) {
            $I->haveInDatabase('wp_pausatf_results', [
                'event_id' => $event, 'athlete_id' => $place, 'club' => $club, 'place' => $place,
                'athlete_name' => $place <= 2 ? $name : 'Zulu ' . $place,
                'points' => $place === 1 ? '1.25' : '0.00',
            ]);
        }
        $I->resizeWindow(320, 720);
        try {
            $I->amOnPage('/?page_id=' . $page);
            $I->waitForText($club, 10, '.pausatf-club-profile');
            $I->assertNoAxeViolations('.pausatf-club-profile', '.pausatf-member-list', 'Club profile');
            $I->seeNumberOfElements('.pausatf-member-list li', 10);
            $I->see($name, '.pausatf-member-list li:nth-child(1)');
            $I->see($name, '.pausatf-member-list li:nth-child(2)');
            $I->see('12', '.pausatf-club-stats dd');
            $I->seeNumberOfElements('.pausatf-club-stats dt', 4);
            $I->see('1.25', '.pausatf-club-stats');
            $I->waitForJS(<<<'JS'
                const panel = document.querySelector('.pausatf-club-profile');
                panel.style.maxWidth = '320px';
                const list = panel.querySelector('.pausatf-member-list');
                const meta = list.querySelector('.pausatf-meta');
                return panel.scrollWidth <= panel.clientWidth + 1 &&
                    document.documentElement.scrollWidth <= window.innerWidth &&
                    getComputedStyle(meta).color === getComputedStyle(meta.parentElement).color;
                JS, 3);
        } finally {
            $I->resizeWindow(1920, 1080);
        }
    }

    public function recentResultMetadataMeetsNormalTextContrast(AcceptanceTester $I): void
    {
        [$page, $event] = $this->createPage($I, '[pausatf_recent_results]');
        $I->haveInDatabase('wp_pausatf_results', [
            'event_id' => $event, 'athlete_name' => 'Contrast fixture', 'club' => 'West',
        ]);

        $I->amOnPage('/?page_id=' . $page);
        $I->waitForElementVisible('.pausatf-event-meta', 10);
        $I->assertVisibleControlsAreAccessible('.pausatf-recent-results', '.pausatf-event-meta', 'Recent results');
        $I->assertNoAxeViolations('.pausatf-recent-results', '.pausatf-event-meta', 'Recent results');
        $contrast = $I->executeJS(<<<'JS'
            const text = document.querySelector('.pausatf-event-meta');
            if (!text) return 0;

            const channels = value => value.match(/[\d.]+/g)?.map(Number) ?? [];
            const over = (top, bottom) => {
                const alpha = top.alpha + bottom.alpha * (1 - top.alpha);
                if (alpha === 0) return { color: [0, 0, 0], alpha: 0 };
                return {
                    color: top.color.map((channel, index) =>
                        (channel * top.alpha + bottom.color[index] * bottom.alpha * (1 - top.alpha)) / alpha
                    ),
                    alpha,
                };
            };
            const textColor = channels(getComputedStyle(text).color);
            if (textColor.length < 3) return 0;
            const renderPixel = includeText => {
                let pixel = includeText
                    ? { color: textColor.slice(0, 3), alpha: textColor[3] ?? 1 }
                    : { color: [0, 0, 0], alpha: 0 };
                for (let element = text; element; element = element.parentElement) {
                    const background = channels(getComputedStyle(element).backgroundColor);
                    if (background.length >= 3) {
                        pixel = over(pixel, {
                            color: background.slice(0, 3),
                            alpha: background[3] ?? 1,
                        });
                    }
                    pixel.alpha *= Number(getComputedStyle(element).opacity);
                }
                return over(pixel, { color: [255, 255, 255], alpha: 1 }).color;
            };
            const foreground = renderPixel(true);
            const background = renderPixel(false);
            const luminance = color => color
                .map(channel => channel / 255)
                .map(channel => channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4)
                .reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);
            const values = [luminance(foreground), luminance(background)].sort((a, b) => b - a);
            return (values[0] + 0.05) / (values[1] + 0.05);
            JS);

        \PHPUnit\Framework\Assert::assertGreaterThanOrEqual(
            4.5,
            $contrast,
            'Recent result metadata must meet WCAG AA contrast for normal text.'
        );
    }

    public function embeddedResultsWidgetHasAnAccessibleFrameTitle(AcceptanceTester $I): void
    {
        [$page] = $this->createPage($I, '[pausatf_embed event_id="{event}"]');
        $I->amOnPage('/?page_id=' . $page);
        $I->waitForElementVisible('.pausatf-embed-widget iframe', 10);
        $title = $I->grabAttributeFrom('.pausatf-embed-widget iframe', 'title');
        \PHPUnit\Framework\Assert::assertNotSame('', trim($title));
        $I->assertNoAxeViolations('.pausatf-embed-widget', 'iframe', 'Embedded results widget');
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

        $I->resizeWindow(320, 720);
        try {
            $I->amOnPage('/?page_id=' . $page);
            $selector = '.pausatf-athlete-search[role="combobox"]';
            $I->waitForElementVisible($selector, 10);
            $I->fillField($selector, $name);
            $I->waitForElementVisible('.pausatf-search [role="option"]', 10);
            $I->click('.pausatf-search button[type="submit"]');
            $I->waitForElementVisible('.pausatf-search-results', 10);
            $I->see($name, '.pausatf-search-results');
            $I->waitForJS('return document.documentElement.scrollWidth <= window.innerWidth', 5);
        } finally {
            $I->resizeWindow(1920, 1080);
        }
    }

    public function lastFinisherRemainsReachableBeyondTheLocalLimit(AcceptanceTester $I): void
    {
        [$page, $event] = $this->createPage($I, '[pausatf_results_table event_id="{event}" per_page="500" exportable="false"]');
        for ($place = 1; $place <= 501; ++$place) {
            $I->haveInDatabase('wp_pausatf_results', [
                'event_id' => $event, 'place' => $place, 'athlete_name' => 'Entrant ' . $place,
                'division' => $place === 501 ? 'Masters' : 'Open',
            ]);
        }
        $I->amOnPage('/?page_id=' . $page);
        $I->waitForText('Entrant 500', 10, '.pausatf-table');
        $I->dontSee('Entrant 501', '.pausatf-table');
        $I->see('501', '.pausatf-total-count');
        $I->click('.pausatf-pagination button[value="2"]');
        $I->waitForText('Entrant 501', 10, '.pausatf-table');
        $I->dontSee('Entrant 500', '.pausatf-table');
        $I->see('Previous page', '.pausatf-pagination');
        $I->dontSee('Next page', '.pausatf-pagination');
    }

    public function serverPagesPreserveFiltersAndSortAcrossTheEvent(AcceptanceTester $I): void
    {
        [$page, $event] = $this->createPage($I, '[pausatf_results_table event_id="{event}" per_page="2" exportable="false"]');
        foreach (['Open', 'Masters', 'Masters', 'Masters'] as $index => $division) {
            $I->haveInDatabase('wp_pausatf_results', [
                'event_id' => $event,
                'place' => $index + 1,
                'athlete_name' => 'Runner ' . $index,
                'club' => 'A_100%',
                'division' => $division,
                'points' => $index,
                'time_display' => '1:00.' . (8 - $index),
                'time_seconds' => 61,
            ]);
        }

        // Native GET requests use the same path as events with more than 500 finishers.
        $I->amOnPage('/?' . http_build_query(['page_id' => $page, 'pausatf_table_' . $event => ['page' => 1]]));
        $I->waitForElementVisible('[data-paged="1"]', 10);
        $I->selectOption('[data-filter="division"]', 'Masters');
        $I->fillField('[data-filter="search"]', 'A_100%');
        $I->click('[data-action="apply"]');
        $I->waitForJS("return new URLSearchParams(location.search).get('pausatf_table_" . $event . "[q]') === 'A_100%'", 10);
        $I->waitForText('Runner 2', 10, '.pausatf-table');
        $I->dontSee('Runner 0', '.pausatf-table');
        $I->click('[data-sort="points"] button');
        $I->waitForElementVisible('[aria-sort="ascending"]', 10);
        $I->click('[data-sort="points"] button');
        $I->waitForElementVisible('[aria-sort="descending"]', 10);
        $I->see('Runner 3', '.pausatf-table');
        $I->dontSee('Runner 1', '.pausatf-table');
        $I->click('[data-sort="time"] button');
        $I->waitForElementVisible('[data-sort="time"][aria-sort="ascending"]', 10);
        $I->see('Runner 3', '.pausatf-table');
        $I->dontSee('Runner 1', '.pausatf-table');
        $I->click('[data-sort="points"] button');
        $I->waitForElementVisible('[data-sort="points"][aria-sort="ascending"]', 10);
        $I->click('[data-sort="points"] button');
        $I->waitForElementVisible('[data-sort="points"][aria-sort="descending"]', 10);
        $I->click('.pausatf-pagination button[value="2"]');
        $I->waitForText('Runner 1', 10, '.pausatf-table');
        $I->seeInField('[data-filter="search"]', 'A_100%');
        $I->seeElement('[aria-sort="descending"]');
        $I->dontSee('Runner 3', '.pausatf-table');
    }

    public function filterErrorsKeepTheDivisionOnTheNextPage(AcceptanceTester $I): void
    {
        [$page, $event] = $this->createPage($I, '[pausatf_results_table event_id="{event}" per_page="1" exportable="false"]');
        foreach (['Open', 'Masters', 'Open'] as $index => $label) {
            $I->haveInDatabase('wp_pausatf_results', [
                'event_id' => $event, 'place' => $index + 1, 'athlete_name' => 'Athlete ' . $index, 'division' => $label,
            ]);
        }
        $I->amOnPage('/?' . http_build_query([
            'page_id' => $page, 'pausatf_table_' . $event => ['q' => str_repeat('a', 256), 'division' => 'open'],
        ]));
        $I->see('255', '.pausatf-filter-error');
        $I->seeElement('[data-filter="search"][aria-invalid="true"][aria-describedby]');
        $I->seeInField('[data-filter="division"]', 'open');
        $I->fillField('[data-filter="search"]', 'Athlete');
        $I->click('[data-action="apply"]');
        $I->waitForText('Athlete 0', 10, '.pausatf-table');
        $I->seeInField('[data-filter="division"]', 'open');
        $I->click('.pausatf-pagination button[value="2"]');
        $I->waitForText('Athlete 2', 10, '.pausatf-table');
        $I->dontSee('Athlete 1', '.pausatf-table');
        $I->seeInField('[data-filter="division"]', 'open');
    }

    public function legacyAjaxRefreshRendersPrintedNamesAsText(AcceptanceTester $I): void
    {
        [$page, $event] = $this->createPage($I, '[pausatf_results_table event_id="{event}" per_page="1" exportable="false"]');
        foreach (['One', 'Two <team>'] as $index => $name) {
            $I->haveInDatabase('wp_pausatf_results', [
                'event_id' => $event,
                'place' => $index + 1,
                'athlete_name' => $name,
            ]);
        }
        $I->amOnPage('/?page_id=' . $page);
        $I->waitForJS('return typeof window.pausatfAjaxFilter === "function"', 10);
        $I->executeJS(<<<'JS'
            const original = window.fetch;
            const field = document.querySelector('[data-filter="search"]');
            field.value = 'One';
            field.dispatchEvent(new Event('input'));
            // The queued text edit must not cancel a newer programmatic request.
            window.fetch = async (...args) => {
                await new Promise(resolve => setTimeout(resolve, 450));
                return original(...args);
            };
            window.pausatfAjaxFilter(arguments[0], '', 'Two').finally(() => { window.fetch = original; });
            JS, [$event]);
        $I->waitForText('Two <team>', 10, '.pausatf-table');
        $I->dontSeeElementInDOM('.pausatf-table team');
        $I->dontSee('One', '.pausatf-table');
        $I->seeInField('[data-filter="search"]', 'Two');
        $I->pressKey('[data-filter="search"]', WebDriverKeys::END, WebDriverKeys::BACKSPACE, WebDriverKeys::BACKSPACE, WebDriverKeys::BACKSPACE);
        $I->waitForText('One', 10, '.pausatf-table');
        $I->click('[data-action="show-more"]');
        $I->see('Two <team>', '.pausatf-table');
    }

    public function clockSortAndLocalFiltersSurviveARefreshFailure(AcceptanceTester $I): void
    {
        [$page, $event] = $this->createPage($I, '[pausatf_results_table event_id="{event}" per_page="1" exportable="false"]');
        foreach (['1:00.7', '1:00.2', ''] as $index => $clock) {
            $I->haveInDatabase('wp_pausatf_results', [
                'event_id' => $event,
                'place' => $index + 1,
                'athlete_name' => 'Runner ' . $index,
                'time_seconds' => 61,
                'time_display' => $clock,
            ]);
        }
        $I->amOnPage('/?page_id=' . $page);
        $sort = '.pausatf-table th[data-sort="time"] button';
        $I->waitForElementVisible($sort, 10);
        $I->click($sort);
        $I->see('Runner 1', '.pausatf-table');
        $I->click($sort);
        $I->see('Runner 2', '.pausatf-table');
        $I->see('0:01:01', '.pausatf-table');
        $I->executeJS(<<<'JS'
            const saved = window.fetch;
            window.fetch = async () => ({ok: false});
            window.pausatfAjaxFilter(arguments[0], '', 'missing').finally(() => { window.fetch = saved; });
            JS, [$event]);
        $I->waitForElementVisible('.pausatf-filter-error:not(:empty)', 10);
        $I->fillField('[data-filter="search"]', 'Runner 0');
        $I->waitForText('Runner 0', 10, '.pausatf-table');
        $I->dontSeeElementInDOM('.pausatf-interactive-results[data-remote="1"]');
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
        $I->assertVisibleControlsAreAccessible('.pausatf-interactive-results', $points . ' button', 'Paged results table');
        $I->assertNoAxeViolations('.pausatf-interactive-results', $points . ' button', 'Paged results table');
        $smallTargets = $I->executeJS(<<<'JS'
            return [...document.querySelectorAll('.pausatf-table th.sortable button')]
                .filter(button => {
                    const rect = button.getBoundingClientRect();
                    return rect.width < 24 || rect.height < 24;
                }).map(button => `${button.textContent.trim()} ${button.getBoundingClientRect().width}x${button.getBoundingClientRect().height}`);
            JS);
        \PHPUnit\Framework\Assert::assertSame([], $smallTargets, 'Sortable result headers need a 24 by 24 CSS pixel target.');
        $I->see('Open Runner', '.pausatf-table');
        $I->dontSee('Masters Runner', '.pausatf-table');
        $I->click($points . ' button');
        $I->seeElement($points . '[aria-sort="ascending"]');
        $I->see('Masters Runner', '.pausatf-table');
        $I->dontSee('Open Runner', '.pausatf-table');
        $I->pressKey($more, WebDriverKeys::ENTER);
        $I->seeElement(['css' => '.pausatf-table tr:focus[data-division="0"]']);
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
        $I->seeElement('.pausatf-table-scroll[role="region"][aria-labelledby] table');
        $I->executeJS("document.querySelector('.pausatf-table-scroll').style.width = '160px'");
        $I->waitForElement('.pausatf-table-scroll[tabindex="0"]', 5);
        $I->pressKey('.pausatf-table-scroll', WebDriverKeys::ARROW_RIGHT);
        $I->waitForJS("return document.querySelector('.pausatf-table-scroll').scrollLeft > 0", 5);
        $I->executeJS("document.querySelector('.pausatf-table-scroll').style.removeProperty('width')");
        $I->waitForElementNotVisible('.pausatf-table-scroll[tabindex]', 5);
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
