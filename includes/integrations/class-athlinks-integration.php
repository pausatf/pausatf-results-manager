<?php
/**
 * Athlinks API Integration
 *
 * Syncs athlete race history from Athlinks
 *
 * @package PAUSATF\Results\Integrations
 */

namespace PAUSATF\Results\Integrations;

use PAUSATF\Results\ProviderRace;
use PAUSATF\Results\ResultFields;
use PAUSATF\Results\PlacementTime;
use PAUSATF\Results\Storage\ResultsRepository;

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__) . '/class-provider-race.php';

/**
 * Athlinks API client and result syncer
 */
class AthlinksIntegration {
    private const API_BASE = 'https://api.athlinks.com/v1';

    private string $api_key;

    public function __construct() {
        $this->api_key = get_option('pausatf_athlinks_api_key', '');
    }

    /**
     * Check if API is configured
     */
    public function is_configured(): bool {
        return !empty($this->api_key);
    }

    /**
     * Search for athlete by name
     *
     * @param string $first_name First name
     * @param string $last_name Last name
     * @param array<string,mixed> $filters Optional filters (city, state)
     * @return array<mixed> Matching athletes
     */
    public function search_athlete(string $first_name, string $last_name, array $filters = []): array {
        $params = [
            'firstName' => $first_name,
            'lastName' => $last_name,
        ];

        if (!empty($filters['city'])) {
            $params['city'] = $filters['city'];
        }
        if (!empty($filters['state'])) {
            $params['state'] = $filters['state'];
        }

        $response = $this->api_request('athletes/search', $params);

        return is_array($response['athletes'] ?? null) ? $response['athletes'] : [];
    }

    /**
     * Get athlete profile
     *
     * @param int $athlinks_id Athlinks athlete ID
     * @return array<string,mixed>|null Athlete profile
     */
    public function get_athlete(int $athlinks_id): ?array {
        if ($athlinks_id <= 0) {
            return null;
        }
        $profile = $this->api_request("athletes/{$athlinks_id}")['athlete'] ?? null;
        if (!is_array($profile) || (!isset($profile['athleteId']) && !isset($profile['id']))) {
            return null;
        }
        foreach (['athleteId', 'id'] as $key) {
            if (array_key_exists($key, $profile) && self::number($profile[$key]) !== $athlinks_id) {
                return null;
            }
        }
        return $profile;
    }

    /** @var array<string,mixed>|null Pagination fields from the most recent request. */
    private ?array $page_info = [];

    /**
     * @param array<string,mixed> $params Query parameters for one provider page.
     * @return list<array<string,mixed>>
     */
    public function get_athlete_results(int $athlinks_id, array $params = []): array {
        $this->page_info = null;
        $params += ['limit' => 100, 'offset' => 0];
        if ($athlinks_id <= 0 || !self::number($params['limit']) || self::number($params['offset']) === null) {
            return [];
        }
        $response = $this->api_request("athletes/{$athlinks_id}/results", $params);
        $rows = $response['results'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > (int) $params['limit']
            || (isset($response['offset']) && self::number($response['offset']) !== (int) $params['offset'])
            || (isset($response['athleteId']) && self::number($response['athleteId']) !== $athlinks_id)) {
            return [];
        }
        foreach ($rows as $row) {
            if (!is_array($row) || !self::number($row['resultId'] ?? null) || !self::number($row['raceId'] ?? null)
                || (isset($row['athleteId']) && self::number($row['athleteId']) !== $athlinks_id)) {
                return [];
            }
        }
        unset($response['results']);
        $this->page_info = $response;
        return $rows;
    }

