<?php
/**
 * Hy-Tek Meet Manager Importer
 *
 * Imports results from Hy-Tek Meet Manager exports (HY3, CL2, ZIP formats)
 *
 * @package PAUSATF\Results\Integrations
 */

namespace PAUSATF\Results\Integrations;

use PAUSATF\Results\Parsers\ParsedResults;
use PAUSATF\Results\ResultFields;
use PAUSATF\Results\Storage\ResultsRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Imports results from Hy-Tek Meet Manager
 */
class HyTekImporter {
    /**
     * Event codes mapping
     */
    private const EVENT_CODES = [
        '1' => '50 Free',
        '2' => '100 Free',
        '3' => '200 Free',
        '4' => '400 Free',
        '5' => '800 Free',
        '6' => '1500 Free',
        // Track events
        '101' => '100m',
        '102' => '200m',
        '103' => '400m',
        '104' => '800m',
        '105' => '1500m',
        '106' => '1 Mile',
        '107' => '3000m',
        '108' => '5000m',
        '109' => '10000m',
        // Field events
        '201' => 'Long Jump',
        '202' => 'Triple Jump',
        '203' => 'High Jump',
        '204' => 'Pole Vault',
        '205' => 'Shot Put',
        '206' => 'Discus',
        '207' => 'Javelin',
        '208' => 'Hammer',
    ];

    /** @var array<string,mixed> */
    private array $meet_info = [];
    /** @var array<array-key,array<string,string>> */
    private array $teams = [];
    /** @var array<array-key,array<string,mixed>> */
    private array $athletes = [];
    /** @var list<array<string,mixed>> */
    private array $results = [];

    private const MAX_BYTES = 10 * 1024 * 1024;
    // Fixed-width records expand into several arrays during validation and storage.
    private const MAX_RECORDS = 20000;

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function import(string $file_path, array $options = []): array {
        $id = $options['event_id'] ?? 0;
        if ((!is_int($id) && !is_string($id)) || filter_var($id, FILTER_VALIDATE_INT) === false || (int) $id < 0) {
            return ['success' => false, 'error' => __('Check the selected event.', 'pausatf-results')];
        }
        $event_id = (int) $id;
        $zip = ($options['extension'] ?? strtolower(pathinfo($file_path, PATHINFO_EXTENSION))) === 'zip';
        $meets = [];
        $budget = self::MAX_RECORDS;
        try {
            foreach ($this->contents($file_path, $zip) as $content) {
                $meets[] = $this->parse_meet($content, $budget);
            }
            if (!$meets) {
                throw new \UnexpectedValueException();
            }
        } catch (\RuntimeException) {
            return ['success' => false, 'error' => __('Check the Hy-Tek records. Use individual results only, up to 20,000 team, athlete and result records and 10 MB uncompressed.', 'pausatf-results')];
        }

        $repo = new ResultsRepository();
        $count = 0;
        if ($event_id > 0) {
            // One selected event gets one transaction, even for a multi-file ZIP.
            $rows = array_merge(...array_column($meets, 'rows'));
            $saved = $repo->store_upload($event_id, $rows, ($options['replace'] ?? false) === true, 'hytek',
                $options['director_id'] ?? null);
            if (is_wp_error($saved)) {
                return ['success' => false, 'error' => $saved->get_error_message()];
            }
            $count = count($rows);
        } else {
            // Standalone imports historically created one calendar event per meet.
            foreach ($meets as $meet) {
                $parsed = new ParsedResults();
                $parsed->results = $meet['rows'];
                $parsed->metadata['source'] = 'hytek';
                $saved = $repo->replace_event_results(
                    $this->event_post($meet['info'], $options), $parsed, static function (int $event): void {}
                );
                if (is_wp_error($saved)) {
                    return ['success' => false, 'error' => $saved->get_error_message(), 'imported' => $count];
                }
                $event_id = $saved;
                $count += count($meet['rows']);
            }
        }
        $result = ['success' => true, 'imported' => $count];
        if ($zip) {
            return $result + ['files_processed' => count($meets)];
        }
        return $result + [
            'event_id' => $event_id, 'meet_info' => $this->meet_info,
            'teams_found' => count($this->teams), 'athletes_found' => count($this->athletes),
        ];
    }

