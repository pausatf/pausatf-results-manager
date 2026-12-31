<?php
/**
 * Shortcodes for displaying results
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Shortcode handlers
 */
class Shortcodes {
    private static ?Shortcodes $instance = null;

    public static function instance(): Shortcodes {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_shortcode('pausatf_event_results', [$this, 'render_results']);
        // PAUSATF Site's Results Library owns this tag when its module is active.
        if (!shortcode_exists('pausatf_results')) {
            add_shortcode('pausatf_results', [$this, 'render_results']);
        }
        add_shortcode('pausatf_athlete', [$this, 'render_athlete']);
        add_shortcode('pausatf_leaderboard', [$this, 'render_leaderboard']);
        add_shortcode('pausatf_search', [$this, 'render_search']);
    }

    /**
     * Render event results
     *
     * [pausatf_event_results event_id="123"]
     * [pausatf_event_results year="2024" type="xc"]
     *
     * @param array<string, mixed>|string $atts Older WordPress versions can pass an empty string.
     * @return string Rendered HTML.
     */
    public function render_results(array|string $atts = []): string {
        $atts = shortcode_atts([
            'event_id' => 0,
            'year' => '',
            'type' => '',
            'division' => '',
            'limit' => 100,
        ], is_array($atts) ? $atts : []);

        global $wpdb;
        $results_table = $wpdb->prefix . 'pausatf_results';

        if ($atts['event_id']) {
            // Single event results
            $event = PublicResults::post((int) $atts['event_id']);
            if (!$event) {
                return '<p>' . esc_html__('Event not found.', 'pausatf-results') . '</p>';
            }

            $results = PublicResults::table_rows(
                (int) $atts['event_id'],
                (string) $atts['division'],
                limit: max(0, (int) $atts['limit']),
                sort: 'division'
            );

            return $this->render_results_table($results, $event->post_title);
        }

        // Query by filters
        $where = ['1=1'];
        $params = [];

        if ($atts['year']) {
            $where[] = "YEAR(" . EventDate::sql_expr('m') . ") = %d";
            $params[] = (int) $atts['year'];
        }

        if ($atts['division'] !== '') {
            $where[] = "r.division = %s";
            $params[] = $atts['division'];
        }

        $where_clause = implode(' AND ', $where);

        $query = "SELECT r.*, p.post_title as event_name, " . EventDate::sql_expr('m') . " as event_date
                  FROM {$results_table} r
                  " . PublicResults::event_join() . "
                  " . EventDate::sql_join('r.event_id', 'm') . "
                  WHERE {$where_clause}
                  ORDER BY " . EventDate::sql_expr('m') . " DESC, r.place, r.id
                  LIMIT %d";

        $params[] = $atts['limit'];

        $results = $wpdb->get_results($wpdb->prepare($query, ...$params), ARRAY_A);

        return $this->render_results_table($results);
    }

