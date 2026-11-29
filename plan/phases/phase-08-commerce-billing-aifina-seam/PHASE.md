# Phase 08 — Tenant Commerce (`Commerz`), SaaS Billing (`Billium` 152 Production Tables + 8-Group RLS), RU 2026+ Taxes & `AiFina` Export Seam

> **Status:** `FINALIZED — Ready for Swarm Execution` (`P8.1..P8.6`, 6 mechanical task cards).  
> **Roadmap Position:** **Stage 2 (Non-Blocker M1 MVP)** — does not block `Milestone M1` (`P0.1..P7.7` + `FLEXCRM_PROFILE=m1-mvp`); activates commercial billing, tenant B2B commerce, and the `AiFina` GL seam with **zero edits in `apps/crm-core` core modules** (`ADR-066`, Deptrac-enforced).

---

## 1. Phase Metadata

| Parameter | Value |
|---|---|
| **Phase ID** | `Phase 08` (`phase-08-commerce-billing-aifina-seam`) |
| **Objective** | Deliver two physically isolated commerce/billing planes: (1) Tenant DB `acc_<hex>.commerce` (`apps/crm-core/TenantCommerce`: 113 `cmz_*` + 3 RLS host `tcom_*` tables, unidirectional `B2bQuotes -> crm_deals`, `slot='app:tenant_commerce'`, `commerce.*` keys); (2) Control Plane `flexcrm_control.billing` (`apps/control-plane/SaasBilling`: verified **152** production `billium_*` tables [`29` baseline migrations = `151` pre-`PR-2` + `1` `billium_document_delivery` in `PR-2`], `0 public.billium_*`, 8-group PG 19 RLS `ENABLE` without `FORCE` under native `billium.*` GUCs [`58 A + 60 B (59 pre-PR-2 + 1 PR-2 billium_document_delivery) + 5 C + 1 D1 (billium_rating_commitment_term) + 3 D2a (source_scope::jsonb->>'installationRef'/'sellerRef'/'environment') + 2 D2b (RoutingScope::key() 4-field w/ intentOwnerNamespace) + 20 D3 (incl. 3 billium_usage_aggregate_* children) + 3 D4 = 152`], external `FinancialAdmissionToken` `0 < expiresAt - now <= 300`, RU 2026+ 22% VAT / USN 20M / 54-ФЗ FFD 1.2 / UPD 5.03 row 5b, `Tariffler BillableFeed -> usage.fact.v2`, Central `flex1.ru` `Commerz` `ORD-01` with hard ban on `commerz-subscriptions`, `E2E-14` Pre-PSP Refund Freeze against installed `P7.1` `ControLLM reserve_v2`, and `AccountingMapper -> AiFina` 5-category / 10-kind GL seam). |
| **Concrete Input Dependencies** | `P0.7` (`commerz brick/math ^1.0` + `ORD-01`, `billium PR-0..PR-2`, `controllm`), `P3.7` (`Tariffler` + `AzGuard`), `P4.9` (`Crm` contracts), `P5.7` (`Vaulter` + `DocumentTemplates` Typst), **`P7.1`** (installed host `ControLLM` `reserve_v2` required by `P8.5` `E2E-14` refund race) |
| **Parallelism** | `parallel = 1` inside `flexcrm` monorepo; strict **`executor != reviewer`** on every task |
| **Affected Cells / Schemas** | `apps/crm-core` (`modules/crm-core/TenantCommerce`, schema `commerce`), `apps/control-plane` (`modules/control-plane/SaasBilling`, schema `billing`, relay from `entitlements`), `apps/office-files` (Typst render + Vaulter archive via Wire outside TX), `contracts/`, `architecture/manifests/` |
| **Canonical Specs & ADRs** | [DDL-01 Control Plane](../../specs/ddl/01-control-plane.md) · [DDL-06 Commerce](../../specs/ddl/06-ai-commerce-verticals-ops.md) · [Contracts-06](../../specs/contracts/06-ai-mcp-commerce-verticals-ops.md) · [Flow-05 E2E-14/15](../../specs/flows/05-ai-mcp-hitl-rag-and-verticals.md) · [Access-01 Tariffs](../../specs/access/01-tariff-catalog-and-quotas.md) · [Safety-02 DS-07/08](../../specs/safety/02-domain-security-and-ai-invariants.md) · [ADR-061..066](../../decisions/08-billing-commerce-aifina.md) |
| **Phase GREEN Auditor** | `codex -s read-only · gpt-6.2-astra · effort=high` or `agy (:ro git archive) · gemini-4-neon-high` *(strictly author-excluded from executors `Hydrogen` & `Sol`)* |

---

## 2. Release-Blocker Invariants (Zero Exceptions)

