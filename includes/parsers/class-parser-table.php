<?php
/**
 * HTML Table Parser - For clean HTML table results (2008+)
 *
 * @package PAUSATF\Results\Parsers
 */

namespace PAUSATF\Results\Parsers;

use DOMDocument;
use DOMXPath;
use PAUSATF\Results\ListedSex;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-parser-pre.php';
require_once dirname(__DIR__) . '/class-listed-sex.php';

/**
 * Parser for HTML table formatted results
 */
class ParserTable implements ParserInterface {
    private const PRIORITY = 20;
    private const ID = 'table';

    // Require a month and a day/year separator so "CA 94612" remains part of the venue.
    private const MONTH_DAY = '(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?'
        . '|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)'
        . '\.? \d{1,2}';
    private const YEAR = '(?:,\s*|\s+)\d{4}';
    private const ORDINAL = '(?:st|nd|rd|th)';

    public function get_priority(): int {
        return self::PRIORITY;
    }

    public function get_id(): string {
        return self::ID;
    }

    public function can_parse(string $html): bool {
        // Must have tables and NOT be Word HTML
        $has_tables = preg_match('/<table[^>]*>.*?<tr.*?>.*?<td/is', $html) === 1;
        $is_word = stripos($html, 'urn:schemas-microsoft-com:office') !== false;

        return $has_tables && !$is_word;
    }

    public function parse(string $html, array $context = []): ParsedResults {
        $results = new ParsedResults();

        // The table parser cannot also account for a fixed-width division report.
        if (stripos($html, '<pre') !== false) {
            $blocks = preg_split('~</?pre\b[^>]*>~i', $html) ?: [];
            for ($i = 1; $i < count($blocks); $i += 2) {
                $text = strip_tags((string) preg_replace('~<br\b[^>]*>~i', "\n", $blocks[$i]));
                $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
                if (ParserPre::has_road_printout(str_replace("\r", "\n", $text))
                    || preg_match('~\b(?:DIV\h+PL\h+PACE|PLACE\h+/TOTAL|PLACE\h+NAME\h+AGE\h+CLUB\h+HOMETOWN\h+ST\h+TIME)\b~iu', $text) !== 0) {
                    $results->add_error(__('Separate the printed report from the HTML tables before importing.', 'pausatf-results'));
                    return $results;
                }
            }
        }

        // Extract event metadata
        $this->parse_event_metadata($html, $results, !empty($context['background']));

        // Parse division sections and results
        try {
            $this->parse_divisions_and_results($html, $results, $context);
        } catch (\UnexpectedValueException) {
            // Never expose a partial list if a later part of the source could not be read.
            $results = new ParsedResults();
            $results->add_error(__('Could not read the complete results table. Check the original file and export it as HTML again.', 'pausatf-results'));
        }

        return $results;
    }

    /**
     * Extract the event name and date from HTML
     */
    private function parse_event_metadata(string $html, ParsedResults $results, bool $background): void {
        // Try to find event name in headers/titles
        if (preg_match('/<(?:h[12]|title|font[^>]*size=["\']?[4-7])[^>]*>([^<]+)/i', $html, $matches)) {
            $results->event_name = trim(strip_tags($matches[1]));
        }

        // Look for date patterns
        $date_patterns = [
            '~\b(' . self::MONTH_DAY . self::YEAR . ')\b~i',
            '/(\d{1,2}\/\d{1,2}\/\d{2,4})/',
            '/(\d{4}-\d{2}-\d{2})/',
            '~\b(' . self::MONTH_DAY . self::ORDINAL . self::YEAR . ')\b~i',
        ];

        foreach ($date_patterns as $pattern) {
            if (preg_match($pattern, $html, $matches)) {
                if ($background) {
                    // strtotime normalizes impossible dates such as February 30.
                    $day = date_parse($matches[1]);
                    if ($day['warning_count'] || $day['error_count'] || !$day['year'] || !$day['month'] || !$day['day']) {
                        $results->add_error(__('Check the competition date before importing this report.', 'pausatf-results'));
                        return;
                    }
                    $results->event_date = sprintf('%04d-%02d-%02d', $day['year'], $day['month'], $day['day']);
                    break;
                }
                $timestamp = strtotime($matches[1]);
                if ($timestamp) {
                    $results->event_date = date('Y-m-d', $timestamp);
                    break;
                }
            }
        }
    }

