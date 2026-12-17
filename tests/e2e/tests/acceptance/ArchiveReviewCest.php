<?php

declare(strict_types=1);

namespace Tests\Acceptance;

use AcceptanceTester;
use Facebook\WebDriver\WebDriverKeys;

/** Check the archive review screen before and after its additive schema install. */
final class ArchiveReviewCest
{
    private ?int $source = null;
    private ?int $release = null;
    private ?int $page = null;

    public function _after(AcceptanceTester $I): void
    {
        $I->removePublishedArchiveFixture($this->release, $this->source, $this->page);
    }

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

        $root = dirname(__DIR__, 4);
        $bundle = file_get_contents($root . '/tests/fixtures/archive-context/1996-5ka-bundle.json');
        $source = file_get_contents($root . '/tests/fixtures/archive-context/1996-5ka-excerpt.txt');
        \PHPUnit\Framework\Assert::assertNotFalse($bundle);
        \PHPUnit\Framework\Assert::assertNotFalse($source);
        $data = json_decode($bundle, true, 64, JSON_THROW_ON_ERROR);
        \PHPUnit\Framework\Assert::assertSame($data['source']['bytes'], strlen($source));
        \PHPUnit\Framework\Assert::assertSame($data['source']['sha256'], hash('sha256', $source));
        $date = gmdate('Y-m-d H:i:s');
        $this->source = $I->haveInDatabase('wp_pausatf_archive_sources', [
            'sha256' => $data['source']['sha256'],
            'byte_length' => $data['source']['bytes'],
            'format' => $data['source']['format'],
            'encoding' => $data['source']['encoding'],
            'created_at' => $date,
        ]);
        $this->release = $I->haveInDatabase('wp_pausatf_archive_releases', [
            'source_id' => $this->source,
            'competition_key' => $data['competition_key'],
            'source_path' => $data['source']['path'],
            'source_url' => null,
            'bundle_sha256' => hash('sha256', $bundle),
            'bundle_json' => $bundle,
            'producer_user_id' => 1,
            'state' => 'published',
            'supersedes_id' => null,
            'created_at' => $date,
            'published_at' => $date,
        ]);
        $this->page = $I->haveInDatabase('wp_posts', [
            'post_type' => 'page',
            'post_status' => 'publish',
            'post_title' => 'Published archive accessibility',
            'post_name' => 'published-archive-' . bin2hex(random_bytes(5)),
            'post_content' => '[pausatf_archive_release id="' . $this->release . '"]',
            'post_date' => $date,
            'post_date_gmt' => $date,
            'post_modified' => $date,
            'post_modified_gmt' => $date,
            'post_excerpt' => '',
            'post_content_filtered' => '',
            'to_ping' => '',
            'pinged' => '',
        ]);

        $I->amOnPage('/?page_id=' . $this->page);
        $I->see('gimme-shelter-5k-1996', '.pausatf-archive-context h2');
        $I->see('Christophe Impens, Albuqu', '.pausatf-archive-context');
        $I->waitForJS("return [...document.querySelectorAll('.pausatf-archive-context table thead th')].every(header => header.scope === 'col') && [...document.querySelectorAll('.pausatf-archive-context table tbody tr')].every(row => row.firstElementChild?.matches('th[scope=\"row\"]'))", 5);
        $I->waitForJS("return [...document.querySelectorAll('.pausatf-archive-table')].length > 0 && [...document.querySelectorAll('.pausatf-archive-table')].every(region => region.role === 'region' && region.tabIndex === 0 && region.getAttribute('aria-label')?.trim() !== '')", 5);
        $I->executeJS("document.body.tabIndex = -1; document.body.focus()");
        try {
            for ($attempt = 0; $attempt < 60; ++$attempt) {
                if ($I->executeJS("return document.activeElement.matches('.pausatf-archive-table')")) {
                    break;
                }
                $I->pressKey(['css' => ':focus'], WebDriverKeys::TAB);
            }
            $I->waitForJS("const region = document.querySelector('.pausatf-archive-table'); const style = getComputedStyle(region); return document.activeElement === region && region.matches(':focus-visible') && style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) >= 3", 5);
        } finally {
            $I->executeJS("document.body.removeAttribute('tabindex')");
        }
        $I->assertNoAxeViolations('.pausatf-archive-context', 'table', 'Published archive release');
        $I->resizeWindow(320, 720);
        try {
            $I->waitForJS("const region = document.querySelector('.pausatf-archive-table'); return region.scrollWidth > region.clientWidth && document.documentElement.scrollWidth <= window.innerWidth", 5);
        } finally {
            $I->resizeWindow(1920, 1080);
        }
    }
}
