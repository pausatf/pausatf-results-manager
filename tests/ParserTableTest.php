<?php
/**
 * Tests for HTML Table Parser
 */

namespace PAUSATF\Results\Tests;

use PHPUnit\Framework\TestCase;
use PAUSATF\Results\Parsers\ParserTable;

class ParserTableTest extends TestCase
{
    private ParserTable $parser;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/includes/parsers/class-parser-table.php';
        $this->parser = new ParserTable();
    }

    public function testCanParseHtmlTables(): void
    {
        $html = '<html><body><table><tr><td>Test</td></tr></table></body></html>';
        $this->assertTrue($this->parser->can_parse($html));
    }

    public function testCannotParseWordHtml(): void
    {
        $html = '<html xmlns:w="urn:schemas-microsoft-com:office:word"><body><table><tr><td>Test</td></tr></table></body></html>';
        $this->assertFalse($this->parser->can_parse($html));
    }

    public function testCannotParsePlainText(): void
    {
        $html = 'This is just plain text without any tables';
        $this->assertFalse($this->parser->can_parse($html));
    }

    public function testTableParsingPreservesTheCallersXmlErrorModeAndDiagnostics(): void
    {
        $original = libxml_use_internal_errors(false);
        try {
            $table = '<table><tr><th>Name</th><th>Time</th></tr><tr><td>Lee</td><td>18:12</td></tr></table>';
            $this->parser->parse('<nav>Results</nav>' . $table);
            self::assertFalse(libxml_use_internal_errors());

            libxml_use_internal_errors(true);
            (new \DOMDocument())->loadXML('<unfinished>');
            $previous = libxml_get_last_error();
            self::assertInstanceOf(\LibXMLError::class, $previous);
            $this->parser->parse('<nav>Results</nav>' . $table);
            self::assertTrue(libxml_use_internal_errors());
            self::assertEquals($previous, libxml_get_errors()[0]);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($original);
        }
    }

    public function testIncompleteMarkupCannotReturnOnlyTheFirstTable(): void
    {
        $one = '<table><tr><th>Name</th><th>Time</th></tr><tr><td>Lee</td><td>18:12</td></tr></table>';
        $two = str_replace('Lee', 'Alex', $one);
        self::assertCount(2, $this->parser->parse($one . '<!--break-->' . $two)->results);
        foreach (['<!--', '<script>', str_repeat('<div>', 300)] as $broken) {
            $parsed = $this->parser->parse($one . $broken . $two);
            self::assertTrue($parsed->has_errors());
            self::assertSame([], $parsed->results);
        }
    }

    public function testParseSimpleResultsTable(): void
    {
        $html = <<<HTML
<html>
<head><title>5K Results</title></head>
<body>
<h1>Annual 5K Championship</h1>
<p>November 10, 2024</p>
<table>
<tr><th>Place</th><th>Name/Age</th><th>Points</th></tr>
<tr><td>1</td><td>John Smith, 35</td><td>100</td></tr>
<tr><td>2</td><td>Jane Doe, 42</td><td>90</td></tr>
<tr><td>3</td><td>Bob Johnson, 28</td><td>80</td></tr>
</table>
</body>
</html>
HTML;

        $results = $this->parser->parse($html);

        $this->assertFalse($results->has_errors());
        $this->assertEquals(3, $results->get_result_count());
        $this->assertStringContainsString('5K', $results->event_name);

        // Check first result
        $this->assertEquals(1, $results->results[0]['place']);
        $this->assertEquals('John Smith', $results->results[0]['athlete_name']);
        $this->assertEquals(35, $results->results[0]['athlete_age']);
        $this->assertEquals(100, $results->results[0]['points']);
    }

    public function testParseResultsWithPayout(): void
    {
        $html = <<<HTML
<table>
<tr><th>Place</th><th>Name/Age</th><th>Points</th></tr>
<tr><td>1</td><td>Thomas Kloos, 31</td><td><b>150</b> ($300)</td></tr>
<tr><td>2</td><td>Phillip Reid, 22</td><td><b>135</b> ($150)</td></tr>
</table>
HTML;

        $results = $this->parser->parse($html);

        $this->assertEquals(2, $results->get_result_count());
        $this->assertEquals(150, $results->results[0]['points']);
        $this->assertEquals(300, $results->results[0]['payout']);
        $this->assertEquals(135, $results->results[1]['points']);
        $this->assertEquals(150, $results->results[1]['payout']);
    }

    public function testParseResultsWithTime(): void
    {
        $html = <<<HTML
<table>
<tr><th>Place</th><th>Name</th><th>Time</th></tr>
<tr><td>1</td><td>John Smith</td><td>15:30</td></tr>
<tr><td>2</td><td>Jane Doe</td><td>1:02:45</td></tr>
</table>
HTML;

        $results = $this->parser->parse($html);

        $this->assertEquals(2, $results->get_result_count());
        $this->assertEquals('15:30', $results->results[0]['time_display']);
        $this->assertEquals(930, $results->results[0]['time_seconds']); // 15*60 + 30
        $this->assertEquals('1:02:45', $results->results[1]['time_display']);
        $this->assertEquals(3765, $results->results[1]['time_seconds']); // 1*3600 + 2*60 + 45
    }

    public function testParseDivisions(): void
    {
        $html = <<<HTML
<h2>OPEN MEN</h2>
<table>
<tr><th>Place</th><th>Name</th><th>Points</th></tr>
<tr><td>1</td><td>John Smith</td><td>100</td></tr>
</table>
<h2>MASTERS 40+</h2>
<table>
<tr><th>Place</th><th>Name</th><th>Points</th></tr>
<tr><td>1</td><td>Bob Johnson</td><td>100</td></tr>
</table>
HTML;

        $results = $this->parser->parse($html);

        $this->assertEquals(2, $results->get_result_count());
        $this->assertContains('Open', $results->divisions);
    }

    public function testPrintedVenueOutranksCityAndRetainsInlineText(): void
    {
        $heading = '<title>2026 River&nbsp;Run - Overall Results</title><h2>River Run, Davis, November 1, 2026</h2>';
        $table = '<table><tr><th>Place</th><th>Name</th></tr><tr><td>1</td><td>Robin Example</td></tr></table>';
        $this->assertSame('Davis', $this->parser->parse($heading . $table)->event_location);
        $venue = '<p><b>Venue:</b> Santa <em>Clara</em>, CA | Date: October 1, 2026</p>';
        $this->assertSame('Santa Clara, CA', $this->parser->parse($heading . $venue . $table)->event_location);
        foreach (['2026-11-01', '11/01/2026', 'November 1st, 2026'] as $date) {
            $report = '<p>Location: Oakland, CA, ' . $date . '</p>' . $table;
            $this->assertSame('Oakland, CA', $this->parser->parse($report)->event_location);
        }
        foreach (['', ', Nov 1, 2026', ', 11/01/2026'] as $suffix) {
            $report = '<p>Venue: Oakland, CA 94612' . $suffix . '</p>' . $table;
            foreach ([false, true] as $background) {
                $parsed = $this->parser->parse($report, ['background' => $background]);
                $this->assertFalse($parsed->has_errors());
                $this->assertSame('Oakland, CA 94612', $parsed->event_location);
                $this->assertSame($suffix === '' ? null : '2026-11-01', $parsed->event_date);
            }
        }
        $mixed = '<p>Venue: Oakland, CA 94612, 11/01/2026</p><p>Results posted November 2nd, 2026</p>';
        foreach ([false, true] as $background) {
            $this->assertSame('2026-11-01', $this->parser->parse($mixed . $table, ['background' => $background])->event_date);
        }
        $this->assertSame('King’s Park', $this->parser->parse('<h1>5K at King’s Park</h1>' . $table)->event_location);
    }

    public function testOnlyVisiblePreambleSuppliesLocations(): void
    {
        $ignored = '<a href="/timing"><h2>Results at Timing Company</h2></a>'
            . '<nav>Venue: Stockton</nav><p hidden>Venue: Roseville</p><p aria-hidden="true">Location: Folsom</p>'
            . '<div style="display: none"><p>Location: Napa</p></div><p style="visibility:hidden">Venue: Chico</p>'
            . '<script>Location: script</script><style>Venue: style</style>';
        $table = '<table><tr><th>Place</th><th>Name</th><th>Club</th></tr>'
            . '<tr><td>1</td><td>Robin Example</td><td>Venue: Club</td></tr></table><p>Location: Footer</p>';
        $this->assertNull($this->parser->parse($ignored . $table)->event_location);
        $layout = '<table><tr><td>Location: Sacramento</td></tr></table>';
        $this->assertSame('Sacramento', $this->parser->parse($ignored . $layout . $table)->event_location);
        $summary = '<table><tr><td>Event Name</td><td>Start Time</td></tr></table>';
        $this->assertSame('Sacramento', $this->parser->parse($summary . $layout . $table)->event_location);
        $links = '<table><tr><td><a href="/list">Results</a></td></tr></table>';
        $this->assertSame('Oakland', $this->parser->parse($links . '<p>Venue: Oakland</p>' . $table)->event_location);
    }

    public function testOverallReportUsesTheCityAfterTheEventName(): void
    {
        $html = '<title>2026 River Run, 10K - Overall Results</title>'
            . '<h2>River Run, 10K, San Jos&eacute;</h2>Nov 1, 2026<br>'
            . '<p>Race results are available at the following link</p>'
            . '<table><tr><th>Place</th><th>Name</th><th>City</th><th>Time</th></tr>'
            . '<tr><td>1</td><td>Robin Example</td><td>Davis</td><td>32:15</td></tr></table>';

        $parsed = $this->parser->parse($html);
        $this->assertSame('San José', $parsed->event_location);
        $this->assertSame('2026-11-01', $parsed->event_date);
        $this->assertSame(1, $parsed->get_result_count());
    }

    public function testDoNotInferVenueFromProseOrAthleteCells(): void
    {
        $table = '<table><tr><th>Place</th><th>Name</th></tr>'
            . '<tr><td>1</td><td>Robin Example</td></tr></table>';
        $this->assertNull($this->parser->parse($table)->event_location);
        $this->assertNull($this->parser->parse('<p>Results at the following link</p>' . $table)->event_location);
        $this->assertNull($this->parser->parse('<h2>Other Race, Oakland</h2>' . $table)->event_location);
    }

    public function testLegacyVenueLabelsAndHeadings(): void
    {
        $this->assertSame('San Francisco, CA', $this->parser->parse('<p>Venue: San Francisco, CA</p>')->event_location);
        $this->assertSame('Oakland', $this->parser->parse('<h1>Winter Run in Oakland</h1>')->event_location);
    }

    public function testLocationEndsAtBreakAndIgnoresLinks(): void
    {
        $heading = '<title>2026 Mile - Overall Results</title><h2>Mile, <em>Davis</em><br>May 1, 2026</h2>';
        $this->assertSame('Davis', $this->parser->parse($heading)->event_location);
        $this->assertNull($this->parser->parse('<h1>Results at <a href="#">This Link</a></h1>')->event_location);
        $this->assertNull($this->parser->parse("<p>Venue:   \nMay 1</p>")->event_location);
        $this->assertNull($this->parser->parse('<p>Venue:&nbsp;</p>')->event_location);
        $this->assertSame('Davis', $this->parser->parse('<p>Location:&nbsp;Davis&nbsp;</p>')->event_location);
        $this->assertSame('Oakland, CA', $this->parser->parse("<p>Race day\nVenue: Oakland, CA</p>")->event_location);
    }

    public function testPrintedHomeFieldsRequireExactHeadings(): void
    {
        $html = '<table><tr><th>Place</th><th>Name</th><th>City</th><th>STATE</th>'
            . '<th>City of event</th><th>State abbreviation</th></tr>'
            . '<tr><td>4</td><td>Example</td><td>West  Davis</td><td>CA</td><td>Oakland</td><td>OR</td></tr></table>';
        $report = $this->parser->parse($html);
        $this->assertNull($report->event_location);
        $this->assertSame('West  Davis', $report->results[0]['city_raw']);
        $this->assertSame('CA', $report->results[0]['state_raw']);
        $this->assertSame(4, $report->results[0]['place']);
        $this->assertNull($report->results[0]['club']);
    }

    public function testRepeatsRequireTheWholeHeadingInTheSameTable(): void
    {
        $html = '<table><thead><tr><th>Place</th><th>Name</th><th>City</th><th>Time</th></tr></thead>'
            . '<tbody><tr><td>1</td><td>Name</td><td>City</td><td>17:00</td></tr>'
            . '<tr><td>PLACE</td><td><strong>Name</strong></td><td> City </td><td>Time</td></tr>'
            . '<tr><th>Place</th><th>Name</th><th>City</th><th>Time</th></tr>'
            . '<tr><td>2</td><td>Example</td><td>Davis</td><td>18:00</td></tr></tbody></table>'
            . '<table><tr><td>Name/Age</td><td>Time</td></tr><tr><td>Runner 33</td><td>20:10</td></tr>'
            . '<tr><td>Name/Age</td><td>Time</td></tr></table>';
        $report = $this->parser->parse($html);
        $this->assertSame([], $report->errors);
        $this->assertSame(['Name', 'Example', 'Runner'], array_column($report->results, 'athlete_name'));
        $this->assertSame(33, $report->results[2]['athlete_age']);
        $this->assertCount(1, $report->warnings);
        $this->assertCount(3, $report->repeated_headers);
        $this->assertArrayNotHasKey('repeated_headers', $report->to_array());
    }

    public function testHeadingsWithoutFinishTimesOrPlaces(): void
    {
        foreach (['<td>Pace</td>', '<td>Age</td><td>Club</td>'] as $columns) {
            $heading = '<tr><td>Name</td>' . $columns . '</tr>';
            $html = '<table>' . $heading . '<tr><td>Runner</td><td>7</td></tr>' . $heading . '</table>';
            $report = $this->parser->parse($html);
            $this->assertSame(['Runner'], array_column($report->results, 'athlete_name'));
            $this->assertCount(1, $report->warnings);
        }
    }

    public function testOneEventWithScoringColumnsAndRepeatedHeadingsRemainsValid(): void
    {
        $heading = '<tr><th>Place</th><th>Name</th><th>Event</th><th>Time</th><th>Total</th></tr>';
        $html = '<table>' . $heading . '<tr><td>1</td><td>Runner</td><td>5 KM</td><td>17:35</td><td>100</td></tr>'
            . $heading . '<tr><td>2</td><td>Other</td><td>5&nbsp; KM</td><td>18:08</td><td>95</td></tr></table>';
        $report = $this->parser->parse($html);
        $this->assertSame([], $report->errors);
        $this->assertSame(['Runner', 'Other'], array_column($report->results, 'athlete_name'));
        $this->assertCount(1, $report->repeated_headers);
    }

    public function testNumberedRowsStillCheckEventsAndKeepFormattedNumbers(): void
    {
        $html = '<table><tr><th>Place</th><th>Name</th><th>Event</th><th>Age</th></tr>'
            . '<tr><td>01</td><td>Runner</td><td>5K</td><td>34</td></tr>'
            . '<tr><td>2.</td><td>Other</td><td>5K</td><td>36*</td></tr></table>';
        $parsed = $this->parser->parse($html);
        $this->assertSame([], $parsed->errors);
        $this->assertSame([1, 2], array_column($parsed->results, 'place'));
        $this->assertSame([34, 36], array_column($parsed->results, 'athlete_age'));
        $mixed = str_replace(['>2.<', 'Other</td><td>5K'], ['>2<', 'Other</td><td>10K'], $html);
        $this->assertTrue($this->parser->parse($mixed)->has_errors());

        $changed = '<table><tr><th>Place</th><th>Name</th><th>Age</th><th>Time</th></tr>'
            . '<tr><td>1</td><td>Runner</td><td>34</td><td>18:00</td></tr>'
            . '<tr><td>2</td><td>Name</td><td>Event</td><td>Time</td></tr>'
            . '<tr><td>3</td><td>Other</td><td>5K</td><td>20:00</td></tr></table>';
        $this->assertTrue($this->parser->parse($changed)->has_errors());
    }

    public function testOverallTableSeparatesAgeFromRankedAgeGroup(): void
    {
        foreach (['DIV PL', 'Division', 'Age Group'] as $label) {
            $heading = '<tr><td>Place</td><td>Name</td><td>City</td><td>Age</td><td>' . $label . '</td><td>Time</td><td>Pace</td></tr>';
            $html = '<table>' . $heading
                . '<tr><td>57</td><td>Runner</td><td>Davis</td><td>43</td><td> 7 F 40- 44 </td><td>18:00</td><td>5:48</td></tr>'
                . str_replace($label, 'Age Group', $heading)
                . '<tr><td>58</td><td>Other</td><td></td><td>&nbsp;</td><td>2 0- 0</td><td>18:03</td><td>5:49</td></tr></table>';
            $report = $this->parser->parse($html);
            $this->assertSame([], $report->errors);
            $this->assertCount(1, $report->repeated_headers);
            $this->assertSame([57, 58], array_column($report->results, 'place'));
            $this->assertSame([43, null], array_column($report->results, 'athlete_age'));
            $this->assertSame(['F', null], array_column($report->results, 'sex'));
            $this->assertSame([7, 2], array_column($report->results, 'division_place'));
            $this->assertSame('F 40-44', $report->results[0]['division']);
            $this->assertSame(' 7 F 40- 44 ', $report->results[0]['age_group_raw']);
        }
    }

    public function testCityAndBibAreOptionalAndAnEmptyGroupRemainsEmpty(): void
    {
        $report = $this->parser->parse('<table><tr><td>Place</td><td>Name</td><td>Age</td><td>Age Group</td><td>Time</td><td>Pace</td></tr>'
            . '<tr><td>1</td><td>Example</td><td>29</td><td></td><td>17:19</td><td>5:34</td></tr></table>');
        $this->assertSame([], $report->errors);
        $this->assertSame(29, $report->results[0]['athlete_age']);
        $this->assertNull($report->results[0]['division_place']);
        $this->assertNull($report->results[0]['sex']);
    }

    public function testNamedDivisionAndUnrankedAgeGroupAreDistinct(): void
    {
        $html = '<table><tr><th>Place</th><th>Name</th><th>Age</th><th>Division</th><th>Time</th><th>Pace</th></tr>'
            . '<tr><td>1</td><td>Example</td><td>46</td><td>Masters</td><td>19:00</td><td>6:07</td></tr></table>';
        $this->assertSame('Masters 40+', $this->parser->parse($html)->results[0]['division']);
        $unranked = str_replace(['Division', 'Masters'], ['Age Group', '45-49'], $html);
        $result = $this->parser->parse($unranked)->results[0];
        $this->assertSame(46, $result['athlete_age']);
        $this->assertSame('45-49', $result['division']);
        $this->assertNull($result['division_place']);
    }

    public function testUnrankedAgeBandValuesAreParsedUnderLegacyGroupHeadings(): void
    {
        foreach (['DIV PL', 'Division'] as $label) {
            $html = '<table><tr><th>Place</th><th>Name</th><th>Age</th><th>' . $label . '</th><th>Time</th><th>Pace</th></tr>'
                . '<tr><td>12</td><td>Example</td><td>43</td><td>F 40-44</td><td>19:00</td><td>6:07</td></tr></table>';
            $report = $this->parser->parse($html);
            $this->assertSame([], $report->errors);
            $this->assertSame(43, $report->results[0]['athlete_age']);
            $this->assertSame('F', $report->results[0]['sex']);
            $this->assertSame('F 40-44', $report->results[0]['division']);
            $this->assertNull($report->results[0]['division_place']);
        }
    }

    public function testSectionSexSurvivesMissingValuesAndConflictsStopImport(): void
    {
        $html = '<html><body><h2>Women</h2><table><tr><th>Place</th><th>Name</th><th>Age</th><th>Age Group</th><th>Time</th><th>Pace</th></tr>'
            . '<tr><td>7</td><td>Example</td><td>46</td><td>2 45-49</td><td>19:00</td><td>6:07</td></tr></table></body></html>';
        $this->assertSame('F', $this->parser->parse($html)->results[0]['sex']);
        $this->assertSame('F', $this->parser->parse(str_replace('2 45-49', '', $html))->results[0]['sex']);
        $this->assertTrue($this->parser->parse(str_replace('2 45-49', '2 M 45-49', $html))->has_errors());
        $links = str_replace('<h2>Women</h2>', '<p><a href="#">Men</a> | <a href="#">Women</a></p>', $html);
        $this->assertNull($this->parser->parse($links)->results[0]['sex']);
        $this->assertSame('F', $this->parser->parse(str_replace('2 45-49', '2 F 45-49', $links))->results[0]['sex']);
    }

    public function testPrintedRanksSurviveAReportedDiscrepancy(): void
    {
        $html = '<table><tr><th>Place</th><th>Name</th><th>Age</th><th>Age Group</th><th>Time</th><th>Pace</th></tr>'
            . '<tr><td>7</td><td>Example</td><td>36</td><td>8 M 1-99</td><td>19:00</td><td>6:07</td></tr></table>';
        $report = $this->parser->parse($html);
        $this->assertSame([], $report->errors);
        $this->assertCount(1, $report->warnings);
        $this->assertSame(7, $report->results[0]['place']);
        $this->assertSame(8, $report->results[0]['division_place']);
    }

    public function testGetPriority(): void
    {
        $this->assertEquals(20, $this->parser->get_priority());
    }

    public function testGetId(): void
    {
        $this->assertEquals('table', $this->parser->get_id());
    }
}