    /**
     * @return list<array<string,mixed>>|null Null means the history was incomplete.
     */
    private function history(int $athlinks_id): ?array {
        $all = $seen = [];
        $total = null;
        $promised = false;
        $pages = null;
        for ($offset = 0; $offset < 100000; $offset += 100) {
            $rows = $this->get_athlete_results($athlinks_id, ['limit' => 100, 'offset' => $offset]);
            $page = $this->page_info;
            $this->page_info = [];
            if ($page === null || !array_is_list($rows) || count($rows) > 100 || (!$rows && $promised)) {
                return null;
            }
            if (array_key_exists('total', $page)) {
                $size = self::number($page['total']);
                if ($size === null || $size > 100000 || ($total !== null && $total !== $size)) {
                    return null;
                }
                $total = $size;
            }
            foreach ($rows as $row) {
                $id = self::number($row['resultId'] ?? null);
                if (!$id || isset($seen[$id])) {
                    return null;
                }
                $seen[$id] = true;
                $all[] = $row;
            }
            $more = null;
            foreach (['hasMore', 'has_more'] as $key) {
                if (!array_key_exists($key, $page)) {
                    continue;
                }
                if (!in_array($page[$key], [true, false, 1, 0, '1', '0'], true)
                    || ($more !== null && $more !== (bool) $page[$key])) {
                    return null;
                }
                $more = (bool) $page[$key];
            }
            $current = intdiv($offset, 100) + 1;
            foreach (['totalPages', 'total_pages'] as $key) {
                if (array_key_exists($key, $page)) {
                    $count = self::number($page[$key]);
                    if ($count === null || ($count < $current && ($all || $current > 1)) || $count > 1000
                        || ($pages !== null && $count !== $pages)) {
                        return null;
                    }
                    $pages = $count;
                }
            }
            $promised = (bool) $more || !empty($page['next']) || ($pages !== null && $current < $pages);
            foreach (['nextOffset', 'next_offset'] as $key) {
                if (isset($page[$key])) {
                    if (self::number($page[$key]) !== $offset + 100) {
                        return null;
                    }
                    $promised = true;
                }
            }
            if (count($rows) < 100 || ($total !== null && count($all) >= $total)
                || ($pages !== null && $current >= $pages) || $more === false) {
                return !$promised && ($total === null || count($all) === $total) ? $all : null;
            }
        }
        return null;
    }