    /**
     * Render athlete profile/history
     *
     * [pausatf_athlete name="John Smith"]
     * [pausatf_athlete id="123"]
     *
     * @param array<string, mixed>|string $atts Older WordPress versions can pass an empty string.
     * @return string Rendered HTML.
     */
    public function render_athlete(array|string $atts = []): string {
        $atts = shortcode_atts([
            'id' => 0,
            'name' => '',
            'per_page' => 50,
        ], is_array($atts) ? $atts : []);

        $athlete_id = null;
        if (!empty($atts['id'])) {
            $id = is_string($atts['id']) ? ltrim(trim($atts['id']), '0') : $atts['id'];
            $athlete_id = PublicResults::unique_id([$id]);
            $athlete = PublicResults::post($athlete_id ?? 0, 'pausatf_athlete');
            $name = $athlete->post_title ?? '';
        } else {
            $name = is_string($atts['name']) ? $atts['name'] : '';
        }
        if (trim($name) === '') {
            return '<p>' . esc_html__('Athlete not found.', 'pausatf-results') . '</p>';
        }

        // Multiple profiles can share a page. Keep their page numbers separate from search.
        $key = 'pausatf_history_' . ($athlete_id ?? substr(hash('sha256', $name), 0, 16));
        $page = filter_var($_GET[$key] ?? '1', FILTER_VALIDATE_INT);
        $limit = filter_var($atts['per_page'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 50;
        $athlete_db = new AthleteDatabase(public_only: true);
        $history = $athlete_db->history_page($name, $athlete_id, (int) $page, $limit, display_only: true);
        if ($history instanceof \WP_Error) {
            return '<p role="alert">' . esc_html($history->get_error_message()) . '</p>';
        }
        $stats = $athlete_db->get_athlete_stats($name, $athlete_id);
        $labels = [
            'total_events' => __('Events', 'pausatf-results'),
            'wins' => __('Wins', 'pausatf-results'),
            'podiums' => __('Podiums', 'pausatf-results'),
            'total_points' => __('Points', 'pausatf-results'),
        ];
        // translators: %s is the athlete name.
        $title = sprintf(__('Results history for %s', 'pausatf-results'), $name);
        wp_enqueue_style('pausatf-frontend');
        wp_enqueue_script('pausatf-frontend');

        ob_start();
        ?>
        <div class="pausatf-athlete-profile">
            <h2><?php echo esc_html($name); ?></h2>
            <?php if (!$athlete_id) : ?>
                <p><?php esc_html_e('Results match the printed name and may include different athletes.', 'pausatf-results'); ?></p>
            <?php endif; ?>
            <dl class="pausatf-athlete-stats">
                <?php foreach ($labels as $field => $label) : ?>
                    <div class="stat">
                        <dt><?php echo esc_html($label); ?></dt>
                        <dd><strong><?php echo esc_html(number_format_i18n((float) ($stats[$field] ?? 0), $field === 'total_points' ? 2 : 0)); ?></strong></dd>
                    </div>
                <?php endforeach; ?>
            </dl>

            <h3><?php esc_html_e('Results History', 'pausatf-results'); ?></h3>
            <?php echo $this->render_results_table($history['results'], history: $title); ?>
            <?php if ($history['page'] > 1 || $history['has_more']) : ?>
                <form method="get" class="pausatf-history-pages" aria-label="<?php echo esc_attr($title); ?>">
                    <?php self::profile_fields($key); ?>
                    <?php self::page_buttons($key, $history['page'], $history['has_more']); ?>
                </form>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean() ?: '';
    }

    /**
     * Render leaderboard
     *
     * [pausatf_leaderboard division="Open" year="2024"]
     *
     * @param array<string, mixed>|string $atts Older WordPress versions can pass an empty string.
     * @return string Rendered HTML.
     */
    public function render_leaderboard(array|string $atts = []): string {
        $atts = shortcode_atts([
            'division' => '',
            'year' => '',
            'limit' => 25,
        ], is_array($atts) ? $atts : []);

        $athlete_db = new AthleteDatabase(public_only: true);
        $leaders = $athlete_db->get_leaderboard(
            $atts['division'] !== '' ? $atts['division'] : null,
            $atts['year'] ?: null,
            (int) $atts['limit']
        );

        if (empty($leaders)) {
            return '<p>' . esc_html__('No leaderboard data available.', 'pausatf-results') . '</p>';
        }

        ob_start();
        ?>
        <div class="pausatf-leaderboard">
            <table class="pausatf-table">
                <thead>
                    <tr>
                        <th scope="col"><?php esc_html_e('Rank', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Athlete', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Points', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Events', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Wins', 'pausatf-results'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($leaders as $rank => $leader) : ?>
                        <tr>
                            <th scope="row"><?php echo $rank + 1; ?></th>
                            <td><?php echo esc_html($leader['athlete_name']); ?></td>
                            <td><?php echo number_format($leader['total_points'], 1); ?></td>
                            <td><?php echo number_format($leader['events']); ?></td>
                            <td><?php echo number_format($leader['wins']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
        return ob_get_clean() ?: '';
    }

    /**
     * Render athlete search form
     *
     * [pausatf_search]
     *
     * @param array<string, mixed>|string $atts Older WordPress versions can pass an empty string.
     * @return string Rendered HTML.
     */
    public function render_search(array|string $atts = []): string {
        $search_id = wp_unique_id('pausatf-athlete-search-');
        wp_enqueue_style('pausatf-frontend');
        if (class_exists(RestAPI::class, false)) {
            wp_enqueue_script('pausatf-frontend');
        }

        // Read-only GET filters. Preserve literal percent sequences in printed names.
        $name = self::search_field('athlete_search');
        $club = self::search_field('club_search');
        $page = filter_var($_GET['athlete_page'] ?? '1', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, 500)],
        ]);
        $submitted = isset($_GET['athlete_search']) || isset($_GET['club_search']);
        $result = $submitted ? PublicResults::athlete_page($name, $club, (int) $page, legacy_form: true) : null;
        $errors = $result['errors'] ?? [];
        $fields = [
            'name' => ['athlete_search', __('Athlete name', 'pausatf-results'), $name, __('Up to 255 characters.', 'pausatf-results')],
            'club' => ['club_search', __('Club', 'pausatf-results'), $club, __('Up to 100 characters. Use at least two when searching by club alone.', 'pausatf-results')],
        ];

        ob_start();
        ?>
        <div class="pausatf-search">
            <form method="get">
                <?php self::profile_fields(); ?>
                <?php foreach ($fields as $key => [$param, $label, $value, $hint]):
                    $id = $key === 'name' ? $search_id : $search_id . '-club';
                    ?>
                    <div>
                        <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label>
                        <input type="text" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($param); ?>"
                               <?php if ($key === 'name'): ?>class="pausatf-athlete-search"<?php endif; ?>
                               <?php if (isset($errors[$key])): ?>aria-invalid="true"<?php endif; ?>
                               aria-describedby="<?php echo esc_attr($id); ?>-help" value="<?php echo esc_attr($value ?? ''); ?>">
                        <small id="<?php echo esc_attr($id); ?>-help"<?php if (isset($errors[$key])): ?> role="alert"<?php endif; ?>>
                            <?php echo esc_html($errors[$key] ?? $hint); ?>
                        </small>
                    </div>
                <?php endforeach; ?>
                <button type="submit"><?php esc_html_e('Search', 'pausatf-results'); ?></button>
            </form>
            <?php if (isset($errors['page'])): ?>
                <p role="alert"><?php echo esc_html($errors['page']); ?></p>
            <?php endif; ?>
            <?php if (isset($result['athletes'])): ?>
                <div class="pausatf-search-results">
                    <h3><?php esc_html_e('Search Results', 'pausatf-results'); ?></h3>
                    <?php if ($result['count'] === 0): ?>
                        <p><?php esc_html_e('No athletes found.', 'pausatf-results'); ?></p>
                    <?php else: ?>
                        <ul>
                            <?php foreach ($result['athletes'] as $athlete):
                                $count = (int) $athlete['event_count'];
                                // translators: %s is the number of events for this athlete.
                                $events = sprintf(_n('%s event', '%s events', $count, 'pausatf-results'), number_format_i18n($count));
                                ?>
                                <li><strong><?php echo esc_html($athlete['athlete_name']); ?></strong> &ndash; <?php echo esc_html($events); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($result['page'] > 1 || $result['has_more']): ?>
                        <form method="get">
                            <?php self::profile_fields(); ?>
                            <input type="hidden" name="athlete_search" value="<?php echo esc_attr($name ?? ''); ?>">
                            <input type="hidden" name="club_search" value="<?php echo esc_attr($club ?? ''); ?>">
                            <?php self::page_buttons('athlete_page', $result['page'], $result['has_more']); ?>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean() ?: '';
    }

    /** Keep other profiles and the search form on their current pages. */
    private static function profile_fields(string $history_key = ''): void {
        PublicResults::route_fields();
        foreach ($_GET as $key => $value) {
            $key = (string) $key;
            if ($key === $history_key) {
                continue;
            }
            if (preg_match('/^pausatf_history_(?:[1-9][0-9]{0,18}|[a-f0-9]{16})$/D', $key)
                || ($history_key !== '' && $key === 'athlete_page')) {
                $page = filter_var($value, FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, 500)],
                ]);
                if ($page !== false) {
                    printf('<input type="hidden" name="%s" value="%d">', esc_attr($key), $page);
                }
            }
        }
        if ($history_key !== '') {
            foreach (['athlete_search' => 255, 'club_search' => 100] as $key => $length) {
                $term = self::search_field($key);
                if ($term !== null && $term !== '' && preg_match('/^.{1,' . $length . '}$/usD', $term)) {
                    printf('<input type="hidden" name="%s" value="%s">', esc_attr($key), esc_attr($term));
                }
            }
        }
    }

    private static function page_buttons(string $key, int $page, bool $has_more): void {
        if ($page > 1) :
            ?>
            <button type="submit" name="<?php echo esc_attr($key); ?>" value="<?php echo $page - 1; ?>"><?php esc_html_e('Previous page', 'pausatf-results'); ?></button>
            <?php
        endif;
        // translators: %s is the current page number.
        echo esc_html(sprintf(__('Page %s', 'pausatf-results'), number_format_i18n($page)));
        if ($has_more) :
            ?>
            <button type="submit" name="<?php echo esc_attr($key); ?>" value="<?php echo $page + 1; ?>"><?php esc_html_e('Next page', 'pausatf-results'); ?></button>
            <?php
        endif;
    }

    private static function search_field(string $key): ?string {
        $value = $_GET[$key] ?? '';
        return is_string($value) ? trim(wp_unslash($value)) : null;
    }

    /**
     * Render results table HTML
     *
     * @param array<int, array<string, mixed>> $results Result rows.
     * @param string $title Optional table title.
     * @param string $history Accessible history label. Include race details when set.
     * @return string Rendered HTML.
     */
    private function render_results_table(array $results, string $title = '', string $history = ''): string {
        if (empty($results)) {
            return '<p>' . esc_html__('No results found.', 'pausatf-results') . '</p>';
        }

        ob_start();
        ?>
        <div class="pausatf-results-table<?php echo $history !== '' ? ' pausatf-table-scroll' : ''; ?>"<?php if ($history !== '') : ?>
            role="region" aria-label="<?php echo esc_attr($history); ?>"<?php endif; ?>>
            <?php if ($title) : ?>
                <h3><?php echo esc_html($title); ?></h3>
            <?php endif; ?>

            <table class="pausatf-table">
                <?php if ($history !== '') : ?>
                    <caption class="screen-reader-text"><?php echo esc_html($history); ?></caption>
                <?php endif; ?>
                <thead>
                    <tr>
                        <?php if ($history !== '') : ?>
                            <th scope="col"><?php esc_html_e('Event', 'pausatf-results'); ?></th>
                            <th scope="col"><?php esc_html_e('Date', 'pausatf-results'); ?></th>
                            <th scope="col"><?php esc_html_e('Club', 'pausatf-results'); ?></th>
                        <?php endif; ?>
                        <th scope="col"><?php esc_html_e('Place', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Name', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Age', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Division', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Time', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Points', 'pausatf-results'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($results as $result) : ?>
                        <tr>
                            <?php if ($history !== '') : ?>
                                <th scope="row"><?php echo esc_html($result['event_name'] ?: '-'); ?></th>
                                <td><?php echo esc_html($result['event_date'] ?: '-'); ?></td>
                                <td><?php echo esc_html($result['club'] ?? '-'); ?></td>
                            <?php endif; ?>
                            <td><?php echo esc_html($result['place'] ?? '-'); ?></td>
                            <td><?php echo esc_html($result['athlete_name']); ?></td>
                            <td><?php echo esc_html($result['athlete_age'] ?? '-'); ?></td>
                            <td><?php echo esc_html($result['division'] ?? '-'); ?></td>
                            <td><?php echo esc_html($result['time_display'] ?? '-'); ?></td>
                            <td><?php echo is_numeric($result['points'] ?? null) ? esc_html(number_format_i18n((float) $result['points'], $history !== '' ? 2 : 1)) : '-'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
        return ob_get_clean() ?: '';
    }
}

// This file loads during init. Register before WordPress renders the content.
Shortcodes::instance();
