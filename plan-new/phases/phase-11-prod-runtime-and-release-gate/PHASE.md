# Phase 11 — Production Runtime, FPM Qualification, Provision-Sim & Final 12-Step Acceptance Gate (`E11.1` .. `E11.4`)

> **Конституционная база:** [`plan-new/DECISIONS.md`](../../DECISIONS.md) (`ADR-N35`, `ADR-N36`, `ADR-N37`, `CF-13`, `CF-20`, `CF-21`, `CF-22`, `S00`–`S21`) · [`plan-new/06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md`](../../06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md) · [`plan-new/specs/S06-RUNTIME-CI-AST-COLLECTORS-AND-DOCKER.md`](../../specs/S06-RUNTIME-CI-AST-COLLECTORS-AND-DOCKER.md)
> **Базовый коммит старта графа:** `HEAD = 47ff495ae1c5824052853809c060877bce775c79` (`main`).
> **Входной гейт фазы:** зелёное завершение `E10.5` (`phase-10-ai-mcp-hub-and-rag`) с неизменяемым `CANDIDATE_SHA` и полным каталогом MCP/AI-квалификации.
> **Дисциплина интеграции:** строго последовательно (`parallel = 1`, `git merge --ff-only`), без пересечения write sets и без пропусков шагов.

---

## 1. Цель фазы и критерий выпуска (`Release Exit Law`)

Phase 11 переводит монорепозиторий FlexCRM из архитектурно завершённого состояния `Phase 00..10` в **криптографически подтверждённый production release candidate**:

1. **Supply-Chain & Runtime Topology (`E11.1`):** разделение образов на `cell-slim` (~515 МБ ориентир) и `cell-files-heavy` (единая SHA-256 верифицированная поставка LibreOffice + Typst, `0` параллельных apt-копий), 6 изолированных `<cell>-scheduler`, 4-контурная Zero-Trust сеть (`net-edge`, `net-mesh`, `net-data` `internal: true`, `net-egress`), PgBouncer 1.26.1 (`transaction` mode, SCRAM + TLSv1.3) и Laravel Reverb (`:8081`, `0` PG `LISTEN/NOTIFY`, курсорное восстановление `ProjectOfficeStream`).
2. **Двухступенчатая квалификация PHP-FPM (`E11.2`):** доказательство физической смерти отравленного FPM child под живым FPM master (`FpmPoisonReplacementTest`, Stage A `pm.max_requests = 1` → Stage B `pm.max_requests = 950..1050` с per-container jitter), гигиена переиспользуемого воркера и редактура 152-ФЗ ПДн в OpenTelemetry / логах (`OtelPiiRedactor`). При отсутствии валидной квитанции Stage B единственным допустимым профилем остаётся `pm.max_requests = 1` (`CF-20`).
3. **Симуляция провижининга, N−1 и Fault Injection (`E11.3`):** детерминированные пресеты `provision-sim` для модульных per-seat тарифов (`EntitlementSnapshot v2`, `access.acc_app_seat_assignments`, 14д grace), 1st-party федерации `iFina` (`aifina`, слот `app:accounting`, сохранение N−1 `AiFinaExportPort`), реальный апгрейд N−1 БД/контрактов и стенд инъекции отказов (PgBouncer, Redis `NOSCRIPT`/outage, Outbox/Intent CAS/partition detach, Reverb restart, 2 реплики scheduler).
4. **Финальный 12-шаговый Gate и Triple Sign-Off (`E11.4`):** полный прогон `FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out=/tmp/gate.json` со **100% исполнением всех обнаруженных `*Test.php` (`354+` файлов, `0` skipped/incomplete/risky)**, 6 полными AST-фактами, PHPStan L8/L9 (0 baseline), Deptrac 3.0, SBOM/SLSA OCI-аттестацией и независимым **Triple Sign-Off** трёх моделей-ревьюеров (`executor != reviewer`).

---

## 2. Граф исполнения Phase 11

```mermaid
flowchart LR
    E105["E10.5 (Phase 10 Exit)\nComplete MCP & AI Qualification"]
    E111["E11.1\nDocker slim/heavy SHA-256\n6 *-scheduler · 4-net\nPgBouncer 1.26.1 · Reverb"]
    E112["E11.2\nFpmPoisonReplacementTest\npm.max_requests 1->950..1050\nReused Child Hygiene & OTel PII"]
    E113["E11.3\nprovision-sim Per-Seat & iFina\nN-1 Upgrade & Compat\nProduction Fault Injection"]
    E114["E11.4\nFull 12-Step Acceptance Gate\n354+ Tests 100% · OCI SLSA\nTriple Sign-Off Release Admit"]

    E105 --> E111 --> E112 --> E113 --> E114
```

