<?php
/** Import one complete race from a provider without overwriting a calendar event. */
declare(strict_types=1);

namespace PAUSATF\Results;

use PAUSATF\Results\Storage\ResultsRepository;

defined('ABSPATH') || exit;

final class ProviderRace {
    /**
     * @param array<string,string> $event
     * @param list<array<string,mixed>> $results
     * @param callable(array<string,mixed>,string):array<string,mixed> $map
     * @return array<string,mixed>
     */
    public static function import(string $source, string $race_id, array $event, array $results, callable $map): array {
        if (!in_array($source, ['chronotrack', 'mylaps', 'webscorer', 'ultrasignup', 'runsignup', 'athlinks'], true)
            || !self::valid_id($race_id) || !$results || !array_is_list($results)
            || sanitize_text_field($event['name'] ?? '') === '') {
            return self::failure(__('Check the race details and results.', 'pausatf-results'));
        }

        $history = $source === 'athlinks';
        $field = match ($source) {
            'runsignup' => 'result_id',
            'athlinks' => 'athlinks_result_id',
            default => 'resultId',
        };
        $rows = $seen = [];
        $hash = hash_init('sha256');
        hash_update($hash, serialize([$source, $race_id, $event]));
        foreach ($results as $index => $raw) {
            try {
                if (!is_array($raw) || array_is_list($raw)) {
                    throw new \InvalidArgumentException();
                }
                $json = json_encode($raw, JSON_THROW_ON_ERROR, 64);
                $row = $map($raw, PlacementTime::GUN);
                if (strlen($json) > 65535 || !ResultFields::valid_result($row)) {
                    throw new \InvalidArgumentException();
                }
                // Preserve tied or unnamed-bib performances and distinct heats.
                $key = ResultFields::csv_fingerprint($raw);
                $identity = $key;
                if (isset($raw[$field])) {
                    $id = $raw[$field];
                    if ((!is_string($id) && !is_int($id)) || !self::valid_id((string) $id)) {
                        throw new \InvalidArgumentException();
                    }
                    $identity = 'id:' . $id;
                }
                if (($row['bib'] ?? '') !== '' || isset($raw[$field])) {
                    if (isset($seen[$identity])) {
                        return self::failure(sprintf(
                            /* translators: 1: repeated result number, 2: original result number. */
                            __('Result %1$d repeats result %2$d.', 'pausatf-results'), $index + 1, $seen[$identity]
                        ));
                    }
                    $seen[$identity] = $index + 1;
                }
                hash_update($hash, $key);
                unset($row['_local_athlete']);
                if ($history) {
                    $row['_local_athlete'] = (int) $event['local_athlete'];
                }
                $rows[] = ListedSex::columns($row['sex'] ?? null) + $row + ['raw_data' => $json];
            } catch (\InvalidArgumentException | \JsonException) {
                return self::failure(sprintf(
                    /* translators: %d is a one-based result number. */
                    __('Check the provider fields for result %d.', 'pausatf-results'), $index + 1
                ));
            }
        }

        unset($seen);

        // Claim the race before looking up its post. An event lock alone cannot
        // serialize two first imports when the WordPress post does not exist yet.
        $lock = 'pausatf_race_create_' . hash('sha256', $source . ':' . strtolower($race_id));
        if (!add_option($lock, '1', '', false)) {
            return self::failure(__('Check for another import of this race.', 'pausatf-results'));
        }
        try {
            $key = $history ? '_pausatf_athlinks_race_id' : '_pausatf_' . $source . '_id';
            $digest = hash_final($hash);
            // Include recoverable events in the trash. Restoring an event should
            // never leave two copies of a published result set.
            $existing = get_posts([
                'post_type' => 'pausatf_event', 'post_status' => array_values(get_post_stati()), 'fields' => 'ids',
                'posts_per_page' => $source === 'runsignup' ? -1 : 2, 'meta_key' => $key, 'meta_value' => $race_id,
                'cache_results' => false,
            ]);
            global $wpdb;
            if (empty($wpdb->last_error) && $source === 'runsignup' && $existing) {
                $existing = self::matching_events($existing, $event);
            }
            if (!empty($wpdb->last_error) || count($existing) > 1) {
                return self::failure(__('Could not identify a single event for this race. Review the event list.', 'pausatf-results'));
            }
            $meta = [
                $key => $race_id,
                '_pausatf_provider_pending' => $digest,
                '_pausatf_import_source' => $source,
                '_pausatf_event_date' => $event['date'] ?? '',
                '_pausatf_event_location' => sanitize_text_field($event['location'] ?? ''),
            ];
            if ($source === 'runsignup') {
                $meta['_pausatf_runsignup_event_id'] = $event['event_id'];
                $meta['_pausatf_runsignup_set_id'] = $event['set_id'];
            }
            if ($history) {
                $meta['_pausatf_event_distance'] = $event['distance'];
            }
            if ($source === 'ultrasignup') {
                $meta['_pausatf_event_distance'] = $event['distance'] ?? '';
                $meta['_pausatf_event_distance_unit'] = $event['distance_unit'] ?? '';
            }
            $id = $existing ? (int) $existing[0] : wp_insert_post(wp_slash([
                'post_type' => 'pausatf_event',
                'post_title' => sanitize_text_field($event['name']),
                'post_status' => 'draft',
                'meta_input' => $meta + (($history || isset($event['type'])) ? ['_pausatf_imported_at' => current_time('mysql')] : []),
            ]), true);
            if (is_wp_error($id) || !$id) {
                return self::failure(__('Could not create the race draft.', 'pausatf-results'));
            }
            $append = $history && $existing && get_post_status($id) === 'publish';
            if ($append) {
                // Recheck the date, distance and source under the event lock.
                $meta = [$key => $race_id, '_pausatf_import_source' => $source];
            } elseif (get_post_status($id) !== 'draft') {
                return self::failure(__('Review the existing event before importing this race again.', 'pausatf-results'), $id);
            }

            if ($append) {
                foreach ($meta as $field => $value) {
                    if (get_post_meta($id, $field, false) !== [$value]) {
                        return self::failure(__('Review the race details before retrying.', 'pausatf-results'), $id);
                    }
                }
            } elseif (!self::untouched_draft($id, $event, $meta)) {
                return self::failure(__('Review the race details before retrying.', 'pausatf-results'), $id);
            }

            // Placement filters need the actual event ID. Validate both source times
            // before creating the draft, then apply the stated basis once it exists.
            $basis = PlacementTime::basis($id);
            if (in_array($source, ['chronotrack', 'runsignup', 'athlinks'], true) && $basis !== PlacementTime::GUN) {
                foreach ($results as $i => $raw) {
                    $selected = $map($raw, $basis);
                    $rows[$i]['time_seconds'] = $selected['time_seconds'];
                    $rows[$i]['time_display'] = $selected['time_display'];
                }
            }
            $repo = new ResultsRepository();
            if ($append) {
                $added = $repo->append_athlinks($id, $race_id, $event, $rows);
                if ($added === null) {
                    return self::failure(__('Check existing Athlinks results before retrying.', 'pausatf-results'), $id);
                }
                if ($added) {
                    do_action('pausatf_results_imported', $id, $added);
                }
                return ['success' => true, 'event_id' => $id, 'source' => $source, 'imported' => $added];
            }
            $stored = 0;
            if ($existing) {
                $stored = $repo->provider_draft_size($id, $rows);
                if ($stored !== 0 && $stored !== count($rows)) {
                    return self::failure(__('The draft results have changed. Review the event before retrying.', 'pausatf-results'), $id);
                }
            }
            if (($history || isset($event['type'])) && !self::race_terms($id, $event, $stored > 0)) {
                return self::failure(__('Check the draft event type and season before retrying.', 'pausatf-results'), $id);
            }
            if ($stored > 0) {
                return self::publish($id, $source, $stored);
            }
            $batch = $repo->store_provider_rows($id, $rows, $digest);
            if (!$batch->is_success()) {
                return self::failure($batch->errors[0]['message'], $id);
            }

            // WordPress count listeners can edit the calendar after the rows commit.
            if (!self::untouched_draft($id, $event, $meta)
                || (($history || isset($event['type'])) && !self::race_terms($id, $event, true))) {
                return self::failure(__('Review changes to the draft before retrying.', 'pausatf-results'), $id)
                    + ['imported' => $batch->inserted_records];
            }
            return self::publish($id, $source, $batch->inserted_records);
        } finally {
            delete_option($lock);
        }
    }

