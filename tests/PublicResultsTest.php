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
        $db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_title TEXT COLLATE NOCASE, post_status TEXT, post_password TEXT);
            INSERT INTO wp_posts VALUES
            (1,'pausatf_event','First','publish',''), (2,'pausatf_event','Second','publish',''),
            (3,'pausatf_event','Draft','draft',''), (4,'pausatf_event','Closed','private',''),
            (5,'pausatf_event','Protected','publish','set'), (6,'page','Other','publish','');
            CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT);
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

    private function render_search(array $params): string {
        require_once __DIR__ . '/fixtures/search-doubles.php';
        require_once __DIR__ . '/../public/class-shortcodes.php';
        $previous = $_GET;
        try {
            $_GET = $params;
            return \PAUSATF\Results\Shortcodes::instance()->render_search('');
        } finally {
            $_GET = $previous;
        }
    }

    public function test_search_shortcode_supports_plain_links_and_literal_club_paging(): void {
        global $wpdb;
        for ($i = 1; $i <= 21; ++$i) {
            $wpdb->db->exec(sprintf("INSERT INTO wp_pausatf_results (event_id,athlete_name,club)
                VALUES (1,'Athlete %02d','A_100%%')", $i));
        }
        $params = ['page_id' => '7', 'page' => '3', 'athlete_search' => 'Athlete', 'club_search' => 'A_100%', 'other' => 'ignored'];
        $first = $this->render_search($params);
        self::assertSame(1, $wpdb->queries);
        self::assertSame(20, substr_count($first, '<li>'));
        self::assertSame(2, substr_count($first, 'name="page_id" value="7"'));
        self::assertSame(2, substr_count($first, 'name="page" value="3"'));
        self::assertStringNotContainsString('ignored', $first);
        self::assertStringContainsString('name="athlete_page" value="2"', $first);
        self::assertStringNotContainsString('Athlete 21', $first);
        $last = $this->render_search($params + ['athlete_page' => '2']);
        self::assertSame(2, $wpdb->queries);
        self::assertSame(1, substr_count($last, '<li>'));
        self::assertStringContainsString('Athlete 21</strong> &ndash; 1 event<', $last);
        self::assertStringContainsString('name="athlete_page" value="1"', $last);
        self::assertStringNotContainsString('Next page', $last);
        self::assertSame(2, substr_count($last, 'name="page" value="3"'));
        foreach (['0', '-1', 'two', ['3']] as $invalid) {
            self::assertStringNotContainsString('name="page"', $this->render_search(['page' => $invalid]));
        }
        $club = $this->render_search(['club_search' => '_100%']);
        self::assertStringContainsString('Alex Runner', $club);
        self::assertStringNotContainsString('2 events', $club);
    }

    public function test_search_shortcode_rejects_bad_inputs_before_querying(): void {
        global $wpdb;
        $form = $this->render_search([]);
        self::assertStringNotContainsString('role="alert"', $form);
        foreach ([
            ['club_search' => ['x']], ['athlete_search' => ['x']], ['club_search' => '界'],
            ['athlete_search' => '   '], ['athlete_search' => str_repeat('界', 256)],
            ['club_search' => str_repeat('a', 101)],
            ['athlete_search' => 'Runner', 'athlete_page' => [1]],
            ['athlete_search' => 'Runner', 'athlete_page' => '0'],
            ['athlete_search' => 'Runner', 'athlete_page' => (string) PHP_INT_MAX],
        ] as $params) {
            self::assertStringContainsString('role="alert"', $this->render_search($params));
        }
        self::assertSame(0, $wpdb->queries);
    }

    public function test_search_limit_errors_identify_each_field_and_allow_unicode(): void {
        global $wpdb;
        $html = $this->render_search(['athlete_search' => str_repeat('界', 256), 'club_search' => str_repeat('𠮷', 101)]);
        self::assertSame(0, $wpdb->queries);
        self::assertSame(2, substr_count($html, 'aria-invalid="true"'));
        $document = new \DOMDocument();
        $document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        foreach (['athlete_search' => '255', 'club_search' => '100'] as $key => $limit) {
            $id = $xpath->evaluate("string(//input[@name='$key']/@aria-describedby)");
            self::assertNotEmpty($id);
            self::assertStringContainsString($limit, $xpath->evaluate("string(//*[@id='$id' and @role='alert'])"));
        }
        $valid = $this->render_search(['athlete_search' => str_repeat('界', 255), 'club_search' => str_repeat('𠮷', 100)]);
        self::assertSame(1, $wpdb->queries);
        self::assertStringNotContainsString('aria-invalid', $valid);
        self::assertStringNotContainsString('maxlength=', $valid);
    }

    public function test_shortcode_retains_single_character_names_and_escapes_output(): void {
        global $wpdb;
        $wpdb->db->exec("INSERT INTO wp_pausatf_results (event_id,athlete_name,club)
            VALUES (1,'界 O''Neil <team>', 'AB%20'), (4, '界 Other', 'AB%20')");
        $html = $this->render_search(['athlete_search' => '界', 'club_search' => 'AB%20']);
        self::assertStringContainsString('O&#039;Neil &lt;team&gt;', $html);
        self::assertStringNotContainsString('Other', $html);
        $html = $this->render_search(['athlete_search' => "O\\'Neil"]);
        self::assertStringContainsString('value="O&#039;Neil"', $html);
        self::assertSame(1, substr_count($html, '<li>'));
    }

    public function test_search_trims_only_the_edges_of_unicode_terms(): void {
        $query = ['q' => "\u{FEFF}\u{00a0}Alex Runner\u{3000}", 'club' => "\u{3000}_100%\u{FEFF}"];
        $data = RestAPI::instance()->search_athletes($this->request($query))->get_data();
        self::assertSame(['Alex Runner'], array_column($data['athletes'], 'athlete_name'));
    }

    public function test_repeated_search_excludes_withdrawn_events(): void {
        global $wpdb;
        $request = $this->request(['q' => 'Alex']);
        $response = RestAPI::instance()->search_athletes($request);
        self::assertSame(1, $response->get_data()['count']);
        self::assertSame('private, no-store', $response->get_headers()['Cache-Control']);
        $wpdb->db->exec("UPDATE wp_posts SET post_status = 'draft' WHERE ID = 1");
        self::assertSame(0, RestAPI::instance()->search_athletes($request)->get_data()['count']);
        self::assertStringContainsString('No athletes found.', $this->render_search(['athlete_search' => 'Alex']));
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

    public function test_results_without_a_place_follow_the_finishers(): void {
        require_once __DIR__ . '/fixtures/download-doubles.php';
        require_once __DIR__ . '/../includes/class-feature-manager.php';
        require_once __DIR__ . '/../includes/class-graphql-api.php';
        require_once __DIR__ . '/../includes/class-data-exporter.php';
        $GLOBALS['wpdb']->db->exec("UPDATE wp_pausatf_results SET place = NULL WHERE id IN (1, 2);
            UPDATE wp_pausatf_results SET place = 2 WHERE id = 4;
            INSERT INTO wp_pausatf_results (id,event_id,athlete_name,division,place) VALUES
                (11,1,'Masters DNF','Masters',0)");
        $expected = [5, 4, 1, 2, 11];

        $results = RestAPI::instance()->get_event_results($this->request(['id' => 1, 'limit' => 10]))->get_data();
        self::assertSame($expected, array_column($results['results'], 'id'));

        $graphql = new \PAUSATF\Results\GraphQLAPI();
        $execute = new \ReflectionMethod($graphql, 'execute_query');
        $data = $execute->invoke($graphql, '{ results { id } }', [])['data'];
        self::assertSame([3, ...$expected], array_column($data['results'], 'id'));

        $export = new \ReflectionMethod(\PAUSATF\Results\DataExporter::class, 'get_export_data');
        $exporter = (new \ReflectionClass(\PAUSATF\Results\DataExporter::class))->newInstanceWithoutConstructor();
        self::assertSame([1, 2, null, null, 0], array_column($export->invoke($exporter, 1), 'place'));

        // Masters has no placed finisher, so Open is the first division.
        self::assertSame(['Open', 'Masters'], \PAUSATF\Results\PublicResults::table_summary(1, '')['divisions']);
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

    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_club_feature_can_be_disabled(): void {
        require_once __DIR__ . '/fixtures/download-doubles.php';
        require_once __DIR__ . '/../public/class-frontend-display.php';
        $html = \PAUSATF\Results\FrontendDisplay::instance()->render_club_profile(['id' => '1']);
        self::assertStringContainsString('unavailable', $html);
        self::assertSame(0, $GLOBALS['wpdb']->queries);
    }

    public function test_club_registration_respects_the_directory_owner(): void {
        require_once __DIR__ . '/fixtures/club-wordpress.php';
        require_once __DIR__ . '/../includes/class-club-manager.php';
        $clubs = \PAUSATF\Results\ClubManager::instance();
        $GLOBALS['club_types']['pausatf_club'] = ['owner' => 'membership'];
        $clubs->register_post_type();
        self::assertSame(['owner' => 'membership'], $GLOBALS['club_types']['pausatf_club']);
        self::assertArrayNotHasKey('pausatf_region', $GLOBALS['club_taxonomies'] ?? []);
        unset($GLOBALS['club_types']['pausatf_club']);
        $clubs->register_post_type();
        self::assertSame('clubs', $GLOBALS['club_types']['pausatf_club']['rewrite']['slug']);
        self::assertSame('pausatf_club', $GLOBALS['club_taxonomies']['pausatf_region'][0]);
    }

    public function test_club_card_uses_the_public_exact_title_and_limits_only_the_preview(): void {
        require_once __DIR__ . '/fixtures/download-doubles.php';
        require_once __DIR__ . '/fixtures/club-wordpress.php';
        require_once __DIR__ . '/../includes/class-club-manager.php';
        require_once __DIR__ . '/../public/class-frontend-display.php';
        $display = \PAUSATF\Results\FrontendDisplay::instance();
        $db = $GLOBALS['wpdb']->db;
        $db->exec("INSERT INTO wp_posts VALUES
            (20,'pausatf_club','A_100%','draft',''), (21,'pausatf_club','A_100%','publish','set'),
            (22,'pausatf_club','A_100%','publish',''), (23,'pausatf_club','','publish','');
            INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES (1,'_pausatf_event_date','1999-01-01');
            INSERT INTO wp_pausatf_results (event_id,athlete_id,athlete_name,club,place,points) VALUES
            (2,10,'María Runner','A_100%',2,1.25), (1,11,'María Runner','A_100%',0,1),
            (1,NULL,'María Runner','A_100%',5,1), (1,NULL,'<Alex>','A_100%',6,0),
            (3,11,'Not visible','A_100%',1,100)");
        for ($i = 0; $i < 12; ++$i) {
            $db->exec("INSERT INTO wp_pausatf_results (event_id,athlete_name,club) VALUES (1,'Z$i','A_100%')");
        }
        $html = $display->render_club_profile(['name' => 'A_100%']);
        self::assertSame(10, substr_count($html, '<li>'));
        self::assertStringContainsString('>17</strong>', $html);
        self::assertStringContainsString('>12.25</strong>', $html);
        self::assertStringContainsString('2 events', $html);
        self::assertStringContainsString('1 event<', $html);
        self::assertStringContainsString('&lt;Alex&gt;', $html);
        self::assertSame(3, substr_count($html, 'María Runner'));
        self::assertSame($html, $display->render_club_profile(['id' => '22']));
        self::assertSame($html, $display->render_club_profile(['id' => '0022']));
        self::assertStringContainsString('LIMIT 10', $GLOBALS['wpdb']->last_query);
        foreach ([0, 1, 20, 21, 23, -22, '22x', [22]] as $id) {
            self::assertStringNotContainsString('pausatf-club-profile', $display->render_club_profile(['id' => $id]));
        }
        self::assertSame($display->render_club_profile(''), $display->render_club_profile([]));
        $clubs = \PAUSATF\Results\ClubManager::instance();
        $members = $clubs->get_club_members(22);
        self::assertCount(17, $members);
        self::assertSame('1999-01-01', $members[0]['last_event_date']);
        self::assertSame(4, $clubs->get_club_stats(22)['total_podiums']);
    }

    public function test_club_title_prefers_literal_match_and_uses_local_competition_day(): void {
        require_once __DIR__ . '/../includes/class-club-manager.php';
        $db = $GLOBALS['wpdb']->db;
        $db->exec("INSERT INTO wp_posts VALUES
            (20,'pausatf_club','Run & Walk','publish',''), (21,'pausatf_club','RUN & WALK','publish',''),
            (22,'pausatf_club','B','draft','');
            INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES
            (1,'_pausatf_event_start','2025-05-05T00:15:00Z'),
            (1,'_pausatf_event_start','2029-04-16'), (1,'_pausatf_event_timezone','America/Los_Angeles'),
            (2,'_pausatf_event_date','2025-05-03');
            UPDATE wp_pausatf_results SET club = 'Run & Walk' WHERE id IN (1,2,3,6,7,8,9,10)");
        $clubs = \PAUSATF\Results\ClubManager::instance();
        self::assertSame(21, $clubs->public_club_id('RUN & WALK'));
        self::assertSame(20, $clubs->public_club_id('Run & Walk'));
        self::assertSame([], $clubs->get_club_members(22));
        self::assertSame([], $clubs->get_club_stats(22));
        $members = $clubs->get_club_members(20);
        self::assertCount(1, $members);
        self::assertSame(2, $members[0]['event_count']);
        self::assertSame('2025-05-04', $members[0]['last_event_date']);
        $history = $clubs->get_club_results(20);
        self::assertSame([1,2,3], array_column($history, 'id'));
        self::assertSame(['2025-05-04','2025-05-04','2025-05-03'], array_column($history, 'event_date'));
        self::assertSame([1], array_column($clubs->get_club_results(20, 1), 'id'));
        self::assertSame([], $clubs->get_club_results(22));
    }

    public function test_club_summary_and_member_totals_use_public_events(): void {
        require_once __DIR__ . '/../includes/class-club-manager.php';
        $GLOBALS['wpdb']->db->exec("INSERT INTO wp_posts VALUES (20,'pausatf_club','B','publish','')");
        $clubs = \PAUSATF\Results\ClubManager::instance();
        self::assertSame(3, $clubs->get_club_stats(20)['total_points']);
        self::assertSame([1], array_column($clubs->get_club_members(20), 'event_count'));
    }

    public function test_shortcode_and_graphql_share_event_visibility(): void {
        require_once __DIR__ . '/fixtures/download-doubles.php';
        require_once __DIR__ . '/../includes/class-feature-manager.php';
        require_once __DIR__ . '/../public/class-shortcodes.php';
        require_once __DIR__ . '/../includes/class-graphql-api.php';
        $shortcodes = \PAUSATF\Results\Shortcodes::instance();
        self::assertSame(4, substr_count($shortcodes->render_results([]), 'María Runner'));
        self::assertSame($shortcodes->render_results([]), $shortcodes->render_results(''));
        self::assertSame($shortcodes->render_athlete([]), $shortcodes->render_athlete(''));
        self::assertSame($shortcodes->render_leaderboard([]), $shortcodes->render_leaderboard(''));
        self::assertStringContainsString('Event not found', $shortcodes->render_results(['event_id' => 5]));
        $graphql = new \PAUSATF\Results\GraphQLAPI();
        $execute = new \ReflectionMethod($graphql, 'execute_query');
        $data = $execute->invoke($graphql, '{ results { id } event(id: 3) { id } }', [])['data'];
        self::assertSame([1, 2, 3, 4, 5], array_column($data['results'], 'id'));
        self::assertArrayHasKey('event', $data);
        self::assertNull($data['event']);
    }

    public function test_graphql_clamps_page_sizes_and_refuses_disabled_features(): void {
        require_once __DIR__ . '/fixtures/download-doubles.php';
        require_once __DIR__ . '/../includes/class-feature-manager.php';
        require_once __DIR__ . '/../includes/class-graphql-api.php';
        $graphql = new \PAUSATF\Results\GraphQLAPI();
        $execute = new \ReflectionMethod($graphql, 'execute_query');

        $data = $execute->invoke($graphql, '{ results(limit: "-1", offset: "-5") { id } }', [])['data'];
        self::assertSame([1, 2, 3, 4, 5], array_column($data['results'], 'id'));

        $response = $execute->invoke($graphql, '{ grandPrix(slug: "road") { id } }', []);
        self::assertNull($response['data']['grandPrix']);
        self::assertCount(1, $response['errors']);
    }

    public function test_short_or_blank_names_do_not_list_every_athlete(): void {
        foreach ([[], ['q' => '   '], ['q' => 'é'], ['club' => ' A '],
            ['q' => "\u{00A0}\u{3000}"], ['club' => "\u{FEFF}A"]] as $params) {
            $response = RestAPI::instance()->search_athletes($this->request($params));
            self::assertSame(400, $response->get_status());
        }
    }

    public function test_live_result_responses_are_not_reused_after_withdrawal(): void {
        $api = RestAPI::instance();
        foreach (['publish', 'draft'] as $status) {
            $GLOBALS['wpdb']->db->exec("UPDATE wp_posts SET post_status='$status' WHERE ID=1");
            $event = $api->get_event_results($this->request(['id' => 1]));
            $leaders = $api->get_leaderboard($this->request(['limit' => 25]));
            self::assertSame('private, no-store', $event->get_headers()['Cache-Control']);
            self::assertSame('private, no-store', $leaders->get_headers()['Cache-Control']);
            self::assertSame($status === 'publish' ? 4 : 0, $event->get_data()['count']);
            self::assertSame($status === 'publish' ? 3 : 1, $leaders->get_data()['count']);
        }
    }

    public function test_history_pages_partition_legacy_results_without_repeating_duplicate_metadata(): void {
        global $wpdb;
        $wpdb->db->exec("INSERT INTO wp_postmeta(post_id, meta_key, meta_value) VALUES
            (1,'_pausatf_event_start','1998-02-14 09:00:00'), (1,'_pausatf_event_start','2005-01-01 09:00:00'),
            (1,'_pausatf_event_date','1996-01-01'), (1,'_pausatf_event_date','1997-02-02'),
            (2,'_pausatf_event_start',''), (2,'_pausatf_event_date','1999-02-14')");
        $api = RestAPI::instance();
        $params = ['name' => 'Mar%C3%ADa%20Runner'];
        $full = $api->get_athlete_results($this->request($params))->get_data();
        self::assertSame(['athlete', 'stats', 'results', 'count'], array_keys($full));
        self::assertSame([3, 1, 2, 4], array_column($full['results'], 'id'));
        self::assertSame(['1999-02-14', '1998-02-14', '1998-02-14', '1998-02-14'],
            array_column($full['results'], 'event_date'));

        $first = $api->get_athlete_results($this->request($params + ['limit' => 2]));
        self::assertSame('private, no-store', $first->get_headers()['Cache-Control']);
        self::assertTrue($first->get_data()['has_more']);
        self::assertSame(1, $first->get_data()['page']);
        $last = $api->get_athlete_results($this->request($params + ['page' => 2, 'limit' => 2]))->get_data();
        self::assertFalse($last['has_more']);
        self::assertSame(2, $last['count']);
        self::assertSame($full['stats'], $last['stats']);
        self::assertSame($full['results'], array_merge($first->get_data()['results'], $last['results']));
        $empty = $api->get_athlete_results($this->request($params + ['page' => 2]))->get_data();
        self::assertSame([], $empty['results']);
        self::assertSame(0, $empty['count']);
        self::assertFalse($empty['has_more']);
        self::assertSame($full['stats'], $empty['stats']);
        $wpdb->db->exec("UPDATE wp_posts SET post_status='draft' WHERE ID=2");
        $fresh = $api->get_athlete_results($this->request($params + ['limit' => 2]))->get_data();
        self::assertSame([1, 2], array_column($fresh['results'], 'id'));
        self::assertSame(1, $fresh['stats']['total_events']);
    }

    public function test_history_resolves_local_competition_days_before_slicing(): void {
        global $wpdb;
        $wpdb->db->exec("INSERT INTO wp_postmeta(post_id, meta_key, meta_value) VALUES
            (1,'_pausatf_event_start','2026-11-02T06:30:00Z'),
            (1,'_pausatf_event_timezone','America/Los_Angeles'),
            (2,'_pausatf_event_start','soon'), (2,'_pausatf_event_date','2026-11-02');
            UPDATE wp_pausatf_results SET time_seconds=61, points=1.25 WHERE id=3;
            UPDATE wp_pausatf_results SET time_seconds=0, place=0 WHERE id=1");
        $db = new AthleteDatabase(public_only: true);
        $legacy = $db->get_athlete_results('María Runner');
        self::assertSame([3,1,2,4], array_column($legacy, 'id'));
        self::assertSame('2026-11-02', $legacy[0]['event_date']);
        self::assertSame('2026-11-01', $legacy[1]['event_date']);
        foreach ($legacy as $i => $row) {
            $part = $db->history_page('María Runner', null, $i + 1, 1);
            self::assertSame([$row], $part['results']);
        }
        $stats = $db->get_athlete_stats('María Runner');
        self::assertSame(1, $stats['best_place']);
        self::assertSame(1.0, $stats['avg_place']);
        self::assertSame(61, $stats['best_time']);

        require_once __DIR__ . '/fixtures/search-doubles.php';
        require_once __DIR__ . '/../public/class-shortcodes.php';
        $display = \PAUSATF\Results\Shortcodes::instance();
        $first = $display->render_athlete(['name' => 'María Runner', 'per_page' => 1]);
        self::assertStringContainsString('2026-11-02', $first);
        self::assertStringNotContainsString('2026-11-01', $first);
        self::assertStringContainsString('0:01:01', $first);
        self::assertStringContainsString('>1.25</td>', $first);
        self::assertStringNotContainsString('soon', $first);
    }

    public function test_history_sorts_legacy_days_without_rewriting_the_printed_date(): void {
        global $wpdb;
        $wpdb->db->exec("INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES
            (1,'_pausatf_event_date','September 12, 1998'), (2,'_pausatf_event_date','2026-02-21')");
        $db = new AthleteDatabase(public_only: true);
        $rows = $db->get_athlete_results('María Runner');
        self::assertSame([3, 1, 2, 4], array_column($rows, 'id'));
        self::assertSame('September 12, 1998', $rows[1]['event_date']);
        $wpdb->db->exec("UPDATE wp_postmeta SET meta_value = 'Unknown' WHERE post_id = 1");
        self::assertSame([$rows[0]], $db->history_page('María Runner', null, 1, 1)['results']);
        self::assertSame('Unknown', $db->history_page('María Runner', null, 2, 1)['results'][0]['event_date']);
    }

    public function test_date_correction_during_history_read_rebuilds_the_page(): void {
        global $wpdb;
        $wpdb->db->exec("INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES
            (1,'_pausatf_event_date','2027-02-21'), (2,'_pausatf_event_date','2026-02-21')");
        $wpdb->before_results = static function (string $sql) use ($wpdb): void {
            if (str_contains($sql, 'r.id IN')) {
                $wpdb->before_results = null;
                $wpdb->db->exec("UPDATE wp_posts SET post_title='Revised' WHERE ID=1;
                    UPDATE wp_postmeta SET meta_value='1997-01-01' WHERE post_id=1");
            }
        };
        $db = new AthleteDatabase(public_only: true);
        $first = $db->history_page('María Runner', null, 1, 1)['results'][0];
        self::assertSame('Second', $first['event_name']);
        self::assertSame('2026-02-21', $first['event_date']);
        $second = $db->history_page('María Runner', null, 2, 1)['results'][0];
        self::assertSame('Revised', $second['event_name']);
        self::assertSame('1997-01-01', $second['event_date']);
    }

    public function test_withdrawal_during_history_read_rebuilds_the_page_once(): void {
        global $wpdb;
        // Make event 2 public when selecting IDs and withdrawn on the detail read.
        $unstable = false;
        $wpdb->db->createFunction('race_status', static function ($id, $status) use ($wpdb, &$unstable) {
            if ($id === 2 && ($unstable ? $wpdb->queries % 2 === 0 : $wpdb->queries > 1)) {
                return 'draft';
            }
            return $status;
        }, 2);
        $wpdb->db->exec("ALTER TABLE wp_posts RENAME TO source_posts;
            CREATE VIEW wp_posts AS SELECT ID, post_title, post_type, post_password,
                race_status(ID, post_status) AS post_status FROM source_posts");
        $api = RestAPI::instance();
        $request = $this->request(['name' => 'María Runner', 'limit' => 2]);
        $page = $api->get_athlete_results($request)->get_data();
        self::assertSame([1,2], array_column($page['results'], 'id'));
        self::assertTrue($page['has_more']);
        self::assertSame(1, $page['stats']['total_events']);
        self::assertSame(5, $wpdb->queries);

        $unstable = true;
        $wpdb->queries = 0;
        $response = $api->get_athlete_results($request);
        self::assertSame(409, $response->get_status());
        self::assertSame('pausatf_history_changed', $response->get_data()['code']);
        self::assertSame(4, $wpdb->queries);
    }

    public function test_history_rejects_unusable_offsets_and_caps_page_size(): void {
        global $wpdb;
        $api = RestAPI::instance();
        foreach ([['page' => 0], ['limit' => -1], ['page' => PHP_INT_MAX]] as $args) {
            $reply = $api->get_athlete_results($this->request($args + ['name' => 'María Runner']));
            self::assertSame(400, $reply->get_status());
        }
        self::assertSame(0, $wpdb->queries);
        $wpdb->db->exec("WITH RECURSIVE numbers(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM numbers WHERE n < 501)
            INSERT INTO wp_pausatf_results(event_id, athlete_name, place) SELECT 1, 'Long History', 0 FROM numbers");
        $first = $api->get_athlete_results($this->request(['name' => 'Long History', 'limit' => 800]))->get_data();
        self::assertSame(500, $first['count']);
        self::assertTrue($first['has_more']);
        self::assertSame(0, $first['stats']['podiums']);
        $last = $api->get_athlete_results($this->request(['name' => 'Long History', 'limit' => 800, 'page' => 2]))->get_data();
        self::assertSame(1, $last['count']);
        self::assertSame(511, $last['results'][0]['id']);
        self::assertNull($last['results'][0]['raw_data']);
        self::assertFalse($last['has_more']);
    }

    public function test_profile_history_preserves_route_and_identity_on_each_page(): void {
        global $wpdb;
        require_once __DIR__ . '/fixtures/search-doubles.php';
        require_once __DIR__ . '/../public/class-shortcodes.php';
        $wpdb->db->exec("INSERT INTO wp_posts VALUES (10,'pausatf_athlete','María Runner','publish',''),
            (11,'pausatf_athlete','María Runner','publish',''), (12,'pausatf_athlete','María Runner','publish','locked');
            UPDATE wp_posts SET post_title='Race <East>' WHERE ID=1;
            INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES (1,'_pausatf_event_date','1999-02-14');
            UPDATE wp_pausatf_results SET time_display='15:01' WHERE id=1;
            UPDATE wp_pausatf_results SET time_display='15:02' WHERE id=2;
            UPDATE wp_pausatf_results SET time_display='15:03' WHERE id=3");
        $display = \PAUSATF\Results\Shortcodes::instance();
        $params = ['id' => '0010', 'per_page' => '2'];
        $original = $_GET;
        try {
            $_GET = ['page_id' => '123', 'athlete_page' => '5', 'pausatf_history_11' => '6',
                'athlete_search' => 'María', 'club_search' => 'A&BC', 'pausatf_history_12' => ['3']];
            $first = $display->render_athlete($params);
            self::assertSame(2, substr_count($first, '<th scope="row">Race &lt;East&gt;'));
            self::assertStringContainsString('role="region" aria-label="Results history for María Runner"', $first);
            self::assertStringNotContainsString('tabindex=', $first);
            self::assertStringContainsString('1999-02-14', $first);
            self::assertStringContainsString('15:02', $first);
            self::assertStringNotContainsString('15:03', $first);
            self::assertStringContainsString('name="page_id" value="123"', $first);
            self::assertStringContainsString('name="pausatf_history_11" value="6"', $first);
            self::assertStringNotContainsString('pausatf_history_12', $first);
            self::assertStringContainsString('name="athlete_page" value="5"', $first);
            self::assertStringContainsString('name="club_search" value="A&amp;BC"', $first);
            self::assertStringContainsString('name="athlete_search" value="María"', $first);
            self::assertStringContainsString('name="pausatf_history_11" value="6"', $this->render_search($_GET));
            self::assertStringContainsString('name="pausatf_history_10" value="2"', $first);
            self::assertStringNotContainsString('different athletes', $first);
            $_GET['pausatf_history_10'] = '2';
            $last = $display->render_athlete($params);
            self::assertStringContainsString('Second', $last);
            self::assertStringContainsString('15:03', $last);
            self::assertStringNotContainsString('15:02', $last);
            self::assertStringNotContainsString('Next page', $last);
            self::assertStringContainsString('Previous page', $last);
            self::assertStringContainsString('>10.00</strong>', $last);
            $names = $display->render_athlete(['name' => 'María Runner']);
            self::assertStringContainsString('different athletes', $names);
            self::assertSame(4, substr_count($names, '<th scope="row">'));
            foreach ([12, '10junk', [10], -10] as $bad) {
                self::assertStringContainsString('not found', $display->render_athlete(['id' => $bad, 'name' => 'María Runner']));
            }
            $_GET['pausatf_history_10'] = ['1'];
            self::assertStringContainsString('role="alert"', $display->render_athlete($params));
            $_GET['pausatf_history_10'] = '12';
            $empty = $display->render_athlete($params);
            self::assertStringContainsString('No results found', $empty);
            self::assertStringContainsString('Previous page', $empty);
        } finally {
            $_GET = $original;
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
