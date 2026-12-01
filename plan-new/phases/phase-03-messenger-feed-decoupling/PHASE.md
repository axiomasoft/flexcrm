# Phase 03: Полная физическая развязка `messenger` vs `feed`, 2-уровневые модули, 33 роли PG 19 и ликвидация `apps/comms` и `Chatom` в `feed`

> **Идентификатор фазы:** `Phase 03` (`E3.1 .. E3.4`)
> **Зависимость входа:** `E2.5` (завершённые `packages/sdk`, `OperationPipeline`, `ManifestCompiler`, `naming-lint`, `Deptrac 3.0`, 9 AST-коллекторов, PHPStan L8/9, 100% тестов в `tools/bin/gate`)
> **Выход в графе:** `E4.1` (`Phase 04` — миграционный DAG `tenant-migrations.json` и атомарный Rector-нейминг)
> **Нормативная база:** `plan-new/DECISIONS.md` (`ADR-N01..N12`, `ADR-N28`, `ADR-N29`, `ADR-N34..N37`, `CF-02..CF-10`, `CF-13..CF-15`), `plan-new/artifacts/10-deep-research-11-cell-topology.md`, `plan-new/domains/06-messenger-notifications-feed-audit-and-reverb.md`

---

## 1. Архитектурная цель Phase 03

Phase 03 полностью завершает незаконченный сплит старой клетки `comms` и переводит 4 модуля (`Messenger`, `Notifications`, `Feed`, `Audit`) и обе клетки (`apps/messenger`, `apps/feed`) на каноническую 6-клеточную топологию (`central`, `crm`, `files`, `messenger`, `feed`, `ai`):

