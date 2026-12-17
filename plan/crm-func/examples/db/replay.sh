#!/usr/bin/env bash
set -Eeuo pipefail

examples_dir=$(cd -- "$(dirname -- "$0")" && pwd)
repo=$(git -C "$examples_dir" rev-parse --show-toplevel)
revision=4694c8897bc653f048c2502b7de242e9959b7d96
pg_image=${FLEXCRM_AUDIT_PG_IMAGE:-pgvector/pgvector:pg19}
php_image=${FLEXCRM_AUDIT_PHP_IMAGE:-flexcrm-dev-crm-http:latest}
workspace=$(mktemp -d /tmp/flexcrm-schema.XXXXXX)
control_db=flexcrm_test_a0b1c2d3_control_test
clean_db=flexcrm_test_a0b1c2d3_clean_test
ddl_db=flexcrm_test_a0b1c2d3_ddl_test
upgrade_db=flexcrm_test_a0b1c2d3_upgrade_test
pg_container=
trap 'if [[ -n "$pg_container" ]]; then docker rm -f "$pg_container" >/dev/null 2>&1 || true; fi' EXIT
printf 'Артефакты проверки находятся в %s\n' "$workspace"

for executable in docker git jq python3 rg sha256sum tar; do command -v "$executable" >/dev/null; done
mkdir -p "$workspace/source" "$workspace/composer-cache" "$workspace/composer-home"
git -C "$repo" archive "$revision" | tar -xf - -C "$workspace/source"
mkdir -p "$workspace/source/.private-vendor"
if [[ -n ${FLEXCRM_AUDIT_COMPOSER_CACHE:-} ]]; then
    cp -a --reflink=auto "$FLEXCRM_AUDIT_COMPOSER_CACHE/." "$workspace/composer-cache/"
fi

printf 'package\tpin\tcheckout\tstatus\n' > "$workspace/packages.tsv"
while IFS=$'\t' read -r package pin consumers; do
    checkout="$repo/.private-vendor/$package"
    if [[ -d "$checkout/.git" ]]; then
        actual=$(git -C "$checkout" rev-parse HEAD)
        status=match
        if [[ "$actual" != "$pin" || -n $(git -C "$checkout" status --porcelain --untracked-files=no) ]]; then
            status=mismatch
        fi
    elif [[ "$consumers" == 0 ]]; then
        actual=-
        status=no_consumer
    else
        actual=-
        status=missing
    fi
    printf '%s\t%s\t%s\t%s\n' "$package" "$pin" "$actual" "$status" >> "$workspace/packages.tsv"
    [[ "$status" == match || "$status" == no_consumer ]]
done < <(jq -r '.repositories[] | [.id,.commit,(.consumers|length)] | @tsv' "$workspace/source/architecture/manifests/private-packages.json")

php_container() {
    local network=$1
    shift
    docker run --rm --network "$network" --user "$(id -u):$(id -g)" \
        -v "$workspace:/audit" -v "$repo/.private-vendor:/audit/source/.private-vendor:ro" \
        --workdir /audit/source -e COMPOSER_HOME=/audit/composer-home -e COMPOSER_CACHE_DIR=/audit/composer-cache \
        --entrypoint bash "$php_image" "$@"
}

