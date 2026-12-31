<?php
/** Event titles for distance matching. */
namespace PAUSATF\Results;

defined('ABSPATH') || define('ABSPATH', '/wordpress/');

function get_the_title($id): string { return $GLOBALS['record_title']; }
function get_post_meta($id, $key, $single = false): string { return ''; }
