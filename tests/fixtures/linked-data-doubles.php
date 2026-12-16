<?php
/** WordPress boundary for isolated linked data tests. */
namespace {
    class WP_Post {
        public string $post_name = 'event-slug';
        public string $post_content = '';
        public string $post_date = '1998-09-12 10:00:00';
        public string $post_modified = '1998-09-12 10:00:00';

        public function __construct(
            public int $ID,
            public string $post_type,
            public string $post_status,
            public string $post_password,
            public string $post_title
        ) {}
    }
}

namespace PAUSATF\Results {
    function is_singular($type): bool {
        return $type === 'pausatf_event';
    }

    function get_queried_object_id(): int {
        return $GLOBALS['linked_event_id'];
    }

    function get_the_title($id): string {
        return get_post($id)->post_title;
    }

    function esc_url_raw($url, $protocols): string {
        return $url;
    }

    function wp_json_encode($value, $flags = 0): string {
        return json_encode($value, $flags | JSON_THROW_ON_ERROR);
    }

    function did_action($name): int {
        return 0;
    }

    function add_filter(...$args): void {}

    function home_url($path = ''): string {
        return 'https://example.test' . $path;
    }

    function trailingslashit($value): string {
        return rtrim($value, '/') . '/';
    }

    function get_permalink($id): string {
        return home_url('/?p=' . $id);
    }

    function wp_strip_all_tags($text): string {
        return strip_tags($text);
    }

    function shortcode_atts($defaults, $atts): array {
        return array_replace($defaults, $atts);
    }

    function number_format_i18n($number): string {
        return number_format($number);
    }

    function esc_url($url): string {
        return esc_attr($url);
    }

    function get_post_type_archive_link($type): string {
        return home_url('/events/');
    }

    function get_the_terms($post, $taxonomy): array|false|\WP_Error {
        return $GLOBALS['event_terms'][$taxonomy] ?? false;
    }

    function wp_get_post_terms($id, $taxonomy): array {
        return [];
    }

    function get_post_meta($id, $key, $single = false): string {
        return $GLOBALS['linked_meta'][$id][$key] ?? '';
    }

    function get_posts(array $args): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM wp_posts WHERE post_type = %s AND post_status = %s'
            . (($args['has_password'] ?? null) === false ? " AND post_password = ''" : ''),
            $args['post_type'], $args['post_status']
        ), ARRAY_A);
        return array_map(static fn($row) => new \WP_Post(...$row), $rows);
    }

    function get_post($id): ?\WP_Post {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM wp_posts WHERE ID = %d', $id), ARRAY_A);
        return $row ? new \WP_Post(...$row) : null;
    }

    function sanitize_title(string $title): string {
        return strtolower(str_replace(' ', '-', $title));
    }

    function wp_count_posts($type): object {
        return (object) ['publish' => count(get_posts(['post_type' => $type, 'post_status' => 'publish']))];
    }
}
