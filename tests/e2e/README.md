# PAUSATF Results Manager E2E Tests

## Quick Start

From the repository root, run the API and browser suites and check database recovery.

```sh
tests/e2e/scripts/run-docker.sh
```

The launcher needs Bash, OpenSSL, Docker and Compose with `up --wait`. Each invocation generates credentials, a unique project name, private volumes and loopback ports selected by Docker. WordPress, MySQL 8.4 and Selenium communicate on an internal network. The script waits for health checks and sets up WordPress through WP-CLI. It removes the project's containers, volumes, network and local runner image on exit. Shared images and other projects stay in place.

The runner uses PHP 8.4 and `www-data` (UID 33). It reads live tests through a read-only mount. Use a disposable checkout with files readable and directories traversable by the container users. For restrictive local permissions, make a fresh checkout with a standard umask of `022` instead of changing the original tree. Keep the two tracked `.gitignore` files so Docker can mount writable directories on a fresh checkout. Codeception builds actors in an anonymous volume and saves reports in the project's `test_results` volume. The launcher rebuilds the image and removes these volumes. Export any needed reports before recreating an older project's root-owned volume.

## Recovery check

The WordPress and WP-CLI containers mount a test-only must-use plugin that suppresses mail, including profile claim notifications. The standalone GitHub Actions job installs the same plugin. Both setups verify the mail filter before activating Results Manager. When running browser tests outside Docker, use a disposable installation with mail delivery disabled.

The REST tests expect an empty result table. After Codeception finishes, WP-CLI imports three fictional 5Ks through `CanonicalEventService`. The 360 rows include ties, non-finishers, accented names, club names with punctuation, leading zeroes in bibs and source line numbers. The recovery fixture also records and reverses a result correction so the backup contains a valid immutable history.

The MySQL container holds a logical backup of `wordpress_test` in memory and loads it into a unique database on the same server. The check counts events, bibs, non-finishers, source rows and valid correction history entries in both databases. It compares SHA-256 digests of ordered schema and data dumps, including WordPress posts, metadata, options, result IDs and correction history. WP-CLI then reads the restored history, applies another correction and reverses it, confirming that the original result values and audit entries remain intact. The schema comparison treats an explicit `CHARACTER SET utf8mb4` before a matching UTF-8 collation as equivalent to the implicit form MySQL can print. The comparison retains the collation and all inserted data. A failed dump, incomplete restore, correction failure or mismatch fails the run. The scripts remove only the database they created. They never export the backup as a test artifact.

This covers a database round trip on a disposable server. Recovery of uploaded source files, externally stored review evidence and production backups still requires separate testing.

## Local Development

The browser acceptance suite uses the locked `axe-core` package from the repository root. Run `npm ci` from the repository root before the commands below, including before the isolated Docker runner.

Run these commands from `tests/e2e` against a disposable local WordPress installation.

1. Copy the template. Replace the Compose service names with the addresses of the disposable test services. Set the local test credentials and save the file using shell-compatible assignments.
   ```bash
   cp .env.example .env
   ```

2. Install the locked dependencies.
   ```bash
   composer install
   ```

3. Export the settings before Codeception loads its suite configuration.
   ```bash
   set -a
   . ./.env
   set +a
   export WEBDRIVER_HOST=127.0.0.1
   vendor/bin/codecept build
   ```

4. Run the suites.
   ```bash
   vendor/bin/codecept run
   ```

   Set `WEBDRIVER_HOST` to the Selenium/ChromeDriver host. Docker Compose sets it to `chrome`. Native CI uses `127.0.0.1`.

   For local API tests, provision the temporary REST credentials against the disposable WordPress installation before running Codeception, then clean them up:
   ```bash
   wp --path=/path/to/disposable-wordpress config set WP_ENVIRONMENT_TYPE local
   export WP_REST_AUTH_JSON="$(wp --path=/path/to/disposable-wordpress eval-file "$PWD/scripts/provision-rest-auth.php")"
   vendor/bin/codecept run api
   WP_REST_AUTH_JSON="$WP_REST_AUTH_JSON" wp --path=/path/to/disposable-wordpress eval-file "$PWD/scripts/cleanup-rest-auth.php"
   unset WP_REST_AUTH_JSON
   ```

