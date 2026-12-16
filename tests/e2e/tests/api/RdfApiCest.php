<?php

declare(strict_types=1);

namespace Tests\Api;

use ApiTester;

/**
 * RDF API Tests
 *
 * Tests the RDF export endpoints
 */
class RdfApiCest
{
    public function canGetEventsAsTurtle(ApiTester $I): void
    {
        $I->wantTo('get events as Turtle RDF');

        $I->haveHttpHeader('Accept', 'text/turtle');
        $I->sendGet('/rdf/events');

        $I->seeResponseCodeIs(200);
        $I->assertStringStartsWith('text/turtle', $I->grabHttpHeader('Content-Type'));
        $I->seeHttpHeader('Access-Control-Allow-Origin', '*');
        $I->seeResponseContains('@prefix');
        $I->assertStringContainsString('no-cache', $I->grabHttpHeader('Cache-Control'));
    }

    public function publicRdfReadsAllowCrossOriginWithoutCredentials(ApiTester $I): void
    {
        $I->haveHttpHeader('Origin', 'https://public-results.example');
        $I->sendGet('/rdf/events');

        $I->seeResponseCodeIs(200);
        $I->seeHttpHeader('Access-Control-Allow-Origin', '*');
        $I->dontSeeHttpHeader('Access-Control-Allow-Credentials');
    }

    public function canGetEventsAsRdfXml(ApiTester $I): void
    {
        $I->wantTo('get events as RDF/XML');

        $I->haveHttpHeader('Accept', 'application/rdf+xml');
        $I->sendGet('/rdf/events');

        $I->seeResponseCodeIs(200);
        $I->assertStringStartsWith('application/rdf+xml', $I->grabHttpHeader('Content-Type'));
        $I->seeResponseContains('rdf:RDF');
    }

    public function canGetEventsAsJsonLd(ApiTester $I): void
    {
        $I->wantTo('get events as JSON-LD');

        $I->haveHttpHeader('Accept', 'application/ld+json');
        $I->sendGet('/rdf/events');

        $I->seeResponseCodeIs(200);
        $I->assertStringStartsWith('application/ld+json', $I->grabHttpHeader('Content-Type'));
        $I->seeResponseIsJson();
        $response = json_decode($I->grabResponse(), true);
        $I->assertArrayHasKey('@context', $response);
        $I->assertNotEmpty($response['@context']);
    }

    public function canGetEventsAsNTriples(ApiTester $I): void
    {
        $I->wantTo('get events as N-Triples');

        $I->haveHttpHeader('Accept', 'application/n-triples');
        $I->sendGet('/rdf/events');

        $I->seeResponseCodeIs(200);
        $I->assertStringStartsWith('application/n-triples', $I->grabHttpHeader('Content-Type'));
    }

    public function canGetAthletesRdf(ApiTester $I): void
    {
        $I->wantTo('get athletes as RDF');

        $I->haveHttpHeader('Accept', 'text/turtle');
        $I->sendGet('/rdf/athletes');

        $I->seeResponseCodeIs(200);
        $I->assertStringStartsWith('text/turtle', $I->grabHttpHeader('Content-Type'));
    }

    public function canGetResultsRdf(ApiTester $I): void
    {
        $I->wantTo('get results as RDF');

        $I->haveHttpHeader('Accept', 'text/turtle');
        $I->sendGet('/rdf/results');

        $I->seeResponseCodeIs(200);
        $I->assertStringStartsWith('text/turtle', $I->grabHttpHeader('Content-Type'));
    }

    public function canGetOntology(ApiTester $I): void
    {
        $I->wantTo('get the PAUSATF ontology');

        $I->haveHttpHeader('Accept', 'text/turtle');
        $I->sendGet('/rdf/ontology');

        $I->seeResponseCodeIs(200);
        $I->assertStringStartsWith('text/turtle', $I->grabHttpHeader('Content-Type'));
        $I->seeResponseContains('pausatf:Athlete');
        $I->seeResponseContains('pausatf:AthleticsCompetition');
        $I->seeResponseContains('pausatf:CompetitionResult');
    }