1. **Dual `Commerz` Split & Hard Ban on `commerz-subscriptions` in Control Plane (`ADR-064`):**
   - Tenant DB (`acc_<hex>.commerce`, `schema_scope = tenant`): 113 `cmz_*` (`0` `tenant_id`, `brick/math ^1.0`, `StockMode` strictly `'inventory' | 'unlimited'`) + 3 host `tcom_*` tables (`ENABLE + FORCE RLS`, zero-subquery `flexcrm.*` InitPlan); `commerz-subscriptions` allowed here only for tenants' customers; gated by `slot = 'app:tenant_commerce'` (`exemptsSuperAdmin: false`) and unified `commerce.*` keys.
   - Control Plane (`flexcrm_control.billing`, `schema_scope = central`): strictly `core + pricing + promotions + sales` + `ORD-01` (`cmz_cart_placements`, `cmz_order_groups`). **Hard Composer/Deptrac/CI ban on `commerz-subscriptions`** in `apps/control-plane` (allowing `"conflict": {"axiomasoft/commerz-subscriptions": "*"}` while enforcing zero presence in `require`, `require-dev`, `composer.lock`, and `vendor/composer/installed.json`) — all FlexCRM SaaS recurring billing runs strictly via `Billium Schedule`.
2. **Billium 152 Production Tables, Zero `public.billium_*`, 8-Group RLS `ENABLE` Without `FORCE` (`ADR-061`, `FM-28`, `L2-09`, `L2-30`, `L4-35`):**
   - All **152** production `billium_*` tables (`29` baseline migrations = `151` pre-`PR-2` + `1` `billium_document_delivery` in `PR-2`) live in `billing` (`0` objects in `public`, incl. `LockSet.php`, `OnlineDdl.php`, `LedgerPrivileges.php`). `billium_document_legal.id` stays `BIGINT GENERATED ALWAYS AS IDENTITY`.
   - `ENABLE ROW LEVEL SECURITY` **strictly WITHOUT `FORCE`** (allowlisted in `rls-exceptions.json`) using native GUCs **`billium.installation_ref`**, **`billium.seller_ref`**, **`billium.environment`** (**NEVER `app.billium_*`**), partitioned exactly as **`58 A + 60 B (59 pre-PR-2 + 1 PR-2 billium_document_delivery) + 5 C + 1 D1 (billium_rating_commitment_term) + 3 D2a (source_scope::jsonb->>'installationRef'/'sellerRef'/'environment') + 2 D2b (RoutingScope::key() 4-field w/ intentOwnerNamespace) + 20 D3 (incl. 3 billium_usage_aggregate_* children) + 3 D4 = 152`** (with `billium_usage_aggregate_{member,distinct_member,reproducibility_event}` classified in Group D3 parent-FK `EXISTS`). `cp_owner` owns the 152 tables and **28** `SECURITY DEFINER` routines over **21** ledger tables; `cp_runtime`/`cp_worker` have **0 direct DML** on ledger tables (`RuntimeGrants` shared ACL idempotent across `2x` `db grants` on ONE 8-hex guarded DB target).
   - 2 PG connections (`connection` + `outbox.maintenance_connection`), root-only Tx0 `DatabaseOperationRunner::run()`, external `FinancialAdmissionToken` (`0 < expiresAt - now <= 300`) strictly in `FileSecrets` outside PostgreSQL.
3. **RU 2026+ Taxes, Dual Tax Adapters, 54-ФЗ FFD 1.2 & UPD 5.03 (`ADR-062`, `#39`, `#41`, `DS-08`):**
   - Separate `TaxSnapshotPort` + `DocumentTaxSnapshotPort` over pure `ext-bcmath`/`brick/math ^1.0` calculator (0 `float`): **22% VAT** (`2200 bps`, `22/122`, 425-ФЗ from `2026-01-01`), USN 20M freeze + 5%/7% with `76.АВ` deduction, 149-НК software exemption; `ProviderAbsenceVerifier` signed with UTC microseconds; FFD 1.2 `FiscalDriver`; UPD 5.03 (mandatory row 5b) / Act / Proforma via Typst + Vaulter `(seller_ref, environment, upload_key)` binding.
4. **Overage Relay, `E2E-14` Pre-PSP Refund Freeze & `AiFina` AR→GL Boundary (`ADR-063`, `ADR-065`, `DS-07`, `L3-02`, `L3-03`, `L3-36`):**
   - Empty `BillableFeed` batch != zero usage without Ed25519-signed **`metering.usage.window_closed`** carrying `empty_window_proof_digest` (`unit='credit'`, spec `2027-01`).
   - `BilliumPaymentGateway::refund()` reads immutable `paid_at` strictly from `cmz_order_events`, freezes grants in `entitlements.trf_grant_freezes` (`PR-9`, D6 lock order) **before** calling PSP, serializes grant replacement / atomically migrates live holds under the same D6 grant lock, and inserts uniquely keyed durable **54-FZ receipt + UKD intents inside Tx2** alongside `voidGrant` + `issueGrant` (`releaseFreeze` on `Failed`; stay frozen on `Unknown`).
   - `AccountingMapper` emits strictly `billium.accounting.fact.v1` across **5 `AccountingFactCategory` / 10 `AccountingFactKind`** with versioned `sourceFactRef = 'fact:' || kind || ':' || substr(encode(sha256(jcs(version, installation_ref, seller_ref, environment, fact_kind, source_entity_id, posting_seq)), 'hex'), 1, 32)` and daily/quarterly Account 62 reconciliation (`delta === 0`).
