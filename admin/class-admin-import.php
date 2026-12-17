<?php
/**
 * Admin Import Handler
 *
 * @package PAUSATF\Results
 */

namespace PAUSATF\Results\Admin;

use PAUSATF\Results\ResultsImporter;
use PAUSATF\Results\Storage\ResultsRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The Import screen's file upload. The URL, batch and analyze forms are handled in the view.
 */
class AdminImport {
    /** Largest accepted results page. Legacy pages, Word-generated ones included, are well under this. */
    public const MAX_UPLOAD_BYTES = ResultsImporter::MAX_HTML_BYTES;

    public const ALLOWED_EXTENSIONS = ['html', 'htm'];

    /** @param array<string,mixed> $result Successful HTML file or URL import. */
    public static function import_message(array $result): string {
        $message = sprintf(
            /* translators: 1: Result count. 2: Event title. */
            __('Successfully imported %1$d results from "%2$s".', 'pausatf-results'),
            $result['records_imported'],
            ($result['event_name'] ?? '') ?: __('Unknown Event', 'pausatf-results')
        );
        return self::with_warning($message, $result['warnings'] ?? []);
    }

    /** @param list<string> $warnings Keep the status notice short for large reports. */
    public static function with_warning(string $message, array $warnings): string {
        return $warnings ? $message . ' ' . $warnings[0] : $message;
    }

    /** @return array<string, string> */
    public static function review_filters(): array {
        return [
            'completed' => __('Completed', 'pausatf-results'),
            'failed' => __('Failed', 'pausatf-results'),
            'pending' => __('Pending', 'pausatf-results'),
        ];
    }

    /** History can include uploads and third-party URLs. Never request those automatically. */
    public static function review_path(string $url): ?string {
        if (!str_starts_with($url, PAUSATF_LEGACY_SOURCE_URL)) {
            return null;
        }
        $path = substr($url, strlen(PAUSATF_LEGACY_SOURCE_URL));
        $decoded = rawurldecode($path);
        if (!preg_match('~^[0-9]{4}/.+\.html?$~iD', $path)
            || preg_match('~(?:/\.\.?/|//|[:?#%\\\\\x00-\x1F\x7F])~', $decoded)) {
            return null;
        }
        return $path;
    }

    /**
     * Resolve the ID server-side for both the ordinary form and the page checker.
     * Never trust a URL or a previous count supplied by the browser.
     *
     * @return array{success:bool, message:string}
     */
    public static function check_source(mixed $id): array {
        if (!current_user_can('manage_options') || !is_string($id) || (string) (int) $id !== $id || (int) $id < 1) {
            return ['success' => false, 'message' => __('Select an import to review.', 'pausatf-results')];
        }

        $repository = new ResultsRepository();
        $entry = $repository->review_import((int) $id);
        if ($entry instanceof \WP_Error) {
            return ['success' => false, 'message' => $entry->get_error_message()];
        }
        if (!$entry || self::review_path($entry['source_url']) === null) {
            return ['success' => false, 'message' => __('This import has no eligible PAUSATF results page.', 'pausatf-results')];
        }
        $preview = (new ResultsImporter())->preview_from_url($entry['source_url'], self::MAX_UPLOAD_BYTES);
        if (!$preview['success']) {
            return ['success' => false, 'message' => $preview['error']];
        }
        $parsed = $preview['parsed'];
        $comparison = $repository->compare_source($entry['source_url'], $parsed);
        if ($comparison instanceof \WP_Error) {
            return ['success' => false, 'message' => $comparison->get_error_message()];
        }
        /* translators: 1: Parsed result count. 2: Parser warning count. */
        $message = sprintf(__('Source rows: %1$d. Warnings: %2$d.', 'pausatf-results'), count($parsed->results), count($parsed->warnings));
        if ($comparison === null) {
            $message .= ' ' . __('No unique public event for comparison.', 'pausatf-results');
        } else {
            /* translators: 1: Source performances absent from live results. 2: Live performances absent from source. */
            $message .= ' ' . sprintf(__('Source only: %1$d. Live only: %2$d.', 'pausatf-results'),
                $comparison['source_only'], $comparison['live_only']);
        }
        return ['success' => true, 'message' => self::with_warning($message, $parsed->warnings)];
    }

    /**
     * Import one uploaded HTML results page through the same parsers as a URL import.
     *
     * The caller checks the nonce, the capability and is_uploaded_file(). The page is parsed
     * from PHP's temporary file and never stored in uploads, so it is not web-reachable.
     *
     * @param array{name?: string, tmp_name?: string, size?: int, error?: int} $file One $_FILES entry.
     * @return array<string, mixed> ResultsImporter::import_from_html() result, or success false with an error.
     */
    public static function import_html_upload(array $file, ?ResultsImporter $importer = null): array {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return ['success' => false, 'error' => __('The file is larger than the server accepts.', 'pausatf-results')];
        }
        if ($error !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
            return ['success' => false, 'error' => __('No file was uploaded.', 'pausatf-results')];
        }

        // The extension, not the client-supplied type, decides what is accepted.
        $name = (string) ($file['name'] ?? '');
        if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::ALLOWED_EXTENSIONS, true)) {
            return ['success' => false, 'error' => __('Upload an .html or .htm results page.', 'pausatf-results')];
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > self::MAX_UPLOAD_BYTES) {
            return ['success' => false, 'error' => __('The file is empty or larger than 10 MB.', 'pausatf-results')];
        }

        $html = file_get_contents($file['tmp_name'], false, null, 0, self::MAX_UPLOAD_BYTES + 1);
        if ($html === false || $html === '') {
            return ['success' => false, 'error' => __('The uploaded file could not be read.', 'pausatf-results')];
        }
        if (strlen($html) > self::MAX_UPLOAD_BYTES) {
            return ['success' => false, 'error' => __('The file is empty or larger than 10 MB.', 'pausatf-results')];
        }
        if (strlen($html) !== $size) {
            return ['success' => false, 'error' => __('The uploaded file could not be read.', 'pausatf-results')];
        }

        return ($importer ?? new ResultsImporter())->import_from_html($html, [
            'source_file' => sanitize_file_name($name),
        ]);
    }
}
