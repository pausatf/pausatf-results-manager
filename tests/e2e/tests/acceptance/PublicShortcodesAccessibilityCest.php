<?php

declare(strict_types=1);

namespace Tests\Acceptance;

use AcceptanceTester;

/** Scan public shortcode screens that were not covered by the existing result-view suite. */
final class PublicShortcodesAccessibilityCest
{
    private ?int $athlete = null;
    /** @var list<int> */
    private array $events = [];
    /** @var list<int> */
    private array $pages = [];
    /** @var list<int> */
    private array $series = [];

    public function _after(AcceptanceTester $I): void
    {
        if ($this->athlete !== null) {
            $I->removeAthleteClaimFixture($this->athlete);
            $I->deleteFromDatabase('wp_posts', ['ID' => $this->athlete]);
            $this->athlete = null;
        }
        foreach ($this->events as $event) {
            $I->deleteFromDatabase('wp_pausatf_results', ['event_id' => $event]);
        }
        foreach ($this->series as $series) {
            $I->deleteFromDatabase('wp_pausatf_grand_prix_standings', ['series_id' => $series]);
            $I->deleteFromDatabase('wp_pausatf_grand_prix_events', ['series_id' => $series]);
            $I->deleteFromDatabase('wp_pausatf_grand_prix_series', ['id' => $series]);
        }
        foreach (array_merge($this->pages, $this->events) as $post) {
            $I->deleteFromDatabase('wp_posts', ['ID' => $post]);
        }
        $this->events = $this->pages = $this->series = [];
    }

    public function legacyResultsAndLeaderboardTablesAreAccessible(AcceptanceTester $I): void
    {
        $event = $this->createEvent($I, 'Shortcode results ' . bin2hex(random_bytes(4)));
        $I->haveInDatabase('wp_pausatf_results', [
            'event_id' => $event,
            'place' => 1,
            'athlete_name' => 'Leaderboard Runner',
            'division' => 'OPEN',
            'time_display' => '10:00',
            'points' => 100,
        ]);
        $page = $this->createPage($I, '<div class="e2e-event-results">[pausatf_results event_id="' . $event . '"]</div>'
            . '<div class="e2e-leaderboard">[pausatf_leaderboard division="OPEN"]</div>');

        $I->amOnPage('/?page_id=' . $page);
        $I->see('Leaderboard Runner', '.e2e-event-results');
        $I->see('Leaderboard Runner', '.e2e-leaderboard');
        $I->waitForJS("return [...document.querySelectorAll('.e2e-leaderboard thead th')].every(header => header.scope === 'col') && document.querySelector('.e2e-leaderboard tbody th[scope=\"row\"]')", 5);
        $I->assertNoAxeViolations('.e2e-event-results', 'table', 'Legacy event results');
        $I->assertNoAxeViolations('.e2e-leaderboard', 'table', 'Points leaderboard');
    }

    public function grandPrixStandingsTableIsAccessible(AcceptanceTester $I): void
    {
        $slug = 'accessibility-' . bin2hex(random_bytes(4));
        $series = $I->haveInDatabase('wp_pausatf_grand_prix_series', [
            'name' => 'Accessibility Series',
            'slug' => $slug,
            'season_year' => 2026,
            'scoring_system' => 'place',
            'place_points' => '{}',
            'bonus_points' => '{}',
            'divisions' => '["OPEN"]',
            'min_races' => 0,
            'drop_worst' => 0,
            'status' => 'active',
        ]);
        $this->series[] = $series;
        $I->haveInDatabase('wp_pausatf_grand_prix_standings', [
            'series_id' => $series,
            'athlete_name' => 'Grand Prix Runner',
            'gender' => 'M',
            'division' => 'OPEN',
            'total_points' => 100,
            'races_completed' => 1,
            'rank_position' => 1,
            'results_data' => '[]',
        ]);
        $page = $this->createPage($I, '<div class="e2e-grand-prix">[pausatf_grand_prix series="' . $slug . '" year="2026"]</div>');

        $I->amOnPage('/?page_id=' . $page);
        $I->see('Grand Prix Runner', '.e2e-grand-prix');
        $I->waitForJS("return [...document.querySelectorAll('.e2e-grand-prix thead th')].every(header => header.scope === 'col') && document.querySelector('.e2e-grand-prix tbody th[scope=\"row\"]')", 5);
        $I->assertNoAxeViolations('.e2e-grand-prix', 'table', 'Grand Prix standings');
    }

