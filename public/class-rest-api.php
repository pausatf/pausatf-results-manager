<?php
/**
 * REST API endpoints for results
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * REST API controller
 */
class RestAPI {
    private const REST_NAMESPACE = 'pausatf/v1';

    private static ?RestAPI $instance = null;

    public static function instance(): RestAPI {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    /**
     * Register REST routes
     */
    public function register_routes(): void {
        $page = ['type' => 'integer', 'minimum' => 1, 'maximum' => intdiv(PHP_INT_MAX, 500)];
        $club = ['type' => 'string', 'maxLength' => 100];

        // Get event results
        register_rest_route(self::REST_NAMESPACE, '/events/(?P<id>\d+)/results', [
            'methods' => 'GET',
            'callback' => [$this, 'get_event_results'],
            'permission_callback' => '__return_true',
            'args' => [
                'id' => [
                    'required' => true,
                    'type' => 'integer',
                ],
                'division' => [
                    'type' => 'string',
                ],
                'page' => $page + ['default' => 1],
                'q' => ['type' => 'string', 'maxLength' => 255],
                'club' => $club,
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'default' => 100,
                ],
            ],
        ]);

        // Search athletes
        register_rest_route(self::REST_NAMESPACE, '/athletes/search', [
            'methods' => 'GET',
            'callback' => [$this, 'search_athletes'],
            'permission_callback' => '__return_true',
            'args' => [
                'page' => $page + ['default' => 1],
                'club' => $club,
                'q' => [
                    'type' => 'string',
                    'minLength' => 2,
                    'maxLength' => 255,
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'default' => 20,
                ],
            ],
        ]);

        // Get athlete results
        register_rest_route(self::REST_NAMESPACE, '/athletes/(?P<name>.+)/results', [
            'methods' => 'GET',
            'callback' => [$this, 'get_athlete_results'],
            'permission_callback' => '__return_true',
            'args' => [
                // No defaults here. Existing clients expect every result when both are omitted.
                'page' => $page,
                'limit' => ['type' => 'integer', 'minimum' => 1],
                'name' => [
                    'required' => true,
                    'type' => 'string',
                ],
            ],
        ]);

        // Get leaderboard
        register_rest_route(self::REST_NAMESPACE, '/leaderboard', [
            'methods' => 'GET',
            'callback' => [$this, 'get_leaderboard'],
            'permission_callback' => '__return_true',
            'args' => [
                'division' => [
                    'type' => 'string',
                ],
                'year' => [
                    'type' => 'integer',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'default' => 50,
                ],
            ],
        ]);

        // Import endpoint (requires auth)
        register_rest_route(self::REST_NAMESPACE, '/import', [
            'methods' => 'POST',
            'callback' => [$this, 'import_results'],
            'permission_callback' => [$this, 'can_import'],
            'args' => [
                'url' => [
                    'required' => true,
                    'type' => 'string',
                    'format' => 'uri',
                ],
            ],
        ]);

        // Import one validated canonical event record from the GitHub pipeline.
        register_rest_route(self::REST_NAMESPACE, '/events/import', [
            'methods' => 'POST',
            'callback' => [$this, 'import_canonical_event'],
            'permission_callback' => [$this, 'can_import'],
            'args' => [
                'publish' => ['type' => 'boolean', 'default' => false],
            ],
        ]);

        // Get divisions
        register_rest_route(self::REST_NAMESPACE, '/divisions', [
            'methods' => 'GET',
            'callback' => [$this, 'get_divisions'],
            'permission_callback' => '__return_true',
        ]);

        // Get seasons/years
        register_rest_route(self::REST_NAMESPACE, '/seasons', [
            'methods' => 'GET',
            'callback' => [$this, 'get_seasons'],
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * Get results for an event
     */
    public function get_event_results(\WP_REST_Request $request): \WP_REST_Response {
        $event_id = (int) $request->get_param('id');
        $event = PublicResults::post($event_id);
        $limit = min((int) ($request->get_param('limit') ?? 100), 500);
        $page = (int) ($request->get_param('page') ?? 1);

        // Fetch one extra row to detect another page without a second count query.
        $results = $event ? PublicResults::rows(
            $event_id,
            (string) $request->get_param('division'),
            trim((string) $request->get_param('q')),
            trim((string) $request->get_param('club')),
            $limit + 1,
            ($page - 1) * $limit
        ) : [];

        return new \WP_REST_Response([
            'event' => [
                'id' => $event_id,
                'name' => $event ? $event->post_title : '',
                'date' => $event ? EventDate::get($event_id) : '',
            ],
            'results' => array_slice($results, 0, $limit),
            'count' => min(count($results), $limit),
            'page' => $page,
            'has_more' => count($results) > $limit,
        ]);
    }

    /** Search by athlete name, club or both. */
    public function search_athletes(\WP_REST_Request $request): \WP_REST_Response {
        $result = PublicResults::athlete_page(
            (string) $request->get_param('q'),
            (string) $request->get_param('club'),
            (int) ($request->get_param('page') ?? 1),
            (int) ($request->get_param('limit') ?? 20)
        );
        if (isset($result['errors'])) {
            return new \WP_REST_Response([
                'code' => 'rest_invalid_param',
                'message' => implode(' ', $result['errors']),
                'data' => ['status' => 400],
            ], 400);
        }

        $response = new \WP_REST_Response($result);
        // Published events may be withdrawn or corrected between searches.
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }

    /**
     * Get athlete results history
     */
    public function get_athlete_results(\WP_REST_Request $request): \WP_REST_Response {
        $name = urldecode($request->get_param('name'));

        $athlete_db = new AthleteDatabase(public_only: true);
        $page = $request->get_param('page');
        $limit = $request->get_param('limit');
        if ($page === null && $limit === null) {
            $rows = $athlete_db->get_athlete_results($name);
            $history = ['results' => $rows, 'count' => count($rows)];
        } else {
            $history = $athlete_db->history_page($name, null, (int) ($page ?? 1), (int) ($limit ?? 100));
            if ($history instanceof \WP_Error) {
                $data = $history->get_error_data();
                $response = new \WP_REST_Response([
                    'code' => $history->get_error_code(),
                    'message' => $history->get_error_message(),
                    'data' => $data,
                ], $data['status']);
                $response->header('Cache-Control', 'private, no-store');
                return $response;
            }
        }
        $response = new \WP_REST_Response([
            'athlete' => $name,
            'stats' => $athlete_db->get_athlete_stats($name),
        ] + $history);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }

    /**
     * Get leaderboard
     */
    public function get_leaderboard(\WP_REST_Request $request): \WP_REST_Response {
        $division = $request->get_param('division');
        $year = $request->get_param('year');
        $limit = min($request->get_param('limit'), 100);

        $athlete_db = new AthleteDatabase(public_only: true);
        $leaders = $athlete_db->get_leaderboard($division, $year, $limit);

        return new \WP_REST_Response([
            'division' => $division,
            'year' => $year,
            'leaders' => $leaders,
            'count' => count($leaders),
        ]);
    }

    /**
     * Import results from URL
     */
    public function import_results(\WP_REST_Request $request): \WP_REST_Response {
        $url = $request->get_param('url');

        $importer = new ResultsImporter();
        $result = $importer->import_from_url($url);

        if ($result['success']) {
            return new \WP_REST_Response($result);
        }

        return new \WP_REST_Response($result, 400);
    }

    /** Import a canonical event JSON object without creating a second event model. */
    public function import_canonical_event(\WP_REST_Request $request): \WP_REST_Response {
        $record = $request->get_json_params();
        if (!is_array($record) || empty($record)) {
            return new \WP_REST_Response(['success' => false, 'error' => 'Request body must be a canonical event JSON object.'], 400);
        }

        $service = new CanonicalEventService();
        $result = $service->import($record, (bool) $request->get_param('publish'));
        if (is_wp_error($result)) {
            return new \WP_REST_Response(['success' => false, 'error' => $result->get_error_message()], 400);
        }

        return new \WP_REST_Response(['success' => true] + $result);
    }

    /**
     * Get all divisions
     */
    public function get_divisions(\WP_REST_Request $request): \WP_REST_Response {
        $terms = get_terms([
            'taxonomy' => 'pausatf_division',
            'hide_empty' => true,
        ]);

        $divisions = [];
        foreach ($terms as $term) {
            $divisions[] = [
                'id' => $term->term_id,
                'name' => $term->name,
                'slug' => $term->slug,
                'count' => $term->count,
            ];
        }

        return new \WP_REST_Response(['divisions' => $divisions]);
    }

    /**
     * Get all seasons/years
     */
    public function get_seasons(\WP_REST_Request $request): \WP_REST_Response {
        $terms = get_terms([
            'taxonomy' => 'pausatf_season',
            'hide_empty' => true,
            'orderby' => 'name',
            'order' => 'DESC',
        ]);

        $seasons = [];
        foreach ($terms as $term) {
            $seasons[] = [
                'year' => (int) $term->name,
                'count' => $term->count,
            ];
        }

        return new \WP_REST_Response(['seasons' => $seasons]);
    }

    /**
     * Check if user can import
     */
    public function can_import(): bool {
        return current_user_can('manage_options');
    }
}

// The plugin loads this file from its `init` callback. Instantiate the API
// immediately so its `rest_api_init` callback is registered before WordPress
// builds the REST route table for the current request.
RestAPI::instance();
