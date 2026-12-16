<?php
/**
 * RunSignUp API Integration
 *
 * Imports one published result set from a RunSignup event.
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
 * RunSignUp API client and result importer
 */
class RunSignUpIntegration {
    private const API_BASE = 'https://api.runsignup.com/rest';
    private const PAGE_SIZE = 1000;

    private string $api_key;
    private string $api_secret;

    public function __construct() {
        $this->api_key = get_option('pausatf_runsignup_api_key', '');
        $this->api_secret = get_option('pausatf_runsignup_api_secret', '');
    }

    /**
     * Check if API is configured
     */
    public function is_configured(): bool {
        return !empty($this->api_key) && !empty($this->api_secret);
    }

    /**
     * Search for races
     *
     * @param array<string,mixed> $params Search parameters
     * @return array<mixed> Search results
     */
    public function search_races(array $params = []): array {
        $defaults = [
            'state' => 'CA',
            'distance_units' => 'K',
            'start_date' => date('Y-m-d'),
            'end_date' => (new \DateTimeImmutable('+1 year'))->format('Y-m-d'),
            'results_per_page' => 25,
        ];

        $params = array_merge($defaults, $params);

        $response = $this->api_request('races', $params);

        if (!is_array($response['races'] ?? null)) {
            return [];
        }

        return $response['races'];
    }

    /** @return array<string,mixed>|null */
    public function get_race(int $race_id): ?array {
        if ($race_id < 1) {
            return null;
        }
        $reply = $this->api_request("race/{$race_id}", ['future_events_only' => 'F']);
        if (!$reply || !self::matches($reply, 'race_id', $race_id)) {
            return null;
        }
        $race = $reply['race'] ?? null;
        return is_array($race) && self::id($race['race_id'] ?? null) === $race_id ? $race : null;
    }

    /** @return list<array<string,mixed>> */
    public function get_result_sets(int $race_id, int $event_id): array {
        if ($race_id < 1 || $event_id < 1) {
            return [];
        }
        $reply = $this->api_request("race/{$race_id}/results/get-result-sets", [
            'event_id' => $event_id, 'include_total_finishers' => 'T',
        ]);
        if (!$reply || !self::belongs_to($reply, $race_id, $event_id)) {
            return [];
        }
        $sets = $reply['individual_results_sets'] ?? null;
        return is_array($sets) && array_is_list($sets) ? $sets : [];
    }