# composer.lock фиксирует commit rrule. Если GitHub dist недоступен, берём те же байты из образа
# только после проверки source.reference; меняется временный адрес доставки в архивной копии.
rrule_pin=$(jq -er '.packages[] | select(.name == "rlanvin/php-rrule") | .source.reference' "$workspace/source/apps/crm/composer.lock")
rrule_in_image=$(docker run --rm --network none --entrypoint php "$php_image" -r '
    $path = "/opt/flexcrm/apps/crm/vendor/composer/installed.json";
    if (is_file($path)) foreach (json_decode(file_get_contents($path), true)["packages"] as $p) {
        if ($p["name"] === "rlanvin/php-rrule") echo $p["source"]["reference"];
    }
')
if [[ "$rrule_pin" == "$rrule_in_image" ]]; then
    mkdir "$workspace/rrule"
    docker run --rm --network none --entrypoint tar "$php_image" -C /opt/flexcrm/apps/crm/vendor/rlanvin -cf - php-rrule \
        | tar -xf - -C "$workspace/rrule"
    (cd "$workspace/rrule" && python3 -m zipfile -c rrule.zip php-rrule)
    jq '(.packages[] | select(.name == "rlanvin/php-rrule") | .dist.url) = "file:///audit/rrule/rrule.zip"' \
        "$workspace/source/apps/crm/composer.lock" > "$workspace/crm-lock.json"
    mv "$workspace/crm-lock.json" "$workspace/source/apps/crm/composer.lock"
fi
php_container bridge -ceu '
    jobs=()
    for cell in central crm files messenger feed ai; do
        (cd "apps/$cell" && composer install --prefer-dist --no-dev --no-interaction --no-scripts --no-plugins --no-progress) \
            >"/audit/composer-$cell.log" 2>&1 &
        jobs+=("$!")
    done
    for job in "${jobs[@]}"; do wait "$job"; done
'

# Кластер не имеет сети и хостового порта. PHP входит только в его сетевое пространство.
pg_container=$(docker run --rm -d --network none --label flexcrm.audit=crm-func \
    --mount type=tmpfs,destination=/var/lib/postgresql -e POSTGRES_HOST_AUTH_METHOD=trust \
    -e "POSTGRES_DB=$control_db" "$pg_image")
for attempt in {1..30}; do
    if docker exec "$pg_container" pg_isready -h 127.0.0.1 -U postgres -d "$control_db" >/dev/null; then break; fi
    sleep 1
done

docker exec "$pg_container" pg_isready -h 127.0.0.1 -U postgres -d "$control_db"
pg_query() {
    local db=$1
    shift
    [[ "$db" == flexcrm_test_*_test ]]
    docker exec -i "$pg_container" psql -X -qAt -v ON_ERROR_STOP=1 -U postgres -d "$db" "$@"
}
pg_query "$control_db" -c 'SELECT version(), current_date, current_database()' > "$workspace/postgres.tsv"

php_container "container:$pg_container" -ceu '
    export APP_ENV=testing DB_HOST=127.0.0.1 DB_PORT=5432 DB_SSLMODE=disable DB_USERNAME=postgres DB_PASSWORD=
    export DB_DATABASE=flexcrm_test_a0b1c2d3_control_test FLEXCRM_TEST_RUN_ID=a0b1c2d3 FLEXCRM_TEST_ALLOWED_DB_HOSTS=127.0.0.1
    eval "$(php -r '\''
        require "modules/central/Provisioning/src/Domain/ClusterRoleCatalog.php";
        foreach (FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog::loginRoleNames() as $role) {
            echo "export FLEXCRM_DB_PASSWORD_",strtoupper($role),"=",bin2hex(random_bytes(24)),PHP_EOL;
        }
    '\'')"
    php apps/central/artisan cp:roles:bootstrap --database="$DB_DATABASE" --plane=control --no-interaction --json
' > "$workspace/roles.log" 2>&1

pg_query "$control_db" <<'SQL'
GRANT CONNECT ON DATABASE flexcrm_test_a0b1c2d3_control_test TO cp_runtime, cp_worker, cp_maintenance, cp_migrator, cp_owner, flexcrm_archiver, flexcrm_replicator;
GRANT CREATE ON DATABASE flexcrm_test_a0b1c2d3_control_test TO cp_owner, cp_migrator;
CREATE SCHEMA IF NOT EXISTS ext AUTHORIZATION cp_owner;
REVOKE ALL ON SCHEMA ext FROM PUBLIC;
GRANT USAGE ON SCHEMA ext TO cp_runtime, cp_worker, cp_maintenance, cp_migrator;
CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA ext;
SQL

