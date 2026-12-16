<?php
/**
 * Tests for Parser Detector
 */

namespace PAUSATF\Results\Tests;

use PHPUnit\Framework\TestCase;
use PAUSATF\Results\Parsers\ParserDetector;

class ParserDetectorTest extends TestCase
{
    private ParserDetector $detector;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/includes/parsers/class-parser-detector.php';
        require_once dirname(__DIR__) . '/includes/parsers/class-parser-table.php';
        require_once dirname(__DIR__) . '/includes/parsers/class-parser-pre.php';
        require_once dirname(__DIR__) . '/includes/parsers/class-parser-word.php';

        $this->detector = new ParserDetector();
    }

    public function testDetectTableParser(): void
    {
        $html = '<html><body><table><tr><td>Test</td></tr></table></body></html>';
        $parser = $this->detector->detect($html);

        $this->assertNotNull($parser);
        $this->assertEquals('table', $parser->get_id());
    }

    public function testDetectPreParser(): void
    {
        $html = '<html><body><pre>' . str_repeat('Result data here ', 50) . '</pre></body></html>';
        $parser = $this->detector->detect($html);

        $this->assertNotNull($parser);
        $this->assertEquals('pre', $parser->get_id());
    }

    public function testDetectWordParser(): void
    {
        $html = '<html xmlns:w="urn:schemas-microsoft-com:office:word"><body><table><tr><td>Test</td></tr></table></body></html>';
        $parser = $this->detector->detect($html);

        $this->assertNotNull($parser);
        $this->assertEquals('word', $parser->get_id());
    }

    public function testWordParserHasHighestPriority(): void
    {
        // Word HTML with tables should be detected as Word, not Table
        $html = <<<HTML
<html xmlns:w="urn:schemas-microsoft-com:office:word" xmlns:o="urn:schemas-microsoft-com:office:office">
<head><meta name="ProgId" content="Word.Document"></head>
<body>
<table><tr><td>Test</td></tr></table>
</body>
</html>
HTML;

        $parser = $this->detector->detect($html);
        $this->assertEquals('word', $parser->get_id());
    }

    public function testWordExportPreservesSmartTagContentAndSelfClosingElements(): void
    {
        $html = '<html xmlns:w="urn:schemas-microsoft-com:office:word"><body><o:SmartTagType name="City"/>'
            . '<table class="MsoNormalTable"><tr><td>Place</td><td>Name</td><td>City</td><td>Time</td></tr>'
            . '<tr><td>1</td><td><st1:PersonName>Example</st1:PersonName></td>'
            . '<td><st1:place><st1:City>West  Davis</st1:City></st1:place></td><td>17:00<o:p>&nbsp;</o:p></td></tr>'
            . '<tr><td>2</td><td>Other<o:p></o:p></td><td>Oakland</td><td>17:19</td></tr>'
            . '</table></body></html>';
        $parsed = $this->detector->detect($html)->parse($html);
        $this->assertSame([], $parsed->errors);
        $this->assertSame(['Example', 'Other'], array_column($parsed->results, 'athlete_name'));
        $this->assertSame(['West  Davis', 'Oakland'], array_column($parsed->results, 'city_raw'));
        $this->assertSame([1020, 1039], array_column($parsed->results, 'time_seconds'));
    }

    public function testWordTimeIgnoresEmptyParagraphVariants(): void
    {
        foreach (["\u{00a0}", '&#x00a0;', '<span>&nbsp;</span>', '&#160;'] as $space) {
            $html = '<html xmlns:w="urn:schemas-microsoft-com:office:word"><table><tr><th>Name</th><th>Time</th></tr>'
                . '<tr><td>First <o:p>Runner</o:p></td><td>14:13<o:p>' . $space . '</o:p></td></tr></table></html>';
            $result = $this->detector->detect($html)->parse($html)->results[0];
            $this->assertSame('First Runner', $result['athlete_name']);
            $this->assertSame(853, $result['time_seconds']);
        }
    }

    public function testLargeWordExportKeepsFixedWidthColumnsAndNewlines(): void
    {
        $html = '<html xmlns:w="urn:schemas-microsoft-com:office:word"><o:SmartTagType name="PersonName"/>'
            . '<body>' . str_repeat('word ', 220000)
            . "<pre>Place Name Bib Time\n1. First Runner<span style=\"mso-spacerun:yes\">   </span>003   14:13\n2. Other Runner   004   14:14</pre></body></html>";
        $parsed = $this->detector->detect($html)->parse($html);
        $this->assertSame([], $parsed->errors);
        $this->assertSame(['003', '004'], array_column($parsed->results, 'bib'));
        $this->assertSame([853, 854], array_column($parsed->results, 'time_seconds'));
    }

    public function testAnalyzeReturnsDetails(): void
    {
        $html = '<html><body><table><tr><td>Test</td></tr></table></body></html>';
        $analysis = $this->detector->analyze($html);

        $this->assertArrayHasKey('has_tables', $analysis);
        $this->assertArrayHasKey('has_pre', $analysis);
        $this->assertArrayHasKey('is_word_html', $analysis);
        $this->assertArrayHasKey('selected_parser', $analysis);

        $this->assertTrue($analysis['has_tables']);
        $this->assertFalse($analysis['has_pre']);
        $this->assertFalse($analysis['is_word_html']);
        $this->assertEquals('table', $analysis['selected_parser']);
    }

    public function testDetectReturnsNullForUnparseable(): void
    {
        $html = 'This is just plain text with no structure';
        $parser = $this->detector->detect($html);

        $this->assertNull($parser);
    }

    public function testEstimateYear(): void
    {
        $html = '<html><body><h1>2024 Championships</h1><table><tr><td>Test</td></tr></table></body></html>';
        $analysis = $this->detector->analyze($html);

        $this->assertEquals(2024, $analysis['estimated_year']);
    }
}
