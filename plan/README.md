# План разработки FlexCRM с нуля (`plan/`)

> **Статус программы:** **Session 2 FINALIZED — `14 / 14` Deep Research Reports Absorbed, Ready for Autonomous Swarm Execution.**
> Все 14 отчётов Deep Research (`outputs/01..12_*.md`, `outputs/14_*` = Prompt 13, `outputs/13_Архитектурный_Аудит_Экосистемы_Axioma.md` = Prompt 14) полностью поглощены, сверены с живым кодом `18` репозиториев `~/projects/packages/*` + `.private/agentools-platform` (плюс `controllm`, создаваемый в `P0.7` = **`19` Axioma repos**) и заморожены в `ADR-001..ADR-075`, `S01..S05`, `examples/` и **`76` механических карточках задач (`27 Hydrogen-XHigh + 23 Hydrogen-High + 26 Sol`, `ADR-075`)**.

---

## 1. Архитектурная выжимка целевой системы

- **Продукт и фокус:** AI-native / MCP-first CRM + Цифровой офис (**Backend & API-first** в MVP: REST OpenAPI 3.1 + Stateless MCP + WebSockets; фронтенд и `apps/web-bff` вынесены после стабилизации M1). **Single Max Codebase + Tariff-Gated Runtime** (`Tariffler` ограничивает модули/вертикали/квоты классов A–D даже для `SuperAdmin`).
- **Замороженный стек (`ADR-001`–`ADR-008`):** **PHP `^8.6`** (`>=8.4 <8.7` в shared-пакетах, PHP-FPM `pm.max_requests=1`, запрет Octane/Fibers/`PDO::ATTR_PERSISTENT`) · **Laravel `^13.44`** (`dont-discover: ["*"]`, `withEvents(discover: false)`, `cache.serializable_classes = false`, **Sanctum + Fortify headless** поверх Central Global Identity H1–H4 + Ed25519-ассерций) · **PostgreSQL 19** (`ext`: `pgvector`, `ltree`, `btree_gist`, `pg_trgm`, `uuidv7()`, 28 фиксированных ролей, `ENABLE+FORCE RLS`, кроме 8-группового `ENABLE` без `FORCE` у `Billium`) · **Redis 7** (`AOF everysec`, `noeviction`) · **Packman `0.1.2`** (`auto_load_migrations = false`, Gate `S21`) · **Node `>=26.13.1 + libatomic1`** · **Zero-AGPL S3** (SeaweedFS/Ceph RGW/RU S3; MinIO/Garage banned) · **ClamAV `>=1.5.5`**.
- **Realtime, Webhooks и AI/MCP:**
  - **Laravel Reverb (`apps/comms-social :8081`):** единый канонический MVP WebSocket-брокер (Redis 7 scaling, tenant-prefixed каналы; 0 FPM SSE, 0 PG `LISTEN/NOTIFY`; Centrifugo `>=6.9` строго Trigger-Gated Seam при `>200` raw HTTP SSE-клиентов).
  - **Inbound/Outbound Webhooks:** *Inbound* — подписанный триггер `flex1.ru`, PSP/платёжные и омниканальные вебхуки (RFC 8785 JCS `varchar(96)`, `pg_try_advisory_xact_lock -> 409 command_in_progress`, `SameSite=None; Secure` для cross-site POST под PHP 8.6); *Outbound* — Transactional Outbox webhooks (`packages/outbox`, 0 I/O внутри `DB::transaction`) + `Proxyma` (SSRF-pinning, GCRA, GOST mTLS) + OpenAPI 3.1/Outbox-интеграция с FlexCMS (0 общей БД).
  - **AI & MCP (`ADR-053`–`ADR-060`):** единый stateless `knowkit/mcp-bridge` (**`2026-07-28` primary + `2025-11-25` 12-мес. shim**, фантомная `2026-03-26` удалена; `Mcp-Method`/`Mcp-Name` anti-spoofing `400`/`-32020`), 5-контурный Dual-Narrowing, 2-фазный HITL `ConfirmationGate`, 152-ФЗ `ai.ai_pii_map` masking, 402-ФЗ Legal Hold (`423`), live ACL `KnowKit` HNSW.