php_container "container:$pg_container" -ceu '
    set -o pipefail
    export APP_ENV=testing DB_HOST=127.0.0.1 DB_PORT=5432 DB_SSLMODE=disable DB_USERNAME=postgres DB_PASSWORD=
    export DB_DATABASE=flexcrm_test_a0b1c2d3_control_test FLEXCRM_TEST_RUN_ID=a0b1c2d3 FLEXCRM_TEST_ALLOWED_DB_HOSTS=127.0.0.1
    DB_USERNAME=cp_migrator DB_CONNECTION=control_plane php apps/central/artisan migrate --force --no-interaction > /audit/control.log 2>&1
    eval "$(php -r '\''
        require "modules/central/Provisioning/src/Domain/ClusterRoleCatalog.php";
        foreach (FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog::loginRoleNames() as $role) {
            echo "export FLEXCRM_DB_PASSWORD_",strtoupper($role),"=",bin2hex(random_bytes(24)),PHP_EOL;
        }
    '\'')"
    FLEXCRM_TEMPLATE_SIGNING_SECRET_KEY=$(php -r '\''
        echo rtrim(strtr(base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())), "+/", "-_"), "=");
    '\'') php apps/central/artisan flexcrm:template:build 1 --no-interaction --json 2>/audit/template-error.log \
      | php -r '\''$data=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
        echo json_encode(array_intersect_key($data,array_flip(["db_name","applied_migrations","status"])),JSON_THROW_ON_ERROR),PHP_EOL;'\''
' | tee "$workspace/template.json"
jq -e '.applied_migrations == 104 and .status == "READY"' "$workspace/template.json" >/dev/null

for db in "$clean_db" "$ddl_db" "$upgrade_db"; do
    [[ "$db" == flexcrm_test_*_test ]]
    docker exec "$pg_container" createdb -U postgres --template=template_flexcrm_v1 "$db"
    docker exec "$pg_container" pg_isready -U postgres -d "$db"
done
pg_query "$control_db" < "$examples_dir/catalog.sql" > "$workspace/control.jsonl"
pg_query "$clean_db" < "$examples_dir/catalog.sql" > "$workspace/tenant.jsonl"
python3 "$examples_dir/inventory.py" control "$workspace/control.jsonl" "$workspace/catalog-central.jsonl"
python3 "$examples_dir/inventory.py" tenant "$workspace/tenant.jsonl" "$workspace/catalog-tenant.jsonl"

for dataset in central tenant; do
    pinned_sha=$(jq -er --arg dataset "$dataset" '.datasets[$dataset].catalog_sha256' "$examples_dir/receipt.json")
    printf '%s  %s\n' "$pinned_sha" "$workspace/catalog-$dataset.jsonl" | sha256sum --check
done

docker exec "$pg_container" mkdir -p /tmp/audit-db
docker cp "$examples_dir/." "$pg_container:/tmp/audit-db"

apply_scoped_migrations() {
    local db=$1
    [[ "$db" == flexcrm_test_*_test ]]
    docker exec "$pg_container" psql -X -qAt -v ON_ERROR_STOP=1 -1 \
        -U crm_core_migrator -d "$db" -f /tmp/audit-db/crm-intents.sql
    docker exec "$pg_container" psql -X -qAt -v ON_ERROR_STOP=1 -1 \
        -U feed_migrator -d "$db" -f /tmp/audit-db/project-feed-scopes.sql
    docker exec "$pg_container" psql -X -qAt -v ON_ERROR_STOP=1 -1 \
        -U feed_migrator -d "$db" -f /tmp/audit-db/feed-publication-worker.sql
}

# Шаблонный builder временно отдаёт marker CRM для исторических миграций.
# Перед финальным каталогом он возвращает ownership Central и ставит reader grants.
check_marker_grants() {
    local db=$1 expected=$2
    pg_query "$db" -v "expected_grants=$expected" -f /tmp/audit-db/verify-binding-grants.sql
}

check_marker_grants "$ddl_db" false > "$workspace/$ddl_db.marker-before"
pg_query "$ddl_db" -c 'ALTER TABLE public.tenant_binding OWNER TO crm_core_owner'
apply_scoped_migrations "$ddl_db"
pg_query "$ddl_db" -c 'ALTER TABLE public.tenant_binding OWNER TO cp_owner'
pg_query "$ddl_db" -f /tmp/audit-db/tenant-binding-reader-grants.sql

