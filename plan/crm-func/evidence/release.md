# F10.3 · Приёмка волны `crm-func` и план отката

- **Карточка:** [F10.3](../phases/phase-10-release/F10.3.md)
- **Профиль:** `m1-mvp`
- **Контур:** Access (`modules/crm/Access`)
- **Базовая ревизия (N−1, первый выпуск):** `4694c8897bc653f048c2502b7de242e9959b7d96`
- **Базовый SHA кандидата до коммита F10.3:** `e5a0247acaa4c314a9c60aa8ce7dc011d1f8f138` (ветка `crm-func/F10.3`)
- **Статус допуска выпуска:** `release_eligible: false` (условная готовность волны; открытые предрелизные блокеры зафиксированы в §4).

## 1. Сводка волны `crm-func` (78 принятых карточек + F10.3 = 79)

| Фаза | Каталог | Карточек | Статус |
|---|---|---:|---|
| 00 · Базовая линия | `phase-00-baseline` | 3 | Принято (F0.1–F0.3) |
| 01 · Фундамент и права | `phase-01-foundation` | 26 | Принято (F1.1–F1.26) |
| 02 · Совместная работа | `phase-02-collaboration` | 6 | Принято (F2.1–F2.6) |
| 03 · Офис и процессы | `phase-03-office` | 6 | Принято (F3.1–F3.6) |
| 04 · Календарь и первый показ | `phase-04-calendar` | 3 | Принято (F4.1–F4.3) |
| 05 · Представления и фильтры | `phase-05-views` | 8 | Принято (F5.1–F5.8) |
| 06 · Продажи и воронки | `phase-06-sales` | 4 | Принято (F6.1–F6.4) |
| 07 · Коммерция и счета | `phase-07-commerce` | 9 | Принято (F7.1–F7.9) |
| 08 · Сайты и формы | `phase-08-sites` | 5 | Принято (F8.1–F8.5) |
| 09 · Подписание и документы | `phase-09-signing` | 6 | Принято (F9.1–F9.6) |
| 10 · Совместимость и выпуск | `phase-10-release` | 3 | F10.1–F10.2 приняты; F10.3 — текущая |
| **Итого** | **11 фаз** | **79** | **78 принято + F10.3** |

Собственных продуктовых миграций в F10.3 нет. Опорные миграции контура Access/Files: `2026_01_01_000001_create_tenant_meta_journal_and_binding.php` (№1) и `2026_12_16_000104_fix_revision_hold_target_lock.php` (№104).

## 2. Привязанные доказательства и их SHA-256

| Артефакт | Назначение | SHA-256 |
|---|---|---|
| [`compatibility.md`](compatibility.md) | F10.1: `contract-compat` против `4694c889`, матрица изоляции 234 ячеек, идемпотентность | `ab978d9c1ad9974a6ed89c09aff5a6a1d7903e806de2e5c97fdf2533538e345a` |
| [`recovery.md`](recovery.md) | F10.1: `pg_dump`/`pg_restore` на PG 19.0 (30 схем, 1044 таблиц, 194 `security_invoker` views, 3562 RLS-политик), обратимость N−1 | `018cccca72ab59c429c0fd876bdf9a94cce26885fd97f34bc34b871c7bdf27c1` |
| [`visual.md`](visual.md) | F10.2: визуальная квалификация (173 утверждения, 63 ячейки `viewport × theme × density`, WCAG 2.2 AA, 200% zoom, 4 негативных теста) | `779abb432f9d36e68c121bae563df2412f8bf0f172da85cb25fe401eb5d1a05e` |
| [`performance.md`](performance.md) | F10.2: бюджеты `/login` (284.4 KiB ≤ 320 KiB), 3 профиля S06, утечки памяти = 0, негативный тест превышения бюджета и откат | `bbe96161809272106c8735be3948949f7bca0b18f869bcc7bbcef24e0e9c34e5` |
| [`first-demo.md`](first-demo.md) | F4.3: сквозной сценарий `Tasks → Projects → Calendar → Files → Messenger/Chatom → Notifications` (без моков; live-прогон S06 требуется до выпуска) | `e2bba7b918888f7e8dce10d96f2d2d7d48ce6f3891dc415ca4f1b07dd87fa0a6` |
| [`baseline.md`](baseline.md) | F0.1: базовая линия | `2f4bef7e63b24744b8e0650137d4f8e9116784e16fe69ee5817cc483a8334a4c` |
| [`catalog.md`](catalog.md) | Каталог модулей и границ | `0b3ca125b3895c1e7aa255e83cf33e2601b244891f31ee6b747cb8acaa6cccfd` |
| [`packages.md`](packages.md) | Привязка пакетов Axioma Soft | `3107e0e7851e52955161f46f116cd00c9df866ef7df2336df5f7f20a6fbafb41` |
| [`routes.md`](routes.md) | Реестр маршрутов | `0eaf15e1d8c5f1a0a2571b6109eebffa82e1a3b18a7e734b3bacece9524f82aa` |
| [`workspace.md`](workspace.md) | Конфигурация рабочего пространства | `a18df6db430557a3fe9c192e3776fafe70df0c003545ae98b952a116a8c703a4` |
| [`F6.1-bounded-rework.md`](F6.1-bounded-rework.md) | Ограниченная доработка F6.1 | `10b477d050860863e72cb817402b8bb24559c3c7ea9257793de7e1ca0d153ee6` |

## 3. Результаты проверок F10.3

Логи и квитанции прогона сохранены в `/home/vostrikov/projects/flexcrm-worktrees/logs/f10-3-verify/`:

