<?php
/** Final check on a disposable WordPress installation after HTTP tests have stopped. */
declare(strict_types=1);

use PAUSATF\Results\Admin\AdminSettings;
use PAUSATF\Results\GraphQLAPI;
use PAUSATF\Results\ResultsImporter;
use PAUSATF\Results\Storage\ResultsRepository;

$root = getenv('PAUSATF_ARCHIVE_WP_TEST_PATH');
$fixture = getenv('PAUSATF_ARCHIVE_WP_TEST_DB');
$ci = getenv('GITHUB_ACTIONS') === 'true' && getenv('RUNNER_TEMP')
    && $root === getenv('RUNNER_TEMP') . '/archive-wordpress' && $fixture === 'archive_wordpress_test_ci';
$docker = $root === '/var/www/html' && is_file('/.dockerenv') && getenv('PAUSATF_DISPOSABLE_RESET') === 'yes'
    && is_string($fixture) && preg_match('/^archive_wordpress_test_reset[0-9]*$/D', $fixture);
if (PHP_SAPI !== 'cli' || (!$ci && !$docker)) {
    throw new RuntimeException('Requires a disposable CI or local Docker installation.');
}
require $root . '/wp-load.php';
if (DB_NAME !== $fixture || DB_HOST !== '127.0.0.1:3306' || $wpdb->prefix !== 'archive_ci_'
    || wp_get_environment_type() !== 'local' || !get_option('pausatf_archive_test_fixture')
    || !str_starts_with(home_url(), 'http://127.0.0.1:') || !WP_HTTP_BLOCK_EXTERNAL || !DISABLE_WP_CRON) {
    throw new RuntimeException('Unexpected WordPress installation.');
}
require_once PAUSATF_RESULTS_DIR . 'admin/class-admin-settings.php';
require_once PAUSATF_RESULTS_DIR . 'includes/class-graphql-api.php';

