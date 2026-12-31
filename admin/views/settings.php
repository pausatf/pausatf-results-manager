<?php
/**
 * Admin Settings View
 *
 * @package PAUSATF\Results
 */

use PAUSATF\Results\Admin\AdminSettings;
use PAUSATF\Results\FeatureManager;
use PAUSATF\Results\JetpackShell;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/../../includes/class-jetpack-shell.php';

if (!current_user_can('manage_options')) {
    wp_die(esc_html__('You cannot manage these settings.', 'pausatf-results'), '', ['response' => 403]);
}

$notice = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (isset($_POST['pausatf_save_features'])) {
        $notice = AdminSettings::save_features($_POST);
    } elseif (isset($_POST['pausatf_save_settings'])) {
        $notice = AdminSettings::save_general($_POST);
    } elseif (isset($_POST['pausatf_save_integrations'])) {
        $notice = AdminSettings::save_integrations($_POST);
    }
}

$sync_enabled = get_option('pausatf_sync_enabled', 0);
$sync_frequency = get_option('pausatf_sync_frequency', 'daily');
$auto_create_athletes = get_option('pausatf_auto_create_athletes', 0);
$min_events = get_option('pausatf_min_events_for_athlete', 3);

// Get feature categories
$categories = FeatureManager::get_features_by_category();
$feature_states = FeatureManager::get_all_states();

