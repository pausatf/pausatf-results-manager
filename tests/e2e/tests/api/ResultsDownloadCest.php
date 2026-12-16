<?php

declare(strict_types=1);

namespace Tests\Api;

use ApiTester;

class ResultsDownloadCest
{
    public function shortcodeLinksDownloadOnlyThePublishedEvent(ApiTester $I): void
    {
        $slug = 'exports-' . bin2hex(random_bytes(6));
        $date = gmdate('Y-m-d H:i:s', time() - 60);
        $post = [
            'post_title' => 'Download fixture',
            'post_date' => $date,
            'post_date_gmt' => $date,
            'post_modified' => $date,
            'post_modified_gmt' => $date,
            'post_excerpt' => '',
            'post_content_filtered' => '',
            'to_ping' => '',
            'pinged' => '',
        ];
        $events = [];
        foreach (['publish', 'draft'] as $status) {
            $events[$status] = $I->haveInDatabase('wp_posts', $post + [
                'post_type' => 'pausatf_event',
                'post_name' => $slug . '-' . $status,
                'post_status' => $status,
                'post_content' => '',
            ]);
            $I->haveInDatabase('wp_pausatf_results', [
                'event_id' => $events[$status],
                'athlete_name' => 'Runner-' . $status,
                'place' => 1,
            ]);
        }
        foreach (['1998-09-12 08:30:00', '1998-09-13 08:30:00'] as $start) {
            $I->haveInDatabase('wp_postmeta', [
                'post_id' => $events['publish'],
                'meta_key' => '_pausatf_event_start',
                'meta_value' => $start,
            ]);
        }
        $page = $I->haveInDatabase('wp_posts', $post + [
            'post_type' => 'page',
            'post_name' => $slug,
            'post_status' => 'publish',
            'post_content' => '[pausatf_results_table event_id="' . $events['publish'] . '"]',
        ]);
        $I->sendGet('/', ['page_id' => $page]);
        $I->seeResponseCodeIs(200);
        $html = new \DOMDocument();
        $html->loadHTML($I->grabResponse(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $links = (new \DOMXPath($html))->query('//a[contains(@href, "pausatf_export=")]');
        $I->assertSame(2, $links->length);
        $formats = [];
        foreach ($links as $link) {
            parse_str((string) parse_url($link->getAttribute('href'), PHP_URL_QUERY), $params);
            $formats[] = $params['pausatf_export'];
            $I->assertSame($events['publish'], (int) $params['event_id']);
            $I->sendGet('/', $params);
            $I->seeResponseCodeIs(200);
            $I->assertSame(1, substr_count($I->grabResponse(), 'Runner-publish'));
            if ($params['pausatf_export'] === 'csv') {
                $I->seeResponseContains('1998-09-12');
            }
            $I->dontSeeResponseContains('Runner-draft');
            $type = $params['pausatf_export'] === 'csv' ? 'text/csv' : 'text/html';
            $I->assertStringStartsWith($type, $I->grabHttpHeader('Content-Type'));
            $I->sendGet('/', array_replace($params, ['event_id' => $events['draft']]));
            $I->seeResponseCodeIs(404);
            $I->dontSeeResponseContains('Runner-draft');
            unset($params['_wpnonce']);
            $I->sendGet('/', $params);
            $I->seeResponseCodeIs(403);
        }
        sort($formats);
        $I->assertSame(['csv', 'pdf'], $formats);
    }
}