5. **Zero IO in `DB::transaction`, `S21`, Laravel `^13.44` (`dont-discover: ["*"]`) & Thin `ServiceProvider <= 80 LOC`.**

---

## 3. Task Breakdown & Concrete DAG (`P8.1 .. P8.6`)

```mermaid
flowchart LR
    P81["P8.1: TenantCommerce (113 cmz_* + 3 tcom_*, B2bQuotes)"] --> P86["P8.6: AccountingMapper -> AiFina (5 Cat/10 Kind) & Contracts"]
    P82["P8.2: Billium 152 Tables (billing), 8-Group RLS & Admission Token"] --> P83["P8.3: RU Tax 22%/USN, 54-FZ FFD 1.2, PSP & UPD 5.03 Typst"]
    P83 --> P84["P8.4: Tariffler BillableFeed -> usage.fact.v2 & Replay Drill"]
    P83 --> P85["P8.5: flex1.ru Storefront ORD-01 & E2E-14 Refund Freeze"]
    P71["P7.1: ControLLM reserve_v2 (Prereq)"] --> P85
    P84 --> P86
    P85 --> P86
```

| Task ID | Mechanical Task Card | Cell(s) | Concrete Deps | Executor | Independent Reviewer (`executor != reviewer`) | Primary Deliverables |
|---|---|---|---|---|---|---|
| **`P8.1`** | [P8.1-tenant-commerce-commerz-b2b-quotes-and-deal-sync.md](./P8.1-tenant-commerce-commerz-b2b-quotes-and-deal-sync.md) | `apps/crm-core` | **`P0.7b, P3.7, P4.9, P5.7`** | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-high` | 113 `commerce.cmz_*` + 3 RLS `tcom_*`, `B2bQuotes -> crm_deals`, `slot='app:tenant_commerce'`, `commerce.*` keys |
| **`P8.2`** | [P8.2-saas-billing-billium-160-tables-rls-and-admission-token.md](./P8.2-saas-billing-billium-160-tables-rls-and-admission-token.md) | `apps/control-plane` | `P3.7, P0.7` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` | **152** production `billing.billium_*` (`58+60+5+1+3+2+20+3`, D1 `commitment_term`, D2a JSONB camelCase, D2b `RoutingScope::key()`), 8-group RLS `ENABLE` w/o `FORCE` (`billium.*` GUCs), `RuntimeGrants`, 2 PG conns, `FinancialAdmissionToken` (`0 < TTL <= 300s`) |
| **`P8.3`** | [P8.3-ru-taxes-22pct-54fz-psp-drivers-and-upd-docs.md](./P8.3-ru-taxes-22pct-54fz-psp-drivers-and-upd-docs.md) | `apps/control-plane`, `apps/office-files` | `P8.2, P5.7` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` | 2 tax adapters (22% VAT / USN 20M / 5%/7% `76.АВ` / 149-НК), `PaymentDriver` (9), `ProviderAbsenceVerifier` (UTC micros), `FiscalDriver` (6, FFD 1.2), UPD 5.03 Typst + Vaulter |
| **`P8.4`** | [P8.4-tariffler-billable-feed-to-billium-usage-and-replay.md](./P8.4-tariffler-billable-feed-to-billium-usage-and-replay.md) | `apps/control-plane` | `P8.2, P8.3` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` | `BillableFeed -> usage.fact.v2` (`unit='credit'`, `2027-01`), Ed25519 `metering.usage.window_closed` (`empty_window_proof_digest`), `Billium Schedule`, live crash-recovery replay drill |
| **`P8.5`** | [P8.5-central-flex1-storefront-ord01-and-pre-psp-refund-freeze.md](./P8.5-central-flex1-storefront-ord01-and-pre-psp-refund-freeze.md) | `apps/control-plane` | **`P8.2, P8.3, P7.1`** | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` | Central `Commerz` (`ORD-01`, **0 `commerz-subscriptions`**), `BilliumPaymentGateway::refund()` `E2E-14` freeze (`trf_grant_freezes`, serialized D6 lock + Tx2 54-FZ/UKD intents), immutable `paid_at`, `PiiCipherPort` |
| **`P8.6`** | [P8.6-accounting-mapper-aifina-export-seam-and-contracts.md](./P8.6-accounting-mapper-aifina-export-seam-and-contracts.md) | `apps/control-plane`, `apps/crm-core`, `contracts/` | `P8.1, P8.4, P8.5` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-high` | `AccountingMapper -> AiFina` (5 categories / 10 kinds, versioned `fact:<kind>:<32-hex>`, `billium.accounting.fact.v1`), `cp_aifina_{export_cursors,reconciliation_runs}` Acc 62 `delta===0`, OpenAPI/Wire/MCP `commerce.*` |

