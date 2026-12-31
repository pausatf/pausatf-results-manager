<?php
/**
 * CSV/Excel Importer - Import results from spreadsheets
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

use PAUSATF\Results\Storage\ResultsRepository;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-result-fields.php';

/**
 * Imports results from CSV and Excel files
 */
class CSVImporter {
    private const MAX_RECORD_BYTES = 65535;
    private const MAX_ROWS = 100000;

    /**
     * Expected column mappings
     */
    private const COLUMN_MAPPINGS = [
        'place' => ['place', 'overall place', 'overall rank', 'overall position', 'position', 'pos', 'rank', 'overall', 'o\'all'],
        'athlete_name' => ['name', 'athlete name', 'runner name', 'participant name', 'athlete full name', 'name age', 'name/age', 'athlete', 'runner', 'participant', 'full name', 'fullname'],
        'athlete_age' => ['age', 'age on race day', 'athlete age'],
        'time_display' => ['time', 'elapsed time', 'official time', 'result time', 'finish', 'finish time', 'chip time', 'gun time', 'net time'],
        'division' => ['division name', 'division', 'div', 'category', 'age group', 'ag'],
        'division_place' => ['division rank', 'age group rank', 'age group place', 'div place', 'division place', 'ag place', 'category place'],
        'club' => ['club name', 'team name', 'club', 'team', 'affiliation', 'organization', 'org'],
        'bib' => ['bib', 'bib #', 'bib#', 'bib no', 'race #', 'bib number', 'number', 'race number'],
        'sex' => ['sex', 'gender', 'm/f', 'mf'],
        'pace' => ['pace', 'avg pace', 'min/mile', 'min/mi'],
        'points' => ['points', 'pts', 'score'],
        'distance_covered_m' => ['distance covered m', 'distance covered meters', 'distance covered metres'],
    ];

    /** @return array{success:false,error:string,imported:int,errors:list<string>,event_id:int} */
    private function failure(string $message, int $event_id = 0): array {
        return ['success' => false, 'error' => $message, 'imported' => 0, 'errors' => [$message], 'event_id' => $event_id];
    }

    /**
     * @param array<string,mixed> $file
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function import_from_upload(array $file, array $options = []): array {
        $path = $file['tmp_name'] ?? null;
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)
            || !is_string($file['name'] ?? null) || !in_array(strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)), ['csv', 'tsv', 'txt'], true)) {
            return $this->failure(__('Upload a CSV, TSV or TXT file.', 'pausatf-results'));
        }
        $size = filesize($path);
        if (!$size || $size > 10 * 1024 * 1024) {
            return $this->failure(__('The file is empty or larger than 10 MB.', 'pausatf-results'));
        }
        return $this->import_from_file($path, $options);
    }

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function import_from_file(string $file_path, array $options = []): array {
        if (!is_file($file_path) || !is_readable($file_path) || !($handle = fopen($file_path, 'rb'))) {
            return $this->failure(__('Could not open the results file.', 'pausatf-results'));
        }
        try {
            // Large imports spill to a private temporary file instead of retaining every row in PHP.
            $rows = new \SplTempFileObject();
            $source = $this->validate_file($handle, $rows);
        } catch (\InvalidArgumentException $error) {
            return $this->failure($error->getMessage());
        } catch (\RuntimeException | \JsonException) {
            return $this->failure(__('Could not read the complete results file.', 'pausatf-results'));
        } finally {
            fclose($handle);
        }

        $id = $options['event_id'] ?? 0;
        if (!in_array($id, [0, '0', ''], true)) {
            $event_id = is_string($id) || is_int($id) ? (int) filter_var($id, FILTER_VALIDATE_INT) : 0;
            if ($event_id < 1) {
                return $this->failure(__('Check the event ID.', 'pausatf-results'));
            }
            return $this->save($event_id, $rows, $source, ($options['replace'] ?? false) === true,
                director: $options['director_id'] ?? null);
        }

        // The portal always supplies an event ID. For site code creating a new
        // event, serialize matching submissions until the draft has a durable ID.
        $key = hash('sha256', serialize([
            get_current_user_id(), $options['event_name'] ?? '', $options['event_date'] ?? '',
            $options['event_location'] ?? '', $options['event_type'] ?? '', $source['digest'],
        ]));
        $lock = 'pausatf_csv_create_' . $key;
        if (!add_option($lock, '1', '', false)) {
            return $this->failure(__('Check for an existing import before creating this event.', 'pausatf-results'));
        }
        try {
            $existing = get_posts([
                'post_type' => 'pausatf_event', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => 1,
                'meta_key' => '_pausatf_csv_creation', 'meta_value' => $key,
            ]);
            $event_id = $existing ? (int) $existing[0] : $this->create_event($options, $key);
            if (!$event_id || get_post_status($event_id) !== 'draft'
                || get_post_meta($event_id, '_pausatf_csv_creation', true) !== $key
                || get_post_meta($event_id, '_pausatf_csv_pending', true) !== $key) {
                return $this->failure(__('Check the event draft and import history before retrying.', 'pausatf-results'), $event_id);
            }
            if ($existing) {
                $stored = (new ResultsRepository())->csv_draft_size($event_id, $source['digest']);
                if ($stored === $source['count']) {
                    return $this->publish($event_id, $source);
                }
                if ($stored !== 0) {
                    return $this->failure(__('The draft results changed. Check the event before retrying.', 'pausatf-results'), $event_id);
                }
            }
            return $this->save($event_id, $rows, $source, false, true);
        } finally {
            delete_option($lock);
        }
    }

    /** @param array<string,mixed> $source
     *  @return array<string,mixed>
     */
    private function save(int $event_id, \SplTempFileObject $rows, array $source, bool $replace, bool $new = false, ?int $director = null): array {
        $batch = (new ResultsRepository())->store_csv(
            $event_id, $rows, $source['count'], $source['identified'], $source['digest'], $replace, $new, $director
        );
        if (!$batch->is_success()) {
            return $this->failure($batch->errors[0]['message'], $event_id);
        }
        if ($new) {
            return $this->publish($event_id, $source);
        }
        return $this->complete($event_id, $source);
    }

