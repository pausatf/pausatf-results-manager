<?php
/**
 * Athlete Dashboard
 *
 * Personal portal showing results, PRs, rankings, and upcoming events
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Athlete dashboard functionality
 */
class AthleteDashboard {
    /**
     * Initialize dashboard
     */
    public function register_hooks(): void {
        add_shortcode('pausatf_athlete_dashboard', [$this, 'render_dashboard']);
        add_action('wp_ajax_pausatf_dashboard_data', [$this, 'ajax_get_dashboard_data']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
    }

    /**
     * Enqueue dashboard assets
     */
    public function enqueue_assets(): void {
        if (is_page() && has_shortcode(get_post(null)->post_content ?? '', 'pausatf_athlete_dashboard')) {
            // Keep the existing localized API contract without requesting absent assets.
            wp_register_script('pausatf-dashboard', false, [], PAUSATF_RESULTS_VERSION, true);
            wp_enqueue_script('pausatf-dashboard');
            wp_localize_script('pausatf-dashboard', 'pausatfDashboard', [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('pausatf_dashboard'),
            ]);
        }
    }

    /**
     * Render dashboard shortcode
     * @param array<string,mixed>|string $atts
     */
    public function render_dashboard(array|string $atts = []): string {
        if (!is_user_logged_in()) {
            return sprintf('<p class="pausatf-login-prompt"><a href="%s">%s</a></p>',
                esc_url(wp_login_url(get_permalink() ?: '')), esc_html__('Log in to view your athlete dashboard.', 'pausatf-results'));
        }

        $user_id = get_current_user_id();
        $athlete_id = PublicResults::linked_athlete($user_id);

        if (!$athlete_id) {
            return $this->render_claim_prompt();
        }

        $data = $this->get_dashboard_data($athlete_id);
        if (!$data) {
            return $this->render_claim_prompt();
        }

        wp_enqueue_style('pausatf-frontend');
        $sections = [
            'results' => __('Recent results', 'pausatf-results'),
            'prs' => __('Personal records', 'pausatf-results'),
            'rankings' => __('Division rankings', 'pausatf-results'),
            'records' => __('Association records', 'pausatf-results'),
            'settings' => __('Account details', 'pausatf-results'),
        ];
        $prefix = wp_unique_id('pausatf-dashboard-');
        ob_start();
        ?>
        <div class="pausatf-athlete-dashboard" data-athlete-id="<?php echo (int) $athlete_id; ?>">
            <div class="dashboard-header">
                <?php if (has_post_thumbnail($athlete_id)) : ?>
                    <?php echo get_the_post_thumbnail($athlete_id, 'thumbnail'); ?>
                <?php endif; ?>
                <h2><?php echo esc_html($data['display_name']); ?></h2>
                <?php if ($data['club']) : ?><p><?php echo esc_html($data['club']); ?></p><?php endif; ?>
                <?php if ($data['usatf_member']) : ?><p><?php esc_html_e('USATF Member', 'pausatf-results'); ?></p><?php endif; ?>
                <dl class="quick-stats">
                    <dt><?php esc_html_e('Events', 'pausatf-results'); ?></dt>
                    <dd><?php echo esc_html(number_format_i18n($data['total_races'])); ?></dd>
                    <dt><?php echo esc_html($sections['prs']); ?></dt>
                    <dd><?php echo esc_html(number_format_i18n($data['total_prs'])); ?></dd>
                    <dt><?php echo esc_html($sections['records']); ?></dt>
                    <dd><?php echo esc_html(number_format_i18n($data['records_held'])); ?></dd>
                </dl>
            </div>
            <nav class="dashboard-nav" aria-label="<?php echo esc_attr__('Athlete dashboard', 'pausatf-results'); ?>">
                <ul>
                    <?php foreach ($sections as $key => $label) : ?>
                        <li><a href="#<?php echo esc_attr($prefix . $key); ?>"><?php echo esc_html($label); ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </nav>
            <div class="dashboard-content">
                <h3 id="<?php echo esc_attr($prefix); ?>results"><?php echo esc_html($sections['results']); ?></h3>
                <?php if (!$data['recent_results']) : ?>
                    <p><?php esc_html_e('No recent results.', 'pausatf-results'); ?></p>
                <?php else : ?>
                    <ul class="results-list">
                        <?php foreach ($data['recent_results'] as $result) : ?>
                            <li>
                                <a href="<?php echo esc_url(get_permalink((int) $result['event_id']) ?: ''); ?>"><?php echo esc_html($result['event_name']); ?></a>
                                <?php echo esc_html($result['event_date'] ?? ''); ?>
                                <?php echo esc_html($result['time_display'] ?? ''); ?>
                                <?php if ($result['place']) : ?>#<?php echo (int) $result['place']; ?><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <h3 id="<?php echo esc_attr($prefix); ?>prs"><?php echo esc_html($sections['prs']); ?></h3>
                <?php if (!$data['prs']) : ?>
                    <p><?php esc_html_e('No personal records available.', 'pausatf-results'); ?></p>
                <?php else : ?>
                    <ul class="pr-list">
                        <?php foreach ($data['prs'] as $event => $pr) : ?>
                            <li><?php echo esc_html(implode(' · ', [$event, $pr['time_display'], $pr['event_name'], $pr['date']])); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <h3 id="<?php echo esc_attr($prefix); ?>rankings"><?php echo esc_html($sections['rankings']); ?></h3>
                <?php if (!$data['rankings']) : ?>
                    <p><?php esc_html_e('No rankings available.', 'pausatf-results'); ?></p>
                <?php else : ?>
                    <ul class="rankings-list">
                        <?php foreach ($data['rankings'] as $rank) : ?>
                            <li><?php echo esc_html(implode(' · ', array_filter([
                                $rank['event'], $rank['division_code'], $rank['venue_type'],
                                match ($rank['ranking_type']) {
                                    'seasonal' => __('Seasonal', 'pausatf-results'),
                                    'age_graded' => __('Age graded', 'pausatf-results'),
                                    default => __('All time', 'pausatf-results'),
                                },
                                $rank['season_year'], '#' . $rank['rank_position'], $rank['best_performance_display'],
                            ], static fn($field) => $field !== null && $field !== ''))); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <h3 id="<?php echo esc_attr($prefix); ?>records"><?php echo esc_html($sections['records']); ?></h3>
                <?php if (!$data['records']) : ?>
                    <p><?php esc_html_e('No association records available.', 'pausatf-results'); ?></p>
                <?php else : ?>
                    <ul class="records-grid">
                        <?php foreach ($data['records'] as $record) : ?>
                            <li><?php echo esc_html(implode(' · ', [
                                $record['event'], $record['division_code'], $record['venue_type'], $record['record_type'],
                                $record['performance_display'], $record['record_date'],
                            ])); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <h3 id="<?php echo esc_attr($prefix); ?>settings"><?php echo esc_html($sections['settings']); ?></h3>
                <dl>
                    <dt><?php esc_html_e('USATF number', 'pausatf-results'); ?></dt>
                    <dd><?php echo esc_html($data['usatf_number'] ?: '—'); ?></dd>
                    <dt>Strava</dt>
                    <dd>
                        <?php if ($data['strava_connected']) : ?>
                            <?php esc_html_e('Connected', 'pausatf-results'); ?>
                        <?php elseif ($data['strava_connect_url']) : ?>
                            <a href="<?php echo esc_url($data['strava_connect_url']); ?>"><?php esc_html_e('Connect Strava', 'pausatf-results'); ?></a>
                        <?php else : ?>
                            <?php esc_html_e('Not connected', 'pausatf-results'); ?>
                        <?php endif; ?>
                    </dd>
                    <dt>Athlinks</dt>
                    <dd><?php echo $data['athlinks_connected'] ? esc_html__('Connected', 'pausatf-results') : esc_html__('Not connected', 'pausatf-results'); ?></dd>
                    <dt><?php esc_html_e('Email for new results', 'pausatf-results'); ?></dt>
                    <dd><?php echo $data['notify_new_results'] ? esc_html__('On', 'pausatf-results') : esc_html__('Off', 'pausatf-results'); ?></dd>
                    <dt><?php esc_html_e('Email for ranking changes', 'pausatf-results'); ?></dt>
                    <dd><?php echo $data['notify_rankings'] ? esc_html__('On', 'pausatf-results') : esc_html__('Off', 'pausatf-results'); ?></dd>
                </dl>
            </div>
        </div>
        <?php
        return ob_get_clean() ?: '';
    }

    /**
     * Render claim prompt for unlinked users
     */
    private function render_claim_prompt(): string {
        if (class_exists(AthleteClaim::class, false)) {
            return AthleteClaim::instance()->render_claim_form();
        }
        return '<p>' . esc_html__('Contact an administrator to link your athlete profile.', 'pausatf-results') . '</p>';
    }

    /** @return array<string,mixed> */
    public function get_dashboard_data(int $athlete_id): array {
        global $wpdb;
        $user_id = get_current_user_id();
        if (PublicResults::linked_athlete($user_id) !== $athlete_id) {
            return [];
        }

        $results_table = $wpdb->prefix . 'pausatf_results';
        $records_table = $wpdb->prefix . 'pausatf_records';
        $rankings_table = $wpdb->prefix . 'pausatf_rankings';

        $join = PublicResults::event_join();
        $history = $this->performance_history($athlete_id);
        $total = count(array_unique(array_column($history, 'event_id')));
        $prs = $this->get_athlete_prs($history);
        $recent_results = $this->recent_results($athlete_id, $history);
        $rankings = [];
        if (class_exists(RankingSystem::class, false)) {
            [$visible, $visible_params] = AgeGrading::rankings_where();
            $rankings = $wpdb->get_results($wpdb->prepare(
                "SELECT id, event, division_code, rank_position, best_performance_display,
                     ranking_type, season_year, venue_type, gender, best_performance, best_date, best_result_id FROM {$rankings_table} k
                 WHERE k.athlete_id = %d AND {$visible} AND (k.best_result_id IS NULL OR EXISTS (
                     SELECT 1 FROM {$results_table} r $join WHERE r.id = k.best_result_id AND r.athlete_id = k.athlete_id
                 )) ORDER BY rank_position, id",
                $athlete_id,
                ...$visible_params
            ), ARRAY_A);
        }
        $records = [];
        if (class_exists(RecordsDatabase::class, false)) {
            $records = $wpdb->get_results($wpdb->prepare(
                "SELECT id, event, division_code, performance_display, record_date,
                     record_type, venue_type, gender, performance, competition, location, source_result_id FROM {$records_table} a
                 WHERE a.athlete_id = %d AND verified = 1 AND (a.source_result_id IS NULL OR EXISTS (
                     SELECT 1 FROM {$results_table} r $join WHERE r.id = a.source_result_id AND r.athlete_id = a.athlete_id
                 )) ORDER BY record_date DESC, id",
                $athlete_id
            ), ARRAY_A);
        }

        $strava = class_exists(Integrations\StravaSync::class, false) ? new Integrations\StravaSync() : null;
        return [
            'athlete_id' => $athlete_id,
            'display_name' => get_the_title($athlete_id),
            'club' => get_post_meta($athlete_id, '_pausatf_club', true),
            'usatf_member' => (bool) get_post_meta($athlete_id, '_pausatf_usatf_verified', true),
            'usatf_number' => get_post_meta($athlete_id, '_pausatf_usatf_number', true),
            'usatf_verified' => (bool) get_post_meta($athlete_id, '_pausatf_usatf_verified', true),
            'total_races' => (int) $total,
            'total_prs' => count($prs),
            'records_held' => count($records),
            'recent_results' => PublicResults::project($recent_results, history: true),
            'prs' => $prs,
            'rankings' => $rankings,
            'records' => $records,
            'strava_connected' => $strava?->is_connected($user_id) ?? false,
            'strava_connect_url' => $strava?->is_configured() ? $strava->get_auth_url($user_id) : '',
            'athlinks_connected' => (bool) get_post_meta($athlete_id, '_pausatf_athlinks_id', true),
            'notify_new_results' => (bool) get_user_meta($user_id, '_pausatf_notify_results', true),
            'notify_rankings' => (bool) get_user_meta($user_id, '_pausatf_notify_rankings', true),
        ];
    }

    /**
     * Fetch calendar keys together, keeping the first value per key as
     * get_post_meta does. Only the 20 recent performances need full details.
     * @return list<array<string,mixed>>
     */
    private function performance_history(int $athlete_id): array {
        global $wpdb;
        $entries = $wpdb->get_results($wpdb->prepare(
            "SELECT r.id, r.event_id, r.time_seconds, r.time_display, p.post_title AS event_name,
                    em.meta_key, em.meta_value
             FROM {$wpdb->prefix}pausatf_results r " . PublicResults::event_join() . "
             LEFT JOIN {$wpdb->postmeta} em ON em.post_id = r.event_id AND em.meta_key IN (%s, %s, %s)
             WHERE r.athlete_id = %d ORDER BY r.id DESC, em.meta_id",
            EventDate::START_META, EventDate::LEGACY_META, EventDate::TIMEZONE_META, $athlete_id
        ), ARRAY_A);
        $history = [];
        $dates = [];
        foreach ($entries as $row) {
            $id = $row['id'];
            $history[$id] ??= $row;
            $dates[$id][$row['meta_key'] ?? ''] ??= (string) $row['meta_value'];
        }
        foreach ($history as $id => &$row) {
            $meta = $dates[$id];
            $row['event_date'] = EventDate::from_meta(
                $meta[EventDate::START_META] ?? '', $meta[EventDate::LEGACY_META] ?? '', $meta[EventDate::TIMEZONE_META] ?? ''
            );
            unset($row['meta_key'], $row['meta_value']);
        }
        unset($row);
        return PublicResults::display_times(array_values($history), true);
    }

    /**
     * @param list<array<string,mixed>> $history
     * @return list<array<string,mixed>>
     */
    private function recent_results(int $athlete_id, array $history): array {
        global $wpdb;
        if (!$history) {
            return [];
        }
        // Preserve descending result IDs when multiple performances share a day.
        usort($history, static fn($a, $b) => $b['event_date'] <=> $a['event_date']);
        $window = array_slice($history, 0, 20);
        $ids = array_column($window, 'id');
        $slots = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT r.*, p.post_title AS event_name FROM {$wpdb->prefix}pausatf_results r "
            . PublicResults::event_join() . " WHERE r.athlete_id = %d AND r.id IN ($slots)",
            $athlete_id, ...$ids
        ), ARRAY_A);
        $details = array_column($rows ?: [], null, 'id');
        $recent = [];
        foreach ($window as $entry) {
            $row = $details[$entry['id']] ?? null;
            if ($row && $row['event_id'] === $entry['event_id']) {
                $row['event_date'] = $entry['event_date'] ?: null;
                $recent[] = $row;
            }
        }
        return PublicResults::display_times($recent, true);
    }

    private static function distance(string $title): ?string {
        $title = preg_replace(['/\s+/u', '/\p{Pd}/u'], [' ', '-'], $title) ?? '';
        // Count unsupported distances too. A mile at a 5K meet cannot establish a 5K record.
        $units = '(?:kilometers?|kilometres?|km?|miles?|mi|meters?|metres?|m)';
        $number = '(?<![\d.])\d+(?:\.\d+)?';
        $distance = $number . '[ -]?' . $units . '\b';
        // Reject shared units (5/10K) without treating ordinary calendar dates as races.
        $separator = ' ?(?:[\/&,+-]|and\b|or\b) ?';
        if (preg_match('/\brelays?\b/i', $title)
            || preg_match('/\bhalf ?(?:[\/&,+]|and\b|or\b)/i', $title)
            || preg_match("/$number$separator$distance/i", $title)) {
            return null;
        }
        $race = '\b(?:(?:half[ -])?marathon|mile)\b';
        $miles = '(?<![\d.])(?:13\.1|26\.2)\b';
        if (preg_match_all("/$distance|$miles|$race/i", $title, $matches) !== 1) {
            return null;
        }
        $label = strtolower(str_replace([' ', '-'], '', $matches[0][0]));
        return match ($label) {
            '5k', '5km' => '5K',
            '10k', '10km' => '10K',
            'halfmarathon', '13.1', '13.1mi', '13.1mile', '13.1miles' => 'Half Marathon',
            'marathon', '26.2', '26.2mi', '26.2mile', '26.2miles' => 'Marathon',
            '10mile', '10miles', '10mi' => '10 Miles',
            default => null,
        };
    }

    /**
     * @param list<array<string,mixed>> $results
     * @return array<string,array<string,mixed>>
     */
    private function get_athlete_prs(array $results): array {
        $prs = [];
        $marks = [];
        foreach ($results as $result) {
            $clock = trim((string) $result['time_display']);
            if (!preg_match('/^\d+(?::[0-5]\d){0,2}(?:\.\d+)?$/D', $clock)) {
                continue;
            }
            $event = self::distance($result['event_name']);
            $elapsed = 0.0;
            foreach (explode(':', $clock) as $part) {
                $elapsed = $elapsed * 60 + (float) $part;
            }
            if ($event === null || $elapsed <= 0 || $elapsed > ($marks[$event] ?? INF)) {
                continue;
            }
            $marks[$event] = $elapsed;
            $prs[$event] = [
                'time_seconds' => $result['time_seconds'],
                'time_display' => $result['time_display'],
                'event_name' => $result['event_name'],
                'date' => $result['event_date'],
                'is_recent' => strtotime($result['event_date']) > strtotime('-30 days'),
                'age_graded' => null,
            ];
        }
        uksort($prs, static fn($a, $b) => $marks[$a] <=> $marks[$b]);
        return $prs;
    }

    /**
     * AJAX handler for dashboard data
     */
    public function ajax_get_dashboard_data(): void {
        check_ajax_referer('pausatf_dashboard', 'nonce');

        $athlete_id = filter_var($_POST['athlete_id'] ?? 0, FILTER_VALIDATE_INT);
        $data = $athlete_id ? $this->get_dashboard_data($athlete_id) : [];
        if (!$data) {
            wp_send_json_error(__('Profile unavailable.', 'pausatf-results'), 403);
        }
        wp_send_json_success($data);
    }
}

// Initialize
(new AthleteDashboard())->register_hooks();
