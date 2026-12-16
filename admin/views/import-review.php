<?php
/** Read-only review of pages recorded in the import log. */
use PAUSATF\Results\Admin\AdminImport;
use PAUSATF\Results\ListedSex;
use PAUSATF\Results\Storage\ResultsRepository;

if (!defined('ABSPATH')) {
    exit;
}

$filters = AdminImport::review_filters();
$status = is_string($_GET['review'] ?? null) && isset($filters[$_GET['review']]) ? $_GET['review'] : 'completed';
$newer = isset($_GET['newer']);
$raw_cursor = $_GET[$newer ? 'newer' : 'older'] ?? '';
$cursor = is_string($raw_cursor) && (string) (int) $raw_cursor === $raw_cursor ? max(0, (int) $raw_cursor) : 0;
$page = (new ResultsRepository())->review_sources($status, $cursor, $newer && $cursor > 0);
$base = admin_url('admin.php?page=pausatf-results-import&review=');
?>
<section class="pausatf-section" aria-labelledby="pausatf-review-title" id="pausatf-source-review">
    <h2 id="pausatf-review-title"><?php esc_html_e('Review import sources', 'pausatf-results'); ?></h2>
    <p><?php esc_html_e('Each source appears once per status, with its latest log entry. Checking a page downloads and parses it without changing results or import history.', 'pausatf-results'); ?></p>
    <p><?php esc_html_e('The comparison checks name, bib, age, club, division, overall and division places, displayed time, scored seconds, pace, points and payout. A changed performance counts once on each side.', 'pausatf-results'); ?></p>
    <?php if (ListedSex::schema_ready()): ?>
        <p><?php esc_html_e('The comparison also checks sex as printed and the scoring category. Check source notes separately.', 'pausatf-results'); ?></p>
    <?php else: ?>
        <p><?php esc_html_e('Sex is excluded until the results table upgrade finishes. Check source notes separately.', 'pausatf-results'); ?></p>
    <?php endif; ?>
    <nav aria-label="<?php echo esc_attr(__('Filter import sources by status', 'pausatf-results')); ?>">
        <?php foreach ($filters as $key => $label): ?>
            <a class="button" href="<?php echo esc_url($base . $key); ?>"
               <?php if ($status === $key): ?>aria-current="page"<?php endif; ?>><?php echo esc_html($label); ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($page instanceof WP_Error): ?>
        <p role="alert"><?php echo esc_html($page->get_error_message()); ?></p>
    <?php elseif (!$page['rows']): ?>
        <p><?php esc_html_e('No sources on this page.', 'pausatf-results'); ?></p>
    <?php else: ?>
        <p>
            <button type="button" class="button button-primary" id="pausatf-check-page" hidden
                    data-nonce="<?php echo esc_attr(wp_create_nonce('pausatf_ajax')); ?>"
                    data-stop="<?php echo esc_attr(__('Stop after this source', 'pausatf-results')); ?>"
                    data-stopping="<?php echo esc_attr(__('Stopping after this source…', 'pausatf-results')); ?>"
                    data-continue="<?php echo esc_attr(__('Continue checking', 'pausatf-results')); ?>">
                <?php esc_html_e('Check this page', 'pausatf-results'); ?>
            </button>
            <span id="pausatf-review-progress" role="status" aria-atomic="true"
                  data-working="<?php echo esc_attr(__('Checking source…', 'pausatf-results')); ?>"
                  data-failed="<?php echo esc_attr(__('Request failed. Reload the page or try again.', 'pausatf-results')); ?>"
                  data-stopped="<?php echo esc_attr(__('Stopped. Use Continue checking to resume.', 'pausatf-results')); ?>"
                  data-done="<?php echo esc_attr(__('Finished this page. Review the messages below.', 'pausatf-results')); ?>"></span>
        </p>
        <div class="pausatf-review-scroll" role="region" aria-labelledby="pausatf-review-caption">
            <table class="widefat striped">
                <caption id="pausatf-review-caption"><?php echo esc_html($filters[$status]); ?></caption>
                <thead>
                    <tr>
                        <th scope="col"><?php esc_html_e('Source', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Logged', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Recorded rows', 'pausatf-results'); ?></th>
                        <th scope="col"><?php esc_html_e('Review', 'pausatf-results'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($page['rows'] as $entry): ?>
                        <?php
                        $id = (int) $entry['id'];
                        $path = AdminImport::review_path($entry['source_url']);
                        ?>
                        <tr>
                            <th scope="row">
                                #<?php echo (int) $id; ?>
                                <?php if ($path !== null): ?>
                                    <a href="<?php echo esc_url($entry['source_url']); ?>"><?php echo esc_html($path); ?></a>
                                <?php endif; ?>
                            </th>
                            <td><?php echo esc_html($entry['created_at']); ?></td>
                            <td><?php echo (int) $entry['records_imported']; ?></td>
                            <td>
                                <?php if ($path === null): ?>
                                    <?php esc_html_e('Manual review required. No PAUSATF results page.', 'pausatf-results'); ?>
                                <?php else: ?>
                                    <form method="post" class="pausatf-source-form">
                                        <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce('pausatf_import')); ?>">
                                        <input type="hidden" name="pausatf_check_source" value="<?php echo (int) $id; ?>">
                                        <button type="submit" class="button">
                                            <?php esc_html_e('Check source', 'pausatf-results'); ?>
                                            <span class="screen-reader-text"><?php echo esc_html($path); ?></span>
                                        </button>
                                        <span class="pausatf-source-result" role="status" aria-atomic="true">
                                            <?php if (isset($check) && $_POST['pausatf_check_source'] === (string) $id): ?>
                                                <?php echo esc_html($check['message']); ?>
                                            <?php endif; ?>
                                        </span>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <nav aria-label="<?php echo esc_attr(__('Import source pages', 'pausatf-results')); ?>">
            <?php if ($page['newer']): ?>
                <a class="button" href="<?php echo esc_url($base . $status . '&newer=' . $page['newer']); ?>"><?php esc_html_e('Newer sources', 'pausatf-results'); ?></a>
            <?php endif; ?>
            <?php if ($page['older']): ?>
                <a class="button" href="<?php echo esc_url($base . $status . '&older=' . $page['older']); ?>"><?php esc_html_e('Older sources', 'pausatf-results'); ?></a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
