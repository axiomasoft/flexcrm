# Phase 05: Digital Office DMS, `Vaulter*`, Collab, Sheets, Templates & 402-ФЗ Legal Hold (`apps/files`)

Use `Application/Actions/` for single-use-case `*Action` classes with `execute()` or `__invoke()` (up to 150 lines), `Application/Services/` for coordinators (up to 300 lines), and `Infrastructure/Repositories/` for SQL/PostgreSQL/Redis persistence (up to 300 lines). Inject repository interfaces from `Application/Ports/`. Keep service providers within 80 lines.

## 1. Метаданные фазы

| Поле | Значение |
|---|---|
| **ID фазы** | `Phase 05` (`P5`) |
| **Статус** | **FINALIZED — Ready for Execution (`P5.1..P5.7`)** |
| **Цель** | Построить цифровой документооборот в макро-клетке `apps/files` (`DocumentVault`, `OfficeCollab`, `Spreadsheets`, `DocumentTemplates`; PG 19 схема `files`, PHP `^8.6`, Laravel `^13.44`, Packman `0.1.2`, Node `>= 26.13.1` + `libatomic1`, Dual GUC `flexcrm.*` + `vaulter.tenant_id`): 74 таблицы `files.v_*` (`webhooks = false`, 54 активируются в P5 + 20 `v_ai_*` в P7) + 12 host-таблиц; Zero-AGPL S3 CAS (`SeaweedFS`/`Ceph RGW`, startup `If-None-Match: "*"` `412`), `ClamAV >= 1.5.5` (`Vaulter\Media\Contracts\Cas\ContentScanner` -> `Vaulter\Media\Content\ClamAvContentScanner`, `zINSTREAM\0`), `ext-sodium` 4 MiB seekable crypto (`VAULTER-SECRETSTREAM-1\0`), GC retention **`217h`** (`> 168h + 48h`), zero-leak streaming (`stream_grant <= 300s`, Nginx `location ^~ /_internal_files/`); иерархический ACL Limited Access (`inherit_grants = false`) + Closure Table `v_node_ancestors` (`crosses_boundary`) + PG 19 `WAIT FOR LSN` (явный `DENY` `PR-V1` отклонён), `Vaulter\AzGuard\EnumeratingAzGuardPermissionDriver` (`Vaulter\Drive\Contracts\Access\PermissionDriver`) с `FlexCrmSubjectEnumerator`, 402-ФЗ Legal Hold `FlexCrmNodeDeletionGuard` `HTTP 423` на всех 5 путях удаления (вкл. pre-lookup `SELECT set_config(...)` по `$drive->tenant_id` / trusted tenant ref внутри `PurgeDriveStepAction`); Hocuspocus v4 `:1234/:1235` `strict_profile` + 4-векторная live-ревокация `pv` (`4403`/`HTTP 409`); Univer OSS 1.5.2 `:3100/:3101` + переиспользование `PublishCellProjection`/`ReadCellProjection` + CSV CWE-1236; встроенный `@vaulter/editor-pro-docx` CLI + `DocxZipArchiveGuard`; Dual-Track Zero-AGPL шаблонизатор (embedded Typst Apache-2.0 + Node 26 Safe Declarative OOXML AST + hardened LibreOffice `>= 26.2.7` subprocess внутри `files-worker`, атомарный `legal_hold_policy` до `files.render.completed`, бан Gotenberg/WeasyPrint); OpenAPI 3.1 + Wire RPC + 14 MCP-инструментов `vaulter.*`/`office.*`. |
| **Точные зависимости (`PX.Y`)** | `P5.1 ← [P3.8]` → `P5.2 ← [P5.1]` → `P5.3 ← [P5.2]` → `P5.4, P5.5 ← [P5.2, P5.3]`, `P5.6 ← [P5.1, P5.5]` → `P5.7 ← [P5.4, P5.5, P5.6]`. |
| **Затрагиваемые пути** | `apps/files`, `modules/files/{DocumentVault,OfficeCollab,Spreadsheets,DocumentTemplates}`, `docker/{nginx,files,collab-hub,sheets-runtime,sheets-realtime}/`, `contracts/{files,api/v1}`. |
| **Политика параллелизма** | Строго **`parallel = 1`** внутри монорепозитория `flexcrm`; `executor != reviewer` на каждой карточке. |
| **Phase GREEN Auditor** | `codex -s read-only · gpt-6.2-astra · effort=xhigh` or `agy (:ro git archive) · gemini-4-neon-xhigh` *(strictly author-excluded from executors `Hydrogen` & `Sol`)* |

