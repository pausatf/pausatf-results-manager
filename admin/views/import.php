<?php
/**
 * Admin Import View
 *
 * @package PAUSATF\Results
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!current_user_can('manage_options')) {
    wp_die(esc_html__('You cannot import results.', 'pausatf-results'), '', ['response' => 403]);
}

$current_year = (int) wp_date('Y');
$verified = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && is_string($_POST['_wpnonce'] ?? null)
    && wp_verify_nonce($_POST['_wpnonce'], 'pausatf_import');

// Handle form submissions
$message = '';
$message_type = '';

if (isset($_POST['pausatf_import_url']) && $verified) {
    $url = esc_url_raw($_POST['import_url'] ?? '');

    if ($url) {
        $importer = new \PAUSATF\Results\ResultsImporter();
        $result = $importer->import_from_url($url);

        if ($result['success']) {
            $message = sprintf(
                __('Successfully imported %d results from "%s"', 'pausatf-results'),
                $result['records_imported'],
                $result['event_name'] ?? 'Unknown Event'
            );
            $message_type = 'success';
        } else {
            $message = __('Import failed: ', 'pausatf-results') . ($result['error'] ?? 'Unknown error');
            $message_type = 'error';
        }
    }
}

// The same year argument identifies a queued job in WP-Cron.
if (isset($_POST['pausatf_batch_import'])) {
    $raw_year = $_POST['batch_year'] ?? null;
    $year = is_string($raw_year) && preg_match('/^[0-9]{4}$/D', $raw_year) ? (int) $raw_year : 0;
    $message_type = 'error';
    if (!$verified) {
        $message = __('Could not verify this request. Reload the page and try again.', 'pausatf-results');
    } elseif ($year < 1994 || $year > $current_year) {
        $message = __('Select a listed year for the batch import.', 'pausatf-results');
    } elseif (wp_next_scheduled('pausatf_batch_import', [$year])) {
        $message = __('A batch import is already queued for that year.', 'pausatf-results');
        $message_type = 'info';
    } elseif (wp_schedule_single_event(time(), 'pausatf_batch_import', [$year])
        && wp_get_scheduled_event('pausatf_batch_import', [$year])) {
        /* translators: %d: Competition year. */
        $message = sprintf(__('Batch import queued for year %d. Check import history for progress.', 'pausatf-results'), $year);
        $message_type = 'info';
    } else {
        $message = __('WordPress could not queue the batch import. Check WP-Cron and try again.', 'pausatf-results');
    }
}

// Handle HTML file upload
if (isset($_POST['pausatf_upload_file']) && $verified) {
    $uploaded = $_FILES['results_file'] ?? [];
    if (($uploaded['error'] ?? null) === UPLOAD_ERR_OK && !is_uploaded_file($uploaded['tmp_name'] ?? '')) {
        $result = ['success' => false, 'error' => __('No file was uploaded.', 'pausatf-results')];
    } else {
        $result = \PAUSATF\Results\Admin\AdminImport::import_html_upload($uploaded);
    }

    if ($result['success']) {
        $message = sprintf(
            __('Successfully imported %d results from "%s"', 'pausatf-results'),
            $result['records_imported'],
            $result['event_name'] ?: 'Unknown Event'
        );
        $message_type = 'success';
    } else {
        $error = $result['error'] ?? implode('; ', array_map('strval', (array) ($result['errors'] ?? [])));
        $message = __('Import failed: ', 'pausatf-results') . ($error !== '' ? $error : 'Unknown error');
        $message_type = 'error';
    }
}

// Handle URL analysis
$analysis = null;
if (isset($_POST['pausatf_analyze_url']) && $verified) {
    $url = esc_url_raw($_POST['analyze_url'] ?? '');

    if ($url) {
        $response = wp_remote_get($url, ['timeout' => 15]);

        if (!is_wp_error($response)) {
            $html = wp_remote_retrieve_body($response);
            $importer = new \PAUSATF\Results\ResultsImporter();
            $analysis = $importer->get_detector()->analyze($html);
        }
    }
}
?>