## Test Suites

### Acceptance Tests
Browser-based tests using Selenium WebDriver.

```bash
# Docker, from the repository root
tests/e2e/scripts/run-docker.sh acceptance

# Local, from tests/e2e
vendor/bin/codecept run acceptance
```

### API Tests
REST API and SPARQL endpoint tests.

The import permission test provisions disposable WordPress application passwords
for an administrator, subscriber and race director, checks both import routes over
HTTP, then revokes the passwords and removes the temporary users.

```bash
# Docker, from the repository root
tests/e2e/scripts/run-docker.sh api

# Local, from tests/e2e
vendor/bin/codecept run api
```

## Test Structure

```
tests/e2e/
├── Dockerfile               # Test runner image
├── codeception.yml          # Codeception configuration
├── composer.json            # PHP dependencies
├── .env.example             # Environment variables template
├── scripts/
│   ├── run-docker.sh        # Isolated Docker run
│   ├── setup-wordpress.sh   # WordPress setup
│   ├── seed-recovery.php    # Synthetic events and results
│   └── verify-restore.sh    # Backup and restore checks
└── tests/
    ├── _bootstrap.php       # Test bootstrap
    ├── _data/
    │   └── dump.sql         # Test database fixtures
    ├── _support/
    │   ├── Helper/
    │   │   ├── Acceptance.php
    │   │   └── Api.php
    │   ├── AcceptanceTester.php
    │   └── ApiTester.php
    ├── acceptance/
    │   ├── PluginActivationCest.php
    │   ├── FeatureManagementCest.php
    │   └── AdminPagesCest.php
    └── api/
        ├── RestApiCest.php
        ├── SparqlApiCest.php
        └── RdfApiCest.php
```

## Services

The [Compose file](../../docker-compose.yml) defines WordPress, MySQL, WP-CLI, Selenium and the Codeception runner. Mailhog is optional and stays off during the automated run. The app uses `http://wordpress` inside the project. Local and native CI runs use their own WordPress URL.

## Writing Tests

### Acceptance Test Example

```php
<?php
class MyFeatureCest
{
    public function _before(AcceptanceTester $I): void
    {
        $I->loginToWordPress();
    }

    public function testSomething(AcceptanceTester $I): void
    {
        $I->wantTo('test some feature');
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results');
        $I->see('PAUSATF Results');
    }
}
```

### API Test Example

```php
<?php
class MyApiCest
{
    public function testEndpoint(ApiTester $I): void
    {
        $I->wantTo('test an API endpoint');
        $I->sendGet('/wp-json/pausatf/v1/divisions');
        $I->seeResponseCodeIs(200);
        $I->seeResponseIsJson();
    }
}
```

## CI and debugging

The [E2E workflow](../../.github/workflows/e2e-tests.yml) runs the native API, acceptance and database recovery checks for pushes and pull requests to `main`. Those runs use PHP 8.4, WordPress 7.2, ChromeDriver and a MySQL 8.4 service. A manual dispatch accepts a WordPress `X.Y` or `X.Y.Z` version for the native job. Its default is 7.2; the Compose job runs only when the selected version is 7.2. Use a manual dispatch with 6.0 to check the declared minimum WordPress version without adding another job to normal CI. The native job retains Codeception output and server logs. The Compose job retains WordPress and Selenium service logs.

The Compose image can also be selected with `WP_VERSION`. Its `6` alias uses the current WordPress 6.x image on PHP 8.4; Docker Hub does not publish an exact `6.0-php8.4-apache` image, so use the native workflow input to test WordPress 6.0.

For a local failure, read the first failing command and the service status printed before cleanup. Run the affected suite by name to reproduce it on a fresh project. Local Codeception writes screenshots and reports to `tests/e2e/tests/_output/`. The isolated launcher removes its test volume after the run.
