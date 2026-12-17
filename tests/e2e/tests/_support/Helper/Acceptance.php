<?php

declare(strict_types=1);

namespace Helper;

use Codeception\Module;

/**
 * Acceptance Test Helper
 *
 * Custom methods for acceptance tests
 */
class Acceptance extends Module
{
    private ?int $director = null;

    /** Check common accessible-name and ID requirements on one rendered plugin screen. */
    public function assertVisibleControlsAreAccessible(string $rootSelector, string $marker, string $screen): void
    {
        $browser = $this->getModule('WebDriver');
        $browser->waitForElementVisible($marker, 10);
        $issues = $browser->executeJS(<<<'JS'
            const root = document.querySelector(arguments[0]);
            if (!root) return {rootFound: false, unnamed: [], hidden: [], duplicateIds: []};

            const visible = element => element.getClientRects().length > 0
                && getComputedStyle(element).visibility !== 'hidden';
            const controls = [...root.querySelectorAll(
                'a, button, input, select, textarea, [role="button"], [role="link"], [role="tab"]'
            )].filter(element => visible(element) && element.type !== 'hidden');
            const accessibleName = element => {
                const labelledBy = (element.getAttribute('aria-labelledby') || '').split(/\s+/)
                    .map(id => {
                        const label = document.getElementById(id);
                        return label?.getAttribute('aria-label') || label?.textContent || '';
                    }).join(' ').trim();
                const labels = [...(element.labels || [])].map(label => label.textContent).join(' ').trim();
                const type = (element.getAttribute('type') || '').toLowerCase();
                const value = element instanceof HTMLInputElement && ['button', 'submit', 'reset'].includes(type)
                    ? element.value : '';
                const imageAlt = element.getAttribute('alt') || element.querySelector('img[alt]')?.alt || '';
                const content = [...element.childNodes]
                    .filter(node => node.nodeType === Node.TEXT_NODE || (node.nodeType === Node.ELEMENT_NODE
                        && !node.matches('[aria-hidden="true"], .dashicons')))
                    .map(node => node.textContent).join(' ').trim();
                return [labelledBy, element.getAttribute('aria-label'), labels, imageAlt, value, content,
                    element.getAttribute('title')].some(name => name?.trim());
            };
            const unnamed = controls.filter(element => !accessibleName(element))
                .map(element => element.outerHTML.slice(0, 160));
            const hidden = controls.filter(element => element.closest('[aria-hidden="true"]'))
                .map(element => element.outerHTML.slice(0, 160));
            const ids = [...document.querySelectorAll('[id]')].map(element => element.id);
            const duplicateIds = [...new Set([...root.querySelectorAll('[id]')].map(element => element.id))]
                .filter(id => ids.filter(candidate => candidate === id).length > 1);
            return {rootFound: true, unnamed, hidden, duplicateIds};
            JS, [$rootSelector]);

        \PHPUnit\Framework\Assert::assertTrue($issues['rootFound'], $screen . ' must render its plugin screen root.');
        \PHPUnit\Framework\Assert::assertSame([], $issues['unnamed'], $screen . ' has visible controls without accessible names.');
        \PHPUnit\Framework\Assert::assertSame([], $issues['hidden'], $screen . ' has focusable controls hidden from assistive technology.');
        \PHPUnit\Framework\Assert::assertSame([], $issues['duplicateIds'], $screen . ' has duplicate IDs that can break labels and ARIA references.');
    }