    /** @param array<string,mixed> $source
     *  @return array<string,mixed>
     */
    private function publish(int $event_id, array $source): array {
        $updated = wp_update_post(['ID' => $event_id, 'post_status' => 'publish'], true);
        if (!$updated || is_wp_error($updated) || get_post_status($event_id) !== 'publish') {
            return [
                'success' => false, 'event_id' => $event_id, 'imported' => $source['count'],
                'error' => sprintf(
                    /* translators: %d is a WordPress event ID. */
                    __('Results were saved for event %d. Check publication before retrying.', 'pausatf-results'), $event_id
                ),
            ];
        }
        delete_post_meta($event_id, '_pausatf_csv_pending');
        return $this->complete($event_id, $source);
    }

    /** @param array<string,mixed> $source
     *  @return array<string,mixed>
     */
    private function complete(int $event_id, array $source): array {
        do_action('pausatf_results_imported', $event_id, $source['count']);
        return [
            'success' => true, 'event_id' => $event_id, 'imported' => $source['count'],
            'errors' => [], 'columns_mapped' => $source['columns'],
        ];
    }

    /**
     * @param resource $handle
     * @return array{columns:list<string>,count:int,identified:array<string,int>,digest:string}
     */
    private function validate_file($handle, \SplTempFileObject $rows): array {
        $line = fgets($handle, self::MAX_RECORD_BYTES + 2);
        if ($line === false || strlen($line) > self::MAX_RECORD_BYTES) {
            throw new \InvalidArgumentException(__('Include a header row of up to 65,535 bytes.', 'pausatf-results'));
        }
        if (str_starts_with($line, "\xEF\xBB\xBF")) {
            $line = substr($line, 3);
        }
        // Quoted header text can contain more commas than the real separators.
        $outside = '';
        foreach (explode('"', $line) as $index => $part) {
            if ($index % 2 === 0) {
                $outside .= $part;
            }
        }
        $delimiter = ',';
        $width = 0;
        foreach ([',', "\t", ';', '|'] as $candidate) {
            $size = substr_count($outside, $candidate);
            if ($size > $width) {
                $delimiter = $candidate;
                $width = $size;
            }
        }
        $headers = $this->record($handle, $line, $delimiter, 1);
        $map = $this->map_columns($headers);
        $unmapped = array_diff_key($headers, array_flip($map));
        $identified = [];
        $keys = [];
        $count = 0;
        $number = 1;
        while (($line = fgets($handle, self::MAX_RECORD_BYTES + 2)) !== false) {
            ++$number;
            if (strlen($line) > self::MAX_RECORD_BYTES) {
                throw $this->invalid_row($number);
            }
            if (trim($line, " \r\n") === '') {
                continue;
            }
            if ($count >= self::MAX_ROWS) {
                throw new \InvalidArgumentException(__('Use a file with at most 100,000 results.', 'pausatf-results'));
            }
            $cells = $this->record($handle, $line, $delimiter, $number, count($headers));
            if (count($cells) !== count($headers)) {
                throw $this->invalid_row($number);
            }
            $result = $this->parse_row($cells, $map, $number);
            // Unknown columns can distinguish heats and relay legs. Hash them without
            // copying unrelated, potentially private spreadsheet fields into the result.
            $extra = [];
            foreach ($unmapped as $i => $header) {
                $extra[trim($header)][] = trim($cells[$i]);
            }
            $key = ResultFields::csv_fingerprint($result, $extra);
            if (($result['bib'] ?? '') !== '') {
                if (isset($identified[$key])) {
                    throw new \InvalidArgumentException(sprintf(
                        /* translators: 1: repeated row number, 2: original row number. */
                        __('Result row %1$d repeats row %2$d. Check the source before importing.', 'pausatf-results'),
                        $number, $identified[$key]
                    ));
                }
                $identified[$key] = $number;
                self::index_legacy_row($identified, $result, $number, (bool) $extra);
            }
            $keys[] = $key;
            $result['_csv'] = ['row' => $key, 'cells' => array_map(static fn($i) => $cells[$i], $map)];
            // Reserve space for the 64-character batch digest added during replay.
            if (strlen(json_encode($result, JSON_THROW_ON_ERROR)) > 65535 - 80) {
                throw $this->invalid_row($number);
            }
            $record = json_encode([$number, $result, ListedSex::columns($result['sex'] ?? null)], JSON_THROW_ON_ERROR) . "\n";
            if ($rows->fwrite($record) !== strlen($record)) {
                throw new \RuntimeException();
            }
            ++$count;
        }
        if (!feof($handle) || !$count) {
            throw new \InvalidArgumentException(__('The file must contain at least one complete result.', 'pausatf-results'));
        }
        return ['columns' => array_keys($map), 'count' => $count, 'identified' => $identified, 'digest' => ResultFields::batch_digest($keys)];
    }