<div class="wrap">
    <h1><?php esc_html_e('Import Results', 'pausatf-results'); ?></h1>

    <?php if ($message) : ?>
        <div class="notice notice-<?php echo esc_attr($message_type); ?> is-dismissible"
             role="<?php echo $message_type === 'error' ? 'alert' : 'status'; ?>">
            <p><?php echo esc_html($message); ?></p>
        </div>
    <?php endif; ?>

    <div class="pausatf-import-container">
        <!-- Single URL Import -->
        <div class="pausatf-section">
            <h2><?php esc_html_e('Import from URL', 'pausatf-results'); ?></h2>
            <p class="description">
                <?php esc_html_e('Enter the full URL to an HTML results page from pausatf.org/data/', 'pausatf-results'); ?>
            </p>

            <form method="post">
                <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce('pausatf_import')); ?>">

                <table class="form-table">
                    <tr>
                        <th><label for="import_url"><?php esc_html_e('Results URL', 'pausatf-results'); ?></label></th>
                        <td>
                            <input type="url" name="import_url" id="import_url" class="regular-text"
                                   placeholder="https://www.pausatf.org/data/2024/XCChamps2024pa.html">
                            <p class="description">
                                <?php esc_html_e('Example: https://www.pausatf.org/data/2024/XCChamps2024pa.html', 'pausatf-results'); ?>
                            </p>
                        </td>
                    </tr>
                </table>

                <p class="submit">
                    <button type="submit" name="pausatf_import_url" class="button button-primary">
                        <?php esc_html_e('Import Results', 'pausatf-results'); ?>
                    </button>
                    <button type="submit" name="pausatf_analyze_url" class="button">
                        <?php esc_html_e('Analyze Only', 'pausatf-results'); ?>
                    </button>
                </p>
            </form>

            <?php if ($analysis) : ?>
                <div class="pausatf-analysis">
                    <h3><?php esc_html_e('Format Analysis', 'pausatf-results'); ?></h3>
                    <table class="widefat">
                        <tr>
                            <th scope="row"><strong><?php esc_html_e('Selected Parser', 'pausatf-results'); ?></strong></th>
                            <td><?php echo esc_html($analysis['selected_parser'] ?? 'None'); ?></td>
                        </tr>
                        <tr>
                            <th scope="row"><strong><?php esc_html_e('Has HTML Tables', 'pausatf-results'); ?></strong></th>
                            <td><?php echo $analysis['has_tables'] ? '&#10004;' : '&#10006;'; ?></td>
                        </tr>
                        <tr>
                            <th scope="row"><strong><?php esc_html_e('Has PRE Tags', 'pausatf-results'); ?></strong></th>
                            <td><?php echo $analysis['has_pre'] ? '&#10004;' : '&#10006;'; ?></td>
                        </tr>
                        <tr>
                            <th scope="row"><strong><?php esc_html_e('MS Word HTML', 'pausatf-results'); ?></strong></th>
                            <td><?php echo $analysis['is_word_html'] ? '&#10004;' : '&#10006;'; ?></td>
                        </tr>
                        <tr>
                            <th scope="row"><strong><?php esc_html_e('Estimated Year', 'pausatf-results'); ?></strong></th>
                            <td><?php echo esc_html($analysis['estimated_year'] ?? 'Unknown'); ?></td>
                        </tr>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- Batch Import -->
        <div class="pausatf-section">
            <h2><?php esc_html_e('Batch Import by Year', 'pausatf-results'); ?></h2>
            <p class="description">
                <?php esc_html_e('Check a year for new result pages in the background. Existing events need manual review.', 'pausatf-results'); ?>
            </p>

            <form method="post">
                <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce('pausatf_import')); ?>">

                <table class="form-table">
                    <tr>
                        <th><label for="batch_year"><?php esc_html_e('Year', 'pausatf-results'); ?></label></th>
                        <td>
                            <select name="batch_year" id="batch_year">
                                <?php for ($y = $current_year; $y >= 1994; $y--) : ?>
                                    <option value="<?php echo $y; ?>"><?php echo $y; ?></option>
                                <?php endfor; ?>
                            </select>
                        </td>
                    </tr>
                </table>

                <p class="submit">
                    <button type="submit" name="pausatf_batch_import" class="button button-secondary">
                        <?php esc_html_e('Start Batch Import', 'pausatf-results'); ?>
                    </button>
                </p>
            </form>
        </div>

        <!-- File Upload -->
        <div class="pausatf-section">
            <h2><?php esc_html_e('Upload HTML File', 'pausatf-results'); ?></h2>
            <p class="description">
                <?php esc_html_e('Upload an HTML results file directly.', 'pausatf-results'); ?>
            </p>

            <form method="post" enctype="multipart/form-data" id="pausatf-upload-form">
                <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce('pausatf_import')); ?>">

                <table class="form-table">
                    <tr>
                        <th><label for="results_file"><?php esc_html_e('HTML File', 'pausatf-results'); ?></label></th>
                        <td>
                            <input type="file" name="results_file" id="results_file" accept=".html,.htm">
                        </td>
                    </tr>
                </table>

                <p class="submit">
                    <button type="submit" name="pausatf_upload_file" class="button button-secondary">
                        <?php esc_html_e('Upload & Import', 'pausatf-results'); ?>
                    </button>
                </p>
            </form>
        </div>

        <!-- Sync Settings -->
        <div class="pausatf-section">
            <h2><?php esc_html_e('Automatic Sync', 'pausatf-results'); ?></h2>
            <?php
            $next_sync = wp_get_scheduled_event('pausatf_results_sync');
            ?>
            <p>
                <?php if (!get_option('pausatf_sync_enabled', 0)) : ?>
                    <?php esc_html_e('Automatic sync is disabled.', 'pausatf-results'); ?>
                <?php elseif (!$next_sync || $next_sync->schedule !== get_option('pausatf_sync_frequency', 'daily')) : ?>
                    <?php esc_html_e('The sync schedule does not match your settings. Check WP-Cron and save General settings again.', 'pausatf-results'); ?>
                <?php else : ?>
                    <?php
                    printf(
                        /* translators: %s: Date and time in the site time zone. */
                        esc_html__('Next scheduled sync: %s', 'pausatf-results'),
                        esc_html((string) wp_date(get_option('date_format') . ' ' . get_option('time_format'), $next_sync->timestamp))
                    );
                    ?>
                <?php endif; ?>
            </p>
            <p>
                <a href="<?php echo esc_url(admin_url('admin.php?page=pausatf-results-settings&tab=general')); ?>" class="button">
                    <?php esc_html_e('Configure Sync Settings', 'pausatf-results'); ?>
                </a>
            </p>
        </div>
    </div>
</div>

<style>
.pausatf-import-container {
    max-width: 800px;
}
.pausatf-section {
    background: #fff;
    border: 1px solid #c3c4c7;
    border-radius: 4px;
    padding: 20px;
    margin: 20px 0;
}
.pausatf-section h2 {
    margin-top: 0;
}
.pausatf-analysis {
    margin-top: 20px;
    padding: 15px;
    background: #f0f0f1;
    border-radius: 4px;
}
.pausatf-analysis h3 {
    margin-top: 0;
}
</style>