---

## 2. Опорные спецификации и незыблемые инварианты

- **ADRs:** [`decisions/04-dms-vaulter-office.md`](../../decisions/04-dms-vaulter-office.md) (`ADR-027..ADR-034`)
- **DDL & RLS:** [`specs/ddl/04-office-files.md`](../../specs/ddl/04-office-files.md) · [`specs/ddl/00-conventions-and-rls-templates.md`](../../specs/ddl/00-conventions-and-rls-templates.md)
- **Access & ACL:** [`specs/access/03-dms-vaulter-and-entity-acl.md`](../../specs/access/03-dms-vaulter-and-entity-acl.md) · [`specs/access/01-tariff-catalog-and-quotas.md`](../../specs/access/01-tariff-catalog-and-quotas.md) · [`specs/access/04-endpoint-and-mcp-authorization-matrix.md`](../../specs/access/04-endpoint-and-mcp-authorization-matrix.md)
- **Contracts & Flows:** [`specs/contracts/04-office-files-and-templates.md`](../../specs/contracts/04-office-files-and-templates.md) · [`specs/flows/03-crm-tasks-approvals-and-dms.md`](../../specs/flows/03-crm-tasks-approvals-and-dms.md)
- **Safety & Config:** [`specs/safety/02-domain-security-and-ai-invariants.md`](../../specs/safety/02-domain-security-and-ai-invariants.md) (`DS-01`, `DS-13`, `DS-14`) · [`specs/safety/04-anti-decay-ci-and-laravel-runtime.md`](../../specs/safety/04-anti-decay-ci-and-laravel-runtime.md) · [`examples/config/vaulter.php`](../../examples/config/vaulter.php) · [`examples/manifests/apps/files.service.json`](../../examples/manifests/apps/files.service.json)

