<?php
/** Director dashboard shared by the shortcode and the admin screen. */
namespace PAUSATF\Results;

defined('ABSPATH') || exit;
$endpoint = admin_url('admin-post.php');
?>
<div class="pausatf-rd-portal">
    <?php if ($notice !== '') : ?><p role="status" class="rd-notice"><?php echo esc_html($notice); ?></p><?php endif; ?>
    <nav aria-label="<?php esc_attr_e('Race Director Portal', 'pausatf-results'); ?>">
        <a href="#<?php echo esc_attr($uid); ?>-events"><?php esc_html_e('My events', 'pausatf-results'); ?></a>
        <a href="#<?php echo esc_attr($uid); ?>-new"><?php esc_html_e('Create event', 'pausatf-results'); ?></a>
        <?php if ($can_upload && $events) : ?>
            <a href="#<?php echo esc_attr($uid); ?>-upload"><?php esc_html_e('Upload results', 'pausatf-results'); ?></a>
        <?php endif; ?>
    </nav>
    <h2><?php esc_html_e('Director dashboard', 'pausatf-results'); ?></h2>
    <dl class="rd-summary">
        <?php foreach ([__('My events', 'pausatf-results') => count($events), __('Results', 'pausatf-results') => $total,
            __('Pending uploads', 'pausatf-results') => count($pending)] as $label => $count) : ?>
            <div><dt><?php echo esc_html($label); ?></dt><dd><?php echo esc_html(number_format_i18n($count)); ?></dd></div>
        <?php endforeach; ?>
    </dl>
    <?php if ($pending) : ?>
        <h3><?php esc_html_e('Pending uploads', 'pausatf-results'); ?></h3>
        <ul>
            <?php foreach ($pending as $item) : ?>
                <li><?php echo esc_html($item->event_name . ' (' . $item->created_at . ')'); ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php if ($edit) : ?>
        <h2 id="<?php echo esc_attr($uid); ?>-edit" tabindex="-1"><?php esc_html_e('Edit event name', 'pausatf-results'); ?></h2>
        <form class="rd-edit" action="<?php echo esc_url($endpoint); ?>" method="post">
            <input type="hidden" name="action" value="pausatf_rd_update_event">
            <input type="hidden" name="event_id" value="<?php echo esc_attr($edit->ID); ?>">
            <input type="hidden" name="update_nonce" value="<?php echo esc_attr(wp_create_nonce(self::update_action($edit))); ?>">
            <?php wp_referer_field(); ?>
            <label><?php esc_html_e('Event name (required)', 'pausatf-results'); ?>
                <input type="text" required name="event_name" value="<?php echo esc_attr($edit->post_title); ?>">
            </label>
            <button type="submit"><?php esc_html_e('Save changes', 'pausatf-results'); ?></button>
            <?php if ($edit->post_status === 'draft') : ?>
                <button type="submit" name="submit_review" value="1"><?php esc_html_e('Submit for review', 'pausatf-results'); ?></button>
            <?php endif; ?>
            <a href="<?php echo esc_url($base); ?>"><?php esc_html_e('Cancel', 'pausatf-results'); ?></a>
        </form>
    <?php elseif ($editing) : ?>
        <p role="alert"><?php esc_html_e('Only your drafts and pending events can be renamed here.', 'pausatf-results'); ?></p>
    <?php endif; ?>

    <h2 id="<?php echo esc_attr($uid); ?>-events" tabindex="-1"><?php esc_html_e('My events', 'pausatf-results'); ?></h2>
    <?php if (!$events) : ?>
        <p><?php esc_html_e('Create your first event below to upload results.', 'pausatf-results'); ?></p>
    <?php else : ?>
        <div class="rd-grid" data-filters hidden>
            <label><?php esc_html_e('Event year', 'pausatf-results'); ?>
                <select data-year-filter>
                    <option value=""><?php esc_html_e('All years', 'pausatf-results'); ?></option>
                    <?php foreach ($years as $year) : ?>
                        <option value="<?php echo esc_attr($year); ?>"><?php echo esc_html($year); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label><?php esc_html_e('Event status', 'pausatf-results'); ?>
                <select data-status-filter>
                    <option value=""><?php esc_html_e('All statuses', 'pausatf-results'); ?></option>
                    <?php foreach ($statuses as $key => $label) : ?>
                        <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <a class="rd-table-link" href="#<?php echo esc_attr($uid); ?>-table"><?php esc_html_e('Focus the event table to scroll with the arrow keys', 'pausatf-results'); ?></a>
        <div id="<?php echo esc_attr($uid); ?>-table" class="rd-scroll" tabindex="-1" role="region" aria-labelledby="<?php echo esc_attr($uid); ?>-events">
            <table class="events-table">
                <caption><?php esc_html_e('Events by competition date, newest first', 'pausatf-results'); ?></caption>
                <thead><tr>
                    <?php foreach ([__('Event name', 'pausatf-results'), __('Date', 'pausatf-results'), __('Location', 'pausatf-results'),
                        __('Type', 'pausatf-results'), __('Results', 'pausatf-results'), __('Status', 'pausatf-results'),
                        __('Actions', 'pausatf-results')] as $label) : ?>
                        <th scope="col"><?php echo esc_html($label); ?></th>
                    <?php endforeach; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($events as $event) :
                    $id = $event['id'];
                    /* translators: %d is the event ID. */
                    $title = $event['title'] ?: sprintf(__('Event #%d', 'pausatf-results'), $id);
                    $published = $event['status'] === 'publish';
                    $editor = $published ? get_edit_post_link($id, 'raw') : add_query_arg('rd_edit', $id, $base) . '#' . $uid . '-edit';
                    ?>
                    <tr data-id="<?php echo esc_attr($id); ?>" data-year="<?php echo esc_attr(substr($event['event_date'], 0, 4)); ?>"
                        data-status="<?php echo esc_attr($event['status']); ?>">
                        <th scope="row"><?php echo esc_html($title); ?></th>
                        <td><?php echo esc_html($event['event_date']); ?></td>
                        <td><?php echo esc_html($event['location']); ?></td>
                        <td><?php echo esc_html($event['event_type']); ?></td>
                        <td><?php echo esc_html(number_format_i18n($event['result_count'])); ?></td>
                        <td><?php echo esc_html($statuses[$event['status']]); ?></td>
                        <td>
                            <?php if ($editor) : ?>
                                <a href="<?php echo esc_url($editor); ?>"
                                   aria-label="<?php /* translators: %s is the event title. */ echo esc_attr(sprintf(__('Edit %s', 'pausatf-results'), $title)); ?>"><?php esc_html_e('Edit', 'pausatf-results'); ?></a>
                            <?php endif; ?>
                            <?php if ($can_upload) : ?>
                                <a href="<?php echo esc_url(add_query_arg('rd_upload', $id, $base) . '#' . $uid . '-upload'); ?>"
                                   aria-label="<?php /* translators: %s is the event title. */ echo esc_attr(sprintf(__('Upload results for %s', 'pausatf-results'), $title)); ?>"><?php esc_html_e('Upload', 'pausatf-results'); ?></a>
                            <?php endif; ?>
                            <?php if ($published && ($link = get_permalink($id))) : ?>
                                <a href="<?php echo esc_url($link); ?>"
                                   aria-label="<?php /* translators: %s is the event title. */ echo esc_attr(sprintf(__('View %s', 'pausatf-results'), $title)); ?>"><?php esc_html_e('View', 'pausatf-results'); ?></a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div data-pages hidden>
            <button type="button" data-prev><?php esc_html_e('Previous events', 'pausatf-results'); ?></button>
            <span role="status" aria-atomic="true" data-count
                  data-empty="<?php esc_attr_e('No matching events.', 'pausatf-results'); ?>"
                  data-range="<?php
                    /* translators: %1$s is the first event, %2$s the last and %3$s the filtered total. */
                    esc_attr_e('Events %1$s–%2$s of %3$s', 'pausatf-results');
                  ?>"></span>
            <button type="button" data-next><?php esc_html_e('Next events', 'pausatf-results'); ?></button>
        </div>
    <?php endif; ?>

    <?php if ($can_upload && $events) :
        $csv = class_exists(CSVImporter::class, false);
        $hytek = class_exists(Integrations\HyTekImporter::class, false);
        $accept = '.htm,.html' . ($csv ? ',.csv' : '') . ($hytek ? ',.hy3,.cl2,.hyv,.zip' : '');
        ?>
        <h2 id="<?php echo esc_attr($uid); ?>-upload" tabindex="-1"><?php esc_html_e('Upload results', 'pausatf-results'); ?></h2>
        <form class="upload-form" action="<?php echo esc_url($endpoint); ?>" method="post" enctype="multipart/form-data">
            <input type="hidden" name="action" value="pausatf_rd_upload">
            <input type="hidden" name="rd_nonce" value="<?php echo esc_attr(wp_create_nonce('pausatf_rd_upload')); ?>">
            <?php wp_referer_field(); ?>
            <label><?php esc_html_e('Event (required)', 'pausatf-results'); ?>
                <select required name="event_id">
                    <option value=""><?php esc_html_e('Choose an event', 'pausatf-results'); ?></option>
                    <?php foreach ($events as $event) : ?>
                        <option value="<?php echo esc_attr($event['id']); ?>" <?php selected($selected, $event['id']); ?>>
                            <?php echo esc_html($event['title'] . ' · ' . $event['event_date'] . ' (#' . $event['id'] . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="rd-grid">
                <label><?php esc_html_e('Results file (required)', 'pausatf-results'); ?>
                    <input type="file" name="results_file" required accept="<?php echo esc_attr($accept); ?>"
                        aria-describedby="<?php echo esc_attr($uid); ?>-limits">
                </label>
                <label><?php esc_html_e('File format', 'pausatf-results'); ?>
                    <select name="format">
                        <option value="auto"><?php esc_html_e('Detect from filename', 'pausatf-results'); ?></option>
                        <option value="html">HTML</option>
                        <?php if ($csv) : ?><option value="csv">CSV</option><?php endif; ?>
                        <?php if ($hytek) : ?><option value="hytek">Hy-Tek</option><?php endif; ?>
                    </select>
                </label>
            </div>
            <p id="<?php echo esc_attr($uid); ?>-limits"><?php
                esc_html_e('Uploads are not retained. Keep the original file in PAUSATF\'s controlled evidence storage. Use a listed format up to 10 MiB, subject to the server limit.', 'pausatf-results');
                if ($hytek) {
                    echo ' ' . esc_html__('Hy-Tek accepts individual results in HY3, CL2, HYV or ZIP files.', 'pausatf-results');
                }
            ?></p>
            <label><input type="checkbox" name="replace_existing" value="1" aria-describedby="<?php echo esc_attr($uid); ?>-replace">
                <?php esc_html_e('Replace existing results', 'pausatf-results'); ?></label>
            <p id="<?php echo esc_attr($uid); ?>-replace"><?php esc_html_e('Leave unchecked to append. Replacement removes every existing result for this event. Back up the event and verify the complete file first.', 'pausatf-results'); ?></p>
            <button type="submit"><?php esc_html_e('Upload results', 'pausatf-results'); ?></button>
        </form>
    <?php endif; ?>

    <h2 id="<?php echo esc_attr($uid); ?>-new" tabindex="-1"><?php esc_html_e('Create event', 'pausatf-results'); ?></h2>
    <form class="event-form" action="<?php echo esc_url($endpoint); ?>" method="post">
        <input type="hidden" name="action" value="pausatf_rd_create_event">
        <input type="hidden" name="create_nonce" value="<?php echo esc_attr(wp_create_nonce('pausatf_rd_create')); ?>">
        <?php wp_referer_field(); ?>
        <div class="rd-grid">
            <label><?php esc_html_e('Event name (required)', 'pausatf-results'); ?><input type="text" name="event_name" required></label>
            <label><?php esc_html_e('Event date (required)', 'pausatf-results'); ?><input type="date" name="event_date" required></label>
            <label><?php esc_html_e('Location', 'pausatf-results'); ?><input type="text" name="event_location"></label>
            <label><?php esc_html_e('Event type', 'pausatf-results'); ?>
                <select name="event_type">
                    <option value="road"><?php esc_html_e('Road race', 'pausatf-results'); ?></option>
                    <option value="track"><?php esc_html_e('Track and field', 'pausatf-results'); ?></option>
                    <option value="xc"><?php esc_html_e('Cross country', 'pausatf-results'); ?></option>
                    <option value="trail"><?php esc_html_e('Trail or ultra', 'pausatf-results'); ?></option>
                    <option value="racewalk"><?php esc_html_e('Race walk', 'pausatf-results'); ?></option>
                </select>
            </label>
            <label><?php esc_html_e('Distance', 'pausatf-results'); ?><input type="text" name="event_distance"></label>
            <label><?php esc_html_e('USATF sanctioned?', 'pausatf-results'); ?>
                <select name="usatf_sanctioned">
                    <option value="0"><?php esc_html_e('No', 'pausatf-results'); ?></option>
                    <option value="1"><?php esc_html_e('Yes', 'pausatf-results'); ?></option>
                </select>
            </label>
        </div>
        <label><?php esc_html_e('Description', 'pausatf-results'); ?><textarea name="event_description" rows="4"></textarea></label>
        <label><?php esc_html_e('Website (include https:// or http://)', 'pausatf-results'); ?><input type="url" name="event_website"></label>
        <button type="submit" name="save_draft" value="1"><?php esc_html_e('Save as draft', 'pausatf-results'); ?></button>
        <button type="submit"><?php esc_html_e('Submit for review', 'pausatf-results'); ?></button>
    </form>
</div>
