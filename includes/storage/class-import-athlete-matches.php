<?php
/** Match a single canonical or HTML batch to existing Results Manager profiles. */
declare(strict_types=1);

namespace PAUSATF\Results\Storage;

use PAUSATF\Results\AthleteIdentity;

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__) . '/class-athlete-identity.php';

final class AthleteDirectoryChanged extends \RuntimeException {}

final class ImportAthleteMatches {
    private const SOURCE_KEYS = [
        'athlete_uid' => '_pausatf_athlete_uid',
        'athlete_source_id' => '_pausatf_source_athlete_id',
    ];
    private const NORMALIZED = '_pausatf_name_normalized';
    private const PAGE = 512;

    /** @var array<string,int> Zero reserves a conflicting or unavailable key. */
    private array $owners = [];
    /** @var array<int,array<string,string>> */
    private array $profiles = [];
    /** @var array<int,string> */
    private array $titles = [];
    /** @var array<int,true> */
    private array $selected = [];
    /** @var array<string,true> */
    private array $unsafe_names = [];
    /** @var array<int,array{id:int,key:string,sources:array<string,string>}> */
    private array $proposals = [];
    /** @var array<string,int|false> */
    private array $event_owners = [];
    /** @var array<string,int> */
    private array $source_owners = [];
    /** @var array<string,string|false> Source IDs paired by the event, including unassigned rows. */
    private array $pairs = [];
    /** @var array<int,array<string,string|false>> */
    private array $evidence = [];
    private readonly string $locale;
    private string $snapshot;
    private string $scope = '';
    /** @var list<string> */
    private array $params = [];

    /** @param array<int,mixed> $results */
    public function __construct(array $results, bool $canonical) {
        global $wpdb;

        // Capture the locale before locking. Normalizing existing names on
        // append must not run WordPress locale filters inside the transaction.
        $this->locale = function_exists('get_locale') ? (get_locale() ?: 'en_US') : 'en_US';

        // A custom matcher may nominate a profile outside the printed names.
        // Limit small imports to relevant profiles unless that hook is in use.
        $narrow = count($results) <= 256 && (!$canonical || !has_filter('pausatf_find_athlete'));
        $titles = $values = $bibs = [];
        foreach ($results as $result) {
            if (!is_array($result) || !is_string($result['athlete_name'] ?? null)) {
                continue;
            }
            $name = $result['athlete_name'];
            $key = $this->name_key($name);
            $sources = self::sources($result);
            $this->remember_pair($sources ?? []);
            // Database LOWER and PHP can disagree on Unicode case folding.
            // Never let the SQL prefilter hide a matching or competing title.
            if ($narrow && preg_match('/[^\x00-\x7F]/', $name)) {
                $narrow = false;
            }
            if ($narrow) {
                $titles[] = self::fold($name);
                $values[] = AthleteIdentity::normalize($name, $this->locale);
                array_push($values, ...array_values($sources ?? []));
            }
            $bib = is_scalar($result['bib'] ?? null) ? trim((string) $result['bib']) : '';
            // One printed name can represent two finishers. Do not attach
            // weaker rows to a profile selected for an identified runner.
            if ($sources !== [] || ($bib !== '' && isset($bibs[$key]) && $bibs[$key] !== $bib)) {
                $this->unsafe_names[$key] = true;
            }
            if ($bib !== '') {
                $bibs[$key] = $bib;
            }
        }

        if ($narrow && $titles && array_sum(array_map('strlen', $values)) < 262144) {
            $title_marks = implode(',', array_fill(0, count($titles), '?'));
            $value_marks = implode(',', array_fill(0, count($values), '?'));
            // SQL TRIM removes only spaces. Keep legacy metadata with control
            // characters through CR (0D) at either edge for PHP to check.
            $this->scope = " AND (LOWER(post_title) IN ({$title_marks}) OR ID IN
                (SELECT post_id FROM `{$wpdb->postmeta}` WHERE meta_key IN (?, ?, ?)
                 AND (TRIM(meta_value) IN ({$value_marks})
                      OR HEX(SUBSTR(TRIM(meta_value), 1, 1)) <= '0D'
                      OR HEX(SUBSTR(TRIM(meta_value), -1)) <= '0D')))";
            $this->params = [...$titles, self::NORMALIZED, ...array_values(self::SOURCE_KEYS), ...$values];
        }