---

## 4. Executable Phase Exit Gate

```bash
set -euo pipefail
OUT="storage/hybrid/flexcrm/P8"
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

php tools/bin/contracts doubles --owner=control-plane
php tools/bin/contracts doubles --owner=crm-core
(cd tools/deptrac && ../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress \
  && ../vendor/bin/deptrac analyse --config-file=modules-control-plane.yaml --no-progress \
  && ../vendor/bin/deptrac analyse --config-file=modules-crm-core.yaml --no-progress)
php tools/tests/static-arch/run.php
for cell in control-plane crm-core; do
  php tools/bin/isolation "${cell}" --out="${OUT}/isolation"
  php tools/tests/isolation-gate.php "${OUT}/isolation/${cell}.json"
done

# ONE 8-hex guarded DB ownership ID for control-plane: db catalog + 2x idempotent db grants + db verify + db matrix (B05)
CP_TEST_RUN_ID="$(php -r 'echo bin2hex(random_bytes(4));')"
FLEXCRM_TEST_RUN_ID="${CP_TEST_RUN_ID}" TEST_RUN_ID="${CP_TEST_RUN_ID}" DB_TEST_OUT="${OUT}/db" tools/bin/db catalog --cell=control-plane --out="${OUT}/db/cp-catalog.json"
test -s "${OUT}/db/cp-catalog.json"
FLEXCRM_TEST_RUN_ID="${CP_TEST_RUN_ID}" TEST_RUN_ID="${CP_TEST_RUN_ID}" DB_TEST_OUT="${OUT}/db" tools/bin/db grants --cell=control-plane --snapshot-out="${OUT}/db/cp-grants-1.json"
FLEXCRM_TEST_RUN_ID="${CP_TEST_RUN_ID}" TEST_RUN_ID="${CP_TEST_RUN_ID}" DB_TEST_OUT="${OUT}/db" tools/bin/db grants --cell=control-plane --snapshot-out="${OUT}/db/cp-grants-2.json"
diff -u "${OUT}/db/cp-grants-1.json" "${OUT}/db/cp-grants-2.json"
FLEXCRM_TEST_RUN_ID="${CP_TEST_RUN_ID}" TEST_RUN_ID="${CP_TEST_RUN_ID}" DB_TEST_OUT="${OUT}/db" tools/bin/db verify --cell=control-plane --catalog="${OUT}/db/cp-catalog.json"
FLEXCRM_TEST_RUN_ID="${CP_TEST_RUN_ID}" TEST_RUN_ID="${CP_TEST_RUN_ID}" tools/bin/db matrix --cell=control-plane

CRM_TEST_RUN_ID="$(php -r 'echo bin2hex(random_bytes(4));')"
FLEXCRM_TEST_RUN_ID="${CRM_TEST_RUN_ID}" TEST_RUN_ID="${CRM_TEST_RUN_ID}" DB_TEST_OUT="${OUT}/db" tools/bin/db catalog --cell=crm-core --out="${OUT}/db/crm-catalog.json"
test -s "${OUT}/db/crm-catalog.json"
FLEXCRM_TEST_RUN_ID="${CRM_TEST_RUN_ID}" TEST_RUN_ID="${CRM_TEST_RUN_ID}" DB_TEST_OUT="${OUT}/db" tools/bin/db verify --cell=crm-core --catalog="${OUT}/db/crm-catalog.json"
tools/bin/suite --cell=control-plane --cell=crm-core --junit-out="${OUT}/junit.xml"
```

### Definition of Done (Phase 08)
- All tasks `P8.1..P8.6` `APPROVED` by independent reviewer (`executor != reviewer`) on immutable `CANDIDATE_SHA` merged via `--ff-only`.
- `skipped == 0`, `0` Deptrac/ShipMonk/PHPStan errors, `oasdiff breaking == 0`, exact **152** production `billing.billium_*` tables (`0` `public.billium_*`), `0` installed/required `commerz-subscriptions` in `apps/control-plane`, `0` edits in `apps/crm-core` core modules, `S21` (`0` vendor migration paths), `E2E-14` + live crash-recovery drill + Account 62 `delta === 0` green.
