<?php
/** The settings scan covers every public event and reads distances as whole tokens. */

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\RecordsDatabase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RecordsScanTest extends TestCase {
    public function test_the_scan_covers_every_event_with_results_and_keeps_the_best_mark(): void {
        require_once __DIR__ . '/fixtures/records-titles.php';
        require_once __DIR__ . '/../includes/class-listed-sex.php';
        require_once __DIR__ . '/../includes/class-records-database.php';
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $posts = 'wp_posts';
            /** @return list<int> */
            public function get_col(string $sql): array { return [3, 4]; }
        };
        $records = new class extends RecordsDatabase {
            public function __construct() {}
            public function scan_for_records(int $event_id): array {
                return [[
                    'result' => ['sex' => 'F'], 'venue_type' => 'road', 'competition' => "Event {$event_id}",
                    'check' => ['event' => '5K', 'division_code' => 'W40', 'new_performance' => 1200 - $event_id],
                ]];
            }
        };

        self::assertSame(['Event 4'], array_column($records->scan_all_for_records(), 'competition'));
    }

    public function test_distances_are_whole_tokens(): void {
        require_once __DIR__ . '/fixtures/records-titles.php';
        require_once __DIR__ . '/../includes/class-records-database.php';
        $records = (new \ReflectionClass(RecordsDatabase::class))->newInstanceWithoutConstructor();
        $distance = new \ReflectionMethod($records, 'get_event_distance');
        foreach ([
            'Autumn 5K' => '5K', 'Autumn 5 K Run' => '5K', 'Bay 5 km' => '5K', 'Delta 10km Road' => '10K', 'Presidio 15K' => '15K', 'Valley 10K' => '10K',
            'Redwoods Half Marathon' => 'Half Marathon', 'Capital Marathon' => 'Marathon',
            'Open 1500m' => '1500m', 'Relay 4x100m' => null, 'Trail 25K' => null, 'Ridge 11 Mile' => null,
        ] as $title => $expected) {
            $GLOBALS['record_title'] = $title;
            self::assertSame($expected, $distance->invoke($records, 1), $title);
        }
    }
}
