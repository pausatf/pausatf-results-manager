<?php
/** Isolated WordPress boundaries for canonical and HTML result writes. */
namespace PAUSATF\Results\Storage;

function current_time($type) { return '2026-12-15 00:00:00'; }
function wp_json_encode($data) { return json_encode($data); }

namespace PAUSATF\Results\Tests;

use PAUSATF\Results\AthleteIdentity;
use PAUSATF\Results\Storage\CorrectionDb;

function matching_database(): \Pdo\Sqlite {
    require_once __DIR__ . '/correction-db.php';
    require_once __DIR__ . '/csv-wordpress.php';
    require_once __DIR__ . '/site-archive-doubles.php';
    require_once __DIR__ . '/../../includes/class-listed-sex.php';
    require_once __DIR__ . '/../../includes/storage/class-results-repository.php';
    $db = new \Pdo\Sqlite('sqlite::memory:');
    $GLOBALS['wpdb'] = new CorrectionDb($db);
    $GLOBALS['notifications'] = [];
    create_import_tables($db);
    $db->exec("ALTER TABLE wp_posts ADD COLUMN post_password TEXT DEFAULT '';
        ALTER TABLE wp_posts ADD COLUMN post_title TEXT DEFAULT '';
        CREATE INDEX profile ON wp_posts(post_type,ID);
        CREATE INDEX owner ON wp_postmeta(post_id);
        CREATE INDEX identity_key ON wp_postmeta(meta_key)");
    AthleteIdentity::set_lookup(null);
    return $db;
}