// Current tab
$current_tab = is_string($_GET['tab'] ?? null) ? sanitize_key($_GET['tab']) : 'features';
$tabs = [
    'features' => __('Features', 'pausatf-results'),
    'general' => __('General', 'pausatf-results'),
    'integrations' => __('Integrations', 'pausatf-results'),
    'tools' => __('Tools', 'pausatf-results'),
];
if (!isset($tabs[$current_tab])) {
    $current_tab = 'features';
}
JetpackShell::open_page(
    'pausatf-results-settings',
    __('PAUSATF Results Settings', 'pausatf-results'),
    __('Configure feature modules, sync schedules, API integrations, and maintenance tools', 'pausatf-results'),
    'pausatf-settings-wrap'
);
?>

    <?php if ($notice): ?>
        <div id="pausatf-<?php echo esc_attr($current_tab === 'integrations' ? 'integration' : $current_tab); ?>-notice" class="notice notice-<?php echo esc_attr($notice['type']); ?>"
             role="<?php echo $notice['type'] === 'error' ? 'alert' : 'status'; ?>">
            <p><?php echo esc_html($notice['message']); ?></p>
        </div>
    <?php endif; ?>

    <nav class="nav-tab-wrapper" aria-label="<?php echo esc_attr(__('Results settings', 'pausatf-results')); ?>">
        <?php foreach ($tabs as $tab_id => $tab_label): ?>
            <a href="<?php echo esc_url(add_query_arg('tab', $tab_id)); ?>"
               <?php if ($current_tab === $tab_id): ?>aria-current="page"<?php endif; ?>
               class="nav-tab <?php echo $current_tab === $tab_id ? 'nav-tab-active' : ''; ?>">
                <?php echo esc_html($tab_label); ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <?php if ($current_tab === 'features'): ?>
        <!-- Features Tab -->
        <form method="post" class="pausatf-features-form">
            <?php wp_nonce_field('pausatf_features'); ?>

            <div class="pausatf-features-header">
                <p class="description">
                    <?php esc_html_e('Select the features to load and their requirements. Saving keeps preferences for unavailable features.', 'pausatf-results'); ?>
                </p>
                <div class="pausatf-jp-feature-search-wrap" hidden>
                    <label for="pausatf-feature-search" class="screen-reader-text">
                        <?php esc_html_e('Filter features', 'pausatf-results'); ?>
                    </label>
                    <input
                        type="search"
                        id="pausatf-feature-search"
                        class="pausatf-jp-feature-search"
                        placeholder="<?php echo esc_attr(__('Filter features...', 'pausatf-results')); ?>"
                    >
                </div>
                <div class="pausatf-bulk-actions" hidden>
                    <button type="button" class="button" id="pausatf-enable-all">
                        <?php esc_html_e('Enable All', 'pausatf-results'); ?>
                    </button>
                    <button type="button" class="button" id="pausatf-disable-optional">
                        <?php esc_html_e('Disable All Optional', 'pausatf-results'); ?>
                    </button>
                    <button type="button" class="button" id="pausatf-reset-defaults">
                        <?php esc_html_e('Reset to Defaults', 'pausatf-results'); ?>
                    </button>
                </div>
            </div>

            <?php
            /* translators: 1: Enabled feature count. 2: Total feature count in the category. */
            $count_format = __('%1$d of %2$d enabled', 'pausatf-results');
            $controls = FeatureManager::feature_controls();
            ?>
            <p id="pausatf-feature-progress" role="status" aria-atomic="true"
               data-format="<?php echo esc_attr($count_format); ?>"></p>
            <?php foreach ($categories as $category_id => $category): ?>
                <?php if (empty($category['features'])) continue; ?>

                <details open class="pausatf-feature-category" data-category="<?php echo esc_attr($category_id); ?>">
                    <summary class="pausatf-category-header">
                        <h2>
                            <span aria-hidden="true" class="pausatf-category-toggle dashicons dashicons-arrow-down-alt2"></span>
                            <?php echo esc_html($category['label']); ?>
                            <span class="pausatf-category-count">
                                <?php
                                $enabled = 0;
                                foreach ($category['features'] as $fid => $f) {
                                    if ($feature_states[$fid] ?? false) $enabled++;
                                }
                                printf(
                                    esc_html($count_format),
                                    $enabled,
                                    count($category['features'])
                                );
                                ?>
                            </span>
                        </h2>
                    </summary>
                    <p class="description"><?php echo esc_html($category['description']); ?></p>

                    <div class="pausatf-feature-grid">
                        <?php foreach ($category['features'] as $feature_id => $feature):
                            $is_enabled = $feature_states[$feature_id] ?? false;
                            $is_toggleable = $feature['toggleable'];
                            $requirements = FeatureManager::check_requirements($feature_id);
                            $dependencies = FeatureManager::get_dependencies($feature_id);
                            $dependents = FeatureManager::get_dependents($feature_id);
                        ?>
                            <div class="pausatf-feature-card <?php echo $is_enabled ? 'enabled' : 'disabled'; ?> <?php echo !$is_toggleable && isset($controls[$feature_id]) ? 'core' : ''; ?>"
                                 data-feature="<?php echo esc_attr($feature_id); ?>"
                                 data-dependencies="<?php echo esc_attr((string) json_encode($dependencies)); ?>"
                                 data-dependents="<?php echo esc_attr((string) json_encode($dependents)); ?>"
                                 data-default="<?php echo $feature['default'] ? '1' : '0'; ?>">

                                <div class="pausatf-feature-header">
                                    <span class="dashicons <?php echo esc_attr($feature['icon']); ?>"></span>
                                    <h3><?php echo esc_html($feature['name']); ?></h3>
                                </div>

                                <p class="pausatf-feature-description">
                                    <?php echo esc_html($feature['description']); ?>
                                </p>

                                <?php if (!empty($feature['shortcodes'])): ?>
                                    <div class="pausatf-feature-meta">
                                        <span class="dashicons dashicons-shortcode"></span>
                                        <code><?php echo esc_html('[' . implode('], [', $feature['shortcodes']) . ']'); ?></code>
                                    </div>
                                <?php endif; ?>

                                <?php if (!$requirements['met']): ?>
                                    <div class="pausatf-feature-warning">
                                        <span class="dashicons dashicons-warning"></span>
                                        <?php
                                        printf(
                                            /* translators: %s is a comma-separated list of unmet feature requirements. */
                                            esc_html__('Missing: %s', 'pausatf-results'),
                                            esc_html(implode(', ', array_map([FeatureManager::class, 'get_requirement_name'], $requirements['missing'])))
                                        );
                                        ?>
                                    </div>
                                <?php endif; ?>

                                <?php if (!empty($dependencies)): ?>
                                    <div class="pausatf-feature-dependencies" id="requires-<?php echo esc_attr($feature_id); ?>">
                                        <span class="dashicons dashicons-admin-links"></span>
                                        <?php
                                        $dep_names = [];
                                        foreach ($dependencies as $dep) {
                                            $dep_feature = FeatureManager::get_feature($dep);
                                            $dep_names[] = $dep_feature['name'] ?? $dep;
                                        }
                                        printf(
                                            /* translators: %s is a comma-separated list of required features. */
                                            esc_html__('Requires: %s', 'pausatf-results'),
                                            esc_html(implode(', ', $dep_names))
                                        );
                                        ?>
                                    </div>
                                <?php endif; ?>

                                <div class="pausatf-feature-toggle">
                                    <?php if (!empty($controls[$feature_id])): ?>
                                        <label class="pausatf-switch">
                                            <input type="checkbox"
                                                   name="features[<?php echo esc_attr($feature_id); ?>]"
                                                   value="1"
                                                   <?php if ($dependencies): ?>aria-describedby="requires-<?php echo esc_attr($feature_id); ?>"<?php endif; ?>
                                                   <?php checked($is_enabled); ?>
                                                   class="pausatf-feature-checkbox">
                                            <span class="pausatf-slider"></span>
                                            <span class="screen-reader-text"><?php echo esc_html($feature['name']); ?></span>
                                        </label>
                                        <span class="pausatf-toggle-label" aria-hidden="true">
                                            <span class="on"><?php esc_html_e('Enabled', 'pausatf-results'); ?></span>
                                            <span class="off"><?php esc_html_e('Disabled', 'pausatf-results'); ?></span>
                                        </span>
                                    <?php elseif (isset($controls[$feature_id])): ?>
                                        <input type="hidden" name="features[<?php echo esc_attr($feature_id); ?>]" value="1">
                                        <span class="pausatf-core-badge">
                                            <span class="dashicons dashicons-lock"></span>
                                            <?php esc_html_e('Core Feature', 'pausatf-results'); ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="pausatf-unavailable-badge">
                                            <span class="dashicons dashicons-no"></span>
                                            <?php esc_html_e('Requirements Not Met', 'pausatf-results'); ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endforeach; ?>

            <input type="hidden" name="feature_revision" value="<?php echo esc_attr(AdminSettings::feature_revision()); ?>">
            <p class="submit">
                <button type="submit" name="pausatf_save_features" class="button button-primary button-large">
                    <span class="dashicons dashicons-saved"></span>
                    <?php esc_html_e('Save Feature Settings', 'pausatf-results'); ?>
                </button>
            </p>
        </form>

    <?php elseif ($current_tab === 'general'): ?>
        <!-- General Settings Tab -->
        <form method="post">
            <?php wp_nonce_field('pausatf_settings'); ?>

            <div class="pausatf-section">
                <h2><?php esc_html_e('Automatic Sync', 'pausatf-results'); ?></h2>

                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e('Enable Auto-Sync', 'pausatf-results'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="sync_enabled" aria-describedby="sync-help" value="1" <?php checked($sync_enabled, 1); ?>>
                                <?php esc_html_e('Automatically check for new results', 'pausatf-results'); ?>
                            </label>
                            <p class="description" id="sync-help">
                                <?php esc_html_e('When enabled, the plugin will periodically check pausatf.org for new results.', 'pausatf-results'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="sync_frequency"><?php esc_html_e('Sync Frequency', 'pausatf-results'); ?></label></th>
                        <td>
                            <select name="sync_frequency" id="sync_frequency"
                                <?php if (($notice['field'] ?? null) === 'sync_frequency'): ?>aria-invalid="true" aria-describedby="pausatf-general-notice"<?php endif; ?>>
                                <?php foreach (AdminSettings::sync_frequencies() as $frequency => $label): ?>
                                    <option value="<?php echo esc_attr($frequency); ?>" <?php selected($sync_frequency, $frequency); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                </table>
            </div>

            <div class="pausatf-section">
                <h2><?php esc_html_e('Athlete Management', 'pausatf-results'); ?></h2>

                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e('Auto-Create Athletes', 'pausatf-results'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="auto_create_athletes" aria-describedby="athlete-help" value="1" <?php checked($auto_create_athletes, 1); ?>>
                                <?php esc_html_e('Keep the automatic profile creation preference', 'pausatf-results'); ?>
                            </label>
                            <p class="description" id="athlete-help">
                                <?php esc_html_e('This preference is retained for compatibility. Use Create Missing Athlete Profiles in Tools to publish profiles.', 'pausatf-results'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="min_events"><?php esc_html_e('Minimum Events', 'pausatf-results'); ?></label></th>
                        <td>
                            <input type="number" name="min_events" id="min_events" value="<?php echo esc_attr($min_events); ?>" min="1" max="20" required class="small-text"
                                   <?php if (($notice['field'] ?? null) === 'min_events'): ?>aria-invalid="true" aria-describedby="minimum-help pausatf-general-notice"
                                   <?php else: ?>aria-describedby="minimum-help"<?php endif; ?>>
                            <p class="description" id="minimum-help">
                                <?php esc_html_e('Minimum number of events for bulk profile creation in Tools (1 to 20).', 'pausatf-results'); ?>
                            </p>
                        </td>
                    </tr>
                </table>
            </div>

            <div class="pausatf-section">
                <h2><?php esc_html_e('Data Source', 'pausatf-results'); ?></h2>

                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e('Legacy Source URL', 'pausatf-results'); ?></th>
                        <td>
                            <code><?php echo esc_html(PAUSATF_LEGACY_SOURCE_URL); ?></code>
                            <p class="description">
                                <?php esc_html_e('The base URL for fetching legacy results. This is configured in the plugin.', 'pausatf-results'); ?>
                            </p>
                        </td>
                    </tr>
                </table>
            </div>

            <p class="submit">
                <button type="submit" name="pausatf_save_settings" class="button button-primary">
                    <?php esc_html_e('Save Settings', 'pausatf-results'); ?>
                </button>
            </p>
        </form>

    <?php elseif ($current_tab === 'integrations'): ?>
        <?php $groups = AdminSettings::integration_groups(); ?>
        <?php if (!$groups): ?>
            <p>
                <?php esc_html_e('No integrations are currently enabled.', 'pausatf-results'); ?>
                <a href="<?php echo esc_url(add_query_arg('tab', 'features')); ?>"><?php esc_html_e('Enable integrations in Features', 'pausatf-results'); ?></a>
            </p>
        <?php else: ?>
        <form method="post">
            <?php wp_nonce_field('pausatf_integrations'); ?>
            <p id="pausatf-integration-help"><?php esc_html_e('Leave a field blank to keep its saved value. To remove a value, leave the field blank and select Remove.', 'pausatf-results'); ?></p>
            <?php foreach ($groups as $id => $group): ?>
                <div class="pausatf-section pausatf-integration">
                    <h2>
                        <span class="dashicons <?php echo esc_attr($group['icon']); ?>" aria-hidden="true"></span>
                        <?php echo esc_html($group['name']); ?>
                    </h2>
                    <?php if ($id === 'runsignup_integration'): ?>
                        <p><a href="https://runsignup.com/API"><?php esc_html_e('RunSignUp API Portal', 'pausatf-results'); ?></a></p>
                    <?php elseif ($id === 'athlinks_integration'): ?>
                        <p><?php esc_html_e('Contact Athlinks for API access.', 'pausatf-results'); ?></p>
                    <?php elseif ($id === 'usatf_verification'): ?>
                        <p><?php esc_html_e('Contact USATF for association API access.', 'pausatf-results'); ?></p>
                    <?php elseif ($id === 'strava_sync'): ?>
                        <p><a href="https://www.strava.com/settings/api"><?php esc_html_e('Strava API Settings', 'pausatf-results'); ?></a></p>
                        <p>
                            <?php esc_html_e('Callback URL', 'pausatf-results'); ?>
                            <code><?php echo esc_html(admin_url('admin-ajax.php?action=pausatf_strava_callback')); ?></code>
                        </p>
                    <?php endif; ?>
                    <input type="hidden" name="pausatf_revision[<?php echo esc_attr($id); ?>]"
                           value="<?php echo esc_attr(AdminSettings::integration_revision($group['fields'])); ?>">
                    <?php foreach ($group['fields'] as $field => $label): ?>
                        <?php
                        $saved = get_option('pausatf_' . $field, '');
                        $invalid = ($notice['field'] ?? null) === $field;
                        $description = $field . '-status pausatf-integration-help' . ($invalid ? ' pausatf-integration-notice' : '');
                        ?>
                        <p>
                            <label for="<?php echo esc_attr($field); ?>">
                                <?php echo esc_html($label); ?>
                                <span class="screen-reader-text"><?php echo esc_html($group['name']); ?></span>
                            </label><br>
                            <input type="password" autocomplete="new-password" class="regular-text"
                                   name="<?php echo esc_attr($field); ?>" id="<?php echo esc_attr($field); ?>"
                                   <?php if ($invalid): ?>aria-invalid="true"<?php endif; ?>
                                   aria-describedby="<?php echo esc_attr($description); ?>">
                            <span id="<?php echo esc_attr($field); ?>-status">
                                <?php echo $saved !== '' ? esc_html__('Saved', 'pausatf-results') : esc_html__('Not saved', 'pausatf-results'); ?>
                            </span>
                            <?php if ($saved !== ''): ?>
                                <label>
                                    <input type="checkbox" name="pausatf_remove[<?php echo esc_attr($field); ?>]" value="1">
                                    <?php esc_html_e('Remove', 'pausatf-results'); ?>
                                    <span class="screen-reader-text"><?php echo esc_html($group['name'] . ' ' . $label); ?></span>
                                </label>
                            <?php endif; ?>
                        </p>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
            <p class="submit">
                <button type="submit" name="pausatf_save_integrations" class="button button-primary">
                    <?php esc_html_e('Save Integration Settings', 'pausatf-results'); ?>
                </button>
            </p>
        </form>
        <?php endif; ?>

    <?php elseif ($current_tab === 'tools'): ?>
        <!-- Tools Tab -->
        <div class="pausatf-section">
            <h2><?php esc_html_e('Bulk Operations', 'pausatf-results'); ?></h2>

            <table class="form-table">
                <tr>
                    <th><?php esc_html_e('Create Athlete Profiles', 'pausatf-results'); ?></th>
                    <td>
                        <button type="button" class="button" id="pausatf-bulk-create-athletes">
                            <?php esc_html_e('Create Missing Athlete Profiles', 'pausatf-results'); ?>
                        </button>
                        <span class="spinner" style="float: none;"></span>
                        <p class="description">
                            <?php esc_html_e('Counts distinct public events. Skips existing profiles, known namesakes and names with linked results. Review identical names before publishing.', 'pausatf-results'); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Import history', 'pausatf-results'); ?></th>
                    <td>
                        <a class="button" id="pausatf-reparse-all" href="<?php echo esc_url(admin_url('admin.php?page=pausatf-results-import&review=completed')); ?>">
                            <?php esc_html_e('Review import sources', 'pausatf-results'); ?>
                        </a>
                        <p class="description">
                            <?php esc_html_e('Re-parse source pages and compare them with published results. The review leaves results and import history unchanged.', 'pausatf-results'); ?>
                        </p>
                    </td>
                </tr>
            </table>
        </div>

        <?php if (FeatureManager::is_enabled('records_database')): ?>
        <div class="pausatf-section">
            <h2><?php esc_html_e('Records', 'pausatf-results'); ?></h2>

            <table class="form-table">
                <tr>
                    <th><?php esc_html_e('Scan for Records', 'pausatf-results'); ?></th>
                    <td>
                        <button type="button" class="button" id="pausatf-scan-records">
                            <?php esc_html_e('Scan All Results for Potential Records', 'pausatf-results'); ?>
                        </button>
                        <span class="spinner" style="float: none;"></span>
                        <p class="description">
                            <?php esc_html_e('Scans results of published events and lists up to 25 potential association records. Nothing is saved.', 'pausatf-results'); ?>
                        </p>
                    </td>
                </tr>
            </table>
        </div>
        <?php endif; ?>

        <?php if (FeatureManager::is_enabled('ranking_system')): ?>
        <div class="pausatf-section">
            <h2><?php esc_html_e('Rankings', 'pausatf-results'); ?></h2>

            <table class="form-table">
                <tr>
                    <th><?php esc_html_e('Regenerate Rankings', 'pausatf-results'); ?></th>
                    <td>
                        <button type="button" class="button" id="pausatf-regenerate-rankings">
                            <?php esc_html_e('Regenerate All Rankings', 'pausatf-results'); ?>
                        </button>
                        <span class="spinner" style="float: none;"></span>
                        <p class="description">
                            <?php esc_html_e('Recalculates all rankings based on current results data.', 'pausatf-results'); ?>
                        </p>
                    </td>
                </tr>
            </table>
        </div>
        <?php endif; ?>

        <div class="pausatf-section">
            <h2><?php esc_html_e('Database', 'pausatf-results'); ?></h2>

            <table class="form-table">
                <tr>
                    <th><?php esc_html_e('Database Tables', 'pausatf-results'); ?></th>
                    <td>
                        <button type="button" class="button" id="pausatf-repair-tables">
                            <?php esc_html_e('Repair Database Tables', 'pausatf-results'); ?>
                        </button>
                        <span class="spinner" style="float: none;"></span>
                        <p class="description">
                            <?php esc_html_e('Recreates any missing database tables required by enabled features.', 'pausatf-results'); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e('Cache', 'pausatf-results'); ?></th>
                    <td>
                        <button type="button" class="button" id="pausatf-clear-cache">
                            <?php esc_html_e('Clear Results Manager caches', 'pausatf-results'); ?>
                        </button>
                        <span class="spinner" style="float: none;"></span>
                        <p class="description">
                            <?php esc_html_e('Clears event summaries and database-backed membership lookups and certificate rate limits. Entries in shared transient caches expire separately.', 'pausatf-results'); ?>
                        </p>
                    </td>
                </tr>
            </table>
        </div>

        <div class="pausatf-section pausatf-danger-zone">
            <h2><?php esc_html_e('Danger Zone', 'pausatf-results'); ?></h2>

            <table class="form-table">
                <tr>
                    <th><?php esc_html_e('Delete All Data', 'pausatf-results'); ?></th>
                    <td>
                        <button type="button" class="button button-link-delete" id="pausatf-delete-all" aria-describedby="pausatf-reset-help">
                            <?php esc_html_e('Delete All Results Data', 'pausatf-results'); ?>
                        </button>
                        <p class="description" id="pausatf-reset-help">
                            <?php esc_html_e('Verify a restorable backup and pause imports first. This permanently clears Results Manager tables, athlete profiles, claims and events owned by Results Manager. Site-owned events and archive tables stay in place.', 'pausatf-results'); ?>
                        </p>
                    </td>
                </tr>
            </table>
        </div>
    <?php endif; ?>
<?php JetpackShell::close_page(); ?>

<script>
jQuery(document).ready(function($) {
    // Tools buttons
    function handleToolButton(buttonId, action, confirmMessage) {
        var $status = $('<p role="status" aria-atomic="true"></p>').appendTo($(buttonId).closest('td'));
        $(buttonId).on('click', function() {
            if ($(this).attr('aria-disabled') === 'true' || (confirmMessage && !confirm(confirmMessage))) {
                return;
            }

            var $btn = $(this);
            var $spinner = $btn.next('.spinner');

            $status.text('<?php echo esc_js(__('Working…', 'pausatf-results')); ?>');
            $btn.attr('aria-disabled', 'true');
            $spinner.addClass('is-active');

            $.post(ajaxurl, {
                action: action,
                _wpnonce: '<?php echo wp_create_nonce('pausatf_ajax'); ?>'
            }).done(function(response) {
                var data = response && response.data;
                var message = typeof data === 'string' ? data : data && data.message;
                $status.text(message || (response && response.success
                    ? '<?php echo esc_js(__('Operation completed successfully.', 'pausatf-results')); ?>'
                    : '<?php echo esc_js(__('Operation failed.', 'pausatf-results')); ?>'));
            }).fail(function() {
                $status.text(action === 'pausatf_delete_all'
                    ? '<?php echo esc_js(__('No confirmation received. Check the database and backup before trying again.', 'pausatf-results')); ?>'
                    : '<?php echo esc_js(__('Request failed. Please try again.', 'pausatf-results')); ?>');
            }).always(function() {
                $btn.removeAttr('aria-disabled');
                $spinner.removeClass('is-active');
            });
        });
    }

    handleToolButton('#pausatf-bulk-create-athletes', 'pausatf_bulk_create_athletes',
        '<?php echo esc_js(__('Publish missing athlete profiles and link their matching public results? People can share a printed name.', 'pausatf-results')); ?>');
    handleToolButton('#pausatf-scan-records', 'pausatf_scan_records');
    handleToolButton('#pausatf-regenerate-rankings', 'pausatf_regenerate_rankings');
    handleToolButton('#pausatf-repair-tables', 'pausatf_repair_tables');
    handleToolButton('#pausatf-clear-cache', 'pausatf_clear_cache');
    handleToolButton('#pausatf-delete-all', 'pausatf_delete_all',
        '<?php echo esc_js(__('Permanently clear Results Manager tables and delete eligible posts? Recovery requires a backup.', 'pausatf-results')); ?>');
});
</script>