    /**
     * Validate every page before starting the first race. Each committed event
     * remains independently retryable if storage fails on a later one.
     * @return array<string,mixed>
     */
    public function sync_athlete_results(int $athlete_id, int $athlinks_id): array {
        if (!$this->is_configured() || $athlete_id <= 0 || $athlinks_id <= 0) {
            return ProviderRace::failure(__('Check the Athlinks configuration and athlete IDs.', 'pausatf-results'));
        }
        return $this->with_link_lock($athlete_id, $athlinks_id, function (string $name) use ($athlete_id, $athlinks_id): array {
            $results = $this->history($athlinks_id);
            if ($results === null) {
                return ProviderRace::failure(__('The Athlinks history is incomplete. Check the feed before retrying.', 'pausatf-results'));
            }
            if (!$results) {
                return ['success' => true, 'imported' => 0, 'skipped' => 0, 'total' => 0,
                    'message' => __('No results found.', 'pausatf-results')];
            }

            $groups = $races = [];
            foreach ($results as $i => $row) {
                try {
                    $race = self::number($row['raceId'] ?? null);
                    if (!$race || (isset($row['athleteId']) && self::number($row['athleteId']) !== $athlinks_id)) {
                        throw new \InvalidArgumentException();
                    }
                    $event = self::event($row) + ['local_athlete' => (string) $athlete_id, 'profile' => (string) $athlinks_id];
                    if (isset($groups[$race]) && $groups[$race]['event'] !== $event) {
                        throw new \InvalidArgumentException();
                    }
                    // Keep the three keys used by earlier versions. Preserve the
                    // competition fields without copying unrelated profile data.
                    $source = [
                        'athlinks_result_id' => (int) $row['resultId'],
                        'athlinks_race_id' => $race,
                        'source' => 'athlinks',
                        'athlinks_athlete_id' => $athlinks_id,
                        'result' => array_intersect_key($row, array_flip([
                            'gunTime', 'chipTime', 'gunTimeFormatted', 'chipTimeFormatted', 'paceFormatted',
                            'gender', 'overallPlace', 'divisionName', 'divisionPlace', 'bib', 'raceDate',
                            'resultId', 'raceId', 'raceName', 'distance', 'city', 'state',
                        ])),
                    ];
                    if (!ResultFields::valid_result($this->map_result($row, $name, PlacementTime::GUN))
                        || strlen(json_encode($source, JSON_THROW_ON_ERROR, 64)) > 65535) {
                        throw new \InvalidArgumentException();
                    }
                    $races[$source['athlinks_result_id']] = $race;
                    $groups[$race]['event'] = $event;
                    $groups[$race]['rows'][] = $source;
                    // Placement filters receive the original result, including
                    // wave and athlete fields that do not belong in raw_data.
                    $groups[$race]['context'][$source['athlinks_result_id']] = $row;
                } catch (\InvalidArgumentException | \JsonException) {
                    return ProviderRace::failure(sprintf(
                        /* translators: %d is a one-based result number. */
                        __('Check Athlinks result %d before syncing this history.', 'pausatf-results'), $i + 1
                    ));
                }
            }
            $summary = ['imported' => 0, 'skipped' => 0, 'total' => count($results)];
            unset($results);
            // Legacy result IDs have no unique index. Serialize the local
            // check and write across profiles, after all HTTP requests finish.
            $lock = 'pausatf_athlinks_history_write';
            if (!add_option($lock, '1', '', false)) {
                return $summary + ProviderRace::failure(__('Another Athlinks import is running.', 'pausatf-results'));
            }
            try {
                // A later race may fail after an earlier publication. Reserve the
                // athlete link first and only stamp a fully completed history.
                if (!(new ResultsRepository())->compatible_athlinks_history($athlete_id, $athlinks_id, $races)
                    || !$this->save_link($athlete_id, $athlinks_id)) {
                    return $summary + ProviderRace::failure(__('Check the athlete link and existing Athlinks history.', 'pausatf-results'));
                }
                foreach ($groups as $race => $group) {
                    if ($this->linked_name($athlete_id, $athlinks_id, true) !== $name) {
                        return $summary + ProviderRace::failure(__('Check the saved Athlinks profile link.', 'pausatf-results'));
                    }
                    $map = fn(array $source, string $basis): array => $this->map_result(
                        $group['context'][$source['athlinks_result_id']], $name, $basis
                    );
                    $answer = ProviderRace::import('athlinks', (string) $race, $group['event'], $group['rows'], $map);
                    if (!$answer['success']) {
                        return $summary + $answer;
                    }
                    $summary['imported'] += $answer['imported'];
                    $summary['skipped'] += count($group['rows']) - $answer['imported'];
                }
                $time = current_time('mysql');
                if ($this->linked_name($athlete_id, $athlinks_id, true) !== $name) {
                    return $summary + ProviderRace::failure(__('Check the saved Athlinks profile link.', 'pausatf-results'));
                }
                update_post_meta($athlete_id, '_pausatf_athlinks_synced', $time);
                if (get_post_meta($athlete_id, '_pausatf_athlinks_synced', true) !== $time) {
                    return $summary + ProviderRace::failure(__('Check the saved Athlinks sync time.', 'pausatf-results'));
                }
                return ['success' => true] + $summary;
            } finally {
                delete_option($lock);
            }
        });
    }

