<?php
/** Public linked data must agree with the visible result set, including after withdrawal. */

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\RDFExporter;
use PAUSATF\Results\SPARQLEndpoint;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LinkedDataTest extends TestCase {
    protected function setUp(): void {
        if (!class_exists(\Pdo\Sqlite::class)) {
            self::markTestSkipped('pdo_sqlite is not available.');
        }
        require_once __DIR__ . '/fixtures/results-query-db.php';
        require_once __DIR__ . '/fixtures/linked-data-doubles.php';
        foreach (['event-date', 'public-results', 'feature-manager', 'rdf-exporter', 'sparql-endpoint'] as $name) {
            require_once __DIR__ . '/../includes/class-' . $name . '.php';
        }
        $db = new \Pdo\Sqlite('sqlite::memory:');
        $GLOBALS['wpdb'] = new PublicResultsWpdb($db);
        $db->exec("CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_password TEXT COLLATE RTRIM, post_title TEXT);
            INSERT INTO wp_posts VALUES
            (1,'pausatf_event','publish','','Autumn Mile'),
            (2,'pausatf_event','draft','','Unlisted draft'),
            (3,'pausatf_event','publish','set','Unlisted protected'),
            (4,'page','publish','','Unlisted page'),
            (5,'pausatf_event','private','','Unlisted private'),
            (10,'pausatf_athlete','publish','','María Runner'),
            (11,'pausatf_athlete','publish','set','Unlisted profile'),
            (12,'pausatf_athlete','private','','Unlisted person');
            CREATE TABLE wp_pausatf_results (id INTEGER PRIMARY KEY, event_id INTEGER, athlete_id INTEGER,
                athlete_name TEXT, place INTEGER, division TEXT, division_place INTEGER, time_seconds INTEGER,
                time_display TEXT, athlete_age INTEGER, club TEXT, bib TEXT, points INTEGER, pace TEXT,
                created_at TEXT DEFAULT '1998-09-12 10:00:00');
            INSERT INTO wp_pausatf_results (id,event_id,athlete_id,athlete_name,place) VALUES
            (1,1,10,'María Runner',1), (2,1,11,'Listed Name',2),
            (3,2,10,'Unlisted draft',1), (4,3,10,'Unlisted protected',1),
            (5,4,10,'Unlisted page',1), (6,5,10,'Unlisted private',1), (7,99,10,'Unlisted orphan',1)");
        $GLOBALS['linked_meta'] = [
            1 => ['_pausatf_event_start' => '1998-09-12 08:30:00', '_pausatf_event_date' => '1998-09-11', '_event_date' => '1998-09-13'],
            10 => ['_athlete_birth_year' => '1971', '_usatf_membership' => 'fixture-member'],
        ];
    }

    public function test_single_resources_match_public_post_visibility(): void {
        $rdf = new RDFExporter();
        foreach ([0, 2, 3, 4, 5, 99] as $id) {
            self::assertSame('', $rdf->generate_event_rdf($id));
        }
        foreach ([0, 1, 11, 12, 99] as $id) {
            self::assertSame('', $rdf->generate_athlete_rdf($id));
        }
        foreach ([3, 4, 5, 6, 7] as $id) {
            self::assertSame('', $rdf->generate_result_rdf($id));
        }
        self::assertStringContainsString('<athletes/10>', $rdf->generate_result_rdf(1));
        self::assertStringContainsString('Listed Name', $rdf->generate_result_rdf(2));
        self::assertStringNotContainsString('<athletes/11>', $rdf->generate_result_rdf(2));
    }

    public function test_collections_and_exports_have_consistent_membership(): void {
        $rdf = new RDFExporter();
        foreach ([$rdf->generate_events_rdf(), $rdf->generate_athletes_rdf(), $rdf->generate_athlete_rdf(10),
                  $rdf->generate_results_rdf(), $rdf->export_all()] as $document) {
            self::assertNotSame('', $document);
            self::assertStringNotContainsString('Unlisted', $document);
            self::assertStringNotContainsString('fixture-member', $document);
            self::assertStringNotContainsString('birthYear', $document);
            self::assertStringNotContainsString('<athletes/11>', $document);
        }
        self::assertStringContainsString('#entities> "4"', $rdf->generate_void_description());
        self::assertStringContainsString('María Runner', $rdf->generate_results_rdf(1));
        self::assertStringContainsString('Pacific Association', $rdf->generate_event_rdf(1));
    }

    public function test_dates_prefer_the_event_calendar_and_preserve_legacy_fallback(): void {
        $rdf = new RDFExporter();
        foreach (['_pausatf_event_start' => '1998-09-12', '_pausatf_event_date' => '1998-09-11', '_event_date' => '1998-09-13'] as $key => $expected) {
            self::assertStringContainsString('schema:startDate "' . $expected . '"', $rdf->generate_event_rdf(1));
            $sparql = new SPARQLEndpoint();
            $data = $sparql->execute_query('SELECT ?day WHERE { ?e schema:startDate ?day . }');
            self::assertSame($expected, $data['results']['bindings'][0]['day']['value']);
            unset($GLOBALS['linked_meta'][1][$key]);
        }
    }

    public function test_only_known_calendar_days_get_a_date_datatype(): void {
        $endpoint = new SPARQLEndpoint();
        foreach (['September 12, 1998' => '1998-09-12', '1998-02-31' => null, 'Autumn 1998' => null] as $day => $iso) {
            $GLOBALS['linked_meta'][1] = ['_event_date' => $day];
            $data = $endpoint->execute_query('SELECT ?day WHERE { ?e schema:startDate ?day . }');
            $binding = $data['results']['bindings'][0]['day'];
            self::assertSame($iso ?? $day, $binding['value']);
            self::assertSame('literal', $binding['type']);
            $rdf = (new RDFExporter())->generate_event_rdf(1);
            $literal = $iso ? '"' . $iso . '"^^xsd:date' : '"' . $day . '"';
            self::assertStringContainsString('schema:startDate ' . $literal . ' ;', $rdf);
        }
    }

    public function test_space_padded_comparisons_do_not_add_protected_resources(): void {
        $GLOBALS['wpdb']->db->exec("UPDATE wp_posts SET post_password = ' ' WHERE ID IN (3,11)");
        $rdf = new RDFExporter();
        self::assertStringNotContainsString('Unlisted', $rdf->export_all());
        self::assertStringNotContainsString('<athletes/11>', $rdf->generate_result_rdf(2));
        self::assertStringContainsString('#entities> "4"', $rdf->generate_void_description());
        $data = (new SPARQLEndpoint())->execute_query('SELECT ?name WHERE { ?s schema:name ?name . }');
        self::assertSame(['Autumn Mile', 'María Runner'], array_column(array_column($data['results']['bindings'], 'name'), 'value'));
    }

    public function test_location_prefers_imported_value_and_retains_legacy_fallback(): void {
        $GLOBALS['linked_meta'][1]['_event_location'] = 'Legacy venue';
        $GLOBALS['linked_meta'][1]['_pausatf_event_location'] = 'Track & Field Park';
        foreach (['Track & Field Park', 'Legacy venue'] as $expected) {
            self::assertStringContainsString($expected, (new RDFExporter())->generate_event_rdf(1));
            $endpoint = new SPARQLEndpoint();
            $data = $endpoint->execute_query('SELECT ?where WHERE { ?e pausatf:location ?where . }');
            self::assertSame($expected, $data['results']['bindings'][0]['where']['value']);
            $xml = (new \ReflectionMethod($endpoint, 'results_to_xml'))->invoke($endpoint, $data);
            $doc = new \DOMDocument();
            self::assertTrue($doc->loadXML($xml, LIBXML_NONET));
            self::assertSame($expected, $doc->getElementsByTagName('literal')->item(0)->textContent);
            unset($GLOBALS['linked_meta'][1]['_pausatf_event_location']);
        }
    }

    public function test_printed_zeroes_survive_linked_data_export(): void {
        $GLOBALS['wpdb']->db->exec("UPDATE wp_pausatf_results SET division = '0', bib = '0', points = 0 WHERE id = 1");
        $document = (new RDFExporter())->generate_result_rdf(1);
        self::assertStringContainsString('pausatf:bibNumber "0"', $document);
        self::assertStringContainsString('pausatf:points "0"', $document);
        self::assertStringContainsString('pausatf:division <divisions/0>', $document);
        $data = (new SPARQLEndpoint())->execute_query('SELECT ?div WHERE { ?r pausatf:division ?div . }');
        self::assertSame('0', $data['results']['bindings'][0]['div']['value']);
    }

    public function test_sparql_rechecks_publication_on_repeated_query(): void {
        $sparql = new SPARQLEndpoint();
        $query = 'SELECT ?name WHERE { ?result pausatf:athleteName ?name . }';
        $rows = $sparql->execute_query($query)['results']['bindings'];
        self::assertSame(['María Runner', 'Listed Name'], array_column(array_column($rows, 'name'), 'value'));
        $links = $sparql->execute_query('SELECT ?a WHERE { ?result pausatf:athlete ?a . }');
        self::assertCount(1, $links['results']['bindings']);
        $GLOBALS['wpdb']->db->exec("UPDATE wp_posts SET post_status = 'draft' WHERE ID = 1");
        self::assertSame([], $sparql->execute_query($query)['results']['bindings']);
    }

    public function test_all_formats_exclude_nonpublic_resources(): void {
        $rdf = new RDFExporter();
        foreach (['turtle', 'ntriples', 'jsonld', 'rdfxml'] as $format) {
            $document = $rdf->export_all($format);
            self::assertStringContainsString('María Runner', $document);
            self::assertStringNotContainsString('Unlisted', $document);
            self::assertStringNotContainsString('fixture-member', $document);
            self::assertStringNotContainsString('athletes/11', $document);
            if ($format === 'jsonld') {
                $graph = json_decode($document, true, 512, JSON_THROW_ON_ERROR)['@graph'];
                self::assertContains('https://example.test/rdf/results/1', array_column($graph, '@id'));
            }
            if ($format === 'rdfxml') {
                self::assertTrue((new \DOMDocument())->loadXML($document, LIBXML_NONET));
            }
        }
    }

    public function test_void_xml_uses_the_dataset_namespace(): void {
        $rdf = new RDFExporter();
        $rdf->export_all('rdfxml');
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($rdf->generate_void_description(), LIBXML_NONET));
        $ns = 'http://rdfs.org/ns/void#';
        self::assertSame(3, $document->getElementsByTagNameNS($ns, 'Dataset')->length);
        self::assertSame('4', $document->getElementsByTagNameNS($ns, 'entities')->item(0)->textContent);
    }

    public function test_jsonld_types_and_dates_have_resolvable_terms(): void {
        $rdf = new RDFExporter();
        $json = json_decode($rdf->export_all('jsonld'), true, 512, JSON_THROW_ON_ERROR);
        $event = array_column($json['@graph'], null, '@id')['https://example.test/rdf/events/1'];
        self::assertSame(['schema:SportsEvent', 'pausatf:AthleticsCompetition'], $event['@type']);
        self::assertSame('http://www.w3.org/2001/XMLSchema#', $json['@context']['xsd']);
        self::assertSame('xsd:date', $event['schema:startDate']['@type']);
        self::assertSame('1998-09-12T10:00:00', $event['dcterms:created']['@value']);
        $void = json_decode($rdf->generate_void_description(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('http://rdfs.org/ns/void#', $void['@context']['void']);
        self::assertSame('4', $void['@graph'][0]['void:entities']['@value']);
    }

    public function test_delimited_results_preserve_quoted_text(): void {
        $endpoint = new SPARQLEndpoint();
        $query = 'SELECT ?name WHERE { ?result pausatf:athleteName ?name . }';
        $text = 'Runner, "A"';
        $GLOBALS['wpdb']->db->prepare('UPDATE wp_pausatf_results SET athlete_name = ? WHERE id = 1')->execute([$text]);
        $result = $endpoint->execute_query($query);
        $writer = new \ReflectionMethod($endpoint, 'results_to_csv');
        foreach ([',', "\t"] as $separator) {
            $csv = $writer->invoke($endpoint, $result, $separator);
            self::assertSame([$text], str_getcsv(explode("\n", $csv)[1], $separator, '"', ''));
        }
    }

    public function test_result_export_has_constant_query_count(): void {
        global $wpdb;
        $rdf = new RDFExporter();
        $wpdb->queries = 0;
        self::assertStringContainsString('María Runner', $rdf->generate_results_rdf());
        self::assertSame(1, $wpdb->queries);
    }
}
