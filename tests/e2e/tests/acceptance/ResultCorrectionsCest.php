<?php

declare(strict_types=1);

namespace Tests\Acceptance;

use AcceptanceTester;

class ResultCorrectionsCest
{
    private ?int $event = null;

    public function _after(AcceptanceTester $I): void
    {
        if ($this->event !== null) {
            $I->removeCorrectionHistoryFixture($this->event);
            $this->event = null;
        }
    }

    public function correctAndRestoreFinishTime(AcceptanceTester $I): void
    {
        $date = gmdate('Y-m-d H:i:s', time() - 60);
        $this->event = $I->haveInDatabase('wp_posts', [
            'post_type' => 'pausatf_event',
            'post_status' => 'publish',
            'post_date' => $date,
            'post_date_gmt' => $date,
            'post_modified' => $date,
            'post_modified_gmt' => $date,
            'post_title' => 'Winter 5K',
            'post_name' => 'corrections-' . bin2hex(random_bytes(5)),
            'post_content' => '',
            'post_excerpt' => '',
            'post_content_filtered' => '',
            'to_ping' => '',
            'pinged' => '',
        ]);
        $event = $this->event;
        $identity = [
            'event_id' => $event,
            'athlete_name' => 'María Runner',
            'bib' => '003',
            'raw_data' => '{"time":"16:30"}',
        ];
        $original = ['time_display' => '16:30', 'time_seconds' => 990, 'pace' => '5:19'];
        $identity['id'] = $I->haveInDatabase('wp_pausatf_results', $identity + $original);

        $I->loginToWordPress();
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-corrections');
        $I->fillField('#event_id', (string) $event);
        $I->fillField('#runner', '003');
        $I->click('Find results');
        $I->waitForText('María Runner', 10, '.wrap');
        $I->click('María Runner', '.wrap');
        $I->waitForText('16:30', 10, '.wrap dl');
        $I->see('Result #' . $identity['id'], '.wrap h3');
        $I->dontSeeElement('#field option[value="undo"]');
        $I->selectOption('#field', 'time_display');
        $I->fillField('#value', '16:31');
        $I->fillField('#reason', 'Timing sheet review');
        $I->click('Record change');
        $I->waitForText('Timing sheet review', 10, '.wrap ol');
        $I->see('Change recorded.', '.wrap [role="status"]');
        $I->seeInDatabase('wp_pausatf_results', $identity + [
            'time_display' => '16:31', 'time_seconds' => 991, 'pace' => null,
        ]);
        $I->selectOption('#field', 'undo');
        $I->fillField('#reason', 'Original time confirmed');
        $I->click('Record change');
        $I->waitForText('Original time confirmed', 10, '.wrap ol');
        $I->see('Change recorded.', '.wrap [role="status"]');
        $I->see('Timing sheet review', '.wrap ol');
        $I->dontSeeElement('#field option[value="undo"]');
        $I->seeInDatabase('wp_pausatf_results', $identity + $original);
        $I->click('Return to matching results');
        $I->waitForText('María Runner', 10, '.wrap ul');
        $I->seeInField('#runner', '003');
    }
}
