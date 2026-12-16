<?php
/**
 * Timing System Integrations
 *
 * Imports results from various timing systems (ChronoTrack, MYLAPS, Webscorer)
 *
 * @package PAUSATF\Results\Integrations
 */

namespace PAUSATF\Results\Integrations;

use PAUSATF\Results\ProviderRace;
use PAUSATF\Results\PlacementTime;
use PAUSATF\Results\ResultFields;

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__) . '/class-provider-race.php';

/**
 * Multi-system timing integration handler
 */
class TimingSystems {
    /**
     * Supported timing systems
     */
    private const SYSTEMS = [
        'chronotrack' => ChronoTrackClient::class,
        'mylaps' => MYLAPSClient::class,
        'webscorer' => WebscorerClient::class,
        'racetab' => RaceTabClient::class,
    ];

    /**
     * Get timing system client
     *
     * @param string $system System identifier
     * @return TimingSystemInterface|null
     */
    public function get_client(string $system): ?TimingSystemInterface {
        $class = self::SYSTEMS[$system] ?? null;

        if (!$class || !class_exists($class)) {
            return null;
        }

        return new $class();
    }

    /**
     * Import results from timing system
     *
     * @param string $system System identifier
     * @param string $race_id Race/event ID in the timing system
     * @param array<string,mixed> $options Import options
     * @return array<string,mixed> Import result
     */
    public function import_results(string $system, string $race_id, array $options = []): array {
        $client = $this->get_client($system);

        if (!$client) {
            return ['success' => false, 'error' => __('Unsupported timing system.', 'pausatf-results')];
        }

        if (!$client->is_configured()) {
            return ['success' => false, 'error' => sprintf(
                /* translators: %s is the name of the timing system. */
                __('%s is not configured.', 'pausatf-results'), $client->get_name()
            )];
        }

        return $client->import_race($race_id, $options);
    }

    /**
     * @return array<string,array{name:string,configured:bool}>
     */
    public function get_available_systems(): array {
        $available = [];

        foreach (self::SYSTEMS as $id => $class) {
            $client = $this->get_client($id);
            if ($client) {
                $available[$id] = [
                    'name' => $client->get_name(),
                    'configured' => $client->is_configured(),
                ];
            }
        }

        return $available;
    }
}

/**
 * Timing system interface
 */
interface TimingSystemInterface {
    public function get_name(): string;
    public function is_configured(): bool;
    /**
     * @param array<string,mixed> $params
     * @return array<mixed>
     */
    public function search_races(array $params = []): array;
    /** @return array<string,mixed>|null */
    public function get_race(string $race_id): ?array;
    /** @return list<array<string,mixed>> */
    public function get_results(string $race_id): array;
    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function import_race(string $race_id, array $options = []): array;
}

/**
 * Shared transport and import contract for the three supported JSON feeds.
 * Each client keeps its own credentials, field names and timing units.
 */
abstract class TimingFeed implements TimingSystemInterface {
    protected const string SOURCE = '';
    protected const string PATH = 'events';
    protected const string API_BASE = '';
    private string $api_key;

    public function __construct() {
        $this->api_key = (string) get_option('pausatf_' . static::SOURCE . '_api_key', '');
    }

    public function is_configured(): bool {
        return $this->api_key !== '';
    }

    /**
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    abstract protected function performance(array $result, string $basis): array;

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>|null
     */
    private function api_request(string $endpoint, array $params = []): ?array {
        $args = ['timeout' => 30, 'redirection' => 0];
        if (static::SOURCE === 'mylaps') {
            $args['headers'] = ['Authorization' => 'Bearer ' . $this->api_key];
        } else {
            $params[static::SOURCE === 'webscorer' ? 'apiKey' : 'api_key'] = $this->api_key;
        }
        $url = static::API_BASE . '/' . $endpoint;
        $response = wp_remote_get($params ? $url . '?' . http_build_query($params) : $url, $args);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        $body = json_decode(wp_remote_retrieve_body($response), true, 64, JSON_BIGINT_AS_STRING);
        return is_array($body) && empty($body['error']) && empty($body['errors'])
            && (!array_key_exists('success', $body) || in_array($body['success'], [true, 1, '1', 'true'], true)) ? $body : null;
    }

    /**
     * @param array<string,mixed> $params
     * @return array<mixed>
     */
    public function search_races(array $params = []): array {
        $list = $this->api_request(static::PATH, $params)[static::PATH] ?? null;
        return is_array($list) ? $list : [];
    }