    /**
     * Read only the report preamble. Keep inline formatting within a line,
     * but never join a venue to a timing link or the next field.
     *
     * @return \Generator<string, string>
     */
    private function report_lines(DOMXPath $xpath, ?\DOMNode $boundary): \Generator {
        $axis = $boundary ? 'preceding::node()' : '//node()';
        $nodes = self::nodes($xpath, $axis . '[self::text() or self::br or self::a]', $boundary);

        $block = null;
        $text = '';
        foreach ($nodes as $node) {
            $parent = self::visible_block($node);
            if (!$parent) {
                continue;
            }
            if ($parent !== $block || $node->nodeType !== XML_TEXT_NODE) {
                if ($text !== '' && $block) {
                    yield $block->nodeName => $text;
                }
                $text = '';
                $block = $parent;
            }
            if ($node->nodeType === XML_TEXT_NODE) {
                $text .= $node->textContent;
            }
        }
        if ($text !== '' && $block) {
            yield $block->nodeName => $text;
        }
    }

    private static function visible_block(\DOMNode $node): ?\DOMNode {
        $block = null;
        for ($parent = $node->parentNode; $parent instanceof \DOMElement; $parent = $parent->parentNode) {
            if (in_array($parent->nodeName, ['a', 'nav', 'footer', 'script', 'style', 'template', 'noscript'], true)
                || $parent->hasAttribute('hidden') || $parent->getAttribute('aria-hidden') === 'true'
                || $parent->getAttribute('role') === 'navigation'
                || preg_match('/(?:display\s*:\s*none|visibility\s*:\s*hidden)\b/i', $parent->getAttribute('style'))) {
                return null;
            }
            if (!$block && !in_array($parent->nodeName, ['b', 'strong', 'i', 'em', 'u', 'span', 'font', 'small'], true)) {
                $block = $parent;
            }
        }
        return $block ?? $node->parentNode;
    }

    /** Prefer a printed venue over a city inferred from the event heading. */
    private function event_location(DOMXPath $xpath, ?\DOMNode $boundary): ?string {
        $title = '';
        $heading = '';
        foreach ($this->report_lines($xpath, $boundary) as $tag => $text) {
            $line = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
            if ($tag === 'title') {
                $title = $line;
                continue;
            }
            if (preg_match('/^\h*(?:location|venue):\h*(\S[^\r\n]*)/imu', $text, $match)) {
                return self::venue_field($match[1]);
            }
            if ($heading === '' && ($tag === 'h1' || $tag === 'h2')) {
                $heading = $line;
            }
        }

        // PA overall reports repeat the exact event name, which may itself contain commas.
        if (preg_match('/^\d{4} (.+?) - Overall Results$/i', $title, $match)
            && str_starts_with($heading, $match[1] . ',')) {
            return self::venue_field(substr($heading, strlen($match[1]) + 1));
        }
        if (preg_match('/\b(?:at|in) (\p{Lu}[\p{L}\p{M} ,.\x27’-]*)$/u', $heading, $match)) {
            return trim($match[1]);
        }
        return null;
    }

    private static function venue_field(string $value): ?string {
        // Some reports put the date on the venue line. Keep state abbreviations after a comma.
        $named = self::MONTH_DAY . self::ORDINAL . '?' . self::YEAR;
        $date = '(?:' . $named . '|\d{1,2}/\d{1,2}/\d{2,4}|\d{4}-\d{2}-\d{2})';
        $fields = preg_split('~\||,?\h+(?=date:|' . $date . '\b)~iu', $value, 2);
        $venue = trim(preg_replace('/\h+/u', ' ', $fields[0] ?? '') ?? '');
        return $venue !== '' ? $venue : null;
    }