- **Zero-Workaround Upstream PRs (`19` Axioma repos, `ADR-002`):** запрещены host-костыли и локальные форки при наличии чистого продуктово-нейтрального upstream-PR (**0 строк `'flexcrm'`**, `Q1..Q4`, Strategy C `9.25/10` 2-stage `flex-chassis` + `"conflict": {"axiomasoft/corex": "*"}`, реальные PSR-4 корни, `#[Spi(kind: ..., since: ...)]`).
- **Swarm Execution (`ADR-075`, `76` tasks = `27 Hydrogen-XHigh + 23 Hydrogen-High + 26 Sol`):** 11 фаз (`M1 Core MVP`: `P00..P07 + P10` = `63` задачи; `Stage 2`: `P08..P09` = `13` задач), 100% кросс-провайдерный закон `executor != reviewer` (**0** задач на `Astra`/`Neon` как исполнителях; `50` Hydrogen → `codex/gpt-6.2-astra` `-s read-only`, `25` Sol → `agy/gemini-4-neon-{high,xhigh}` в OS `:ro` `bwrap`/Docker, `P10.4` Mandatory Double Review `neon-xhigh + astra xhigh`), Stage 0 `swissknifeman` `context-scout` (`codex/gpt-6.1-terra medium` / `agy/gemini-4-hydrogen-low|medium`, `<=8K` токенов), анти-зацикливание **`MAX_REVIEW_ROUNDS = 1`** (редкий потолок `2`, **`round3 == 0%`** Hard Stop) + обязательный контур самокоррекции плана **`retrospective-tune`** (`plan/runtime/plan-retrospective-log.jsonl`, `first_pass >= 85%`), неизменяемый `CANDIDATE_SHA` и `parallel = 1` в монорепо.

```mermaid
flowchart LR
    FLEX1["flex1.ru Inbound Webhook / provision-sim"] --> CP["apps/control-plane\nProvisioning · Identity H1-H4 (Sanctum/Fortify) · Tariffler · ControLLM · Billium"]
    CP -. "Dedicated PG 19 DB + Signed EntitlementSnapshot" .-> CRM["apps/crm-core\nOrg L2 RLS · AzGuard Role-Switch · CRM · Tasks · Zero-DDL Proc · Verticals"]
    CP -. "Tariff & Quota Gate" .-> FILES["apps/office-files\nVaulter* · 402-FZ Hold · Sheets · Collab · Typst/LO PDF"]
    CP -. "Tariff & Quota Gate" .-> COMMS["apps/comms-social\nChatom · SocKit · Audit WORM · Laravel Reverb WS"]
    CP -. "AI Credits CAS" .-> AI["apps/ai-gateway\nMCP 2026-07-28 · AgenTools HITL · 152-FZ PII · KnowKit HNSW · AgentHub · Proxyma"]
    CRM <-->|"Signed Wire HTTP + Outbox"| FILES
    CRM <-->|"Signed Wire HTTP + Outbox"| COMMS
    AI -->|"Boundary-Free MCP / Wire"| CRM
    AI -->|"Office SDK / Live ACL RAG"| FILES
    AI -->|"Agent Bridge / Reverb"| COMMS
    AI -->|"Governed Outbound Webhooks / Proxyma"| EXT["External APIs / EDO / FlexCMS"]
```

---

## 2. Модульная Zero-Noise навигация по каталогу `plan/`

> **Zero-Noise Context Discipline:** читайте только нужный срез по цепочке **`root` global maps → `decisions/` → `domains/` → `specs/S01..S05` (+ subfolders) → `examples/` → `phases/phase-00..10/PX.Y` → `EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md` → `AUDIT-CLOSURE-LEDGER.md`**.

### A. Глобальные карты и сводные реестры (`plan/` root)
| Документ | Назначение |
|---|---|
| [`00-BRIEF-SYNTHESIS.md`](00-BRIEF-SYNTHESIS.md) | 100% формализация идей, ограничений MVP и инвариантов `brief.txt` + `from-edufy-agent.md` |
| [`01-SYSTEM-ARCHITECTURE.md`](01-SYSTEM-ARCHITECTURE.md) | 5 макро-клеток, структура монорепо, Laravel `^13.44` / PHP 8.6 / PG 19, Wire/Outbox/JCS, Deptrac |
| [`02-DATA-AND-TENANCY-TOPOLOGY.md`](02-DATA-AND-TENANCY-TOPOLOGY.md) | `flexcrm_control` (6 схем) vs `acc_<hex>` (17 схем), 28 ролей PG 19, 6-GUC L2 RLS, H1–H4, `provision-sim` |
| [`03-ACCESS-TARIFFS-AND-ROLES.md`](03-ACCESS-TARIFFS-AND-ROLES.md) | 6-ступенчатый fail-closed конвейер: `Tariffler` × `AzGuard` Active Role Switch × `Vaulter` ACL |
| [`04-AI-MCP-AND-EXTENSIBILITY.md`](04-AI-MCP-AND-EXTENSIBILITY.md) | MCP `2026-07-28`/`2025-11-25`, HITL, 152-ФЗ PII, `KnowKit`/`ControLLM`/`Proxyma`, `VerticalHost`, Strategy C + Zero-Workaround Law |
| [`05-MASTER-ROADMAP-AND-EXECUTION.md`](05-MASTER-ROADMAP-AND-EXECUTION.md) | Граф 11 фаз (`76` задач = `27 Hydrogen-XHigh + 23 Hydrogen-High + 26 Sol`, `ADR-075`), реестр upstream-PR `Phase 00`, `context-scout`, `MAX_REVIEW_ROUNDS=1`, `retrospective-tune`, `CANDIDATE_SHA` и 6-block Gate |
| [`DECISIONS.md`](DECISIONS.md) | Мастер-реестр `ADR-001..ADR-075`, матрица 20 конфликтов, закрытый Research #14 (`14/14`) и Zero-Workaround Law |
| [`EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md`](EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md) | **Главный пульт запуска роя:** 76-строчная кросс-провайдерная матрица `P0.1..P10.4` (`ADR-075`), CLI-команды (`agy`/`codex`/`context-scout`), Preflight, `MAX_REVIEW_ROUNDS=1`, `retrospective-tune` и `/goal`-промпт супервизора |
| [`AUDIT-CLOSURE-LEDGER.md`](AUDIT-CLOSURE-LEDGER.md) | Построчный реестр закрытия 4-линзового аудита плана (`0` открытых `Blocker`/`Major`) |