### Ключевые инварианты фазы
1. **Dual GUC & Zero Vendor Migration Leak (`S21`):** `TenantSqlTransaction` в `apps/files` выставляет в одном CTE **оба** GUC (`flexcrm.company_id` + `vaulter.tenant_id`), `ENABLE + FORCE RLS` под non-superuser `office_files_runtime`/`office_files_worker`, `VAULTER_ID_STRATEGY=uuid7`, `VAULTER_HOST_KEYS=uuid`, `vaulter.modules.webhooks = false`, 3 раздельных конфига (`vaulter.php` строго 11 ключей `rejectUnknownKeys()`).
2. **Binary Custody (`ADR-030`):** Zero-AGPL S3 (`SeaweedFS`/`Ceph RGW`, startup `If-None-Match: "*"` `412`), `ClamAV >= 1.5.5` (`Vaulter\Media\Contracts\Cas\ContentScanner` -> `Vaulter\Media\Content\ClamAvContentScanner`) fail-closed вне TX, 4 MiB seekable `ext-sodium` crypto, `directUrl()` запрещён для шифрованных blob, `stream_grant` `TTL 1..300s`, Nginx `location ^~ /_internal_files/`, **`GC_retention_hours >= 217h`** (`> 168h + 48h`, строгая проверка).
3. **Hierarchical ACL & 402-ФЗ Legal Hold (`ADR-027`, `ADR-028`, `ADR-031`):** `PR-V1` (явный `DENY`) отклонён навсегда → Limited Access `inherit_grants = false` + `v_node_ancestors` (`crosses_boundary`) + PG 19 `WAIT FOR LSN`; `Vaulter\AzGuard\EnumeratingAzGuardPermissionDriver` (`Vaulter\Drive\Contracts\Access\PermissionDriver`) с `FlexCrmSubjectEnumerator`, root `v_node_grants` для 100% эквивалентности `ListAccessibleNodes` и `AccessResolver::can()` / `evaluateMany()`; `FlexCrmNodeDeletionGuard` (`NodeDeletionGuard`) `HTTP 423` на всех 5 путях удаления с pre-lookup `SELECT set_config(...)` по `$drive->tenant_id` / trusted tenant ref внутри `PurgeDriveStepAction` и рангом блокировок `T→D→TreeLock→N→F→R→H`; `StorageGauge` разделяет `storage.active_bytes` и `storage.legal_hold_bytes`.
4. **Live Revocation, Sheets, DOCX & Zero-AGPL Templates (`ADR-029`, `ADR-032`, `ADR-033`):** 4-векторный `pv` (`drive:`, `node:`, `subject:`, `global`) + Redis `vaulter:collab:control` → мгновенный `4403` в Hocuspocus (`:1234`) и Univer (`:3101`) + `HTTP 409` fencing; переиспользование `PublishCellProjection`/`ReadCellProjection` + `409 CF_SHIFT_GATE_CUSTOM_FORMULA` + обязательный CSV CWE-1236; встроенный Node 26 `@vaulter/editor-pro-docx` + `DocxZipArchiveGuard`; Dual-Track embedded Typst + Safe Declarative OOXML AST + hardened LibreOffice `>= 26.2.7` subprocess внутри `files-worker` (`--network none`, `MacroSecurityLevel=4`, без отдельного контейнера `pdf-renderer`; `legal_hold_policy` внутри render-команды для атомарного коммита revision + `doc_legal_holds` до публикации `files.render.completed`); полный запрет AGPL/Pro/Gotenberg/WeasyPrint.

---

## 3. Граф и карточки задач (`P5.1 .. P5.7`)

```mermaid
flowchart LR
    P51["P5.1: Vaulter Core, CAS, Sodium, ClamAV & Streaming"] --> P52["P5.2: Closure ACL, PermissionDriver & 402-FZ Hold"]
    P52 --> P53["P5.3: Collab Hub Hocuspocus & 4-Vector Revoke"]
    P52 --> P54["P5.4: Sheets Univer Sidecars, Projections & CSV"]
    P53 --> P54
    P52 --> P55["P5.5: Editor-Pro DOCX CLI & Zip-Bomb Guard"]
    P53 --> P55
    P51 --> P56["P5.6: Templates Typst, OOXML AST & Hardened LO"]
    P55 --> P56
    P54 --> P57["P5.7: REST v1, Wire, 14 MCP Tools & DMS E2E Gate"]
    P55 --> P57
    P56 --> P57
```

| ID | Карточка задачи | Зависимости (`PX.Y`) | Executor | Independent Reviewer (`executor != reviewer`) |
|---|---|---|---|---|
| `P5.1` | [`P5.1-vaulter-core-cas-sodium-clamav-and-streaming-delivery.md`](./P5.1-vaulter-core-cas-sodium-clamav-and-streaming-delivery.md) | `P3.8` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P5.2` | [`P5.2-vaulter-closure-acl-permission-driver-and-402fz-legal-hold.md`](./P5.2-vaulter-closure-acl-permission-driver-and-402fz-legal-hold.md) | `P5.1` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=xhigh` |
| `P5.3` | [`P5.3-vaulter-collaboration-hocuspocus-and-4vector-revocation.md`](./P5.3-vaulter-collaboration-hocuspocus-and-4vector-revocation.md) | `P5.2` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=xhigh` |
| `P5.4` | [`P5.4-vaulter-sheets-univer-sidecars-projections-and-csv-guard.md`](./P5.4-vaulter-sheets-univer-sidecars-projections-and-csv-guard.md) | `P5.2, P5.3` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P5.5` | [`P5.5-vaulter-editor-pro-docx-cli-and-zip-bomb-guard.md`](./P5.5-vaulter-editor-pro-docx-cli-and-zip-bomb-guard.md) | `P5.2, P5.3` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-high` |
| `P5.6` | [`P5.6-document-templates-typst-ooxml-ast-and-hardened-libreoffice.md`](./P5.6-document-templates-typst-ooxml-ast-and-hardened-libreoffice.md) | `P5.1, P5.5` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P5.7` | [`P5.7-office-files-rest-wire-mcp-and-dms-e2e-gate.md`](./P5.7-office-files-rest-wire-mcp-and-dms-e2e-gate.md) | `P5.4, P5.5, P5.6` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-high` |

---

## 4. Исполняемый выходной гейт фазы (Phase 05 Exit Gate)

```bash
#!/usr/bin/env bash
set -euo pipefail