---

## 3. Реестр карточек Phase 11

| ID | Файл карточки | Область | Зависимости | Исполнитель (Primary) | Независимый ревьюер (`executor != reviewer`) | Ключевой выходной артефакт |
|---|---|---|---|---|---|---|
| **`E11.1`** | [`E11.1-docker-slim-heavy-sha256-6-schedulers-4net-pgbouncer-and-reverb.md`](E11.1-docker-slim-heavy-sha256-6-schedulers-4net-pgbouncer-and-reverb.md) | `docker/`, `compose.prod.yaml`, `apps/messenger/config`, `tools/bin` | `E10.5` | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (high)` | `docker/artifacts.lock`, `docker/app.Dockerfile`, `compose.prod.yaml`, `docker/pgbouncer/pgbouncer.ini` |
| **`E11.2`** | [`E11.2-fpm-poison-replacement-qualification-pm-max-requests-1000-and-otel-pii.md`](E11.2-fpm-poison-replacement-qualification-pm-max-requests-1000-and-otel-pii.md) | `packages/runtime`, `docker/`, `tools/tests/Qualification`, `tools/bin` | `E11.1` | `agy/gemini-4-neon-xhigh` | `codex/gpt-6.2-astra (xhigh)` | `fpm-qualification.json` (Stage A + Stage B), `OtelPiiRedactor`, gated `pm.max_requests=950..1050` |
| **`E11.3`** | [`E11.3-provision-sim-per-seat-aifina-presets-n1-compat-and-fault-injection.md`](E11.3-provision-sim-per-seat-aifina-presets-n1-compat-and-fault-injection.md) | `tools/provision-sim`, `tools/bin`, `tools/tests/{Integration,Qualification}` | `E11.2` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (xhigh)` | `provision-sim` presets (`base_per_seat`, `aifina_federated`, `enterprise_full`), N−1 + fault receipts |
| **`E11.4`** | [`E11.4-full-12step-acceptance-gate-354tests-oci-slsa-and-double-review.md`](E11.4-full-12step-acceptance-gate-354tests-oci-slsa-and-double-review.md) | Whole Monorepo Release Gate (`tools/bin`, `release/signoff`) | `E11.3` | `codex/gpt-6.2-sol (xhigh)` | **Triple Sign-Off:** `agy/gemini-4-neon-xhigh (:ro)` + `codex/gpt-6.2-astra (xhigh)` + `agy/claude-opus-5-5-high (:ro)` | `gate.json` (`passed=true`, 12/12), `test-inventory.json` (354+ 100%), OCI SLSA + `m1-mvp-signoff.json` |

---

## 4. Жёсткие правила остановки линии (Stop-The-Line Rules)

1. **Запрет слепого `pm.max_requests = 1000` (`CF-20`):** включение профиля reuse без валидной квитанции Stage B `FpmPoisonReplacementTest` для точных `(platform, image_digest, axiomasoft/tenant_ref, pool_template_sha256, host_primitive)` немедленно блокирует `prod-doctor` и `release-admit`.
2. **Запрет пустых SHA-256 и непинованных артефактов (`S10`, `S16`):** любой пустой `*_SHA256`, подстановка произвольного `--build-arg` вместо `docker/artifacts.lock` или публикация `5432`/`6379`/`9000`/`8081` на хост — жёсткий отказ.
3. **Запрет пропуска тестов и SQLite (`S13`, `S18`):** `expected_files = executed_files`, `expected_case_ids = passed_case_ids`, `skipped = incomplete = risky = errors = failures = 0`. Быстрый локальный гейт (`--mode=local`, `< 2s`) имеет `release_eligible = false` и никогда не заменяет шаг 11/12.
4. **Запрет `PG LISTEN/NOTIFY` и второго WS-брокера (`CF-13`):** единственный production WebSocket-брокер — **Laravel Reverb** (`:8081`) с курсорным восстановлением `ProjectOfficeStream` и Redis Streams wakeup.
5. **Запрет фиктивного `release-admit` (`S00`, `S16`):** любая рассинхронизация `CANDIDATE_SHA`, OCI platform digest, `test-inventory.json`, 6 AST-файлов или отсутствие всех 3 подписей Triple Sign-Off запрещает `passed = true`.
