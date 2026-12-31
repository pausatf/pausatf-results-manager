<?php
/** A season is set up from WP-CLI, and a slug without a year means its latest season. */

namespace {
    if (!function_exists('get_option')) {
        function get_option($name, $default = false) {
            return $name === 'pausatf_results_gp_schema' ? 3 : $default;
        }
    }
}

namespace PAUSATF\Results\Tests {

use PAUSATF\Results\GrandPrix;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GrandPrixCliTest extends TestCase {
    private PublicResultsWpdb $db;

    protected function setUp(): void {
        if (!class_exists(\Pdo\Sqlite::class)) {
            self::markTestSkipped('pdo_sqlite is not available.');
        }
        require_once __DIR__ . '/fixtures/results-query-db.php';
        require_once __DIR__ . '/fixtures/wp-cli.php';
        require_once __DIR__ . '/../includes/class-grand-prix.php';
        $pdo = new \Pdo\Sqlite('sqlite::memory:');
        $GLOBALS['wpdb'] = $this->db = new PublicResultsWpdb($pdo);
        $pdo->exec('CREATE TABLE wp_pausatf_grand_prix_series (id INTEGER PRIMARY KEY, name TEXT, slug TEXT, season_year INTEGER,
            scoring_system TEXT, place_points TEXT, min_races INTEGER, max_races INTEGER, drop_worst INTEGER,
            bonus_points TEXT, divisions TEXT, status TEXT, ruleset TEXT, series_part TEXT, scheduled_races INTEGER, UNIQUE (slug, season_year))');
    }

    /** @param array<string, mixed> $options */
    private function run_command(string $command, array $options, array $args = []): void {
        \WP_CLI::$commands['pausatf-results grand-prix ' . $command]($args, $options);
    }

    public function test_create_defaults_to_the_latest_season_for_a_slug(): void {
        $this->run_command('create', ['name' => 'Road', 'year' => '2026', 'slug' => 'road', 'ruleset' => 'pa_road_2026']);
        $this->run_command('create', ['name' => 'Road', 'year' => '2027', 'slug' => 'road', 'ruleset' => 'pa_road_2026', 'races' => '12']);

        $grand_prix = GrandPrix::instance();
        self::assertSame(2027, (int) $grand_prix->get_series('road')['season_year']);
        self::assertSame(2026, (int) $grand_prix->get_series('road', 2026)['season_year']);
        self::assertSame(12, (int) $grand_prix->get_series('road')['scheduled_races']);
    }

    public function test_bad_input_is_refused(): void {
        foreach ([
            ['create', ['name' => 'Road']],
            ['create', ['name' => 'Road', 'year' => '2026']],
            ['create', ['name' => 'Road', 'year' => '2026', 'ruleset' => 'pa_road_2026', 'races' => 'ten']],
            ['create', ['name' => 'Road', 'year' => '2026', 'ruleset' => 'pa_road_1999']],
            ['add-event', ['multiplier' => 'double'], [1, 2]],
            ['calculate', [], [99]],
        ] as $call) {
            try {
                $this->run_command(...$call);
                self::fail('Expected an error.');
            } catch (\RuntimeException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        self::assertSame([], \WP_CLI::$successes);
        self::assertFalse(GrandPrix::instance()->create_series(['name' => 'Road']));
    }
}
}
