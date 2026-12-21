<?php
/** Live event corrections. */
declare(strict_types=1);

namespace PAUSATF\Results\Admin;

use PAUSATF\Results\JetpackShell;
use PAUSATF\Results\Storage\ResultCorrections;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/../includes/class-jetpack-shell.php';

final class CorrectionsPage {
    private const PAGE = 'pausatf-results-corrections';

    /** @param array<string,mixed> $input */
    private static function text(array $input, string $name): string {
        return is_string($input[$name] ?? null) ? wp_unslash($input[$name]) : '';
    }

    /** @param array<string,mixed> $input */
    private static function id(array $input, string $name): int {
        return (int) filter_var(self::text($input, $name), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    }

    /** @param array<string,int|string> $args */
    private static function url(int $event, array $args = []): string {
        if (isset($args['runner'])) {
            $args['runner'] = rawurlencode((string) $args['runner']);
        }
        return add_query_arg(['page' => self::PAGE, 'event_id' => $event] + $args, admin_url('admin.php'));
    }

    public static function save(): void {
        $event = self::id($_POST, 'event_id');
        $id = self::id($_POST, 'result_id');
        $version = self::text($_POST, 'version');
        if (!$id || !ResultCorrections::allowed($event)) {
            wp_die(esc_html__('You cannot edit this result.', 'pausatf-results'), '', ['response' => 403]);
        }
        check_admin_referer("pausatf_correct_result_$event:{$id}:$version");
        $field = self::text($_POST, 'field');
        $status = 'invalid';
        // Only an explicitly submitted blank value can clear a field.
        if (is_string($_POST['value'] ?? null)) {
            $status = ResultCorrections::change(
                $event, $id, $version, $field, self::text($_POST, 'value'), self::text($_POST, 'reason')
            );
        }
        wp_safe_redirect(self::url($event, [
            'result_id' => $id, 'outcome' => $status,
            'runner' => sanitize_text_field(self::text($_POST, 'runner')), 'paged' => self::id($_POST, 'paged'),
        ]));
        exit;
    }

    /** @return array<string,string> */
    private static function labels(): array {
        return [
            'bib' => __('Bib', 'pausatf-results'),
            'club' => __('Club', 'pausatf-results'),
            'division' => __('Division', 'pausatf-results'),
            'place' => __('Place', 'pausatf-results'),
            'division_place' => __('Division place', 'pausatf-results'),
            'time_display' => __('Finish time', 'pausatf-results'),
            'pace' => __('Pace', 'pausatf-results'),
        ];
    }

    public static function render(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You cannot edit results.', 'pausatf-results'), '', ['response' => 403]);
        }
        $event = self::id($_GET, 'event_id');
        $id = self::id($_GET, 'result_id');
        JetpackShell::open_page(
            self::PAGE,
            __('Result Corrections', 'pausatf-results'),
            __('Audit-logged live result field adjustments and versioned undo history', 'pausatf-results')
        );
        ?>
        <div class="pausatf-section">
            <form class="pausatf-jp-inline-form" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE); ?>">
                <label for="event_id"><?php esc_html_e('Event ID', 'pausatf-results'); ?></label>
                <input id="event_id" name="event_id" type="number" min="1" required value="<?php echo esc_attr((string) ($event ?: '')); ?>">
                <label for="runner"><?php esc_html_e('Athlete or bib (optional)', 'pausatf-results'); ?></label>
                <input id="runner" name="runner" type="search" value="<?php echo esc_attr(self::text($_GET, 'runner')); ?>">
                <button class="button button-primary"><?php esc_html_e('Find results', 'pausatf-results'); ?></button>
            </form>
            <?php
            if ($event && ResultCorrections::allowed($event)) {
                echo '<h2>' . esc_html(get_the_title($event)) . '</h2>';
                if ($id) {
                    self::edit($event, $id);
                } else {
                    self::results($event);
                }
            } elseif ($event) {
                echo '<p role="alert">' . esc_html__('Choose an event you can edit.', 'pausatf-results') . '</p>';
            }
            ?>
        </div>
        <?php
        JetpackShell::close_page();
    }

    private static function results(int $event): void {
        global $wpdb;
        $runner = sanitize_text_field(self::text($_GET, 'runner'));
        $page = max(1, min(1000000, self::id($_GET, 'paged')));
        $size = 25;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, athlete_name, bib, place FROM {$wpdb->prefix}pausatf_results
             WHERE event_id = %d AND (athlete_name LIKE %s OR bib = %s)
             ORDER BY id LIMIT %d OFFSET %d",
            $event, '%' . $wpdb->esc_like($runner) . '%', $runner, $size + 1, ($page - 1) * $size
        ));
        if ($wpdb->last_error !== '') {
            echo '<p role="alert">' . esc_html__('Could not load results. Try again.', 'pausatf-results') . '</p>';
            return;
        }
        if (!$rows) {
            echo '<p>' . esc_html__('No matching results.', 'pausatf-results') . '</p>';
        }
        echo '<ul>';
        foreach (array_slice($rows, 0, $size) as $row) {
            printf('<li><a href="%s">%s</a></li>', esc_url(self::url($event, ['result_id' => $row->id, 'runner' => $runner, 'paged' => $page])), esc_html(sprintf(
                /* translators: 1: athlete, 2: bib, 3: place, 4: result ID. */
                __('%1$s, bib %2$s, place %3$s (result %4$d)', 'pausatf-results'),
                $row->athlete_name, $row->bib ?? '—', $row->place ?? '—', $row->id
            )));
        }
        echo '</ul>';
        foreach ([-1 => __('Previous results', 'pausatf-results'), 1 => __('Next results', 'pausatf-results')] as $step => $text) {
            if ($step < 0 ? $page > 1 : count($rows) > $size) {
                printf('<a class="button" href="%s">%s</a> ', esc_url(self::url($event, [
                    'runner' => $runner, 'paged' => $page + $step,
                ])), esc_html($text));
            }
        }
        self::history(ResultCorrections::history($event));
    }

    private static function edit(int $event, int $id): void {
        $runner = sanitize_text_field(self::text($_GET, 'runner'));
        $page = max(1, self::id($_GET, 'paged'));
        printf('<a href="%s">%s</a>', esc_url(self::url($event, ['runner' => $runner, 'paged' => $page])),
            esc_html__('Return to matching results', 'pausatf-results'));
        $state = ResultCorrections::preview($event, $id);
        if (!$state) {
            echo '<p role="alert">' . esc_html__('Result or history unavailable. Check the event.', 'pausatf-results') . '</p>';
            return;
        }
        $messages = [
            'saved' => __('Change recorded.', 'pausatf-results'),
            'reason' => __('Enter a reason of up to 500 characters.', 'pausatf-results'),
            'unchanged' => __('The new value matches the stored value. Enter a different value.', 'pausatf-results'),
            'invalid' => __('Select a field and check the new value against the limits below.', 'pausatf-results'),
            'stale' => __('The result changed. Review the current values before trying again.', 'pausatf-results'),
            'failed' => __('Save could not be confirmed. Check the history before retrying.', 'pausatf-results'),
            'denied' => __('You cannot edit this result.', 'pausatf-results'),
        ];
        $status = self::text($_GET, 'outcome');
        if ($status === 'saved') {
            echo '<p role="status">' . esc_html($messages[$status]) . '</p>';
        } elseif (isset($messages[$status])) {
            echo '<p role="alert">' . esc_html($messages[$status]) . '</p>';
        }
        $labels = self::labels();
        $row = $state['row'];
        $version = $state['version'];
        ?>
        <h3><?php echo esc_html(sprintf(
            /* translators: 1: result ID, 2: athlete name. */
            __('Result #%1$d — %2$s', 'pausatf-results'), $id, $row['athlete_name']
        )); ?></h3>
        <dl>
            <?php foreach ($labels as $key => $label) : ?>
                <dt><?php echo esc_html($label); ?></dt><dd><?php echo esc_html($row[$key] ?? '—'); ?></dd>
            <?php endforeach; ?>
        </dl>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field("pausatf_correct_result_$event:{$id}:$version"); ?>
            <input type="hidden" name="runner" value="<?php echo esc_attr($runner); ?>">
            <input type="hidden" name="paged" value="<?php echo esc_attr((string) $page); ?>">
            <input type="hidden" name="action" value="pausatf_correct_result">
            <input type="hidden" name="event_id" value="<?php echo esc_attr((string) $event); ?>">
            <input type="hidden" name="result_id" value="<?php echo esc_attr((string) $id); ?>">
            <input type="hidden" name="version" value="<?php echo esc_attr($version); ?>">
            <p><label for="field"><?php esc_html_e('Field or action', 'pausatf-results'); ?></label>
                <select name="field" id="field" required>
                    <option value=""><?php esc_html_e('Select a change', 'pausatf-results'); ?></option>
                    <?php foreach ($labels as $key => $label) : ?>
                        <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                    <?php if ($state['latest']) : ?>
                        <option value="undo"><?php echo esc_html(sprintf(
                            /* translators: %d is a correction ID. */
                            __('Undo correction #%d', 'pausatf-results'), $state['latest']
                        )); ?></option>
                    <?php endif; ?>
                </select>
            </p>
            <p><label for="value"><?php esc_html_e('New value', 'pausatf-results'); ?></label>
                <input name="value" id="value" maxlength="100" aria-describedby="value-help"></p>
            <p id="value-help"><?php esc_html_e('Use up to 20 characters for bib or pace, 50 for division and 100 for club. Use 1–65535 for places. Use M:SS or H:MM:SS for finish times. Changing the time clears pace. Leave this box empty to clear any field except finish time, or to undo a correction.', 'pausatf-results'); ?></p>
            <p><label for="reason"><?php esc_html_e('Reason (required)', 'pausatf-results'); ?></label>
                <input name="reason" id="reason" class="regular-text" maxlength="500" required></p>
            <?php submit_button(__('Record change', 'pausatf-results')); ?>
        </form>
        <?php
        self::history($state['entries']);
    }

    /** @param array<string,mixed> $values */
    private static function describe(array $values): string {
        $labels = self::labels() + ['time_seconds' => __('Seconds', 'pausatf-results')];
        $items = [];
        foreach ($values as $key => $value) {
            $items[] = sprintf(
                /* translators: 1: result field, 2: stored value. */
                __('%1$s (%2$s)', 'pausatf-results'), $labels[$key], $value ?? __('empty', 'pausatf-results')
            );
        }
        return implode(', ', $items);
    }

    /** @param array<int,array<string,mixed>>|null $entries */
    private static function history(?array $entries): void {
        echo '<h3>' . esc_html__('Correction history', 'pausatf-results') . '</h3>';
        if ($entries === null) {
            echo '<p role="alert">' . esc_html__('Could not read correction history.', 'pausatf-results') . '</p>';
            return;
        }
        echo '<ol>';
        foreach (array_reverse($entries, true) as $key => $entry) {
            echo '<li>' . esc_html(sprintf(
                /* translators: 1: change ID, 2: result ID, 3: UTC time, 4: user ID, 5: action, 6: old values, 7: new values, 8: reason. */
                __('#%1$d, result %2$d, %3$s, user %4$d. %5$s from %6$s to %7$s. %8$s', 'pausatf-results'),
                $key, $entry['result'], $entry['time'], $entry['actor'],
                $entry['undo'] ? sprintf(
                    /* translators: %d is a correction ID. */
                    __('Undo #%d', 'pausatf-results'), $entry['undo']
                ) : __('Correction', 'pausatf-results'),
                self::describe($entry['before']),
                self::describe($entry['after']), $entry['reason']
            )) . '</li>';
        }
        echo '</ol>';
    }
}