    /** @return array<string,mixed>|null */
    public function get_race(string $race_id): ?array {
        if (!ProviderRace::valid_id($race_id)) {
            return null;
        }
        $response = $this->api_request(static::PATH . '/' . rawurlencode($race_id));
        $event = $response[static::PATH === 'races' ? 'race' : 'event'] ?? null;
        return is_array($event) ? $event : null;
    }

    /** @return list<array<string,mixed>> */
    public function get_results(string $race_id): array {
        if (!ProviderRace::valid_id($race_id)) {
            return [];
        }
        $endpoint = static::PATH . '/' . rawurlencode($race_id) . '/results';
        $all = $pages = [];
        $total = $declared_pages = null;
        $promised = false;
        for ($page = 1; $page <= 200; ++$page) {
            $params = match (static::SOURCE) {
                'chronotrack' => ['limit' => 5000],
                'mylaps' => ['page' => $page, 'per_page' => 500],
                default => [],
            };
            $response = $this->api_request($endpoint, $params);
            $rows = $response['results'] ?? null;
            if (!is_array($rows) || !array_is_list($rows) || ($promised && !$rows)
                || (isset($response['page']) && !in_array($response['page'], [$page, (string) $page], true))) {
                return [];
            }
            if (isset($response['total'])) {
                $declared = $response['total'];
                if ((!is_int($declared) && !is_string($declared)) || !ctype_digit((string) $declared)
                    || ($total !== null && $total !== (int) $declared)) {
                    return [];
                }
                $total = (int) $declared;
            }
            $promised = !empty($response['has_more']) || !empty($response['next']);
            if (isset($response['total_pages'])) {
                $pages_count = $response['total_pages'];
                if ((!is_string($pages_count) && !is_int($pages_count)) || !ctype_digit((string) $pages_count)
                    || ($declared_pages !== null && $declared_pages !== (int) $pages_count)) {
                    return [];
                }
                $declared_pages = (int) $pages_count;
            }
            if ($declared_pages !== null) {
                if ($declared_pages < $page || ($promised && $declared_pages === $page)) {
                    return [];
                }
                $promised = $declared_pages > $page;
            }
            if (static::SOURCE !== 'mylaps') {
                // ChronoTrack's single response cannot prove completeness at its cap
                // unless the feed also supplies the exact race size.
                if ($promised || ($total !== null && $total !== count($rows))
                    || (static::SOURCE === 'chronotrack' && count($rows) >= 5000 && $total === null)) {
                    return [];
                }
                return $rows;
            }
            if (count($rows) > 500) {
                return [];
            }
            $hash = hash('sha256', serialize(ResultFields::ordered_fields($rows)));
            if (isset($pages[$hash])) {
                return [];
            }
            $pages[$hash] = true;
            foreach ($rows as $row) {
                $all[] = $row;
            }
            if ($total !== null && count($all) > $total) {
                return [];
            }
            if (count($rows) < 500 || count($all) === $total || ($declared_pages !== null && !$promised)) {
                return !$promised && ($total === null || count($all) === $total) ? $all : [];
            }
        }
        return [];
    }

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function import_race(string $race_id, array $options = []): array {
        $race = $this->get_race($race_id);
        if (!$race || (isset($race['id']) && ((!is_int($race['id']) && !is_string($race['id']))
            || (string) $race['id'] !== $race_id))) {
            return ProviderRace::failure(__('Check the timing system race ID.', 'pausatf-results'));
        }
        $date = $race[static::SOURCE === 'mylaps' ? 'startDate' : 'date'] ?? '';
        $location = $race[static::SOURCE === 'mylaps' ? 'venue' : 'location'] ?? '';
        /* translators: %s is the name of the timing system. */
        $name = $race['name'] ?? sprintf(__('%s Event', 'pausatf-results'), $this->get_name());
        if (!is_string($name) || !is_string($location) || !is_string($date)
            || ($date !== '' && (!preg_match('/^(\d{4})-(\d\d)-(\d\d)(?:[T ](?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d+)?)?(?:Z|[+-]\d\d:?\d\d)?)?$/D', $date, $m)
                || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])))) {
            return ProviderRace::failure(__('Check the race name, location and date.', 'pausatf-results'));
        }
        $results = $this->get_results($race_id);
        if (!$results) {
            return ProviderRace::failure(__('No complete set of results was returned.', 'pausatf-results'));
        }
        return ProviderRace::import(static::SOURCE, $race_id, [
            'name' => $name, 'location' => $location, 'date' => substr($date, 0, 10),
        ], $results, $this->map_result(...));
    }

    protected static function place(mixed $value): ?int {
        if ($value === null || $value === '') {
            return null;
        }
        if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value)) {
            throw new \InvalidArgumentException();
        }
        return (int) $value;
    }

    protected static function seconds(mixed $value, int $scale = 1): ?float {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value) || !is_finite((float) $value) || $value < 0 || $value / $scale > 4294967295) {
            throw new \InvalidArgumentException();
        }
        return $value / $scale;
    }

    protected static function display(mixed $value): string {
        if (!is_string($value) || strlen($value) > 20 || ($value !== '' && !preg_match(
            '/^(?:(?:\d+:)?[0-5]?\d:[0-5]\d(?:\.\d+)?|\d+:[0-5]\d(?:\.\d+)?|\d+(?:\.\d+)?|DNS|DNF|DNQ|DSQ|DQ|NT|DNP)$/iD',
            trim($value)
        ))) {
            throw new \InvalidArgumentException();
        }
        return $value;
    }

    /**
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    protected function map_result(array $raw, string $basis): array {
        $bib = $raw[static::SOURCE === 'mylaps' ? 'startNumber' : 'bib'] ?? null;
        $row = [
            'bib' => is_int($bib) ? (string) $bib : $bib,
            'sex' => $raw['gender'] ?? null,
        ];
        return $row + $this->performance($raw, $basis);
    }
}

/**
 * ChronoTrack timing system client
 */
