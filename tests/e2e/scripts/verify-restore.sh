#!/usr/bin/env bash
# Run inside the disposable MySQL service. Keep the fixture dump in memory.
set -euo pipefail
if [[ ${MYSQL_DATABASE:-} != wordpress_test || -z ${MYSQL_ROOT_PASSWORD:-} ]]; then
    echo "Expected the isolated wordpress_test service." >&2
    exit 1
fi
export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"
# The official MySQL image moves the server socket from the package default.
connection=(--no-defaults --protocol=socket --socket=/var/run/mysqld/mysqld.sock --user=root)
client=(mysql "${connection[@]}" --batch --skip-column-names)
restore="rm_restore_test_${RANDOM}_${RANDOM}"

dump_fixture() {
    mysqldump "${connection[@]}" --single-transaction \
        --set-gtid-purged=OFF --no-tablespaces --skip-comments --skip-add-drop-table \
        --order-by-primary --hex-blob --default-character-set=utf8mb4 "$1"
}

# MySQL 8.4 can spell out a column's implicit utf8mb4 charset after restore.
# Keep the collation, all other DDL and every INSERT byte in the comparison.
snapshot_hash() {
    # shellcheck disable=SC2016 # The backticks delimit SQL column names.
    sed -E '/^CREATE TABLE /,/^\) ENGINE=/ s/^(  `[^`]+` [a-z]+(\([^()[:space:]]+\))?) CHARACTER SET utf8mb4 COLLATE utf8mb4_/\1 COLLATE utf8mb4_/' \
        | sha256sum
}

check_fixture() {
    local counts
    counts=$("${client[@]}" "$1" -e "
        SELECT COUNT(*), COUNT(DISTINCT r.event_id), SUM(r.bib = '0001'),
               SUM(r.time_display = 'DNF' AND r.time_seconds IS NULL),
               SUM(JSON_EXTRACT(r.raw_data, '$.source_line') IS NOT NULL)
        FROM wp_pausatf_results r
        INNER JOIN wp_posts p ON p.ID = r.event_id AND p.post_status = 'publish'
        INNER JOIN wp_postmeta m ON m.post_id = p.ID AND m.meta_key = '_pausatf_event_uid'
        WHERE m.meta_value IN ('restore-5k-1996','restore-5k-2006','restore-5k-2026')")
    if [[ $counts != $'360\t3\t3\t3\t360' ]]; then
        echo "Expected three complete seasons with intact bibs, non-finishers and source rows." >&2
        exit 1
    fi
}

check_fixture "$MYSQL_DATABASE"
# Never reuse a database, even when a prior run left one with the same name.
"${client[@]}" -e "CREATE DATABASE $restore CHARACTER SET utf8mb4"
trap '"${client[@]}" -e "DROP DATABASE $restore"' EXIT
# This small synthetic fixture fits in memory. Use one snapshot because WP-Cron
# can change the live database between exports. Keep SQL out of logs and artifacts.
snapshot=$(dump_fixture "$MYSQL_DATABASE")
original=$(printf '%s\n' "$snapshot" | snapshot_hash)
printf '%s\n' "$snapshot" | "${client[@]}" --default-character-set=utf8mb4 "$restore"
unset snapshot
check_fixture "$restore"

# The shell strips trailing newlines, so restore one on both sides before hashing.
snapshot=$(dump_fixture "$restore")
restored=$(printf '%s\n' "$snapshot" | snapshot_hash)
unset snapshot
if [[ $original != "$restored" ]]; then
    echo 'Restored database differs from the source.' >&2
    exit 1
fi
echo 'Restored and compared the full WordPress database including 360 competition results.'