    /**
     * Parse division headers and result tables
     */
    /** @param array<string,mixed> $context */
    private function parse_divisions_and_results(string $html, ParsedResults $results, array $context): void {
        $dom = new DOMDocument();
        // Suppress only this parse's diagnostics without changing the caller's libxml state.
        $flags = LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET;
        // libxml can return success after truncating a deep document or an unfinished comment.
        try {
            $end = bin2hex(random_bytes(12));
        } catch (\Random\RandomException $error) {
            throw new \UnexpectedValueException('Could not create the results read marker.', previous: $error);
        }
        if (str_contains($html, "\0") || !$dom->loadHTML('<?xml encoding="UTF-8">' . $html . "<!--{$end}-->", $flags)) {
            throw new \UnexpectedValueException();
        }
        $xpath = new DOMXPath($dom);
        if ($xpath->evaluate('string((//comment())[last()])') !== $end) {
            throw new \UnexpectedValueException();
        }

        $first_result_header = null;

        // Find all tables
        $tables = self::nodes($xpath, '//table');

        $current_division = 'Open';
        $current_sex = null;
        $event = null;

        foreach ($tables as $table) {
            $section_sex = null;
            // Check for division header before this table
            $previous = $table->previousSibling;
            while ($previous) {
                if ($previous->nodeType === XML_ELEMENT_NODE) {
                    $text = strtolower(trim($previous->textContent));

                    // Check for division markers
                    if (preg_match('/(open|masters|seniors?|super-seniors?|veterans?|40\+|50\+|60\+|70\+|80\+)/i', $text, $div_match)) {
                        $current_division = $this->normalize_division($div_match[1]);
                    }

                    // Check for sex markers
                    if (preg_match('/\b(men|women|male|female)\b/i', $text, $sex_match)) {
                        $current_sex = strtolower($sex_match[1]) === 'women' || strtolower($sex_match[1]) === 'female' ? 'F' : 'M';
                        // Overall reports often link to both men's and women's lists above the table.
                        if (!$xpath->evaluate('boolean(self::a | .//a | self::table | .//table | .//nav)', $previous)
                            && !preg_match('/\b(men|male)\b.*\b(women|female)\b|\b(women|female)\b.*\b(men|male)\b/is', $text)) {
                            $section_sex = $current_sex;
                        }
                    }

                    break;
                }
                $previous = $previous->previousSibling;
            }

            // Parse table rows
            $rows = self::nodes($xpath, './/tr', $table);
            $headers = [];
            $labels = [];
            $is_first_row = true;

            $place_column = null;
            $event_column = null;
            $group_column = null;
            foreach ($rows as $row_number => $row) {
                $cells = self::nodes($xpath, './/td|.//th', $row);
                $cell_values = [];
                $group = null;
                $check_labels = !$labels || $row_number < 2;

                foreach ($cells as $column => $cell) {
                    $field = $headers[$column] ?? null;
                    $text = $cell->textContent;
                    if ($column === $group_column) {
                        $group = $text;
                    }
                    $check_labels = $check_labels || self::label($text) === 'event';
                    $cell_values[] = $field === 'city_raw' || $field === 'state_raw'
                        ? $text
                        : trim(preg_replace('/\s+/', ' ', $text));
                }

                // A title can resemble a header. Check later Event headings even when
                // an earlier row has already selected a different set of columns.
                $is_header = $is_first_row && $this->is_header_row($cell_values);
                if ($check_labels) {
                    $lower = array_map(self::label(...), $cell_values);
                    $problem = $this->unsupported_table($lower);
                    if ($problem !== null) {
                        $results->add_error($problem);
                        break 2;
                    }
                    $column = array_search('event', $lower, true);
                    if (is_int($column) && array_intersect(['athlete_name', 'name_age'], $this->normalize_headers($lower))) {
                        if (!$is_header && !$this->repeats_heading($cell_values, $labels)) {
                            $results->add_error(__('Start each results table with its column headings. Check the Event column before importing.', 'pausatf-results'));
                            break 2;
                        }
                        $event_column = $column;
                    }
                }

                if ($is_header) {
                    $headers = $this->normalize_headers($cell_values);
                    if (array_intersect(['athlete_name', 'name_age'], $headers)) {
                        if (!empty($context['background']) && preg_grep('/\b(?:event|distance|race)\b/i', $cell_values)) {
                            $results->add_error(__('Review event and distance columns before importing this report.', 'pausatf-results'));
                            return;
                        }
                        $place_column = array_search('place', $headers, true);
                        $labels = $cell_values;
                        $group_column = self::group_column($labels);
                    }
                    $is_first_row = false;
                    continue;
                }
                $is_first_row = false;

                // Skip empty rows
                if (empty(array_filter($cell_values))) {
                    continue;
                }

                // Parse result row
                $result = $this->parse_result_row($cell_values, $headers, $current_division, $current_sex);
                if ($result && $labels && $this->repeats_heading($cell_values, $labels, $group_column)) {
                    if (!$results->repeated_headers) {
                        $results->add_warning(__('Skipped repeated table headings. Check the finisher count.', 'pausatf-results'));
                    }
                    $results->add_repeated_header($result);
                    continue;
                }
                if (is_int($event_column)) {
                    $printed = self::label($cell_values[$event_column] ?? '');
                    if ($printed !== '') {
                        $event ??= $printed;
                        if ($event !== $printed) {
                            $results->add_error(__('The Event column contains different events. Import one event at a time.', 'pausatf-results'));
                            break 2;
                        }
                    }
                }
                if ($result) {
                    if ($group_column !== null) {
                        $fields = self::ranked_group($cell_values, $group_column, $group, $labels[$group_column] ?? '', $section_sex);
                        if ($fields === null) {
                            $results->add_error(sprintf(
                                /* translators: %d is the row number in a results table. */
                                __('Check the age and division in table row %d.', 'pausatf-results'), $row_number + 1
                            ));
                            continue;
                        }
                        $result = $fields + $result;
                        if (($result['division_place'] ?? 0) > $result['place']) {
                            $results->add_warning(sprintf(
                                /* translators: %d is a row number in the original report. */
                                __('The division place exceeds the overall place in table row %d. Check the printed ranks.', 'pausatf-results'),
                                $row_number + 1
                            ));
                        }
                    }
                    $first_result_header ??= $rows ? $rows->item(0) : null;
                    $results->add_result($result);
                } elseif (is_int($place_column) && preg_match('/^\d+\.?$/D', $cell_values[$place_column] ?? '')) {
                    // A numbered finisher must not silently disappear during replacement.
                    $results->add_error(sprintf(
                        /* translators: %d is the row number in a results table. */
                        __('Missing athlete name in table row %d.', 'pausatf-results'), $row_number + 1
                    ));
                }
            }
        }

        // Layout tables may precede the results and contain the printed venue.
        $results->event_location = $this->event_location($xpath, $first_result_header ?? ($tables ? $tables->item(0) : null));

        // Extract unique divisions
        $results->divisions = array_unique(array_column($results->results, 'division'));

    }

