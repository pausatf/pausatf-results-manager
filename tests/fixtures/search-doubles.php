<?php
/** WordPress rendering helpers used only by the isolated search shortcode tests. */
namespace PAUSATF\Results;

function wp_unique_id($prefix): string {
    static $id = 0;
    return $prefix . ++$id;
}

function wp_enqueue_style(...$args): void {}
function wp_enqueue_script(...$args): void {}

function wp_unslash($value): string {
    return stripslashes($value);
}

function _n($single, $plural, $count, $domain): string {
    return $count === 1 ? $single : $plural;
}

function number_format_i18n($number): string {
    return number_format($number);
}
