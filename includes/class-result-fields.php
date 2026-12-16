<?php
/** Field and storage limits common to canonical and delimited results. */
declare(strict_types=1);

namespace PAUSATF\Results;

if (!defined('ABSPATH')) {
    exit;
}

final class ResultFields {
    /**
     * @param array<array-key, mixed> $fields
     * @return array<array-key, mixed>
     */
    public static function ordered_fields(array $fields): array {
        if (!array_is_list($fields)) {
            ksort($fields);
        }
        foreach ($fields as $key => $value) {
            if (is_array($value)) {
                $fields[$key] = self::ordered_fields($value);
            }
        }
        return $fields;
    }

    /**
     * Match older CSV results, whose raw JSON contains the parsed fields only.
     * JSON also makes integer points and their equivalent float compare equally.
     *
     * @param array<string,mixed> $result
     * @param array<array-key,mixed> $extra
     */
    public static function csv_fingerprint(array $result, array $extra = []): string {
        return hash('sha256', json_encode(self::ordered_fields([$result, $extra]), JSON_THROW_ON_ERROR));
    }

    /**
     * Older PRE imports could put an end-of-line finish in pace. Compare
     * the printed mark rather than derived seconds, location or padding.
     * @param array<string,mixed> $row
     */
    public static function pre_identity(array $row, bool $missing_mark = false): string {
        $mark = $row['time_display'] ?? $row['pace'] ?? null;
        $id = [(string) $row['bib'], (int) $row['place']];
        if ($missing_mark || $mark === null || $mark === '') {
            // Earlier parsers lost an H:MM:SS mark at the line end entirely.
            $name = $row['athlete_name'] ?? null;
            // The legacy reader stripped a trailing city or given name after
            // a comma. Apply its alias only when comparing a missing mark.
            if (is_string($name)) {
                $name = preg_replace('/,\s*(?:[A-Z]{2}|[A-Z][a-z]+)$/D', '', rtrim($name, '., '));
            }
            return 'pre-name:' . serialize([$id, $name]);
        }
        return 'pre-time:' . serialize([$id, $mark]);
    }

    /** Re-ranked summaries may change overall place. Keep town, sex and the printed mark. */
    public static function printout_key(string $line, string $sex): string {
        $normalized = trim((string) preg_replace('/\h+/u', ' ', $line));
        $identity = preg_replace('/^\d+ /', '', $normalized);
        return 'printout:' . hash('sha256', mb_strtolower($sex . "\n" . $identity, 'UTF-8'));
    }

    /** @param list<string> $keys */
    public static function batch_digest(array $keys): string {
        // Preserve multiplicity but ignore reordering.
        sort($keys, SORT_STRING);
        $hash = hash_init('sha256');
        foreach ($keys as $key) {
            hash_update($hash, $key);
        }
        return hash_final($hash);
    }

    /** @param array<string, mixed> $row */
    public static function valid_result(array $row): bool {
        if (!is_string($row['athlete_name'] ?? null) || sanitize_text_field($row['athlete_name']) === '') {
            return false;
        }
        foreach (['athlete_uid', 'athlete_source_id'] as $field) {
            if (isset($row[$field]) && !is_string($row[$field]) && !is_int($row[$field])) {
                return false;
            }
        }
        foreach (['athlete_name' => 255, 'division' => 50, 'time_display' => 20, 'club' => 100,
            'bib' => 20, 'pace' => 20, 'sex' => ListedSex::MAX_LENGTH] as $field => $length) {
            if (isset($row[$field]) && (!is_string($row[$field]) || mb_strlen($row[$field]) > $length)) {
                return false;
            }
        }
        foreach (['athlete_age' => 120, 'place' => 65535, 'division_place' => 65535, 'time_seconds' => 4294967295] as $field => $max) {
            if (isset($row[$field]) && (!is_int($row[$field]) || $row[$field] < 0 || $row[$field] > $max)) {
                return false;
            }
        }
        foreach (['points', 'payout'] as $field) {
            $value = $row[$field] ?? 0;
            if ((!is_int($value) && !is_float($value)) || !is_finite($value) || $value < 0 || round($value, 2) > 99999999.99) {
                return false;
            }
        }
        return true;
    }
}
