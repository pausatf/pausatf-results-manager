<?php

declare(strict_types=1);

namespace Tests\Acceptance;

use AcceptanceTester;

class ResultsTableCest
{
    private function openResults(AcceptanceTester $I, string $exportable): void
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
            'post_content' => '[pausatf_results_table event_id="' . $event . '" per_page="1" exportable="' . $exportable . '"]',
        ]);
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
    }

    public function printRegionFollowsHorizontalOverflow(AcceptanceTester $I): void
    {
        $this->openResults($I, 'true');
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

    public function sortableResultsStayPagedAndFilterable(AcceptanceTester $I): void
    {
        $this->openResults($I, 'false');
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
}