    /** Scan the rendered plugin screen against WCAG 2.2 A/AA rules. */
    public function assertNoAxeViolations(string $rootSelector, string $marker, string $screen): void
    {
        static $axeScript;
        $axePath = getenv('AXE_SCRIPT_PATH') ?: dirname(__DIR__, 5) . '/node_modules/axe-core/axe.min.js';
        $axeScript ??= file_get_contents($axePath);
        \PHPUnit\Framework\Assert::assertNotFalse($axeScript, 'The locked axe-core script must be installed.');

        $browser = $this->getModule('WebDriver');
        $browser->waitForElementVisible($marker, 10);
        $browser->executeJS($axeScript);
        $violations = $browser->executeAsyncJS(<<<'JS'
            const done = arguments[arguments.length - 1];
            const root = document.querySelector(arguments[0]);
            if (!root) {
                done([{id: 'missing-root', impact: 'critical', help: 'Accessibility scan root was not found.', nodes: []}]);
                return;
            }
            window.axe.run(root, {
                runOnly: {type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']}
            }).then(results => done(results.violations.map(({id, impact, help, nodes}) => ({
                id,
                impact,
                help,
                nodes: nodes.map(node => ({target: node.target, summary: node.failureSummary}))
            })))).catch(error => done([{id: 'axe-execution-error', impact: 'critical', help: String(error), nodes: []}]));
            JS, [$rootSelector]);

        \PHPUnit\Framework\Assert::assertSame([], $violations, $screen . ' has WCAG 2.2 A/AA violations: ' . json_encode($violations, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /** Log in through WordPress with only the plugin's race director role. */
    public function loginAsRaceDirector(): int
    {
        $db = $this->getModule('Db');
        $name = 'director-' . bin2hex(random_bytes(8));
        $password = bin2hex(random_bytes(24));
        $this->director = $db->haveInDatabase('wp_users', [
            'user_login' => $name,
            'user_nicename' => $name,
            'display_name' => 'Race Director',
            'user_email' => $name . '@example.test',
            'user_registered' => gmdate('Y-m-d H:i:s'),
            'user_pass' => password_hash($password, PASSWORD_BCRYPT),
        ]);
        $db->haveInDatabase('wp_usermeta', [
            'user_id' => $this->director,
            'meta_key' => 'wp_capabilities',
            'meta_value' => serialize(['race_director' => true]),
        ]);
        $this->submitLogin($name, $password);
        return $this->director;
    }

    public function _after(\Codeception\TestInterface $test): void
    {
        if ($this->director !== null) {
            // WordPress adds login metadata after Codeception creates the account.
            $db = $this->getModule('Db')->_getDbh();
            $db->prepare('DELETE FROM wp_usermeta WHERE user_id = ?')->execute([$this->director]);
            $this->director = null;
        }
    }

    /** Remove only application-created data for the temporary director draft. */
    public function removeDirectorUploadFixture(int $event): void
    {
        $db = $this->getModule('Db')->_getDbh();
        $db->prepare('DELETE FROM wp_pausatf_results WHERE event_id = ?')->execute([$event]);
        $db->prepare('DELETE FROM wp_postmeta WHERE post_id = ?')->execute([$event]);
    }

    /** Clear application-created links even when the browser stops before unlinking. */
    public function removeAthleteClaimFixture(int $athlete): void
    {
        $db = $this->getModule('Db')->_getDbh();
        $db->prepare("DELETE p, m FROM wp_posts p
            JOIN wp_postmeta a ON a.post_id = p.ID AND a.meta_key = '_pausatf_athlete_id'
            JOIN wp_postmeta m ON m.post_id = p.ID
            WHERE p.post_type = 'pausatf_claim' AND a.meta_value = ?")->execute([(string) $athlete]);
        $db->prepare("DELETE FROM wp_usermeta WHERE meta_key = '_pausatf_athlete_id' AND meta_value = ?")
            ->execute([(string) $athlete]);
        $db->prepare('DELETE FROM wp_postmeta WHERE post_id = ?')->execute([$athlete]);
    }

    /** @param list<int> $pages @param list<int> $events @param list<int> $series */
    public function removePublicShortcodeFixtures(array $pages, array $events, array $series, ?int $athlete): void
    {
        if ($athlete !== null) {
            $this->removeAthleteClaimFixture($athlete);
        }

        $db = $this->getModule('Db')->_getDbh();
        foreach ($events as $event) {
            $db->prepare('DELETE FROM wp_pausatf_results WHERE event_id = ?')->execute([$event]);
        }
        foreach ($series as $id) {
            $db->prepare('DELETE FROM wp_pausatf_grand_prix_standings WHERE series_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM wp_pausatf_grand_prix_events WHERE series_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM wp_pausatf_grand_prix_series WHERE id = ?')->execute([$id]);
        }
        foreach (array_merge($pages, $events, $athlete === null ? [] : [$athlete]) as $post) {
            $db->prepare('DELETE FROM wp_posts WHERE ID = ?')->execute([$post]);
        }
    }

    /** Remove the release fixture before its source to satisfy archive foreign keys. */
    public function removePublishedArchiveFixture(?int $release, ?int $source, ?int $page): void
    {
        $db = $this->getModule('Db')->_getDbh();
        if ($release !== null) {
            $db->prepare('DELETE FROM wp_pausatf_archive_releases WHERE id = ?')->execute([$release]);
        }
        if ($source !== null) {
            $db->prepare('DELETE FROM wp_pausatf_archive_sources WHERE id = ?')->execute([$source]);
        }
        if ($page !== null) {
            $db->prepare('DELETE FROM wp_posts WHERE ID = ?')->execute([$page]);
        }
    }

    /** Codeception removes fixture rows, but the application inserts its own history. */
    public function removeCorrectionHistoryFixture(int $event): void
    {
        $db = $this->getModule('Db')->_getDbh();
        $statement = $db->prepare("DELETE FROM wp_postmeta WHERE post_id = ? AND meta_key = '_pausatf_result_change'");
        $statement->execute([$event]);
    }

    /** Remove only the webhook and delivery log created by the admin fixture. */
    public function removeWebhookFixture(int $webhook): void
    {
        $db = $this->getModule('Db')->_getDbh();
        $db->prepare('DELETE FROM wp_pausatf_webhook_logs WHERE webhook_id = ?')->execute([$webhook]);
        $db->prepare('DELETE FROM wp_pausatf_webhooks WHERE id = ?')->execute([$webhook]);
    }

    /** Remove only the event created by an admin HTML upload fixture. */
    public function removeImportedHtmlFixture(string $sourceFile): void
    {
        $db = $this->getModule('Db')->_getDbh();
        $statement = $db->prepare("SELECT post_id FROM wp_postmeta WHERE meta_key = '_pausatf_source_file' AND meta_value = ?");
        $statement->execute([$sourceFile]);
        foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $event) {
            foreach (['wp_pausatf_results' => 'event_id', 'wp_postmeta' => 'post_id', 'wp_term_relationships' => 'object_id'] as $table => $column) {
                $delete = $db->prepare("DELETE FROM {$table} WHERE {$column} = ?");
                $delete->execute([$event]);
            }
            $delete = $db->prepare('DELETE FROM wp_posts WHERE ID = ?');
            $delete->execute([$event]);
        }
    }

    /**
     * Login to WordPress admin
     */
    public function loginAsAdmin(): void
    {
        $this->submitLogin(getenv('WP_ADMIN_USERNAME') ?: 'admin', getenv('WP_ADMIN_PASSWORD') ?: 'admin');
    }

    private function submitLogin(string $name, string $password): void
    {
        $browser = $this->getModule('WebDriver');
        $browser->amOnPage('/wp-login.php');
        $browser->waitForJS('return document.readyState === "complete"', 30);
        $browser->waitForElementVisible('#user_pass', 10);
        // WordPress selects the username after a delay. Set both fields and
        // submit the real form in one browser task so focus cannot interrupt typing.
        $browser->executeJS(
            'document.querySelector("#user_login").value = arguments[0];'
            . 'document.querySelector("#user_pass").value = arguments[1];'
            . 'document.querySelector("#loginform").requestSubmit(document.querySelector("#wp-submit"));',
            [$name, $password]
        );
        $browser->waitForElement('#wpadminbar', 10);
    }

    /**
     * Navigate to plugin settings page
     */
    public function goToPluginSettings(): void
    {
        $I = $this->getModule('WebDriver');

        $I->amOnPage('/wp-admin/admin.php?page=pausatf-settings');
        $I->waitForElement('.pausatf-settings-wrap', 10);
    }

    /**
     * Navigate to plugin results page
     */
    public function goToResultsPage(): void
    {
        $I = $this->getModule('WebDriver');

        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results');
        $I->waitForElement('.wrap', 10);
    }

    /**
     * Navigate to plugin events page
     */
    public function goToEventsPage(): void
    {
        $I = $this->getModule('WebDriver');

        $I->amOnPage('/wp-admin/admin.php?page=pausatf-events');
        $I->waitForElement('.wrap', 10);
    }

    /**
     * Navigate to SPARQL query page
     */
    public function goToSparqlPage(): void
    {
        $I = $this->getModule('WebDriver');

        $I->amOnPage('/wp-admin/admin.php?page=pausatf-semantic');
        $I->waitForElement('.pausatf-semantic-wrap', 10);
    }

    /**
     * Check if a plugin feature is enabled
     */
    public function seeFeatureEnabled(string $featureId): void
    {
        $I = $this->getModule('WebDriver');

        $this->goToPluginSettings();
        $I->click('a[href="#features"]');
        $I->waitForElement("#feature-{$featureId}", 5);
        $I->seeCheckboxIsChecked("#feature-{$featureId}");
    }

    /**
     * Enable a plugin feature
     */
    public function enableFeature(string $featureId): void
    {
        $I = $this->getModule('WebDriver');

        $this->goToPluginSettings();
        $I->click('a[href="#features"]');
        $I->waitForElement("#feature-{$featureId}", 5);

        if (!$I->grabAttributeFrom("#feature-{$featureId}", 'checked')) {
            $I->click("#feature-{$featureId}");
            $I->click('input[type="submit"]');
            $I->waitForElement('.notice-success', 10);
        }
    }

    /**
     * Disable a plugin feature
     */
    public function disableFeature(string $featureId): void
    {
        $I = $this->getModule('WebDriver');

        $this->goToPluginSettings();
        $I->click('a[href="#features"]');
        $I->waitForElement("#feature-{$featureId}", 5);

        if ($I->grabAttributeFrom("#feature-{$featureId}", 'checked')) {
            $I->click("#feature-{$featureId}");
            $I->click('input[type="submit"]');
            $I->waitForElement('.notice-success', 10);
        }
    }

    /**
     * Create an event via the admin
     */
    public function createEvent(array $eventData): void
    {
        $I = $this->getModule('WebDriver');

        $this->goToEventsPage();
        $I->click('Add New Event');
        $I->waitForElement('#event-form', 10);

        if (isset($eventData['name'])) {
            $I->fillField('#event_name', $eventData['name']);
        }
        if (isset($eventData['date'])) {
            $I->fillField('#event_date', $eventData['date']);
        }
        if (isset($eventData['location'])) {
            $I->fillField('#event_location', $eventData['location']);
        }

        $I->click('Save Event');
        $I->waitForElement('.notice-success', 10);
    }

    /**
     * Wait for page to fully load
     */
    public function waitForPageLoad(): void
    {
        $I = $this->getModule('WebDriver');

        $I->waitForJS('return document.readyState === "complete"', 30);
    }

    /**
     * Take a screenshot with timestamp
     */
    public function takeTimestampedScreenshot(string $name): void
    {
        $I = $this->getModule('WebDriver');

        $timestamp = date('Y-m-d_H-i-s');
        $I->makeScreenshot("{$name}_{$timestamp}");
    }
}
