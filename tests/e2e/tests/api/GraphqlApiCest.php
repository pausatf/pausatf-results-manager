<?php

declare(strict_types=1);

namespace Tests\Api;

use ApiTester;
use GuzzleHttp\Client;

/** Public GraphQL reads intentionally support cross-origin clients. */
class GraphqlApiCest
{
    public function graphqlReturnsOnlyPublicEventsAcrossOrigins(ApiTester $I): void
    {
        $now = gmdate('Y-m-d H:i:s', time() - 60);
        $publicName = 'Public GraphQL ' . bin2hex(random_bytes(6));
        $draftName = 'Draft GraphQL ' . bin2hex(random_bytes(6));
        $passwordName = 'Passworded GraphQL ' . bin2hex(random_bytes(6));

        foreach ([
            ['name' => $publicName, 'status' => 'publish', 'password' => ''],
            ['name' => $draftName, 'status' => 'draft', 'password' => ''],
            ['name' => $passwordName, 'status' => 'publish', 'password' => 'secret'],
        ] as $fixture) {
            $I->haveInDatabase('wp_posts', [
                'post_type' => 'pausatf_event',
                'post_status' => $fixture['status'],
                'post_title' => $fixture['name'],
                'post_name' => 'fixture-' . bin2hex(random_bytes(6)),
                'post_password' => $fixture['password'],
                'post_date' => $now,
                'post_date_gmt' => $now,
                'post_modified' => $now,
                'post_modified_gmt' => $now,
                'post_content' => '',
                'post_excerpt' => '',
                'post_content_filtered' => '',
                'to_ping' => '',
                'pinged' => '',
            ]);
        }

        $I->haveHttpHeader('Origin', 'https://public-results.example');
        $I->haveHttpHeader('Content-Type', 'application/json');
        $I->sendPost('/pausatf-graphql', json_encode(['query' => '{ events { id } }'], JSON_THROW_ON_ERROR));

        $I->seeResponseCodeIs(200);
        $I->seeResponseIsJson();
        $I->seeResponseContains($publicName);
        $I->dontSeeResponseContains($draftName);
        $I->dontSeeResponseContains($passwordName);
        $I->seeHttpHeader('Access-Control-Allow-Origin', '*');
        $I->dontSeeHttpHeader('Access-Control-Allow-Credentials');
    }

    public function publicGraphqlPreflightDoesNotAllowCredentialedRequests(ApiTester $I): void
    {
        $response = (new Client())->request(
            'OPTIONS',
            rtrim((string) getenv('WP_URL'), '/') . '/pausatf-graphql',
            [
                'http_errors' => false,
                'headers' => [
                    'Origin' => 'https://public-results.example',
                    'Access-Control-Request-Method' => 'POST',
                    'Access-Control-Request-Headers' => 'content-type,authorization',
                ],
            ]
        );

        $I->assertSame(200, $response->getStatusCode());
        $I->assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));
        $I->assertStringContainsString('POST', $response->getHeaderLine('Access-Control-Allow-Methods'));
        $I->assertSame('', $response->getHeaderLine('Access-Control-Allow-Credentials'));
    }
}
