<?php
/** Exercise the public read queries against real tables without a WordPress install. */

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\AthleteDatabase;
use PAUSATF\Results\RestAPI;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/results-query-db.php';
require_once __DIR__ . '/../includes/class-event-date.php';
require_once __DIR__ . '/../includes/class-athlete-database.php';
require_once __DIR__ . '/../includes/class-public-results.php';

#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class PublicResultsTest extends TestCase {
    private ?object $saved = null;

    protected function setUp(): void {
        require_once __DIR__ . '/fixtures/results-rest-doubles.php';
        require_once __DIR__ . '/../public/class-rest-api.php';
        $this->saved = $GLOBALS['wpdb'] ?? null;
        if (!class_exists(\Pdo\Sqlite::class)) {
            self::markTestSkipped('pdo_sqlite is not available.');
        }
        $db = new \Pdo\Sqlite('sqlite::memory:');
        $db->createFunction('LEFT', static fn($v, $n) => $v === null ? null : substr($v, 0, $n), 2);
        $db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_title TEXT, post_status TEXT, post_password TEXT);
            INSERT INTO wp_posts VALUES
            (1,'pausatf_event','First','publish',''), (2,'pausatf_event','Second','publish',''),
            (3,'pausatf_event','Draft','draft',''), (4,'pausatf_event','Closed','private',''),
            (5,'pausatf_event','Protected','publish','set'), (6,'page','Other','publish','');
            CREATE TABLE wp_postmeta (post_id INTEGER, meta_key TEXT, meta_value TEXT);
            CREATE TABLE wp_pausatf_results (id INTEGER PRIMARY KEY, event_id INTEGER, athlete_id INTEGER,
                athlete_name TEXT, athlete_age INTEGER, club TEXT, division TEXT, place INTEGER, points INTEGER,
                raw_data TEXT DEFAULT 'source', time_seconds INTEGER, payout INTEGER, sex TEXT, sex_listed TEXT,
                division_place INTEGER, time_display TEXT, bib TEXT, pace TEXT, created_at TEXT);
            INSERT INTO wp_pausatf_results (id,event_id,athlete_id,athlete_name,club,division,place,points) VALUES
            (1,1,10,'María Runner','A_100%','Open',1,5), (2,1,10,'María Runner','A_100%','Masters',1,2),
            (3,2,10,'María Runner','B','Open',1,3), (4,1,11,'María Runner','AX100X','Open',1,1),
            (5,1,NULL,'Alex Runner','A_100%','Open',1,2),
            (6,3,10,'María Runner','B','Open',1,50), (7,4,10,'María Runner','B','Open',1,50),
            (8,5,10,'María Runner','B','Open',1,50), (9,6,10,'María Runner','B','Open',1,50),
            (10,99,10,'María Runner','B','Open',1,50)");
        $GLOBALS['wpdb'] = new PublicResultsWpdb($db);
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = $this->saved;
    }

    private function request(array $params): \WP_REST_Request {
        $request = new \WP_REST_Request('GET');
        $request->set_query_params($params);
        return $request;
    }

    private function search(array $params): array {
        return RestAPI::instance()->search_athletes($this->request($params + ['limit' => 20]))->get_data();
    }

    public function test_search_counts_events_and_pages_namesakes_in_order(): void {
        $first = $this->search(['q' => 'Runner', 'limit' => 2]);
        self::assertSame([10, null], array_column($first['athletes'], 'athlete_id'));
        self::assertSame([2, 1], array_column($first['athletes'], 'event_count'));
        self::assertTrue($first['has_more']);
        $last = $this->search(['q' => 'Runner', 'page' => 2, 'limit' => 2]);
        self::assertSame([11], array_column($last['athletes'], 'athlete_id'));
        self::assertFalse($last['has_more']);
        self::assertSame(0, $this->search(['q' => 'Runner', 'page' => 3, 'limit' => 2])['count']);
    }

    public function test_club_filter_is_literal_and_combines_with_name(): void {
        $rows = $this->search(['club' => '_100%'])['athletes'];
        self::assertSame(['Alex Runner', 'María Runner'], array_column($rows, 'athlete_name'));
        $rows = $this->search(['club' => '_100%', 'q' => 'María'])['athletes'];
        self::assertSame([10], array_column($rows, 'athlete_id'));
        self::assertSame(1, $rows[0]['event_count']);
    }

    public function test_event_pages_preserve_ties_and_do_not_include_source_data(): void {
        $params = ['id' => 1, 'limit' => 2, 'division' => 'Open', 'q' => 'Run'];
        $api = RestAPI::instance();
        $first = $api->get_event_results($this->request($params))->get_data();
        self::assertSame([1, 4], array_column($first['results'], 'id'));
        self::assertTrue($first['has_more']);
        self::assertNull($first['results'][0]['raw_data']);
        $params['page'] = 2;
        $last = $api->get_event_results($this->request($params))->get_data();
        self::assertSame([5], array_column($last['results'], 'id'));
        self::assertFalse($last['has_more']);
        $params['page'] = 1;
        $params['club'] = '_100%';
        self::assertSame([1, 5], array_column($api->get_event_results($this->request($params))->get_data()['results'], 'id'));
    }

    public function test_hidden_events_have_the_same_empty_response_as_missing_events(): void {
        foreach ([0, 3, 4, 5, 6, 99] as $id) {
            $data = RestAPI::instance()->get_event_results($this->request(['id' => $id, 'limit' => 5]))->get_data();
            self::assertSame([], $data['results']);
            self::assertSame(['id' => $id, 'name' => '', 'date' => ''], $data['event']);
        }
    }

    public function test_division_zero_is_a_filter_and_space_is_a_password(): void {
        $db = $GLOBALS['wpdb']->db;
        $db->exec("UPDATE wp_pausatf_results SET division = '0' WHERE id IN (3, 5);
            UPDATE wp_posts SET post_password = ' ' WHERE ID = 2");
        $leaders = (new AthleteDatabase(public_only: true))->get_leaderboard('0');
        self::assertSame(['Alex Runner'], array_column($leaders, 'athlete_name'));
    }

    public function test_post_lists_recheck_status_type_and_password_before_rendering(): void {
        $event = (object) ['post_type' => 'pausatf_event', 'post_status' => 'publish', 'post_password' => ''];
        $athlete = (object) ['post_type' => 'pausatf_athlete', 'post_status' => 'publish', 'post_password' => ''];
        $protected = clone $event;
        $protected->post_password = ' ';
        $draft = clone $athlete;
        $draft->post_status = 'draft';
        $posts = [$protected, $athlete, $draft, $event];
        self::assertSame([$event], \PAUSATF\Results\PublicResults::filter_posts($posts));
        self::assertSame([$athlete], \PAUSATF\Results\PublicResults::filter_posts($posts, 'pausatf_athlete'));
    }

    public function test_legacy_schema_and_unrecognized_columns(): void {
        $GLOBALS['wpdb']->db->exec("ALTER TABLE wp_pausatf_results DROP COLUMN sex_listed;
            ALTER TABLE wp_pausatf_results DROP COLUMN sex;
            ALTER TABLE wp_pausatf_results ADD COLUMN extra TEXT DEFAULT 'internal'");
        $event = RestAPI::instance()->get_event_results($this->request(['id' => 1]))->get_data();
        $history = RestAPI::instance()->get_athlete_results($this->request(['name' => 'Alex Runner']))->get_data();
        foreach ([$event, $history] as $data) {
            self::assertNotEmpty($data['results']);
            $row = $data['results'][0];
            self::assertArrayNotHasKey('extra', $row);
            self::assertNull($row['raw_data']);
            self::assertNull($row['sex_listed']);
        }
    }

    public function test_club_summary_and_member_totals_use_public_events(): void {
        require_once __DIR__ . '/../includes/class-club-manager.php';
        $GLOBALS['wpdb']->db->exec("INSERT INTO wp_posts VALUES (20,'pausatf_club','B','publish','')");
        $clubs = \PAUSATF\Results\ClubManager::instance();
        self::assertSame(3, $clubs->get_club_stats(20)['total_points']);
        self::assertSame([1], array_column($clubs->get_club_members(20), 'event_count'));
    }

    public function test_shortcode_and_graphql_share_event_visibility(): void {
        require_once __DIR__ . '/../public/class-shortcodes.php';
        require_once __DIR__ . '/../includes/class-graphql-api.php';
        $shortcodes = \PAUSATF\Results\Shortcodes::instance();
        self::assertSame(4, substr_count($shortcodes->render_results([]), 'María Runner'));
        self::assertStringContainsString('Event not found', $shortcodes->render_results(['event_id' => 5]));
        $graphql = new \PAUSATF\Results\GraphQLAPI();
        $execute = new \ReflectionMethod($graphql, 'execute_query');
        $data = $execute->invoke($graphql, '{ results { id } event(id: 3) { id } }', [])['data'];
        self::assertSame([1, 2, 3, 4, 5], array_column($data['results'], 'id'));
        self::assertArrayHasKey('event', $data);
        self::assertNull($data['event']);
    }

    public function test_short_or_blank_names_do_not_list_every_athlete(): void {
        foreach ([[], ['q' => '   '], ['q' => 'é'], ['club' => ' A ']] as $params) {
            $response = RestAPI::instance()->search_athletes($this->request($params));
            self::assertSame(400, $response->get_status());
        }
    }

    public function test_history_stats_and_leaders_use_the_same_public_events(): void {
        $api = RestAPI::instance();
        $history = $api->get_athlete_results($this->request(['name' => 'María Runner']))->get_data();
        self::assertSame(4, $history['count']);
        self::assertSame(2, $history['stats']['total_events']);
        $public = new AthleteDatabase(public_only: true);
        self::assertSame(10, $public->get_athlete_stats('María Runner', 10)['total_points']);
        self::assertSame(11, $history['stats']['total_points']);
        self::assertSame([null], array_unique(array_column($history['results'], 'raw_data')));
        $leaders = $api->get_leaderboard($this->request(['limit' => 50]))->get_data()['leaders'];
        self::assertSame([2, 1, 1], array_column($leaders, 'events'));
        self::assertSame([10, 2, 1], array_column($leaders, 'total_points'));
        // The existing internal API retains access to complete history.
        self::assertCount(8, (new AthleteDatabase())->get_athlete_results('María Runner', 10));
    }
}