    public function canGetVoidDescription(ApiTester $I): void
    {
        $I->wantTo('get the VoID dataset description');

        $I->haveHttpHeader('Accept', 'text/turtle');
        $I->sendGet('/rdf/void');

        $I->seeResponseCodeIs(200);
        $I->assertStringStartsWith('text/turtle', $I->grabHttpHeader('Content-Type'));
        $I->seeResponseContains('http://rdfs.org/ns/void#Dataset');
    }

    public function eventPublicationControlsItsResults(ApiTester $I): void
    {
        $now = gmdate('Y-m-d H:i:s', time() - 60);
        $I->haveHttpHeader('Accept', 'text/turtle');
        $previous = null;
        foreach (['publish', 'publish', 'draft'] as $status) {
            $name = 'Fixture-' . bin2hex(random_bytes(6));
            $event = $I->haveInDatabase('wp_posts', [
                'post_type' => 'pausatf_event',
                'post_status' => $status,
                'post_title' => $name,
                'post_name' => strtolower($name),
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
            $result = $I->haveInDatabase('wp_pausatf_results', [
                'event_id' => $event,
                'athlete_name' => $name,
                'place' => 1,
            ]);
            foreach (['/rdf/events/' . $event, '/rdf/results/' . $result, '/rdf/results'] as $path) {
                $I->sendGet($path);
                $I->seeResponseCodeIs(200);
                if ($previous !== null && $path !== '/rdf/results') {
                    $I->dontSeeResponseContains($previous);
                }
                if ($status === 'publish') {
                    $I->seeResponseContains($name);
                } else {
                    $I->dontSeeResponseContains($name);
                }
            }
            $previous = $name;
        }
    }

    public function contentNegotiationWorks(ApiTester $I): void
    {
        $I->wantTo('verify content negotiation works');

        // Request without Accept header should return default (Turtle)
        $I->sendGet('/rdf/events');
        $I->seeResponseCodeIs(200);
        $I->assertStringStartsWith('text/turtle', $I->grabHttpHeader('Content-Type'));
    }

    public function schemaOrgTypesAreUsed(ApiTester $I): void
    {
        $I->wantTo('verify Schema.org types are used in RDF');

        $I->haveHttpHeader('Accept', 'text/turtle');
        $I->sendGet('/rdf/events');

        $I->seeResponseCodeIs(200);
        $I->seeResponseContains('schema:SportsEvent');
    }

    public function foafTypesAreUsed(ApiTester $I): void
    {
        $I->wantTo('verify FOAF types are used in RDF');

        $I->haveHttpHeader('Accept', 'text/turtle');
        $I->sendGet('/rdf/athletes');

        $I->seeResponseCodeIs(200);
        $I->seeResponseContains('foaf:');
    }

    public function dublinCoreMetadataIsIncluded(ApiTester $I): void
    {
        $I->wantTo('verify Dublin Core metadata is included');

        $I->haveHttpHeader('Accept', 'text/turtle');
        $I->sendGet('/rdf/events');

        $I->seeResponseCodeIs(200);
        // Look for dcterms prefix declaration
        $I->seeResponseContains('dcterms:');
    }

    public function jsonLdHasValidContext(ApiTester $I): void
    {
        $I->wantTo('verify JSON-LD has valid @context');

        $I->haveHttpHeader('Accept', 'application/ld+json');
        $I->sendGet('/rdf/events');

        $I->seeResponseCodeIs(200);
        $I->seeResponseIsJson();

        $response = json_decode($I->grabResponse(), true);
        $I->assertArrayHasKey('@context', $response);
        $I->assertNotEmpty($response['@context']);
    }

    public function rdfContainsProperUris(ApiTester $I): void
    {
        $I->wantTo('verify RDF contains proper URIs');

        $I->haveHttpHeader('Accept', 'text/turtle');
        $I->sendGet('/rdf/events');

        $I->seeResponseCodeIs(200);
        $I->seeResponseContains('@base <');
        $I->seeResponseContains('schema:SportsEvent');
    }

    public function rejectsInvalidFormats(ApiTester $I): void
    {
        foreach (['events', 'events/1'] as $resource) {
            $I->sendGet('/wp-json/pausatf/v1/rdf/' . $resource, ['format' => ['turtle']]);
            $I->seeResponseCodeIs(400);
            $I->seeResponseContainsJson(['code' => 'rest_invalid_param']);
        }
    }
}
