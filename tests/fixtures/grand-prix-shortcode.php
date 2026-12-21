<?php
/** WordPress shortcode and translation functions for Grand Prix rendering tests. */
namespace PAUSATF\Results;

function shortcode_atts(array $pairs, array $atts, string $shortcode = ''): array {
    return array_replace($pairs, $atts);
}

function __(string $text, string $domain = 'default'): string {
    if ($domain === 'pausatf-results') {
        return $GLOBALS['pausatf_test_translations'][$text] ?? $text;
    }
    return \__($text, $domain);
}

function get_post_type(int $post_id): string|false {
    if (isset($GLOBALS['pausatf_test_post_types'])) {
        return $GLOBALS['pausatf_test_post_types'][$post_id] ?? false;
    }
    return 'pausatf_event';
}