### B. Модульные кластеры ADR, доменов, спецификаций и эталонов
| Слой | Файлы / Подкаталоги | Покрытие |
|---|---|---|
| **`decisions/`** | [`01-chassis-packages-corex.md`](decisions/01-chassis-packages-corex.md) .. [`09-verticals-calendar-attendance.md`](decisions/09-verticals-calendar-attendance.md) | 9 кластеров (`ADR-001..ADR-075`): Chassis/CoreX/Swarm Routing (`ADR-075`), Tenancy, Access/Tariffs, DMS/Vaulter, CRM/Tasks/Proc, Comms/Reverb/Audit, AI/MCP/RAG, Billing/Commerce/AiFina, Verticals/Calendar/Attendance |
| **`domains/`** | [`01-provisioning-tenancy-and-org.md`](domains/01-provisioning-tenancy-and-org.md) .. [`06-vertical-apps-and-construction-reference.md`](domains/06-vertical-apps-and-construction-reference.md) | 6 доменных спецификаций: Provisioning/Org, CRM/Tasks, Digital Office/Wave 1.5, Comms/Feed/Audit, Monetization/AiFina, VerticalHost/`vert_construction` |
| **`specs/S01..S05`** | [`S01`](specs/S01-database-ddl-and-rls-matrix.md) (`ddl/`), [`S02`](specs/S02-e2e-flows-and-provisioning-scenarios.md) (`flows/`), [`S03`](specs/S03-contracts-rest-wire-events-mcp.md) (`contracts/`), [`S04`](specs/S04-access-tariffs-roles-and-dms-acl.md) (`access/`), [`S05`](specs/S05-safety-invariants-quotas-and-upstream-prs.md) (`safety/`) | 5 аспектных хабов + 25 узких срез-файлов: полный PG 19 DDL/RLS, E2E-потоки, REST/Wire/Events/MCP, матрица прав/квот, `S00..S21` / `FLEX-2 #1–#50` / upstream-PR blueprint / Anti-Decay CI |
| **`examples/`** | [`config/`](examples/config/), [`migrations/`](examples/migrations/), [`manifests/`](examples/manifests/), [`contracts/`](examples/contracts/) | Эталонные `config/*.php`, PG 19 Laravel-миграции, `service.json`/`private-packages.json` и JSON Schema 2020-12 контракты |
| **`artifacts/` & `research/`** | [`artifacts/packages-ecosystem-audit.md`](artifacts/packages-ecosystem-audit.md) · [`artifacts/edufy-patterns-and-plans-audit.md`](artifacts/edufy-patterns-and-plans-audit.md) · [`artifacts/legacy-flex2-functional-audit.md`](artifacts/legacy-flex2-functional-audit.md) · [`research/INDEX.md`](research/INDEX.md) | Первичные аудиты 19 пакетов, Edufy, `FLEX-2` (без чтения старого кода) и каталог всех 14 Deep Research (`14/14` поглощено) |

