<?php
/**
 * Data Exporter - CSV and PDF export functionality
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Exports results data to various formats
 */
class DataExporter {
    private static ?DataExporter $instance = null;

    public static function instance(): DataExporter {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('template_redirect', [$this, 'handle_export_request'], 0);
        add_action('wp_ajax_pausatf_export', [$this, 'ajax_export']);
    }

    /**
     * Handle export request via query param
     */
    public function handle_export_request(): void {
        if (!isset($_GET['pausatf_export'])) {
            return;
        }

        $nonce = $_GET['_wpnonce'] ?? '';
        if (!is_string($nonce) || !wp_verify_nonce(wp_unslash($nonce), 'pausatf_export')) {
            wp_die(esc_html__('Invalid download request.', 'pausatf-results'), '', ['response' => 403]);
        }

        $format = $_GET['pausatf_export'];
        $event_id = $_GET['event_id'] ?? '0';
        $athlete = $_GET['athlete'] ?? '';
        if (!in_array($format, ['csv', 'pdf'], true) || !is_string($athlete)
            || !self::valid_event_id($event_id)) {
            wp_die(esc_html__('Invalid export parameters.', 'pausatf-results'), '', ['response' => 400]);
        }
        $event_id = (int) $event_id;
        $filter = sanitize_text_field(wp_unslash($athlete));
        if ($athlete !== '' && $filter === '') {
            wp_die(esc_html__('Invalid athlete filter.', 'pausatf-results'), '', ['response' => 400]);
        }

        switch ($format) {
            case 'csv':
                $this->export_csv($event_id, $filter);
                break;
            case 'pdf':
                $this->export_pdf($event_id, $filter);
                break;
        }
        exit;
    }

    /**
     * AJAX export handler
     */
    public function ajax_export(): void {
        check_ajax_referer('pausatf_export', 'nonce');

        $format = $_POST['format'] ?? 'csv';
        $event_id = $_POST['event_id'] ?? '0';
        if (!in_array($format, ['csv', 'pdf'], true) || !self::valid_event_id($event_id)) {
            wp_send_json_error(['message' => __('Invalid export parameters.', 'pausatf-results')], 400);
        }
        $event_id = (int) $event_id;
        if ($event_id && !PublicResults::post($event_id)) {
            wp_send_json_error(['message' => __('Event not found.', 'pausatf-results')], 404);
        }
        wp_send_json_success(['url' => self::get_export_url($format, $event_id)]);
    }

    /** Zero selects the archive. Preserve leading zeroes but reject integer overflow. */
    private static function valid_event_id(mixed $value): bool {
        if (!is_string($value) || !ctype_digit($value)) {
            return false;
        }
        $canonical = ltrim($value, '0');
        return $canonical === '' || (string) (int) $canonical === $canonical;
    }

    /** Protect spreadsheet consumers without changing the stored value. */
    private static function csv_text(?string $text): string {
        $text ??= '';
        if (preg_match('/^[\p{Z}\p{Cf}\s]*[=+@＝＋＠－\-\t\r\n]/u', $text)) {
            return "'" . $text;
        }
        return $text;
    }

    /**
     * Export to CSV
     *
     * @param int    $event_id Event ID (0 for all)
     * @param string $athlete Athlete name filter
     */
    public function export_csv(int $event_id = 0, string $athlete = ''): void {
        $results = $this->get_export_data($event_id, $athlete);

        $filename = $this->generate_filename('csv', $event_id);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        nocache_headers();

        $output = fopen('php://output', 'w');

        // UTF-8 BOM for Excel compatibility
        fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

        // Headers
        fputcsv($output, [
            'Place',
            'Name',
            'Age',
            'Division',
            'Time',
            'Points',
            'Club',
            'Bib',
            'Event',
            'Date',
        ], escape: '');

        // Data
        foreach ($results as $row) {
            fputcsv($output, [
                $row['place'] ?? '',
                self::csv_text($row['athlete_name'] ?? ''),
                $row['athlete_age'] ?? '',
                self::csv_text($row['division'] ?? ''),
                self::csv_text($row['time_display'] ?? ''),
                $row['points'] ?? '',
                self::csv_text($row['club'] ?? ''),
                self::csv_text($row['bib'] ?? ''),
                self::csv_text($row['event_name'] ?? ''),
                self::csv_text($row['event_date'] ?? ''),
            ], escape: '');
        }

        fclose($output);
    }

