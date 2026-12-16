<?php
/**
 * PRE Tag Parser - For fixed-width column results (1996-2007)
 *
 * @package PAUSATF\Results\Parsers
 */

namespace PAUSATF\Results\Parsers;

use PAUSATF\Results\ListedSex;
use PAUSATF\Results\PlacementTime;
use PAUSATF\Results\ResultFields;

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__) . '/class-placement-time.php';
require_once dirname(__DIR__) . '/class-result-fields.php';
require_once dirname(__DIR__) . '/class-listed-sex.php';

/**
 * Parser for PRE/fixed-width formatted results
 */
class ParserPre implements ParserInterface {
    private const PRIORITY = 30;
    private const ID = 'pre';
    private const DIVISION_HEADER = 'place /total   name                age s town            time    /mile';

    private const ROAD_HEADERS = [
        'Place Place Place Out Of Club or',
        "O'All Name Bib Time Sex Div Age Div In Div Pace Special",
        '----- --------------------------------- ----- -------- ----- ------- --- ----- ------ -------- --------',
    ];

    public function get_priority(): int {
        return self::PRIORITY;
    }

    public function get_id(): string {
        return self::ID;
    }

    public function can_parse(string $html): bool {
        // Short sections can be valid uploads, including a single finisher.
        if (!preg_match('/<pre\b[^>]*>/i', $html, $tag, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        $body = substr($html, $tag[0][1] + strlen($tag[0][0]));
        return strlen($body) >= 200 || preg_match('/\bname\b|\d:\d\d/i', strip_tags($body)) === 1;
    }

    /** @param array<string,mixed> $context */
    public function parse(string $html, array $context = []): ParsedResults {
        $results = new ParsedResults();
        if (!mb_check_encoding($html, 'UTF-8')) {
            if (!preg_match('~<meta\b[^>]*\bcharset\s*=\s*["\']?(windows-1252|iso-8859-1)\b~i', $html, $charset)) {
                $results->add_error(__('Check the character encoding of the results file.', 'pausatf-results'));
                return $results;
            }
            $html = (string) mb_convert_encoding($html, 'UTF-8', $charset[1]);
        }
        $html = preg_replace('~<!--.*?-->|<(script|style)\b[^>]*>.*?</\1\s*>~is', '', $html);
        // Match the tags alone. A single block can exceed the PCRE backtrack limit.
        if (!$html || !preg_match_all('~</?pre\b[^>]*>~i', $html, $tags, PREG_OFFSET_CAPTURE) || count($tags[0]) % 2) {
            $results->add_error(__('Check the opening and closing PRE tags in the results file.', 'pausatf-results'));
            return $results;
        }

        $sections = array_chunk($tags[0], 2);
        $positions = null;
        $pace = false;
        $split = false;
        $seen = [];
        $distance = null;
        $block = 0;
        $line = 0;
        try {
            foreach ($sections as [[$start, $offset], [$end, $stop]]) {
                ++$block;
                $line = 1;
                if ($start[1] === '/' || $end[1] !== '/') {
                    throw new \InvalidArgumentException();
                }
                $offset += strlen($start);
                $content = substr($html, $offset, $stop - $offset);
                $text = strip_tags((string) preg_replace('~<br\b[^>]*>~i', "\n", $content));
                $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $text = str_replace(["\r\n", "\r"], "\n", $text);
                $lines = explode("\n", $text);
                $this->parse_event_metadata($lines, $results, $block === 1 ? $html : '');
                if (self::has_road_printout($text)) {
                    if (count($sections) !== 1) {
                        throw new \InvalidArgumentException();
                    }
                    $before = substr($html, 0, $offset - strlen($start));
                    $this->road_printout($lines, $before, $results, $line);
                    continue;
                }
                $printed = str_replace("\u{00a0}", ' ', $text);
                // The pace layout starts with a separate navigation block.
                if ($positions === null && stripos($html, '/TOTAL') !== false
                    && preg_match('/^\h*(?:WOMEN|MEN)\h+(?:OVERALL|AGE GROUP)\h+RESULTS\h*$/im', $printed)) {
                    $links = preg_split('/\h*\n\s*/', trim($printed));
                    if ($block !== 1 || count($sections) !== 5 || $links !== [
                        'WOMEN OVERALL RESULTS', 'MEN OVERALL RESULTS', 'WOMEN AGE GROUP RESULTS', 'MEN AGE GROUP RESULTS',
                    ]) {
                        throw new \InvalidArgumentException();
                    }
                    $pace = true;
                    $positions = ['F' => [], 'M' => []];
                    continue;
                }
                if ($positions === null && self::has_age_tables($printed)) {
                    if ($block !== 1 || count($sections) !== 4) {
                        throw new \InvalidArgumentException();
                    }
                    $positions = ['F' => [], 'M' => []];
                }
                if ($positions !== null) {
                    $this->age_table($lines, $results, $positions, $block - (int) $pace, $line, $pace);
                } elseif ($split || preg_match('~^\h*(?:DIV\h+PL\h+PACE\h*$|PLACE\h+/TOTAL\b)~im', $printed)) {
                    if (!$split && $results->results) {
                        throw new \InvalidArgumentException();
                    }
                    $split = true;
                    self::pace_table($lines, $results, $seen, $line, $distance);
                } else {
                    $this->parse_section($lines, $results, $seen, $line, $distance);
                }
            }
            if (!$results->results) {
                $results->add_error(__('No result rows were found.', 'pausatf-results'));
            }
            $results->divisions = array_unique(array_filter(array_column($results->results, 'division')));
        } catch (\InvalidArgumentException) {
            $results->results = [];
            $results->add_error(sprintf(
                /* translators: 1: PRE section number, 2: line within that section. */
                __('Check the result format or repeated result in section %1$d, line %2$d.', 'pausatf-results'), $block, $line
            ));
        }
        return $results;
    }

    /** @internal Also used to reject mixed HTML and printed reports. */
    public static function has_road_printout(string $text): bool {
        // A missing header line must not send this layout through the generic parser.
        return str_contains($text, self::ROAD_HEADERS[2])
            || preg_match('/^\h*(?:Place\h+Place\h+Place\h+Out\h+Of|O[\x27’]All\h+Name\h+Bib\h+Time\h+Sex\h+Div\h+Age\h+Div\h+In\h+Div\h+Pace\h+Special)\b/imu', $text) === 1;
    }

    /** @param list<string> $lines */
    private function road_printout(array $lines, string $before, ParsedResults $results, int &$line): void {
        $heading = (string) preg_replace('/<[^>]*>/', "\n", $before);
        $heading = html_entity_decode($heading, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $heading = str_replace(["\r\n", "\r"], "\n", $heading);
        if (preg_match_all('~^\h*([A-Za-z]+ \d{1,2}, \d{4})(?: \(Revised Results [\d/]+\))?\h*$~im', $heading, $dates)) {
            foreach ($dates[1] as $date) {
                $this->parse_event_metadata([$date], $results, '');
            }
        }
        // Separate lists retain the overall places from the combined race.
        $listed = null;
        if (preg_match('~(?:^|\n)\h*((?:WO)?MEN)[\x27’]?S\s+RESULTS\s*$~iuD', $heading, $match)) {
            $listed = strtoupper($match[1]) === 'WOMEN' ? 'F' : 'M';
        }

        $header = $last_place = $last_time = 0;
        $counts = ['M' => 0, 'F' => 0];
        $totals = $ranks = $bibs = [];
        $end = false;
        foreach ($lines as $i => $source) {
            $line = $i + 1;
            $label = trim($source, ' ');
            if ($label === '') {
                continue;
            }
            if ($end) {
                throw new \InvalidArgumentException();
            }
            if ($header < count(self::ROAD_HEADERS)) {
                $label = preg_replace('/ +/', ' ', $label);
                if (!$header && preg_match("~^(?:Official Results|Overall Post|[A-Za-z]+ \d{1,2}, \d{4}|Humboldt Redwoods 1/2 Marathon Timing by: It's About Time)$~D", (string) $label)) {
                    continue;
                }
                if ($label !== self::ROAD_HEADERS[$header++]) {
                    throw new \InvalidArgumentException();
                }
                continue;
            }
            if ($label === "\x1a") {
                $end = true;
                continue;
            }
            $row = $this->road_row($source);
            $band = $row['printed_division'];
            $bib = (int) $row['bib'];
            $sex = $row['sex'];
            $totals[$band] ??= $row['division_total'];
            $ranks[$band] = ($ranks[$band] ?? 0) + 1;
            if (isset($bibs[$bib]) || $row['place'] <= $last_place || $row['time_seconds'] < $last_time
                || ($listed === null ? $row['place'] !== $last_place + 1 : $sex !== $listed)
                || $row['sex_place'] !== ++$counts[$sex] || $row['sex_place'] > $row['place']
                || $row['division_total'] !== $totals[$band] || $row['division_place'] !== $ranks[$band]
                || $ranks[$band] > $totals[$band]) {
                throw new \InvalidArgumentException();
            }
            $last_place = $row['place'];
            $last_time = $row['time_seconds'];
            $bibs[$bib] = true;
            $results->add_result($row);
        }
        if (!$last_place || $ranks !== $totals) {
            throw new \InvalidArgumentException();
        }

        // A missing heading or contiguous places cannot prove that a one-category list is complete.
        if (!min($counts)) {
            $listed = $counts['M'] ? 'M' : 'F';
            $results->metadata['road_list'] = $listed;
            $results->add_warning(__('Review both lists and their overall places before publishing this event.', 'pausatf-results'));
        }
        $event = $listed ? self::road_event($before, $listed, $results) : '';
        foreach ($results->results as $index => $result) {
            // Keep provenance even when a caller passes only the rows to storage.
            $results->results[$index]['road_list'] = $listed ?? 'combined';
            $results->results[$index]['road_event'] = $event;
        }
    }

    private static function road_event(string $before, string $listed, ParsedResults $results): string {
        if (!$results->event_date || $results->event_name === '') {
            return '';
        }
        // The 2003 lists share a race heading but have category-specific browser titles.
        // Retain distance and year in the comparison even when the heading is generic.
        $title = $results->event_name;
        if (!preg_match('~<h1\b~i', $before)) {
            return $results->fallback_event_uid([]);
        }
        if (preg_match_all('~<h1\b~i', $before) !== 1 || !preg_match('~<h1\b[^>]*>([^<]+)</h1\s*>~i', $before, $match)) {
            return '';
        }
        $heading = trim(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($heading === '') {
            return '';
        }
        $category = $listed === 'M' ? 'men' : 'women';
        $label = '~\b' . $category . '[\x27’]?s\h+results\b~iu';
        $title = (string) preg_replace($label, 'results', $title, 1, $changed);
        if ($changed) {
            $results->event_name = $heading;
        }
        return hash('sha256', serialize([strtolower($title), strtolower($heading), $results->event_date]));
    }

    /** @return array<string,mixed> */
    private function road_row(string $source): array {
        // A page break immediately precedes a place. One print run pads a bib
        // by an extra space. Keep the name field fixed in either case.
        $text = str_starts_with($source, "\f") ? substr($source, 1) : $source;
        if (strlen($text) > 256 || preg_match('/[\x00-\x1f]/', $text) || !preg_match(
            '/^(.{8}) (.{33}) (.{5,6}) (.{8}) (.{5}) (.{7}) (.{3}) (.{5}) (.{6}) (.{8})(?: (.{0,9}))? *$/uD',
            $text, $cells
        )) {
            throw new \InvalidArgumentException();
        }
        [, $place, $label, $bib, $time, $rank, $band, $age, $position, $total, $pace] = array_map('trim', $cells);
        [$name, $town] = array_pad(explode(' / ', $cells[2], 2), 2, null);
        if (!preg_match('/^([FM]) *(\d{1,2})- *(\d{1,2})$/D', $band, $group)
            || !preg_match('/\p{L}/u', $name) || str_starts_with($label, '/') || str_contains($label, ':')
            || !ctype_digit($place) || !ctype_digit($bib) || !ctype_digit($rank) || !ctype_digit($age)
            || !ctype_digit($position) || !ctype_digit($total) || (int) $total > 65535
            || (int) $age < (int) $group[2] || (int) $age > (int) $group[3]
            || !preg_match('/^[\d:]+$/D', $time) || !preg_match('/^[\d:]+$/D', $pace)
            || !PlacementTime::duration($pace)) {
            throw new \InvalidArgumentException();
        }
        $note = trim($cells[11] ?? '');
        $row = self::finish($time) + [
            'place' => (int) $place, 'bib' => $bib, 'athlete_name' => trim($name), 'hometown' => $town === null ? null : trim($town),
            'sex' => $group[1], 'sex_place' => (int) $rank, 'athlete_age' => (int) $age,
            'division' => $this->age_to_division((int) $group[2]),
            'printed_division' => $group[1] . (int) $group[2] . '-' . (int) $group[3],
            'division_place' => (int) $position, 'division_total' => (int) $total,
            'pace' => $pace, 'club' => null, 'club_or_special' => $note !== '' ? $note : null,
            'source_line' => $source,
        ];
        if (!ResultFields::valid_result($row)) {
            throw new \InvalidArgumentException();
        }
        return $row;
    }

    private static function has_age_tables(string $text): bool {
        // Losing both navigation links must not route overall rows through
        // the generic parser, which cannot preserve the printed club column.
        return stripos($text, 'HOMETOWN') !== false
            && preg_match('/^\h*PLACE\h+NAME\h+AGE\h+CLUB\h+HOMETOWN\h+ST\h+TIME\b/im', $text) === 1;
    }

    /**
     * Some reports link to two age tables above the overall results. Each
     * summary repeats the same name, age, location and time without the club.
     * Join by the printed overall place within the corresponding race.
     *
     * @param list<string> $lines
     * @param array<string,array<int,int>> $positions
     */
    private function age_table(array $lines, ParsedResults $results, array &$positions, int $block, int &$line, bool $pace): void {
        $women = $block === 1 || $block === 3;
        $sex = $women ? 'F' : 'M';
        $race = $women ? 'WOMEN' : 'MEN';
        $summary = $block > 2;
        $headings = $summary ? [$race . ' AGE-GROUP RESULTS'] : [
            $race,
            'PLACE NAME                AGE CLUB                           HOMETOWN           ST TIME',
            '===== =================== === ============================== ================== == =====',
        ];
        if ($pace) {
            $headings = $summary ? [$race . ' AGE GROUP RESULTS'] : [
                ucfirst(strtolower($race)) . "s' Results",
                'DIV PL                                                     PACE',
                strtoupper(self::DIVISION_HEADER),
                '===== ======== =================== === = =============== ======= =====',
            ];
        } elseif ($block === 1) {
            array_unshift($headings, 'WOMEN AGE-GROUP RESULTS', 'MEN AGE-GROUP RESULTS');
        }
        $groups = [
            '39 AND UNDER' => [0, 39], '40 - 49' => [40, 49], '50 - 59' => [50, 59],
            '60 - 69' => [60, 69], '70 AND OVER' => [70, 120],
        ];
        $minimum = null;
        $maximum = -1;
        $rank = $previous = 0;
        $total = null;
        foreach ($lines as $i => $source) {
            $line = $i + 1;
            $text = rtrim(str_replace("\u{00a0}", ' ', $source));
            $label = ltrim($text);
            if ($label === '') {
                continue;
            }
            if ($headings) {
                if ($label !== array_shift($headings)) {
                    throw new \InvalidArgumentException();
                }
                continue;
            }
            if (!$summary) {
                $row = $pace ? self::division_row($text) : self::overall_row($text, $sex);
                ++$previous;
                if ($row['place'] !== $previous || !ResultFields::valid_result($row)
                    || ListedSex::category($row['sex']) !== $sex) {
                    throw new \InvalidArgumentException();
                }
                $row['source_line'] = $source;
                // Finishers without a printed age have no corresponding summary.
                if (isset($row['athlete_age'])) {
                    $positions[$sex][$row['place']] = count($results->results);
                }
                $results->add_result($row);
                continue;
            }
            if (preg_match('/^(FEMALE|MALE) AGE GROUP:\s+(.+?)\s+\*+$/D', $label, $group)) {
                if (($total !== null && $rank !== $total) || $group[1][0] !== $sex
                    || !isset($groups[$group[2]]) || $groups[$group[2]][0] <= $maximum) {
                    throw new \InvalidArgumentException();
                }
                [$minimum, $maximum] = $groups[$group[2]];
                $rank = $previous = 0;
                $total = null;
                continue;
            }
            if ($minimum === null || !preg_match('/^ *(\d+) +(\d+) (.+)$/uD', $text, $match)) {
                throw new \InvalidArgumentException();
            }
            $place = (int) $match[2];
            ++$rank;
            if ((int) $match[1] !== $rank || $place <= $previous || !isset($positions[$sex][$place])) {
                throw new \InvalidArgumentException();
            }
            $previous = $place;
            $index = $positions[$sex][$place];
            $row = $results->results[$index];
            $overall = rtrim(str_replace("\u{00a0}", ' ', $row['source_line']));
            if ($pace) {
                $total ??= $row['division_total'];
                if ($row['division_place'] !== $rank || $row['division_total'] !== $total
                    || !preg_match('/^(.{19}) (.{3}) (.{18}) [A-Za-z ]{2} (.{7})$/uD', $match[3], $summary_cells)
                    || $summary_cells[1] !== mb_substr($overall, 15, 19, 'UTF-8')
                    || $summary_cells[2] !== mb_substr($overall, 35, 3, 'UTF-8')
                    || rtrim($summary_cells[3]) !== rtrim(mb_substr($overall, 41, 15, 'UTF-8'))
                    || trim($summary_cells[4]) !== $row['time_display']) {
                    throw new \InvalidArgumentException();
                }
            } elseif ($match[3] !== mb_substr($overall, 6, 24, 'UTF-8') . mb_substr($overall, 61, null, 'UTF-8')) {
                // The summary omits the club but includes the full town and state.
                throw new \InvalidArgumentException();
            }
            if ($row['athlete_age'] < $minimum || $row['athlete_age'] > $maximum) {
                throw new \InvalidArgumentException();
            }
            unset($positions[$sex][$place]);
            $results->results[$index]['division'] = $this->age_to_division($minimum);
            $results->results[$index]['division_place'] = $rank;
            $results->results[$index]['division_source_line'] = $source;
        }
        // Overall tables populate the index. Each summary must consume it.
        if ($headings || ($summary && $positions[$sex]) || (!$summary && !$previous)
            || ($total !== null && $rank !== $total)) {
            throw new \InvalidArgumentException();
        }
    }

    /** @return array<string,mixed> */
    private static function overall_row(string $text, string $sex): array {
        if (!preg_match('/^(.{5}) (.{19}) (.{3}) (.{30}) (.{18}) ([A-Za-z ]{2}) (.{7})$/uD', $text, $cells)
            || str_contains($text, "\t")) {
            throw new \InvalidArgumentException();
        }
        [, $place, $name, $age, $club, $town, , $time] = array_map('trim', $cells);
        $finish = self::finish($time);
        if (!ctype_digit($place) || !ctype_digit($age) || !preg_match('/\p{L}/u', $name)
            || preg_match('/[\d:]/', $name) || str_contains($club . $town, ':') || $finish['time_seconds'] === null) {
            throw new \InvalidArgumentException();
        }
        return [
            'place' => (int) $place, 'athlete_name' => $name, 'athlete_age' => (int) $age, 'sex' => $sex,
            'club' => $club === '' ? null : $club,
        ] + $finish;
    }

    /** @param list<string> $lines */
    private function parse_event_metadata(array $lines, ParsedResults $results, string $full_html): void {
        if (preg_match('/<title[^>]*>([^<]+)/i', $full_html, $matches)) {
            $title = trim(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (strlen($title) > 3 && strtolower($title) !== 'untitled') {
                $results->event_name = $title;
            }
        }
        foreach (array_slice($lines, 0, 20) as $line) {
            $text = trim($line);
            if (preg_match('/^\d+\.?\s+.*\d:\d\d/', $text) || self::is_header($text)) {
                break;
            }
            if (preg_match('/\b((?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*)\s+(\d{1,2}),?\s+(\d{4})\b/i', $text, $date)) {
                $day = date_parse($date[0]);
                if ($day['warning_count'] || $day['error_count']) {
                    throw new \InvalidArgumentException();
                }
                $value = sprintf('%04d-%02d-%02d', $day['year'], $day['month'], $day['day']);
                if ($results->event_date !== null && $results->event_date !== $value) {
                    throw new \InvalidArgumentException();
                }
                $results->event_date = $value;
            }
            $timing = stripos($text, 'Timing by:');
            if ($timing !== false) {
                $text = $results->event_name === '' ? trim(substr($text, 0, $timing)) : '';
            }
            if (strlen($text) < 60 && strlen($text) > 5
                && preg_match('/(championship|5k|10k|marathon|half|mile|cross\s*country|xc|\d+\s*mile)/i', $text)) {
                if ($full_html === '' && $results->results && $results->event_name !== $text) {
                    throw new \InvalidArgumentException();
                }
                if (strlen($text) > strlen($results->event_name)) {
                    $results->event_name = $text;
                }
            }
            if (preg_match('/([A-Z][a-z]+(?:\s+[A-Z][a-z]+)*),?\s+(?:CA|California)\b/i', $text, $location)) {
                $results->event_location = $location[1] . ', CA';
            }
        }
    }

    private static function is_header(string $text): bool {
        return !preg_match('/^\d/', $text) && preg_match('/\b(name|runner|athlete|fname)\b/i', $text)
            && preg_match('/\b(place|pl|pos|rank|overall|time|finish|bib)\b/i', $text);
    }

    /**
     * @param list<string> $lines
     * @param array<string,true> $seen
     */
    private function parse_section(array $lines, ParsedResults $results, array &$seen, int &$line, ?string &$distance): void {
        $sex = null;
        $header = self::columns('');
        $pending = false;
        $started = $standings = false;
        $titles = [];
        foreach ($lines as $i => $source) {
            $line = $i + 1;
            $text = str_replace("\u{00a0}", ' ', $source);
            $trimmed = trim($text);
            if ($trimmed === '' || preg_match('/^[-=+*_\s]+$/D', $trimmed)) {
                continue;
            }
            if ($results->results && preg_match('/\bteam\s+(?:results|standings|scores)\s*:?$/iD', $trimmed)) {
                // Printed team rankings are not individual finishers.
                $standings = true;
                continue;
            }
            $numbered = ctype_digit($trimmed[0]);
            if (!$numbered || (!$started && !$pending && !str_contains($trimmed, ':'))) {
                self::check_distance($trimmed, $distance);
            }
            if (!$numbered) {
                if (preg_match('/^pl\s+(women|men)\s+time\s+age\s+pl\/age\s+race\s*#\s+pace$/iD', $trimmed, $group)) {
                    if ($pending) {
                        throw new \InvalidArgumentException();
                    }
                    $sex = strtolower($group[1]) === 'women' ? 'F' : 'M';
                    $header = self::columns(strtolower($text));
                    $pending = true;
                    $standings = false;
                    continue;
                }
                if (preg_match('/\bteam\s+(?:name|1st)\b/i', $trimmed)
                    && !preg_match('/\b(?:name|runner|athlete|fname|bib)\b/i', preg_replace('/\bteam\s+name\b/i', '', $trimmed))) {
                    if (!$started && !$results->results) {
                        throw new \InvalidArgumentException();
                    }
                    $standings = true;
                    continue;
                }
                if (self::is_header($trimmed)) {
                    if ($pending || preg_match_all('/\b(?:finish\s+time|time|finish)\b/i', $trimmed) > 1) {
                        throw new \InvalidArgumentException();
                    }
                    $header = self::columns(strtolower($text));
                    $pending = true;
                    $standings = false;
                    continue;
                }
                if (preg_match('/(?:\s|^)(?:\d+:\d\d|DNF|DNS|DQ|DSQ|DNP|NT)\b/i', $trimmed)
                    && !$standings) {
                    throw new \InvalidArgumentException();
                }
                if ($started && !isset($titles[$trimmed])
                    && preg_match('/\b(?:championships?|marathon|\d+\s*(?:k|km|miles?))\b/i', $trimmed)) {
                    throw new \InvalidArgumentException();
                }
                if (preg_match('/^(?:division:\s*)?(?:(?:open|masters|senior|senior\s*\/\s*super\s+senior)\s+)?(women|female|ladies|men|male)\b/i', $trimmed, $label)) {
                    $sex = in_array(strtolower($label[1]), ['men', 'male'], true) ? 'M' : 'F';
                    $standings = false;
                } elseif (!$started) {
                    $titles[$trimmed] = true;
                }
                continue;
            }
            if ($standings) {
                continue;
            }
            // A title such as "1996 Championship" before the table is not a finisher.
            if (!$pending && !$started && !str_contains($trimmed, ':')
                && preg_match('/^(?:19|20)\d\d\s+|^\d+(?:\.\d+)?\s*(?:km?|m|mi|miles?)\b/i', $trimmed)) {
                continue;
            }
            $row = $this->parse_row($text, $header, $sex);
            if (!ResultFields::valid_result($row) || $row['place'] < 1 || !preg_match('/\p{L}/u', $row['athlete_name'])) {
                throw new \InvalidArgumentException();
            }
            if (isset($row['bib'])) {
                $key = ResultFields::pre_identity($row);
                if (isset($seen[$key])) {
                    throw new \InvalidArgumentException();
                }
                $seen[$key] = true;
            }
            // Keep the decoded source, including location text and spacing, separate
            // from the fields used to search, display and score the performance.
            $row['source_line'] = $source;
            $results->add_result($row);
            $started = true;
            $pending = false;
        }
        if ($pending) {
            throw new \InvalidArgumentException();
        }
    }

    /** Track race captions across PRE blocks, independently of the page title. */
    private static function check_distance(string $title, ?string &$distance): void {
        preg_match_all('/\b(?:(\d+(?:\.\d+)?)\s*(km?|m|mi|miles?|meters?|metres?)|(half[ -]?)?marathon)\b/i', $title, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            if (($match[1] ?? '') === '') {
                $value = isset($match[3]) ? 'half' : 'marathon';
            } else {
                $unit = strtolower($match[2]);
                $scale = $unit[0] === 'k' ? 1000 : (str_starts_with($unit, 'mi') ? 1609.344 : 1);
                $value = (string) ((float) $match[1] * $scale);
            }
            if ($distance !== null && $value !== $distance) {
                throw new \InvalidArgumentException();
            }
            $distance = $value;
        }
    }

    /** @return array<string,string|int|bool> */
    private static function columns(string $header): array {
        $position = static function (string $pattern) use ($header): int|false {
            return preg_match($pattern, $header, $match, PREG_OFFSET_CAPTURE) ? $match[0][1] : false;
        };
        $clock = $position('/\b(?:time|finish)\b/');
        $age = $position('/\b(?:age|ag)\b/');
        return [
            'raw' => $header,
            'age_group' => (bool) preg_match('/\bpl\/age\s+race\s*#\s+pace\b/', $header),
            'tabbed' => str_contains($header, "\t") && preg_match('/^overall\s+div\.\s+bib\s*#\s+name/', trim($header)),
            'name' => $position('/\b(?:name|runner|athlete|fname)\b/'),
            'bib' => $position('/\b(?:bib|number|no)\b|(?<!\S)#(?!\S)/'),
            'split_name' => (bool) preg_match('/\b(?:fname\s+lname|first\s+name\s+last\s+name)\b/', $header),
            'time_cell' => $clock !== false && str_contains($header, "\t")
                ? substr_count(substr($header, 0, $clock), "\t") : false,
            'time' => $clock,
            'pace' => $position('/\b(?:pace|min\/mi)\b/'),
            'age' => ($clock !== false && $age > $clock) ? false : $age,
            'ranked_pace' => (bool) preg_match('/^place\s+name\s+bib\s+time\s+place\s+div\s+place\s+pace$/D', trim($header)),
            'ends_in_mark' => (bool) preg_match('/\b(?:time|finish|pace|min\/mi)\s*$/D', $header),
            'division_after' => (bool) preg_match('/\b(?:time|finish)\b.*\bdiv\b/', $header),
            'division_age' => (bool) preg_match('/\bdiv\s+age\s+div\b/', $header),
            'ranked' => (bool) preg_match('/\bsexp\s+divp\s+name\s+s\s+a\b/', $header),
            'fraction' => (bool) preg_match('/\bdiv\/tot\s+name\b/', $header),
        ];
    }

    /**
     * @param array<string,mixed> $columns
     * @return array<string,mixed>
     */
    private function parse_row(string $text, array $columns, ?string $sex): array {
        $header = $columns['raw'];
        if ($columns['age_group']) {
            // The heading spans tab stops. The printed Age cell is a range,
            // and the final Race # is the bib, not a place within that range.
            $cells = array_map('trim', explode("\t", $text));
            if (count($cells) !== 7 || !ctype_digit($cells[0]) || !ctype_digit($cells[4]) || !ctype_digit($cells[5])
                || !preg_match('/^(\d{2})-(\d{2})$/D', $cells[3], $range)
                || $range[1] > $range[2] || !PlacementTime::duration($cells[6])) {
                throw new \InvalidArgumentException();
            }
            return [
                'place' => (int) $cells[0], 'athlete_name' => $cells[1], 'sex' => $sex, 'pace' => $cells[6],
                'division' => $this->age_to_division((int) $range[1]), 'division_place' => (int) $cells[4], 'bib' => $cells[5],
            ] + self::finish($cells[2]);
        }
        if ($columns['tabbed']) {
            $cells = array_map('trim', explode("\t", $text));
            // Some printed rows have padding instead of the tab before age.
            if (count($cells) === 7 && preg_match('/^(.+?)\s{2,}(\d{1,3})$/D', $cells[3], $parts)) {
                array_splice($cells, 3, 1, [$parts[1], $parts[2]]);
            }
            if (count($cells) !== 8 || !ctype_digit($cells[0]) || !ctype_digit($cells[1])
                || !ctype_digit($cells[2]) || !ctype_digit($cells[4])
                || !preg_match('/^(\d{1,3})-(\d{1,3})([MWFX])$/iD', $cells[5], $division)
                || $division[1] > $division[2] || (int) $division[2] > 120) {
                throw new \InvalidArgumentException();
            }
            return [
                'place' => (int) $cells[0], 'division_place' => (int) $cells[1], 'bib' => $cells[2],
                'athlete_name' => $cells[3], 'athlete_age' => (int) $cells[4],
                'sex' => $division[3], 'division' => $this->age_to_division((int) $division[1]),
            ] + self::finish($cells[7]);
        }

        if ($columns['ranked_pace']) {
            return $this->ranked_row($text, $sex);
        }

        // A surname can resemble a nonfinish code. Only use a code as
        // the mark if the line contains no clock at all.
        $pattern = str_contains($text, ':') ? '/(?<!\S)\d[^\s:]*+:\S*/' : '/(?<!\S)(?:DNF|DNS|DQ|DSQ|DNP|NT)(?!\S)/i';
        if (!preg_match('/^\s*(\d+)\.?\s+/', $text, $rank)
            || !preg_match_all($pattern, $text, $times, PREG_OFFSET_CAPTURE)
            || count($times[0]) > 2) {
            throw new \InvalidArgumentException();
        }
        [[$mark, $offset]] = $times[0];
        $pace = $columns['pace'];
        $pace_first = $pace !== false && $columns['time'] !== false && $pace < $columns['time'];
        $finish = $pace_first ? ($times[0][1][0] ?? '') : $mark;
        // Byte offsets do not identify columns when the file uses tab stops.
        $time_cell = $columns['time_cell'];
        if ($time_cell !== false && $pace !== false && trim(explode("\t", $text)[$time_cell] ?? '') !== $finish) {
            throw new \InvalidArgumentException();
        }
        $row = ['place' => (int) $rank[1], 'sex' => $sex] + self::finish($finish);
        if (isset($times[0][1])) {
            [$value, $second] = $times[0][1];
            $between = trim(substr($text, $offset + strlen($mark), $second - $offset - strlen($mark)));
            $pace_mark = $pace_first ? $mark : $value;
            if (!$row['time_seconds'] || !PlacementTime::duration($pace_mark)
                || ($header !== '' && $pace === false)
                || preg_match('/(?:^|\s)\d+\.\s/', $between)
                || ($between !== '' && !preg_match('/^(?:\d+\s+)?(?:[MWFX]\s*\d{1,3}(?:-\s*\d{1,3})?|[a-z-]+\s*\/|\d+)\s*[\d\s]*$/iD', $between))) {
                throw new \InvalidArgumentException();
            }
            $row['pace'] = $pace_mark;
        } elseif ($time_cell === false && $pace !== false && mb_strlen(substr($text, 0, $offset)) >= $pace - 1) {
            // Do not promote a pace to the finish when a fixed column is blank.
            throw new \InvalidArgumentException();
        }

        $prefix = trim(substr($text, strlen($rank[0]), $offset - strlen($rank[0])));
        $suffix = trim(substr($text, $pace_first ? $times[0][1][1] + strlen($finish) : $offset + strlen($mark)));
        // A trailing bib is the whole cell after the last clock. Do not
        // borrow a bib from a second runner whose finish is missing.
        [$last_mark, $last_offset] = $times[0][1] ?? $times[0][0];
        $tail = trim(substr($text, $last_offset + strlen($last_mark)));
        if (($tail !== '' && $columns['ends_in_mark'])
            || (str_contains($suffix, '.') && preg_match('/(?:^|\s)\d+\.(?:\s|$)/', $suffix))
            || (strpbrk($suffix, 'dDnN') !== false && preg_match('/(?<!\S)(?:DNF|DNS|DQ|DSQ|DNP|NT)(?!\S)/i', $suffix))
            || preg_match('/(?<!\S)(?:DNF|DNS|DQ|DSQ|DNP|NT)$/iD', $prefix)) {
            throw new \InvalidArgumentException();
        }
        $division_text = $columns['division_after'] ? $suffix : $text;
        if (preg_match('/(?<!\S)([MWFX])(?=\d|\s+\d{1,3}-)\s*(\d{1,3})(?:-\s*(\d{1,3}))?(?=\s|$)/i', $division_text, $group)
            && (isset($group[3]) || $header === '' || preg_match('/\b(?:div|division|clas)\b/', $header))) {
            if ((int) $group[2] > 120 || (isset($group[3]) && ($group[2] > $group[3] || (int) $group[3] > 120))) {
                throw new \InvalidArgumentException();
            }
            $row['sex'] = $group[1];
            $row['division'] = $this->age_to_division((int) $group[2]);
            if ($division_text !== $suffix) {
                $prefix = trim(str_replace($group[0], '', $prefix));
            }
            if (preg_match('/^\d+\s+[MWFX]\s*\d+(?:-\s*\d+)?\s+(\d+)(?:\s+(.+))?$/iD', $suffix, $places)) {
                if ($columns['division_age']) {
                    $row['athlete_age'] = (int) $places[1];
                    if (preg_match('/^(\d+)\s/', $places[2] ?? '', $division)) {
                        $row['division_place'] = (int) $division[1];
                    }
                } else {
                    $row['division_place'] = (int) $places[1];
                    if (isset($places[2]) && str_contains($header, 'club')) {
                        $row['club'] = $places[2];
                    }
                }
            }
        }
        return $this->identity($prefix, $columns, $tail, $row);
    }

    /**
     * @param array<string,mixed> $columns
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function identity(string $prefix, array $columns, string $tail, array $row): array {
        $header = $columns['raw'];
        $bib = $columns['bib'];
        $name = $columns['name'];
        $clock = $columns['time'];
        if ($bib !== false && $clock !== false && $bib > $clock) {
            if (!preg_match('/(?:\b(?:bib|no|number)[.#]?|#)\s*$/D', $header)
                || !preg_match('/^[a-z0-9-]*\d[a-z0-9-]*$/iD', $tail)) {
                throw new \InvalidArgumentException();
            }
            $bib = false;
            $row['bib'] = $tail;
        }
        $age = $columns['age'];
        if ($header === '' && preg_match('/^\d{2}-\d{2}\/\d+$/D', $tail)) {
            $age = 0;
        }
        if ($bib !== false && $age !== false && $name !== false && $name < $bib && $bib < $age) {
            if (!preg_match('/^(.+?)\s+([a-z0-9-]*\d[a-z0-9-]*)\s+(\d{1,3})(?:\s+([MWFX]))?$/iD', $prefix, $match)) {
                throw new \InvalidArgumentException();
            }
            $prefix = $match[1];
            $row['bib'] = $match[2];
            $row['athlete_age'] = (int) $match[3];
            $row['sex'] = $match[4] ?? $row['sex'];
            $bib = $age = false;
        }
        if ($columns['ranked']) {
            if (!preg_match('/^\d+\s+(\d+)\s+(.+?)\s+([MWFX])\s+(\d{1,3})(?:\s|$)/i', $prefix, $fields)) {
                throw new \InvalidArgumentException();
            }
            $row['division_place'] = (int) $fields[1];
            $row['sex'] = $fields[3];
            $row['athlete_age'] = (int) $fields[4];
            $prefix = $fields[2];
        }
        if ($bib !== false && $name !== false && $bib < $name) {
            if (!preg_match('/^(?:(\d+)(?:\/\d+)?\s+)?([a-z0-9-]*\d[a-z0-9-]*)\s+(.+)$/iD', $prefix, $match)) {
                throw new \InvalidArgumentException();
            }
            if ($match[1] !== '') {
                $row['division_place'] = (int) $match[1];
            }
            $row['bib'] = $match[2];
            $prefix = $match[3];
        } elseif ($bib !== false || ($header === '' && $age === false && preg_match('/\s+\d+$/D', $prefix))) {
            if (!preg_match('/^(.+?)\s+([a-z0-9-]*\d[a-z0-9-]*)$/iD', $prefix, $match)) {
                throw new \InvalidArgumentException();
            }
            $row['bib'] = $match[2];
            $prefix = rtrim($match[1]);
        }

        if ($bib === false && $columns['fraction']) {
            if (!preg_match('/^(\d+)\/\d+\s+(.+)$/D', $prefix, $fields)) {
                throw new \InvalidArgumentException();
            }
            $row['division_place'] = (int) $fields[1];
            $prefix = $fields[2];
        }
        if ($age !== false && preg_match('/^(.+?)\s+(\d{1,3})(?:\s+([MWFX])\b)?(?:\s+.*)?$/iD', $prefix, $match)) {
            $prefix = $match[1];
            $row['athlete_age'] = (int) $match[2];
            $row['sex'] = $match[3] ?? $row['sex'];
        }
        if ($columns['split_name']) {
            $row['athlete_name'] = (string) preg_replace('/\s+/', ' ', $prefix);
        } else {
            $parts = preg_split('/ {2,}|\t/', $prefix, 2);
            $row['athlete_name'] = trim($parts[0] ?? '', " \t,");
            if (isset($parts[1]) && preg_match('/\b(?:club|team|affiliation)\b/', $header)
                && !preg_match('/\b(?:city|state)\b/', $header)) {
                $row['club'] = trim($parts[1]);
            }
        }
        $row['athlete_name'] = self::runner_name($row['athlete_name'], false);
        if (preg_match('/(?:^|\s)\d+\.?(?:\s|$)/', $row['athlete_name'])
            && !preg_match('/^\d{5}\s+\p{L}/u', $row['athlete_name'])) {
            throw new \InvalidArgumentException();
        }
        return $row;
    }

    /**
     * A printed place and division separate finish from pace. If those
     * columns shift, guessing the bib or finish from nearby numbers is unsafe.
     * @return array<string,mixed>
     */
    private function ranked_row(string $text, ?string $sex): array {
        if (!preg_match(
            '/^\s*(\d+)\.?\s+([^:\d]+?)\s+([a-z0-9-]*\d[a-z0-9-]*)\s+'
            . '(?:(\d+:\S+)\s+\d+\s+([MWFX])(\d{1,3})-\s*(\d{1,3})\s+(\d+)(?:\s+(\d+:\S+))?'
            . '|(DNF|DNS|DQ|DSQ|DNP|NT))\s*$/iD',
            $text, $fields
        )) {
            throw new \InvalidArgumentException();
        }
        $row = [
            'place' => (int) $fields[1], 'athlete_name' => self::runner_name(trim($fields[2]), true),
            'bib' => $fields[3],
        ];
        if (isset($fields[10])) {
            return $row + ['sex' => $sex] + self::finish($fields[10]);
        }
        [, , , , $mark, $category, $low, $high, $position] = $fields;
        if ($low > $high || $high > 120 || (isset($fields[9]) && !PlacementTime::duration($fields[9]))) {
            throw new \InvalidArgumentException();
        }
        return $row + [
            'sex' => $category, 'division' => $this->age_to_division((int) $low),
            'division_place' => (int) $position, 'pace' => $fields[9] ?? null,
        ] + self::finish($mark);
    }

    private static function runner_name(string $name, bool $ranked): string {
        // The 1996 printouts append a truncated hometown to the full name.
        // Keep an inverted name such as "West, Alex" intact.
        if (str_contains($name, ',')
            && preg_match('/^(.+?),\s*([A-Z]{2}|[A-Z][a-z]+)$/D', $name, $parts)
            && (ctype_upper($parts[2]) || ($ranked && str_contains($parts[1], ' ')))
            && !in_array($parts[2], ['Jr', 'Sr', 'II'], true)) {
            return trim($parts[1]);
        }
        return $name;
    }

    /**
     * Standalone DIV PL reports can repeat the heading for another race.
     * Never let a damaged continuation fall back to the generic row reader.
     *
     * @param list<string> $lines
     * @param array<string,true> $seen
     */
    private static function pace_table(array $lines, ParsedResults $results, array &$seen, int &$line, ?string &$distance): void {
        $sex = null;
        $label = $header = $started = false;
        foreach ($lines as $i => $source) {
            $line = $i + 1;
            $text = str_replace("\u{00a0}", ' ', $source);
            $caption = trim($text);
            if ($label) {
                if (strtolower(rtrim($text)) !== self::DIVISION_HEADER) {
                    throw new \InvalidArgumentException();
                }
                $label = false;
                $header = true;
                continue;
            }
            if ($caption === '' || preg_match('/^[= -]+$/D', $caption)) {
                continue;
            }
            if (preg_match('/^div\s+pl\s+pace$/iD', $caption)) {
                if ($header && !$started) {
                    throw new \InvalidArgumentException();
                }
                $label = true;
                $started = false;
                continue;
            }
            if (preg_match("/^(women|men)(?:s' results)?$/iD", $caption, $match)) {
                if ($header && !$started) {
                    throw new \InvalidArgumentException();
                }
                $sex = strtolower($match[1]) === 'women' ? 'F' : 'M';
                $header = false;
                continue;
            }
            if (!$header) {
                // Allow a race title and date only above the first printed section.
                if ($results->results || ctype_digit($caption[0]) || self::is_header($caption)
                    || preg_match('/\bage[ -]group\b|\d:\d\d/i', $caption)) {
                    throw new \InvalidArgumentException();
                }
                self::check_distance($caption, $distance);
                continue;
            }
            $row = self::division_row($text);
            $key = ResultFields::printout_key($source, $row['sex']);
            if (isset($seen[$key]) || !ResultFields::valid_result($row)) {
                throw new \InvalidArgumentException();
            }
            $seen[$key] = true;
            if ($sex !== null && ListedSex::category($row['sex']) !== $sex) {
                $results->add_warning(__('Check the printed sex against the race heading before importing.', 'pausatf-results'));
            }
            $row['source_line'] = $source;
            $results->add_result($row);
            $started = true;
        }
        if (!$header || !$started || $label) {
            throw new \InvalidArgumentException();
        }
    }

    /**
     * The DIV PL and PACE labels sit above /TOTAL and /MILE. Read the
     * printed slots so a blank division and age cannot shift the name.
     *
     * @return array<string,mixed>
     */
    private static function division_row(string $text): array {
        if (!preg_match('/^(.{5}) (.{8}) (.{19}) (.{3}) ([MWFX]) (.{15}) (.{7}) (.{5}) *$/iuD', $text, $cells)
            || str_contains($text, "\t")) {
            throw new \InvalidArgumentException();
        }
        [, $place, $fraction, $name, $age, $sex, $town, $time, $pace] = array_map('trim', $cells);
        $finish = self::finish($time);
        if (!ctype_digit($place) || (int) $place < 1 || !preg_match('/\p{L}/u', $name)
            || preg_match('/[\d:]/', $name) || str_contains($town, ':')
            || !PlacementTime::duration($pace) || $finish['time_seconds'] === null) {
            throw new \InvalidArgumentException();
        }
        $row = ['place' => (int) $place, 'athlete_name' => $name, 'sex' => $sex, 'pace' => $pace];
        $row['division_total'] = null;
        if ($fraction !== '' || $age !== '') {
            if (!ctype_digit($age) || !preg_match('~^(\d+)/(\d+)$~D', $fraction, $division)
                || (int) $division[1] < 1 || (int) $division[1] > min((int) $place, (int) $division[2])) {
                throw new \InvalidArgumentException();
            }
            $row['division_total'] = (int) $division[2];
            $row['division_place'] = (int) $division[1];
            $row['athlete_age'] = (int) $age;
        }
        return $row + $finish;
    }

    /** @return array{time_display:string,time_seconds:?int} */
    private static function finish(string $mark): array {
        $seconds = PlacementTime::duration($mark);
        if ($mark === '' || $seconds === 0.0) {
            throw new \InvalidArgumentException();
        }
        return ['time_display' => $mark, 'time_seconds' => PlacementTime::official_seconds($seconds)];
    }

    private function age_to_division(int $age): string {
        if ($age < 40) {
            return 'Open';
        } elseif ($age < 50) {
            return 'Masters 40+';
        } elseif ($age < 60) {
            return 'Seniors 50+';
        } elseif ($age < 70) {
            return 'Super-Seniors 60+';
        } elseif ($age < 80) {
            return 'Veterans 70+';
        } else {
            return 'Veterans 80+';
        }
    }
}