# Для ранее выданного аккаунта Central ставит права до входа cell migrator.
pg_query "$upgrade_db" -c "UPDATE public.tenant_binding SET resource_ref='account:90000000-0000-7000-8000-000000000001',
    incarnation='09000000-0000-7000-8000-000000000002', recovery_generation=repeat('a',32) WHERE singleton"
check_marker_grants "$upgrade_db" false > "$workspace/$upgrade_db.marker-before"
pg_query "$upgrade_db" -f /tmp/audit-db/tenant-binding-reader-grants.sql
apply_scoped_migrations "$upgrade_db"

for db in "$ddl_db" "$upgrade_db"; do
    check_marker_grants "$db" true > "$workspace/$db.marker-after"
    cmp "$workspace/$db.marker-before" "$workspace/$db.marker-after"
    pg_query "$db" -f /tmp/audit-db/tenant-binding-reader-grants.sql
    check_marker_grants "$db" true > "$workspace/$db.marker-repeated"
    cmp "$workspace/$db.marker-after" "$workspace/$db.marker-repeated"
    printf '%s|cp_owner hook|crm_core_migrator|feed_migrator\n' "$db"
done | tee "$workspace/binding-grants.txt"

# Сеанс Feed runtime завершает commit и отключается до входа Feed worker.
docker exec -i "$pg_container" psql -X -qAt -v ON_ERROR_STOP=1 -U feed_runtime -d "$upgrade_db" \
    > "$workspace/feed-committed.txt" <<'SQL'
BEGIN;
SET LOCAL flexcrm.account_id='90000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.company_id='10000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.company_mode='scoped';
SET LOCAL flexcrm.visible_company_ids='{10000000-0000-7000-8000-000000000001}';
SET LOCAL flexcrm.actor_id='20000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.active_role_id='30000000-0000-7000-8000-000000000001';
SELECT operation_id, state FROM feed.enqueue_publication_intent_v1(
    '10000000-0000-7000-8000-000000000001','fixture-after-commit','e0000000-0000-7000-8000-000000000003',
    decode(repeat('24',32),'hex'),decode(repeat('42',48),'hex'),'fixture-key-1','e0000000-0000-7000-8000-000000000004');
COMMIT;
SQL
docker exec -i "$pg_container" psql -X -qAt -v ON_ERROR_STOP=1 -U feed_worker -d "$upgrade_db" \
    >> "$workspace/feed-committed.txt" <<'SQL'
BEGIN;
SET LOCAL flexcrm.account_id='90000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.company_id='10000000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.company_mode='scoped';
SET LOCAL flexcrm.visible_company_ids='{10000000-0000-7000-8000-000000000001}';
SET LOCAL feed.publication_incarnation='09000000-0000-7000-8000-000000000002';
SET LOCAL feed.publication_recovery_generation='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
SELECT operation_id, state,
    payload_ciphertext=decode(repeat('42',48),'hex') AND payload_key_version='fixture-key-1'
FROM feed.claim_publication_intent_v1(30);
COMMIT;
SQL
printf '%s\n' 'e0000000-0000-7000-8000-000000000004|pending' \
    'e0000000-0000-7000-8000-000000000004|submitting|t' | cmp - "$workspace/feed-committed.txt"

pg_query "$ddl_db" -v feed_and_crm_ddl_applied=1 -f /tmp/audit-db/expand.sql
pg_query "$ddl_db" -f /tmp/audit-db/catalog.sql > "$workspace/expanded.jsonl"
python3 - "$workspace" "$examples_dir/receipt.json" <<'PYTHON'
import json
import sys
from pathlib import Path

workspace, receipt_file = map(Path, sys.argv[1:])

def read_catalog(path):
    with path.open() as stream:
        return {(record["schema"], record["name"]): record for line in stream
                if (record := json.loads(line))["kind"] == "relation"}

def column_definitions(record):
    return [{key: value for key, value in column.items() if key != "acl"} for column in record["columns"]]