1. **`tools/bin/ctx locate Access` и `tools/bin/ctx slice Access --compact`**: выполнены; подтверждены границы `modules/crm/Access`, контракты `contracts/api/v1/paths/access.yaml`, `contracts/crm/wire/access.schema.json`, `contracts/crm/events/access.asyncapi.yaml` и 9 групп таблиц `access.*`. Зафиксированы устаревшие/отсутствующие AST-факты (`ast_facts_stale`: `central`, `crm`, `files`, `ai`; `ast_facts_missing`: `messenger`, `feed`).
2. **`FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=local`**: `passed: true`, `checked_files: 0`, квитанция `local.json`.
3. **`FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=pre-signoff`**: `passed: false`, `release_eligible: false`, `exit_code: 1`, `failed_step: 1` (`runtime-preflight`: в изолированном worktree отсутствует `.private-vendor`). Квитанция `pre.json` (`run_id: 2e224fe0`, `candidate_sha: e5a0247acaa4c314a9c60aa8ce7dc011d1f8f138`) и лог `pre-signoff.log` сохранены.
4. **Контрольный отрицательный тест (§5, подмена SHA на тестовой квитанции)**: выполнен прогон `tools/bin/plan-check --card=plan/crm-func/phases/phase-10-release/F10.3.md --evidence=tampered.receipt.json` с подменённым SHA-256 артефакта; получен отказ (`exit != 0`, fail-closed), после чего повтор с корректной квитанцией `F10.3.receipt.json` прошёл (`passed: true`, `exit: 0`).

## 4. Открытые предрелизные блокеры (держат `release_eligible: false`)

В соответствии с §4 (S00, S10, S13–S16, S18, S21) и §5 выпуск остаётся закрытым до закрытия следующих пунктов:

1. **4 breaking-расхождения в `contracts/messenger/` против базовой линии `4694c889` (S13, владелец: контур Messenger):**
   - `changed_operation:wire:messenger:wire.json:11`
   - `changed_operation:wire:messenger:wire.json:12`
   - `removed_operation:openapi:messenger/openapi.yaml:get /api/v1/discussions/{entityType}/{entityId}/messages`
   - `removed_operation:openapi:messenger/openapi.yaml:post /api/v1/discussions/{entityType}/{entityId}/messages`
   Требуется либо восстановление обратной совместимости в контуре Messenger, либо явное утверждение новой базовой линии N−1 владельцем программы.
2. **Полный 12-шаговый `tools/bin/gate` (S13–S16, владелец: Release / Access):**
   - На чистом release checkout с подключённым `.private-vendor` и экспортированным `FLEXCRM_ACCEPTANCE_BATCH` выполнить `FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=pre-signoff --receipt-out="$RUN/pre.json"` (все 11 шагов `passed`, 0 пропусков, 9 AST-коллекторов, свежие факты по всем 6 ячейкам `central`, `crm`, `files`, `messenger`, `feed`, `ai`).
   - Получить подписи трёх независимых рецензентов (`runtime_pg_ast`, `security_oci_contracts`, `architecture_constitution`) и внешнее подтверждение digest release index.
   - Выполнить `FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out="$RUN/full.json"` с ключом аттестации и получить `release_eligible=true`.
3. **Live-прогон `first-demo.e2e.cjs` на многоячеичном стенде S06 (`CRM_TEST_MODE=product`, владелец: QA / Release):**
   - Зафиксировать фактические счётчики утверждений, кадры и SHA-256 квитанции `F4.3.json` на живом стенде (сейчас в `first-demo.md` зафиксирована готовность сценария без live-прогона).
4. **Разделение имитаторов и внешних интеграций:**
   - Внешние провайдеры оплаты, подписания и доставки уведомлений допускаются только после прохождения их собственных контрактов и отключения локальных имитаторов в production-конфигурации.

## 5. План поэтапного включения и наблюдения

1. **Внутренняя группа (canary):** тенант внутренней команды (`north` / внутренний контур) при включённом мониторинге задержек, ошибок 4xx/5xx, очередей outbox и эпох доступа (`access.acc_epoch_fence`).
2. **Порядок включения флагов (с окном наблюдения перед каждым расширением):**
   1. `crm_views_and_filters` (F05) — чтение и сохранённые виды;
   2. `crm_collaboration_and_calendar` (F02–F04) — задачи, проекты, календарь, файлы;
   3. `crm_sales_and_commerce` (F06–F07) — воронки, сделки, счета;
   4. `crm_sites_and_signing` (F08–F09) — сайты, формы, подписание.
3. **Режим остановки новых отправок при сохранившейся сверке:** при деградации внешнего канала переводится флаг `outbound_dispatch_enabled=false` — новые исходящие отправки блокируются fail-closed, при этом фоновая сверка статусов по `operation_id` (S05/S06) продолжает работать до завершения неопределённых исходов.

## 6. План отката

1. **Отключение флагов в обратном порядке:** `crm_sites_and_signing` → `crm_sales_and_commerce` → `crm_collaboration_and_calendar` → `crm_views_and_filters`.
2. **Возврат приложения на предыдущую сборку (`4694c889`):** допускается поверх текущей схемы БД благодаря наличию 194 совместимых `security_invoker=true` представлений (подтверждено в [`recovery.md`](recovery.md)).
3. **Сохранность данных:** схемы расширений, журнал аудита (`audit.*`), эпохи доступа (`access.acc_epoch_fence`) и записи неопределённых исходов outbox не удаляются и не откатываются деструктивно.
4. **Проверка после отката:** выполнить вход (`/login`), переключение аккаунта, чтение основных сущностей и проверку отсутствия утечек прав для отозванных сессий.
