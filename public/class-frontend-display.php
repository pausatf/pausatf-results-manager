<?php
/**
 * Frontend Display - Enhanced results display with filtering and widgets
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__) . '/includes/class-event-summary-cache.php';

/**
 * Handles frontend display, filtering, and widgets
 */
class FrontendDisplay {
    private static ?FrontendDisplay $instance = null;

    public static function instance(): FrontendDisplay {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
        // WordPress only applies wp_script_attributes to enqueued scripts since 6.4.
        global $wp_version;
        if (version_compare($wp_version ?? '6.0', '6.4', '<')) {
            add_filter('script_loader_tag', [self::class, 'legacy_module_tag'], 10, 2);
        }
        add_filter('wp_script_attributes', static function (array $attributes): array {
            if (($attributes['id'] ?? '') === 'pausatf-frontend-js') {
                $attributes['type'] = 'module';
            }
            return $attributes;
        });
        add_shortcode('pausatf_results_table', [$this, 'render_interactive_table']);
        add_shortcode('pausatf_upcoming', [$this, 'render_upcoming_events']);
        add_shortcode('pausatf_recent_results', [$this, 'render_recent_results']);
        add_shortcode('pausatf_club_profile', [$this, 'render_club_profile']);
        add_shortcode('pausatf_embed', [$this, 'render_embeddable_widget']);

        // AJAX handlers
        add_action('wp_ajax_pausatf_filter_results', [$this, 'ajax_filter_results']);
        add_action('wp_ajax_nopriv_pausatf_filter_results', [$this, 'ajax_filter_results']);
    }

    /** Preserve the inline configuration and other attributes on older loaders. */
    public static function legacy_module_tag(string $tag, string $handle): string {
        if ($handle !== 'pausatf-frontend') {
            return $tag;
        }
        return preg_replace_callback(
            '~<script\b[^>]*\sid=(["\'])pausatf-frontend-js\1[^>]*>~i',
            static function (array $match): string {
                $opening = preg_replace('~\s+type=(["\'])[^"\']*\1~i', '', $match[0]);
                return '<script type="module"' . substr($opening ?? $match[0], 7);
            },
            $tag,
            1
        ) ?? $tag;
    }