    /**
     * Earlier imports omitted extra columns and split numeric name suffixes
     * even with an explicit empty Age cell. Never compare these alternate
     * keys to new rows, since separate heats can share a bib.
     *
     * @param array<string,int> $identified
     * @param array<string,mixed> $result
     */
    private static function index_legacy_row(array &$identified, array $result, int $number, bool $has_extra): void {
        if ($has_extra) {
            $identified['legacy:' . ResultFields::csv_fingerprint($result)] = $number;
        }
        if (!isset($result['athlete_age']) && preg_match('/^(.+?),?\s*(\d{1,3})$/D', $result['athlete_name'], $parts)) {
            $result['athlete_name'] = trim($parts[1]);
            if ((int) $parts[2] > 0) {
                $result['athlete_age'] = (int) $parts[2];
            }
            $identified['legacy:' . ResultFields::csv_fingerprint($result)] = $number;
        }
    }

    private function invalid_row(int $number): \InvalidArgumentException {
        return new \InvalidArgumentException(sprintf(
            /* translators: %d is the one-based CSV row number including the header. */
            __('Check the name, values and column count in row %d.', 'pausatf-results'), $number
        ));
    }

    /**
     * @param resource $handle
     * @param non-empty-string $delimiter
     * @return list<string>
     */
    private function record($handle, string $line, string $delimiter, int $number, ?int $width = null): array {
        // A quote can span physical lines. Require a real close quote and reject
        // stray data after it, which str_getcsv otherwise silently joins to the cell.
        $legacy = $literal = false;
        $record = '';
        do {
            if (strlen($record) + strlen($line) > self::MAX_RECORD_BYTES || str_contains($line, "\0")
                || preg_match('/\r(?!\n|\z)/', $line) || !mb_check_encoding($line, 'UTF-8')) {
                throw $this->invalid_row($number);
            }
            if ($record === '' && !str_contains($line, '"')) {
                return explode($delimiter, rtrim($line, "\r\n"));
            }
            $record .= $line;
            // Follow both quoting conventions to the end of the physical line.
            // A backslash-escaped quote before a comma can still be inside a name.
            $legacy = self::quote_state($line, $delimiter, $legacy, true);
            $literal = self::quote_state($line, $delimiter, $literal, false);
            if ($legacy === false) {
                $cells = array_map('strval', str_getcsv($record, $delimiter, escape: '\\'));
                if ($width === null || count($cells) === $width) {
                    return $cells;
                }
                $legacy = null;
            }
            if ($literal === false) {
                $cells = array_map('strval', str_getcsv($record, $delimiter, escape: ''));
                if ($width === null || count($cells) === $width) {
                    return $cells;
                }
                $literal = null;
            }
            if ($legacy === null && $literal === null) {
                throw $this->invalid_row($number);
            }
        } while (($line = fgets($handle, self::MAX_RECORD_BYTES + 2)) !== false);
        throw $this->invalid_row($number);
    }