class ChronoTrackClient extends TimingFeed {
    protected const string SOURCE = 'chronotrack';
    protected const string API_BASE = 'https://api.chronotrack.com/v1';

    public function get_name(): string {
        return 'ChronoTrack';
    }

    protected function performance(array $result, string $basis): array {
        if (!is_string($result['firstName'] ?? '') || !is_string($result['lastName'] ?? '')) {
            throw new \InvalidArgumentException();
        }
        $gun = self::display($result['gunTime'] ?? '');
        $net = self::display($result['chipTime'] ?? '');
        [$seconds, $used] = PlacementTime::choose(
            self::seconds($result['gunTimeSeconds'] ?? null),
            self::seconds($result['chipTimeSeconds'] ?? null),
            $basis,
            $result
        );
        return [
            'athlete_name' => trim(($result['firstName'] ?? '') . ' ' . ($result['lastName'] ?? '')),
            'place' => self::place($result['overallPlace'] ?? null),
            'division' => $result['division'] ?? null,
            'division_place' => self::place($result['divisionPlace'] ?? null),
            'time_seconds' => PlacementTime::official_seconds($seconds),
            'time_display' => $used === PlacementTime::NET ? $net : $gun,
        ];
    }
}

/**
 * MYLAPS timing system client
 */
class MYLAPSClient extends TimingFeed {
    protected const string SOURCE = 'mylaps';
    protected const string API_BASE = 'https://api.mylaps.com/v1';

    public function get_name(): string {
        return 'MYLAPS';
    }

    protected function performance(array $result, string $basis): array {
        return [
            'athlete_name' => $result['participantName'] ?? '',
            'place' => self::place($result['position'] ?? null),
            'time_seconds' => PlacementTime::official_seconds(self::seconds($result['finishTimeMs'] ?? null, 1000)),
            'time_display' => self::display($result['finishTime'] ?? ''),
        ];
    }
}

/**
 * Webscorer timing system client
 */
class WebscorerClient extends TimingFeed {
    protected const string SOURCE = 'webscorer';
    protected const string PATH = 'races';
    protected const string API_BASE = 'https://api.webscorer.com/v1';

    public function get_name(): string {
        return 'Webscorer';
    }

    protected function performance(array $result, string $basis): array {
        return [
            'athlete_name' => $result['name'] ?? '',
            'place' => self::place($result['place'] ?? null),
            'time_display' => self::display($result['time'] ?? ''),
        ];
    }
}

/**
 * RaceTab timing client
 */
class RaceTabClient implements TimingSystemInterface {
    private string $api_key;

    public function __construct() {
        $this->api_key = get_option('pausatf_racetab_api_key', '');
    }

    public function get_name(): string {
        return 'RaceTab';
    }

    public function is_configured(): bool {
        return !empty($this->api_key);
    }

    public function search_races(array $params = []): array {
        return [];
    }

    public function get_race(string $race_id): ?array {
        return null;
    }

    public function get_results(string $race_id): array {
        return [];
    }

    public function import_race(string $race_id, array $options = []): array {
        return ['success' => false, 'error' => __('RaceTab integration is unavailable.', 'pausatf-results')];
    }
}

// Register settings
add_action('admin_init', function () {
    register_setting('pausatf_results', 'pausatf_chronotrack_api_key');
    register_setting('pausatf_results', 'pausatf_mylaps_api_key');
    register_setting('pausatf_results', 'pausatf_webscorer_api_key');
    register_setting('pausatf_results', 'pausatf_racetab_api_key');
});
