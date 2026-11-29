# Phase 09 — Digital Office Wave 1.5 (`Calendar` & RU `Attendance` 144-ФЗ), `VerticalHost` Composition Seam, `vert_construction` & `Proxyma` Egress

> **Status:** `FINALIZED — Ready for Swarm Execution` (`P9.1..P9.7`, 7 mechanical task cards).  
> **Roadmap Position:** **Stage 2 (Wave 1.5 + Reference Industry Vertical)** — extends `apps/crm-core` (`office_ops`) and proves on a live Russian general-contractor vertical (`vert_construction`, **17** physical `cns_*` tables [`16` domain + `cns_subcontractor_access`] + 421/пр + `Proxyma` Joint Claim) that deep industry apps mount cleanly with **zero core pollution** (`ADR-067..074`).

---

## 1. Phase Metadata

| Parameter | Value |
|---|---|
| **Phase ID** | `Phase 09` (`phase-09-office-wave15-and-vertical-construction`) |
| **Objective** | Deliver Wave 1.5 Digital Office (`Calendar`: 16 `office_ops.cal_*`, two-phase DST `RecurrenceEngine`, partial GiST `[)` booking, 156-ФЗ consents, atomic `MeetingPairService`, 3-phase CalDAV; `Attendance`: 16 `office_ops.att_*`, ТК РФ 144-ФЗ `120h/240h` cliff, `StateMachine::fire`, holding-safe `att_absences` GiST WITH `company_id WITH =`, T-13 `auto_closed` = `НН` code 30 w/ `0` payable minutes, unified `geo_ip_control_enabled` + `att_employee_lna_acks`, architectural zero-surveillance), build `VerticalHost` via composition (`VerticalModuleContract` + separate `ExtensionPlugin`, zero runtime DDL / zero `DROP TABLE`, 6 zero-core-pollution CI gates), deploy `vert_construction` (**17** physical `cns_*` [`16` domain + `cns_subcontractor_access`, separate from 4 logical projections], 4-contour command-specific fail-closed `RESTRICTIVE` subcontractor RLS, L2 intercompany mirroring, hardened `L2-24` KS-2 anti-overbilling trigger + CO-safe unique index, KS-3 22% VAT, 421/пр Smeta via `AgentHub` + Univer CF-Safe Worktree + `KnowKit` `ai.ai_catalog_mounts`), and mount governed `Proxyma` (`ai_pxm`, 32 `pxm_*`, `OwnerAuthority` + `SqlConnectionParticipant` invoking narrow `SECURITY DEFINER` `ai_pxm.claim_send_locked_v1(...)` keeping `V6`/`W12` green, client-side UKЭP, `unknown_reconcile`). |
| **Concrete Input Dependencies** | `P0.8` (`proxyma` PHP `<8.7`/Packman `0.1.2`/mTLS), `P4.9` (`crm-core` CRM/Tasks/DynamicProcesses/WakeupDriver), `P5.6` / `P5.7` (`office-files` DocumentTemplates Typst T-13/KS-2/KS-3 + Vaulter/Sheets/LegalHold), `P7.7` (`ai-gateway` MCP/AgentHub/KnowKit/ControLLM) |
| **Parallelism** | `parallel = 1` inside `flexcrm` monorepo; strict **`executor != reviewer`** on every task |
| **Affected Cells / Schemas** | `apps/crm-core` (`office_ops`, `vert_construction`, `org.mod_*`), `apps/ai-gateway` (`ai_pxm`, `ai.ai_catalog_mounts`, `AgentHub`, MCP Hub), `apps/office-files` (`vaulter-sheets`, Typst KS-2/KS-3/T-13, `NodeDeletionGuard`), `apps/comms-social` (`vertical_discussions`), `contracts/`, `architecture/manifests/` |
| **Canonical Specs & ADRs** | [DDL-06 §3–§4](../../specs/ddl/06-ai-commerce-verticals-ops.md) · [Contracts-06 §4–§5](../../specs/contracts/06-ai-mcp-commerce-verticals-ops.md) · [Flow-05 §4 E2E-16](../../specs/flows/05-ai-mcp-hitl-rag-and-verticals.md#4-e2e-16-construction-vertical-e2e-ks-2-anti-overbilling-421пр-smeta--proxyma-egress) · [Access-04](../../specs/access/04-endpoint-and-mcp-authorization-matrix.md) · [Safety-02 #9–#13/#44–#50/DS-09/DS-10](../../specs/safety/02-domain-security-and-ai-invariants.md) · [ADR-067..074](../../decisions/09-verticals-calendar-attendance.md) |
| **Phase GREEN Auditor** | `agy (:ro git archive) · gemini-4-neon-high` or `codex -s read-only · gpt-6.2-astra · effort=high` *(strictly author-excluded from executors `Hydrogen` & `Sol`)* |

---

## 2. Release-Blocker Invariants (Zero Exceptions)

1. **Calendar (`FLEX-2 #9..#13`, `ADR-071`, `ADR-072`):** 16 `office_ops.cal_*` (`ENABLE + FORCE RLS`), two-phase DST `RecurrenceEngine` (`#11`, synthetic UTC + IANA transitions `fold=0`), partial `EXCLUDE USING gist (resource_id WITH =, slot WITH &&) WHERE (status IN ('held','confirmed'))` `[)` (`#9`, `23P01 -> 409` stripped detail), v1 no-recurring resource booking (`#13`), 156-ФЗ `cal_booking_consents`, atomic `MeetingPairService` (`cal_events` locked before `crm_activities` + `pg_try_advisory_xact_lock` + sync `TimelineWriter`), 3-phase zero-I/O-TX CalDAV `sabre/dav 4.7.1+` with JCS echo suppression (`#10`) & `XChaCha20-Poly1305` credentials (`180d/365d`, `#12`).
2. **RU Attendance (`FLEX-2 #44..#50`, `ADR-073`, `ADR-074`, `DS-10`, `L3-38`, `L3-39`, `L4-36`):** 16 `office_ops.att_*` (`ENABLE + FORCE RLS` `#48`), `StateMachine::fire` (`#44`), 144-ФЗ `120h/240h` cliff + seeded 2026 (`#1466`) / 2027 (`#1187`) calendars, 4 schedules, Art. 108/109 pauses, 16h `WakeupDriver` auto-close, 72h grace, **`att_absences` partial `EXCLUDE USING gist (company_id WITH =, user_id WITH =, period WITH &&) WHERE (status = 'approved')`** (`#47`, `C-6` holding dual-employment & anti-oracle fix), T-13 via `P5.6` Typst (`t13-timesheet.typ`) where `auto_closed` appears with `НН` (code 30) and **`0` payable worked minutes** (`unconfirmed_excluded_from_payable_hours: true`, `#49`), absence never creates `att_day_sessions` (`#50`), opt-in `geo_ip_control_enabled` + `att_employee_lna_acks` (`#45`), and **architectural zero-surveillance** (`#46`, CI static linter), gated by `slot = 'app:attendance'`.
3. **`VerticalHost` Composition & 6 Zero-Core-Pollution CI Gates (`ADR-067`):** `VerticalModuleContract` + separate `ExtensionPlugin` (**NEVER `extends ExtensionPlugin`**); pre-created `vert_<slug>` schemas in Golden Template DB using upstream Packman **`ddl_mode: 'schema_set_managed'`** (`0` runtime DDL, `0` `DROP TABLE` incl. uninstall with populated ownership records & data removal requested, `SchemaSet` kebab-case `vert-<slug>`); `slot = 'app:<slug>'` (`exemptsSuperAdmin: false`); `VerticalTombstoneResolver`; 402-ФЗ `HTTP 423 Locked` on `onPurge()`; `ChassisProductLiteralTest` + horizontal Deptrac (`Vertical -> CoreContracts & VerticalHost` ONLY).
4. **`vert_construction` & `Proxyma` (`ADR-068..070`, `DS-09`, `L2-07`, `L2-08`, `L2-24`, `L2-35`, `L3-11`, `L3-25`):** **17** physical `cns_*` tables (`16` domain + `cns_subcontractor_access`, separate from 4 logical projections; command-specific `ENABLE + FORCE RLS`, `0` float, `0` cross-schema FKs), 4-contour fail-closed `RESTRICTIVE` `cns_subcontractor_viewer` RLS (command-specific `FOR SELECT`/`INSERT`/`UPDATE`/`DELETE`, failing closed on NULL/empty `flexcrm.active_role_slug`, explicit `USING (false)` on subcontractor `DELETE`), L2 intercompany dual-projection, `verify_ks_items_headroom()` (`ORDER BY id ASC FOR NO KEY UPDATE`) + `L2-24` immutable `ks_act_id` / ascending-`id` dual-header lock / forward-only KS-2 header FSM / post-signature column allowlist + CO-safe `UNIQUE(company_id, ks_act_id, estimate_item_id, COALESCE(change_order_id, zero_uuid))`, KS-3 + 22% VAT, 421/пр via upgraded `AgentHub` (`bwrap --unshare-all`) + Univer CF-Safe Worktree + `KnowKit` `ai.ai_catalog_mounts`; `ai_pxm` 32 `pxm_*` (`tenant_key = account_id:company_id`, `safety.* = 'mandatory'`, `OwnerAuthority` + `SqlConnectionParticipant` Joint Claim invoking narrow `SECURITY DEFINER` **`ai_pxm.claim_send_locked_v1(...)`** keeping `V6`/`W12` green + `CommitLatch`, SSRF IP pinning, GOST mTLS, client-side UKЭP, `unknown_reconcile` — **0 auto-re-POST**, **NEVER for LLM SSE**); exact **17** Construction MCP tools (`cns.*`, `vert.construction.smeta_ai`, `construction.submit_external_package`).

---

## 3. Task Breakdown & Concrete DAG (`P9.1 .. P9.7`)

```mermaid
flowchart LR
    P91["P9.1: Calendar (16 cal_*, DST RRULE, GIST, MeetingPair, CalDAV)"] --> P97["P9.7: Wave 1.5 & Vertical REST/MCP (12+13+17) & E2E Qualification"]
    P56["P5.6: DocumentTemplates Typst (Prereq)"] --> P92["P9.2: Attendance (16 att_*, 144-FZ, GIST w/ company_id, T-13)"]
    P92 --> P97
    P93["P9.3: VerticalHost Composition Seam & 6 Zero-Pollution Gates"] --> P94["P9.4: vert_construction Core (17 physical cns_*, KS-2/KS-3, Subcon RLS)"]
    P94 --> P95["P9.5: 421/pr Smeta (AgentHub, Univer CF-Safe, Typst, KnowKit)"]
    P94 --> P96["P9.6: Construction Egress (ai_pxm.claim_send_locked_v1, GOST mTLS, UKEP on P7.1 ai_pxm)"]
    P95 --> P96
    P96 --> P97
```

| Task ID | Mechanical Task Card | Cell(s) | Concrete Deps | Executor | Independent Reviewer (`executor != reviewer`) | Primary Deliverables |
|---|---|---|---|---|---|---|
| **`P9.1`** | [P9.1-calendar-dst-rrule-gist-booking-and-meeting-pair.md](./P9.1-calendar-dst-rrule-gist-booking-and-meeting-pair.md) | `apps/crm-core` | `P4.9` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` | 16 `office_ops.cal_*` (`FORCE RLS`), DST `RecurrenceEngine`, GIST `[)` `#9/#13`, 156-ФЗ consents, `MeetingPairService`, 3-phase `sabre/dav` |
| **`P9.2`** | [P9.2-attendance-tk-rf-144fz-gist-absences-and-t13-export.md](./P9.2-attendance-tk-rf-144fz-gist-absences-and-t13-export.md) | `apps/crm-core`, `modules/office-files` | **`P4.9, P5.6`** | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-high` | 16 `office_ops.att_*`, `StateMachine::fire`, 144-ФЗ `120h/240h`, GIST w/ `company_id`, T-13 `t13-timesheet.typ` (`auto_closed`=`НН`/0 min), `geo_ip_control_enabled` + `att_employee_lna_acks`, zero-surveillance `#46`, `app:attendance` |
| **`P9.3`** | [P9.3-vertical-host-composition-seam-and-zero-pollution-gates.md](./P9.3-vertical-host-composition-seam-and-zero-pollution-gates.md) | `apps/crm-core` | `P4.9, P5.7, P7.7` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` | Composition `VerticalModuleContract` + `ExtensionPlugin`, upstream `ddl_mode: 'schema_set_managed'`, `app:<slug>`, `VerticalTombstoneResolver`, `423` purge, 6 CI gates |
| **`P9.4`** | [P9.4-vert-construction-core-16-tables-ks2-ks3-and-rls.md](./P9.4-vert-construction-core-16-tables-ks2-ks3-and-rls.md) | `modules/verticals/Construction`, `apps/crm-core` | `P9.3` | `codex · gpt-6.2-sol · effort=xhigh` | `agy (:ro git archive) · gemini-4-neon-xhigh` | **17** physical `vert_construction.cns_*` (`16` domain + `cns_subcontractor_access`), fail-closed command-specific `RESTRICTIVE` subcon RLS, L2 intercompany, `verify_ks_items_headroom()` + `L2-24` triggers + CO-safe UQ, KS-3 22% VAT, Vaulter/Chatom |
| **`P9.5`** | [P9.5-vert-construction-421pr-smeta-agenthub-and-univer.md](./P9.5-vert-construction-421pr-smeta-agenthub-and-univer.md) | `Construction`, `apps/ai-gateway`, `apps/office-files` | `P9.4, P7.7` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` | 421/пр BIM/RIM via `AgentHub` (`bwrap`, 22% VAT, 7-dec), Univer CF-Safe Worktree, Typst KS-2/KS-3, `KnowKit` `ai.ai_catalog_mounts` |
| **`P9.6`** | [P9.6-proxyma-external-egress-joint-claim-and-ukep-submit.md](./P9.6-proxyma-external-egress-joint-claim-and-ukep-submit.md) | `apps/ai-gateway`, `Construction` | `P7.1, P9.4, P9.5, P0.8` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` | Additive `ai_pxm.claim_send_locked_v1` (`V6`/`W12` green) + `CommitLatch`, GOST mTLS, client UKЭP, `unknown_reconcile` built on `P7.1`'s installed `ai_pxm` schema |
| **`P9.7`** | [P9.7-wave15-vertical-rest-mcp-and-e2e-qualification.md](./P9.7-wave15-vertical-rest-mcp-and-e2e-qualification.md) | `apps/crm-core`, `apps/ai-gateway`, `contracts/` | `P9.1, P9.2, P9.6` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-high` | OpenAPI 3.1 + 12 `cal.*` + 13 `att.*` + exact **17** `construction.*` MCP tools (`cns.*`, `vert.construction.smeta_ai`, `construction.submit_external_package`), slot toggle E2E, GIST & KS-2 races, 0 core-pollution CI check |

---

## 4. Executable Phase Exit Gate

```bash
set -euo pipefail
OUT="storage/hybrid/flexcrm/P9"
mkdir -p "${OUT}"/{db,isolation}

php tools/bin/fetch-private --check
php tools/bin/workspace check
php tools/bin/contracts check
php tools/bin/contracts export --check

BASE_CONTRACTS_DIR="$(mktemp -d)"
trap 'rm -rf "${BASE_CONTRACTS_DIR}"' EXIT
tools/bin/extract-contracts-baseline --baseline=storage/hybrid/flexcrm/preflight-baseline.json --out="${BASE_CONTRACTS_DIR}"
php tools/bin/contracts compat --base-dir="${BASE_CONTRACTS_DIR}" --out="${OUT}/contracts-compat.json"
jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0)' "${OUT}/contracts-compat.json"

(cd tools/deptrac && ../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress \
  && ../vendor/bin/deptrac analyse --config-file=modules-crm-core.yaml --no-progress \
  && ../vendor/bin/deptrac analyse --config-file=modules-ai-gateway.yaml --no-progress)
php tools/tests/static-arch/run.php
for cell in crm-core ai-gateway office-files; do
  php tools/bin/isolation "${cell}" --out="${OUT}/isolation"
  php tools/tests/isolation-gate.php "${OUT}/isolation/${cell}.json"
done

CRM_TEST_RUN_ID="$(php -r 'echo bin2hex(random_bytes(4));')"
FLEXCRM_TEST_RUN_ID="${CRM_TEST_RUN_ID}" TEST_RUN_ID="${CRM_TEST_RUN_ID}" DB_TEST_OUT="${OUT}/db" tools/bin/db catalog --cell=crm-core --out="${OUT}/db/crm-catalog.json"
test -s "${OUT}/db/crm-catalog.json"
FLEXCRM_TEST_RUN_ID="${CRM_TEST_RUN_ID}" TEST_RUN_ID="${CRM_TEST_RUN_ID}" DB_TEST_OUT="${OUT}/db" tools/bin/db verify --cell=crm-core --catalog="${OUT}/db/crm-catalog.json"
FLEXCRM_TEST_RUN_ID="${CRM_TEST_RUN_ID}" TEST_RUN_ID="${CRM_TEST_RUN_ID}" tools/bin/db matrix --cell=crm-core

AI_TEST_RUN_ID="$(php -r 'echo bin2hex(random_bytes(4));')"
FLEXCRM_TEST_RUN_ID="${AI_TEST_RUN_ID}" TEST_RUN_ID="${AI_TEST_RUN_ID}" DB_TEST_OUT="${OUT}/db" tools/bin/db catalog --cell=ai-gateway --out="${OUT}/db/ai-catalog.json"
test -s "${OUT}/db/ai-catalog.json"
FLEXCRM_TEST_RUN_ID="${AI_TEST_RUN_ID}" TEST_RUN_ID="${AI_TEST_RUN_ID}" DB_TEST_OUT="${OUT}/db" tools/bin/db verify --cell=ai-gateway --catalog="${OUT}/db/ai-catalog.json"
tools/bin/suite --cell=crm-core --cell=ai-gateway --junit-out="${OUT}/junit.xml"
```

### Definition of Done (Phase 09)
- All tasks `P9.1..P9.7` `APPROVED` by independent reviewer (`executor != reviewer`) on immutable `CANDIDATE_SHA` merged via `--ff-only`.
- `skipped == 0`, `0` core pollution (`ChassisProductLiteralTest` + `ZeroSurveillanceStaticLintTest`), `0` Deptrac/PHPStan errors, `oasdiff breaking == 0`, GIST races + 50-conn KS-2 race + 421/пр golden vectors + `Proxyma` SSRF/`unknown_reconcile` green.
