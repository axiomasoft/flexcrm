#!/usr/bin/env bash
# Выполняется после expand в изолированном кластере replay.sh.
set -Eeuo pipefail

pg_container=$1
db=$2
workspace=$3
[[ "$db" == flexcrm_test_*_test && -d "$workspace" ]]

feed_psql() {
    local role=$1
    shift
    docker exec -i "$pg_container" psql -X -qAt -v ON_ERROR_STOP=1 -U "$role" -d "$db" "$@"
}

feed_psql feed_runtime -f /tmp/audit-db/verify-project-feed.sql
archive_sql="SELECT acl_epoch FROM feed.apply_project_group_fence_v1(
    '10000000-0000-7000-8000-000000000001','61000000-0000-7000-8000-000000000001',
    '61000000-0000-7000-8000-000000000002',2,'archived','61000000-0000-7000-8000-000000000005',
    decode(repeat('cc',32),'hex'));"
package_guard_sql="SELECT feed.lock_project_group_write_v1(
    '10000000-0000-7000-8000-000000000001','61000000-0000-7000-8000-000000000001',
    '61000000-0000-7000-8000-000000000002',1);"
host_guard_sql="INSERT INTO feed.post_meta (post_id,company_id,surface_kind,surface_target_id,group_id,kind,author_id)
    VALUES ('61000000-0000-7000-8000-000000000004','10000000-0000-7000-8000-000000000001','group.feed',
    '61000000-0000-7000-8000-000000000002','61000000-0000-7000-8000-000000000002','post',
    '20000000-0000-7000-8000-000000000001');"

start_transaction() {
    local role=$1 stage=$2 action=$3
    local fifo="$workspace/feed-project-race-$stage.fifo"
    mkfifo "$fifo"
    feed_psql "$role" < "$fifo" > "$workspace/feed-project-race-$stage.log" 2>&1 &
    holder_pid=$!
    exec {holder_fd}>"$fifo"
    # Тестовая транзакционная метка появляется только после получения настоящей блокировки.
    printf '%s\n' 'BEGIN;' '\i /tmp/audit-db/project-feed-test-context.sql' "$action" \
        "SELECT pg_try_advisory_xact_lock(6123,$stage);" >&"$holder_fd"
    local attempt
    for attempt in {1..50}; do
        if [[ $(feed_psql postgres -c "SELECT EXISTS(SELECT FROM pg_locks WHERE locktype='advisory'
            AND classid=6123 AND objid=$stage AND granted)") = t ]]; then
            return
        fi
        if ! kill -0 "$holder_pid" 2>/dev/null; then break; fi
        sleep 0.1
    done
    cat "$workspace/feed-project-race-$stage.log" >&2
    printf '%s\n' 'Сеанс проектного Feed не получил ожидаемую блокировку' >&2
    exit 1
}

commit_transaction() {
    printf '%s\n' 'COMMIT;' >&"$holder_fd"
    exec {holder_fd}>&-
    wait "$holder_pid"
}

expect_nonblocking_conflict() {
    local role=$1 scenario=$2 action=$3
    local log="$workspace/feed-project-$scenario.txt"
    if printf '%s\n' '\set VERBOSITY verbose' 'BEGIN;' '\i /tmp/audit-db/project-feed-test-context.sql' "$action" 'COMMIT;' \
        | feed_psql "$role" > "$log" 2>&1; then
        printf '%s\n' "Не ожидался commit конкурента: $scenario" >&2
        exit 1
    fi
    if ! rg -q 'ERROR:  55P03:' "$log"; then
        cat "$log" >&2
        exit 1
    fi
    printf '%s|55P03\n' "$scenario"
}

# SocKit recheck выигрывает: fence занят до commit пакетного эффекта.
start_transaction feed_worker 1 '\i /tmp/audit-db/verify-project-feed-package-write.sql'
expect_nonblocking_conflict feed_runtime archive_after_package_lock "$archive_sql"
commit_transaction
feed_psql feed_worker -f /tmp/audit-db/verify-project-feed-host-write.sql

# Fence выигрывает: и пакетный recheck, и повторная host-проверка немедленно отказывают.
start_transaction feed_runtime 2 "$archive_sql"
expect_nonblocking_conflict feed_worker package_after_archive_lock "$package_guard_sql"
expect_nonblocking_conflict feed_worker host_after_archive_lock "$host_guard_sql"
commit_transaction
feed_psql feed_worker -f /tmp/audit-db/verify-project-feed-after-archive.sql
feed_psql feed_runtime -f /tmp/audit-db/verify-project-feed-after-archive.sql

actual=$(feed_psql postgres -c "SELECT
    (SELECT count(*) FROM feed.sck_posts WHERE id IN ('61000000-0000-7000-8000-000000000003','61000000-0000-7000-8000-000000000004')),
    (SELECT count(*) FROM feed.post_meta WHERE post_id IN ('61000000-0000-7000-8000-000000000003','61000000-0000-7000-8000-000000000004')),
    (SELECT write_state FROM feed.project_group_scopes WHERE project_id='61000000-0000-7000-8000-000000000001')")
[[ "$actual" == '2|1|archived' ]]
printf '%s\n' 'sockit_post_rows_and_host_projection|2|1|archived'
