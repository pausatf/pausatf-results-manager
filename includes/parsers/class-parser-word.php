<?php
/**
 * Microsoft Word HTML Parser - Cleans Word-generated HTML before parsing
 *
 * @package PAUSATF\Results\Parsers
 */

namespace PAUSATF\Results\Parsers;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Parser for Microsoft Word generated HTML
 */
class ParserWord implements ParserInterface {
    private const PRIORITY = 10;
    private const ID = 'word';

    private ParserTable $table_parser;

    public function __construct() {
        $this->table_parser = new ParserTable();
    }

    public function get_priority(): int {
        return self::PRIORITY;
    }

    public function get_id(): string {
        return self::ID;
    }

    public function can_parse(string $html): bool {
        $word_indicators = [
            'urn:schemas-microsoft-com:office',
            'xmlns:w=',
            'xmlns:o=',
            'ProgId content=Word',
        ];

        foreach ($word_indicators as $indicator) {
            if (stripos($html, $indicator) !== false) {
                return true;
            }
        }
        return false;
    }

    public function parse(string $html, array $context = []): ParsedResults {
        // Clean Word HTML first
        $cleaned_html = $this->clean_word_html($html);
        if ($cleaned_html === null) {
            $results = new ParsedResults();
            $results->add_error(__('Could not read the Word markup. Export one event as plain HTML and try again.', 'pausatf-results'));
            return $results;
        }

        if ($this->table_parser->can_parse($cleaned_html)) {
            $parsed = $this->table_parser->parse($cleaned_html, $context);
        } else {
            $pre_parser = new ParserPre();
            if (!$pre_parser->can_parse($cleaned_html)) {
                $results = new ParsedResults();
                $results->add_error(__('No supported results table or fixed-width report was found in the Word export.', 'pausatf-results'));
                return $results;
            }
            $parsed = $pre_parser->parse($cleaned_html, $context);
        }
        if (preg_match('~<(?:st1:|o:p\b)~i', $html)) {
            $parsed->metadata['word_tags'] = true;
        }
        return $parsed;
    }

    /** Preserve printed text and column spacing for the delegated parser. */
    private function clean_word_html(string $html): ?string {
        $clean = preg_replace([
            '~<\?xml[^>]*\?>~i',
            '~\sxmlns:[a-z]+="[^"]*"~i',
            '~<!--\[if[^\]]*\]>.*?<!\[endif\]-->~is',
            '~<!--\[if[^\]]*\]>|<!\[endif\]-->~i',

            // A self-closing SmartTagType or o:p must never consume the next paired element.
            '~<(?:o|w|v|st1):[^>]*/>~i',
            // Word wraps visible names, cities and dates in smart tags.
            '~</?st1:[^>]+>~i',
            '~<(?!o:p\b)((?:o|w|v):[\w.-]+)\b[^>]*>.*?</\1\s*>~is',
        ], '', $html);
        if ($clean === null) {
            return null;
        }
        // Placeholder paragraphs after a time may contain spans, literal spaces or entities.
        $clean = preg_replace_callback('~<o:p\b[^>]*>(.*?)</o:p>~is', static function (array $match): string {
            $text = html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return preg_match('/^\s*$/uD', $text) ? '' : $match[1];
        }, $clean);
        return $clean === null ? null : preg_replace('~<p\b[^>]*>(?:&nbsp;|\s)*+</p>~i', '<br>', $clean);
    }
}