    /** True inside a quoted field, false at a record boundary, null for invalid syntax. */
    private static function quote_state(string $line, string $delimiter, ?bool $quoted, bool $legacy): ?bool {
        if ($quoted === null) {
            return null;
        }
        $length = strlen($line);
        $spaces = $delimiter === "\t" ? ' ' : " \t";
        for ($i = 0; $i < $length; ++$i) {
            if (!$quoted) {
                $i += strspn($line, $spaces, $i);
                if (($line[$i] ?? '') === '"') {
                    $quoted = true;
                    continue;
                }
                $i += strcspn($line, $delimiter . '"', $i);
                if (($line[$i] ?? '') === '"') {
                    return null;
                }
                continue;
            }
            $i += strcspn($line, $legacy ? '"\\' : '"', $i);
            if ($i === $length) {
                break;
            }
            if ($line[$i] === '\\' || ($line[$i + 1] ?? '') === '"') {
                ++$i;
                continue;
            }
            $quoted = false;
            $i += 1 + strspn($line, $spaces, $i + 1);
            if ($i < $length && !in_array($line[$i], [$delimiter, "\r", "\n"], true)) {
                return null;
            }
        }
        return $quoted;
    }

    /**
     * Match the whole label so that a contact name or phone number cannot
     * become a public athlete or bib field.
     *
     * @param list<string> $headers
     * @return array<string,int>
     */
    private function map_columns(array $headers): array {
        $map = [];
        foreach ($headers as $index => $header) {
            $label = strtolower(trim((string) preg_replace('/\s+/', ' ', str_replace(['_', '-', '.'], ' ', $header))));
            $match = null;
            foreach (self::COLUMN_MAPPINGS as $field => $variants) {
                if (in_array($label, $variants, true)) {
                    $match = $field;
                    break;
                }
            }
            if ($match === null) {
                continue;
            }
            if (isset($map[$match])) {
                throw new \InvalidArgumentException(sprintf(
                    /* translators: 1, 2: CSV column numbers. */
                    __('Columns %1$d and %2$d map to the same result field. Choose one.', 'pausatf-results'),
                    $map[$match] + 1, $index + 1
                ));
            }
            $map[$match] = $index;
        }
        if (!isset($map['athlete_name'])) {
            throw new \InvalidArgumentException(__('Include a column for the athlete name.', 'pausatf-results'));
        }
        return $map;
    }