    /**
     * A RunSignup race spans editions and distances. Only exclude an existing
     * post when both identifiers establish that its results belong elsewhere.
     * @param int[] $ids
     * @param array<string,string> $event
     * @return list<int>
     */
    private static function matching_events(array $ids, array $event): array {
        update_meta_cache('post', $ids);
        $matches = [];
        foreach ($ids as $id) {
            foreach (['event_id' => '_pausatf_runsignup_event_id', 'set_id' => '_pausatf_runsignup_set_id'] as $name => $key) {
                $values = get_post_meta((int) $id, $key, false);
                if (!is_array($values) || count($values) !== 1 || !is_string($values[0])
                    || !preg_match('/^[1-9]\d*$/D', $values[0]) || $values[0] === $event[$name]) {
                    $matches[] = (int) $id;
                    break;
                }
            }
        }
        return $matches;
    }

    /** @param array<string,string> $event */
    private static function race_terms(int $id, array $event, bool $complete): bool {
        $terms = isset($event['type']) ? ['pausatf_event_type' => $event['type']] : [];
        if (!empty($event['date'])) {
            $terms['pausatf_season'] = substr($event['date'], 0, 4);
        }
        foreach ($terms as $taxonomy => $term) {
            $saved = wp_get_object_terms($id, $taxonomy, ['fields' => 'ids']);
            if ($saved === [] && !$complete) {
                if (is_wp_error(wp_set_object_terms($id, $term, $taxonomy))) {
                    return false;
                }
                $saved = wp_get_object_terms($id, $taxonomy, ['fields' => 'ids']);
            }
            // WordPress can resolve an existing slug with a different label.
            // Check the relationship by ID, including after an apparent success.
            $expected = term_exists($term, $taxonomy);
            if (!is_array($saved) || count($saved) !== 1 || !is_array($expected)
                || (int) reset($saved) !== (int) $expected['term_id']) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string,string> $event
     * @param array<string,string> $meta
     */
    private static function untouched_draft(int $id, array $event, array $meta): bool {
        foreach ($meta as $field => $value) {
            if (get_post_meta($id, $field, false) !== [$value]) {
                return false;
            }
        }
        $post = get_post($id);
        return is_object($post) && $post->post_type === 'pausatf_event' && $post->post_status === 'draft'
            && (int) $post->post_author === get_current_user_id()
            && wp_specialchars_decode($post->post_title, ENT_QUOTES) === wp_specialchars_decode(sanitize_text_field($event['name']), ENT_QUOTES)
            && $post->post_content === '' && $post->post_excerpt === ''
            && EventDate::get($id) === ($event['date'] ?? '');
    }

    /** @return array<string,mixed> */
    private static function publish(int $id, string $source, int $count): array {
        $updated = wp_update_post(['ID' => $id, 'post_status' => 'publish'], true);
        if ($updated !== $id || get_post_status($id) !== 'publish') {
            return self::failure(__('The draft contains results. Check publication before retrying.', 'pausatf-results'), $id)
                + ['imported' => $count];
        }
        delete_post_meta($id, '_pausatf_provider_pending');
        do_action('pausatf_results_imported', $id, $count);
        return ['success' => true, 'event_id' => $id, 'source' => $source, 'imported' => $count];
    }

    /** Parse elapsed race time without dropping fractions before placement. */
    public static function duration(string $value): ?float {
        $value = trim($value);
        if ($value === '' || preg_match('/^(DNF|DNS|DQ|DSQ|DNP|NT)$/iD', $value)) {
            return null;
        }
        if (strlen($value) > 20 || !preg_match('/^(\d+):(?:([0-5]\d):)?([0-5]\d(?:\.\d+)?)$/D', $value, $m)) {
            throw new \InvalidArgumentException();
        }
        $seconds = $m[2] === '' ? (float) $m[1] * 60 : (float) $m[1] * 3600 + (int) $m[2] * 60;
        $seconds += (float) $m[3];
        if ($seconds > 4294967295) {
            throw new \InvalidArgumentException();
        }
        return $seconds;
    }

    public static function valid_id(string $id): bool {
        return trim($id) === $id && $id !== '' && $id !== '.' && $id !== '..'
            && !preg_match('/[\x00-\x1f\x7f]/', $id) && mb_check_encoding($id, 'UTF-8');
    }

    /** @return array{success:false,error:string,event_id?:int} */
    public static function failure(string $message, int $id = 0): array {
        $result = ['success' => false, 'error' => $message];
        if ($id) {
            $result['event_id'] = $id;
        }
        return $result;
    }
}
