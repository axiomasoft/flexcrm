# Phase 01 — Закалка нейтрального шасси (`packages/{kernel,wire,outbox,runtime,testing}`)

> **Базовый коммит старта фазы:** ветка после завершения `Phase 00` (`E0.4`, базовая точка отсчёта репозитория `HEAD = 47ff495`).
> **Область действия (Кольцо 0):** `packages/{kernel,wire,outbox,runtime,testing}` (`axiomasoft/flex-*`, PSR-4 `FlexChassis\*`), схемы `architecture/{schemas,manifests}/in-tx-allowlist.*` и адаптеры тенантности в `apps/crm/app/Tenancy/`.
> **Верховные законы:** `plan-new/DECISIONS.md` (`ADR-N01`, `ADR-N04`, `ADR-N06`, `ADR-N09`, `ADR-N34`, `ADR-N37`, `CF-04`, `CF-07`, `CF-08`, `CF-10`, `CF-14`), `plan-new/specs/S01-CORE-SDK-PHP-CONTRACTS.md`, `plan-new/artifacts/11-deep-research-12-chassis-hardening.md`.

---

## 1. Цель и критерий закрытия Phase 01

Phase 01 полностью закрывает **все 19 P0/P1/P2 багов надёжности шасси**, ликвидирует **все 7 продуктовых утечек `S17`**, консолидирует дубликаты (SQL-лексер, RFC 8785 JCS, `UuidV7`, `TariffGatePort`, `TenantSqlTransaction`, `DirtySetKeySchema`, `ChassisProductLiteralTest`), добавляет фундамент Кольца 0 для Кольца 1 (`DomainProblem`, `FlexTenantMigration`, `RlsPolicyBuilder`, `ExternalIoGuard`) и устраняет нарушения `S09` (сессионный `pg_advisory_lock`) и `S18` (`markTestSkipped`) в `packages/testing` и live-PG тестах.

**Инвариант интеграции:** внутри монорепозитория `/home/vostrikov/projects/flexcrm` карточки `E1.1 → E1.2 → E1.3 → E1.4 → E1.5` интегрируются строго последовательно (`parallel = 1`, `git merge --ff-only` неизменяемого `CANDIDATE_SHA`), с обязательным кросс-семейственным независимым ревью (`executor != reviewer`).

---

## 2. Граф исполнения карточек (`E1.1` .. `E1.5`)

```mermaid
flowchart LR
    E04["E0.4 (Phase 00 Exit)"] --> E11["E1.1 · packages/kernel\nDomainProblem · TariffGatePort\nSqlStatementAnalyzer · UuidV7\nBugs #5, #6"]
    E11 --> E12["E1.2 · packages/kernel\nTenantSqlTransaction 1-RTT · ScopeContext\nPure JCS · FlexTenantMigration · RlsPolicyBuilder\nExternalIoGuard · in-tx-allowlist · Bugs #4,#9,#11,#13"]
    E12 --> E13["E1.3 · packages/wire\nSigned 4xx · Nonce Replay · Curl NOSIGNAL/GET\nWire JCS Alias · Drop pinTimeout\nBugs #1,#2,#3,#4,#9 · S17-1,S17-2,S17-7b"]
    E12 --> E14
    E13 --> E14["E1.4 · packages/outbox\n6 PSR-4 Schema Classes · DLQ published_at\nRuntime /ready Grants · Lease Check · ErrorRedactor\nEVALSHA + Fair Cursor · Bugs #1,#13,#14..#19 · S17-3,S17-4,S17-6"]
    E14 --> E15["E1.5 · packages/{runtime,testing}, apps/crm\nSync Middleware RFC 9457 · SqlGuardChain · TenantSqlGuard\nScopeFacility · ProgressHeartbeat · BindingAdapter\nS09 flock · S18 No-Skip · S17 Gate · Bugs #7..#10,#12,#13,#15 · S17-5,S17-7a"]
```

---

## 3. Матрица покрытия всех 19 багов, 7 утечек `S17` и контрактов `S01`

