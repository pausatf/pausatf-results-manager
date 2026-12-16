<?php
/** Serve the acceptance test's synthetic historical result locally. */
if (defined('ABSPATH')) {
    add_filter('pre_http_request', static function ($pre, $args, $url) {
        if ($url === 'https://www.pausatf.org/data/2001/e2e-review-unavailable.html') {
            return new WP_Error('fixture_unavailable');
        }
        if ($url !== 'https://www.pausatf.org/data/2001/e2e-review.html') {
            return $pre;
        }
        return [
            'response' => ['code' => 200],
            'body' => '<h1>Fixture</h1><table><tr><th>Place</th><th>Name</th><th>Time</th></tr>'
                . '<tr><td>1</td><td>First Runner</td><td>17:00</td></tr>'
                . '<tr><td>2</td><td>Second Runner</td><td>18:00</td></tr></table>',
        ];
    }, 10, 3);
}