    /**
     * Read one page. Multiple sets are separate leaderboards, not pages of one race.
     * @param array<string,mixed> $params
     * @return list<array<string,mixed>>
     */
    public function get_results(int $race_id, int $event_id = 0, array $params = []): array {
        if ($race_id < 1 || $event_id < 0) {
            return [];
        }
        if (!$event_id) {
            $event_id = isset($params['event_id']) ? self::id($params['event_id'])
                : self::id($this->select_event($race_id, [], $this->get_race($race_id))['event_id'] ?? null);
        }
        $set_id = self::id($params['individual_result_set_id'] ?? null);
        if (!$event_id || (array_key_exists('individual_result_set_id', $params) && !$set_id)) {
            return [];
        }
        $expected = $params['expected_finishers'] ?? null;
        unset($params['expected_finishers']);
        $params['event_id'] = $event_id;
        $params['results_per_page'] ??= self::PAGE_SIZE;
        $params['include_total_finishers'] = 'T';
        $params['supports_nb'] = 'T';
        $reply = $this->api_request("race/{$race_id}/results/get-results", $params);
        if (!$reply || !self::belongs_to($reply, $race_id, $event_id)) {
            return [];
        }
        $sets = $reply['individual_results_sets'] ?? null;
        if (!is_array($sets) || !array_is_list($sets) || count($sets) !== 1 || !is_array($sets[0])) {
            return [];
        }
        $set = $sets[0];
        $rows = $set['results'] ?? null;
        if (!self::publishable($set) || ($set_id && self::id($set['individual_result_set_id']) !== $set_id)
            || ($expected !== null && self::id($set['num_finishers'] ?? null) !== $expected)
            || !self::belongs_to($set, $race_id, $event_id)
            || !is_array($rows) || !array_is_list($rows)) {
            return [];
        }
        $selected = (int) $set['individual_result_set_id'];
        $page = self::id($params['page'] ?? 1);
        if (!$page || !self::matches($reply, 'individual_result_set_id', $selected)
            || !self::matches($reply, 'page', $page) || !self::matches($set, 'page', $page)) {
            return [];
        }
        foreach ($rows as $row) {
            if (!self::valid_row($row, $race_id, $event_id, $selected)) {
                return [];
            }
        }
        return $rows;
    }

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function import_race_results(int $race_id, array $options = []): array {
        if (!$this->is_configured()) {
            return ProviderRace::failure(__('Configure the RunSignup API first.', 'pausatf-results'));
        }
        $race = $this->get_race($race_id);
        $event = $this->select_event($race_id, $options, $race);
        $date = self::date($event['start_time'] ?? null);
        $address = $race['address'] ?? [];
        if (!$event || !$date || !self::belongs_to($event, $race_id, (int) $event['event_id'])
            || !is_string($race['name'] ?? null) || !is_string($event['name'] ?? '')
            || !is_array($address) || !is_string($address['city'] ?? '') || !is_string($address['state'] ?? '')) {
            return ProviderRace::failure(__('Choose one public RunSignup event with a valid start date.', 'pausatf-results'));
        }
        $event_id = (int) $event['event_id'];
        $set = self::select($this->get_result_sets($race_id, $event_id), 'individual_result_set_id', $options);
        $total = self::id($set['num_finishers'] ?? null);
        if (!$set || !self::publishable($set) || !$total || $total > 100000
            || !self::belongs_to($set, $race_id, $event_id)) {
            return ProviderRace::failure(__('Choose one final public result set with 1 to 100,000 finishers.', 'pausatf-results'));
        }

        $set_id = (int) $set['individual_result_set_id'];
        $results = [];
        for ($page = 1; count($results) < $total; ++$page) {
            $rows = $this->get_results($race_id, $event_id, [
                'individual_result_set_id' => $set_id, 'expected_finishers' => $total,
                'page' => $page, 'results_per_page' => self::PAGE_SIZE,
            ]);
            if (count($rows) !== min(self::PAGE_SIZE, $total - count($results))) {
                return ProviderRace::failure(__('RunSignup returned an incomplete or changed result set.', 'pausatf-results'));
            }
            foreach ($rows as $row) {
                if (!self::valid_row($row, $race_id, $event_id, $set_id)) {
                    return ProviderRace::failure(__('Check the identifiers in the RunSignup results.', 'pausatf-results'));
                }
                $results[] = $row;
            }
        }
        $name = trim($race['name']);
        $distance = trim($event['name'] ?? '');
        if ($name === '') {
            return ProviderRace::failure(__('Check the RunSignup race name.', 'pausatf-results'));
        }
        $details = [
            'name' => $distance === '' || $name === $distance ? $name : $name . ' - ' . $distance,
            'date' => $date->format('Y-m-d'),
            'location' => implode(', ', array_filter([$address['city'] ?? '', $address['state'] ?? ''])),
            'type' => $this->detect_event_type($race),
            'event_id' => (string) $event_id,
            'set_id' => (string) $set_id,
        ];
        $saved = ProviderRace::import('runsignup', (string) $race_id, $details, $results,
            fn(array $row, string $basis): array => $this->map_result($row, $basis, $date)
        );
        return $saved['success'] ? $saved + ['race_name' => $race['name'], 'source_id' => $race_id] : $saved;
    }

    private static function valid_row(mixed $row, int $race_id, int $event_id, int $set_id): bool {
        return is_array($row) && self::id($row['result_id'] ?? null) > 0 && self::belongs_to($row, $race_id, $event_id)
            && self::matches($row, 'individual_result_set_id', $set_id);
    }

    /** @param array<string,mixed> $data */
    private static function belongs_to(array $data, int $race_id, int $event_id): bool {
        return self::matches($data, 'race_id', $race_id) && self::matches($data, 'event_id', $event_id);
    }

    /** @param array<string,mixed> $data */
    private static function matches(array $data, string $field, int $expected): bool {
        return !array_key_exists($field, $data) || self::id($data[$field]) === $expected;
    }

    private static function id(mixed $value): int {
        if ((!is_int($value) && !is_string($value)) || (string) (int) $value !== (string) $value || (int) $value < 1) {
            return 0;
        }
        return (int) $value;
    }

