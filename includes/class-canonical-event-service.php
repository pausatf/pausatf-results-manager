<?php
/**
 * Canonical event import service.
 *
 * Accepts the normalized records produced by the external extraction pipeline
 * and projects them into the existing event and results data model.
 */

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-result-fields.php';

class CanonicalEventService {
    /**
     * @param array<string, mixed> $record
     * @return array{event_id:int, event_uid:string, results_imported:int, status:string|false}|\WP_Error
     */
    public function import(array $record, bool $publish = false): array|\WP_Error {
        $uid = $record['event_uid'] ?? $record['id'] ?? '';
        $uid = is_string($uid) || is_int($uid) ? sanitize_text_field((string) $uid) : '';
        $name = is_string($record['name'] ?? null) ? sanitize_text_field($record['name']) : '';
        if ($uid === '' || $name === '') {
            return new \WP_Error('invalid_event', __('A canonical event requires event_uid and name.', 'pausatf-results'));
        }

        $rows = array_key_exists('results', $record) ? $record['results'] : [];
        if (!is_array($rows) || !array_is_list($rows)) {
            return new \WP_Error('invalid_results', __('Results must be a list of rows.', 'pausatf-results'));
        }
        $results = $this->normalize_results($rows);
        if (is_wp_error($results)) {
            return $results;
        }

        foreach (['date', 'startDate', 'endDate', 'start_datetime', 'end_datetime'] as $key) {
            if (!isset($record[$key]) || $record[$key] === '') {
                continue;
            }
            $value = $record[$key];
            $date = is_string($value) ? date_parse($value) : null;
            if (!$date || $date['error_count'] || $date['warning_count']
                || !$date['year'] || !$date['month'] || !$date['day'] || strtotime($value) === false) {
                return new \WP_Error('invalid_date', __('Check the event dates before importing.', 'pausatf-results'));
            }
        }
        $encoded = wp_json_encode($record);
        if ($encoded === false) {
            return new \WP_Error('invalid_event', __('Could not encode the source event.', 'pausatf-results'));
        }

        $meta = $this->event_meta($record, $uid, $encoded);
        $event_id = Storage\ImportLocks::run([
            'uid' => $uid,
            'url' => $meta['_pausatf_source_url'] ?? null,
            'day' => EventDate::from_meta(
                $meta[EventDate::START_META] ?? '', $meta[EventDate::LEGACY_META] ?? '', $meta[EventDate::TIMEZONE_META] ?? ''
            ),
        ], fn(Storage\ImportLocks $locks) => $this->write_event($record, $publish, $name, $meta, $results, $locks));
        if (is_wp_error($event_id)) {
            return $event_id;
        }

        update_post_meta($event_id, '_pausatf_last_synced_at', current_time('mysql', true));

        return [
            'event_id' => (int) $event_id,
            'event_uid' => $uid,
            'results_imported' => count($results),
            'status' => get_post_status($event_id),
        ];
    }

