# Architecture Decision Records — Billing, RU Tax, Commerce & AiFina GL Seam (`ADR-061` .. `ADR-066`)

> **Scope:** `apps/control-plane` (`entitlements`, `ai_metering`, `billing` in `flexcrm_control`), `apps/crm-core/TenantCommerce` (`commerce` in tenant DB `acc_<hex>`), and the outbound `AiFina` General Ledger export boundary.
> **Related Specs:** [05-monetization-tariffs-billing-commerce-aifina.md](../domains/05-monetization-tariffs-billing-commerce-aifina.md) · [03-ACCESS-TARIFFS-AND-ROLES.md](../03-ACCESS-TARIFFS-AND-ROLES.md) · [02-DATA-AND-TENANCY-TOPOLOGY.md](../02-DATA-AND-TENANCY-TOPOLOGY.md) · [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) · [Phase 03](../phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md) · [Phase 08](../phases/phase-08-commerce-billing-aifina-seam/PHASE.md) · [AI/MCP ADRs](./07-ai-mcp-rag-egress.md)

## Decision Index

| ADR | Decision Summary | Primary Cell / Plane | Target Phases |
|---|---|---|---|
| [ADR-061](#adr-061-standalone-billium-in-control-plane-schema-billing-with-native-rls-and-external-admission-token) | `standalone-billium` in Control Plane schema `billing` (**152 production `billium_*` tables** = `151 pre-PR-2 + 1 PR-2`, `ENABLE` **without `FORCE`** RLS under native `billium.*` GUCs, `PR-0` incl. `LedgerPrivileges.php`, external `FinancialAdmissionToken` `0 < expiresAt - now <= 300` via `FileSecrets`) | `apps/control-plane` | `P0.7`, `P8.2` |
| [ADR-062](#adr-062-ru-statutory-billing-2026-vat-22-usn-20m-freeze-ffd-12-upd-503-and-two-tax-adapters) | RU Statutory Billing 2026+ (22% VAT 425-ФЗ, USN 20M freeze + 5%/7% `76.АВ`, 149-НК registry exemption, 2 separate tax adapters, FFD 1.2 54-ФЗ w/ per-line `taxPoint` refund snapshots, UPD 5.03 row 5b, `ProviderAbsenceVerifier` UTC micros) | `apps/control-plane` | `P0.7`, `P8.2`, `P8.4` |
| [ADR-063](#adr-063-tariffler-billablefeed-to-billium-usagefactv2-and-e2e-14-pre-psp-refund-freeze) | `Tariffler BillableFeed → Billium usage.fact.v2` (`unit='credit'`, Ed25519 `metering.usage.window_closed`, `Billium Schedule`) & `E2E-14` Pre-PSP Refund Freeze (`PR-9`, serialized D6 grant lock + atomic Tx2 54-FZ/UKD intents) | `apps/control-plane` | `P0.1`, `P0.7`, `P8.3`, `P8.4` |
| [ADR-064](#adr-064-dual-commerz-topology-central-storefront-vs-tenant-b2b-commerce) | Dual `Commerz` Topology (`brick/math ^1.0`): Central `flex1.ru` Storefront (`ORD-01` replacing `UNIQUE(cart_id)` with `UNIQUE(cart_id, placement_id)`, hard ban on `commerz-subscriptions`) vs Tenant `commerce` B2B Quotes (`schema_scope=tenant`, `tcom_company_stores`, `tcom_order_fx_snapshots`) | `apps/control-plane`, `apps/crm-core` | `P0.7`, `P8.1`, `P8.2` |
| [ADR-065](#adr-065-clean-accountingmapper-to-aifina-gl-boundary-and-account-62-reconciliation) | Clean `AccountingMapper → AiFina` Boundary (5 `AccountingFactCategory` / 10 `AccountingFactKind`, frozen JCS+SHA-256 `sourceFactRef`, `billium.accounting.fact.v1`, `billing.cp_aifina_export_cursors`) | `apps/control-plane` | `P8.5`, `P8.6` |
| [ADR-066](#adr-066-staged-non-blocker-m1-to-m2-monetization-rollout) | Staged Non-Blocker M1→M2 Monetization Rollout (`P0.7a` M1 co-install vs `P0.7b` Stage 2; `Phase 03` Tariff Core → `Phase 08` Billing/Commerce with **zero edits** in `apps/crm-core`) | `apps/control-plane`, `apps/crm-core`, `apps/ai-gateway` | `P3.1`..`P3.7`, `P7.7`, `P8.1`..`P8.6` |

```mermaid
flowchart LR
    Crm["apps/crm-core (Zero Billing Imports)"] -->|"Signed EntitlementSnapshot + Class C acc_quota_counters"| Ent["flexcrm_control.entitlements (37 trf_* + trf_grant_freezes)"]
    Crm -->|"Tenant B2B (schema_scope=tenant)"| TCom["acc_hex.commerce (113 cmz_* + tcom_*)"]
    Ai["apps/ai-gateway"] -->|"Wire v2 CAS"| Cllm["flexcrm_control.ai_metering (cllm_*)"]
    Cllm --> Ent
    Ent -->|"Ed25519 metering.usage.window_closed -> BillableFeedRelay"| Bill["flexcrm_control.billing (152 prod billium_* + Central cmz_* w/o subscriptions)"]
    Bill -->|"FileSecrets FinancialAdmissionToken (0 < ttl <= 300s)"| Ext["RU PSP / FFD 1.2 KKT / UPD 5.03 EDO"]
    Bill -->|"billium.accounting.fact.v1 (5 categories / 10 kinds)"| GL["AiFina General Ledger (Acct 62 Recon delta=0)"]
```

---

## ADR-061: `standalone-billium` in Control Plane Schema `billing` With Native RLS and External Admission Token

#### Status
Accepted (Frozen for `Phase 00` / `Phase 08`)

#### Context
FlexCRM needs a double-entry Accounts Receivable (AR) subledger handling Russian SaaS subscriptions, PSP payments, 54-ФЗ fiscal receipts, legal documents, and refunds with deterministic concurrency and zero split-brain between staging/PITR clones and live payment processors. Source-code verification of `axiomasoft/billium` exposed three non-obvious real-code facts (`L2-09`, `L2-30`): (1) its 8 production schema sets contain **29 baseline migrations and 151 distinct `billium_*` tables pre-`PR-2` + 1 (`billium_document_delivery` added in `PR-2`) = 152 production `billium_*` tables** (superseding the earlier `160` / `31` estimate), with hardcoded `public.billium_*` references across migrations plus `LockSet.php`, `OnlineDdl.php`, and `LedgerPrivileges.php`; (2) `LedgerPrivileges.php` enforces ledger integrity via **28** `SECURITY DEFINER` routines owned by the migrator role over **21** protected ledger tables, which breaks if `FORCE ROW LEVEL SECURITY` is enabled; and (3) `RlsSessionContext::apply()` sets `billium.*` GUCs (never `app.billium_*`), while three usage child tables (`billium_usage_aggregate_member`, `billium_usage_distinct_member`, `billium_usage_reproducibility_event`) lack `seller_ref`/`environment` and MUST be isolated via Group D3 parent-FK `EXISTS`.

#### Decision
1. **Deployment Topology (`standalone-billium` in `flexcrm_control.billing`):**
   - Run `axiomasoft/billium` as `standalone-billium` inside `apps/control-plane` targeting dedicated PG 19 schema `billing` (zero `public.*` tables in `flexcrm_control`), preserving the internal `/billium/v1/*` contract seam for future `remote-billium` extraction.
   - Preserve `billium_document_legal.id` as `BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY` (never convert to UUID). Enforce root-only `DatabaseOperationRunner::run()` (`DB::transactionLevel() === 0`; zero nested transactions or I/O inside DB TX).
2. **Mandatory Upstream `Billium PR-0` (`P0.7`):**
   - Parameterize schema placement (`billing`) across all **29 baseline production migrations** (+ `PR-2` migration), `LockSet.php:133,137`, `OnlineDdl.php:48,60,99` (`$withinTransaction = false` for `CREATE INDEX CONCURRENTLY`), AND **`LedgerPrivileges.php:25,28,29,69,70,75,76,100`** (8 hardcoded `'public'` schema references).
3. **`ENABLE ROW LEVEL SECURITY` Strictly WITHOUT `FORCE` Under Native `billium.*` GUCs (152 Production Tables, `L2-09`, `L2-30`):**
   - Table & routine owner `cp_owner` / `cp_migrator` owns all **152 production `billium_*` tables** (`151` pre-`PR-2` + `1` `billium_document_delivery` in `PR-2`) and the **28** `SECURITY DEFINER` `LedgerPrivileges::ROUTINES` (revoking `EXECUTE` on 17 `PRIVATE_ROUTINES`).
   - Non-superuser `cp_runtime` / `cp_worker` (`NOBYPASSRLS`) receives **zero** direct `INSERT`/`UPDATE`/`DELETE`/`TRUNCATE` grants on the 21 protected ledger tables (only `SELECT` + `EXECUTE` on the 28 routines) and is strictly governed by RLS.
   - Enabling `FORCE ROW LEVEL SECURITY` is **FORBIDDEN** on `billium_*` because it would trap the table-owning `SECURITY DEFINER` ledger routines and break atomic posting.
   - Host defines **8-group RLS policies** summing to **exactly 152 production vendor tables** (**pre-`PR-2`: `151` = `58 A + 59 B + 5 C + 1 D1 + 3 D2a + 2 D2b + 20 D3 + 3 D4`**; **post-`PR-2`: `152` = `58 A + 60 B (59 pre-PR-2 + 1 PR-2 billium_document_delivery) + 5 C + 1 D1 (billium_rating_commitment_term) + 3 D2a + 2 D2b + 20 D3 (incl. 3 billium_usage_aggregate_* children) + 3 D4 = 152`**), reading strictly the native GUCs set by `Billium\Core\Database\RlsSessionContext::apply()`: `NULLIF(pg_catalog.current_setting('billium.installation_ref', true), '')`, `billium.seller_ref`, and `billium.environment` (NEVER `app.billium_*`!):
     - **Group A (58 + 2 host cursors/recon):** `installation_ref + seller_ref + environment` (`billium_invoice*`, `billium_obligation`, `billium_payment*`, `billium_fiscal_*`, root `billium_execution_*`).
     - **Group B (60 post-`PR-2` [`59` pre-`PR-2` + `1` `PR-2` `billium_document_delivery`] + `cp_tax_seller_profiles`):** `seller_ref + environment` ONLY (11 `billium_document_*` incl. `billium_document_delivery` from `PR-2`, 14 `billium_collection_*`, `billium_outbox_event` + 4 platform, rating tables, schedule tables, 1 ledger, and the **10** of 13 `billium_usage_*` tables carrying `seller_ref`/`environment` — **no `installation_ref` column**).
     - **Group C (5):** `installation_ref` ONLY (`billium_financial_session`, `billium_installation_state`, `billium_module_*`, `billium_feed_observation_command`).
     - **Group D1 (1):** `seller_ref` ONLY — **`billium_rating_commitment_term`** (the sole production table carrying `seller_ref` without `environment` or `installation_ref`).
     - **Group D2a (3):** column **`source_scope text`** (JSON-encoded `text`, **NOT** `jsonb`!) — exact live RLS predicate casts explicitly: `(source_scope::jsonb->>'installationRef') = current_setting('billium.installation_ref', true)`, `(source_scope::jsonb->>'sellerRef') = current_setting('billium.seller_ref', true)`, and `(source_scope::jsonb->>'environment') = current_setting('billium.environment', true)`.
     - **Group D2b (2):** real column **`scope_key`** (`billium_authority_route`, `billium_intent_binding`) — 4-field canonical JCS digest via **`RoutingScope::key()` = `(new Codec)->digest(['installationRef','environment','sellerRef','intentOwnerNamespace'])`**, bound to the authorized **`billium.intent_owner_namespace`** GUC / allowlist.
     - **Group D3 (20):** parent-FK `EXISTS(...)` — already including the **3** snapshot child tables **`billium_usage_aggregate_member`, `billium_usage_distinct_member`, and `billium_usage_reproducibility_event`** (scoped via `snapshot_id -> billium_usage_aggregate_snapshot`, `L2-09`).
     - **Group D4 (3):** global control-plane (`SELECT`-only for `cp_runtime`: `billium_event_contract`, `billium_money_commit_log`, `billium_outbox_watermark`).
4. **External `FinancialAdmissionToken` (`0 < expiresAt - now <= 300`, `L4-35`) via `FileSecrets`:**
   - Mount short-lived `FinancialAdmissionToken` enforcing strict **`0 < expiresAt - now <= 300`** (rejecting expired/past timestamps as well as TTL `> 300s`, rotated every `120s`) strictly outside PostgreSQL via `FileSecrets` (Kubernetes tmpfs secret / Vault agent). Any PITR restore or staging DB clone lacks matching `(deploymentGeneration, attachmentGeneration, authorityEpoch)`, deterministically blocking all 9 `PaymentDriver` and 6 `FiscalDriver` side effects (verified by `FinancialAdmissionTokenPitrTest` inside `P8.2` gate).

#### Real-Code Verification / Constraints
- Verified in `~/projects/packages/billium` (full comma-split SQL parsing of all 29 production migrations): PHP `^8.6`, `brick/math ^1.0`, `brick/money ^0.15`; **29 baseline production migration files and 151 distinct `CREATE TABLE public.billium_*` targets pre-`PR-2`** (`58 A + 59 B + 5 C + 1 D1 + 3 D2a + 2 D2b + 20 D3 + 3 D4 = 151`) **+ 1 (`billium_document_delivery` in Group B in `PR-2`) = 152 production `billium_*` tables** (**`58 A + 60 B (59 pre-PR-2 + 1 PR-2) + 5 C + 1 D1 (billium_rating_commitment_term) + 3 D2a (text JSON source_scope::jsonb) + 2 D2b (scope_key 4-field JCS RoutingScope::key() + billium.intent_owner_namespace) + 20 D3 (incl. 3 billium_usage_aggregate_* children) + 3 D4 = 152`**); `LedgerPrivileges.php` protects 21 ledger tables via 28 `ROUTINES` + 17 `PRIVATE_ROUTINES` and hardcodes `'public'` on 8 lines; `RlsSessionContext.php:38-42` sets `billium.installation_ref`, `billium.seller_ref`, `billium.environment`.
- Verified `Core/Data/Runtime/FinancialAdmissionToken.php` fields: `(installationRef, ownerSessionRef, deploymentGeneration, attachmentGeneration, authorityEpoch, permittedModes, processRef, expiresAt, nonce)` (no `environment` or `issued_at` properties).
- Blocking CI `Gate 2` verifies `ENABLE` without `FORCE` on all **152** production `billium_*`, 0 `public.billium_*`, 0 `installation_ref` predicates on Group B (`60`), exact `(source_scope::jsonb->>...)` casts on Group D2a (`3`), `RoutingScope::key()` + `billium.intent_owner_namespace` binding on Group D2b (`2`), valid Group D3 `EXISTS(...)` on the 3 usage child tables, and `FinancialAdmissionTokenPitrTest` (`0 < expiresAt - now <= 300` + PITR `authorityEpoch` mismatch blocking PSP/KKT).

#### Rejected Alternatives
- **Applying `FORCE ROW LEVEL SECURITY` to `billium_*`:** Breaks the 28 `SECURITY DEFINER` `LedgerPrivileges` routines owned by the table owner.
- **Deploying `billium_*` in `public` Schema:** Violates FlexCRM's zero-`public`-tables invariant in `flexcrm_control` and blocks clean schema ownership/grants.
- **Storing Live PSP/KKT Admission State Inside PostgreSQL:** Allows a PITR restore or staging clone to replay live charges/receipts against real payment providers.

#### Affected Cells & Phases
- **Cells:** `apps/control-plane` (`SaasBilling` / schema `billing`).
- **Phases & Tasks:** `Phase 00` (`P0.7`), `Phase 08` (`P8.2`, `P8.6`).

---

## ADR-062: RU Statutory Billing 2026+ (VAT 22%, USN 20M Freeze, FFD 1.2, UPD 5.03, and Two Tax Adapters)

#### Status
Accepted (Frozen for `Phase 00` / `Phase 08`)

#### Context
Starting `2026-01-01`, Russian SaaS billing operates under major statutory changes: base VAT increased from 20% to **22%** (425-ФЗ), USN VAT exemption threshold is frozen at **20M RUB** for 2026–2029 (228-ФЗ) with special **5% / 7%** regimes allowing `76.АВ` advance deductions, electronic TORG-12/Acts are replaced by **UPD 5.03** with mandatory **row 5b** from `2026-04-01` (ПП РФ № 26), and FFD 1.05/1.1 is abolished `2027-09-01` leaving **FFD 1.2** sole valid format. In addition, Billium's real PHP codebase exposes two distinct, signature-incompatible tax ports (`TaxSnapshotPort` vs `DocumentTaxSnapshotPort`).

#### Decision
1. **Versioned Seller Tax Profiles (`billing.cp_tax_seller_profiles`, RLS Group B):**
   - Track per-seller statutory regime with PG `EXCLUDE USING gist (seller_ref WITH =, environment WITH =, valid_period WITH &&)`: `inn` (10/12 digits), `kpp`, `ogrn_or_ogrnip`, `ogrnip_issued_date` (mandatory for IP in 2026 UPD), `tax_system ('osno'|'usn_6'|'usn_15')`, `vat_regime ('standard_22'|'usn_exempt'|'usn_vat_5'|'usn_vat_7')`, `software_registry_exempt`, `special_vat_start_quarter`, `fiscalize_b2b_sbp DEFAULT true`.
2. **2026–2027 RU Tax Matrix (Zero Float, `ext-bcmath` / `brick/math ^1.0`):**
   - **OSNO (`standard_22`):** `22%` (`2200 bps` / `22/122`, 425-ФЗ), FFD 1.2 tag `1199 = 11 / 12`, UPD 5.03 Status 1 + row 5b. `2025→2026` transition per ФНС `СД-4-3/11802@` & `АБ-4-20/11248@` supports Variant A (`+2%` pure-VAT surcharge after `2026-01-01`) and Variant B (fixed gross `22/122`, deterministic monthly kopek rounding with closing month-12 adjustment). **Mixed-Rate Refund Rule (`L3-37`):** Refund receipts (`1054 = 2`) and UKD MUST reference the **original fiscal line and its stored per-line `taxPoint` / VAT snapshot** — NEVER inferring `1199` from calendar year alone (qualified with 2026 refund test vectors covering a 2025 standard-rate `20%` `1199=1` line, reduced-rate line, exempt `1199=6` line, and mixed-rate partial refund).
   - **Software Registry Exemption (`пп. 26 п. 2 ст. 149 НК РФ`):** `Без НДС`, `1199 = 6`, UPD Status 2 / Act.
   - **USN 20M Freeze (2026–2029, 228-ФЗ) & Special 5%/7%:** `<= 20M RUB` → `usn_exempt` (`Без НДС`, `1199 = 6`). `> 20M..272.5M` (2026) / `288.25M` (2027) → `usn_vat_5` (`5%` / `5/105`, `1199 = 7 / 9`, next-month start, 12-qtr lock w/ 4-qtr 2026 opt-out). `> 272.5M..490.5M` (2026) / `518.85M` (2027) → `usn_vat_7` (`7%` / `7/107`, `1199 = 8 / 10`; breach switches to `22%` from **1st of current month**). Both `5%` and `7%` permit advance VAT `76.АВ` deduction upon shipment/offset.
3. **Two Separate Tax Adapters:**
   - Implement two distinct host adapters — `RuBillingTaxSnapshotAdapter implements TaxSnapshotPort` (2 methods, invoice/line calculation) and `RuDocumentTaxSnapshotAdapter implements DocumentTaxSnapshotPort` (1 method, immutable UPD/Act legal snapshot) — both delegating to one pure, deterministic `RuVatCalculator` (`ext-bcmath`, `ROUND_HALF_UP`).
4. **FFD 1.2 (54-ФЗ) & UPD 5.03 (`Billium PR-2`):**
   - Mandate **FFD 1.2 only** (`1209 = 4`; tag `1234` date-gated per Приказ ФНС `ЕД-1-20/658@`): B2B bank wire exempt; B2B corporate card, B2B SBP (default on), and B2C run 3-stage fiscalization — Stage 1 payment (`1054=1`, `1214=1` prepay / `3` advance, `1212=10`), Stage 2 close (`1214=4`, `1212=4` service / `9` IP, `1215` advance offset; monthly aggregate receipt strictly B2C-only, forbidden for B2B), Stage 3 refund (`1054=2`).
   - Upstream **`Billium PR-2`** (`P0.7`) extends `DocumentType` enum (`Invoice`, `CreditNote`, `Correction`) with **`Act`** and **`UniversalTransfer`** (UPD 5.03 with mandatory row 5b) and updates `billium_document_legal` `CHECK` constraint + `billium_document_delivery`.
5. **`ProviderAbsenceVerifier` UTC Microsecond Precision:**
   - All `Unknown` PSP/KKT/EDO reconciliation calls through `ProviderAbsenceVerifier` (1 method) enforce strict **UTC microsecond** boundaries (`timestamptz(6)` / integer UTC micros) in `AbsenceCertificate` lookup windows, preventing MSK (`UTC+3`) midnight boundary truncation and premature retry/double-charge.

#### Real-Code Verification / Constraints
- Verified in `~/projects/packages/billium`: `TaxSnapshotPort` (2 methods) and `DocumentTaxSnapshotPort` (1 method) have incompatible method signatures; `Documents/Enums/DocumentType.php` currently contains only `Invoice`, `CreditNote`, `Correction`; `PaymentDriver` (9 methods), `FiscalDriver` (6 methods), and `ProviderAbsenceVerifier` (1 method) confirmed verbatim.
- Blocking CI `Gate 6` verifies golden `2025→2026` Variant A/B kopek math, USN `5%`/`7%` boundary transitions, FFD 1.2 tag mapping, and UTC microsecond `AbsenceCertificate` boundaries.

#### Rejected Alternatives
- **Single Adapter Implementing Both `TaxSnapshotPort` and `DocumentTaxSnapshotPort`:** Fails PHP signature compatibility / violates interface segregation.
- **Supporting Legacy FFD 1.05/1.1 or TORG-12 Electronic XML:** Deprecated/abolished under 2026–2027 FNS mandates.
- **Naive Local-Time Reconciliation Windows in `ProviderAbsenceVerifier`:** Causes 3-hour blind spots across UTC/MSK transitions, risking duplicate PSP captures or premature refund-freeze releases.

#### Affected Cells & Phases
- **Cells:** `apps/control-plane` (`SaasBilling` / `billing`).
- **Phases & Tasks:** `Phase 00` (`P0.7`), `Phase 08` (`P8.2`, `P8.4`, `P8.6`).

---

## ADR-063: `Tariffler BillableFeed` to `Billium usage.fact.v2` and `E2E-14` Pre-PSP Refund Freeze

#### Status
Accepted (Frozen for `Phase 00` / `Phase 08`)

#### Context
Two high-severity financial failure modes arise at the boundary between `Tariffler` (entitlements/grants) and `Billium` (AR invoicing/refunds): (1) **Empty-Batch Billing Illusion** — if `BillableFeedRelay` treats an empty poll of `Tariffler`'s usage feed as zero overage during a lag or crash, Billium prematurely closes the billing period with 0 RUB billed; and (2) **E2E-14 Partial-Refund Race** — `Tariffler::GrantLedger::voidGrant()` expires 100% of `QuotaStore::free($grant)`, so issuing a partial PSP refund without pre-freezing the refunded slice lets concurrent AI calls spend the grant mid-refund OR voids the customer's remaining paid balance.

#### Decision
1. **`Tariffler BillableFeed → Billium usage.fact.v2` (`unit='credit'`, `Billium Schedule`, `L3-36`):**
   - `ControLLM` settles AI usage against `Tariffler` (`D6` total physical lock order, `PR-3` multi-pool spillover, `PR-4` sublimits, `PR-7` split-phase).
   - After a `15m` completeness grace verifying `open_dispatching_count = 0`, `Tariffler` emits the canonical **Ed25519-signed `metering.usage.window_closed`** event carrying either `facts_merkle_digest` (non-empty window) OR `empty_window_proof_digest` (proven empty window). An empty `BillableFeed` batch without a verified signed `empty_window_proof_digest` is **never** accepted as zero usage.
   - `BillableFeedRelay` subscribes to `metering.usage.window_closed`, records the verified window in `billium_feed_observation_command` (RLS Group C), and ingests billable overages into `Billium` **`usage.fact.v2`** (`unit='credit'`, spec `2027-01` registered in public `billium/packages/contracts` [`SpecRevision.php` & `Codec.php`] preserving BOTH `2026-10` AND `2026-12` via **`Billium PR-1`** in `P0.7`, `L1-35`).
   - **`Billium Schedule`** is the sole SaaS recurring billing and scheduled-downgrade engine (voluntary downgrades schedule at `current_period_end`, eliminating mid-cycle negative invoices/UKD). Invoices observe a `24h` draft grace for late `reconciled_overdraft`: post-UPD adjustments `<= 500 RUB` on active subscriptions roll forward; `> 500 RUB` or closed subscriptions issue a **UKD** (Универсальный корректировочный документ).
2. **`E2E-14` Pre-PSP Refund Freeze (`Tariffler PR-9`, Serialized Grant Lock `L3-02` & Tx2 Fiscal Intents `L3-03`):**
   - `BilliumPaymentGateway::refund()` reads immutable `paid_at` strictly from `cmz_order_events` (`payment_state_changed -> paid`, never mutable `orders.status`).
   - **Strictly BEFORE** calling the external PSP (outside DB TX), execute `Tariffler` **`PR-9` `prepareRefundFreeze()`** in `entitlements.trf_grant_freezes` (`UNIQUE(space_id, refund_command_id)`, partial index `WHERE status = 'frozen'`, following `D6` lock order), locking `R <= remaining - holds - freezes`.
   - **On `RefundStatus::Succeeded` (Tx2 — Atomic Grant Lock + Durable 54-FZ/UKD Intents, `L3-02`, `L3-03`):** Acquire the **D6 grant lock** and either **serialize grant replacement per grant** OR **atomically migrate all outstanding live freezes and AI spending holds** onto the replacement grant while recomputing available balance inside Tx2 (`voidGrant(old)` + `issueGrant(unused - R, old.expires_at)`), so concurrent partial refunds and AI reservations arriving in reverse order NEVER reference a voided grant! In the **exact same Tx2**, atomically insert uniquely keyed durable **54-FZ receipt (`1054 = 2`, referencing original fiscal line & stored `taxPoint` snapshot `L3-37`) and UKD intents** (zero crash gap between refund commit and fiscalization).
   - **On `RefundStatus::Failed`:** Execute **`releaseRefundFreeze()`**, immediately restoring the customer's credit headroom.
   - **On `RefundStatus::Unknown`:** Keep `trf_grant_freezes.status = 'frozen'` locked until `ProviderAbsenceVerifier` returns a verified `AbsenceCertificate` (leading to `releaseRefundFreeze()`) OR settlement confirms `Succeeded` (which MUST route through the exact same Tx2 finalizer above so grant replacement and durable 54-FZ/UKD intents commit atomically!).

#### Real-Code Verification / Constraints
- Verified in `~/projects/packages/billium`: `billium/packages/contracts/src/Contracts/{SpecRevision.php:18,Codec.php:46}` defines supported revisions (`2026-10` AND `2026-12`) and permitted units, while `DatabaseUsage.php:230` pins `2026-10` — **`Billium PR-1`** (`P0.7`, `L1-35`) registers `2027-01`, its contract digest, and `unit='credit'` in the public `contracts` layer preserving `2026-10` and `2026-12`.
- Verified in `~/projects/packages/tariffler`: `WindowManifest` currently uses SHA-256 without Ed25519 signing or binary Merkle digest (`PR-8`); `GrantLedger.php:119,375` confirms `voidGrant()` expires 100% of `QuotaStore::free($grant)` and has no refund-freeze mechanism — confirms **`Tariffler PR-9`** (`P0.1`).
- Blocking CI `Gate 5` & `Gate 6` test two overlapping partial refunds + concurrent `ControLLM` `reserve_v2` with reverse-order PSP callbacks (`L3-02`, `P7.1 → P8.5`), crash recovery before/after fiscal dispatch (`L3-03`), and reject empty `BillableFeed` closing without `empty_window_proof_digest`.

#### Rejected Alternatives
- **Calling PSP Refund First and Voiding Grant After Callback:** Allows concurrent AI runs to drain credits during the PSP RTT, causing guaranteed unrecovered overspend.
- **Calling `GrantLedger::voidGrant()` Directly for Partial Refunds:** Wipes out 100% of the customer's remaining legitimate credits.
- **Treating Empty Feed Polls as Zero Usage:** Silently underbills tenants whenever outbox relay or `ControLLM` settlement lags.

#### Affected Cells & Phases
- **Cells:** `apps/control-plane` (`entitlements`, `ai_metering`, `billing`).
- **Phases & Tasks:** `Phase 00` (`P0.1`, `P0.7`), `Phase 08` (`P8.3`, `P8.4`, `P8.6`).

---

## ADR-064: Dual `Commerz` Topology (Central Storefront vs Tenant B2B Commerce)

#### Status
Accepted (Frozen for `Phase 00` / `Phase 08`)

#### Context
FlexCRM uses `axiomasoft/commerz` in two fundamentally different roles: (1) FlexCRM's own commercial storefront (`flex1.ru`) selling SaaS plans, add-ons, and third-party marketplace vertical apps from potentially multiple legal-entity sellers; and (2) an optional tenant-facing B2B commerce module (`TenantCommerce`) allowing FlexCRM customers to build product catalogs, multi-currency B2B quotes (`b2b_quote_requests`, `b2b_staged_quotes`, `b2b_negotiated_quotes`), orders, and even customer subscriptions linked to CRM deals. Mixing these two planes or allowing `commerz-subscriptions` inside `apps/control-plane` creates catastrophic schema mixing and dual-subscription split-brain against `billium-schedule`.

#### Decision
1. **Unified Dependency & Packman Migration Governance (`P0.7`):**
   - Bump `brick/math` in 6 `axiomasoft/commerz` packages from `^0.14..^0.17` to **`^1.0`** to unify with `billium` (`^1.0`) on PHP `^8.6`. Retain `CommerzSchemaSets` honoring `packman.schema.auto_load_migrations = false` and `SchemaScope::{Central,Tenant,Dedicated}`.
2. **Plane 1 — Central `flex1.ru` Storefront (`flexcrm_control.billing`, `schema_scope = central`):**
   - Mount strictly `core + pricing + promotions + sales` + upstream **`Commerz ORD-01`** (`cmz_cart_placements`, `cmz_order_groups`, explicitly replacing the existing unconditional `UNIQUE(cart_id)` in `commerz/packages/sales/database/migrations/2026_10_14_100002_create_commerz_order_tables.php:57` with split-placement **`UNIQUE(cart_id, placement_id)`** + backfill per `L1-34`), enabling multi-seller carts to split cleanly into distinct `Billium` `seller_ref` scopes and separate UPD 5.03 legal documents.
   - **HARD BAN on `commerz-subscriptions` in Control Plane:** Enforced by Composer conflict rule, Deptrac, and CI `Gate 1`. Zero `commerz-subscriptions` tables or code may exist in `apps/control-plane`; all FlexCRM SaaS recurring subscriptions belong exclusively to `billium-schedule`.
3. **Plane 2 — Tenant B2B Commerce (`acc_<hex>.commerce`, `apps/crm-core/TenantCommerce`, `schema_scope = tenant`):**
   - Deploy all **113 `cmz_*` tables** (`core`, `catalog`, `pricing`, `sales`, `b2b` + tariff-gated `inventory`, `shipping`, `promotions`, `stored-value`, `subscriptions`; verified **0 `tenant_id` columns**) into tenant schema `commerce`. Here `commerz-subscriptions` IS permitted strictly for the tenant's own end-customers.
   - Gate access via Tariffler `slot = 'app:tenant_commerce'` and canonical `commerce.*` submodule flags (`commerce.{catalog,b2b_quotes,inventory,shipping,promotions,subscriptions}.enabled`, normalizing R10's `tcom.*` alias).
   - Enforce L2 multi-company holding isolation and ФСБУ 27/2021 accounting immutability via three host tables (`ENABLE + FORCE RLS` using unified zero-subquery `flexcrm.*` GUCs under `crm_core_runtime`):
     - `commerce.tcom_company_stores` (`store_id UNIQUE`, `channel_id UNIQUE`, `company_id NOT NULL FK -> org.org_companies`, `org_path ltree` GiST, `default_currency CHAR(3)`).
     - `commerce.tcom_deal_quote_links` (logical references to `crm.crm_deals` via `Crm\Contracts\*`, 0 cross-schema PG FKs).
     - `commerce.tcom_order_fx_snapshots` (`order_id PK`, `company_id`, `base_currency`, `quote_currency`, `fx_rate NUMERIC(30,8) > 0`, `fx_source ('cbr_rf'|'contract_fixed'|'identity')`, `base_total_minor BIGINT`, `quote_total_minor BIGINT`, `snapshot_sha256 char(64)` — immutable at quote conversion per ФСБУ 27/2021 p. 7).

#### Real-Code Verification / Constraints
- Verified in `~/projects/packages/commerz`: PHP is `>=8.4 <8.7`; 113 unique `cmz_*` tables with 0 `tenant_id` columns; `CommerzOptions` / `CommerzSchemaSets` already respect `SchemaScope` and `packman.schema.auto_load_migrations`; 6 packages currently pin `brick/math` `<= ^0.17` (blocking PHP 8.6 / Billium `^1.0` co-install); `ORD-01` tables do not yet exist — both resolved in **`P0.7`**.
- **RLS Harmonization Fix:** Replaces draft R10 `app.granted_org_paths` and `EXISTS (SELECT 1 FROM org.companies ...)` subquery in `tcom_company_stores` `WITH CHECK` with unified zero-subquery `flexcrm.visible_company_ids` / `flexcrm.company_id` InitPlan policies.
- Tenant MCP exposes quote/order read and HITL-gated B2B quote mutations (`commerce.convert_quote_to_order` with `at1:` + JCS), while central storefront billing internals remain unreachable from tenant MCP.

#### Rejected Alternatives
- **Allowing `commerz-subscriptions` in Control Plane:** Creates competing subscription schedules, renewal state machines, and invoicing engines alongside `billium-schedule`.
- **Single Shared Central `Commerz` Instance for Both Storefront and Tenant B2B:** Destroys DB-per-account physical isolation and leaks tenant product/price-list data into `flexcrm_control`.

#### Affected Cells & Phases
- **Cells:** `apps/control-plane` (Central `flex1.ru` Storefront), `apps/crm-core` (`TenantCommerce` in `acc_<hex>.commerce`).
- **Phases & Tasks:** `Phase 00` (`P0.7`), `Phase 08` (`P8.1`, `P8.2`, `P8.6`).

---

## ADR-065: Clean `AccountingMapper` to `AiFina` GL Boundary and Account 62 Reconciliation

#### Status
Accepted (Frozen for `Phase 08`)

#### Context
Embedding Russian Chart of Accounts (РСБУ: `51`, `57.03`, `62.01`, `62.02`, `68.02`, `76.АВ`, `90.01`, `90.03`, `91.01`, `91.02`, `98.01`), VAT Sales/Purchases ledgers, or fiscal Period Close locks inside `Billium` corrupts Billium's product-neutral AR subledger model. Conversely, letting `AiFina` query `billium_*` tables directly couples GL internals to AR schema evolution and risks missing or double-posting financial events. Real-code inspection of `Billium\Platform\Data\Accounting` also revealed exact contract details differing from early design drafts.

#### Decision
1. **Strict AR vs GL Responsibility Boundary:**
   - **`Billium` (AR Subledger):** Owns invoices, obligations, allocations, payments, refunds, credit notes, closing documents, and immutable accounting fact emission. Contains **zero** Russian CoA codes, zero `98.01` deferred-revenue schedules, zero VAT books, and zero fiscal Period Close logic.
   - **`AiFina` (General Ledger):** Consumes immutable Billium accounting facts exclusively via `AccountingMapper` / `AccountingConsumer`, owns Russian CoA postings, `98.01` `1/12` annual license recognition, Sales/Purchases Books (`КВО 01/02/18/22`), and ПБУ 22/2010 Period Close Locks (closed prior-year UKD routes strictly to `91.01`/`91.02`, never mutating closed fiscal periods).
2. **Canonical Real-Code Fact Contract (`billium.accounting.fact.v1`):**
   - Consume strictly the **5 disjoint `AccountingFactCategory`** values spanning **10 concrete `AccountingFactKind`** values:
     1. `cash_in`: `payment.captured` (`51/57.03 → 62.02/62.01`, advance VAT `76.АВ/68.02`, КВО `02`; 2026 acquiring fee `22%` VAT `19.04`).
     2. `cash_out`: `refund.succeeded` (`62.02/62.01 → 51/57.03`, VAT deduction `68.02/76.АВ`, КВО `22`).
     3. `receivable`: `invoice.issued`, `credit_note.issued`, `write_off.recorded` (`62.01 → 90.01/98.01`, `90.03/98.01 → 68.02`, КВО `01`/`18`, UPD row `5b` → col `11a`; prior-year UKD → `91.01`/`91.02`).
     4. `noncash_allocation`: `allocation.applied`, `allocation.reversed` (`62.02 → 62.01`, `68.02 → 76.АВ`, КВО `22`, col `7a`).
     5. `noncash_exposure`: `exposure.over_refund`, `exposure.over_capture`, `exposure.discrepancy` (plus host-mapped unbilled AI overage accrual `62.НВ / 90.01.У`, zero VAT, auto-reversed on `receivable`).
   - Enforce real Billium envelope schema **`AccountingFactEnvelope::SCHEMA_V1 = 'billium.accounting.fact.v1'`**, strictly positive `money->minor > 0` integer kopeks, and **frozen versioned deterministic `sourceFactRef` derivation (`L3-36`):**
     ```text
     sourceFactRef = 'fact:' || fact_kind || ':' || substr(encode(sha256(jcs(version, installation_ref, seller_ref, environment, fact_kind, source_entity_id, posting_seq)), 'hex'), 1, 32)
     ```
     (`UNIQUE(seller_ref, source_fact_ref)` in `AiFina`; `version = 1`; push `billing.aifina.fact_emitted`, cursor pull `GET /api/v1/aifina/facts`, and replay MUST emit byte-identical `sourceFactRef` values across all **10** published golden vectors in [`specs/contracts/06-ai-mcp-commerce-verticals-ops.md`](../specs/contracts/06-ai-mcp-commerce-verticals-ops.md) for `version=1, installation_ref="inst:flexcrm-ru-01", seller_ref="seller:ooo-flexcrm", environment="prod"`):
     - `payment.captured` (`...0501`, `posting_seq=1`) → `fact:payment.captured:d852df359fbb23ea3ad6c2dfdd58284e`
     - `refund.succeeded` (`...0502`, `posting_seq=1`) → `fact:refund.succeeded:bb4143520e44a2ef45787864261b637b`
     - `invoice.issued` (`...0503`, `posting_seq=1`) → `fact:invoice.issued:464b15adfa644b808b5afa5d1696e210`
     - `credit_note.issued` (`...0504`, `posting_seq=1`) → `fact:credit_note.issued:87e5341c0f4f8f6c3edd7eb96c526c6d`
     - `write_off.recorded` (`...0505`, `posting_seq=1`) → `fact:write_off.recorded:c24b66ba005a875260a3de77f2bb4a29`
     - `allocation.applied` (`...0506`, `posting_seq=1`) → `fact:allocation.applied:588f55db423c17d3a0e2974df2790cab`
     - `allocation.reversed` (`...0507`, `posting_seq=2`) → `fact:allocation.reversed:d61cc52cf7aafc9c4e7a9c0c874ffc06`
     - `exposure.over_refund` (`...0508`, `posting_seq=1`) → `fact:exposure.over_refund:5333e2f2079c1cc49fd6f564b1474665`
     - `exposure.over_capture` (`...0509`, `posting_seq=1`) → `fact:exposure.over_capture:d3c92fbd9b1da137344ed885b6b9eb07`
     - `exposure.discrepancy` (`...0510`, `posting_seq=1`) → `fact:exposure.discrepancy:d5cf6d7fe45120844cb8bbd64f094373`
3. **Dual Push + Cursor Pull Transport (`billing.cp_aifina_export_cursors`):**
   - Primary delivery via AsyncAPI 3.0 event `billing.aifina.fact_emitted` (channel `billing/{environment}/{sellerRef}/accounting-facts`), paired with deterministic replay/backfill via `GET /api/v1/aifina/facts` tracked in `billing.cp_aifina_export_cursors` (RLS Group A, `CHECK (last_acked_seq <= last_exported_seq)`).
4. **Daily & Quarterly Account 62 Reconciliation (`billing.cp_aifina_reconciliation_runs`):**
   - Run automated reconciliation at `T+1 03:00 UTC` and as a hard quarterly close gate asserting `delta_62_01_minor === 0` (`open_receivables === Dr 62.01`), `delta_62_02_minor === 0` (`unallocated_advances === Cr 62.02`), zero simultaneous unfolded `Dr 62.01` + `Cr 62.02` per `(seller_ref, customer_account_id, contract_id)`, and locked manual GL postings to `62.01`/`62.02` for automated sellers.

#### Real-Code Verification / Constraints
- Verified in `~/projects/packages/billium`: `Platform/Data/Accounting/` defines `AccountingFactCategory` (5 cases), `AccountingFactKind` (10 cases), `AccountingFactEnvelope::SCHEMA_V1 = 'billium.accounting.fact.v1'` (correcting earlier `aifina.accounting_fact.v1`), and `AccountingFactSupport.php:83,99` generating `fact:<factKind>:<32-hex>` (correcting earlier `sha256:<64-hex>`).
- Both `billing.cp_aifina_export_cursors` and `billing.cp_aifina_reconciliation_runs` use RLS Group A under native `billium.{installation_ref,seller_ref,environment}` GUCs (`ENABLE` without `FORCE`).

#### Rejected Alternatives
- **Direct SQL Reads From `AiFina` Against `billing.billium_*`:** Violates cell encapsulation, breaks on AR schema migrations, and bypasses `AccountingMapper` invariant checks.
- **Embedding Russian CoA & VAT Books Inside `Billium`:** Pollutes a product-neutral package with jurisdiction-specific GL accounting rules and violates separation of concerns.

#### Affected Cells & Phases
- **Cells:** `apps/control-plane` (`SaasBilling` / `billing.cp_aifina_*`), external `AiFina` GL consumer.
- **Phases & Tasks:** `Phase 08` (`P8.5`, `P8.6`), `Phase 10` (`P10.2`).

---

## ADR-066: Staged Non-Blocker M1-to-M2 Monetization Rollout

#### Status
Accepted (Frozen across `Phase 03` → `Phase 07` → `Phase 08`)

#### Context
Live commercial billing in Russia requires external legal/operational dependencies (PSP merchant onboarding, 54-ФЗ cloud KKT registration, EDO UPD operator agreements, and AiFina GL cutover) that should never block shipping the M1 Core Backend MVP (`Phase 00`–`Phase 07`). However, retrofitting plan gating, quota enforcement, and over-quota behavior onto CRM, Tasks, Vaulter, Chatom, and AI after M1 would force invasive rewrites across `apps/crm-core`.

#### Decision
1. **Stage 1 — M1 Tariff & Quota Core (`Phase 03`, `P3.1`..`P3.7`):**
   - Deploy `Tariffler` (`flexcrm_control.entitlements`, 37 `trf_*` tables) with orthogonal slots (`plan`, `app:*`, `addon:*`, `trf_overrides`), flat PureEdDSA Ed25519-signed `EntitlementSnapshot` (RFC 8785 JCS, nonnegative decimal strings for finite `NUMERIC(38,0)` limits and **`null`** for unlimited `L2-28`, Redis `EX 300` + `policy_epoch` pub/sub + tenant L3 `org.org_entitlement_cache` with canonical signed deadlines **`expires_at`** [`300s` write TTL] & **`read_stale_until`** [`900s` hard read ceiling], `grace_over_quota` state, and same-epoch signed renewal `L3-16`), `TariffEntitlementRestriction(exemptsSuperAdmin: false)`, unified tenant `access.acc_quota_counters` via `access.consume_entity_quota_v1` (Class C), and zero-deletion over-quota freeze states (`grace_over_quota` / `read_only_over_quota` / `frozen_over_quota`, never deleting customer data).
   - Operate M1 via **`provision-sim`** (`funding_mode = 'pre_billing_stub'` mapped cleanly to Tariffler `funding_mode = 'none'`, `L3-15`) and **`NullBillingHookAdapter`** inside `apps/control-plane`, unblocked by `P0.7a` without waiting for Stage 2 `P0.7b` billing features (`L1-26`).
2. **Stage 2 — M1 AI Metering (`Phase 07`, `P7.1`..`P7.7`):**
   - Activate `ControLLM` (`ai_metering.cllm_*`) against `Tariffler` `FiniteGrants` with `overdraft_enabled = false`, delivering exact credit accounting and hard-stop enforcement at M1 launch without requiring live invoicing.
3. **Stage 3 — M2 Full Billing, Storefront, TenantCommerce & AiFina (`Phase 08`, `P8.1`..`P8.6`):**
   - Swap `NullBillingHookAdapter` for `standalone-billium`, activate Central `Commerz` (`flex1.ru`), enable `BillableFeedRelay` (`usage.fact.v2`), flip `overdraft_enabled` for consented accounts, activate `TenantCommerce` (`slot = 'app:tenant_commerce'`), and enable `AiFina` export — with **ZERO source edits in `apps/crm-core` core modules**.
4. **Architectural Enforcement:**
   - Deptrac `Gate 1` permanently forbids any import from `apps/crm-core` core modules (`OrgStructure`, `AccessControl`, `Crm`, `Tasks`, `DynamicProcesses`) into `Billium`, `Commerz Central`, or `AiFina`. All quota/feature gates consume strictly the immutable `EntitlementSnapshot` contract and Class B/C/D ports established in `Phase 03`.

#### Real-Code Verification / Constraints
- Verified `Tariffler` `funding_mode = 'none'` natively supports simulated/contract-provisioned assignments without a downstream AR ledger, and `TarifflerServiceProvider`/`QuotasServiceProvider`/`SponsorshipServiceProvider` gain `auto_load_migrations = false` in `P0.1`.
- Normalized HTTP error semantics across M1 and M2: feature blocked → `403 tariff_feature_disabled` (RFC 9457, `exemptsSuperAdmin: false`); quota exceeded → `402 quota_exceeded` (Class B/C/D) / `429 rate_limit_exceeded`; stale/unverifiable snapshot (`> 15m` / bad Ed25519 signature) → fail-closed `503 entitlement_snapshot_stale` / `403`.
- Supports `--profile=m1-mvp` release gate in `Phase 10` (`P10.1` depending on `[P7.7]`) vs full M2 release (`[P7.7, P8.6, P9.7]`).

#### Rejected Alternatives
- **Deferring `Tariffler` and Quota Enforcement to `Phase 08`:** Forces late, error-prone refactors across every CRM/Tasks/Vaulter/AI use-case and invalidates M1 security/capacity testing.
- **Blocking M1 MVP Launch on Live PSP/KKT/AiFina Onboarding:** Delays core platform delivery by external legal/banking lead times unrelated to CRM/Office/AI stability.

#### Affected Cells & Phases
- **Cells:** `apps/control-plane` (seam switch), `apps/crm-core` (0-edit invariance guaranteed), `apps/ai-gateway` (`ControLLM` M1 → M2 relay).
- **Phases & Tasks:** `Phase 03` (`P3.1`..`P3.7`), `Phase 07` (`P7.7`), `Phase 08` (`P8.1`..`P8.6`), `Phase 10` (`P10.1`).
