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
        $confidence = $record['import_confidence'] ?? 1;
        if (!is_numeric($confidence) || !is_finite((float) $confidence) || $confidence < 0 || $confidence > 1) {
            return new \WP_Error('invalid_confidence', __('Import confidence must be a number from 0 to 1.', 'pausatf-results'));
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
        if ($new_event) {
            $meta += [
                '_pausatf_event_status' => 'scheduled',
                '_pausatf_attendance_mode' => 'offline',
                '_pausatf_country' => 'US',
                '_pausatf_import_confidence' => '1',
            ];
        } else {
            $meta = $this->update_meta($event_id, $meta);
            if (is_wp_error($meta)) {
                return $meta;
            }
        }
        // A newly projected Site calendar entry needs a state, even for a legacy event.
        if (isset($meta[EventDate::START_META]) && defined('PAUSATF_EVENT_STATE_META')
            && function_exists('pausatf_events_sanitize_state') && !isset($meta[PAUSATF_EVENT_STATE_META])
            && (!$event_id || get_post_meta($event_id, PAUSATF_EVENT_STATE_META, true) === '')) {
            $status = $event_id ? get_post_meta($event_id, '_pausatf_event_status', true) : '';
            $meta[PAUSATF_EVENT_STATE_META] = pausatf_events_sanitize_state(self::event_state($status ?: 'scheduled'));
        }
        $meta = $this->with_finish((int) $event_id, $meta);
        if (is_wp_error($meta)) {
            return $meta;
        }
        $post = [
            'post_type' => 'pausatf_event',
            'post_title' => $name,
            'post_status' => $publish ? 'publish' : 'draft',
            'meta_input' => $meta,
        ];

        if (isset($record['description']) && is_string($record['description'])) {
            $post['post_content'] = wp_kses_post($record['description']);
        }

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
     * @param array<string, string> $meta
     * @return array<string, string>|\WP_Error
     */
    private function update_meta(int $event_id, array $meta): array|\WP_Error {
        if ($this->link_conflicts($event_id, $meta, 'organizer_url', ['organizer_name'])) {
            return new \WP_Error('organizer_conflict', __(
                'The organizer changed. Supply the new organizer URL or review the saved link before importing.',
                'pausatf-results'
            ));
        }

        $venue = ['venue_name', 'event_location', 'address_locality', 'address_region', 'postal_code', 'country'];
        if ($this->link_conflicts($event_id, $meta, 'map_url', $venue)) {
            return new \WP_Error('map_conflict', __(
                'The venue changed. Supply the new map URL or review the saved map before importing.',
                'pausatf-results'
            ));
        }

        $start = $meta['_pausatf_start_datetime'] ?? '';
        $day = $meta[EventDate::LEGACY_META] ?? '';
        if ($day === '') {
            return $meta;
        }
        // A date-only repeat must use the competition day, even when the UTC date differs.
        $same = $start === '' ? $day === EventDate::get($event_id)
            : $this->same_start($event_id, $start, $meta[EventDate::TIMEZONE_META] ?? 'UTC');
        if (!$same) {
            // A new start replaces the schedule. Drop stale times from the old one.
            return $meta + ['_pausatf_start_datetime' => '', '_pausatf_end_datetime' => ''];
        }
        if (defined('PAUSATF_EVENT_ALL_DAY_META') && defined('PAUSATF_EVENT_END_META')
            && get_post_meta($event_id, EventDate::START_META, true) !== '') {
            // The stored event may use a different timezone from the current site.
            // Preserve both endpoints unless a finish was explicitly supplied.
            unset($meta[EventDate::LEGACY_META], $meta['_pausatf_start_datetime'], $meta[EventDate::START_META],
                $meta[PAUSATF_EVENT_ALL_DAY_META], $meta[EventDate::TIMEZONE_META], $meta[PAUSATF_EVENT_END_META]);
        } elseif ($start === '' && !isset($meta[EventDate::START_META])) {
            unset($meta[EventDate::LEGACY_META]);
        }
        return $meta;
    }

    private function same_start(int $event_id, string $start, string $timezone): bool {
        $saved = (string) get_post_meta($event_id, '_pausatf_start_datetime', true);
        if ($saved === '') {
            return false;
        }
        try {
            $previous_zone = get_post_meta($event_id, EventDate::TIMEZONE_META, true) ?: $timezone;
            return new \DateTimeImmutable($saved, new \DateTimeZone($previous_zone))
                == new \DateTimeImmutable($start, new \DateTimeZone($timezone));
        } catch (\Exception) {
            return $saved === $start;
        }
    }

    /**
     * Validate the finish against the effective start. For an end-only edit,
     * use the event's saved timezone, which may differ from the current site.
     *
     * @param array<string, string> $meta
     * @return array<string, string>|\WP_Error
     */
    private function with_finish(int $event_id, array $meta): array|\WP_Error {
        $end = $meta['_pausatf_end_datetime'] ?? '';
        if ($end === '') {
            return $meta;
        }
        // Prefer offset-bearing times. A local clock repeats an hour when daylight saving ends.
        $start = $meta['_pausatf_start_datetime'] ?? $meta[EventDate::START_META] ?? '';
        $timezone = $meta[EventDate::TIMEZONE_META] ?? '';
        $local = isset($meta[EventDate::START_META]);
        if ($start === '' && !isset($meta[EventDate::LEGACY_META]) && $event_id) {
            $site_start = (string) get_post_meta($event_id, EventDate::START_META, true);
            $local = $site_start !== '';
            $timezone = (string) get_post_meta($event_id, EventDate::TIMEZONE_META, true);
            $start = (string) (get_post_meta($event_id, '_pausatf_start_datetime', true)
                ?: $site_start ?: get_post_meta($event_id, EventDate::LEGACY_META, true));
        }
        $start = $start !== '' ? $start : ($meta[EventDate::LEGACY_META] ?? '');
        try {
            $zone = new \DateTimeZone($timezone ?: 'UTC');
            $finish = new \DateTimeImmutable($end, $zone);
            if ($start === '' || $finish >= new \DateTimeImmutable($start, $zone)) {
                if ($local && defined('PAUSATF_EVENT_END_META')) {
                    $meta[PAUSATF_EVENT_END_META] = $finish->setTimezone($zone)->format('Y-m-d H:i:s');
                }
                return $meta;
            }
        } catch (\Exception) {
            // Invalid saved dates and timezones require an explicit schedule.
        }
        return new \WP_Error('invalid_date', __('Check the event dates before importing.', 'pausatf-results'));
    }

    /**
     * @param array<string, string> $meta
     * @param list<string> $fields
     */
    private function link_conflicts(int $event_id, array $meta, string $link, array $fields): bool {
        $link = '_pausatf_' . $link;
        if (isset($meta[$link]) || get_post_meta($event_id, $link, true) === '') {
            return false;
        }
        foreach ($fields as $field) {
            $key = '_pausatf_' . $field;
            if (isset($meta[$key])) {
                $previous = get_post_meta($event_id, $key, true);
                if ($previous !== '' && $previous !== $meta[$key]) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Calendar cells can contain labels. WordPress would prefix those with http://. */
    public static function public_link(mixed $value, bool $allow_relative = true): string {
        if (!is_string($value)) {
            return '';
        }
        $value = trim($value);
        if (!preg_match('~^https?://~i', $value) && !($allow_relative && str_starts_with($value, '/'))) {
            return '';
        }
        $url = esc_url_raw($value, ['http', 'https']);
        if ($allow_relative && str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return $url;
        }
        $parts = parse_url($url);
        if (empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || preg_match('/[\s%\\\\]/', $parts['host'])) {
            return '';
        }
        return $url;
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
            '_pausatf_event_status' => $record['eventStatus'] ?? $record['event_status'] ?? '',
            '_pausatf_attendance_mode' => $record['eventAttendanceMode'] ?? $record['attendance_mode'] ?? '',
            '_pausatf_venue_name' => $location['name'] ?? $record['venue_name'] ?? '',
            '_pausatf_event_location' => $location['name'] ?? $record['location_text'] ?? '',
            '_pausatf_address_locality' => $address['addressLocality'] ?? $address['locality'] ?? '',
            '_pausatf_address_region' => $address['addressRegion'] ?? $address['region'] ?? '',
            '_pausatf_postal_code' => $address['postalCode'] ?? $address['postal_code'] ?? '',
            '_pausatf_country' => $address['addressCountry'] ?? $address['country'] ?? '',
            '_pausatf_registration_status' => $record['registration_status'] ?? '',
            '_pausatf_organizer_name' => is_array($record['organizer'] ?? null) ? ($record['organizer']['name'] ?? '') : ($record['organizer'] ?? ''),
            '_pausatf_source_site' => $source['site'] ?? $record['source_site'] ?? '',
            '_pausatf_source_hash' => $record['source_hash'] ?? hash('sha256', $encoded),
            '_pausatf_import_confidence' => isset($record['import_confidence']) ? (float) $record['import_confidence'] : '',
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

        // Some calendar exports put the registration state in the link column.
        if ($fields['_pausatf_registration_status'] === '' && is_string($record['registration_url'] ?? null)) {
            $label = strtolower(trim($record['registration_url']));
            if (in_array($label, ['closed', 'sold out', 'sold-out', 'full', 'waitlist', 'unavailable'], true)) {
                $fields['_pausatf_registration_status'] = $label;
            }
        }

        // Keep URLs out of sanitize_text_field(), which removes encoded characters.
        $links = [
            '_pausatf_map_url' => $location['hasMap'] ?? $record['map_url'] ?? '',
            '_pausatf_registration_url' => $record['registration_url'] ?? '',
            '_pausatf_organizer_url' => is_array($record['organizer'] ?? null) ? ($record['organizer']['url'] ?? '') : '',
        ];
        foreach ($links as $key => $link) {
            $clean = self::public_link($link);
            if ($clean !== '') {
                $fields[$key] = $clean;
            }
        }

        $url = self::public_link($source['url'] ?? $record['source_url'] ?? null, false);
        if ($url !== '') {
            $fields['_pausatf_source_url'] = $url;
        }
        // A partial update must not replace saved details with insert defaults or blank calendar cells.
        $site = $this->site_event_meta($fields);
        $fields = array_filter($fields, static fn(string $value): bool => $value !== '');
        return $fields + $site;
    }

    /**
     * Date meta in PAUSATF Site's Events format, when that module is loaded.
     *
     * PAUSATF Site refuses to publish a pausatf_event without its own start
     * and timezone meta, and its calendar reads those keys. It stores local
     * times as 'Y-m-d H:i:s' with an IANA timezone name; a date-only record
     * becomes an all-day event. A status-only import can change the calendar
     * state without replacing the stored local times.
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
        $state = $fields['_pausatf_event_status'] === '' ? [] : [
            PAUSATF_EVENT_STATE_META => pausatf_events_sanitize_state(self::event_state($fields['_pausatf_event_status'])),
        ];
        $timezone = pausatf_events_site_timezone();
        $start_raw = $fields['_pausatf_start_datetime'] !== '' ? $fields['_pausatf_start_datetime'] : ($fields['_pausatf_event_date'] ?? '');
        if ($timezone === '' || $start_raw === '') {
            return $state;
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

        return [
            PAUSATF_EVENT_START_META => $start,
            PAUSATF_EVENT_END_META => '',
            PAUSATF_EVENT_ALL_DAY_META => $all_day ? '1' : '0',
            PAUSATF_EVENT_TIMEZONE_META => $timezone,
        ] + $state;
    }

    /** Accept a bare state, a schema.org name or a full schema.org URL. */
    public static function event_state(string $status): string {
        return (string) preg_replace('/^event/', '', strtolower(basename(rtrim(trim($status), '/'))));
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