### C. Исполняемые фазы (`plan/phases/phase-00..10/`, `76` карточек `PX.Y`)
| Фаза | Хаб фазы | Карточки | Этап / Контур |
|---|---|---:|---|
| **Phase 00** | [`phase-00-runtime-and-upstream-prs/PHASE.md`](phases/phase-00-runtime-and-upstream-prs/PHASE.md) | `P0.1..P0.8` (**8**) | M1 · Zero-Workaround Upstream PRs (`19` Axioma repos, `P0.1..P0.6` parallel) |
| **Phase 01** | [`phase-01-chassis-and-ci-foundation/PHASE.md`](phases/phase-01-chassis-and-ci-foundation/PHASE.md) | `P1.1..P1.7` (**7**) | M1 · 5 macro-cells, `packages/*`, 12-step `gate`, 9 AST collectors, `TestResourceGuard` |
| **Phase 02** | [`phase-02-control-plane-provisioning-tenancy/PHASE.md`](phases/phase-02-control-plane-provisioning-tenancy/PHASE.md) | `P2.1..P2.8` (**8**) | M1 · `control-plane`, `flex1.ru`/`provision-sim`, H1–H4 (Sanctum/Fortify), L2 `ltree` + RLS |
| **Phase 03** | [`phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md`](phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md) | `P3.1..P3.7` (**7**) | M1 · `Tariffler` (37 `trf_*`), Ed25519 `EntitlementSnapshot`, `AzGuard` Active Role Switch |
| **Phase 04** | [`phase-04-crm-core-tasks-dynamic-processes/PHASE.md`](phases/phase-04-crm-core-tasks-dynamic-processes/PHASE.md) | `P4.1..P4.9` (**9**) | M1 · `crm-core`: CRM, Tasks DAG, Zero-DDL Strategy C Smart Processes, `WakeupDriver` |
| **Phase 05** | [`phase-05-digital-office-dms-vaulter/PHASE.md`](phases/phase-05-digital-office-dms-vaulter/PHASE.md) | `P5.1..P5.7` (**7**) | M1 · `office-files`: `Vaulter*` (74 `v_*`), 402-ФЗ Legal Hold, Collab, Sheets, Typst/LO |
| **Phase 06** | [`phase-06-comms-messenger-feed-events-audit/PHASE.md`](phases/phase-06-comms-messenger-feed-events-audit/PHASE.md) | `P6.1..P6.6` (**6**) | M1 · `comms-social`: `Chatom`, `SocKit`/Feed, Audit WORM, Notifications, **Laravel Reverb** |
| **Phase 07** | [`phase-07-ai-mcp-hub-agents-and-rag/PHASE.md`](phases/phase-07-ai-mcp-hub-agents-and-rag/PHASE.md) | `P7.1..P7.7` (**7**) | **M1 Gate** · `ai-gateway`: MCP `2026-07-28`, `AgenTools` HITL, 152-ФЗ PII, `KnowKit`, `ControLLM`, `AgentHub` |
| **Phase 08** | [`phase-08-commerce-billing-aifina-seam/PHASE.md`](phases/phase-08-commerce-billing-aifina-seam/PHASE.md) | `P8.1..P8.6` (**6**) | Stage 2 · Tenant `Commerz` (113 `cmz_*`) + Control Plane `Billium` (152) + `AiFina` seam |
| **Phase 09** | [`phase-09-office-wave15-and-vertical-construction/PHASE.md`](phases/phase-09-office-wave15-and-vertical-construction/PHASE.md) | `P9.1..P9.7` (**7**) | Stage 2 · Wave 1.5 Calendar/Attendance (ТК РФ) + `VerticalHost` + `Construction` + `Proxyma` |
| **Phase 10** | [`phase-10-e2e-qualification-and-release-gate/PHASE.md`](phases/phase-10-e2e-qualification-and-release-gate/PHASE.md) | `P10.1..P10.4` (**4**) | **Release Gate** · 6-block `flexcrm-acceptance.sh`, Fault (`P10.2`), OCI SBOM/SLSA v1, **Double Review** |

---

## 3. Точка входа для автономного запуска роя

1. Проверить закрытие 4-линзового аудита в [`AUDIT-CLOSURE-LEDGER.md`](AUDIT-CLOSURE-LEDGER.md).
2. Открыть [`EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md`](EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md), выполнить Preflight-гейт (живые верифицированные модели `agy` Hydrogen/Neon + `codex` Sol/Astra/Terra + `swissknifeman` `context-scout` + `preflight-baseline.json`) и запустить супервизора **Gemini 4 Hydrogen** по 4-стадийному конвейеру (`Stage 0 context-scout` → `Stage 1 Execute + Local Gates` → `Stage 2 Bounded Review MAX_REVIEW_ROUNDS=1` → `Stage 3 retrospective-tune`) с `P0.1..P0.6` (параллельно) → `P0.7` → `P0.8` → `P1.1..P10.4` (`parallel = 1`, `--profile=m1-mvp` или `--profile=full`).