baseline = read_catalog(workspace / "tenant.jsonl")
expanded = read_catalog(workspace / "expanded.jsonl")
new_tables = [expanded[key] for key in expanded.keys() - baseline.keys() if expanded[key]["relkind"] in {"r", "p"}]
metrics = {
    "candidate_ddl_created_tables": len(new_tables),
    "candidate_ddl_enable_force_rls_tables": sum(record["rls"] and record["force_rls"] for record in new_tables),
    "candidate_ddl_altered_existing_tables": sorted(".".join(key) for key in baseline.keys() & expanded.keys()
        if baseline[key]["relkind"] in {"r", "p"} and column_definitions(baseline[key]) != column_definitions(expanded[key])),
}
(workspace / "expanded-metrics.json").write_text(json.dumps(metrics, indent=2) + "\n")
checks = json.loads(receipt_file.read_text())["checks"]
for key, actual in metrics.items():
    if actual != checks[key]:
        raise SystemExit(f"{key}: receipt declares {checks[key]}, pg_catalog returned {actual}")
PYTHON
pg_query "$ddl_db" -f /tmp/audit-db/verify.sql | tee "$workspace/verify.txt"
pg_query "$ddl_db" -f /tmp/audit-db/verify-project-channel.sql | tee "$workspace/project-channel.txt"
pg_query "$clean_db" < "$examples_dir/../scope/tenant.sql" | tee "$workspace/scope.txt"
pg_query "$ddl_db" -f /tmp/audit-db/queries.sql > "$workspace/queries-plan.txt"
# Настоящие отдельные LOGIN, синтетические записи изолированы во временном клоне.
pg_query "$ddl_db" -c "UPDATE public.tenant_binding SET resource_ref='account:90000000-0000-7000-8000-000000000001',
    incarnation='09000000-0000-7000-8000-000000000002', recovery_generation=repeat('a',32) WHERE singleton"
for role in crm_core_runtime crm_core_worker office_files_worker office_files_runtime; do
    docker exec "$pg_container" psql -X -qAt -v ON_ERROR_STOP=1 -U "$role" -d "$ddl_db" \
        -f /tmp/audit-db/verify-http-roles.sql
done | tee "$workspace/http-roles.txt"
docker exec "$pg_container" psql -X -qAt -v ON_ERROR_STOP=1 -U crm_core_runtime -d "$ddl_db" \
    -f /tmp/audit-db/verify-checkout-replay.sql | tee "$workspace/checkout-replay.txt"
pg_query "$ddl_db" -c "SELECT count(*),bool_and(payload->>'nonce'='nonce-1') FROM crm.operation_intents
    WHERE kind='commerce.checkout.place' AND idem_key='lost-202-checkout'" \
    > "$workspace/checkout-replay-count.txt"
printf '%s\n' '1|t' | cmp - "$workspace/checkout-replay-count.txt"
bash "$examples_dir/verify-project-feed-race.sh" "$pg_container" "$ddl_db" "$workspace" \
    | tee "$workspace/project-feed-race.txt"



pg_query "$ddl_db" -f /tmp/audit-db/feed-audience-reader-grants.sql
pg_query "$ddl_db" -f /tmp/audit-db/verify-feed-targets.sql
docker exec "$pg_container" psql -X -qAt -v ON_ERROR_STOP=1 -v holding=false -v department=true -v group=false \
    -U feed_worker -d "$ddl_db" -f /tmp/audit-db/verify-department-surface-provision.sql \
    | tee "$workspace/department-provision.txt"
for surface in company holding department group; do
    holding=false; department=false; group=false
    case "$surface" in
        holding) holding=true ;;
        department) department=true ;;
        group) group=true ;;
    esac
    docker exec "$pg_container" psql -X -qAt -v ON_ERROR_STOP=1 -v "holding=$holding" -v "department=$department" -v "group=$group" \
        -U feed_runtime -d "$ddl_db" -f /tmp/audit-db/verify-standard-feed-enqueue.sql
    docker exec "$pg_container" psql -X -qAt -v ON_ERROR_STOP=1 -v "holding=$holding" -v "department=$department" -v "group=$group" \
        -U feed_worker -d "$ddl_db" -f /tmp/audit-db/verify-standard-feed-worker.sql
    docker exec "$pg_container" psql -X -qAt -v ON_ERROR_STOP=1 -v "holding=$holding" -v "department=$department" -v "group=$group" \
        -U feed_runtime -d "$ddl_db" -f /tmp/audit-db/verify-standard-feed-runtime-read.sql
