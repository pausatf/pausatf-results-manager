<?php
/** Isolated shortcode registry. */
namespace PAUSATF\Results;

defined('ABSPATH') || define('ABSPATH', '/wordpress/');

function add_shortcode(string $tag, mixed $callback): void { $GLOBALS['shortcodes'][$tag] = $callback; }
function shortcode_exists(string $tag): bool { return isset($GLOBALS['shortcodes'][$tag]); }
