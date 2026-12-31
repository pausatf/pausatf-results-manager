<?php
/** Standings and rankings read only published, password-free events, and drop withdrawn ones. */

namespace {
    if (!function_exists('get_option')) {
        function get_option($name, $default = false) {
            return $GLOBALS['pausatf_test_options'][$name] ?? $default;
        }
    }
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
            public string $post_title = '';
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
        $GLOBALS['pausatf_test_options']['pausatf_results_rankings_schema'] = 1;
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

    public function test_rankings_merge_an_athletes_spellings_and_keep_homonyms_apart(): void {
        $this->db->db->exec("DELETE FROM wp_pausatf_results");
        $this->db->db->exec("INSERT INTO wp_pausatf_results (event_id,athlete_id,athlete_name,sex,division,place,time_seconds) VALUES
            (1,NULL,'Pat O''Neil','M','OPEN',1,900), (1,NULL,'PAT O NEIL','M','OPEN',2,950),
            (1,11,'Sam Lee','M','OPEN',3,960), (1,12,'Sam Lee','M','OPEN',4,970)");

        self::assertSame(3, (new RankingSystem())->generate_rankings('5K', 'M', 'OPEN'));

        $rows = $this->db->db->query('SELECT athlete_name, best_performance, performances_count, athlete_key
            FROM wp_pausatf_rankings ORDER BY best_performance')->fetchAll(\PDO::FETCH_NUM);
        self::assertSame(["Pat O'Neil", 900.0, 2, 'name:pat o neil'], [$rows[0][0], (float) $rows[0][1], (int) $rows[0][2], $rows[0][3]]);
        self::assertSame(['rm:11', 'rm:12'], [$rows[1][3], $rows[2][3]]);
    }

    public function test_a_profile_takes_the_unlinked_rows_that_carry_its_name(): void {
        $this->db->db->exec("DELETE FROM wp_pausatf_results");
        $this->db->db->exec("INSERT INTO wp_pausatf_results (event_id,athlete_id,athlete_name,sex,division,place,time_seconds) VALUES
            (1,NULL,'Kim Roe','M','OPEN',1,900), (1,21,'Kim Roe','M','OPEN',2,950)");

        self::assertSame(1, (new RankingSystem())->generate_rankings('5K', 'M', 'OPEN'));
        self::assertSame([['rm:21', 21]], $this->db->db->query('SELECT athlete_key, athlete_id FROM wp_pausatf_rankings')
            ->fetchAll(\PDO::FETCH_NUM));
    }

    public function test_an_event_withdrawn_after_a_replacement_import_leaves_the_rankings(): void {
        (new RankingSystem())->generate_rankings('5K', 'M', 'OPEN');
        // The replacement import gives the same performance a new result id.
        $this->db->db->exec("UPDATE wp_pausatf_results SET id = 90 WHERE id = 1;
            UPDATE wp_posts SET post_status = 'draft' WHERE ID = 1");

        (new RankingSystem())->remove_event(1);

        self::assertSame([], $this->names('wp_pausatf_rankings'));
    }

    public function test_permanently_deleting_an_event_rescores_its_series(): void {
        eval('namespace PAUSATF\\Results; function get_post_type($id) { return "pausatf_event"; }');
        $grand_prix = new GrandPrix();
        $grand_prix->calculate_standings(7);

        $grand_prix->on_before_event_deleted(1);
        $this->db->db->exec("DELETE FROM wp_pausatf_grand_prix_events WHERE event_id = 1;
            DELETE FROM wp_pausatf_results WHERE event_id = 1; DELETE FROM wp_posts WHERE ID = 1");
        $grand_prix->on_event_deleted(1);

        self::assertSame([], $this->names('wp_pausatf_grand_prix_standings'));
    }

    public function test_age_graded_rankings_do_not_take_a_longer_race_for_a_shorter_one(): void {
        $this->db->db->exec("UPDATE wp_posts SET post_title = 'Open 15K' WHERE ID = 1");
        $this->db->db->exec('UPDATE wp_pausatf_results SET athlete_age = 40');
        $GLOBALS['pausatf_test_options'][\PAUSATF\Results\AgeGrading::OPTION] = [
            'edition' => 'test fixture', 'source' => 'synthetic',
            'events' => ['5K' => ['M' => ['standard_seconds' => 800, 'factors' => ['40' => 0.9]]]],
        ];

        self::assertSame(0, (new RankingSystem())->generate_age_graded_rankings('5K', 'M'));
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
