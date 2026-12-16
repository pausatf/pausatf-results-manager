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

    /** Codeception removes fixture rows, but the application inserts its own history. */
    public function removeCorrectionHistoryFixture(int $event): void
    {
        $db = $this->getModule('Db')->_getDbh();
        $statement = $db->prepare("DELETE FROM wp_postmeta WHERE post_id = ? AND meta_key = '_pausatf_result_change'");
        $statement->execute([$event]);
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