    /** @return \DOMNodeList<\DOMNode> */
    private static function nodes(DOMXPath $xpath, string $query, ?\DOMNode $context = null): \DOMNodeList {
        $nodes = $xpath->query($query, $context);
        if ($nodes === false) {
            throw new \UnexpectedValueException();
        }
        return $nodes;
    }

    /**
     * These overall reports print rank, sex and age band together immediately after Age.
     * Restrict the heading aliases to this layout so a standalone Division stays intact.
     *
     * @param list<string> $labels
     */
    private static function group_column(array $labels): ?int {
        $lower = array_map(self::label(...), $labels);
        $index = array_search('age', $lower, true);
        if ($index === false || $index < 2 || !in_array($lower[0], ['place', 'place*'], true) || $lower[1] !== 'name'
            || !in_array(array_slice($lower, 2, $index - 2), [[], ['city'], ['bib no'], ['city', 'bib no']], true)
            || !in_array($lower[$index + 1] ?? '', ['age group', 'div pl', 'division'], true)
            || ($lower[$index + 2] ?? '') !== 'time' || !in_array($lower[$index + 3] ?? '', ['pace', 'heat'], true)
            || !in_array(array_slice($lower, $index + 4), [[], ['']], true)) {
            return null;
        }
        return $index + 1;
    }

    /**
     * @param list<string> $cells
     * @return array<string,mixed>|null Fields overriding the legacy interpretation, or null on a bad row.
     */
    private static function ranked_group(
        array $cells, int $index, ?string $raw, string $heading, ?string $section_sex
    ): ?array {
        $age = self::label($cells[$index - 1] ?? '');
        if ($raw === null || !isset($cells[$index + 2]) || self::label($cells[$index + 1]) === ''
            || ($age !== '' && (!ctype_digit($age) || (int) $age > 120))) {
            return null;
        }
        // A named Division (such as Masters) isn't a combined rank and age band.
        if (self::label($heading) !== 'age group'
            && !preg_match('/^\s*(?:\d+\s+\S|[A-Za-z]{1,20}\s+\d{1,3}\s*-|\d{1,3}\s*-)/u', $raw)) {
            return [];
        }
        $fields = ['athlete_age' => $age === '' ? null : (int) $age, 'age_group_raw' => $raw];
        if (self::label($raw) === '') {
            return $fields + ['division' => null, 'division_place' => null, 'sex' => $section_sex];
        }
        if (!preg_match('/^\s*(?:(\d+)\s+)?(?:([A-Za-z]{1,20})\s+)?(\d{1,3})\s*-\s*(\d{1,3})\s*$/uD', $raw, $parts)
            || ($parts[1] !== '' && (int) $parts[1] < 1) || (int) $parts[1] > 65535 || (int) $parts[3] > (int) $parts[4]
            || (int) $parts[4] > 120 || ($age !== '' && ((int) $age < (int) $parts[3] || (int) $age > (int) $parts[4]))) {
            return null;
        }
        $sex = $parts[2] === '' ? $section_sex : $parts[2];
        if ($section_sex !== null && ListedSex::category($sex) !== $section_sex) {
            return null;
        }
        return $fields + [
            'sex' => $sex,
            'division_place' => $parts[1] === '' ? null : (int) $parts[1],
            'division' => trim($sex . ' ' . $parts[3] . '-' . $parts[4]),
        ];
    }