    /**
     * @param array<string,mixed>|null $race
     * @param array<string,mixed> $options
     * @return array<string,mixed>|null
     */
    private function select_event(int $race_id, array $options, ?array $race): ?array {
        if ($race_id < 1 || self::id($race['race_id'] ?? null) !== $race_id
            || ($race['is_private_race'] ?? null) !== 'F' || ($race['is_draft_race'] ?? null) !== 'F') {
            return null;
        }
        return self::select($race['events'] ?? null, 'event_id', $options);
    }

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>|null
     */
    private static function select(mixed $items, string $field, array $options): ?array {
        if (!is_array($items) || !array_is_list($items)) {
            return null;
        }
        $requested = self::id($options[$field] ?? null);
        if (!$requested && (count($items) !== 1 || (array_key_exists($field, $options)
            && !in_array($options[$field], [0, '0'], true)))) {
            return null;
        }
        $selected = null;
        foreach ($items as $item) {
            if (!is_array($item) || !($id = self::id($item[$field] ?? null))) {
                return null;
            }
            if (!$requested || $id === $requested) {
                if ($selected !== null) {
                    return null;
                }
                $selected = $item;
            }
        }
        return $selected;
    }

    /** @param array<string,mixed> $set */
    private static function publishable(array $set): bool {
        return self::id($set['individual_result_set_id'] ?? null) > 0
            && ($set['public_results'] ?? null) === 'T' && ($set['preliminary_results'] ?? null) === 'F';
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>|null
     */
    private function api_request(string $endpoint, array $params = []): ?array {
        $headers = ['Accept' => 'application/json'];
        unset($params['api_key'], $params['api_secret'], $params['rsu_api_key'], $params['sp_api_key'], $params['rsu_api_reg']);
        if (defined('PAUSATF_RUNSIGNUP_V2') && PAUSATF_RUNSIGNUP_V2) {
            $params['rsu_api_key'] = $this->api_key;
            $headers['X-RSU-API-SECRET'] = $this->api_secret;
        } else {
            $params['api_key'] = $this->api_key;
            $params['api_secret'] = $this->api_secret;
        }
        if (defined('PAUSATF_RUNSIGNUP_API_REG') || defined('PAUSATF_RUNSIGNUP_API_REG_SECRET')) {
            if (!defined('PAUSATF_RUNSIGNUP_API_REG') || !defined('PAUSATF_RUNSIGNUP_API_REG_SECRET')
                || !PAUSATF_RUNSIGNUP_API_REG || !PAUSATF_RUNSIGNUP_API_REG_SECRET) {
                return null;
            }
            $params['rsu_api_reg'] = PAUSATF_RUNSIGNUP_API_REG;
            $headers['X-RSU-API-REG-SECRET'] = PAUSATF_RUNSIGNUP_API_REG_SECRET;
        }
        $params['format'] = 'json';
        $response = wp_remote_get(self::API_BASE . '/' . $endpoint . '?' . http_build_query($params), [
            'timeout' => 30, 'redirection' => 0, 'headers' => $headers,
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        $body = json_decode(wp_remote_retrieve_body($response), true, 64, JSON_BIGINT_AS_STRING);
        if (!is_array($body) || !empty($body['error']) || !empty($body['errors'])
            || (array_key_exists('success', $body) && !in_array($body['success'], [true, 1, '1', 'T', 'true'], true))) {
            return null;
        }
        return $body;
    }

    /** Parse the event's local calendar date without consulting the current year. */
    private static function date(mixed $value): ?\DateTimeImmutable {
        if (!is_string($value) || !preg_match(
            '/^(\d{1,2}\/\d{1,2}\/\d{4}|\d{4}-\d\d-\d\d)(?:[ T](?:[01]?\d|2[0-3]):[0-5]\d(?::[0-5]\d)?)?$/D',
            trim($value), $m
        )) {
            return null;
        }
        $format = str_contains($m[1], '/') ? '!n/j/Y' : '!Y-m-d';
        $date = \DateTimeImmutable::createFromFormat($format, $m[1], new \DateTimeZone('UTC'));
        return $date && !\DateTimeImmutable::getLastErrors() && $date->format('Y') !== '0000' ? $date : null;
    }

    private static function number(mixed $value): ?int {
        if ($value === null || $value === '') {
            return null;
        }
        if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value)) {
            throw new \InvalidArgumentException();
        }
        return (int) $value;
    }

    /** Resolve a single field across current and legacy records without losing a zero bib. */
    private static function identity(mixed $first, mixed $second, bool $bib = false): ?string {
        $value = null;
        foreach ([$first, $second] as $field) {
            if ($bib && is_int($field)) {
                $field = (string) $field;
            }
            if ($field === null || (is_string($field) && trim($field) === '')) {
                continue;
            }
            if (!is_string($field) || ($value !== null && $value !== trim($field))) {
                throw new \InvalidArgumentException();
            }
            $value = trim($field);
        }
        return $value;
    }

    /**
     * Profile age changes over time. Compare each supplied birth date and the
     * result age against the selected competition day.
     * @param array<string,mixed> $row
     * @param array<string,mixed> $user
     */
    private static function race_age(array $row, array $user, \DateTimeImmutable $date): ?int {
        $age = self::number($row['age'] ?? null);
        $birth = null;
        foreach ([$row['dob'] ?? '', $user['dob'] ?? ''] as $value) {
            if ($value === '') {
                continue;
            }
            $parsed = self::date($value);
            if (!$parsed || $parsed > $date || ($birth && $birth != $parsed)) {
                throw new \InvalidArgumentException();
            }
            $birth = $parsed;
        }
        if ($birth === null) {
            return $age;
        }
        $on_day = $birth->diff($date)->y;
        if ($age !== null && $on_day !== $age) {
            throw new \InvalidArgumentException();
        }
        return $on_day;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function map_result(array $row, string $basis, \DateTimeImmutable $date): array {
        $user = $row['user'] ?? [];
        $clock = $row['clock_time'] ?? '';
        $chip = $row['chip_time'] ?? '';
        if (!is_array($user) || (isset($row['user']) && array_is_list($user))
            || !is_string($clock) || !is_string($chip) || strlen($clock) > 20 || strlen($chip) > 20) {
            throw new \InvalidArgumentException();
        }
        $clock_code = strtoupper(trim($clock));
        $chip_code = strtoupper(trim($chip));
        $gun = $clock_code === 'NONE' ? null : ProviderRace::duration($clock);
        $net = $chip_code === 'NONE' ? null : ProviderRace::duration($chip);
        $clock_status = $gun === null && !in_array($clock_code, ['', 'NONE'], true);
        $chip_status = $net === null && !in_array($chip_code, ['', 'NONE'], true);
        if (($clock_code === '' && $chip_code === '') || ($clock_status && $net !== null)
            || ($chip_status && $gun !== null) || ($clock_status && $chip_status && $clock_code !== $chip_code)) {
            throw new \InvalidArgumentException();
        }
        [$seconds, $used] = PlacementTime::choose($gun, $net, $basis, $row);
        if ($seconds === null && ($gun !== null || $net !== null)) {
            throw new \InvalidArgumentException();
        }
        $display = $used === PlacementTime::NET || ($used === null && ($clock_code === '' || $chip_status)) ? $chip : $clock;
        $age = self::race_age($row, $user, $date);
        $first = self::identity($row['first_name'] ?? null, $user['first_name'] ?? null);
        $last = self::identity($row['last_name'] ?? null, $user['last_name'] ?? null);
        $division = $row['age_group'] ?? '';
        return [
            'athlete_name' => trim($first . ' ' . $last),
            'athlete_age' => $age,
            'sex' => self::identity($row['gender'] ?? null, $user['gender'] ?? null),
            'bib' => self::identity($row['bib'] ?? null, $row['bib_num'] ?? null, true),
            'place' => self::number($row['place'] ?? null) ?? 0,
            'division' => $division === '' && $age ? $this->age_to_division($age) : ($division === '' ? null : $division),
            'division_place' => self::number($row['age_group_place'] ?? null) ?? 0,
            'time_seconds' => PlacementTime::official_seconds($seconds),
            'time_display' => $display,
            'club' => $row['team_name'] ?? null,
            'pace' => $row['pace'] ?? null,
        ];
    }

    /**
     * @param array<string,mixed> $race
     */
    private function detect_event_type(array $race): string {
        $name = strtolower($race['name'] ?? '');

        if (strpos($name, 'cross country') !== false || strpos($name, 'xc') !== false) {
            return 'Cross Country';
        }

        if (strpos($name, 'trail') !== false || strpos($name, 'ultra') !== false) {
            return 'Mountain/Ultra/Trail';
        }

        if (strpos($name, 'track') !== false) {
            return 'Track & Field';
        }

        if (strpos($name, 'walk') !== false) {
            return 'Race Walk';
        }

        return 'Road Race';
    }

    /**
     * Convert age to division
     */
    private function age_to_division(int $age): string {
        if ($age < 40) return 'Open';
        if ($age < 50) return 'Masters 40+';
        if ($age < 60) return 'Seniors 50+';
        if ($age < 70) return 'Super-Seniors 60+';
        return 'Veterans 70+';
    }

    /**
     * Register settings
     */
    public static function register_settings(): void {
        register_setting('pausatf_results', 'pausatf_runsignup_api_key');
        register_setting('pausatf_results', 'pausatf_runsignup_api_secret');
    }
}

// Register settings on admin init
add_action('admin_init', [RunSignUpIntegration::class, 'register_settings']);