    /**
     * Export to PDF (simple HTML-based PDF)
     *
     * @param int    $event_id Event ID
     * @param string $athlete Athlete name filter
     */
    public function export_pdf(int $event_id = 0, string $athlete = ''): void {
        $results = $this->get_export_data($event_id, $athlete);

        $event_name = $event_id ? get_the_title($event_id) : __('All Results', 'pausatf-results');

        // Simple HTML to PDF using browser print
        header('Content-Type: text/html; charset=utf-8');
        nocache_headers();

        ?>
        <!DOCTYPE html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title><?php echo esc_html($event_name); ?> - <?php esc_html_e('Results', 'pausatf-results'); ?></title>
            <style>
                body { font-family: Arial, sans-serif; font-size: 10pt; }
                h1 { font-size: 14pt; margin-bottom: 5px; }
                table { width: 100%; border-collapse: collapse; margin-top: 10px; }
                th, td { border: 1px solid #333; padding: 4px 6px; text-align: left; }
                th { background: #f0f0f0; font-weight: bold; }
                tr:nth-child(even) { background: #f9f9f9; }
                .print-btn { margin: 10px 0; }
                button { min-height: 32px; margin-block: 4px; }
                .results-scroll[tabindex] { overflow-x: auto; }
                :focus-visible { outline: 3px solid #174885; outline-offset: 2px; }
                @media print {
                    .print-btn { display: none; }
                    .results-scroll[tabindex] { overflow: visible; }
                }
            </style>
        </head>
        <body>
        <main>
            <div class="print-btn">
                <button onclick="window.print()"><?php esc_html_e('Print / Save as PDF', 'pausatf-results'); ?></button>
                <button onclick="window.close()"><?php esc_html_e('Close', 'pausatf-results'); ?></button>
            </div>

            <h1><?php echo esc_html($event_name); ?></h1>
            <p><?php
                /* translators: %s: Local date and time of the export. */
                echo esc_html(sprintf(__('Generated on %s', 'pausatf-results'), wp_date(get_option('date_format') . ' ' . get_option('time_format'))));
            ?></p>

            <section class="results-scroll" aria-labelledby="results-caption">
            <table>
                <caption id="results-caption"><?php esc_html_e('Competition results', 'pausatf-results'); ?></caption>
                <thead>
                    <tr>
                        <th scope="col"><?php esc_html_e('Place', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Name', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Age', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Division', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Time', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Points', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Club', 'pausatf-results'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($results as $row) : ?>
                        <tr>
                            <td><?php echo esc_html($row['place'] ?? ''); ?></td>
                            <td><?php echo esc_html($row['athlete_name'] ?? ''); ?></td>
                            <td><?php echo esc_html($row['athlete_age'] ?? ''); ?></td>
                            <td><?php echo esc_html($row['division'] ?? ''); ?></td>
                            <td><?php echo esc_html($row['time_display'] ?? ''); ?></td>
                            <td><?php echo esc_html($row['points'] ?? ''); ?></td>
                            <td><?php echo esc_html($row['club'] ?? ''); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </section>
        </main>
        <script>
            // Without scripting the document itself can scroll to the last column.
            const region = document.querySelector('.results-scroll');
            const table = region.querySelector('table');
            function updateScrollFocus() {
                if (table.scrollWidth > region.clientWidth) {
                    region.tabIndex = 0;
                } else {
                    region.removeAttribute('tabindex');
                }
            }
            updateScrollFocus();
            if ('ResizeObserver' in window) {
                const observer = new ResizeObserver(updateScrollFocus);
                observer.observe(region);
                observer.observe(table);
            } else {
                window.addEventListener('resize', updateScrollFocus);
            }
        </script>
        </body>
        </html>
        <?php
    }

    /**
     * Get data for export
     */
    private function get_export_data(int $event_id = 0, string $athlete = ''): array {
        global $wpdb;
        $table = $wpdb->prefix . 'pausatf_results';

        if ($event_id && !PublicResults::post($event_id)) {
            wp_die(esc_html__('Event not found.', 'pausatf-results'), '', ['response' => 404]);
        }

        $where = ['1=1'];
        $params = [];

        if ($event_id) {
            $where[] = 'r.event_id = %d';
            $params[] = $event_id;
        }

        if ($athlete !== '') {
            $where[] = 'r.athlete_name LIKE %s';
            $params[] = '%' . $wpdb->esc_like($athlete) . '%';
        }

        $where_clause = implode(' AND ', $where);

        $query = "SELECT r.event_id, r.place, r.athlete_name, r.athlete_age, r.division, r.time_display,
                         r.points, r.club, r.bib, p.post_title AS event_name
                  FROM {$table} r
                  " . PublicResults::event_join() . "
                  WHERE {$where_clause}
                  ORDER BY " . PublicResults::PLACE_ORDER;

        // Keep the existing archive-wide bound. A single event needs every finisher.
        if (!$event_id) {
            $query .= ' LIMIT 10001';
        }
        $rows = $wpdb->get_results($params ? $wpdb->prepare($query, ...$params) : $query, ARRAY_A);
        if ($wpdb->last_error !== '') {
            wp_die(esc_html__('Could not load results.', 'pausatf-results'), '', ['response' => 500]);
        }
        if (!$event_id && count($rows) > 10000) {
            wp_die(esc_html__('More than 10,000 results match. Choose one event or narrow the athlete filter.', 'pausatf-results'), '', ['response' => 413]);
        }
        // Read each calendar entry once. Joining repeated post metadata can multiply finishers.
        $dates = array_fill_keys(array_column($rows, 'event_id'), '');
        if ($dates) {
            $ids = array_keys($dates);
            if (update_meta_cache('post', $ids) === false || $wpdb->last_error !== '') {
                wp_die(esc_html__('Could not load event dates.', 'pausatf-results'), '', ['response' => 500]);
            }
            foreach ($ids as $id) {
                $dates[$id] = EventDate::get((int) $id);
            }
            foreach ($rows as $index => $row) {
                $rows[$index]['event_date'] = $dates[$row['event_id']];
            }
            if (count($dates) > 1) {
                // PHP sorting is stable, preserving place and result ID within a day.
                usort($rows, static fn($a, $b) => strcmp($b['event_date'], $a['event_date']));
            }
        }
        return $rows;
    }

    /**
     * Generate export filename
     */
    private function generate_filename(string $extension, int $event_id = 0): string {
        if ($event_id) {
            $event_name = sanitize_file_name(get_the_title($event_id));
            return "pausatf-{$event_name}-results.{$extension}";
        }
        return 'pausatf-results-' . wp_date('Y-m-d') . '.' . $extension;
    }

    /**
     * Get export URL
     *
     * @param string $format csv or pdf
     * @param int    $event_id Optional event ID
     * @return string Export URL
     */
    public static function get_export_url(string $format, int $event_id = 0): string {
        return add_query_arg([
            'pausatf_export' => $format,
            'event_id' => $event_id,
            '_wpnonce' => wp_create_nonce('pausatf_export'),
        ], home_url());
    }
}

// The feature loader includes this file during init, after plugins_loaded.
DataExporter::instance();