        /** @var \mysqli $db */
        $db = $wpdb->dbh;
        $this->snapshot = $this->read_directory($db, true);
    }

    private static function fold(string $name): string {
        return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    }

    private function name_key(string $name): string {
        $normalized = AthleteIdentity::normalize($name, $this->locale);
        return $normalized === '' ? 'title:' . self::fold($name) : 'name:' . $normalized;
    }

    /**
     * Never turn a malformed source ID into permission to match by name.
     * @param array<string,mixed> $row
     * @return array<string,string>|null
     */
    private static function sources(array $row): ?array {
        $ids = [];
        foreach (self::SOURCE_KEYS as $field => $key) {
            $value = $row[$field] ?? '';
            if (!is_string($value) && !is_int($value)) {
                return null;
            }
            $value = trim((string) $value);
            if ($value !== '') {
                $ids[$key] = $value;
            }
        }
        return $ids;
    }

    private function reserve(string $key, int $owner): void {
        $this->owners[$key] ??= $owner;
        if ($this->owners[$key] !== $owner) {
            $this->owners[$key] = 0;
        }
    }

    /**
     * Include protected and unpublished profiles in ambiguity checks. The page
     * limit applies to posts so duplicate metadata cannot straddle two pages.
     *
     * @param \mysqli $db
     */
    private function read_directory(object $db, bool $index): string {
        global $wpdb;
        $cursor = 0;
        $hash = hash_init('sha256');
        do {
            $read = $db->execute_query(
                "SELECT p.ID, p.post_title, p.post_status, p.protected_profile, m.meta_key, m.meta_value
                 FROM (SELECT ID, post_title, post_status, CASE WHEN LENGTH(post_password) = 0 THEN 0 ELSE 1 END AS protected_profile
                       FROM `{$wpdb->posts}` WHERE post_type = ? AND ID > ?{$this->scope} ORDER BY ID LIMIT " . self::PAGE . ") p
                 LEFT JOIN `{$wpdb->postmeta}` m ON m.post_id = p.ID AND m.meta_key IN (?, ?, ?)
                 ORDER BY p.ID, m.meta_id",
                ['pausatf_athlete', $cursor, ...$this->params, self::NORMALIZED, ...array_values(self::SOURCE_KEYS)]
            );
            if (!is_object($read)) {
                throw new \RuntimeException();
            }
            $page = [];
            foreach ($read->fetch_all(MYSQLI_ASSOC) as $row) {
                hash_update($hash, serialize($row));
                $cursor = (int) $row['ID'];
                $page[$cursor][] = $row;
            }
            if ($index) {
                foreach ($page as $id => $rows) {
                    $this->index_profile($id, $rows);
                }
            }
        } while (count($page) === self::PAGE);
        return hash_final($hash);
    }

    /** @param non-empty-list<array<string,mixed>> $rows */
    private function index_profile(int $id, array $rows): void {
        $post = $rows[0];
        $valid = $post['post_status'] === 'publish' && !(int) $post['protected_profile'];
        $fields = [];
        foreach ($rows as $row) {
            if ($row['meta_key'] === null) {
                continue;
            }
            $key = (string) $row['meta_key'];
            if (isset($fields[$key])) {
                $valid = false;
            }
            $fields[$key] = trim((string) $row['meta_value']);
        }
        $title = (string) $post['post_title'];
        $this->reserve('title:' . self::fold($title), $valid ? $id : 0);
        foreach ($rows as $row) {
            $value = trim((string) $row['meta_value']);
            if ($value !== '') {
                $prefix = $row['meta_key'] === self::NORMALIZED ? 'name:' : $row['meta_key'] . ':';
                $this->reserve($prefix . $value, $valid ? $id : 0);
            }
        }
        if ($valid) {
            $this->profiles[$id] = $fields;
            $this->titles[$id] = $title;
        }
    }

    /** @param array<string,mixed> $result */
    public function match(int $index, array $result, bool $use_filter): ?int {
        $name = $result['athlete_name'];
        $sources = self::sources($result);
        if ($sources === null) {
            return null;
        }
        $id = null;
        if ($sources) {
            // UID and provider ID are separate namespaces. An unknown
            // secondary ID cannot override an unambiguous primary match.
            foreach ($sources as $field => $value) {
                $owner = $this->owners[$field . ':' . $value] ?? null;
                if ($owner === null) {
                    continue;
                }
                if ($owner === 0 || ($id !== null && $id !== $owner)) {
                    return null;
                }
                $id = $owner;
            }
        } else {
            $key = $this->name_key($name);
            $title = $this->owners['title:' . self::fold($name)] ?? null;
            $normalized = $this->owners[$key] ?? null;
            if ($title === 0 || $normalized === 0 || isset($this->unsafe_names[$key])
                || ($title && $normalized && $title !== $normalized)) {
                return null;
            }
            $id = $normalized ?? $title;
        }

        if ($id === null && $use_filter) {
            /** Filter an unmatched canonical result before database locks are acquired. */
            $candidate = apply_filters('pausatf_find_athlete', null, $result);
            if (is_int($candidate) || (is_string($candidate) && preg_match('/^[1-9][0-9]*$/D', $candidate))) {
                $id = (int) $candidate;
            }
        }
        if (!$id || !isset($this->profiles[$id])) {
            return null;
        }
        foreach ($sources as $key => $value) {
            $stored = $this->profiles[$id][$key] ?? '';
            if ($stored !== '' && $stored !== $value) {
                return null;
            }
        }
        if (!$sources) {
            $printed = AthleteIdentity::resolve($name);
            $profile = AthleteIdentity::resolve($this->titles[$id]);
            if ($printed['ambiguous'] || $profile['ambiguous']
                || ($printed['verified'] && $profile['verified'] && $printed['key'] !== $profile['key'])) {
                return null;
            }
        }
        $this->proposals[$index] = ['id' => $id, 'key' => $this->name_key($name), 'sources' => $sources];
        $this->remember($id, $sources, trim((string) ($result['bib'] ?? '')));
        $this->selected[$id] = true;
        return $id;
    }

    /** @param array<string,string> $sources */
    private function remember_pair(array $sources): void {
        if (count($sources) !== 2) {
            return;
        }
        foreach ($sources as $field => $value) {
            $key = $field . ':' . $value;
            $other = $field === self::SOURCE_KEYS['athlete_uid']
                ? $sources[self::SOURCE_KEYS['athlete_source_id']] : $sources[self::SOURCE_KEYS['athlete_uid']];
            $this->pairs[$key] ??= $other;
            if ($this->pairs[$key] !== $other) {
                $this->pairs[$key] = false;
            }
        }
    }

    /**
     * Two aliases may select the same profile. Reconcile evidence for the
     * entire event before assigning either link, regardless of input order.
     * @param array<string,string> $sources
     */
    private function remember(int $id, array $sources, string $bib): void {
        foreach ($sources as $field => $value) {
            $key = $field . ':' . $value;
            $this->source_owners[$key] ??= $id;
            if ($this->source_owners[$key] !== $id) {
                $this->source_owners[$key] = 0;
            }
        }
        // A missing bib on just one row cannot establish that the two
        // performances belong to the same runner.
        $sources['bib'] = $bib;
        foreach ($sources as $field => $value) {
            $this->evidence[$id][$field] ??= $value;
            if ($this->evidence[$id][$field] !== $value) {
                $this->evidence[$id][$field] = false;
            }
        }
    }

    public function needs_append_check(): bool {
        return $this->proposals !== [];
    }

    /** @param array<string,mixed> $row */
    public function existing_result(array $row): void {
        $id = (int) ($row['athlete_id'] ?? 0);
        $bib = trim((string) ($row['bib'] ?? ''));
        $key = $this->name_key((string) $row['athlete_name']);
        $this->event_owners[$key] ??= $id;
        if (!$id || $bib === '' || $this->event_owners[$key] !== $id) {
            $this->event_owners[$key] = false;
        }
        $raw = json_decode((string) $row['raw_data'], true, 512, JSON_BIGINT_AS_STRING);
        $sources = is_array($raw) ? self::sources($raw) : [];
        // As in a single batch, a source ID on one performance cannot
        // establish a name-only match on another, even with the same bib.
        if ($sources !== []) {
            $this->event_owners[$key] = false;
        }
        $sources ??= [];
        $this->remember_pair($sources);
        if ($id) {
            $this->remember($id, $sources, $bib);
        }
    }

    public function conflicts(int $index): bool {
        if (!isset($this->proposals[$index])) {
            return false;
        }
        $proposal = $this->proposals[$index];
        $id = $proposal['id'];
        $unverified = array_diff_assoc($proposal['sources'], $this->profiles[$id]);
        foreach ($proposal['sources'] as $field => $value) {
            $key = $field . ':' . $value;
            if (($unverified && ($this->pairs[$key] ?? null) === false)
                || $this->source_owners[$key] !== $id || $this->evidence[$id][$field] !== $value) {
                return true;
            }
        }
        // A verified identifier can accompany more than one bib. A name
        // alone cannot choose between finishers with different bibs.
        return !$proposal['sources'] && (($this->event_owners[$proposal['key']] ?? $id) !== $id
            || in_array(false, $this->evidence[$id] ?? [], true));
    }

    /** @param \mysqli $db */
    public function confirm(object $db): void {
        global $wpdb;
        if (!$this->selected) {
            return;
        }
        // Acquire only the chosen posts and their metadata in ID order. Then
        // check the directory again for new aliases or conflicting owners.
        $ids = array_keys($this->selected);
        sort($ids, SORT_NUMERIC);
        foreach (array_chunk($ids, self::PAGE) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $locked = $db->execute_query(
                "SELECT p.ID FROM `{$wpdb->posts}` p LEFT JOIN `{$wpdb->postmeta}` m ON m.post_id = p.ID
                 WHERE p.ID IN ({$marks}) ORDER BY p.ID LOCK IN SHARE MODE", $chunk
            );
            if (!is_object($locked)) {
                throw new \RuntimeException();
            }
            $locked->fetch_all(MYSQLI_ASSOC);
        }
        if ($this->read_directory($db, false) !== $this->snapshot) {
            throw new AthleteDirectoryChanged();
        }
    }
}