done | tee "$workspace/standard-feed-host.txt"
pg_query "$ddl_db" -c "SELECT p.surface_kind,count(*),count(DISTINCT b.canonical_id),
    count(DISTINCT e.event_id),count(DISTINCT s.id),
    max((SELECT count(*) FROM feed.announcement_targets a WHERE a.post_id=p.post_id))
    FROM feed.post_meta p JOIN feed.backend_bindings b ON b.canonical_id=p.post_id
    JOIN feed.publication_intents i ON i.post_id=p.post_id AND i.state='published'
    JOIN feed.post_subjects s ON s.post_id=p.post_id
    JOIN integration.events e ON e.payload_jcs->>'post_id'=p.post_id::text AND e.scope_id IS NOT DISTINCT FROM p.company_id
    WHERE p.post_id IN ('62000000-0000-7000-8000-000000000001','62000000-0000-7000-8000-000000000002',
        '62000000-0000-7000-8000-000000000009','62000000-0000-7000-8000-000000000010')
    GROUP BY p.surface_kind ORDER BY p.surface_kind" > "$workspace/standard-feed-host-count.txt"
printf '%s\n' 'company.feed|1|1|1|1|2' 'dept.feed|1|1|1|1|1' 'group.feed|1|1|1|1|1' 'holding.feed|1|1|1|1|0' \
    | cmp - "$workspace/standard-feed-host-count.txt"
for role in feed_runtime feed_worker; do
    docker exec "$pg_container" psql -X -qAt -v ON_ERROR_STOP=1 -U "$role" -d "$ddl_db" \
        -f /tmp/audit-db/verify-holding-feed-scope.sql
done | tee "$workspace/holding-origin.txt"
pg_query "$ddl_db" -c "SELECT count(*),bool_and(origin_company_id='10000000-0000-7000-8000-000000000001'
    AND company_id IS NULL AND state='cancelled') FROM feed.publication_intents WHERE idempotency_key='fixture-holding-origin-replay'" \
    > "$workspace/holding-origin-count.txt"
printf '%s\n' '1|t' | cmp - "$workspace/holding-origin-count.txt"
pg_query "$ddl_db" < "$examples_dir/../contracts/order-return.sql" > "$workspace/order-return.txt"

# Проверка отдельно зарегистрированных expand / concurrent index / validate.
rollout_db=flexcrm_test_a0b1c2d3_rollout_test
docker exec "$pg_container" createdb -U postgres --template="$ddl_db" "$rollout_db"
pg_query "$rollout_db" -c 'ALTER TABLE sales.requests DROP COLUMN campaign_recipient_id, DROP COLUMN campaign_click_receipt_id, DROP COLUMN campaign_attributed_at'
pg_query "$rollout_db" -c 'ALTER TABLE messenger.channel_scopes DROP COLUMN project_id'
pg_query "$rollout_db" -f /tmp/audit-db/production-order.sql
pg_query "$rollout_db" > "$workspace/rollout.txt" <<'SQL'
SELECT conname, convalidated FROM pg_constraint WHERE conrelid='sales.requests'::regclass
    AND conname IN ('requests_campaign_pair','requests_campaign_recipient_fk') ORDER BY conname;
SELECT indexrelid::regclass, indisvalid, indisready FROM pg_index
    WHERE indexrelid='sales.requests_campaign_recipient_idx'::regclass;
SELECT conname, convalidated FROM pg_constraint WHERE conrelid='messenger.channel_scopes'::regclass
    AND conname='channel_scopes_project_private';
SELECT indexrelid::regclass, indisvalid, indisready FROM pg_index
    WHERE indexrelid='messenger.channel_scopes_company_project_uidx'::regclass;
SQL
printf '%s\n' 'requests_campaign_pair|t' 'requests_campaign_recipient_fk|t' \
    'sales.requests_campaign_recipient_idx|t|t' 'channel_scopes_project_private|t' \
    'messenger.channel_scopes_company_project_uidx|t|t' | cmp - "$workspace/rollout.txt"
