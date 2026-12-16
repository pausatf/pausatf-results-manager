<?php
/** Loaded only in isolated PHPUnit processes. */
namespace PAUSATF\Results {
    function get_post($id): ?object {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM wp_posts WHERE ID = %d", $id), ARRAY_A);
        return $row ? (object) $row : null;
    }

    function get_the_title(int $id): string {
        return get_post($id)->post_title;
    }

    function shortcode_atts(array $defaults, array $atts): array {
        return array_replace($defaults, $atts);
    }

    function esc_html__($text, $domain): string {
        return esc_html($text);
    }

    function esc_html_e($text, $domain): void {
        echo esc_html($text);
    }

    function number_format_i18n($number, $decimals = 0): string {
        return number_format($number, $decimals);
    }

    function selected($selected, $current): void {
        if ((string) $selected === (string) $current) {
            echo 'selected="selected"';
        }
    }

    function get_post_meta($id, $key, $single = false): string|array {
        $values = (array) ($GLOBALS['results_test_meta'][$id][$key] ?? []);
        return $single ? (string) ($values[0] ?? '') : array_map('strval', $values);
    }
}

namespace {
    if (!class_exists('WP_REST_Request')) {
        class WP_REST_Request {
            private array $params = [];
            public function __construct(string $method) {}
            public function set_query_params(array $params): void {
                $this->params = $params;
            }
            public function get_param(string $key): mixed {
                return $this->params[$key] ?? null;
            }
        }
        class WP_REST_Response {
            public function __construct(private array $data, private int $status = 200) {}
            public function get_data(): array {
                return $this->data;
            }
            private array $headers = [];
            public function header($name, $value): void {
                $this->headers[$name] = $value;
            }
            public function get_headers(): array {
                return $this->headers;
            }
            public function get_status(): int {
                return $this->status;
            }
        }
    }
}
