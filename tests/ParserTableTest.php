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

    public function testGetPriority(): void
    {
        $this->assertEquals(20, $this->parser->get_priority());
    }

    public function testGetId(): void
    {
        $this->assertEquals('table', $this->parser->get_id());
    }
}