| Карточка | Файл | Слой | Закрываемые баги | Закрываемые утечки `S17` / контракты | Primary Executor | Independent Reviewer |
|---|---|---|---|---|---|---|
| **`E1.1`** | `E1.1-kernel-domain-problem-tariff-port-sql-lexer-and-fsm-guard.md` | `packages/kernel` | **#5** `[P0]`, **#6** `[P0]`, база **#7/#10** | `DomainProblem`/`ProblemCategory`/`FieldViolation` (`ADR-N04`), `TariffGatePort` split-brain (`S01`), `SqlStatementAnalyzer` + `SqlLexer`, `UuidV7` | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (xhigh)` |
| **`E1.2`** | `E1.2-kernel-tenant-tx-1rtt-flex-migration-and-rls-builder.md` | `packages/kernel`, `architecture/*` | **#4** `[P2]` (kernel JCS), **#9** `[P1]` (poison+1-RTT), **#11** `[P1]`, **#13** `[P2]` (`MigrationDownGuard`) | `FlexTenantMigration`, `RlsPolicyBuilder` (4-policy InitPlan, `CF-08`), `ExternalIoGuard` (`S04`), `in-tx-allowlist.schema.json` + JCS HMAC | `agy/gemini-4-neon-high` | `codex/gpt-6.2-astra (xhigh)` |
| **`E1.3`** | `E1.3-wire-signed-4xx-nonce-fence-jcs-and-s17-headers.md` | `packages/wire` | **#1** `[P0]` (Wire), **#2** `[P1]`, **#3** `[P1]`, **#4** `[P2]` (wire alias), **#9** `[P1]` (`pinTimeout`) | **S17-1**, **S17-2**, **S17-7b**, `CF-10` нейтральные заголовки без принудительного `X-` | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (xhigh)` |
| **`E1.4`** | `E1.4-outbox-dlq-published-at-intent-lease-grants-and-lua-cursor.md` | `packages/outbox` | **#1** `[P0]` (`IntentWorker`/`Custody`), **#13** `[P2]` (`claim_intents_v1`), **#14** `[P0]`, **#15** `[P0]`, **#16** `[P0]`, **#17** `[P1]`, **#18** `[P1]`, **#19** `[P1]` | **S17-3**, **S17-4**, **S17-6**, декомпозиция `integration_schema_installer.php` → 6 PSR-4 классов, `DirtySetKeySchema`, `ErrorRedactor`, удаление дубля `Intent\UuidV7` | `agy/gemini-4-neon-high` | `codex/gpt-6.2-astra (xhigh)` |
| **`E1.5`** | `E1.5-runtime-middleware-pipeline-sql-guards-and-testing-s09-s18.md` | `packages/{runtime,testing}`, `apps/crm`, `packages/kernel/tests` | **#7** `[P0]`, **#8** `[P0]`, **#9** `[P1]` (runtime RTT + delete `TenantTransactionRunner`), **#10** `[P1]`, **#12** `[P1]`, **#13** `[P2]` (`ProgressHeartbeat`, `TenantBindingAdapter`, `TestResourceGuard`), **#15** `[P0]` (`/ready` check) | **S17-5**, **S17-7a**, **S09** (`flock`), **S18** (0 `markTestSkipped`), единый строгий `ChassisProductLiteralTest` по `packages/*/{src,database}` | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (xhigh)` |

---

## 4. Сквозной выходной гейт Phase 01 (Phase Exit Gate)

Перед переходом к `Phase 02` (`E2.1`) обязательны:
1. `composer validate --strict` = `0` в корне и во всех 5 `packages/*/composer.json`.
2. Нулевые S17-утечки по всем `packages/{kernel,wire,outbox,runtime,testing}/{src,database}/` (`ChassisProductLiteralTest` зелёный).
3. Нулевые `ini_set(`, `pg_advisory_lock(`, `pg_try_advisory_lock(`, `markTestSkipped(` в шасси.
4. Все unit-тесты 5 пакетов + интеграционные PG 19 / Redis 7 тесты проходят с `--fail-on-skipped --fail-on-incomplete --fail-on-risky` (`0` skipped).
5. `test ! -d packages/kernel/vendor && test ! -f packages/runtime/src/SqlTokens.php && test ! -f packages/kernel/src/Database/SqlMutationColumns.php && test ! -f packages/runtime/src/Tenancy/TenantTransactionRunner.php && test ! -f packages/outbox/src/Intent/UuidV7.php`.
