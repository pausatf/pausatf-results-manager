<?php
/**
 * Ultra-Signup Integration
 *
 * Imports ultramarathon and trail race results from Ultra-Signup
 *
 * @package PAUSATF\Results\Integrations
 */

namespace PAUSATF\Results\Integrations;

use PAUSATF\Results\ProviderRace;
use PAUSATF\Results\PlacementTime;

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__) . '/class-provider-race.php';

/**
 * Ultra-Signup results importer
 */
class UltraSignupImport {
    private const BASE_URL = 'https://ultrasignup.com';
    private const RESULTS_URL = 'https://ultrasignup.com/results_event.aspx';

    /**
     * Search for races
     *
     * @param array<string,mixed> $params Search parameters
     * @return list<array{id:string,name:string}> Matching races
     */
    public function search_races(array $params = []): array {
        $url = self::BASE_URL . '/register.aspx';

        $query = [
            'state' => $params['state'] ?? 'CA',
            'year' => $params['year'] ?? date('Y'),
        ];

        $response = wp_remote_get($url . '?' . http_build_query($query), [
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            return [];
        }

        return $this->parse_race_list(wp_remote_retrieve_body($response));
    }

    /**
     * @return list<array{id:string,name:string}>
     */
    private function parse_race_list(string $html): array {
        $races = [];

        if (preg_match_all('/<a[^>]+href="results_event\.aspx\?did=(\d+)"[^>]*>([^<]+)<\/a>/i', $html, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $races[] = [
                    'id' => $match[1],
                    'name' => html_entity_decode(trim($match[2])),
                ];
            }
        }

        return $races;
    }

    /**
     * @return array<string,mixed>
     */
    public function get_results(int $race_id): array {
        if ($race_id <= 0) {
            return [];
        }
        $response = wp_remote_get(self::RESULTS_URL . '?did=' . $race_id, [
            'timeout' => 30, 'redirection' => 0,
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return [];
        }
        try {
            return $this->parse_results_page(wp_remote_retrieve_body($response), $race_id);
        } catch (\InvalidArgumentException) {
            return [];
        }
    }

    /**
     * Read only the static results table. A missing finish, repeated heading
     * or truncated row must never shift subsequent cells to another runner.
     * @return array<string,mixed>
     */
    private function parse_results_page(string $html, int $race_id): array {
        if ($html === '' || str_contains($html, "\0") || !mb_check_encoding($html, 'UTF-8') || !class_exists(\DOMDocument::class)) {
            return [];
        }
        $doc = new \DOMDocument();
        if (!$doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }
        // libxml honors an HTTP-equiv declaration even with a UTF-8 prefix.
        foreach ($doc->getElementsByTagName('meta') as $tag) {
            $charset = $tag->getAttribute('charset');
            if (preg_match('/\bcharset\s*=\s*["\x27]?([a-z0-9_-]+)/i', $tag->getAttribute('content'), $m)) {
                $charset = $m[1];
            }
            if ($charset !== '' && !preg_match('/^utf-?8$/iD', trim($charset))) {
                return [];
            }
        }
        $tables = $doc->getElementsByTagName('table');
        if (preg_match_all('~</table\s*>~i', $html) !== $tables->length) {
            return [];
        }
        $table = null;
        foreach ($tables as $candidate) {
            if (strcasecmp($candidate->getAttribute('id'), 'list') === 0
                || stripos($candidate->getAttribute('class'), 'results') !== false) {
                if ($table !== null) {
                    return [];
                }
                $table = $candidate;
            }
        }
        if (!$table || !self::static_table($table) || self::incomplete_page($doc, $race_id)) {
            return [];
        }
        $title = '';
        $text = self::event_text($doc, $title);
        $event = $this->extract_event_info($title, $text);
        $results = $this->table_results($table, $event);
        foreach (['data-total', 'data-total-rows'] as $field) {
            $total = $table->getAttribute($field);
            if ($table->hasAttribute($field) && (!ctype_digit($total) || (int) $total !== count($results))) {
                return [];
            }
        }
        // Navigation, captions and footers can disclose partial results, but
        // their dates and headings do not describe the competition.
        $ignored = '';
        $page = self::event_text($doc, $ignored, true);
        $summary = '/Showing\s+([\d,]+)\s*(?:to|[-–—])\s*([\d,]+)\s+of\s+([\d,]+)/iu';
        if (!$results || preg_match_all($summary, $page, $ranges, PREG_SET_ORDER) === false) {
            return [];
        }
        foreach ($ranges as $range) {
            if ($range[1] !== '1' || (int) str_replace(',', '', $range[2]) !== count($results)
                || (int) str_replace(',', '', $range[3]) !== count($results)) {
                return [];
            }
        }
        return ['event' => $event, 'results' => $results];
    }

    private static function hidden(\DOMElement $node): bool {
        return $node->hasAttribute('hidden')
            || preg_match('/(?:display\s*:\s*none|visibility\s*:\s*hidden)\b/i', $node->getAttribute('style')) === 1;
    }

    /** libxml may recover malformed cells outside rows. Do not silently omit them. */
    private static function static_table(\DOMElement $table): bool {
        $xpath = new \DOMXPath($table->ownerDocument);
        $ambiguous = 'ancestor-or-self::*[@hidden or self::template or self::noscript]'
            . ' | .//*[@hidden or self::table or self::template or self::noscript or self::script or self::style]'
            . ' | .//*[self::td or self::th][not(parent::tr)]'
            . ' | .//tr[not(parent::table or parent::thead or parent::tbody or parent::tfoot)]';
        if ($xpath->evaluate('boolean(' . $ambiguous . ')', $table)) {
            return false;
        }
        foreach ($xpath->query('ancestor-or-self::*[@style] | .//*[@style]', $table) as $node) {
            if (self::hidden($node)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string,string> $event
     * @return list<array<string,mixed>>
     */
    private function table_results(\DOMElement $table, array $event): array {
        $columns = $results = $labels = [];
        if (isset($event['distance'])) {
            $labels['distance'] = self::distance_key($event['distance'] . $event['distance_unit']);
        }
        foreach ($table->getElementsByTagName('tr') as $row) {
            $cells = [];
            foreach ($row->childNodes as $cell) {
                if (!$cell instanceof \DOMElement) {
                    continue;
                }
                if (!in_array($cell->tagName, ['td', 'th'], true) || $cell->hasAttribute('rowspan') || $cell->hasAttribute('colspan')
                    || ($columns && $cell->tagName === 'th' && $cell->getAttribute('scope') !== 'row')) {
                    return [];
                }
                $cells[] = trim(str_replace("\u{00a0}", ' ', $cell->textContent));
            }
            if (!$columns) {
                $columns = array_map(static fn(string $s) => str_replace(' ', '_', strtolower($s)), $cells);
                if (!$columns || in_array('', $columns, true) || count($columns) !== count(array_unique($columns))) {
                    return [];
                }
                continue;
            }
            if (count($columns) !== count($cells)) {
                return [];
            }
            $data = array_combine($columns, $cells);
            foreach (['event', 'race', 'distance'] as $field) {
                if (!isset($data[$field]) || $data[$field] === '') {
                    continue;
                }
                $value = $field === 'distance' ? self::distance_key($data[$field]) : $data[$field];
                if (isset($labels[$field]) && $labels[$field] !== $value) {
                    return [];
                }
                $labels[$field] = $value;
            }
            $results[] = $this->normalize_result($data);
        }
        return $results;
    }

    private static function distance_key(string $value): string {
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*(miles?|mi|km|k|m)$/iD', $value, $parts)) {
            throw new \InvalidArgumentException();
        }
        return (float) $parts[1] . match (strtolower($parts[2])) {
            'mile', 'miles', 'mi' => 'mi',
            'k', 'km' => 'km',
            default => 'm',
        };
    }

    private static function incomplete_page(\DOMDocument $doc, int $race_id): bool {
        foreach (['a', 'link'] as $tag) {
            foreach ($doc->getElementsByTagName($tag) as $link) {
                $rel = $link->getAttribute('rel');
                $url = explode('#', $link->getAttribute('href'), 2)[0];
                if (preg_match('/\b(?:next|prev|previous)\b/i', $rel)) {
                    return true;
                }
                $has_id = preg_match('/[?&]did=(\d+)(?:&|$)/i', $url, $m);
                if ($has_id && (int) $m[1] !== $race_id) {
                    if (strcasecmp($rel, 'canonical') === 0) {
                        return true;
                    }
                    continue;
                }
                $results_link = $has_id || str_starts_with($url, '?') || preg_match('~(?:^|/)results_event\.aspx\?~i', $url);
                if ($results_link && preg_match('/[?&](?:page|offset)=\d+/i', $url)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Keep direct text beside headings. Separate adjacent blocks and line breaks. */
    private static function event_text(\DOMNode $root, string &$title, bool $pagination = false): string {
        $text = '';
        foreach ($root->childNodes as $node) {
            if ($node instanceof \DOMText) {
                $text .= str_replace("\u{00a0}", ' ', $node->data);
            } elseif ($node instanceof \DOMElement && !in_array($node->tagName, [
                'head', 'script', 'style', 'template', 'noscript',
            ], true) && !self::hidden($node)) {
                if (!$pagination && in_array($node->tagName, ['table', 'nav', 'footer'], true)) {
                    continue;
                }
                if ($pagination && in_array($node->tagName, ['td', 'th'], true)) {
                    continue;
                }
                $break = in_array($node->tagName, ['div', 'p', 'br', 'li', 'h1', 'h2', 'h3', 'h4', 'section'], true) ? "\n" : '';
                $content = self::event_text($node, $title, $pagination);
                if ($title === '' && $node->tagName === 'h1') {
                    $title = trim($content);
                }
                $text .= $break . $content . $break;
            }
        }
        return $text;
    }

    /** @return array<string,string> */
    private function extract_event_info(string $name, string $text): array {
        $info = [];
        if ($name !== '') {
            $info['name'] = $name;
        }
        if (preg_match('/\b((?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:tember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?) \d{1,2}, \d{4})\b/i', $text, $m)) {
            $date = \DateTimeImmutable::createFromFormat('!F j, Y', $m[1]);
            if (!$date || \DateTimeImmutable::getLastErrors()) {
                throw new \InvalidArgumentException();
            }
            $info['date'] = $date->format('Y-m-d');
        }
        if (preg_match('/\b(\d+(?:\.\d+)?)\s*(miles?|mi|km|k|m)\b/i', $name . "\n" . $text, $m)) {
            $info['distance'] = $m[1];
            $info['distance_unit'] = strtolower($m[2]);
        }
        if (preg_match('/(?:Location|City):\s*([^\n]+)/i', $text, $m)) {
            $info['location'] = trim($m[1]);
        }
        return $info;
    }

    private static function number(string $value): ?int {
        if ($value === '') {
            return null;
        }
        if (!ctype_digit($value)) {
            throw new \InvalidArgumentException();
        }
        return (int) $value;
    }

    /** @param array<string,string> $data */
    private static function field(array $data, string ...$names): ?string {
        $values = array_unique(array_intersect_key($data, array_flip($names)));
        if (count($values) > 1) {
            throw new \InvalidArgumentException();
        }
        return $values ? reset($values) : null;
    }

    /**
     * @param array<string,string> $data
     * @return array<string,mixed>
     */
    private function normalize_result(array $data): array {
        $source = $data;
        $data = array_filter($data, static fn(string $value) => $value !== '');
        $name = self::field($data, 'name', 'runner', 'athlete', 'participant');
        $first = self::field($data, 'first', 'first_name', 'firstname');
        $last = self::field($data, 'last', 'last_name', 'lastname');
        $full = trim($first . ' ' . $last);
        if ($name === null) {
            $name = $full;
        } elseif ($first !== null && $last !== null && $name !== $full && $name !== "$last, $first") {
            throw new \InvalidArgumentException();
        }
        $place = self::field($data, 'place', 'rank', 'pos', 'overall', '#') ?? '';
        $time = self::field($data, 'time', 'finish', 'clock', 'elapsed') ?? '';
        if (preg_match('/^(DNF|DNS|DQ|DSQ|DNP|NT)$/iD', $place)) {
            if ($time !== '' && strcasecmp($place, $time) !== 0) {
                throw new \InvalidArgumentException();
            }
            $time = $place;
            $place = '';
        }
        if ($name === '' || $time === '') {
            throw new \InvalidArgumentException();
        }
        return [
            'place' => self::number($place),
            'athlete_name' => $name,
            'time_display' => $time,
            'time_seconds' => PlacementTime::official_seconds(ProviderRace::duration($time)),
            'athlete_age' => self::number($data['age'] ?? ''),
            'gender' => self::field($data, 'gender', 'sex'),
            'division' => self::field($data, 'division', 'age_group', 'class'),
            'division_place' => self::number(self::field($data, 'div_place', 'age_place') ?? '') ?? 0,
            'city' => self::field($data, 'city', 'hometown'),
            'state' => self::field($data, 'state', 'st'),
            'bib' => self::field($data, 'bib', 'bib_number'),
            'club' => self::field($data, 'club', 'team'),
            '_source' => $source,
        ];
    }

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function import_race(int $race_id, array $options = []): array {
        $data = $this->get_results($race_id);
        $event = $data['event'] ?? [];
        if ($race_id < 1 || !is_array($event) || empty($data['results']) || !is_array($data['results'])) {
            return ProviderRace::failure(__('Check the UltraSignup race ID and complete results table.', 'pausatf-results'));
        }
        $details = ['type' => 'Mountain/Ultra/Trail'];
        foreach (['name', 'location', 'date', 'distance', 'distance_unit'] as $field) {
            if (isset($event[$field]) && !is_string($event[$field])) {
                return ProviderRace::failure(__('Check the UltraSignup event fields.', 'pausatf-results'));
            }
            $details[$field] = $event[$field] ?? '';
        }
        $details['name'] = $event['name'] ?? __('Ultra-Signup Event', 'pausatf-results');
        $result = ProviderRace::import('ultrasignup', (string) $race_id, $details, $data['results'], static function (array $row): array {
            $mapped = array_intersect_key($row, array_flip([
                'athlete_name', 'athlete_age', 'place', 'time_seconds', 'time_display', 'division', 'division_place', 'bib', 'club',
            ]));
            $mapped['sex'] = $row['gender'] ?? null;
            return $mapped;
        });
        return $result['success'] ? $result + ['event_name' => $event['name'] ?? ''] : $result;
    }

    /**
     * Get athlete's Ultra-Signup profile results
     *
     * @param string $first_name First name
     * @param string $last_name Last name
     * @return list<array<string,string|null>> Results
     */
    public function get_athlete_history(string $first_name, string $last_name): array {
        $url = self::BASE_URL . '/results_participant.aspx';

        $response = wp_remote_get($url . '?' . http_build_query([
            'fname' => $first_name,
            'lname' => $last_name,
        ]), [
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            return [];
        }

        return $this->parse_athlete_history(wp_remote_retrieve_body($response));
    }

    /**
     * @return list<array<string,string|null>>
     */
    private function parse_athlete_history(string $html): array {
        $results = [];

        if (preg_match_all('/<tr[^>]*>(.*?)<\/tr>/is', $html, $rows)) {
            foreach ($rows[1] as $row) {
                if (preg_match_all('/<td[^>]*>(.*?)<\/td>/is', $row, $cells)) {
                    if (count($cells[1]) >= 4) {
                        $results[] = [
                            'date' => strip_tags(trim($cells[1][0])),
                            'event' => strip_tags(trim($cells[1][1])),
                            'distance' => strip_tags(trim($cells[1][2])),
                            'time' => strip_tags(trim($cells[1][3])),
                            'place' => isset($cells[1][4]) ? strip_tags(trim($cells[1][4])) : null,
                        ];
                    }
                }
            }
        }

        return $results;
    }
}