    /**
     * @param list<string> $cells
     * @param array<string,int> $map
     * @return array<string,mixed>
     */
    private function parse_row(array $cells, array $map, int $number): array {
        $result = [];
        foreach ($map as $field => $index) {
            $value = trim($cells[$index]);
            if ($value === '') {
                continue;
            }
            // Spreadsheet-safe exports prefix the standalone dash status.
            if ($field === 'time_display' && $value === "'-") {
                $value = '-';
            }
            $result[$field] = $value;
            if (in_array($field, ['place', 'division_place', 'athlete_age'], true)) {
                $pattern = $field === 'athlete_age' ? '/^\d+$/D' : '/^\d+(?:st|nd|rd|th)?$/iD';
                if (!preg_match($pattern, $value) || (int) $value < 1) {
                    throw $this->invalid_row($number);
                }
                $result[$field] = (int) $value;
            } elseif ($field === 'distance_covered_m') {
                if (!preg_match('/^(?:\d{1,7}|\d{1,3}(?:,\d{3})+)$/D', $value) || (int) str_replace(',', '', $value) < 1) {
                    throw $this->invalid_row($number);
                }
                $result[$field] = (int) str_replace(',', '', $value);
            } elseif ($field === 'points') {
                if (!preg_match('/^(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d{1,2})?$/D', $value)) {
                    throw $this->invalid_row($number);
                }
                $result[$field] = (float) str_replace(',', '', $value);
            } elseif ($field === 'time_display') {
                if (preg_match('/^(?:(\d{1,7}):([0-5]\d)|(\d{1,8})):([0-5]\d)(?:\.\d+)?$/D', $value, $parts)) {
                    $result['time_seconds'] = (int) $parts[1] * 3600 + ((int) $parts[2] + (int) $parts[3]) * 60 + (int) $parts[4];
                } elseif (!in_array(strtoupper($value), ['DNF', 'DNS', 'DQ', 'DSQ', 'NT', 'NM', 'SCR', '-'], true)) {
                    throw $this->invalid_row($number);
                }
            }
        }
        if (!is_string($result['athlete_name'] ?? null)) {
            throw $this->invalid_row($number);
        }
        if (!isset($map['athlete_age']) && preg_match('/^(.+?)(?:,\s*|\s+)(\d{1,3})$/D', $result['athlete_name'], $parts)) {
            $result['athlete_name'] = trim($parts[1]);
            $result['athlete_age'] = (int) $parts[2];
        }
        if (($result['athlete_age'] ?? 1) < 1 || !ResultFields::valid_result($result)) {
            throw $this->invalid_row($number);
        }
        return $result;
    }

    /** @param array<string,mixed> $options */
    private function create_event(array $options, string $key): int {
        $title = is_string($options['event_name'] ?? null) ? sanitize_text_field($options['event_name']) : '';
        if ($title === '') {
            return 0;
        }
        $date = $options['event_date'] ?? '';
        if ($date !== '') {
            $parts = is_string($date) ? date_parse($date) : null;
            if (!$parts || $parts['error_count'] || $parts['warning_count'] || !$parts['year'] || !$parts['month'] || !$parts['day']) {
                return 0;
            }
        }
        $event_id = wp_insert_post([
            'post_type' => 'pausatf_event', 'post_title' => $title, 'post_status' => 'draft',
            'meta_input' => [
                '_pausatf_csv_creation' => $key,
                '_pausatf_csv_pending' => $key,
                '_pausatf_event_date' => $options['event_date'] ?? null,
                '_pausatf_event_location' => $options['event_location'] ?? null,
                '_pausatf_imported_at' => current_time('mysql'),
            ],
        ], true);
        if (!$event_id || is_wp_error($event_id)) {
            return 0;
        }
        if (!empty($options['event_type'])) {
            wp_set_object_terms($event_id, $options['event_type'], 'pausatf_event_type');
        }
        return $event_id;
    }

    /**
     * Get sample template for CSV import
     */
    public static function get_template(): string {
        $headers = ['Place', 'Name', 'Age', 'Sex', 'Division', 'Time', 'Points', 'Club', 'Bib'];

        $sample_data = [
            ['1', 'John Smith', '35', 'M', 'Open', '15:30', '100', 'West Valley TC', '101'],
            ['2', 'Jane Doe', '42', 'F', 'Masters 40+', '16:45', '90', 'Impala Racing', '102'],
            ['3', 'Bob Johnson', '55', 'M', 'Seniors 50+', '17:20', '80', 'Tamalpa Runners', '103'],
        ];

        $output = implode(',', $headers) . "\n";
        foreach ($sample_data as $row) {
            $output .= implode(',', $row) . "\n";
        }

        return $output;
    }
}