    /** @return \Generator<int,string> */
    private function contents(string $path, bool $archive): \Generator {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException();
        }
        if (!$archive) {
            $content = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
            if ($content === false || strlen($content) > self::MAX_BYTES) {
                throw new \RuntimeException();
            }
            yield $content;
            return;
        }
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException();
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException();
        }
        try {
            $remaining = self::MAX_BYTES;
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $meta = $zip->statIndex($i);
                if (!$meta) {
                    throw new \RuntimeException();
                }
                if (!in_array(strtolower(pathinfo($meta['name'], PATHINFO_EXTENSION)), ['hy3', 'cl2', 'hyv'], true)) {
                    continue;
                }
                if ($meta['size'] < 1 || $meta['size'] > $remaining) {
                    throw new \RuntimeException();
                }
                $content = $zip->getFromIndex($i, $meta['size'] + 1);
                if ($content === false || strlen($content) !== $meta['size']
                    || sprintf('%u', crc32($content)) !== sprintf('%u', $meta['crc'])) {
                    throw new \RuntimeException();
                }
                $remaining -= strlen($content);
                yield $content;
            }
        } finally {
            $zip->close();
        }
    }

    /** @return array{info:array<string,mixed>,rows:non-empty-list<array<string,mixed>>} */
    private function parse_meet(string $content, int &$budget): array {
        $this->meet_info = $this->teams = $this->athletes = $this->results = [];
        if (str_contains($content, "\0")) {
            throw new \UnexpectedValueException();
        }
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        $line = strtok($content, "\r\n");
        while ($line !== false) {
            // As in the original reader, measure offsets from the record type.
            $line = ltrim($line);
            if (in_array(substr($line, 0, 2), ['C1', 'D1', 'D3'], true) && --$budget < 0) {
                throw new \UnexpectedValueException();
            }
            $this->parse_line($line);
            $line = strtok("\r\n");
        }
        $rows = $seen = [];
        foreach ($this->results as $result) {
            $athlete = $this->athletes[$result['athlete_id']] ?? null;
            if (!$athlete) {
                throw new \UnexpectedValueException();
            }
            $team = $this->teams[$athlete['team_code']] ?? null;
            $row = $result + [
                'athlete_name' => trim($athlete['first_name'] . ' ' . $athlete['last_name']),
                'athlete_age' => $athlete['age'] ?: null,
                'time_seconds' => $result['time'],
                'club' => $team['name'] ?? null,
                'division' => $this->determine_division($athlete),
                'sex' => $athlete['gender'],
            ];
            $encoded = json_encode($row);
            if (!ResultFields::valid_result($row) || $encoded === false) {
                throw new \UnexpectedValueException();
            }
            // Validate each meet before standalone imports create any posts.
            $key = hash('sha256', $encoded);
            if (isset($seen[$key])) {
                throw new \UnexpectedValueException();
            }
            $seen[$key] = true;
            $rows[] = $row;
        }
        if (!$rows) {
            throw new \UnexpectedValueException();
        }
        return ['rows' => $rows, 'info' => $this->meet_info];
    }

    /**
     * Parse a single Hy-Tek line
     */
    private function parse_line(string $line): void {
        $record_type = substr($line, 0, 2);

        switch ($record_type) {
            case 'E2':
                // Never publish an incomplete meet by silently dropping relay results.
                throw new \UnexpectedValueException();
            case 'B1':
                $this->parse_meet_info($line);
                break;
            case 'C1':
                $this->parse_team($line);
                break;
            case 'D1':
                $this->parse_athlete($line);
                break;
            case 'D3':
                $this->parse_result($line);
                break;
        }
    }

    /**
     * Parse meet info record (B1)
     */
    private function parse_meet_info(string $line): void {
        // B1 format: B1<meet_name><facility><start_date><end_date>...
        $this->meet_info = [
            'name' => $this->extract_field($line, 2, 30),
            'facility' => $this->extract_field($line, 32, 30),
            'city' => $this->extract_field($line, 62, 20),
            'state' => $this->extract_field($line, 82, 2),
            'start_date' => $this->parse_hytek_date($this->extract_field($line, 84, 8)),
            'end_date' => $this->parse_hytek_date($this->extract_field($line, 92, 8)),
        ];
    }

    /**
     * Parse team record (C1)
     */
    private function parse_team(string $line): void {
        $team_code = $this->extract_field($line, 2, 6);
        $team_name = $this->extract_field($line, 8, 30);

        $this->teams[$team_code] = [
            'code' => $team_code,
            'name' => $team_name,
            'short_name' => $this->extract_field($line, 38, 16),
        ];
    }

    /**
     * Parse athlete record (D1)
     */
    private function parse_athlete(string $line): void {
        $athlete_id = $this->extract_field($line, 2, 12);

        if ($athlete_id === '' || isset($this->athletes[$athlete_id])
            || !preg_match('/^\d{0,3}$/D', $this->extract_field($line, 69, 3))) {
            throw new \UnexpectedValueException();
        }
        $this->athletes[$athlete_id] = [
            'id' => $athlete_id,
            'last_name' => $this->extract_field($line, 14, 20),
            'first_name' => $this->extract_field($line, 34, 20),
            'team_code' => $this->extract_field($line, 54, 6),
            'gender' => $this->extract_field($line, 60, 1),
            'birth_date' => $this->parse_hytek_date($this->extract_field($line, 61, 8)),
            'age' => (int) $this->extract_field($line, 69, 3),
        ];
    }

    /**
     * Parse result record (D3)
     */
    private function parse_result(string $line): void {
        $athlete_id = $this->extract_field($line, 2, 12);
        $event_code = $this->extract_field($line, 14, 4);

        $display = $this->extract_field($line, 18, 8);
        $seconds = $this->parse_hytek_time($display);
        if ($athlete_id === '' || $event_code === '' || $display === ''
            || ($seconds === null && !preg_match('/^(?:\d+(?:\.\d+)?[mMyYsS]?|\d+[-\x27]\d+(?:\.\d+)?"?|DNS|DNF|DQ|DSQ|NT|NM|NH|SCR|FOUL)$/iD', $display))
            || !preg_match('/^\d*$/D', $this->extract_field($line, 26, 4))
            || !preg_match('/^\d*$/D', $this->extract_field($line, 30, 2))
            || !preg_match('/^\d*$/D', $this->extract_field($line, 32, 2))
            || !preg_match('/^(?:\d+(?:\.\d{1,2})?)?$/D', $this->extract_field($line, 34, 6))) {
            throw new \UnexpectedValueException();
        }
        $this->results[] = [
            'athlete_id' => $athlete_id,
            'event_code' => $event_code,
            'event_name' => self::EVENT_CODES[$event_code] ?? 'Unknown',
            'time' => $seconds,
            'time_display' => $display,
            'place' => (int) $this->extract_field($line, 26, 4),
            'heat' => (int) $this->extract_field($line, 30, 2),
            'lane' => (int) $this->extract_field($line, 32, 2),
            'points' => (float) $this->extract_field($line, 34, 6),
        ];
    }

    /**
     * Extract field from fixed-width line
     */
    private function extract_field(string $line, int $start, int $length): string {
        return trim(substr($line, $start, $length));
    }

    /**
     * Parse Hy-Tek date format (MMDDYYYY)
     */
    private function parse_hytek_date(string $date): ?string {
        if (strlen($date) !== 8) {
            return null;
        }

        $month = substr($date, 0, 2);
        $day = substr($date, 2, 2);
        $year = substr($date, 4, 4);

        if (!ctype_digit($date) || !checkdate((int) $month, (int) $day, (int) $year)) {
            return null;
        }
        return "{$year}-{$month}-{$day}";
    }

    /**
     * Parse Hy-Tek time format
     */
    private function parse_hytek_time(string $time): ?int {
        $time = trim($time);

        // Format: MM:SS.ss or HH:MM:SS.ss
        if (preg_match('/^(\d+):([0-5]\d)(?:\.\d+)?$/D', $time, $m)) {
            return ((int) $m[1] * 60) + (int) $m[2];
        }

        if (preg_match('/^(\d+):([0-5]\d):([0-5]\d)(?:\.\d+)?$/D', $time, $m)) {
            return ((int) $m[1] * 3600) + ((int) $m[2] * 60) + (int) $m[3];
        }

        return null;
    }

    /**
     * @param array<string,mixed> $info
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function event_post(array $info, array $options): array {
        return [
            'post_type' => 'pausatf_event',
            'post_title' => $info['name'] ?? $options['event_name'] ?? __('Imported Meet', 'pausatf-results'),
            'post_status' => 'publish',
            'meta_input' => [
                '_pausatf_event_date' => $info['start_date'] ?? null,
                '_pausatf_event_location' => trim(($info['city'] ?? '') . ', ' . ($info['state'] ?? '')),
                '_pausatf_facility' => $info['facility'] ?? '',
                '_pausatf_import_source' => 'hytek',
                '_pausatf_imported_at' => current_time('mysql'),
            ],
        ];
    }

    /**
     * @param array<string,mixed>|null $athlete
     */
    private function determine_division(?array $athlete): string {
        if (!$athlete) {
            return 'Open';
        }

        $age = $athlete['age'] ?? 0;

        if ($age < 40) {
            return 'Open';
        } elseif ($age < 50) {
            return 'Masters 40+';
        } elseif ($age < 60) {
            return 'Seniors 50+';
        } elseif ($age < 70) {
            return 'Super-Seniors 60+';
        } else {
            return 'Veterans 70+';
        }
    }

    /**
     * @return list<string>
     */
    public static function get_supported_extensions(): array {
        return ['hy3', 'cl2', 'hyv', 'zip'];
    }
}