1. **Удаление `apps/comms/` и переход на 2-уровневую раскладку (`ADR-N08`, `CF-02`, `CF-03`):**
   - `modules/messenger/Messenger/` (`flexcrm/mod-messenger`, `FlexCrm\Modules\Messenger\`)
   - `modules/messenger/Notifications/` (`flexcrm/mod-notifications`, `FlexCrm\Modules\Notifications\`)
   - `modules/feed/Feed/` (`flexcrm/mod-feed`, `FlexCrm\Modules\Feed\`)
   - `modules/feed/Audit/` (`flexcrm/mod-audit`, `FlexCrm\Modules\Audit\`)
2. **Устранение всех 14 точек рассинхрона и инвертированных PSR-4 неймспейсов:**
   - Перенос `Outbound Webhooks` (23 `src`-файла + bindings + тесты + миграция) из `Messenger` в `Audit` (`modules/feed/Audit`).
   - Перенос оркестратора `152-ФЗ Subject Erasure` (21 `src`-файл + тесты) из `Feed` в `Audit` (`modules/feed/Audit`), замена прямого SQL по `messenger.*`/`notifications.*`/`Chatom` на подписанный Wire RPC `messenger.erasure.{purge_subject,get_status}` и локальный порт `FeedSubjectErasure`.
   - Вынос нейтральных примитивов безопасности (`RedisSignedEntitlementGate`, `CellProcessScope`, `WireActiveSession`, `PgAccessEpochFence`, `CellRuntimeBindings`) в `packages/{runtime,wire}` по закону `S17`.
3. **Ликвидация `Chatom` из `feed` и переход на чистый `SocKit`:**
   - Удаление 4 пакетов `axiomasoft/chatom*`, `ChatomFeedStore`, `apps/feed/config/chatom.php` и дубля `CompanyFeedServiceProvider`.
   - Исправление транзакционной границы `PublishFeedPostAction`: `Tx1` (`SocKit\Posts::create()` с `CommandKey` при `transactionLevel() === 0`) → `Tx2` (идемпотентная проекция `feed_post_meta`, `feed_stream_entries`, `feed_announcement_targets` + `integration.publish_event_v1()`), чтобы `SocKitGate G1..G6` стали зелёными.
4. **33 фиксированные роли PG 19, развязка схем/Redis/секретов/контрактов и Single Source of Truth `cells.json`:**
   - Разделение `comms_social_*` → `messenger_{owner,migrator,maintenance,runtime,worker}` и `feed_{owner,migrator,maintenance,runtime,worker}` (`6 * 5 + 3 = 33` ролей).
   - Физическое разделение PG-схем (`messenger`, `notifications` vs `feed`, `audit`, `integration`), `search_path`, Redis (`messenger_` + Reverb DB 4 vs `feed_` без DB 4), `/run/secrets/{messenger,feed}`, очередей (`messenger:*` vs `feed:*`), `docker/app.Dockerfile`, `compose.prod.yaml` и `contracts/{messenger,feed}/*` (удаление `contracts/comms/`).
5. **SDK-миграция 4 модулей и починка WORM V1 (`ADR-N02..N04`, `ADR-N34`):**
   - Перевод сценариев `Messenger`, `Notifications`, `Feed`, `Audit` на `packages/sdk` (`#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]`, `#[\NoDiscard]`, `ModuleManifest`, `DomainProblem`, заголовки `FlexCrm-*`, `WireDeadlineBudget`).
   - Развязка `AuditSchema` и `CatalogVerifier` V1 через `SECURITY DEFINER` с закреплённым `search_path` (`S07`), переводом партиций `audit.sys_audit_log` и `integration.*` на `feed_maintenance` и PG 19 `MAINTAIN` (`S09`).

---

## 2. Последовательный DAG исполнения и ревью (`parallel = 1`, `git merge --ff-only`)

```mermaid
flowchart LR
    E25["E2.5\nCore SDK + Gates"] --> E31["E3.1\n2-уровневая раскладка,\nудаление apps/comms,\nвынос в packages/*"]
    E31 --> E32["E3.2\nWebhooks & Erasure -> Audit,\n0 Chatom в Feed,\nWire split & Deptrac"]
    E32 --> E33["E3.3\ncells.json (S17), 33 роли PG,\nмиграции, Redis/Secrets,\ncontracts/{messenger,feed}"]
    E33 --> E34["E3.4\nSDK-миграция 4 модулей,\nWORM V1 SECURITY DEFINER,\nReverb Lua CB & ast-facts"]
    E34 --> E41["E4.1\nPhase 04 DAG миграций"]
```

| Карточка | Файл карточки | Слой / Область | Зависимость | Исполнитель (Primary) | Независимый ревьюер (`executor != reviewer`) |
|---|---|---|---|---|---|
| **`E3.1`** | `E3.1-two-level-module-move-messenger-notifications-feed-audit.md` | `modules/{messenger,feed}`, `apps/*`, `packages/{runtime,wire}` | `E2.5` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` |
| **`E3.2`** | `E3.2-webhooks-to-audit-erasure-wire-split-and-chatom-removal-from-feed.md` | `apps/{messenger,feed}`, `modules/{messenger,feed}/*`, `packages/outbox` | `E3.1` | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (high)` |
| **`E3.3`** | `E3.3-33-cluster-roles-redis-secrets-and-contracts-messenger-feed-split.md` | `central/Provisioning`, `contracts/*`, `architecture/*`, `tools/db-verify`, `docker/*` | `E3.2` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` |
| **`E3.4`** | `E3.4-messenger-notifications-feed-audit-sdk-migration-and-worm-v1-fix.md` | `modules/{messenger,feed}/*`, `architecture/generated/ast-facts/*` | `E3.3` | `agy/gemini-4-neon-high` | `codex/gpt-6.2-astra (high)` |

---

## 3. Целевая таблица владения после Phase 03

| Характеристика | Клетка `apps/messenger` | Клетка `apps/feed` |
|---|---|---|
| **Composer пакеты** | `flexcrm/app-messenger`, `flexcrm/mod-messenger`, `flexcrm/mod-notifications` | `flexcrm/app-feed`, `flexcrm/mod-feed`, `flexcrm/mod-audit` |
| **Директории модулей** | `modules/messenger/Messenger`, `modules/messenger/Notifications` | `modules/feed/Feed`, `modules/feed/Audit` |
| **PSR-4 модулей** | `FlexCrm\Modules\Messenger\`, `FlexCrm\Modules\Notifications\` | `FlexCrm\Modules\Feed\`, `FlexCrm\Modules\Audit\` |
| **Intra-cell Deptrac DAG** | `Notifications -> []`; `Messenger -> [Notifications]` | `Feed -> []`; `Audit -> [Feed]` *(контракт `FeedSubjectErasure`)* |
| **PG 19 схемы (1:1)** | `messenger`, `notifications` | `feed`, `audit`, `integration` |
| **PG 19 роли (10 из 33)** | `messenger_{owner,migrator,maintenance,runtime,worker}` | `feed_{owner,migrator,maintenance,runtime,worker}` |
| **PG `search_path`** | `messenger,notifications,integration,ext,pg_temp` | `feed,audit,integration,ext,pg_temp` |
| **Redis / Reverb** | Prefix `messenger_`; DB 0/1/2 + `reverb_state` DB 4 (`messenger_reverb_`), канал `flexcrm:messenger:reverb` | Prefix `feed_`; DB 0/1/2 (`reverb_state` удалена) |
| **Секреты** | `/run/secrets/messenger/{wire,entitlements,cas,omnichannel,reverb_app_secret}` | `/run/secrets/feed/{wire,entitlements,audit,erasure,webhooks,polls}` |
| **Очереди** | `messenger:{messages,omnichannel,realtime-intents,notifications-dispatch,erasure-purge}` | `feed:{social-fanout,audit-merkle-seal,erasure-152fz,webhooks-outbound,tenant-outbox-relay}` |
| **Контракты** | `contracts/messenger/{openapi.yaml,asyncapi.yaml,wire.json,mcp-tools.json}` | `contracts/feed/{openapi.yaml,asyncapi.yaml,wire.json,mcp-tools.json}` |

---

## 4. Критерии приёмки Phase 03 (`G-CELL-01 .. G-CELL-08`)

1. **`G-CELL-01` (`tools/bin/sync-cells --check`):** `architecture/manifests/cells.json` синхронизирован 1:1 с `apps/*`, `contracts/_shared/*`, `architecture/schemas/*`, `data-ownership.json`, `docker/app.Dockerfile`, `compose.prod.yaml`. Директория `apps/comms/` отсутствует.
2. **`G-CELL-02`:** Попарная дизъюнктность `owned_schemas`, `wire_prefixes`, `redis_prefix`, `secrets_dir`, `queue_namespace`, `module_dirs` между всеми 6 клетками.
3. **`G-CELL-03` (`CellAssertions.php`):** 0 исключений в `CellAssertions` (удалены оба `if ($service['id'] === 'feed')`), 0 `namespace_aliases`, 0 пакетов `axiomasoft/chatom*` в `apps/feed/composer.lock`.
4. **`G-CELL-04`:** Ациклический DAG в `modules.json` и 0 нарушений Deptrac 3.0 во всех 6 конфигах.
5. **`G-CELL-05` (`S17`):** 0 упоминаний продуктовых имён клеток (`central`, `crm`, `files`, `messenger`, `feed`, `comms`, `ai`) и PG-ролей в `packages/*`.
6. **`G-CELL-06` (`RoleMatrixVerifier`):** Полная `5×16` PG-матрица изоляции ролей (`SQLSTATE 42501` на чужие схемы) и отсутствие `comms_social_*` в каталоге ролей.
7. **`G-CELL-07` (`S14`):** Актуальные `architecture/generated/ast-facts/{messenger,feed}.json` от всех 9 AST-коллекторов.
8. **`G-CELL-08`:** Отсутствие `contracts/comms/`, валидность `contracts/{messenger,feed}/*`, `driver === 'sockit'` и все зелёные гейты `G1..G6` в `php apps/feed/artisan sockit:doctor --json`.
