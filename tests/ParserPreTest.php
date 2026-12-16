<?php
/**
 * Tests for PRE/Fixed-Width Parser
 */

namespace PAUSATF\Results\Tests;

use PHPUnit\Framework\TestCase;
use PAUSATF\Results\Parsers\ParserPre;

class ParserPreTest extends TestCase
{
    private ParserPre $parser;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/includes/parsers/class-parser-pre.php';
        $this->parser = new ParserPre();
    }

    public function testCanParsePreTags(): void
    {
        $html = '<html><body><pre>' . str_repeat('x', 250) . '</pre></body></html>';
        $this->assertTrue($this->parser->can_parse($html));
    }

    public function testCannotParseShortPre(): void
    {
        $html = '<html><body><pre>Short content</pre></body></html>';
        $this->assertFalse($this->parser->can_parse($html));
    }

    public function testCannotParseWithoutPre(): void
    {
        $html = '<html><body><p>No pre tags here</p></body></html>';
        $this->assertFalse($this->parser->can_parse($html));
    }

    public function testParseFixedWidthResults(): void
    {
        $html = <<<HTML
<html>
<head><title>Gimme Shelter 5K</title></head>
<body>
<pre>
Pacific Association/USATF 5K Championship
San Francisco, CA
April 24, 1996

Place   Name                        Bib   Time
    1. Christophe Impens, Albuqu     6    14:13
    2. Matt Guisto, Albuquerque      5    14:13
    3. Gino Van Geyte, Albuquerq     9    14:32
</pre>
</body>
</html>
HTML;

        $results = $this->parser->parse($html);

        $this->assertFalse($results->has_errors());
        $this->assertGreaterThanOrEqual(3, $results->get_result_count());

        // Check first result
        $first = $results->results[0];
        $this->assertEquals(1, $first['place']);
        $this->assertStringContainsString('Christophe', $first['athlete_name']);
    }

    public function testParseWithDivisionMarkers(): void
    {
        $html = <<<HTML
<pre>
Place   Name                     Time   Div
----- ------------------------- -------- -------
    1 Gary Stolz                 29:39  M19-29
    2 Mike Dudley                30:10  M30-34
    3 Jane Smith                 31:45  W19-29
</pre>
HTML;

        $results = $this->parser->parse($html);

        $this->assertGreaterThanOrEqual(1, $results->get_result_count());
    }

    public function testExtractEventMetadata(): void
    {
        $html = <<<HTML
<html>
<head><title>Pacific Sun 10K</title></head>
<body>
<pre>
Pacific Sun 10K Championship
San Francisco, CA
September 4, 2000

Place   Name                     Time
    1. John Smith                29:39
</pre>
</body>
</html>
HTML;

        $results = $this->parser->parse($html);

        $this->assertStringContainsString('10K', $results->event_name);
        $this->assertEquals('2000-09-04', $results->event_date);
        $this->assertStringContainsString('San Francisco', $results->event_location);
    }

    public function testAllSectionsPreserveNamesBibsAndFinishTimes(): void
    {
        $html = "<pre>Women\rPlace   Name                  Bib  Time\r"
            . "1. María L&oacute;pez                001  14:13.01\r"
            . "2. 李 明                      002  14:15</pre>"
            . "<PRE class='results'>Men<br>10000. A.\u{00a0}O’Neil    009    74:00:01</PRE>";
        self::assertTrue($this->parser->can_parse($html));
        $parsed = $this->parser->parse($html);
        self::assertSame([], $parsed->errors);
        self::assertSame(['María López', '李 明', 'A. O’Neil'], array_column($parsed->results, 'athlete_name'));
        self::assertSame(['001', '002', '009'], array_column($parsed->results, 'bib'));
        self::assertSame(['F', 'F', 'M'], array_column($parsed->results, 'sex'));
        self::assertSame([1, 2, 10000], array_column($parsed->results, 'place'));
        self::assertSame([854, 855, 266401], array_column($parsed->results, 'time_seconds'));
        self::assertSame([null, null, null], array_column($parsed->results, 'pace'));
        self::assertSame('14:13.01', $parsed->results[0]['time_display']);
        self::assertSame('1. María López                001  14:13.01', $parsed->results[0]['source_line']);
    }

    public function testExistingArchiveExcerptKeepsPublishedPlacesAndCells(): void
    {
        $text = file_get_contents(__DIR__ . '/fixtures/archive-context/1996-5ka-excerpt.txt');
        $results = $this->parser->parse("<pre>Place   Name                        Bib   Time   Place   Div    Place     Pace\n$text</pre>");
        self::assertSame([], $results->errors);
        self::assertSame([1, 2], array_column($results->results, 'place'));
        self::assertSame(['Christophe Impens', 'Matt Guisto'], array_column($results->results, 'athlete_name'));
        self::assertSame(['14:13', '14:13'], array_column($results->results, 'time_display'));
        self::assertSame(['4:34', '4:34'], array_column($results->results, 'pace'));
        self::assertSame(['6', '5'], array_column($results->results, 'bib'));
        self::assertSame([1, 2], array_column($results->results, 'division_place'));
        self::assertSame(explode("\n", rtrim($text, "\n")), array_column($results->results, 'source_line'));
    }

    public function testRoadPrintoutKeepsPageBreaksAndSeparatePlaces(): void
    {
        $html = file_get_contents(__DIR__ . '/fixtures/road-printout.html');
        $html = str_replace(["\n       2", ' 1519', '</pre>'], ["\n\f       2", '  1519', "\x1a\n</pre>"], $html);
        $parsed = $this->parser->parse($html);
        self::assertSame([], $parsed->errors);
        self::assertSame('Spring 12K', $parsed->event_name);
        self::assertSame('2003-03-23', $parsed->event_date);
        self::assertSame([1, 2, 3], array_column($parsed->results, 'place'));
        self::assertSame([1, 1, 2], array_column($parsed->results, 'sex_place'));
        self::assertSame([1, 1, 2], array_column($parsed->results, 'division_place'));
        self::assertSame([2, 1, 2], array_column($parsed->results, 'division_total'));
        self::assertSame(['007', '1519', '913'], array_column($parsed->results, 'bib'));
        self::assertSame([2700, 2700, 3671], array_column($parsed->results, 'time_seconds'));
        [$first, $second, $last] = $parsed->results;
        self::assertSame('Ana Ríos', $first['athlete_name']);
        self::assertSame('Oakland, CA', $first['hometown']);
        self::assertSame('Tribute', $first['club_or_special']);
        self::assertNull($first['club']);
        self::assertNull($second['hometown']);
        self::assertStringStartsWith("\f       2 ", $second['source_line']);
        self::assertSame('F40-44', $last['printed_division']);
        self::assertSame('Masters 40+', $last['division']);
        self::assertSame('8:13', $last['pace']);
    }

    public function testRoadHeadersDatesAndOrdinaryOverallReports(): void
    {
        $html = file_get_contents(__DIR__ . '/fixtures/road-printout.html');
        $noHeaders = preg_replace("/^ +(?:Place|O'All).*\n/m", '', $html);
        self::assertNotEmpty($this->parser->parse($noHeaders)->errors);
        foreach (["\r", "\r\n"] as $newline) {
            $report = str_replace("\n", $newline, str_replace('<hr>', "\n<hr>", $html));
            self::assertSame('2003-03-23', $this->parser->parse($report)->event_date);
        }
        $ordinary = $this->parser->parse("<pre>O'All Name Bib Time\n1 Test Runner 003 22:34</pre>");
        self::assertSame(['Test Runner'], array_column($ordinary->results, 'athlete_name'));
        $plain = $this->parser->parse("<pre>Place Name Bib Time Sex Div Age Div Place\n1 Ace Runner 123 02:00 1 M20-24 24 1</pre>");
        self::assertSame(['Ace Runner'], array_column($plain->results, 'athlete_name'));
        $overall = $this->parser->parse("<pre>Spring 5K Timing by: Local Timers\nO'All Name Bib Time Sex Div Age Div Place\n1 Ace Runner 123 02:00 1 M20-24 24 1</pre>");
        self::assertSame('Spring 5K', $overall->event_name);
        self::assertSame(['Ace Runner'], array_column($overall->results, 'athlete_name'));
        $vendor = "Humboldt Redwoods 1/2 Marathon Timing by: It's About Time";
        $printed = str_replace(['Spring 12K', '<pre>'], ['Redwoods Half Marathon', "<pre>$vendor"], $html);
        self::assertSame('Redwoods Half Marathon', $this->parser->parse($printed)->event_name);
    }

    public function testRoadPrintoutRequiresAnExplicitMatchingHeadingForGaps(): void
    {
        $html = file_get_contents(__DIR__ . '/fixtures/road-printout.html');
        $women = preg_replace('/^ +2 Chris.*\n/m', '', $html);
        foreach (['', '<h4>MENS RESULTS</h4>', '<h4 class="title">MENS RESULTS</h4><hr>'] as $heading) {
            self::assertNotEmpty($this->parser->parse(str_replace('<pre>', $heading . '<pre>', $women))->errors);
        }
        $parsed = $this->parser->parse(str_replace('<pre>', '<h4>WOMENS RESULTS</h4><pre>', $women));
        self::assertSame([1, 3], array_column($parsed->results, 'place'));
        $styled = '<h4 align="center">WOMEN&rsquo;S RESULTS</h4><br>';
        $variant = $this->parser->parse(str_replace('<pre>', $styled . '<pre>', $women));
        self::assertSame($parsed->results, $variant->results);
        self::assertSame('F', $variant->metadata['road_list']);
        $unlabelled = $this->parser->parse(str_replace('       3 Bea', '       2 Bea', $women));
        self::assertSame('F', $unlabelled->metadata['road_list']);
        self::assertNotEmpty($unlabelled->warnings);
    }

    public function testSplitRoadTitlesRequireTheSameRaceAndDistance(): void
    {
        $html = file_get_contents(__DIR__ . '/fixtures/road-printout.html');
        $page = str_replace(['<title>Spring 12K</title>', 'h3>'], ['<title>12K Mens Results - 2003</title>', 'h1>'], $html);
        $men = str_replace('<pre>', '<h4>MENS RESULTS</h4><pre>', preg_replace('/^ +[13] .*\n/m', '', $page));
        $women = str_replace(['<pre>', 'Mens Results'], ['<h4>WOMENS RESULTS</h4><pre>', 'Womens Results'], preg_replace('/^ +2 .*\n/m', '', $page));
        $race = $this->parser->parse($men);
        self::assertSame('Spring 12K', $race->event_name);
        $key = $race->results[0]['road_event'];
        self::assertNotEmpty($key);
        self::assertSame($key, $this->parser->parse($women)->results[0]['road_event']);
        foreach (['Spring 12K' => 'Winter 12K', '12K Womens' => '10K Womens', '<h1>' => '<h1>Other</h1><h1>'] as $from => $to) {
            $other = $this->parser->parse(str_replace($from, $to, $women));
            self::assertNotSame($key, $other->results[0]['road_event']);
        }
    }

    public function testDamagedRoadPrintoutsReturnNoPartialResults(): void
    {
        $html = file_get_contents(__DIR__ . '/fixtures/road-printout.html');
        foreach ([
            ['Ana Ríos', '        '], ['Out Of', ''], ["O'All", 'Place'], ['----- ---', '---- ---'], ['  913', '  007'], ['  913', '    7'],
            ["\n       3", "\n       2"], ['2 F 40', '3 F 40'], ['43     2', '43     1'],
            ['43     2      2', '43     2      3'], ['F 40-44', 'F 45-49'], ['1:01:11', '  44:59'],
            ['8:13', '8:61'], ['Chris Lee', "Chris\fLee"], ['Chris Lee', '         '],
            ["\n       3", "\n\x1a\n       3"], ['</pre>', '</pre><pre>1 Other Athlete 44:11</pre>'],
        ] as [$from, $to]) {
            $parsed = $this->parser->parse(str_replace($from, $to, $html));
            self::assertNotEmpty($parsed->errors, $from);
            self::assertSame([], $parsed->results);
        }
    }

    private static function ageTables(): string
    {
        $heading = "PLACE NAME                AGE CLUB                           HOMETOWN           ST TIME\n"
            . "===== =================== === ============================== ================== == =====\n";
        $overall = "%5d %-19s %3d %-30s %-18s %2s %7s\n";
        $summary = "%5d %5d %-19s %3d %-18s %2s %7s\n";
        return "<pre>\nWOMEN AGE-GROUP RESULTS\nMEN AGE-GROUP RESULTS\nWOMEN\n" . $heading
            . sprintf($overall, 1, 'Sam Runner', 42, 'River Road', 'Bay Town', 'CA', '22:03')
            . sprintf($overall, 2, 'Avery North', 39, '', '', '', '22:15')
            . sprintf($overall, 3, 'Devon Hill', 40, 'Track Club', 'East Bay', 'CA', '25:00')
            . "</pre><pre>MEN\n" . $heading
            . sprintf($overall, 1, 'Sam Runner', 42, 'Mountain', 'Bay Town', 'CA', '22:03')
            . "</pre><pre>WOMEN AGE-GROUP RESULTS\nFEMALE AGE GROUP: 39 AND UNDER ****\n"
            . sprintf($summary, 1, 2, 'Avery North', 39, '', '', '22:15')
            . "FEMALE AGE GROUP: 40 - 49 ****\n"
            . sprintf($summary, 1, 1, 'Sam Runner', 42, 'Bay Town', 'CA', '22:03')
            . sprintf($summary, 2, 3, 'Devon Hill', 40, 'East Bay', 'CA', '25:00')
            . "FEMALE AGE GROUP: 70 AND OVER ****\n"
            . "</pre><pre>MEN AGE-GROUP RESULTS\n MALE AGE GROUP: 40 - 49 ****\n"
            . sprintf($summary, 1, 1, 'Sam Runner', 42, 'Bay Town', 'CA', '22:03')
            . '</pre>';
    }

    public function testAgeTablesMatchOverallPlacesWithoutDuplicatingFinishers(): void
    {
        $html = self::ageTables();
        $parsed = $this->parser->parse($html);
        self::assertSame([], $parsed->errors);
        self::assertCount(4, $parsed->results);
        self::assertSame(['F', 'F', 'F', 'M'], array_column($parsed->results, 'sex'));
        self::assertSame([1, 2, 3, 1], array_column($parsed->results, 'place'));
        self::assertSame([1, 1, 2, 1], array_column($parsed->results, 'division_place'));
        self::assertSame(['Masters 40+', 'Open', 'Masters 40+', 'Masters 40+'], array_column($parsed->results, 'division'));
        self::assertSame(['River Road', null, 'Track Club', 'Mountain'], array_column($parsed->results, 'club'));
        self::assertSame([1323, 1335, 1500, 1323], array_column($parsed->results, 'time_seconds'));
        self::assertStringContainsString('Track Club', $parsed->results[2]['source_line']);
        self::assertStringStartsWith('    2     3 Devon Hill', $parsed->results[2]['division_source_line']);
        self::assertStringContainsString($parsed->results[2]['division_source_line'], $html);
    }

    public function testOrdinaryAgeGroupCaptionsDoNotRequireAdditionalTables(): void
    {
        foreach (['WOMEN AGE-GROUP RESULTS', "WOMEN AGE-GROUP RESULTS\nMEN AGE-GROUP RESULTS"] as $title) {
            $parsed = $this->parser->parse("<pre>$title\nWOMEN\nPlace  Name          Time\n1. Alex Runner     18:00</pre>");
            self::assertSame([], $parsed->errors);
            self::assertSame('Alex Runner', $parsed->results[0]['athlete_name']);
        }
    }

    public function testAgeTablesRecognizePrintedSpacesAndUseThePrintedAgeBracket(): void
    {
        $html = str_replace(["\n MALE AGE GROUP: 40 - 49", 'WOMEN AGE-GROUP', 'MEN AGE-GROUP'],
            ["\n MALE AGE GROUP: 70 AND OVER", 'WOMEN&nbsp;AGE-GROUP', 'MEN&nbsp;AGE-GROUP'], self::ageTables());
        $html = str_replace([' 42 Mountain', '  22:03'], [' 82 Mountain', '1:02:03'], $html);
        $offset = (int) strrpos($html, ' 42 ');
        $html = substr_replace($html, ' 82 ', $offset, 4);
        $parsed = $this->parser->parse($html);
        self::assertSame([], $parsed->errors);
        self::assertSame(82, $parsed->results[3]['athlete_age']);
        self::assertSame('Veterans 70+', $parsed->results[3]['division']);
        self::assertSame(3723, $parsed->results[3]['time_seconds']);
    }

    public function testAgeTablesDetectLegacyLineEndingsBeforeCheckingCompleteness(): void
    {
        foreach (["\r", "\r\n"] as $separator) {
            $html = str_replace("\n", $separator, self::ageTables());
            $overall = explode('</pre><pre>WOMEN AGE-GROUP RESULTS', $html)[0] . '</pre>';
            $partial = $this->parser->parse($overall);
            self::assertTrue($partial->has_errors());
            self::assertSame([], $partial->results);
            self::assertSame('Track Club', $this->parser->parse($html)->results[2]['club']);
        }
    }

    public function testMissingNavigationCannotHideMissingAgeTables(): void
    {
        $overall = explode('</pre><pre>WOMEN AGE-GROUP RESULTS', self::ageTables())[0] . '</pre>';
        foreach (['WOMEN', 'MEN'] as $caption) {
            $parsed = $this->parser->parse(str_replace("\n$caption AGE-GROUP RESULTS", '', $overall));
            self::assertTrue($parsed->has_errors());
            self::assertSame([], $parsed->results);
        }
    }

    public function testDamagedLinksCannotTurnAnAgeReportIntoStandaloneRows(): void
    {
        $club = explode('</pre><pre>WOMEN AGE-GROUP RESULTS', self::ageTables())[0] . '</pre>';
        $pace = explode('</pre><pre>WOMEN AGE GROUP RESULTS', self::linkedPaceTables())[0] . '</pre>';
        foreach ([
            str_replace("WOMEN AGE-GROUP RESULTS\nMEN AGE-GROUP RESULTS\n", '', $club),
            '<pre>Race Overview</pre>' . $club,
            str_replace("WOMEN OVERALL RESULTS\nMEN OVERALL RESULTS\n", '', $pace),
            str_replace("WOMEN AGE GROUP RESULTS\nMEN AGE GROUP RESULTS", '', $pace),
        ] as $incomplete) {
            $parsed = $this->parser->parse($incomplete);
            self::assertTrue($parsed->has_errors());
            self::assertSame([], $parsed->results);
        }
        $ordinary = "<pre>OVERALL RESULTS\nPLACE NAME TIME\n1 SAM RUNNER 23:04\nSee age group results here.</pre>";
        self::assertSame('SAM RUNNER', $this->parser->parse($ordinary)->results[0]['athlete_name']);
    }

    public function testAgeTableDisagreementsStopReplacement(): void
    {
        $html = self::ageTables();
        $last = '    2     3 Devon Hill';
        foreach ([
            [$last, '    2     1 Devon Hill'], [$last, '    1     3 Devon Hill'], [$last, '    2     3 Davon Hill'],
            ['FEMALE AGE GROUP: 40 - 49', 'MALE AGE GROUP: 40 - 49'], ['39 AND UNDER', '38 AND UNDER'],
            ['FEMALE AGE GROUP: 70 AND OVER', 'FEMALE AGE GROUP: 40 - 49'],
            ['    3 Devon Hill         ', '    4 Devon Hill         '],
            ['    3 Devon Hill           40 Track Club', '    2 Devon Hill           40 Track Club'],
            [' 40 Track Club', ' xx Track Club'], ['FEMALE AGE GROUP: 40 - 49', 'FEMALE AGE GROUP: 40 - 59'],
            ['25:00', '25:77'],
            ['FEMALE AGE GROUP: 70 AND OVER', 'FEMALE AGE GROUP: 70 AND OVER' . "\n5K RESULTS"],
        ] as [$from, $to]) {
            $changed = str_replace($from, $to, $html);
            self::assertNotSame($html, $changed);
            $parsed = $this->parser->parse($changed);
            self::assertTrue($parsed->has_errors(), $to);
            self::assertSame([], $parsed->results);
        }
        $start = (int) strpos($html, $last);
        $row = substr($html, $start, (int) strpos($html, "\n", $start) - $start + 1);
        foreach (['', $row . $row, str_replace('25:00', '25:01', $row), str_replace('East Bay', 'West Bay', $row),
            str_replace(' 40 ', ' 41 ', $row), str_replace(' CA ', ' NV ', $row)] as $replacement) {
            self::assertNotSame($row, $replacement);
            $parsed = $this->parser->parse(str_replace($row, $replacement, $html));
            self::assertTrue($parsed->has_errors());
            self::assertSame([], $parsed->results);
        }
        self::assertTrue($this->parser->parse(substr($html, 0, (int) strrpos($html, '<pre>')))->has_errors());
    }

    private const SPLIT_HEADER = "      DIV PL                                                     PACE\n"
        . "PLACE /TOTAL   NAME                AGE S TOWN            TIME    /MILE\n"
        . "===== ======== =================== === = =============== ======= =====\n";

    private static function linkedPaceTables(): string
    {
        $summary = "%5d %5d %-19s %3d %-18s %2s %7s\n";
        $first = '    1   1/1    Avery  North         37 F Bay Town          23:04  5:46 ';
        return "<pre>WOMEN OVERALL RESULTS\nMEN OVERALL RESULTS\nWOMEN AGE GROUP RESULTS\nMEN AGE GROUP RESULTS</pre>"
            . "<pre>Womens' Results\n" . self::SPLIT_HEADER . $first . "\n</pre>"
            . "<pre>Mens' Results\n" . self::SPLIT_HEADER . str_replace(' F ', ' M ', $first) . "\n"
            . "    2          Alex Runner             m                   40:12 10:03 \n</pre>"
            . "<pre>WOMEN AGE GROUP RESULTS\nFEMALE AGE GROUP: 39 AND UNDER ****\n"
            . sprintf($summary, 1, 1, 'Avery  North', 37, 'Bay Town', 'CA', '23:04') . '</pre>'
            . "<pre>MEN AGE GROUP RESULTS\nMALE AGE GROUP: 39 AND UNDER ****\n"
            . sprintf($summary, 1, 1, 'Avery  North', 37, 'Bay Town', 'CA', '23:04') . '</pre>';
    }

    public function testPaceTablesWithLinkedAgeGroupsKeepTheUnrankedFinisher(): void
    {
        $html = self::linkedPaceTables();
        $parsed = $this->parser->parse($html);
        self::assertSame([], $parsed->errors);
        self::assertSame([1, 1, 2], array_column($parsed->results, 'place'));
        self::assertSame(['F', 'M', 'm'], array_column($parsed->results, 'sex'));
        self::assertSame([1, 1, null], array_column($parsed->results, 'division_place'));
        self::assertSame(['Open', 'Open', null], array_column($parsed->results, 'division'));
        self::assertSame([1, 1, null], array_column($parsed->results, 'division_total'));
        self::assertCount(2, array_column($parsed->results, 'division_source_line'));
        self::assertStringContainsString('CA   23:04', $parsed->results[0]['division_source_line']);
        self::assertStringContainsString('23:04  5:46 ', $parsed->results[0]['source_line']);
        foreach ([
            ['1/1 ', '1/2 '], ['    1     1 Avery', '    1     2 Avery'], ['1/1 ', '0/1 '],
            ['CA   23:04', 'CA   24:04'], ['Bay Town           CA', 'Hill Bay           CA'],
            ['WOMEN OVERALL RESULTS', ''], ["Mens' Results", "Womens' Results"],
            ['39 AND UNDER', '40 - 49'], ['37 F', '37 M'],
        ] as [$from, $to]) {
            $changed = str_replace($from, $to, $html);
            self::assertNotSame($html, $changed);
            $failed = $this->parser->parse($changed);
            self::assertTrue($failed->has_errors(), $from);
            self::assertSame([], $failed->results);
        }
        self::assertTrue($this->parser->parse(substr($html, 0, (int) strrpos($html, '<pre>')))->has_errors());
    }

    public function testDamagedOrReRankedContinuationCannotReplaceTheFirstPage(): void
    {
        $row = '    1   1/42   Avery  North         37 F Bay Town          23:04  5:46 ';
        $blank = '    2          Alex Runner             m                   40:12 10:03 ';
        $prefix = "<pre>April 1, 1997\n" . self::SPLIT_HEADER;
        foreach ([
            $blank . "</pre><pre>\n" . $blank,
            $row . "\n" . str_replace(['    2 ', '40:12', '10:03'], ['      ', '     ', '     '], $blank),
            $row . "\nApril 1, 2000\n" . self::SPLIT_HEADER . $blank,
            str_replace('    1 ', '    8 ', $row) . "\nFEMALE AGE GROUP: 30 - 39\n" . self::SPLIT_HEADER . $row,
            str_replace('1/42', '2/42', $row),
            $row . "\n" . str_replace('  1/42 ', ' 1/42  ', $row),
            $row . "\nWOMEN",
            $row . "\n" . str_replace(' F ', ' f ', $row),
            str_replace('    1 ', '    8 ', $row) . "\n" . self::SPLIT_HEADER . $row,
        ] as $tail) {
            $failed = $this->parser->parse($prefix . $tail . '</pre>');
            self::assertTrue($failed->has_errors(), $tail);
            self::assertSame([], $failed->results);
        }
    }

    public function testDivisionTotalAndPaceSpanTwoHeaderLines(): void
    {
        $first = '    1   1/42   Avery  North         37 F Bay Town          23:04  5:46 ';
        $second = '    2          Alex Runner             m                   40:12 10:03 ';
        $html = "<pre>WOMEN\n" . self::SPLIT_HEADER . $first . "\n" . $second
            . "\nMEN\n" . self::SPLIT_HEADER . str_replace(' F ', ' M ', $first) . '</pre>';
        $parsed = $this->parser->parse($html);
        self::assertSame([], $parsed->errors);
        self::assertSame([1, 2, 1], array_column($parsed->results, 'place'));
        self::assertSame([1, null, 1], array_column($parsed->results, 'division_place'));
        self::assertSame([37, null, 37], array_column($parsed->results, 'athlete_age'));
        self::assertSame(['Avery  North', 'Alex Runner', 'Avery  North'], array_column($parsed->results, 'athlete_name'));
        self::assertSame(['F', 'm', 'M'], array_column($parsed->results, 'sex'));
        self::assertCount(1, $parsed->warnings);
        self::assertSame(['23:04', '40:12', '23:04'], array_column($parsed->results, 'time_display'));
        self::assertSame([1384, 2412, 1384], array_column($parsed->results, 'time_seconds'));
        self::assertSame(['5:46', '10:03', '5:46'], array_column($parsed->results, 'pace'));
        self::assertSame([null, null, null], array_column($parsed->results, 'bib'));
        self::assertSame([null, null, null], array_column($parsed->results, 'club'));
        self::assertSame($first, $parsed->results[0]['source_line']);
        self::assertSame($second, $parsed->results[1]['source_line']);
    }

    public function testDivisionPrintoutKeepsSpacingAndDistinguishesTiesFromRepeatedLines(): void
    {
        $row = '    1   1/42   Avery  North         37 F Bay Town          23:04  5:46 ';
        $header = str_replace(' ', '&nbsp;', self::SPLIT_HEADER);
        $encoded = str_replace(' ', '&nbsp;', $row);
        $prefix = "<pre>$header$encoded\n";
        $parsed = $this->parser->parse($prefix . str_replace('Bay Town', 'Hill Bay', $row) . '</pre>');
        self::assertSame([], $parsed->errors);
        self::assertCount(2, $parsed->results);
        self::assertSame(str_replace(' ', "\u{00a0}", $row), $parsed->results[0]['source_line']);
        $repeat = $this->parser->parse($prefix . rtrim($row) . '</pre>');
        self::assertTrue($repeat->has_errors());
        self::assertSame([], $repeat->results);
    }

    public function testMalformedDivisionPrintoutCannotReplaceTheFirstSection(): void
    {
        $row = '    1   1/42   Avery  North         37 F Bay Town          23:04  5:46 ';
        $prefix = '<pre>' . self::SPLIT_HEADER . str_replace('Bay Town', 'Hill Bay', $row) . "\n";
        self::assertCount(2, $this->parser->parse($prefix . self::SPLIT_HEADER . $row . '</pre>')->results);
        foreach ([
            ['1/42', '0/42'], ['1/42', '2/01'], ['1/42', '1/00'], ['1/42', '  /5'],
            ['1/42', '    '], ['37 F', '   F'], ['37 F', '37  '], ['37 F', '3x F'],
            ['Avery  North', '            '], ['Bay Town', '22:13   '],
            ['23:04', '     '], ['23:04', '22:61'], ['23:04', '  DNF'],
            ['5:46', '    '], ['5:46', '0:00'], ['5:46', '5:60'], ['Bay Town', 'Bay'],
        ] as [$from, $to]) {
            $parsed = $this->parser->parse($prefix . self::SPLIT_HEADER . str_replace($from, $to, $row) . '</pre>');
            self::assertTrue($parsed->has_errors(), "$from to $to");
            self::assertSame([], $parsed->results);
        }
        foreach (["      DIV PL                                                     PACE\n",
            self::SPLIT_HEADER, str_replace('PACE', 'GUN', self::SPLIT_HEADER) . $row] as $tail) {
            self::assertTrue($this->parser->parse($prefix . $tail . '</pre>')->has_errors());
        }
    }

    public function testTabbedColumnsDoNotShiftPlaceIntoBibOrAgeIntoTime(): void
    {
        $html = "<pre>Overall\tDiv.\tBib #\tName\t\t\tAge Div.State\tTime\nPlace\tPlace\n"
            . "1\t1\t003\tAlex Runner\t35\t35-39w\tCA\t0:48:02\n"
            . "2\t1\t011\tRay Runner\t41\t40-44M\tCA\t0:49:32</pre>";
        $parsed = $this->parser->parse($html);
        self::assertSame([], $parsed->errors);
        self::assertSame(['003', '011'], array_column($parsed->results, 'bib'));
        self::assertSame([35, 41], array_column($parsed->results, 'athlete_age'));
        self::assertSame(['w', 'M'], array_column($parsed->results, 'sex'));
        self::assertSame(['Open', 'Masters 40+'], array_column($parsed->results, 'division'));
        self::assertSame(['Alex Runner', 'Ray Runner'], array_column($parsed->results, 'athlete_name'));
        self::assertSame([2882, 2972], array_column($parsed->results, 'time_seconds'));
        self::assertTrue($this->parser->parse(str_replace('35-39w', '45-39w', $html))->has_errors());
    }

    public function testNonfinishDoesNotUseThePaceAsAFinish(): void
    {
        $html = "<pre>Place  Name                Bib  Time      Pace\n"
            . "1. Ana Runner              003  1:02:03   5:08\n2. Sam Runner              004  DNF</pre>";
        $parsed = $this->parser->parse($html);
        self::assertSame([], $parsed->errors);
        self::assertSame(['1:02:03', 'DNF'], array_column($parsed->results, 'time_display'));
        self::assertSame([3723, null], array_column($parsed->results, 'time_seconds'));
        self::assertSame(['5:08', null], array_column($parsed->results, 'pace'));
    }

    public function testMalformedRowsAndRepeatBibsPreventPartialResults(): void
    {
        $first = "<pre>Place  Name                Bib  Time      Pace\n1. Ana Runner              003  14:13     5:08\n";
        foreach (['2.                         004  14:14     5:10', '2. Lee Runner              004  14:91     5:10',
            '2. Lee Runner              004            5:10', '2. Lee Runner              004  12:65:30',
            '2. Lee Runner              004', '2. Lee Runner              004  14:01x',
            '2. Lee Runner              004  00:00', '2. Lee Runner              004  12:34:56:01',
            '65536. Lee Runner          004  15:15', '2.', '2. Lee Runner   004   21:01   4:34   5:01',
            '1. Ana Runner              003  14:13     5:08', '2. Bad' . chr(255) . ' Name    004  14:13'] as $line) {
            $parsed = $this->parser->parse($first . $line . '</pre>');
            self::assertTrue($parsed->has_errors(), bin2hex($line));
            self::assertSame([], $parsed->results);
        }
        self::assertTrue($this->parser->parse($first . '</pre><pre>2. Pat Runner   004  14:14')->has_errors());
        self::assertTrue($this->parser->parse($first . '</pre><pre>Place Name Bib Time</pre>')->has_errors());
    }

    public function testLegacyEncodingAndPrintedDivisionAtLineEnd(): void
    {
        $html = "<meta charset='windows-1252'><pre>Place   Name              Time   Div\n"
            . "1. Ren\xe9e Runner           17:13  w40-44</pre>";
        $parsed = $this->parser->parse($html);
        self::assertSame([], $parsed->errors);
        self::assertSame('Renée Runner', $parsed->results[0]['athlete_name']);
        self::assertSame('w', $parsed->results[0]['sex']);
        self::assertSame('Masters 40+', $parsed->results[0]['division']);
        self::assertTrue($this->parser->parse(str_replace('w40-44', 'w45-39', $html))->has_errors());
    }

    public function testUnplacedMergedOrAmbiguousRowsNeedReview(): void
    {
        $first = "<pre>Winter 5K\nPlace Name Bib Time\n1. Ana Runner  003  15:00\n";
        foreach (['-- Bob Runner   DNF', 'DQ Bob Runner', 'Women Runner   16:45',
            '</pre><pre>Bob Runner   16:45', '2. Bob  004  16:45 3. Lee 005 16:46',
            "Marathon Championship\nPlace Name Bib Time\n2. Bob Runner  004  16:45",
            "</pre><pre>Spring 10K\nPlace Name Bib Time\n2. Bob Runner  004  16:45",
            "Place Name Gun Time Chip Time\n2. Ana Runner  15:00  14:59",
            "Place Name Time  Pace\n2. Ana           4:11",
            "Place Name         Time Pace\n2. Ana Runner DNF  5:20",
            "Women 10K Championship\nPlace Name Time\n2. Ana Runner  15:00",
            "Place Name Time   Min/Mi\n2. Ana            4:11",
            "PL Athlete Name Time Score     PL Athlete Name Time Score\n2. Bob 16:45 2 5. Ana 17:00 5",
        ] as $tail) {
            $parsed = $this->parser->parse($first . $tail . '</pre>');
            self::assertTrue($parsed->has_errors(), $tail);
            self::assertSame([], $parsed->results);
        }
    }

    public function testColumnOrderDistinguishesBibAgeAndPrintedSex(): void
    {
        foreach ([
            ['Place Name Bib Age Sex Time', '1. Alex Runner   007  38  F  16:44', '007', 38, 'F'],
            ['Place Runner Bib Age Finish Time', '1. Alex Runner   007  38  16:44', '007', 38, null],
            ['Place Athlete Bib Age Time', '1. Alex Runner   007  38  16:44', '007', 38, null],
            ['Place Name Age Bib Time', '1. Alex Runner   38  007  16:44', '007', 38, null],
            ['Place Name Bib Time', '1. Alex Runner   D42   16:44', 'D42', null, null],
            ['Place Name Time Bib', '1. Alex Runner   16:44  007', '007', null, null],
            ['Place Div/Tot No. Name Ag S City St Time Pace', '1 1/9 007 Alex Runner   38 F Auburn CA 16:44 5:23', '007', 38, 'F'],
            ['Place SexP DivP Name S A Location Time Pace Bib', '1 1 1 Alex Runner   F 38 Auburn CA 16:44 5:23 007', '007', 38, 'F'],
            ['OVL PL  FNAME   LNAME   AGE SEX CLAS ST TIME CLS PL', '1   Alex    Runner   38   F   F35  CA  16:44 1', null, 38, 'F'],
        ] as [$header, $row, $bib, $age, $sex]) {
            $html = "<pre><b>$header</b>\n$row</pre>";
            self::assertTrue($this->parser->can_parse($html));
            $parsed = $this->parser->parse($html);
            self::assertSame([], $parsed->errors, $header);
            $result = $parsed->results[0];
            self::assertSame('Alex Runner', $result['athlete_name']);
            self::assertSame($bib, $result['bib']);
            self::assertSame($age, $result['athlete_age']);
            self::assertSame($sex, $result['sex']);
        }
    }

    public function testRepeatedTabHeadingsPreserveSeparateDivisionPlacesAndRaceNumbers(): void
    {
        $html = "<pre>Pl\tWomen\t\t Time\tAge\tPl/Age\tRace #\tPace\n"
            . "1\tAlex Runner\t0:17:28\t00-39\t1\t096\t5:38\n"
            . "Pl\t Men\t\t\tTime\tAge\tPl/Age\tRace #\tPace\n"
            . "1\tPat Runner\t0:16:32\t40-49\t1\t097\t5:19</pre>";
        $parsed = $this->parser->parse($html);
        self::assertSame([], $parsed->errors);
        self::assertSame(['F', 'M'], array_column($parsed->results, 'sex'));
        self::assertSame([1, 1], array_column($parsed->results, 'place'));
        self::assertSame(['096', '097'], array_column($parsed->results, 'bib'));
        self::assertSame(['Open', 'Masters 40+'], array_column($parsed->results, 'division'));
        self::assertSame([null, null], array_column($parsed->results, 'athlete_age'));
        self::assertSame([1048, 992], array_column($parsed->results, 'time_seconds'));
        self::assertTrue($this->parser->parse(str_replace('097', '', $html))->has_errors());
        self::assertTrue($this->parser->parse(str_replace('40-49', '45-39', $html))->has_errors());
    }

    public function testPaceBeforeFinishDoesNotBecomeTheFinish(): void
    {
        $parsed = $this->parser->parse("<pre>Place Name Pace Time\n1. Ana Runner   5:20  15:00</pre>");
        self::assertSame([], $parsed->errors);
        self::assertSame('5:20', $parsed->results[0]['pace']);
        self::assertSame('15:00', $parsed->results[0]['time_display']);
        self::assertSame(900, $parsed->results[0]['time_seconds']);
    }

    public function testIndividualFinishersAreSeparateFromTeamStandings(): void
    {
        $html = "<pre>Winter 5K Championship\nPlace Name Bib Time\n1 Alex Runner  001  15:12\n"
            . "Winter 5K Championship\nPlace Name Bib Time\n2 Bea Runner  002  16:20\n"
            . "Team Results\nPlace Team Name Time\n1. Local Club   1:28:10\n2. Other Club   1:29:11\n"
            . "Women\n1. Ana Runner  003  16:41</pre>";
        $parsed = $this->parser->parse($html);
        self::assertSame([], $parsed->errors);
        self::assertSame(['001', '002', '003'], array_column($parsed->results, 'bib'));
        $separate = str_replace(['Team Results', 'Women'], ['</pre><pre>Team Results', '</pre><pre>Women'], $html);
        $separate = str_replace('Team Name Time', 'Team 1st 2nd Total', $separate);
        $separate = str_replace('Women', "Women\nPlace Name Bib Time", $separate);
        $sections = $this->parser->parse($separate);
        self::assertSame([], $sections->errors);
        self::assertSame($parsed->results, $sections->results);
    }

    public function testLegacyNamesAndBibColumnsSurviveReformatting(): void
    {
        $html = "<pre>Place Name # Time\n1. Ana Runner, CA   003  1:12:00\n"
            . "2. West, Alex   004  1:14:12\nPlace First Name Last Name Bib Time\n3. Jo    Li   005  1:15:00</pre>";
        $parsed = $this->parser->parse($html);
        self::assertSame([], $parsed->errors);
        self::assertSame(['003', '004', '005'], array_column($parsed->results, 'bib'));
        self::assertSame(['Ana Runner', 'West, Alex', 'Jo Li'], array_column($parsed->results, 'athlete_name'));
        self::assertSame('1. Ana Runner, CA   003  1:12:00', $parsed->results[0]['source_line']);
    }

    public function testTeamNameColumnDoesNotHideIndividualFinishers(): void
    {
        $html = "<pre>Place Name Bib Time\n1. Ann West  005  15:12\n"
            . "Place Name Team Name Bib Time\n2. Ana Runner   Club One   003  16:30</pre>";
        $parsed = $this->parser->parse($html);
        self::assertSame([], $parsed->errors);
        self::assertSame(['Ann West', 'Ana Runner'], array_column($parsed->results, 'athlete_name'));
        self::assertSame('Club One', $parsed->results[1]['club']);
        $tabbed = $this->parser->parse(str_replace('Runner   Club', "Runner\tClub", $html));
        self::assertSame([], $tabbed->errors);
        self::assertSame('Ana Runner', $tabbed->results[1]['athlete_name']);
        self::assertSame('Club One', $tabbed->results[1]['club']);
    }

    public function testDistanceChangesAcrossSectionsRequireReview(): void
    {
        $first = "<pre>Winter 5K\nPlace Name Bib Time\n1. Ann West  005  15:12</pre>";
        foreach (['Winter 8K', '8K', '8 km Results', '8 Mile', '5000 m and 8 km'] as $caption) {
            $parsed = $this->parser->parse($first . "<pre>$caption\nPlace Name Bib Time\n1. Bob West  006  25:00</pre>");
            self::assertTrue($parsed->has_errors(), $caption);
            self::assertSame([], $parsed->results);
        }
        $same = $this->parser->parse($first . "<pre>Winter 5K\nPlace Name Bib Time\n2. Lee West  006  15:30</pre>");
        self::assertSame([], $same->errors);
        self::assertCount(2, $same->results);
    }

    public function testTabStopsDetermineWhichClockIsMissing(): void
    {
        $header = "<pre>Place\tName\tBib\tTime\tPace\n";
        $parsed = $this->parser->parse($header . "1\tJo Li\t003\t\t5:10</pre>");
        self::assertTrue($parsed->has_errors());
        self::assertSame([], $parsed->results);
        $parsed = $this->parser->parse($header . "1\tJo Li Runner With Long Name\t003\t15:10\t</pre>");
        self::assertSame([], $parsed->errors);
        self::assertSame(910, $parsed->results[0]['time_seconds']);
        self::assertNull($parsed->results[0]['pace']);
    }

    public function testRankedPrintoutsCannotShiftAMissingFinishIntoPace(): void
    {
        $first = "<pre>Place   Name                        Bib   Time   Place   Div    Place     Pace\n"
            . "1. Alex West  001  15:01  1  W40-44  1  4:50\n";
        foreach (['2. Ana Runner   003           1   F40-44    1      5:03',
            '2. Ana Runner   003  15:42    1   F40-44    1      BAD',
            '2. Ana Runner   003  15:42    1   F44-40    1      5:03',
            '2. Ana Runner   003  15:42    1   F40-44    1      5:03   3 Bob Runner 004',
        ] as $bad) {
            $parsed = $this->parser->parse($first . $bad . '</pre>');
            self::assertTrue($parsed->has_errors(), $bad);
            self::assertSame([], $parsed->results);
        }
        $parsed = $this->parser->parse($first . '2. Ana Runner  D42  DNF</pre>');
        self::assertSame([], $parsed->errors);
        self::assertSame(['001', 'D42'], array_column($parsed->results, 'bib'));
        self::assertSame([901, null], array_column($parsed->results, 'time_seconds'));
    }

    public function testJoinedRowsWithIncompleteSecondFinisherAreRejected(): void
    {
        foreach ([
            ['Place Name Bib Time', '1 Ana Runner  003  15:00   2 Bob Runner  004'],
            ['Place Name Bib Time', '1. Ana Runner  003  15:00   2. Bob Runner  004'],
            ['Place Name Time Bib', '1 Ana Runner 15:00 003 2 Bob Runner 004'],
            ['Place Name Bib Time Pace', '1 Ana Runner 003 15:00 5:00 2 Bob Runner 004'],
            ['Place Name Bib Time Min/Mi', '1 Ana Runner 003 15:00 5:00 2 Bob Runner 004'],
            ['Place Name Time Pace Bib', '1 Ana Runner 15:00 5:00 003 2 Bob Runner 004'],
        ] as [$heading, $line]) {
            $parsed = $this->parser->parse("<pre>$heading\n$line</pre>");
            self::assertTrue($parsed->has_errors(), $heading);
            self::assertSame([], $parsed->results);
        }
    }

    public function testInvalidDatesDoNotRollForward(): void
    {
        $html = "<pre>February 29, 1997\nPlace Name Time\n1. Ana Runner  15:00</pre>";
        self::assertTrue($this->parser->parse($html)->has_errors());
        self::assertSame('1996-02-29', $this->parser->parse(str_replace('1997', '1996', $html))->event_date);
    }

    public function testGetPriority(): void
    {
        $this->assertEquals(30, $this->parser->get_priority());
    }

    public function testGetId(): void
    {
        $this->assertEquals('pre', $this->parser->get_id());
    }
}
