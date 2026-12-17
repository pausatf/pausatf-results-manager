#!/usr/bin/env bash
# Create an isolated setup, then remove only resources owned by this run.
set -euo pipefail
cd "$(dirname "$0")/../../.."
if (( $# > 1 )) || [[ $# == 1 && $1 != api && $1 != acceptance ]]; then
    echo "Usage: $0 [api|acceptance]" >&2
    exit 2
fi
suffix=$(openssl rand -hex 8)
project="rm-e2e-$suffix"
compose=(docker compose --env-file /dev/null -p "$project" -f docker-compose.yml)
RM_DB_PASSWORD=$(openssl rand -hex 24)
RM_ROOT_PASSWORD=$(openssl rand -hex 24)
RM_ADMIN_PASSWORD=$(openssl rand -hex 24)
if [[ ${GITHUB_ACTIONS:-} == true ]]; then
    printf '::add-mask::%s\n' "$RM_DB_PASSWORD" "$RM_ROOT_PASSWORD" "$RM_ADMIN_PASSWORD"
fi
export RM_DB_PASSWORD RM_ROOT_PASSWORD RM_ADMIN_PASSWORD
export RM_DB_NAME=wordpress_test RM_PORT_8080=0 RM_PORT_4444=0 RM_PORT_7900=0
"${compose[@]}" config --quiet

cleanup() {
    local status=$?
    trap - EXIT
    if [[ ${GITHUB_ACTIONS:-} == true && -n ${RUNNER_TEMP:-} ]]; then
        # Avoid database startup messages and CLI arguments in the retained logs.
        "${compose[@]}" logs --no-color wordpress chrome > "$RUNNER_TEMP/docker-logs.txt" \
            || echo 'Could not collect service logs.' >&2
    fi
    if ((status != 0)); then
        "${compose[@]}" ps -a >&2 || echo 'Could not inspect test services.' >&2
    fi
    "${compose[@]}" down --volumes --rmi local --timeout 10 || exit 1
    exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

"${compose[@]}" build test-runner
"${compose[@]}" up -d --wait --wait-timeout 240 wordpress db chrome
"${compose[@]}" run --rm --no-deps -T wp-cli
if (( $# == 0 )) || [[ $1 == api ]]; then
    RM_REST_AUTH_JSON=$("${compose[@]}" run --rm --no-deps -T --entrypoint wp wp-cli eval-file /scripts/provision-rest-auth.php --path=/var/www/html)
    export RM_REST_AUTH_JSON
fi
"${compose[@]}" run --rm --no-deps -T test-runner vendor/bin/codecept run --no-colors "$@"
if [[ -n ${RM_REST_AUTH_JSON:-} ]]; then
    WP_REST_AUTH_JSON=$RM_REST_AUTH_JSON "${compose[@]}" run --rm --no-deps -T --entrypoint wp wp-cli eval-file /scripts/cleanup-rest-auth.php --path=/var/www/html
fi
"${compose[@]}" run --rm --no-deps -T --entrypoint wp wp-cli eval-file /scripts/seed-recovery.php
restore_database="rm_restore_${suffix}"
"${compose[@]}" exec -T -e RESTORE_DATABASE="$restore_database" -e RESTORE_DB_USER=wordpress db bash -s < tests/e2e/scripts/verify-restore.sh
"${compose[@]}" run --rm --no-deps -T --entrypoint wp wp-cli config set DB_NAME "$restore_database" --type=constant --path=/var/www/html
"${compose[@]}" run --rm --no-deps -T -e RESTORE_DATABASE="$restore_database" --entrypoint wp wp-cli eval-file /scripts/verify-restored-corrections.php --path=/var/www/html