    /**
     * Enqueue frontend assets
     */
    public function enqueue_assets(): void {
        wp_register_style(
            'pausatf-frontend',
            PAUSATF_RESULTS_URL . 'assets/css/frontend.css',
            [],
            PAUSATF_RESULTS_VERSION
        );

        wp_register_script(
            'pausatf-frontend',
            PAUSATF_RESULTS_URL . 'assets/js/frontend.js',
            [],
            PAUSATF_RESULTS_VERSION,
            true
        );

        wp_localize_script('pausatf-frontend', 'pausatfFrontend', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'filterError' => __('Could not refresh results. Please try again.', 'pausatf-results'),
            'searchUrl' => class_exists(RestAPI::class, false) ? rest_url('pausatf/v1/athletes/search') : '',
            'searchMessages' => [
                'label' => __('Athlete suggestions', 'pausatf-results'),
                'available' => __('Suggestions available. Use the arrow keys to explore and Enter to select.', 'pausatf-results'),
                'empty' => __('No athletes found.', 'pausatf-results'),
                'failed' => __('Suggestions unavailable. Submit the form to search.', 'pausatf-results'),
                /* translators: %s is an athlete's event count. */
                'eventsCount' => __('Events: %s', 'pausatf-results'),
            ],
            'copiedLink' => __('Link copied!', 'pausatf-results'),
            'nonce' => wp_create_nonce('pausatf_frontend'),
        ]);
    }

    /**
     * [pausatf_results_table event_id="123" filterable="true" sortable="true"]
     *
     * @param array<string,mixed>|string $atts Shortcode attributes.
     */
    public function render_interactive_table(array|string $atts = []): string {
        wp_enqueue_style('pausatf-frontend');
        wp_enqueue_script('pausatf-frontend');

        $atts = shortcode_atts([
            'event_id' => 0,
            'year' => '',
            'type' => '',
            'division' => '',
            'filterable' => 'true',
            'sortable' => 'true',
            'exportable' => 'true',
            'per_page' => 50,
        ], is_array($atts) ? $atts : []);

        $event_id = absint($atts['event_id']);
        if (!$event_id) {
            return '<p>' . esc_html__('Please specify an event ID.', 'pausatf-results') . '</p>';
        }
        $event = PublicResults::post($event_id);
        if (!$event) {
            return '<p>' . esc_html__('Event not found.', 'pausatf-results') . '</p>';
        }

        $fixed = (string) $atts['division'];
        $filterable = $atts['filterable'] === 'true';
        $sortable = $atts['sortable'] === 'true';
        $per_page = min(500, max(1, (int) $atts['per_page']));
        $table_id = wp_unique_id('pausatf-results-table-');
        $key = 'pausatf_table_' . $event_id;
        if ($fixed !== '') {
            $key .= '_' . substr(hash('sha256', $fixed), 0, 12);
        }
        $input = $_GET[$key] ?? [];
        if (!is_array($input)) {
            return '<p>' . esc_html__('Invalid results filters.', 'pausatf-results') . '</p>';
        }
        $page = filter_var($input['page'] ?? '1', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, 500)],
        ]);
        $search = self::filter_text($input['q'] ?? '', 255);
        $division = $fixed === '' ? self::filter_text($input['division'] ?? '', 50) : $fixed;
        $sort = $sortable ? ($input['sort'] ?? $input['order'] ?? '') : '';
        $invalid_search = $search === null;
        $invalid_division = $division === null;
        if ($page === false || $search === null || $division === null || !is_string($sort)
            || ($sort !== '' && !preg_match('/^-?(place|points|time|name)$/D', $sort))) {
            $invalid = true;
            $page = 1;
            $results = [];
            $more = false;
            // Leave the form editable, without querying or widening a bad filter.
            $search = is_string($input['q'] ?? null) ? wp_unslash($input['q']) : '';
            $division ??= '';
            $sort = '';
            $paged = true;
            $summary = ['total' => 0, 'divisions' => []];
        } else {
            $invalid = false;
            // Refresh both halves once if a write committed between the reads.
            for ($attempt = 0; ; ++$attempt) {
                $summary = EventSummaryCache::for_event($event, $fixed, $summary_key);
                $paged = $summary['total'] > 500 || $input !== [];
                $limit = $paged ? $per_page : 500;
                $results = PublicResults::table_rows(
                    $event_id, $division, $search, $limit + 1, ($page - 1) * $limit, $sort
                );
                if (!$results && !PublicResults::event_is_public($event_id)) {
                    return '<p>' . esc_html__('Event not found.', 'pausatf-results') . '</p>';
                }
                if (!$paged || EventSummaryCache::is_current($event_id, $summary_key)) {
                    break;
                }
                if ($attempt > 0) {
                    return '<p role="alert">' . esc_html__('Results changed. Reload this page to try again.', 'pausatf-results') . '</p>';
                }
            }
            // A publication between the two reads can take a local table past
            // 500 rows. The extra row must still produce a server page.
            if (!$paged && count($results) > $limit) {
                $paged = true;
                $limit = $per_page;
                EventSummaryCache::invalidate($event_id);
                $summary = PublicResults::table_summary($event_id, $fixed);
            }
            $more = count($results) > $limit;
            if ($more) {
                $results = array_slice($results, 0, $limit);
            }
            if (!$paged) {
                $summary['total'] = count($results);
                $labels = array_unique(array_column($results, 'division'));
                $summary['divisions'] = array_values(array_filter(
                    $labels, static fn($label): bool => is_string($label) && $label !== ''
                ));
            }
        }
        // MySQL can match a different case or accent. Preserve the requested
        // spelling even when no current division matches the filter.
        if ($division !== '' && !in_array($division, $summary['divisions'], true)) {
            $summary['divisions'][] = $division;
        }
        $columns = [
            'place' => __('Place', 'pausatf-results'),
            'name' => __('Name', 'pausatf-results'),
            'age' => __('Age', 'pausatf-results'),
            'division' => __('Division', 'pausatf-results'),
            'time' => __('Time', 'pausatf-results'),
            'points' => __('Points', 'pausatf-results'),
            'club' => __('Club', 'pausatf-results'),
        ];

        ob_start();
        ?>
        <div class="pausatf-interactive-results" data-per-page="<?php echo $per_page; ?>"
             data-event-id="<?php echo $event_id; ?>" data-paged="<?php echo $paged ? '1' : '0'; ?>"
             data-query-key="<?php echo esc_attr($key); ?>" data-division="<?php echo esc_attr($fixed); ?>">
        <form method="get">
            <?php PublicResults::route_fields(); ?>
            <input type="hidden" name="<?php echo esc_attr($key); ?>[order]" value="<?php echo esc_attr($sort); ?>">
            <?php if (!$filterable) : ?>
                <input type="hidden" name="<?php echo esc_attr($key); ?>[q]" value="<?php echo esc_attr($search); ?>">
                <input type="hidden" name="<?php echo esc_attr($key); ?>[division]" value="<?php echo esc_attr($division); ?>">
            <?php else : ?>
                <div class="pausatf-filters">
                    <?php if ($fixed === '') : ?>
                        <div class="pausatf-filter-group">
                            <label for="<?php echo esc_attr($table_id); ?>-division"><?php esc_html_e('Division', 'pausatf-results'); ?></label>
                            <select id="<?php echo esc_attr($table_id); ?>-division" name="<?php echo esc_attr($key); ?>[division]" class="pausatf-filter" data-filter="division"
                                    <?php if ($invalid_division): ?>aria-invalid="true" aria-describedby="<?php echo esc_attr($table_id); ?>-error"<?php endif; ?>>
                                <option value=""><?php esc_html_e('All divisions', 'pausatf-results'); ?></option>
                                <?php foreach ($summary['divisions'] as $div) : ?>
                                    <option value="<?php echo esc_attr($div); ?>" <?php selected($division, $div); ?>><?php echo esc_html($div); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <div class="pausatf-filter-group">
                        <label for="<?php echo esc_attr($table_id); ?>-search"><?php esc_html_e('Name or club', 'pausatf-results'); ?></label>
                        <input type="search" id="<?php echo esc_attr($table_id); ?>-search" name="<?php echo esc_attr($key); ?>[q]"
                               class="pausatf-filter" value="<?php echo esc_attr($search); ?>" data-filter="search"
                               <?php if ($invalid_search): ?>aria-invalid="true" aria-describedby="<?php echo esc_attr($table_id); ?>-error"<?php endif; ?>>
                    </div>
                    <button type="submit" data-action="apply"><?php esc_html_e('Apply filters', 'pausatf-results'); ?></button>

                    <?php if ($atts['exportable'] === 'true' && class_exists(DataExporter::class, false)) : ?>
                        <div class="pausatf-export-buttons">
                            <a href="<?php echo esc_url(DataExporter::get_export_url('csv', $event_id)); ?>"
                               class="pausatf-btn pausatf-btn-sm"><?php esc_html_e('Export full event CSV', 'pausatf-results'); ?></a>
                            <a href="<?php echo esc_url(DataExporter::get_export_url('pdf', $event_id)); ?>"
                               class="pausatf-btn pausatf-btn-sm" target="_blank" rel="noopener"><?php esc_html_e('Print full event (opens in a new tab)', 'pausatf-results'); ?></a>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="pausatf-filter-error" id="<?php echo esc_attr($table_id); ?>-error" role="alert"><?php
                if ($invalid) {
                    esc_html_e('Invalid results filters.', 'pausatf-results');
                    if ($invalid_search) {
                        echo ' ' . esc_html__('Enter a name or club of 255 characters or fewer.', 'pausatf-results');
                    }
                    if ($invalid_division) {
                        echo ' ' . esc_html__('Select a division from the list.', 'pausatf-results');
                    }
                }
            ?></div>
            <?php if (!$invalid): ?>
            <div class="pausatf-results-count" role="status" aria-atomic="true">
                <?php esc_html_e('Results shown', 'pausatf-results'); ?>
                <span class="pausatf-visible-count"><?php echo count($results); ?></span>
                <?php esc_html_e('Total', 'pausatf-results'); ?>
                <span class="pausatf-total-count"><?php echo (int) $summary['total']; ?></span>
            </div>

            <div class="pausatf-table-scroll" role="region" aria-labelledby="<?php echo esc_attr($table_id); ?>-caption">
                <table class="pausatf-table <?php echo $sortable ? 'pausatf-sortable' : ''; ?>" id="<?php echo esc_attr($table_id); ?>">
                    <caption id="<?php echo esc_attr($table_id); ?>-caption"><?php
                        echo esc_html($event->post_title . ($fixed !== '' ? ' – ' . $fixed : ''));
                    ?></caption>
                    <thead>
                        <tr>
                            <?php foreach ($columns as $column => $label) :
                                $can_sort = $sortable && in_array($column, ['place', 'name', 'time', 'points'], true);
                                $active = ltrim($sort, '-') === $column;
                                $direction = $sort === $column ? 'ascending' : 'descending';
                                ?>
                                <th scope="col" data-sort="<?php echo esc_attr($column); ?>" class="<?php echo $can_sort ? 'sortable' : ''; ?>"
                                    <?php if ($active) : ?>aria-sort="<?php echo esc_attr($direction); ?>"<?php endif; ?>>
                                    <?php if ($paged && $can_sort) : ?>
                                        <button type="submit" name="<?php echo esc_attr($key); ?>[sort]"
                                                value="<?php echo esc_attr($sort === $column ? '-' . $column : $column); ?>"><?php echo esc_html($label); ?></button>
                                    <?php else : ?>
                                        <?php echo esc_html($label); ?>
                                    <?php endif; ?>
                                </th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody><?php echo $this->render_results_rows($results); ?></tbody>
                </table>
            </div>

            <?php if ($paged && ($page > 1 || $more)) : ?>
                <div class="pausatf-pagination">
                    <?php if ($page > 1) : ?>
                        <button name="<?php echo esc_attr($key); ?>[page]" value="<?php echo $page - 1; ?>"><?php esc_html_e('Previous page', 'pausatf-results'); ?></button>
                    <?php endif; ?>
                    <?php
                    // translators: %s is the current page number.
                    echo esc_html(sprintf(__('Page %s', 'pausatf-results'), number_format_i18n($page)));
                    ?>
                    <?php if ($more) : ?>
                        <button name="<?php echo esc_attr($key); ?>[page]" value="<?php echo $page + 1; ?>"><?php esc_html_e('Next page', 'pausatf-results'); ?></button>
                    <?php endif; ?>
                </div>
            <?php elseif (!$paged && count($results) > $per_page) : ?>
                <div class="pausatf-pagination">
                    <button type="button" hidden class="pausatf-btn" data-action="show-more"><?php esc_html_e('Show More', 'pausatf-results'); ?></button>
                </div>
            <?php endif; ?>
            <?php endif; ?>
        </form>
        </div>
        <?php
        return ob_get_clean() ?: '';
    }

    private static function filter_text(mixed $field, int $limit): ?string {
        if (!is_string($field)) {
            return null;
        }
        $text = trim(wp_unslash($field));
        return preg_match('/^.{0,' . $limit . '}$/usD', $text) ? $text : null;
    }

    /**
     * Render upcoming events widget
     *
     * [pausatf_upcoming limit="5"]
     */
    public function render_upcoming_events(array $atts): string {
        $atts = shortcode_atts([
            'limit' => 5,
            'type' => '',
        ], $atts);

        // This would pull from a calendar/events source
        // For now, show a placeholder
        ob_start();
        ?>
        <div class="pausatf-upcoming-events">
            <h3><?php esc_html_e('Upcoming Events', 'pausatf-results'); ?></h3>
            <p class="pausatf-notice">
                <?php esc_html_e('Visit', 'pausatf-results'); ?> <a href="https://www.pausatf.org" target="_blank" rel="noopener">pausatf.org</a> <?php esc_html_e('for the event calendar.', 'pausatf-results'); ?>
            </p>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render recent results widget
     *
     * [pausatf_recent_results limit="5"]
     *
     * @param array<string,mixed>|string $atts
     */
    public function render_recent_results(array|string $atts = []): string {
        wp_enqueue_style('pausatf-frontend');

        $atts = shortcode_atts([
            'limit' => 5,
            'type' => '',
        ], is_array($atts) ? $atts : []);

        $args = [
            'post_type' => 'pausatf_event',
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => $atts['limit'],
        ];

        if ($atts['type']) {
            $args['tax_query'] = [
                [
                    'taxonomy' => 'pausatf_event_type',
                    'field' => 'slug',
                    'terms' => $atts['type'],
                ],
            ];
        }

        /** @var \WP_Post[] $events */
        $events = PublicResults::filter_posts(get_posts(EventDate::order_query($args)));
        $counts = PublicResults::event_counts(array_column($events, 'ID'));
        $archive = get_post_type_archive_link('pausatf_event');

        ob_start();
        ?>
        <div class="pausatf-recent-results">
            <ul class="pausatf-event-list">
                <?php foreach ($events as $event) :
                    if (!isset($counts[$event->ID])) {
                        continue;
                    }
                    $url = get_permalink($event->ID);
                    if (!$url) {
                        continue;
                    }
                    $count = $counts[$event->ID];
                    $date = EventDate::get((int) $event->ID);
                    ?>
                    <li class="pausatf-event-item">
                        <a href="<?php echo esc_url($url); ?>">
                            <strong><?php echo esc_html($event->post_title); ?></strong>
                        </a>
                        <span class="pausatf-event-meta">
                            <?php $timestamp = $date !== '' ? strtotime($date) : false; echo $timestamp !== false ? esc_html(date('M j, Y', $timestamp)) : ''; ?>
                            <?php if ($count) : ?>
                                &bull; <?php
                                /* translators: %s: Localized number of live result rows. */
                                echo esc_html(sprintf(_n('%s result', '%s results', $count, 'pausatf-results'), number_format_i18n($count)));
                                ?>
                            <?php endif; ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>

            <?php if ($archive): ?>
                <a href="<?php echo esc_url($archive); ?>" class="pausatf-view-all">
                    <?php echo esc_html(__('View All Results', 'pausatf-results')); ?> &rarr;
                </a>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render club profile widget
     *
     * [pausatf_club_profile id="123"]
     * [pausatf_club_profile name="West Valley Track Club"]
     *
     * @param array<string,mixed>|string $atts Shortcode attributes.
     */
    public function render_club_profile(array|string $atts = []): string {
        if (!class_exists(ClubManager::class, false)) {
            return '<p>' . esc_html__('Club profiles are unavailable.', 'pausatf-results') . '</p>';
        }

        $atts = shortcode_atts(['id' => 0, 'name' => ''], is_array($atts) ? $atts : []);
        $manager = ClubManager::instance();
        $name = is_string($atts['name']) ? trim($atts['name']) : '';
        if (!empty($atts['id'])) {
            $id = is_string($atts['id']) ? ltrim(trim($atts['id']), '0') : $atts['id'];
            $club_id = PublicResults::unique_id([$id]) ?? 0;
        } elseif ($name !== '') {
            $club_id = $manager->public_club_id($name);
        } else {
            return '<p>' . esc_html__('Please specify a club ID or name.', 'pausatf-results') . '</p>';
        }

        $club = PublicResults::post($club_id, 'pausatf_club');
        if (!$club || trim($club->post_title) === '') {
            return '<p>' . esc_html__('Club not found.', 'pausatf-results') . '</p>';
        }

        wp_enqueue_style('pausatf-frontend');
        ['stats' => $stats, 'members' => $members] = $manager->profile($club->post_title);
        $labels = [
            'total_athletes' => __('Athletes', 'pausatf-results'),
            'events_participated' => __('Events', 'pausatf-results'),
            'total_wins' => __('Wins', 'pausatf-results'),
            'total_points' => __('Points', 'pausatf-results'),
        ];

        ob_start();
        ?>
        <div class="pausatf-club-profile">
            <h2><?php echo esc_html($club->post_title); ?></h2>

            <dl class="pausatf-club-stats">
                <?php foreach ($labels as $key => $label) :
                    $number = (float) ($stats[$key] ?? 0);
                    ?>
                    <div class="pausatf-stat">
                        <dt><?php echo esc_html($label); ?></dt>
                        <dd><strong><?php echo esc_html(number_format_i18n($number, floor($number) === $number ? 0 : 2)); ?></strong></dd>
                    </div>
                <?php endforeach; ?>
            </dl>

            <?php if (!empty($members)) : ?>
                <h3><?php esc_html_e('Top Athletes', 'pausatf-results'); ?></h3>
                <ul class="pausatf-member-list">
                    <?php foreach ($members as $member) :
                        $count = (int) $member['event_count'];
                        ?>
                        <li>
                            <?php echo esc_html($member['athlete_name']); ?>
                            <span class="pausatf-meta"><?php
                                /* translators: %s is the number of events for this athlete. */
                                echo esc_html(sprintf(_n('%s event', '%s events', $count, 'pausatf-results'), number_format_i18n($count)));
                            ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Render embeddable widget (for external sites)
     *
     * [pausatf_embed event_id="123" width="600" height="400"]
     */
    public function render_embeddable_widget(array $atts): string {
        $atts = shortcode_atts([
            'event_id' => 0,
            'type' => 'results', // results, leaderboard, athlete
            'width' => '100%',
            'height' => '400',
            'theme' => 'light',
        ], $atts);

        $embed_url = add_query_arg([
            'pausatf_embed' => '1',
            'event_id' => $atts['event_id'],
            'type' => $atts['type'],
            'theme' => $atts['theme'],
        ], home_url());

        return sprintf(
            '<div class="pausatf-embed-widget"><iframe src="%s" title="%s" width="%s" height="%s" frameborder="0" style="border: 1px solid #ddd; border-radius: 4px;"></iframe></div>',
            esc_url($embed_url),
            esc_attr__('Embedded PAUSATF results', 'pausatf-results'),
            esc_attr($atts['width']),
            esc_attr($atts['height'])
        );
    }

    /**
     * AJAX handler for filtering results
     */
    public function ajax_filter_results(): void {
        check_ajax_referer('pausatf_frontend', 'nonce');

        $event_id = filter_var($_POST['event_id'] ?? 0, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        $division = self::filter_text($_POST['division'] ?? '', 50);
        $search = self::filter_text($_POST['search'] ?? '', 255);
        if (!$event_id || $division === null || $search === null) {
            wp_send_json_error(['message' => __('Invalid results filters.', 'pausatf-results')], 400);
        }

        $results = PublicResults::table_rows($event_id, $division, $search, 501);
        $more = count($results) > 500;
        if ($more) {
            array_pop($results);
        }
        $response = ['count' => count($results), 'has_more' => $more];
        if (($_POST['format'] ?? '') === 'rows') {
            foreach ($results as $index => $row) {
                $results[$index]['points_label'] = self::points_label($row['points'] ?? null);
            }
            $response['rows'] = $results;
        } else {
            // Keep the original HTML response for existing third-party callers.
            $response['html'] = $this->render_results_rows($results);
        }
        wp_send_json_success($response);
    }

    private static function points_label(mixed $points): string {
        return is_numeric($points) ? number_format_i18n((float) $points, 1) : '-';
    }

    /** @param list<array<string,mixed>> $results */
    private function render_results_rows(array $results): string {
        ob_start();
        foreach ($results as $result) {
            ?>
            <tr data-division="<?php echo esc_attr($result['division'] ?? ''); ?>"
                data-name="<?php echo esc_attr(strtolower($result['athlete_name'])); ?>"
                data-club="<?php echo esc_attr(strtolower($result['club'] ?? '')); ?>">
                <td><?php echo esc_html($result['place'] ?? '-'); ?></td>
                <td><strong><?php echo esc_html($result['athlete_name']); ?></strong></td>
                <td><?php echo esc_html($result['athlete_age'] ?? '-'); ?></td>
                <td><?php echo esc_html($result['division'] ?? '-'); ?></td>
                <td><?php echo esc_html($result['time_display'] ?? '-'); ?></td>
                <td data-value="<?php echo esc_attr($result['points'] ?? ''); ?>"><?php
                    echo esc_html(self::points_label($result['points'] ?? null));
                ?></td>
                <td><?php echo esc_html($result['club'] ?? '-'); ?></td>
            </tr>
            <?php
        }
        return ob_get_clean() ?: '';
    }
}

// The component file is loaded during the main plugin's `init` callback, after
// `plugins_loaded` has already fired. Initialize immediately in that case so
// public shortcodes are available on normal frontend requests.
if (did_action('plugins_loaded')) {
    FrontendDisplay::instance();
} else {
    add_action('plugins_loaded', function() {
        FrontendDisplay::instance();
    });
}
