<?php

declare(strict_types=1);

namespace Tests\Acceptance;

use AcceptanceTester;

/** Check the archive review screen before and after its additive schema install. */
final class ArchiveReviewCest
{
    public function administratorCanUseAccessibleArchiveReviewScreen(AcceptanceTester $I): void
    {
        $I->loginToWordPress();
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-archive-review');
        $I->see('Archive review', 'h1');
        $I->see('Install the additive archive tables before staging candidates. Existing results are retained.');
        $I->assertVisibleControlsAreAccessible('.wrap', 'input[type="submit"]', 'Archive review installation');
        $I->assertNoAxeViolations('.wrap', 'input[type="submit"]', 'Archive review installation');

        $I->click('Install archive tables');
        $I->waitForText('Archive operation confirmed.', 10, '.notice-success');
        $I->see('Stage a candidate', 'h2');
        $I->assertVisibleControlsAreAccessible('.wrap', 'input[name="bundle"]', 'Archive candidate staging');
        $I->assertNoAxeViolations('.wrap', 'input[name="bundle"]', 'Archive candidate staging');
    }
}
