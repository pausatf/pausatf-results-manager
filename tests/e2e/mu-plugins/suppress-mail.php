<?php
/** Never deliver application mail from the disposable WordPress containers. */
if (defined('ABSPATH')) {
    add_filter('pre_wp_mail', static fn(): bool => true);
}
