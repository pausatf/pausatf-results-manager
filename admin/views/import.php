<?php
/**
 * Admin Import View
 *
 * @package PAUSATF\Results
 */

use PAUSATF\Results\Admin\AdminImport;
use PAUSATF\Results\ResultsImporter;

if (!defined('ABSPATH')) {
    exit;
}

if (!current_user_can('manage_options')) {
    wp_die(esc_html__('You cannot import results.', 'pausatf-results'), '', ['response' => 403]);
}

$current_year = (int) wp_date('Y');
$verified = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && is_string($_POST['_wpnonce'] ?? null)
    && wp_verify_nonce($_POST['_wpnonce'], 'pausatf_import');

// Submit only one operation at a time, including the read-only checks.
$message = '';
$message_type = 'error';
$analysis = null;
$input_url = $_POST['import_url'] ?? $_POST['analyze_url'] ?? '';
$url = is_string($input_url) ? trim(wp_unslash($input_url)) : '';
$actions = array_intersect_key($_POST, array_flip([
    'pausatf_import_url', 'pausatf_analyze_url', 'pausatf_batch_import', 'pausatf_upload_file', 'pausatf_check_source',
]));
$action = count($actions) === 1 && $verified ? array_key_first($actions) : null;
if ($actions && !$action) {
    $message = __('Could not verify this request. Reload the page and try again.', 'pausatf-results');
} elseif ($action === 'pausatf_import_url' || $action === 'pausatf_analyze_url') {
    if (!preg_match('~^https?://~i', $url) || strlen($url) > 500 || preg_match('/[\x00-\x20\x7f]/', $url)
        || parse_url($url, PHP_URL_USER) !== null || !parse_url($url, PHP_URL_HOST)) {
        $message = __('Enter a complete HTTP or HTTPS results URL.', 'pausatf-results');
    } elseif ($action === 'pausatf_analyze_url') {
        $preview = (new ResultsImporter())->preview_from_url($url, AdminImport::MAX_UPLOAD_BYTES);
        $analysis = $preview['analysis'] ?? null;
        if ($preview['success']) {
            /* translators: %d: Number of parsed results. */
            $message = sprintf(__('Preview found %d results. Nothing was imported.', 'pausatf-results'), count($preview['parsed']->results));
            $message_type = 'info';
        } else {
            $message = $preview['error'];
        }
    } else {
        $result = (new ResultsImporter())->import_from_url($url);
        if ($result['success']) {
            $message = sprintf(
                /* translators: 1: Result count. 2: Event title. */
                __('Successfully imported %1$d results from "%2$s".', 'pausatf-results'),
                $result['records_imported'],
                $result['event_name'] ?? __('Unknown Event', 'pausatf-results')
            );
            $message_type = 'success';
        } else {
            $message = __('Import failed: ', 'pausatf-results') . ($result['error'] ?? __('Unknown error', 'pausatf-results'));
        }
    }
} elseif ($action === 'pausatf_check_source') {
    $check = AdminImport::check_source($_POST['pausatf_check_source']);
    $message = $check['message'];
    $message_type = $check['success'] ? 'info' : 'error';
}

// The same year argument identifies a queued job in WP-Cron.
if ($action === 'pausatf_batch_import') {
    $raw_year = $_POST['batch_year'] ?? null;
    $year = is_string($raw_year) && preg_match('/^[0-9]{4}$/D', $raw_year) ? (int) $raw_year : 0;
    if ($year < 1994 || $year > $current_year) {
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
if ($action === 'pausatf_upload_file') {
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

?>

<div class="wrap">
    <h1><?php esc_html_e('Import Results', 'pausatf-results'); ?></h1>

    <?php if ($message) : ?>
        <div class="notice notice-<?php echo esc_attr($message_type); ?> is-dismissible"
             role="<?php echo $message_type === 'error' ? 'alert' : 'status'; ?>">
            <p><?php echo esc_html($message); ?></p>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['review'])) : ?>
        <?php require __DIR__ . '/import-review.php'; ?>
    <?php else : ?>
        <p><a href="<?php echo esc_url(admin_url('admin.php?page=pausatf-results-import&review=completed')); ?>">
            <?php esc_html_e('Review import sources', 'pausatf-results'); ?>
        </a></p>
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
                            <input type="url" name="import_url" id="import_url" class="regular-text" required maxlength="500"
                                   value="<?php echo esc_attr($action === 'pausatf_analyze_url' ? $url : ''); ?>"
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
                            <td><?php echo esc_html($analysis['selected_parser'] ?? __('None', 'pausatf-results')); ?></td>
                        </tr>
                        <tr>
                            <th scope="row"><strong><?php esc_html_e('Has HTML Tables', 'pausatf-results'); ?></strong></th>
                            <td><?php echo $analysis['has_tables'] ? esc_html__('Yes', 'pausatf-results') : esc_html__('No', 'pausatf-results'); ?></td>
                        </tr>
                        <tr>
                            <th scope="row"><strong><?php esc_html_e('Has PRE Tags', 'pausatf-results'); ?></strong></th>
                            <td><?php echo $analysis['has_pre'] ? esc_html__('Yes', 'pausatf-results') : esc_html__('No', 'pausatf-results'); ?></td>
                        </tr>
                        <tr>
                            <th scope="row"><strong><?php esc_html_e('MS Word HTML', 'pausatf-results'); ?></strong></th>
                            <td><?php echo $analysis['is_word_html'] ? esc_html__('Yes', 'pausatf-results') : esc_html__('No', 'pausatf-results'); ?></td>
                        </tr>
                        <tr>
                            <th scope="row"><strong><?php esc_html_e('Estimated Year', 'pausatf-results'); ?></strong></th>
                            <td><?php echo esc_html((string) ($analysis['estimated_year'] ?? __('Unknown', 'pausatf-results'))); ?></td>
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
