<?php
/** Standings and rankings read only published, password-free events, and drop withdrawn ones. */

namespace {
    if (!class_exists('WP_Post')) {
        class WP_Post {
            public function __construct(object $data) {
                foreach (get_object_vars($data) as $key => $value) {
                    $this->$key = $value;
                }
            }
            public string $post_type = '';
            public string $post_status = '';
            public string $post_password = '';
        }
    }
}

namespace PAUSATF\Results\Tests {

use PAUSATF\Results\GrandPrix;
use PAUSATF\Results\RankingSystem;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PublicStandingsTest extends TestCase {
    private PublicResultsWpdb $db;

    protected function setUp(): void {
        if (!class_exists(\Pdo\Sqlite::class)) {
            self::markTestSkipped('pdo_sqlite is not available.');
        }
        require_once __DIR__ . '/fixtures/results-query-db.php';
        foreach (['event-date', 'age-grading', 'grand-prix', 'ranking-system'] as $name) {
            require_once __DIR__ . '/../includes/class-' . $name . '.php';
        }
        require_once __DIR__ . '/../includes/rules/class-usatf-rules-engine.php';
        $pdo = new \Pdo\Sqlite('sqlite::memory:');
        $pdo->createFunction('LEFT', static fn($v, $n) => $v === null ? null : substr($v, 0, $n), 2);
        $pdo->createFunction('regexp', static fn($pattern, $text) => preg_match('~' . $pattern . '~', $text ?? ''), 2);
        $GLOBALS['wpdb'] = $this->db = new PublicResultsWpdb($pdo);
        $pdo->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_password TEXT, post_title TEXT);
            CREATE TABLE wp_postmeta (post_id INTEGER, meta_key TEXT, meta_value TEXT);
            INSERT INTO wp_posts VALUES (1,'pausatf_event','publish','','Open 5K'),
                (2,'pausatf_event','draft','','Draft 5K'), (3,'pausatf_event','publish','set','Protected 5K');
            CREATE TABLE wp_pausatf_results (id INTEGER PRIMARY KEY, event_id INTEGER, athlete_id INTEGER,
                athlete_name TEXT, sex TEXT, division TEXT, athlete_age INTEGER, place INTEGER,
                time_seconds INTEGER, time_display TEXT, club TEXT);
            INSERT INTO wp_pausatf_results VALUES
                (1,1,NULL,'Shown','M','OPEN',30,1,1000,'16:40',''), (2,2,NULL,'Drafted','M','OPEN',30,1,900,'15:00',''),
                (3,3,NULL,'Protected','M','OPEN',30,1,800,'13:20','');
            CREATE TABLE wp_pausatf_grand_prix_series (id INTEGER PRIMARY KEY, slug TEXT, season_year INTEGER,
                place_points TEXT, bonus_points TEXT, divisions TEXT, ruleset TEXT, min_races INTEGER, max_races INTEGER, drop_worst INTEGER);
            INSERT INTO wp_pausatf_grand_prix_series VALUES (7,'road',2026,'[100,90]','{}','[\"OPEN\"]','',0,NULL,0);
            CREATE TABLE wp_pausatf_grand_prix_events (series_id INTEGER, event_id INTEGER, event_order INTEGER, multiplier REAL);
            INSERT INTO wp_pausatf_grand_prix_events VALUES (7,1,1,1), (7,2,2,1), (7,3,3,1);
            CREATE TABLE wp_pausatf_grand_prix_standings (series_id INTEGER, athlete_id INTEGER, athlete_name TEXT,
                athlete_key TEXT, verified INTEGER, division TEXT, gender TEXT, total_points REAL,
                races_completed INTEGER, rank_position INTEGER, results_data TEXT);
            CREATE TABLE wp_pausatf_rankings (ranking_type TEXT, season_year INTEGER, event TEXT, venue_type TEXT,
                gender TEXT, division_code TEXT, rank_position INTEGER, athlete_id INTEGER, athlete_name TEXT,
                athlete_key TEXT, best_performance REAL, best_performance_display TEXT, best_result_id INTEGER,
                best_date TEXT, performances_count INTEGER)");
    }

    /** @return list<string> */
    private function names(string $table): array {
        return $this->db->db->query("SELECT athlete_name FROM {$table} ORDER BY athlete_name")->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function test_draft_and_protected_events_are_neither_scored_nor_ranked(): void {
        $grand_prix = new GrandPrix();

        self::assertSame(1, $grand_prix->calculate_standings(7));
        self::assertSame(['Shown'], $this->names('wp_pausatf_grand_prix_standings'));
        self::assertCount(1, $grand_prix->get_series_events(7));

        self::assertSame(1, (new RankingSystem())->generate_rankings('5K', 'M', 'OPEN'));
        self::assertSame(['Shown'], $this->names('wp_pausatf_rankings'));
    }

    public function test_withdrawing_the_last_public_event_clears_its_standings_and_rankings(): void {
        $grand_prix = new GrandPrix();
        $grand_prix->calculate_standings(7);
        (new RankingSystem())->generate_rankings('5K', 'M', 'OPEN');
        $post = static fn(string $password): \WP_Post => new \WP_Post((object) [
            'post_type' => 'pausatf_event', 'post_status' => 'publish', 'post_password' => $password,
        ]);
        $this->db->db->exec("UPDATE wp_posts SET post_password = 'set' WHERE ID = 1");

        $grand_prix->on_event_saved(1, $post('set'), true, $post(''));
        RankingSystem::on_event_saved(1, $post('set'), true, $post(''));

        self::assertSame([], $this->names('wp_pausatf_grand_prix_standings'));
        self::assertSame([], $this->names('wp_pausatf_rankings'));
    }
}
}