: "${FLEXCRM_BASE_SHA:?FLEXCRM_BASE_SHA must be set from storage/hybrid/flexcrm/preflight-baseline.json}"
export TEST_RUN_ID="p5gate_$(date +%s)"
OUT_DIR="storage/test-evidence/${TEST_RUN_ID}"
mkdir -p "${OUT_DIR}/contracts-base"

# 1. Verify Zero-AGPL S3 conditional PUT (412), ClamAV >= 1.5.5, Node >= 26.13.1 + libatomic1, sidecars & PG 19 files schema
tools/bin/dev-contour verify --cells=files --json > "${OUT_DIR}/contour.json"
jq -e '.s3_conditional_put_412 == true and .clamav_ok == true and .collab_hub_ready == true and .sheets_runtime_ready == true and .sheets_realtime_ready == true and .editor_pro_cli_ok == true' "${OUT_DIR}/contour.json" >/dev/null

tools/bin/db catalog --target=template --schemas=files --out="${OUT_DIR}/catalog.json"
test -s "${OUT_DIR}/catalog.json"
tools/bin/db verify --catalog="${OUT_DIR}/catalog.json" --target=template --schemas=files --json > "${OUT_DIR}/db-verify.json"
jq -e '.passed == true and .v3_cross_schema_fks == 0 and .v4_rls_violations == 0' "${OUT_DIR}/db-verify.json" >/dev/null

# 2. Run full DMS E2E + security + concurrency suites under non-superuser office_files_runtime / office_files_worker
tools/bin/suite --cells=files \
  --scenarios=vault-custody,dms-closure-acl,legal-hold-423-5paths,collab-4vec-revoke,sheets-projection-csv,editor-pro-docx,doc-templates-dual-track,office-files-mcp-e2e \
  --json > "${OUT_DIR}/suite.json"
jq -e '.failed == 0 and .skipped == 0 and .zero_test_scenarios == 0 and .missing_scenarios == 0' "${OUT_DIR}/suite.json" >/dev/null

# 3. Extract immutable N-1 contracts via P1.7 shared helper (NEVER raw git archive or self-compare!) & verify 14 MCP tools
BASE_CONTRACTS_DIR="$(mktemp -d)"
trap 'rm -rf "${BASE_CONTRACTS_DIR}"' EXIT
tools/bin/extract-contracts-baseline --baseline=storage/hybrid/flexcrm/preflight-baseline.json --out="${BASE_CONTRACTS_DIR}"
tools/bin/contracts compat --base-dir="${BASE_CONTRACTS_DIR}" --cell=files --json > "${OUT_DIR}/contracts.json"
jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0) and (.mcp_boundary_violations == 0) and (.mcp_vaulter_office_count == 14)' "${OUT_DIR}/contracts.json" >/dev/null
tools/bin/gate --cells=files
```

### Definition of Done (DoD)
- Все 7 карточек `P5.1..P5.7` приняты через независимое ревью (`executor != reviewer`, `:ro` sandbox) на неизменяемом `CANDIDATE_SHA` и интегрированы `--ff-only`.
- Подтверждены `ADR-027..ADR-033`, `DS-01`, `DS-13`, `DS-14`, `S12`, `S21`, `V1..V8`, `W1..W12` под `office_files_runtime`/`office_files_worker` с `skipped == 0` и 0 AGPL/Pro зависимостей.