    /** Compare labels and event values without changing the printed result fields. */
    private static function label(string $value): string {
        return strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? $value));
    }

    /** @param list<string> $labels */
    private function unsupported_table(array $labels): ?string {
        if (array_intersect(['time', 'finish time', 'mark', 'result'], $labels)) {
            return null;
        }
        if (in_array('athlete name', $labels, true) && in_array('usatf membership #', $labels, true)
            && in_array('age group', $labels, true) && in_array('male or female', $labels, true)
            && !in_array('place', $labels, true)) {
            return __('This table contains an entry form. Select a results report.', 'pausatf-results');
        }
        // In standings, columns like “Davis #3” represent scores for separate races.
        if (array_intersect(['rank', 'pl.', 'pl', 'place'], $labels)
            && array_intersect(['name', 'athlete name', 'name/age'], $labels)
            && preg_grep('/^total(?: \(best \d+\))?$/D', $labels)
            && count(preg_grep('/[a-z].*#\s*\d+$/D', $labels) ?: []) >= 2) {
            return __('This table lists series standings. Select results from one race.', 'pausatf-results');
        }
        return null;
    }

    /**
     * A name that looks like a label is insufficient. Require the entire printed heading.
     *
     * @param list<string> $cells
     * @param list<string> $labels
     */
    private function repeats_heading(array $cells, array $labels, ?int $group_column = null): bool {
        if (count($cells) !== count($labels)) {
            return false;
        }
        foreach ($labels as $index => $label) {
            if ($index === $group_column && in_array(self::label($cells[$index]), ['div pl', 'division', 'age group'], true)) {
                continue;
            }
            if (strcasecmp(trim($cells[$index]), $label) !== 0
                && self::label($cells[$index]) !== self::label($label)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Check if row contains headers
     */
    private function is_header_row(array $cells): bool {
        $header_keywords = ['place', 'name', 'time', 'points', 'age', 'div', 'bib', 'pace', 'club'];
        $lower_cells = array_map('strtolower', $cells);

        $matches = 0;
        foreach ($lower_cells as $cell) {
            foreach ($header_keywords as $keyword) {
                if (strpos($cell, $keyword) !== false) {
                    $matches++;
                }
            }
        }

        return $matches >= 2;
    }

    /**
     * Normalize header names to standard format
     */
    private function normalize_headers(array $headers): array {
        $normalized = [];
        $mapping = [
            'place' => ['place', 'pos', 'position', 'rank', 'o\'all', 'overall', 'o all'],
            'athlete_name' => ['name', 'athlete', 'runner', 'participant'],
            'athlete_age' => ['age'],
            'time_display' => ['time', 'finish', 'chip', 'gun'],
            'points' => ['points', 'pts', 'score'],
            'division' => ['div', 'division', 'category', 'cat'],
            'division_place' => ['div place', 'divplace', 'cat place'],
            'club' => ['club', 'team', 'affiliation', 'org'],
            'bib' => ['bib', 'number', 'no', '#'],
            'pace' => ['pace', 'min/mi', 'min/km'],
            'sex' => ['sex', 'gender', 'm/f'],
        ];

        foreach ($headers as $index => $header) {
            $lower = strtolower(trim($header));
            // Require the complete heading so unrelated text cannot become a hometown.
            if ($lower === 'city' || $lower === 'state') {
                $normalized[$index] = $lower . '_raw';
                continue;
            }

            foreach ($mapping as $standard => $variants) {
                foreach ($variants as $variant) {
                    if (strpos($lower, $variant) !== false) {
                        $normalized[$index] = $standard;
                        break 2;
                    }
                }
            }

            // Handle combined name/age columns
            if (strpos($lower, 'name') !== false && strpos($lower, 'age') !== false) {
                $normalized[$index] = 'name_age';
            }

            // Default to index-based
            if (!isset($normalized[$index])) {
                $normalized[$index] = 'column_' . $index;
            }
        }

        return $normalized;
    }

    /**
     * Parse a result row into structured data
     */
    private function parse_result_row(array $cells, array $headers, string $division, ?string $sex): ?array {
        if (count($cells) < 2) {
            return null;
        }

        $result = [
            'division' => $division,
            'sex' => $sex,
        ];

        // Map cells to headers
        foreach ($cells as $index => $value) {
            $field = $headers[$index] ?? 'column_' . $index;

            if ($field === 'place') {
                $result['place'] = (int) preg_replace('/\D/', '', $value);
            } elseif ($field === 'athlete_name') {
                $result['athlete_name'] = $value;
            } elseif ($field === 'name_age') {
                // Parse combined name/age like "John Smith, 35"
                if (preg_match('/^(.+?),?\s*(\d{1,3})$/', $value, $matches)) {
                    $result['athlete_name'] = trim($matches[1]);
                    $result['athlete_age'] = (int) $matches[2];
                } else {
                    $result['athlete_name'] = $value;
                }
            } elseif ($field === 'athlete_age') {
                $result['athlete_age'] = (int) preg_replace('/\D/', '', $value);
            } elseif ($field === 'time_display') {
                $result['time_display'] = $value;
                $result['time_seconds'] = $this->time_to_seconds($value);
            } elseif ($field === 'points') {
                // Extract points and payout from "150 ($300)"
                if (preg_match('/^([\d.]+)\s*(?:\(\$?([\d,.]+)\))?/', $value, $matches)) {
                    $result['points'] = (float) $matches[1];
                    if (isset($matches[2])) {
                        $result['payout'] = (float) str_replace(',', '', $matches[2]);
                    }
                }
            } elseif ($field === 'city_raw' || $field === 'state_raw') {
                $result[$field] = $value;
            } elseif ($field === 'club') {
                $result['club'] = $value;
            } elseif ($field === 'bib') {
                $result['bib'] = $value;
            } elseif ($field === 'pace') {
                $result['pace'] = $value;
            } elseif ($field === 'division') {
                $result['division'] = $this->normalize_division($value);
            } elseif ($field === 'division_place') {
                $result['division_place'] = (int) preg_replace('/\D/', '', $value);
            } elseif ($field === 'sex') {
                $result['sex'] = trim($value); // as listed; ListedSex maps it to a category
            }
        }

        // Validate required fields
        if (empty($result['athlete_name']) || $result['athlete_name'] === '') {
            return null;
        }

        return $result;
    }

    /**
     * Convert time string to seconds
     */
    private function time_to_seconds(string $time): ?int {
        $time = trim($time);

        // Handle HH:MM:SS
        if (preg_match('/^(\d+):(\d{2}):(\d{2})(?:\.\d+)?$/', $time, $matches)) {
            return ((int) $matches[1] * 3600) + ((int) $matches[2] * 60) + (int) $matches[3];
        }

        // Handle MM:SS
        if (preg_match('/^(\d+):(\d{2})(?:\.\d+)?$/', $time, $matches)) {
            return ((int) $matches[1] * 60) + (int) $matches[2];
        }

        // Handle seconds only
        if (preg_match('/^(\d+)(?:\.\d+)?$/', $time, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * Normalize division names
     */
    private function normalize_division(string $division): string {
        $lower = strtolower(trim($division));

        $mappings = [
            'open' => 'Open',
            'masters' => 'Masters 40+',
            '40+' => 'Masters 40+',
            '40-49' => 'Masters 40+',
            'seniors' => 'Seniors 50+',
            '50+' => 'Seniors 50+',
            '50-59' => 'Seniors 50+',
            'super-seniors' => 'Super-Seniors 60+',
            'super seniors' => 'Super-Seniors 60+',
            '60+' => 'Super-Seniors 60+',
            '60-69' => 'Super-Seniors 60+',
            'veterans' => 'Veterans 70+',
            '70+' => 'Veterans 70+',
            '70-79' => 'Veterans 70+',
            '80+' => 'Veterans 80+',
            '80-89' => 'Veterans 80+',
        ];

        foreach ($mappings as $pattern => $normalized) {
            if (strpos($lower, $pattern) !== false) {
                return $normalized;
            }
        }

        return ucfirst($division);
    }
}
