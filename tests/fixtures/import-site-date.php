<?php
/** PAUSATF Site's local event-date contract for one process-isolated import. */
define('PAUSATF_EVENT_START_META', '_pausatf_event_start');
define('PAUSATF_EVENT_END_META', '_pausatf_event_end');
define('PAUSATF_EVENT_ALL_DAY_META', '_pausatf_event_all_day');
define('PAUSATF_EVENT_TIMEZONE_META', '_pausatf_event_timezone');
define('PAUSATF_EVENT_STATE_META', '_pausatf_event_state');

function pausatf_events_site_timezone(): string {
    return 'America/Los_Angeles';
}

function pausatf_events_sanitize_state(string $state): string {
    return $state;
}