function verify_reset(bool $ok, string $reason): void {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

wp_set_current_user(get_user_by('login', 'archive-producer')->ID);
verify_reset(current_user_can('manage_options'), 'Missing test administrator.');
$table = $wpdb->prefix . 'pausatf_results';
$imports = $wpdb->prefix . 'pausatf_imports';
$event = (int) $wpdb->get_var("SELECT MIN(event_id) FROM {$table}");
$rows = static fn() => $wpdb->get_results("SELECT * FROM {$table} ORDER BY id", ARRAY_A);
$before = $rows();
verify_reset($event > 0 && $before && $wpdb->get_var("SELECT COUNT(*) FROM {$imports}") > 0, 'Missing prior imports.');
$peer = new mysqli('127.0.0.1', DB_USER, DB_PASSWORD, DB_NAME, 3306);
try {
    verify_reset($peer->begin_transaction(), 'Could not start peer transaction.');
    $held = $peer->execute_query("SELECT ID FROM `{$wpdb->posts}` WHERE ID = ? FOR UPDATE", [$event]);
    verify_reset(is_object($held) && (int) $held->fetch_assoc()['ID'] === $event, 'Missing event lock.');
    verify_reset((AdminSettings::delete_all_data()['failure'] ?? '') === 'tables' && $rows() === $before,
        'An in-flight replacement did not stop the reset.');
    verify_reset($peer->rollback(), 'Peer rollback failed.');

    $gate = $peer->execute_query('SELECT GET_LOCK(?, 0) AS acquired', [ResultsRepository::reset_lock()]);
    verify_reset(is_object($gate) && (int) $gate->fetch_assoc()['acquired'] === 1, 'Reset lock was not released.');
    verify_reset((new ResultsRepository())->delete_results($event) === 0 && $rows() === $before,
        'Event deletion bypassed an active reset.');
} finally {
    $peer->close();
}

verify_reset($wpdb->query("CREATE TABLE archive_ci_reject_reset (id BIGINT UNSIGNED PRIMARY KEY,
    FOREIGN KEY (id) REFERENCES `{$imports}` (id) ON DELETE RESTRICT) ENGINE=InnoDB") !== false, 'Missing failure fixture.');
try {
    verify_reset($wpdb->query("INSERT INTO archive_ci_reject_reset SELECT id FROM `{$imports}` LIMIT 1") === 1,
        'Missing protected import.');
    verify_reset((AdminSettings::delete_all_data()['failure'] ?? '') === 'tables' && $rows() === $before,
        'Second table failure did not roll back results.');
} finally {
    verify_reset($wpdb->query('DROP TABLE archive_ci_reject_reset') !== false, 'Fixture cleanup failed.');
}

// Site keeps its migration counts. Exercise both public views against the same
// events before and after reset, including WordPress's term relationship cache.
$sample = [];
foreach (range(1, 20) as $i) {
    $id = wp_insert_post([
        'post_type' => 'pausatf_event', 'post_status' => 'publish', 'post_title' => "Count fixture $i",
        'meta_input' => ['_pausatf_result_count' => 1, '_pausatf_event_date' => '2026-01-01'],
    ], true);
    verify_reset(is_int($id) && $id > 0
        && !is_wp_error(wp_set_object_terms($id, ['Trail fixture', 'Count fixture'], 'pausatf_event_type'))
        && !is_wp_error(wp_set_object_terms($id, ['2026'], 'pausatf_season'))
        && $wpdb->insert($table, ['event_id' => $id, 'athlete_name' => "Runner $i"]) === 1, 'Missing count fixture.');
    $sample[] = $id;
}
$verify_counts = static function (int $total) use ($sample, $wpdb): void {
    $api = new GraphQLAPI();
    $query = new ReflectionMethod($api, 'execute_query');
    $before = $wpdb->num_queries;
    $data = $query->invoke($api, '{ events(type: "count-fixture", limit: 20) { id resultCount type season } }', []);
    $events = $data['data']['events'] ?? [];
    verify_reset($wpdb->num_queries - $before < count($sample), 'GraphQL issued per-event queries.');
    verify_reset(count($events) === count($sample) && !array_diff($sample, array_column($events, 'id'))
        && array_unique(array_column($events, 'type')) === ['Count fixture']
        && array_unique(array_column($events, 'season')) === ['2026']
        && array_unique(array_column($events, 'resultCount')) === [$total], 'GraphQL event collection changed.');
    $single = $query->invoke($api, '{ event(id: ' . $sample[0] . ') { resultCount } }', []);
    verify_reset(($single['data']['event']['resultCount'] ?? null) === $total, 'Incorrect single event count.');
    $widget = do_shortcode('[pausatf_recent_results type="count-fixture" limit="20"]');
    verify_reset(substr_count($widget, 'pausatf-event-item') === count($sample)
        && substr_count($widget, '1 result') === $total * count($sample), 'Incorrect recent results widget.');
    // Read persisted metadata directly. A warm post cache could mask a lost count.
    $ids = implode(',', array_map('intval', $sample));
    $retained = $wpdb->get_col("SELECT post_id FROM {$wpdb->postmeta} WHERE post_id IN ($ids)
        AND meta_key = '_pausatf_result_count' GROUP BY post_id HAVING COUNT(*) = 1 AND MIN(meta_value) = '1'");
    verify_reset(!$wpdb->last_error && !array_diff($sample, $retained), 'Migration count changed.');
};
$verify_counts(1);

update_option('pausatf_results_event_type_owner', 'pausatf-site');
$meta = get_post_meta($event);
$profile = wp_insert_post(['post_type' => 'pausatf_athlete', 'post_status' => 'draft', 'post_title' => 'Reset test'], true);
verify_reset(is_int($profile) && $profile > 0, 'Could not prepare a profile.');
$before = $rows();
update_user_meta(get_current_user_id(), '_pausatf_athlete_id', '+' . $profile);
verify_reset((AdminSettings::delete_all_data()['failure'] ?? '') === 'claims' && $rows() === $before,
    'An account link did not stop the reset.');
delete_user_meta(get_current_user_id(), '_pausatf_athlete_id');
$attempted = false;
$attempt = static function ($id) use ($profile, &$attempted): void {
    if ($id !== $profile) {
        return;
    }
    $repository = new ResultsRepository();
    $url = (new ResultsImporter())->import_from_url('https://example.invalid/fixture');
    $draft = $repository->replace_event_results(['post_type' => 'pausatf_event'], [], static fn() => null);
    $attempted = !$url['success'] && ($url['import_id'] ?? null) === 0 && is_wp_error($draft)
        && $draft->get_error_code() === 'reset_pending' && $repository->log_import([]) === 0;
};
add_action('before_delete_post', $attempt);
try {
    $done = AdminSettings::delete_all_data();
} finally {
    remove_action('before_delete_post', $attempt);
}
verify_reset($attempted && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$imports}") === 0,
    'A post hook started an import during cleanup.');
verify_reset(!isset($done['failure']) && !isset($done['blocked']) && in_array('pausatf_results', $done['tables'], true)
    && $rows() === [] && $wpdb->last_error === '' && !get_post($profile), 'Incomplete reset.');
clean_post_cache($event);
verify_reset(get_post_type($event) === 'pausatf_event' && get_post_meta($event) === $meta,
    'Site event or its migration metadata changed.');
$verify_counts(0);
echo "WordPress reset and rollback checks passed.\n";
