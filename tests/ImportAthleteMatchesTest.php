<?php
namespace PAUSATF\Results\Tests;

use PAUSATF\Results\AthleteIdentity;
use PAUSATF\Results\Storage\ResultsRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ImportAthleteMatchesTest extends TestCase {
    private \PDO $db;
    private ResultsRepository $repository;

    protected function setUp(): void {
        if (!class_exists(\Pdo\Sqlite::class) || !defined('MYSQLI_ASSOC')) {
            self::markTestSkipped('Requires pdo_sqlite and mysqli.');
        }
        require __DIR__ . '/fixtures/import-matching.php';
        $this->db = matching_database();
        $this->repository = new ResultsRepository();
    }

    private function profile(int $id, string $name, array $meta = [], string $status = 'publish'): void {
        $this->db->prepare("INSERT INTO wp_posts(ID,post_title,post_type,post_status) VALUES (?,?,'pausatf_athlete',?)")
            ->execute([$id, $name, $status]);
        foreach ($meta as $key => $value) {
            $this->db->prepare('INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES(?,?,?)')
                ->execute([$id, '_pausatf_' . $key, $value]);
        }
    }

    private function write(array $rows): array {
        $batch = $this->repository->store_results(42, $rows);
        self::assertTrue($batch->is_success(), json_encode($batch->errors));
        self::assertSame(count($rows), $batch->inserted_records);
        $saved = $this->db->query('SELECT athlete_id,raw_data FROM wp_pausatf_results ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        self::assertSame(array_map('json_encode', $rows), array_column($saved, 'raw_data'));
        return array_column($saved, 'athlete_id');
    }

    public function test_non_ascii_titles_match_consistently_across_batch_sizes(): void {
        $this->profile(101, 'Élise');
        $this->profile(102, '李明');
        $rows = [['athlete_name' => 'Élise'], ['athlete_name' => '李明']];
        self::assertSame([101, 102], $this->write($rows));
        $large = [...$rows, ...array_fill(0, 255, ['athlete_name' => 'Other'])];
        self::assertSame([101, 102], array_slice($this->write($large), 0, 2));
    }

    public function test_small_and_full_directory_reads_agree_on_padded_ids(): void {
        $this->profile(101, 'Lee', ['athlete_uid' => 'A']);
        $this->profile(102, 'Other', ['athlete_uid' => " \tA\r\n"]);
        $this->profile(103, 'Third', ['source_athlete_id' => "\v42\t"]);
        $rows = [
            ['athlete_name' => 'Lee', 'athlete_uid' => 'A'],
            ['athlete_name' => 'Earlier', 'athlete_source_id' => '42'],
        ];
        self::assertSame([null, 103], $this->write($rows));
        $GLOBALS['pausatf_test_filters']['pausatf_find_athlete'] = static fn() => null;
        self::assertSame([null, 103], $this->write($rows));
    }

    public function test_same_bib_does_not_turn_source_evidence_into_a_name_match_on_append(): void {
        $this->profile(101, 'Alex', ['athlete_uid' => 'A']);
        $name = ['athlete_name' => 'Alex', 'bib' => '003'];
        $identified = $name + ['athlete_uid' => 'A'];
        self::assertSame([101, null], $this->write([$identified, $name]));
        self::assertSame([101], $this->write([$identified]));
        self::assertTrue($this->repository->store_results(42, [$name], false)->is_success());
        self::assertSame([101, null], $this->db->query('SELECT athlete_id FROM wp_pausatf_results ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function test_source_ids_outrank_titles_without_weaker_fallback(): void {
        $this->profile(101, 'Lee Smith', ['athlete_uid' => '001', 'source_athlete_id' => 'club:5']);
        $this->profile(102, 'Other Name', ['athlete_uid' => '002']);
        $this->profile(103, 'Zero', ['athlete_uid' => '0']);
        self::assertSame([101, 101, null, null, null, 103, null], $this->write([
            ['athlete_name' => 'Other Name', 'athlete_uid' => '001'],
            ['athlete_name' => 'L. Smith', 'athlete_uid' => '001', 'athlete_source_id' => 'club:5'],
            ['athlete_name' => 'Lee Smith', 'athlete_uid' => '1'],
            ['athlete_name' => 'Lee Smith', 'athlete_uid' => '001', 'athlete_source_id' => '002'],
            ['athlete_name' => 'Lee Smith', 'athlete_source_id' => 'unseen', 'athlete_uid' => '001'],
            ['athlete_name' => 'Zero New', 'athlete_uid' => 0],
            ['athlete_name' => 'Zero', 'athlete_uid' => 'missing'],
        ]));
    }

    public function test_identifiers_match_only_their_own_namespace_and_allow_unseen_secondary_ids(): void {
        $this->profile(101, 'A', ['athlete_uid' => '42']);
        $this->profile(102, 'B', ['source_athlete_id' => '43']);
        self::assertSame([null, null, 101, 102], $this->write([
            ['athlete_name' => 'A', 'athlete_source_id' => '42'],
            ['athlete_name' => 'B', 'athlete_uid' => '43'],
            ['athlete_name' => 'New A', 'athlete_uid' => '42', 'athlete_source_id' => 'new'],
            ['athlete_name' => 'New B', 'athlete_uid' => 'unseen', 'athlete_source_id' => '43'],
        ]));
        self::assertSame([null], $this->write([
            ['athlete_name' => 'Unknown', 'athlete_uid' => '42', 'athlete_source_id' => '43'],
        ]));
    }

    public function test_aliases_selecting_one_profile_do_not_merge_distinct_finishers(): void {
        $this->profile(101, 'Mary L', ['name_normalized' => 'marie l', 'athlete_uid' => 'M']);
        $weak = ['athlete_name' => 'Mary L', 'bib' => '003'];
        $alias = ['athlete_name' => 'Marie L.', 'bib' => '004'];
        $identified = ['athlete_name' => 'Earlier Name', 'athlete_uid' => 'M', 'bib' => '004'];
        self::assertSame([null, null], $this->write([$weak, $alias]));
        self::assertSame([null, 101], $this->write([$weak, $identified]));
        self::assertSame([101, null], $this->write([$identified, $weak]));
    }

    public function test_conflicting_secondary_identifiers_within_and_across_batches(): void {
        $this->profile(101, 'Alex', ['source_athlete_id' => '43']);
        $first = ['athlete_name' => 'Earlier', 'athlete_source_id' => '43', 'athlete_uid' => 'A'];
        $other = ['athlete_name' => 'Later', 'athlete_source_id' => '43', 'athlete_uid' => 'B'];
        self::assertSame([null, null], $this->write([$first, $other]));
        $initial = $this->db->query('SELECT * FROM wp_pausatf_results ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        self::assertTrue($this->repository->store_results(42, [$first + ['place' => 3]], false)->is_success());
        $after = $this->db->query('SELECT * FROM wp_pausatf_results ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        self::assertSame($initial, array_slice($after, 0, 2));
        self::assertSame([null, null, null], array_column($after, 'athlete_id'));
        self::assertSame([101], $this->write([$first]));
        self::assertTrue($this->repository->store_results(42, [$other], false)->is_success());
        self::assertSame([101, null], $this->db->query('SELECT athlete_id FROM wp_pausatf_results ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function test_missing_bib_cannot_disambiguate_an_append_in_either_order(): void {
        $this->profile(101, 'Alex');
        $runner = ['athlete_name' => 'Alex'];
        foreach (['003', ''] as $bib) {
            self::assertSame([101], $this->write([$runner + ['bib' => $bib]]));
            $next = $runner + ['bib' => $bib === '' ? '003' : ''];
            self::assertTrue($this->repository->store_results(42, [$next], false)->is_success());
            self::assertSame([101, null], $this->db->query('SELECT athlete_id FROM wp_pausatf_results ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
        }
    }

    public function test_canonical_and_html_appends_consider_the_existing_field(): void {
        $this->profile(101, 'Alex');
        self::assertSame([101], $this->write([['athlete_name' => 'Alex', 'bib' => '003']]));
        $original = $this->db->query('SELECT * FROM wp_pausatf_results')->fetch(\PDO::FETCH_ASSOC);
        $html = [['athlete_name' => 'ALEX', 'bib' => '004', 'place' => 2]];
        self::assertSame(42, $this->repository->store_upload(42, $html, false, 'html'));
        $batch = $this->repository->store_results(42, [['athlete_name' => 'Alex', 'bib' => '005']], false);
        self::assertTrue($batch->is_success());
        $rows = $this->db->query('SELECT * FROM wp_pausatf_results ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        self::assertSame($original, $rows[0]);
        self::assertSame([101, null, null], array_column($rows, 'athlete_id'));
        self::assertSame(['003','004','005'], array_column($rows, 'bib'));
    }

    public function test_duplicate_metadata_and_conflicting_titles_do_not_choose_the_first_post(): void {
        $this->profile(101, 'Known', ['athlete_uid' => 'uid']);
        $this->profile(102, 'Other', ['athlete_uid' => 'uid']);
        $this->profile(103, 'Ann', ['name_normalized' => 'ann runner']);
        $this->profile(104, 'Ann Runner');
        $this->profile(105, 'Duplicate', ['athlete_uid' => 'twice']);
        $this->db->exec("INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES (105,'_pausatf_athlete_uid','twice')");
        $GLOBALS['pausatf_test_filters']['pausatf_find_athlete'] = static fn() => 104;
        self::assertSame([null, null, null], $this->write([
            ['athlete_name' => 'Known', 'athlete_uid' => 'uid'],
            ['athlete_name' => 'Ann Runner'],
            ['athlete_name' => 'Duplicate', 'athlete_uid' => 'twice'],
        ]));
    }

    public function test_drafts_passwords_and_wrong_types_cannot_receive_results(): void {
        $this->profile(101, 'Hidden', ['athlete_uid' => 'hidden'], 'draft');
        $this->profile(102, 'Private', [], 'private');
        $this->profile(103, 'Protected');
        $this->profile(104, 'Hidden');
        $this->db->exec("UPDATE wp_posts SET post_password='locked' WHERE ID=103;
            INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES(9,'_pausatf_athlete_uid','page')");
        self::assertSame([null, null, null, null, null], $this->write([
            ['athlete_name' => 'Hidden'],
            ['athlete_name' => 'Hidden', 'athlete_uid' => 'hidden'],
            ['athlete_name' => 'Private'],
            ['athlete_name' => 'Protected'],
            ['athlete_name' => 'Page', 'athlete_uid' => 'page'],
        ]));
    }

    public function test_site_split_and_distinct_bibs_prevent_name_only_links(): void {
        AthleteIdentity::set_lookup(static fn($key) => $key === 'pat-smith'
            ? ['athlete_key' => $key, 'people' => ['a', 'b']] : null);
        $this->profile(101, 'Pat Smith', ['athlete_uid' => 'Pat:1']);
        $this->profile(102, 'Alex');
        self::assertSame([null, null, null], $this->write([
            ['athlete_name' => 'Pat Smith'],
            ['athlete_name' => 'Alex', 'bib' => '003'],
            ['athlete_name' => 'Alex', 'bib' => '004'],
        ]));
        self::assertSame([101, null], $this->write([
            ['athlete_name' => 'Pat Smith', 'athlete_uid' => 'Pat:1'],
            ['athlete_name' => 'Pat Smith'],
        ]));
    }

    public function test_canonical_filter_is_outside_the_transaction_and_must_return_a_public_profile(): void {
        $this->profile(101, 'Local Athlete');
        $this->profile(102, 'Review', [], 'draft');
        $asked = [];
        $GLOBALS['pausatf_test_filters']['pausatf_find_athlete'] = function ($value, $row) use (&$asked) {
            self::assertFalse($this->db->inTransaction());
            self::assertNull($value);
            $asked[] = $row['athlete_name'];
            return $row['candidate'];
        };
        self::assertSame([101, null, null, null, 101], $this->write([
            ['athlete_name' => 'Alias', 'candidate' => '101'],
            ['athlete_name' => 'Bad', 'candidate' => 102],
            ['athlete_name' => 'Wrong type', 'candidate' => 9],
            ['athlete_name' => 'Invalid', 'candidate' => ['id' => 101]],
            ['athlete_name' => 'Local Athlete'],
        ]));
        self::assertSame(['Alias', 'Bad', 'Wrong type', 'Invalid'], $asked);
    }

    public function test_publication_or_alias_change_during_filter_aborts_before_replacement(): void {
        $this->profile(101, 'Runner', ['athlete_uid' => 'R']);
        $before = $this->db->query('SELECT * FROM wp_pausatf_results')->fetchAll();
        foreach (["UPDATE wp_posts SET post_status='draft' WHERE ID=101",
                  "INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES(101,'_pausatf_athlete_uid','S')"] as $change) {
            $this->db->exec("UPDATE wp_posts SET post_status='publish' WHERE ID=101");
            $GLOBALS['pausatf_test_filters']['pausatf_find_athlete'] = function () use ($change) {
                $this->db->exec($change);
                return null;
            };
            $batch = $this->repository->store_results(42, [
                ['athlete_name' => 'Runner', 'athlete_uid' => 'R'], ['athlete_name' => 'Unmatched'],
            ]);
            self::assertFalse($batch->is_success());
            self::assertStringContainsString('profiles changed', $batch->errors[0]['message']);
            self::assertSame($before, $this->db->query('SELECT * FROM wp_pausatf_results')->fetchAll());
            self::assertSame([], $GLOBALS['notifications']);
        }
    }

    public function test_directory_failure_cannot_turn_a_replacement_into_unlinked_rows(): void {
        $GLOBALS['wpdb']->fail = 'SELECT p.ID, p.post_title';
        $batch = $this->repository->store_results(42, [['athlete_name' => 'Runner']]);
        self::assertFalse($batch->is_success());
        self::assertSame('Original Runner', $this->db->query('SELECT athlete_name FROM wp_pausatf_results')->fetchColumn());
    }

    public function test_html_matches_across_pages_without_invoking_the_canonical_filter(): void {
        $this->db->exec("WITH RECURSIVE field(n) AS (SELECT 100 UNION ALL SELECT n+1 FROM field WHERE n<610)
            INSERT INTO wp_posts(ID,post_type,post_status,post_title) SELECT n,'pausatf_athlete','publish','Name '||n FROM field");
        $this->profile(611, 'First', ['name_normalized' => 'ann runner']);
        $this->profile(612, 'Last', ['name_normalized' => 'ann runner']);
        $this->profile(613, 'Mary L', ['name_normalized' => 'marie l']);
        $GLOBALS['pausatf_test_filters']['pausatf_find_athlete'] = static function () { self::fail('Unexpected canonical filter'); };
        $rows = [['athlete_name' => 'Ann Runner'], ['athlete_name' => 'Marie L.'], ['athlete_name' => 'Missing']];
        $expected = [null, 613, null];
        foreach (range(100, 610) as $id) {
            $rows[] = ['athlete_name' => "Name $id"];
            $expected[] = $id;
        }
        self::assertSame(42, $this->repository->store_upload(42, $rows, true, 'html'));
        self::assertSame($expected, $this->db->query('SELECT athlete_id FROM wp_pausatf_results ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }
}
