<?php

declare(strict_types=1);

namespace Tests\Api;

use ApiTester;

/**
 * REST API tests for routes registered by the plugin.
 */
class RestApiCest
{
    public function _before(ApiTester $I): void
    {
        $I->haveHttpHeader('Accept', 'application/json');
    }

    public function wordPressRestApiIsAvailable(ApiTester $I): void
    {
        $I->sendGet('/wp-json/');
        $I->seeResponseCodeIs(200);
        $I->seeResponseIsJson();
    }

    public function pluginNamespaceIsRegistered(ApiTester $I): void
    {
        $I->sendGet('/wp-json/');
        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['namespaces' => ['pausatf/v1']]);
    }

    public function canGetDivisions(ApiTester $I): void
    {
        $I->sendGet('/wp-json/pausatf/v1/divisions');
        $I->seeResponseCodeIs(200);
        $I->seeResponseIsJson();
    }

    public function canGetSeasons(ApiTester $I): void
    {
        $I->sendGet('/wp-json/pausatf/v1/seasons');
        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['seasons' => []]);
    }

    public function canGetLeaderboard(ApiTester $I): void
    {
        $I->sendGet('/wp-json/pausatf/v1/leaderboard');
        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['leaders' => [], 'count' => 0]);
        $I->seeHttpHeader('Cache-Control', 'private, no-store');
    }

    public function canGetEventResults(ApiTester $I): void
    {
        $I->sendGet('/wp-json/pausatf/v1/events/0/results');
        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['results' => [], 'count' => 0]);
    }

    public function canSearchAthletes(ApiTester $I): void
    {
        $I->sendGet('/wp-json/pausatf/v1/athletes/search', ['q' => 'Runner']);
        $I->seeResponseCodeIs(200);
        $I->seeResponseIsJson();
    }

    public function canPageByClubWithoutAnAthleteName(ApiTester $I): void
    {
        $I->sendGet('/wp-json/pausatf/v1/athletes/search', ['club' => 'Test Runners', 'page' => 2]);
        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['athletes' => [], 'count' => 0, 'page' => 2, 'has_more' => false]);
        $I->seeHttpHeader('Cache-Control', 'private, no-store');
    }

    private function eventFixture(): array
    {
        $date = gmdate('Y-m-d H:i:s', time() - 60);
        return [
            'post_type' => 'pausatf_event',
            'post_title' => 'Club fixture',
            'post_date' => $date,
            'post_date_gmt' => $date,
            'post_modified' => $date,
            'post_modified_gmt' => $date,
            'post_content' => '',
            'post_excerpt' => '',
            'post_content_filtered' => '',
            'to_ping' => '',
            'pinged' => '',
        ];
    }

    public function filtersAndPagesPublishedResults(ApiTester $I): void
    {
        $post = $this->eventFixture();
        $event = $I->haveInDatabase('wp_posts', ['post_status' => 'publish'] + $post);
        $draft = $I->haveInDatabase('wp_posts', ['post_status' => 'draft'] + $post);
        foreach ([[$draft, 'Ari'], [$event, 'Bea'], [$event, 'Zoë']] as [$id, $name]) {
            $I->haveInDatabase('wp_pausatf_results', [
                'event_id' => $id,
                'place' => 1,
                'athlete_name' => $name,
                'club' => 'Track_100%',
                'division' => '0',
                'raw_data' => '{"line":4}',
            ]);
        }

        $query = ['club' => 'Track_100%', 'limit' => 1];
        $I->sendGet('/wp-json/pausatf/v1/athletes/search', $query);
        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['athletes' => [['athlete_name' => 'Bea']], 'has_more' => true]);
        $I->sendGet('/wp-json/pausatf/v1/athletes/search', ['page' => 2] + $query);
        $I->seeResponseContainsJson(['athletes' => [['athlete_name' => 'Zoë']], 'has_more' => false]);
        $I->sendGet("/wp-json/pausatf/v1/events/$event/results", ['page' => 2, 'division' => '0'] + $query);
        $I->seeResponseContainsJson(['results' => [['athlete_name' => 'Zoë', 'raw_data' => null]], 'count' => 1]);
        $I->seeHttpHeader('Cache-Control', 'private, no-store');
        $I->sendGet("/wp-json/pausatf/v1/events/$draft/results");
        $I->seeResponseContainsJson(['results' => [], 'count' => 0]);
    }

    public function athleteHistoryPagesAreOptional(ApiTester $I): void
    {
        $name = 'Zoë O’Neil ' . bin2hex(random_bytes(5));
        $event = $I->haveInDatabase('wp_posts', ['post_status' => 'publish'] + $this->eventFixture());
        foreach ([1, 2] as $place) {
            $I->haveInDatabase('wp_pausatf_results', [
                'event_id' => $event,
                'athlete_name' => $name,
                'place' => $place,
                'raw_data' => '{"line":4}',
            ]);
        }
        $path = '/wp-json/pausatf/v1/athletes/' . rawurlencode($name) . '/results';
        $I->sendGet($path);
        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['athlete' => $name, 'count' => 2]);
        $all = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertArrayNotHasKey('page', $all);
        $I->sendGet($path, ['limit' => 1, 'page' => 2]);
        $I->seeResponseCodeIs(200);
        $I->seeHttpHeader('Cache-Control', 'private, no-store');
        $I->seeResponseContainsJson(['count' => 1, 'page' => 2, 'has_more' => false]);
        $last = json_decode($I->grabResponse(), true, flags: JSON_THROW_ON_ERROR);
        $I->assertSame([$all['results'][1]], $last['results']);
        $I->assertNull($last['results'][0]['raw_data']);
        $I->assertSame($all['stats'], $last['stats']);
    }

    public function rejectsInvalidPageAndSearchParameters(ApiTester $I): void
    {
        $I->sendGet('/wp-json/pausatf/v1/events/0/results', ['page' => 0]);
        $I->seeResponseCodeIs(400);
        $I->sendGet('/wp-json/pausatf/v1/athletes/search', ['q' => 'Runner', 'limit' => -1]);
        $I->seeResponseCodeIs(400);
        $I->sendGet('/wp-json/pausatf/v1/athletes/search', ['club' => str_repeat('界', 101)]);
        $I->seeResponseCodeIs(400);
        $I->sendGet('/wp-json/pausatf/v1/athletes/search', ['q' => '  ']);
        $I->seeResponseCodeIs(400);
    }

    public function unauthenticatedCannotImportResults(ApiTester $I): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPost('/wp-json/pausatf/v1/import', json_encode(['url' => 'https://example.org/results.csv']));
        $I->seeResponseCodeIs(401);
    }

    public function unauthenticatedCannotImportCanonicalEvent(ApiTester $I): void
    {
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPost('/wp-json/pausatf/v1/events/import', json_encode(['name' => 'Unauthorized event']));
        $I->seeResponseCodeIs(401);
    }

    public function importRoutesRequireAnAdministratorOverHttp(ApiTester $I): void
    {
        $credentials = json_decode((string) getenv('WP_REST_AUTH_JSON'), true, flags: JSON_THROW_ON_ERROR);
        $I->haveHttpHeader('Content-Type', 'application/json');
        $blockedSource = json_encode([
            'url' => 'https://www.pausatf.org/data/2001/e2e-review-unavailable.html',
        ], JSON_THROW_ON_ERROR);

        foreach (['subscriber', 'race_director'] as $role) {
            foreach (['/import', '/events/import'] as $route) {
                $I->haveHttpHeader('Authorization', 'Basic ' . base64_encode(
                    $credentials[$role]['username'] . ':' . $credentials[$role]['password']
                ));
                $I->sendPost('/wp-json/pausatf/v1' . $route, $route === '/import' ? $blockedSource : '{}');
                $I->seeResponseCodeIs(403);
            }
        }

        $I->haveHttpHeader('Authorization', 'Basic ' . base64_encode(
            $credentials['administrator']['username'] . ':' . $credentials['administrator']['password']
        ));
        $I->sendPost('/wp-json/pausatf/v1/import', $blockedSource);
        $I->seeResponseCodeIs(400);
        $I->sendPost('/wp-json/pausatf/v1/events/import', '{}');
        $I->seeResponseCodeIs(400);
    }
}