    public function certificateAndShareActionsAreAccessible(AcceptanceTester $I): void
    {
        $event = $this->createEvent($I, 'Certificate event ' . bin2hex(random_bytes(4)));
        $result = $I->haveInDatabase('wp_pausatf_results', [
            'event_id' => $event,
            'place' => 1,
            'athlete_name' => 'Certificate Runner',
            'division' => 'OPEN',
            'time_display' => '10:00',
            'points' => 100,
        ]);
        $page = $this->createPage($I, '<div class="e2e-certificates">'
            . '[pausatf_certificate_download result_id="' . $result . '"] '
            . '[pausatf_share_result result_id="' . $result . '"]</div>');

        $I->amOnPage('/?page_id=' . $page);
        $I->see('Download Certificate', '.e2e-certificates');
        $I->see('Share on Twitter', '.e2e-certificates');
        $I->assertVisibleControlsAreAccessible('.e2e-certificates', '.pausatf-certificate-btn', 'Certificate and share actions');
        $I->assertNoAxeViolations('.e2e-certificates', '.pausatf-certificate-btn', 'Certificate and share actions');
    }

    public function linkedAthleteDashboardIsAccessible(AcceptanceTester $I): void
    {
        $name = 'Dashboard Runner ' . bin2hex(random_bytes(4));
        $this->athlete = $I->haveInDatabase('wp_posts', $this->postDefaults() + [
            'post_type' => 'pausatf_athlete',
            'post_title' => $name,
            'post_name' => 'dashboard-' . bin2hex(random_bytes(4)),
            'post_content' => '',
        ]);
        $event = $this->createEvent($I, 'Dashboard event ' . bin2hex(random_bytes(4)));
        $I->haveInDatabase('wp_pausatf_results', [
            'event_id' => $event,
            'athlete_id' => $this->athlete,
            'athlete_name' => $name,
            'place' => 1,
            'division' => 'OPEN',
            'time_display' => '10:00',
            'points' => 100,
        ]);
        $user = $I->loginAsRaceDirector();
        $I->haveInDatabase('wp_usermeta', [
            'user_id' => $user,
            'meta_key' => '_pausatf_athlete_id',
            'meta_value' => (string) $this->athlete,
        ]);
        $page = $this->createPage($I, '[pausatf_athlete_dashboard]');

        $I->amOnPage('/?page_id=' . $page);
        $I->see($name, '.pausatf-athlete-dashboard');
        $I->see('Dashboard event', '.results-list');
        $I->assertVisibleControlsAreAccessible('.pausatf-athlete-dashboard', '.dashboard-nav a', 'Linked athlete dashboard');
        $I->assertNoAxeViolations('.pausatf-athlete-dashboard', '.dashboard-nav a', 'Linked athlete dashboard');
    }

    public function upcomingAndRetiredSanctionsViewsAreAccessible(AcceptanceTester $I): void
    {
        $page = $this->createPage($I, '<div class="e2e-upcoming">[pausatf_upcoming]</div>'
            . '<div class="e2e-sanctions">[pausatf_sanction_form] [pausatf_my_sanctions] [pausatf_sanctioned_events]</div>');

        $I->amOnPage('/?page_id=' . $page);
        $I->assertVisibleControlsAreAccessible('.e2e-upcoming', 'a', 'Upcoming events');
        $I->assertNoAxeViolations('.e2e-upcoming', 'a', 'Upcoming events');
        $I->seeAttributeEquals('rel', 'noopener', '.e2e-upcoming a[target="_blank"]');
        $I->assertVisibleControlsAreAccessible('.e2e-sanctions', 'a', 'Retired sanctions notices');
        $I->assertNoAxeViolations('.e2e-sanctions', 'a', 'Retired sanctions notices');
    }

    private function createPage(AcceptanceTester $I, string $content): int
    {
        $page = $I->haveInDatabase('wp_posts', $this->postDefaults() + [
            'post_type' => 'page',
            'post_title' => 'Public shortcode accessibility',
            'post_name' => 'public-shortcodes-' . bin2hex(random_bytes(5)),
            'post_content' => $content,
        ]);
        $this->pages[] = $page;
        return $page;
    }

    private function createEvent(AcceptanceTester $I, string $title): int
    {
        $event = $I->haveInDatabase('wp_posts', $this->postDefaults() + [
            'post_type' => 'pausatf_event',
            'post_title' => $title,
            'post_name' => 'event-' . bin2hex(random_bytes(5)),
            'post_content' => '',
        ]);
        $this->events[] = $event;
        return $event;
    }

    /** @return array<string, string> */
    private function postDefaults(): array
    {
        $date = gmdate('Y-m-d H:i:s', time() - 60);
        return [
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
    }
}
