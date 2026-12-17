<?php
declare(strict_types=1);

namespace Tests\Acceptance;

use AcceptanceTester;

final class AthleteClaimsCest
{
    private ?int $athlete = null;

    public function _after(AcceptanceTester $I): void
    {
        if ($this->athlete !== null) {
            $I->removeAthleteClaimFixture($this->athlete);
            $this->athlete = null;
        }
    }

    public function submitReviewAndDisconnectAProfile(AcceptanceTester $I): void
    {
        $name = 'Claim Runner ' . bin2hex(random_bytes(5));
        $date = gmdate('Y-m-d H:i:s', time() - 60);
        $post = [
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
        $page = $I->haveInDatabase('wp_posts', $post + [
            'post_type' => 'page',
            'post_name' => 'claims-' . bin2hex(random_bytes(4)),
            'post_title' => 'Account results',
            'post_content' => '[pausatf_my_results]',
        ]);
        $athlete = $I->haveInDatabase('wp_posts', $post + [
            'post_type' => 'pausatf_athlete',
            'post_name' => 'athlete-' . bin2hex(random_bytes(4)),
            'post_title' => $name,
            'post_content' => '',
        ]);
        $this->athlete = $athlete;
        $url = '/?page_id=' . $page;
        $I->amOnPage($url);
        $I->see('Please log in to view your results.');
        $I->loginToWordPress();
        $I->amOnPage($url);
        $I->assertVisibleControlsAreAccessible('.pausatf-claim-form', 'input[name="claim_search"]', 'Athlete claim search');
        $I->assertNoAxeViolations('.pausatf-claim-form', 'input[name="claim_search"]', 'Athlete claim search');
        $I->fillField('input[name="claim_search"]', $name);
        $I->click('.pausatf-claim-form button[type="submit"]');
        $I->waitForElementVisible('.pausatf-claim-list', 10);
        $I->assertVisibleControlsAreAccessible('.pausatf-claim-form', '.pausatf-claim-list', 'Athlete claim results');
        $I->assertNoAxeViolations('.pausatf-claim-form', '.pausatf-claim-list', 'Athlete claim results');
        $I->see($name . ' (#' . $athlete . ')', '.pausatf-claim-list');
        $I->click('.pausatf-claim-btn');
        $I->waitForText('Your claim is pending review.', 10, '.pausatf-claim-form');
        $claim = $I->grabFromDatabase('wp_postmeta', 'post_id', [
            'meta_key' => '_pausatf_athlete_id',
            'meta_value' => (string) $athlete,
        ]);
        $I->amOnPage('/wp-admin/edit.php?post_type=pausatf_claim');
        $I->moveMouseOver('#post-' . $claim);
        $I->click('#post-' . $claim . ' .review a');
        $I->waitForElementVisible('select[name="decision"]', 10);
        $I->see($name, '.notice-info');
        $I->selectOption('select[name="decision"]', 'Approve claim');
        $I->click('.notice-info button.button-primary');
        $I->waitForText('Claim decision saved.', 10, '.notice-success');
        $I->amOnPage($url);
        $I->see($name, '.pausatf-my-results');
        $I->assertVisibleControlsAreAccessible('.pausatf-my-results', 'button[type="submit"]', 'My results');
        $I->assertNoAxeViolations('.pausatf-my-results', 'button[type="submit"]', 'My results');
        $I->checkOption('input[name="confirm"]');
        $I->click('.pausatf-my-results button[type="submit"]');
        $I->waitForText('Profile disconnected.', 10, '.pausatf-claim-form');
        $I->dontSeeInDatabase('wp_postmeta', ['post_id' => $athlete, 'meta_key' => '_pausatf_claimed_by']);
    }
}