    /**
     * @param array<string,mixed> $record
     * @param array<string,string> $meta
     * @param array<int,array<string,mixed>> $results
     */
    private function write_event(
        array $record, bool $publish, string $name, array $meta, array $results, Storage\ImportLocks $locks
    ): int|\WP_Error {
        $uid = $meta['_pausatf_event_uid'];
        $event_id = Storage\ResultsRepository::event_for_uid($uid);
        if (is_wp_error($event_id)) {
            return $event_id;
        }
        $new_event = !$event_id;
        $post = [
            'post_type' => 'pausatf_event',
            'post_title' => $name,
            'post_content' => wp_kses_post((string) ($record['description'] ?? '')),
            'post_status' => $publish ? 'publish' : 'draft',
            'meta_input' => $meta,
        ];

        if (!$locks->owned()) {
            return Storage\ImportLocks::busy();
        }
        if ($event_id) {
            $post['ID'] = $event_id;
        }
        if ($results) {
            $event_id = (new Storage\ResultsRepository())->replace_event_results(
                $post, $results, fn(int $id) => $this->set_taxonomies($id, $record), locks: $locks
            );
        } else {
            if ($event_id && !$locks->reserve_event($event_id)) {
                return Storage\ImportLocks::busy();
            }
            $event_id = $event_id ? wp_update_post($post, true) : wp_insert_post($post, true);
            if (!is_wp_error($event_id)) {
                if ($new_event ? !$locks->reserve_event($event_id) : !$locks->owned()) {
                    return Storage\ImportLocks::interrupted($event_id);
                }
                $this->set_taxonomies((int) $event_id, $record);
                if ($new_event && $locks->owned()) {
                    update_post_meta($event_id, '_pausatf_result_count', 0);
                }
            }
        }
        return $event_id;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, string>
     */
    private function event_meta(array $record, string $uid, string $encoded): array {
        $location = is_array($record['location'] ?? null) ? $record['location'] : [];
        $address = is_array($location['address'] ?? null) ? $location['address'] : [];
        $source = is_array($record['source'] ?? null) ? $record['source'] : [];
        $fields = [
            '_pausatf_event_uid' => $uid,
            '_pausatf_start_datetime' => $record['startDate'] ?? $record['start_datetime'] ?? '',
            '_pausatf_end_datetime' => $record['endDate'] ?? $record['end_datetime'] ?? '',
            '_pausatf_event_status' => $record['eventStatus'] ?? $record['event_status'] ?? 'scheduled',
            '_pausatf_attendance_mode' => $record['eventAttendanceMode'] ?? $record['attendance_mode'] ?? 'offline',
            '_pausatf_venue_name' => $location['name'] ?? $record['venue_name'] ?? '',
            '_pausatf_event_location' => $location['name'] ?? $record['location_text'] ?? '',
            '_pausatf_address_locality' => $address['addressLocality'] ?? $address['locality'] ?? '',
            '_pausatf_address_region' => $address['addressRegion'] ?? $address['region'] ?? '',
            '_pausatf_postal_code' => $address['postalCode'] ?? $address['postal_code'] ?? '',
            '_pausatf_country' => $address['addressCountry'] ?? $address['country'] ?? 'US',
            '_pausatf_map_url' => $location['hasMap'] ?? $record['map_url'] ?? '',
            '_pausatf_registration_url' => $record['registration_url'] ?? '',
            '_pausatf_registration_status' => $record['registration_status'] ?? '',
            '_pausatf_organizer_name' => is_array($record['organizer'] ?? null) ? ($record['organizer']['name'] ?? '') : ($record['organizer'] ?? ''),
            '_pausatf_organizer_url' => is_array($record['organizer'] ?? null) ? ($record['organizer']['url'] ?? '') : '',
            '_pausatf_source_site' => $source['site'] ?? $record['source_site'] ?? '',
            '_pausatf_source_hash' => $record['source_hash'] ?? hash('sha256', $encoded),
            '_pausatf_import_confidence' => (float) ($record['import_confidence'] ?? 1),
            '_pausatf_review_status' => $record['review_status'] ?? 'needs_review',
        ];

        if (!empty($record['date'])) {
            $fields['_pausatf_event_date'] = sanitize_text_field($record['date']);
        } elseif (!empty($fields['_pausatf_start_datetime'])) {
            $timestamp = strtotime($fields['_pausatf_start_datetime']);
            if ($timestamp !== false) {
                $fields['_pausatf_event_date'] = gmdate('Y-m-d', $timestamp);
            }
        }

        $fields = array_map(static fn($value) => is_scalar($value) ? sanitize_text_field((string) $value) : '', $fields);

        $url = $source['url'] ?? $record['source_url'] ?? null;
        if (is_string($url) && preg_match('~^https?://~i', $url) && parse_url($url, PHP_URL_HOST)) {
            $clean_url = esc_url_raw($url, ['http', 'https']);
            if ($clean_url !== '') {
                $fields['_pausatf_source_url'] = $clean_url;
            }
        }
        return $fields + $this->site_event_meta($fields);
    }

    /**
     * Date meta in PAUSATF Site's Events format, when that module is loaded.
     *
     * PAUSATF Site refuses to publish a pausatf_event without its own start
     * and timezone meta, and its calendar reads those keys. It stores local
     * times as 'Y-m-d H:i:s' with an IANA timezone name; a date-only record
     * becomes an all-day event. Returns no keys when the module is absent, the
     * site timezone is a non-zero UTC offset, or the start cannot be parsed.
     * The event state is always written: on an update the site validates the
     * stored value, and a missing one fails.
     *
     * @param array<string, string> $fields Sanitized Results Manager meta.
     * @return array<string, string>
     */
    private function site_event_meta(array $fields): array {
        if (
            !function_exists('pausatf_events_site_timezone') || !function_exists('pausatf_events_sanitize_state')
            || !defined('PAUSATF_EVENT_START_META') || !defined('PAUSATF_EVENT_END_META')
            || !defined('PAUSATF_EVENT_ALL_DAY_META') || !defined('PAUSATF_EVENT_TIMEZONE_META')
            || !defined('PAUSATF_EVENT_STATE_META')
        ) {
            return [];
        }
        $timezone = pausatf_events_site_timezone();
        $start_raw = $fields['_pausatf_start_datetime'] !== '' ? $fields['_pausatf_start_datetime'] : ($fields['_pausatf_event_date'] ?? '');
        if ($timezone === '' || $start_raw === '') {
            return [];
        }
        $zone = new \DateTimeZone($timezone);
        $all_day = (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_raw);
        $local = static function (string $value) use ($zone): string {
            try {
                return (new \DateTimeImmutable($value, $zone))->setTimezone($zone)->format('Y-m-d H:i:s');
            } catch (\Exception) {
                return '';
            }
        };
        $start = $local($start_raw);
        if ($start === '') {
            return [];
        }
        $end = $fields['_pausatf_end_datetime'] !== '' ? $local($fields['_pausatf_end_datetime']) : '';

        return [
            PAUSATF_EVENT_START_META => $start,
            PAUSATF_EVENT_END_META => $end !== '' && $end >= $start ? $end : '',
            PAUSATF_EVENT_ALL_DAY_META => $all_day ? '1' : '0',
            PAUSATF_EVENT_TIMEZONE_META => $timezone,
            // schema.org EventCancelled / EventPostponed, or a bare state name.
            PAUSATF_EVENT_STATE_META => pausatf_events_sanitize_state(
                preg_replace('/^event/', '', strtolower((string) preg_replace('#^.*/#', '', $fields['_pausatf_event_status'])))
            ),
        ];
    }

    /** @param array<string, mixed> $record */
    private function set_taxonomies(int $event_id, array $record): void {
        $taxonomy_map = [
            'pausatf_event_type' => $record['event_type'] ?? $record['eventType'] ?? null,
            'pausatf_discipline' => $record['discipline'] ?? null,
            'pausatf_series' => $record['series'] ?? null,
        ];
        foreach ($taxonomy_map as $taxonomy => $value) {
            if ($value !== null && $value !== '') {
                wp_set_object_terms($event_id, is_array($value) ? $value : [$value], $taxonomy);
            }
        }

        if (!empty($record['season'])) {
            wp_set_object_terms($event_id, (string) $record['season'], 'pausatf_season');
        } elseif (!empty($record['date'])) {
            $timestamp = strtotime($record['date']);
            if ($timestamp !== false) {
                wp_set_object_terms($event_id, gmdate('Y', $timestamp), 'pausatf_season');
            }
        }
        if (!empty($record['divisions']) && is_array($record['divisions'])) {
            wp_set_object_terms($event_id, $record['divisions'], 'pausatf_division');
        }
    }

    /**
     * Validate the entire submission before changing an event or replacing its results.
     *
     * @param list<mixed> $results
     * @return list<array<string, mixed>>|\WP_Error
     */
    private function normalize_results(array $results): array|\WP_Error {
        $seen = [];
        foreach ($results as $index => $row) {
            if (is_array($row)) {
                $athlete = is_array($row['athlete'] ?? null) ? $row['athlete'] : [];
                $row['athlete_name'] ??= $athlete['name'] ?? '';
                $row['athlete_uid'] ??= $athlete['uid'] ?? $athlete['@id'] ?? '';
                $row['athlete_source_id'] ??= $athlete['source_id'] ?? '';
            }
            $raw = wp_json_encode($row);
            if (!is_array($row) || $raw === false || strlen($raw) > 65535 || !ResultFields::valid_result($row)) {
                return new \WP_Error('invalid_result', sprintf(
                    /* translators: %d is the one-based result row number. */
                    __('Check the name and result fields in row %d.', 'pausatf-results'), $index + 1
                ));
            }

            // Identical printed names and times alone cannot distinguish two finishers.
            // Include extra fields such as heat or leg when checking an identified row.
            $results[$index] = $row;
            if (trim($row['athlete_uid']) === '' && trim($row['athlete_source_id']) === '' && trim($row['bib'] ?? '') === '') {
                continue;
            }
            $key = hash('sha256', serialize(ResultFields::ordered_fields($row)));
            if (isset($seen[$key])) {
                return new \WP_Error('duplicate_result', sprintf(
                    /* translators: 1: repeated row number, 2: original row number. */
                    __('Result row %1$d repeats row %2$d. Check the source before importing.', 'pausatf-results'),
                    $index + 1, $seen[$key]
                ));
            }
            $seen[$key] = $index + 1;
        }
        return $results;
    }
}
