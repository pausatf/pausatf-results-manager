<?php
/**
 * Global menu_page_url() stub for isolated JetpackShell tests.
 *
 * @package PAUSATF\Results\Tests
 */

declare(strict_types=1);

if (!function_exists('menu_page_url')) {
    function menu_page_url(string $slug, bool $display = true): string
    {
        $url = 'https://example.test/wp-admin/admin.php?page=' . $slug;
        if ($display) {
            echo $url; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test double matching WordPress menu_page_url signature.
        }

        return $url;
    }
}