    private static function number(mixed $value): ?int {
        if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value)
            || (string) (int) $value !== (string) $value) {
            return null;
        }
        return (int) $value;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,string>
     */
    private static function event(array $row): array {
        $name = $row['raceName'] ?? __('Athlinks Race', 'pausatf-results');
        $date = $row['raceDate'] ?? '';
        $distance = $row['distance'] ?? '';
        if (!is_string($name) || sanitize_text_field($name) === '' || !is_string($date)
            || !is_string($row['city'] ?? '') || !is_string($row['state'] ?? '')
            || (!is_string($distance) && !is_int($distance) && !is_float($distance))
            || (is_numeric($distance) && (float) $distance < 0) || str_starts_with(trim((string) $distance), '-')) {
            throw new \InvalidArgumentException();
        }
        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/D', $date, $parts)) {
            $date = sprintf('%04d-%02d-%02d', $parts[3], $parts[1], $parts[2]);
        }
        if ($date !== '') {
            if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)(?:[T ](?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d+)?)?(?:Z|[+-](?:0\d|1[0-4]):?[0-5]\d)?)?$/D', $date, $m)
                || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw new \InvalidArgumentException();
            }
            $date = substr($date, 0, 10);
        }
        return ['name' => $name, 'date' => $date, 'distance' => (string) $distance,
            'location' => implode(', ', array_filter([$row['city'] ?? '', $row['state'] ?? '']))];
    }

    /**
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function map_result(array $result, string $name, string $basis): array {
        $numbers = [];
        foreach (['overallPlace', 'divisionPlace', 'gunTime', 'chipTime'] as $field) {
            $value = $result[$field] ?? null;
            $numbers[$field] = self::number($value);
            if ($value !== null && $value !== '' && $numbers[$field] === null) {
                throw new \InvalidArgumentException();
            }
        }
        $status = '';
        foreach (['gunTime', 'chipTime'] as $field) {
            $key = $field . 'Formatted';
            $display = $result[$key] ?? '';
            if (!is_string($display) || strlen($display) > 20) {
                throw new \InvalidArgumentException();
            }
            $display = trim($display);
            if ($display === '') {
                continue;
            }
            $elapsed = ProviderRace::duration($display);
            if ($elapsed === null) {
                if ($status !== '' && $status !== strtoupper($display)) {
                    throw new \InvalidArgumentException();
                }
                $status = strtoupper($display);
            } elseif (!$numbers[$field] || abs($elapsed - $numbers[$field] / 1000) >= 1) {
                throw new \InvalidArgumentException();
            }
        }
        [$seconds, $used] = PlacementTime::choose(
            ($numbers['gunTime'] ?? 0) / 1000, ($numbers['chipTime'] ?? 0) / 1000, $basis, $result
        );
        if (($status === '' && !$seconds)
            || ($status !== '' && ($seconds || $numbers['overallPlace'] || $numbers['divisionPlace']))
            || max($numbers['gunTime'] ?? 0, $numbers['chipTime'] ?? 0) > 4294967295000) {
            throw new \InvalidArgumentException();
        }
        $bib = $result['bib'] ?? null;
        return [
            'athlete_name' => $name,
            'bib' => is_int($bib) ? (string) $bib : $bib,
            'sex' => $result['gender'] ?? null,
            'place' => $numbers['overallPlace'],
            'division' => $result['divisionName'] ?? null,
            'division_place' => $numbers['divisionPlace'],
            'time_seconds' => PlacementTime::official_seconds($seconds),
            'time_display' => $status !== '' ? $status
                : ($used === PlacementTime::NET ? ($result['chipTimeFormatted'] ?? '') : ($result['gunTimeFormatted'] ?? '')),
            'pace' => $result['paceFormatted'] ?? null,
        ];
    }

    /**
     * @param callable(string):array<string,mixed> $work
     * @return array<string,mixed>
     */
    private function with_link_lock(int $local, int $remote, callable $work): array {
        $error = ProviderRace::failure(__('Check the athlete and existing Athlinks links before continuing.', 'pausatf-results'));
        $locks = [];
        try {
            foreach (['local' => $local, 'profile' => $remote] as $kind => $id) {
                $key = "pausatf_athlinks_{$kind}_{$id}";
                if (!add_option($key, '1', '', false)) {
                    return $error;
                }
                $locks[] = $key;
            }
            $name = $this->linked_name($local, $remote);
            return $name === null ? $error : $work($name);
        } finally {
            foreach ($locks as $key) {
                delete_option($key);
            }
        }
    }

    private function linked_name(int $local, int $remote, bool $required = false): ?string {
        global $wpdb;
        // Other requests may have withdrawn or unlinked this athlete since
        // the profile fetch or the previous race in a long-running import.
        wp_cache_delete($local, 'posts');
        wp_cache_delete($local, 'post_meta');
        $post = get_post($local);
        if (!is_object($post) || $post->post_type !== 'pausatf_athlete' || $post->post_status !== 'publish'
            || sanitize_text_field($post->post_title) === '') {
            return null;
        }
        $ids = get_posts([
            'post_type' => 'pausatf_athlete', 'post_status' => array_values(get_post_stati()),
            'meta_key' => '_pausatf_athlinks_id', 'meta_value' => (string) $remote,
            'fields' => 'ids', 'posts_per_page' => 2, 'cache_results' => false,
        ]);
        if (!empty($wpdb->last_error) || (($required || $ids) && array_map('intval', $ids) !== [$local])) {
            return null;
        }
        $current = get_post_meta($local, '_pausatf_athlinks_id', false);
        if (!empty($wpdb->last_error) || (($required || $current !== []) && $current !== [(string) $remote])) {
            return null;
        }
        return $post->post_title;
    }

    private function save_link(int $local, int $remote): bool {
        if ($this->linked_name($local, $remote) === null) {
            return false;
        }
        update_post_meta($local, '_pausatf_athlinks_id', (string) $remote);
        return get_post_meta($local, '_pausatf_athlinks_id', false) === [(string) $remote];
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>|null
     */
    private function api_request(string $endpoint, array $params = []): ?array {
        $url = self::API_BASE . '/' . $endpoint;

        $headers = [
            'Authorization' => 'Bearer ' . $this->api_key,
            'Accept' => 'application/json',
        ];

        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }

        $response = wp_remote_get($url, [
            'timeout' => 30, 'redirection' => 0,
            'headers' => $headers,
        ]);

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        $body = wp_remote_retrieve_body($response);
        // Associative decoding would silently turn an object keyed by sequential
        // numbers into a list and an empty object into a successful empty feed.
        $envelope = json_decode($body, false, 64, JSON_BIGINT_AS_STRING);
        if (!is_object($envelope) || (property_exists($envelope, 'results') && !is_array($envelope->results))) {
            return null;
        }
        unset($envelope);
        $data = json_decode($body, true, 64, JSON_BIGINT_AS_STRING);
        return is_array($data) && empty($data['error']) && empty($data['errors'])
            && (!array_key_exists('success', $data) || in_array($data['success'], [true, 1, '1'], true)) ? $data : null;
    }

    /**
     * Register settings
     */
    public static function register_settings(): void {
        register_setting('pausatf_results', 'pausatf_athlinks_api_key');
    }

    /**
     * Link athlete to Athlinks profile
     */
    public function link_athlete(int $athlete_id, int $athlinks_id): bool {
        if (!$this->is_configured() || $athlete_id <= 0 || $athlinks_id <= 0) {
            return false;
        }
        $saved = $this->with_link_lock($athlete_id, $athlinks_id, function () use ($athlete_id, $athlinks_id): array {
            $profile = $this->get_athlete($athlinks_id);
            $json = $profile ? json_encode($profile) : false;
            if (!$json || !$this->save_link($athlete_id, $athlinks_id)) {
                return ['success' => false];
            }
            update_post_meta($athlete_id, '_pausatf_athlinks_profile', wp_slash($json));
            return ['success' => get_post_meta($athlete_id, '_pausatf_athlinks_profile', true) === $json];
        });
        return $saved['success'];
    }

    /**
     * Get linked Athlinks ID for athlete
     */
    public function get_linked_athlinks_id(int $athlete_id): ?int {
        $id = get_post_meta($athlete_id, '_pausatf_athlinks_id', true);
        return self::number($id) ?: null;
    }
}

add_action('admin_init', [AthlinksIntegration::class, 'register_settings']);
