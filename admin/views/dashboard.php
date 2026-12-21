<?php
/**
 * Admin Dashboard View
 *
 * @package PAUSATF\Results
 */

use PAUSATF\Results\JetpackShell;
use PAUSATF\Results\Storage\ResultsRepository;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/../../includes/class-jetpack-shell.php';

global $wpdb;

// Get stats
$events_count = wp_count_posts('pausatf_event')->publish ?? 0;
$athletes_count = wp_count_posts('pausatf_athlete')->publish ?? 0;
$results_count = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}pausatf_results");
$recent_imports = (new ResultsRepository())->get_import_history(10);
?>

<?php
JetpackShell::open_page(
    'pausatf-results',
    __('PAUSATF Results Manager', 'pausatf-results'),
    __('Competition results, athlete profiles, and legacy archive ingestion', 'pausatf-results')
);
?>

    <div class="pausatf-dashboard">
        <!-- Stats Cards -->
        <div class="pausatf-stats-grid">
            <div class="pausatf-stat-card">
                <span class="dashicons dashicons-calendar-alt"></span>
                <div class="pausatf-stat-content">
                    <strong><?php echo number_format($events_count); ?></strong>
                    <span><?php esc_html_e('Events', 'pausatf-results'); ?></span>
                </div>
            </div>

            <div class="pausatf-stat-card">
                <span class="dashicons dashicons-groups"></span>
                <div class="pausatf-stat-content">
                    <strong><?php echo number_format($athletes_count); ?></strong>
                    <span><?php esc_html_e('Athletes', 'pausatf-results'); ?></span>
                </div>
            </div>

            <div class="pausatf-stat-card">
                <span class="dashicons dashicons-chart-line"></span>
                <div class="pausatf-stat-content">
                    <strong><?php echo number_format($results_count); ?></strong>
                    <span><?php esc_html_e('Individual Results', 'pausatf-results'); ?></span>
                </div>
            </div>
        </div>

        <!-- Quick Actions -->
        <div class="pausatf-section">
            <h2><?php esc_html_e('Quick Actions', 'pausatf-results'); ?></h2>
            <p>
                <a href="<?php echo admin_url('admin.php?page=pausatf-results-import'); ?>" class="button button-primary">
                    <?php esc_html_e('Import Results', 'pausatf-results'); ?>
                </a>
                <a href="<?php echo admin_url('edit.php?post_type=pausatf_event'); ?>" class="button">
                    <?php esc_html_e('View Events', 'pausatf-results'); ?>
                </a>
                <a href="<?php echo admin_url('edit.php?post_type=pausatf_athlete'); ?>" class="button">
                    <?php esc_html_e('View Athletes', 'pausatf-results'); ?>
                </a>
            </p>
        </div>

        <!-- Recent Imports -->
        <div class="pausatf-section">
            <h2><?php esc_html_e('Recent Imports', 'pausatf-results'); ?></h2>

            <p><a href="<?php echo esc_url(admin_url('admin.php?page=pausatf-results-import&review=completed')); ?>">
                <?php esc_html_e('Review import sources', 'pausatf-results'); ?>
            </a></p>
            <?php if (empty($recent_imports)) : ?>
                <p><?php esc_html_e('No imports yet. Use the Import page to add results.', 'pausatf-results'); ?></p>
            <?php else : ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Source', 'pausatf-results'); ?></th>
                            <th><?php esc_html_e('Status', 'pausatf-results'); ?></th>
                            <th><?php esc_html_e('Records', 'pausatf-results'); ?></th>
                            <th><?php esc_html_e('Date', 'pausatf-results'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recent_imports as $import) : ?>
                            <tr>
                                <td>
                                    <code><?php echo esc_html(basename($import['source_url'])); ?></code>
                                </td>
                                <td>
                                    <span class="pausatf-status pausatf-status-<?php echo esc_attr($import['status']); ?>">
                                        <?php echo esc_html(ucfirst($import['status'])); ?>
                                    </span>
                                </td>
                                <td><?php echo number_format($import['records_imported']); ?></td>
                                <td><?php echo esc_html($import['created_at']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <!-- Data Source Info -->
        <div class="pausatf-section">
            <h2><?php esc_html_e('Legacy Data Source', 'pausatf-results'); ?></h2>
            <p>
                <?php esc_html_e('Import results from:', 'pausatf-results'); ?>
                <a href="https://www.pausatf.org/data/" target="_blank">
                    https://www.pausatf.org/data/
                </a>
            </p>
            <p class="description">
                <?php esc_html_e('Available years: 1994-2025. Formats include HTML tables, PRE-formatted text, and Microsoft Word HTML.', 'pausatf-results'); ?>
            </p>
        </div>
    </div>
<?php JetpackShell::close_page(); ?>
