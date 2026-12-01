# Книга архитектурных решений — Кластер 06: Файлы (`Vaulter*`), Мессенджер (`Chatom`), Лента (`SocKit`), Аудит и Realtime (`decisions/06-files-messenger-feed-and-realtime.md`)

> **Статус:** Заморожено на базе конституции [`plan-new/DECISIONS.md`](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) и синтезов [`07-synthesis-crm-workspaces-boards-files.md`](file:///home/vostrikov/projects/flexcrm/plan-new/artifacts/07-synthesis-crm-workspaces-boards-files.md) / [`08-synthesis-ai-mcp-axioma-packages.md`](file:///home/vostrikov/projects/flexcrm/plan-new/artifacts/08-synthesis-ai-mcp-axioma-packages.md).
> **Базовый контекст репозитория:** `HEAD = 47ff495` (профайлинг клетки `apps/files` выполнен на `HEAD = 276c957` с переносом всех инвариантов и закрытием конфликтов на уровень `47ff495`).
> **Область видимости источников:** документ собран строго из 3 разрешённых первоисточников (`DECISIONS.md`, `artifacts/07`, `artifacts/08`). Детальные колонки БД и сигнатуры внутренних DTO мессенджера/ленты/Reverb, относящиеся к отдельным дистиллятам `artifacts/05-*`, `artifacts/06-*` и `domains/06` (вне текущего чтения), отмечены явно без домысливания.

---

## 0. Контекст на `HEAD 47ff495` и канонические рамки Кластера 06

### 0.1. Топология макро-клеток, схем PG 19 и пакетов `.private-vendor/*`

По `ADR-N07`, `ADR-N08` и Единому закону границ (`DECISIONS.md` §1) единый комбайн `comms` полностью ликвидируется; Кластер 06 распределяется между тремя физически изолированными макро-клетками:

| Клетка (`apps/*`) | Composer / PSR-4 | Модули (`modules/<cell>/<Module>/src/{Domain,Application,Infrastructure,Presentation}`) | Схемы PG 19 (`acc_<hex>`) | Роли PG 19 (5 на клетку) | Исключительное владение `.private-vendor/*` |
|---|---|---|---|---|---|
| **`apps/files`** | `flexcrm/app-files` · `App\` | `DocumentVault`, `OfficeCollab`, `Spreadsheets`, `DocumentTemplates` | `files` | `office_files_{owner,migrator,maintenance,runtime,worker}` | `vaulter`, `vaulter-collaboration`, `vaulter-editor-pro`, `vaulter-sheets`, клиентская часть `vaulter-ai` |
| **`apps/messenger`** | `flexcrm/app-messenger` · `App\` | `modules/messenger/*`, `modules/notifications/*` (PSR-4 `FlexCrm\Modules\<Module>\`) | `messenger`, `notifications` | `messenger_{owner,migrator,maintenance,runtime,worker}` | Все 4 пакета `chatom*` (строго 1 владелец) + клиент `SafeWebhookEgress` (`proxyma` через инфраструктурный адаптер) |
| **`apps/feed`** | `flexcrm/app-feed` · `App\` | `modules/feed/*`, `modules/audit/*` (PSR-4 `FlexCrm\Modules\<Module>\`) | `feed`, `audit` | `feed_{owner,migrator,maintenance,runtime,worker}` | `sockit*` (строго 1 владелец) |

**Обязательная зачистка межклеточного загрязнения на `HEAD`:**
1. Из `apps/feed` и `apps/feed/composer.json` **полностью удаляются** все 4 пакета `axiomasoft/chatom*`, `ChatomFeedStore`, `PgErasureContent` и 2 ошибочных файла стирания `KnowKit` (импортировавшие `Messenger\Infrastructure\Erasure`); удаляются роли `comms_social_*` и схемы `comms.*`.
2. Из `apps/files/composer.json` **удаляется** `agentools/sdk`.
3. В `apps/messenger` устраняются вендорные утечки в доменном/прикладном слое: порт `ProxymaEgress` заменяется на ролевое имя без вендора и суффиксов (целевой нейтральный контракт `SafeWebhookEgress` / `SafeWebhookEgressPort` по `08-synthesis` и `CF-04`), доменный VO `VaulterPointer` заменяется на нейтральный `FileAttachmentRef`.
4. **Закон Deptrac `VendorDomainPackages` (`08-synthesis` §2.1):** любой прямой `use` пространств имён `Vaulter\*`, `Chatom\*`, `SocKit\*`, `Proxyma\*` допустим **строго в `Infrastructure/`** модуля-владельца (`0` импортов в `Domain`, `Application`, `Contracts`).
5. **Генерация `composer.json` (`tools/bin/sync-vendor-repos`):** wildcard `../../.private-vendor/*/*` и `wikimedia/composer-merge-plugin` запрещены; `allowed_consumers` в `architecture/manifests/private-packages.json` физически отсекает `chatom*`/`knowkit*` от `apps/feed` и `agentools/*` от `apps/files`.

### 0.2. Переопределения конституции `DECISIONS.md` над синтезами `#07` и `#08`

При чтении прототипов и схем из `artifacts/07` и `artifacts/08` действуют следующие обязательные приведения к канону `DECISIONS.md`:

| Ось | Что встречалось в `artifacts/07` / `08` | Замороженный канон `DECISIONS.md` (Приоритет 1) |
|---|---|---|
| **GUC в PG 19 (`CF-07`)** | `app.account_id`, `app.tenant_id`, `app.company_id` | Строго **`flexcrm.*`**: `flexcrm.account_id`, `flexcrm.active_company_id`, `flexcrm.company_mode`, `flexcrm.visible_company_ids`, `flexcrm.actor_user_id`, `flexcrm.active_role_id`, `flexcrm.org_scope_ltree` + валидируемые расширенные GUC клеток (`vaulter.tenant_id`, `messenger.erasure_job`). |
| **RLS-политики (`CF-08`)** | Одиночный `FOR ALL` или прямой `current_setting(...)` без `(SELECT ...)` в DDL `#15` | `ENABLE + FORCE ROW LEVEL SECURITY` + **4 раздельные политики** (`FOR SELECT USING`, `FOR INSERT WITH CHECK`, `FOR UPDATE USING ... WITH CHECK`, `FOR DELETE USING`) через `RlsPolicyBuilder` с некоррелированным `(SELECT current_setting(...))` (`InitPlan`). |
| **Wire RPC (`CF-10`, `CF-14`)** | Заголовки `X-FlexCrm-*` / `X-Flex-Wire-*`, `X-Flex-Expected-Entity-Version`, единый endpoint, `clamp(30ms, 150ms)` | Пооперационные URL `POST /internal/v1/<domain>/<resource>/<kebab-action>`, заголовки **`FlexCrm-*` без `X-`** (`FlexCrm-Context`, `FlexCrm-Signature`, `FlexCrm-Content-Digest`, `FlexCrm-Operation-Id`, `FlexCrm-Idempotency-Key`, `FlexCrm-Deadline-Remaining-Ms`, `FlexCrm-Replayed`, `FlexCrm-Contract-Hash` + W3C `traceparent`), **обязательная HMAC-подпись всех 4xx/5xx**, бюджет caller `>= 201ms` / receiver `>= 151ms` (`150ms` резерв). |
| **Ошибки (`ADR-N04`)** | Локальные мапперы (`FilesDomainProblemMapper`) и URN `urn:flexcrm:problem:files:*` | Консолидация в `FlexChassis\Kernel\Problem\DomainProblem` (`urn:flexcrm:error:<domain>:<reason>`, `ProblemCategory`, `errorCode` v2 `<domain>.<snake_reason>`) + проектор `ProblemProjector` (RFC 9457 HTTP + подписанный Wire + MCP `isError: true`, с N−1 адаптером для `problem:files:*`). |
| **MCP имена (`CF-09`)** | Точки в именах (`files.search_nodes`, `office.read_document_excerpt`, `sheets.describe_workbook`, `templates.list_templates`) | Строго `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (`<domain>_<verb>_<noun>`, `<= 64` симв., **0 точек**, напр. `files_search_nodes`, `office_read_document_excerpt`), 100% автогенерация из `#[ExposeMcp]` на `*Action::execute()` / `*Query::execute()`. |
| **Нейминг интерфейсов (`CF-04`)** | `*Port` / `*Interface` (`SafeWebhookEgressPort`, `ApprovedCommandContextResolverInterface`) | Чистые ролевые имена без суффиксов в `packages/sdk` и всех `modules/**` (`EntityAuthority`, `DigestMailer`, `RealtimeBroker`); `*Port` допустим только в `packages/kernel` с версионированными алиасами. |
| **WS-брокер (`CF-13`)** | Centrifugo v6 (`08-synthesis` Conflict 1) | **Laravel Reverb (`:8081`)** — единственный production WebSocket-брокер текущего плана; Centrifugo v6 отклонён для текущего плана. |

---

## `ADR-N26`: Разделение Control/Data-Plane в `apps/files`, 13+ Wire-операций и гибридная синхронизация ACL (`Principal-Group URN` + `entity_acl_mirrors` + 4-vector `pv` fence)

### 1. Контекст и устраняемые дефекты (`HEAD 276c957` → `47ff495`)

Клетка `apps/files` (модули `DocumentVault`, `OfficeCollab`, `Spreadsheets`, `DocumentTemplates` поверх пакетов `vaulter*`) на аудите `HEAD 276c957` содержала критические пробои безопасности, транзакционной дисциплины (`S04`, `S08`, `S21`) и автозагрузки:
1. Открытый дубликат маршрутов `FilesVaultRoutes.php` без middleware `'api'`/`'auth'`.
2. Нарушенный PSR-4 и ручной `spl_autoload_register` + 2 глобальных класса в `bootstrap/providers.php:39-144` (`FilesSheetsScopeServiceProvider` → `SpreadsheetsScopeServiceProvider`, `FilesSheetsTariffCommand` → `SyncSpreadsheetsTariffCommand`), ошибки PSR-4 в `FlexCrmNodeDeletionGuard.php:5` и `FlexCrmSubjectEnumerator.php:5` (`FlexCrm\Modules\DocumentVault\...`), 21 файл слоя `Presentation` внутри `Infrastructure/`, зависимость от `agentools/sdk` в `apps/files/composer.json` (при выключенном auto-discovery `dont-discover: ["*"]`, `S21`).
3. 4 разрозненных рендерера ошибок вместо единого `DomainProblem` + `ProblemProjector`.
4. Жёсткий `protected $connection = 'pgsql';` во всех 7 миграциях (ломал `LaravelTenantMigrationExecutor` для БД `acc_<hex>`), пробелы `FOR UPDATE` / `FOR DELETE` RLS на `doc_templates`, `doc_template_versions`, `doc_render_jobs` и вызовы `current_setting('app.account_id', ...)` без `(SELECT ...)` (`InitPlan`).
5. Жёсткая привязка к удаляемой клетке `'comms'` в `CommitRenderedRevision` и `NodeBatchWireController` вместо `['messenger', 'feed', ...]`.
6. Дубль установки LibreOffice через `apt` в `docker/app.Dockerfile:289-318` без SHA-256 верификации.
7. Только 4 из 13 канонических Wire-операций реализованы на диске, плюс потребность в гибридной модели синхронизации прав и защите Hocuspocus v4 / Univer от устаревших сессий.

### 2. Решение

#### 2.1. Жёсткое разделение Control-Plane (`OperationPipeline`) и Data-Plane (`ZeroTxStream`, S04)

1. **Control-Plane (`OperationPipeline` в `packages/runtime`):**
   - Все JSON-операции клетки (REST, 13+ Wire, 23 MCP) проходят единый конвейер `OperationPipeline` (`Tx0 -> Tx1 -> Tx0`) на `*Action::execute()` / `*Query::execute()` (`#[\NoDiscard]`) с декларативными атрибутами `#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]`.
   - Стек HTTP-защиты: `['api', 'auth:flexcrm', EnsureScopeContext::class, EnforceAppSeat::class, IdleTxGuard::class]`.
   - Демонстрируемые проекции MCP (23 операции из `07-synthesis` §3.3, приведённые к канону `CF-09` без точек): `files_search_nodes`, `files_list_folder`, `files_get_node_meta`, `files_ensure_entity_drive`, `files_create_folder`, `files_move_node` `[HITL]`, `files_update_node_grant` `[HITL]`, `files_place_legal_hold` `[HITL]`, `files_release_legal_hold` `[HITL+SoD]`, `office_search_content`, `office_describe_document`, `office_read_document_excerpt` (`read_token` 900с), `office_propose_document_edit`, `office_commit_document_proposal` `[HITL]`, `office_list_comments`, `office_add_comment`, `sheets_describe_workbook`, `sheets_read_sheet_range` (`read_token` 900с), `sheets_propose_formula_or_values` `[HITL]`, `sheets_export_range_csv` (CWE-1236), `templates_list_templates`, `templates_describe_template_variables`, `templates_render_template_from_entity` `[HITL]` (потолок выдачи каталога `4 000` токенов, `maxOutputTokens: 1024`, серверный HITL через `ConfirmationGate` / `ApprovedCommandContextResolver`).
2. **Data-Plane (`ZeroTxStream`, S04):**
   - Потоковая загрузка TUS `1.0.0` (`HEAD`/`PATCH`, `VerifyTusUploadTokenMiddleware`) и скачивание (`NodeStreamDownloadController`) физически отделены от транзакций БД:
     1. Короткая TX чтения/создания метаданных (`<= 2–3 мс`) → `COMMIT`.
     2. Барьер **`IdleTxGuard::assertZeroTransactions()`** (`DB::transactionLevel() === 0`, немедленный возврат соединения в PgBouncer `transaction mode`).
     3. Однопроходный потоковый конвейер чанками **`4 MiB`** (`4 194 304` байт): `SHA-256` + антивирус `ClamAV 1.5.5` (`zINSTREAM\0`) + шифрование `SegmentedSecretStreamCipher` (XChaCha20-Poly1305) → запись в S3 с заголовком **`If-None-Match: "*"`** (**0 байт открытого текста в S3 и на локальном диске**).
     4. Короткая атомарная TX фиксации метаданных и `scan_status` (`<= 3 мс`).
3. **Изоляция рендеринга и коллаборации (`RendererSandbox`, `Spreadsheets`, `OfficeCollab`):**
   - Образ `cell-files-heavy` (`ADR-N36`): удаление apt-дубля LibreOffice, установка Typst `0.13.1` и LibreOffice `26.2.7` с `downloadarchive.documentfoundation.org` со строгой проверкой `sha256sum --check --strict`.
   - Песочница `env -i bwrap --unshare-all --new-session --die-with-parent` под cgroup v2 `/sys/fs/cgroup/flexcrm_render.slice` (`6 144 MiB`, `memory.swap.max = 0`, пик `5 120 MiB`):
     - пул Typst: `8 × 256 MiB`, `pids.max = 32`, timeout `10s`, PDF/A-2b (`--pdf-standard a-2b`), `--root` + `--input payload=...` после предварительного `FieldRedactor`;
     - пул LibreOffice: `4 × 768 MiB`, `pids.max = 64`, timeout `45s`, изолированный `-env:UserInstallation=file:///tmp/lo_profile_${SLOT_ID}`, батчи до `4` `.docx`; при очереди `> 16` задач возвращается `202 Accepted` (`queued_async`).
   - `Spreadsheets`: `GuardedWorkbookRuntime` (`:3100`), принудительный тип ячейки `t = 4` (Force text) без права на формулы и нейтрализация CSV-инъекций (CWE-1236); в Univer — `unitId` + `univerAPI.getCollaboration().loadSheetAsync(unitId)`.
   - `OfficeCollab`: `strict_profile = true` (браузерный `clientID ∈ [0..2^32-1]` привязан к сокету; серверный одноразовый `clientID` из `(1 << 33) + redis_monotonic_seq`), внеполосные предложения ИИ пишутся в `v_document_suggestions` по `Y.encodeRelativePosition` без мутации `Y.Doc` до акцепта человеком; `files.collab_rooms` (`node_id PK`, `room_generation`) использует create-only сидинг (`INSERT ... ON CONFLICT DO NOTHING`); в `onAuthenticate` валидируется имя комнаты `/^[A-Za-z0-9_-]{24,256}$/`.

#### 2.2. Четыре профиля дисков (`DriveProfile`)

1. `CompanyDrive` (`profile = 'company'`): общий диск L2-компании, права строго на `urn:flex:org:dept:{ltree}`.
2. `PersonalDrive` (`profile = 'personal'`): личные черновики; ссылки из CRM/задач запрещены напрямую — перенос в `ProjectDrive`/`EntityDrive` выполняется без копирования S3-блоба; при событии увольнения `org.employee.offboarded` включается режим `custodian_read` для руководителя и замораживается автоочистка корзины.
3. `ProjectDrive` (`profile = 'project'`): детерминированный `drive_id` (`UUIDv5`), автоструктура слотов `/Документы`, `/Таблицы`, `/Материалы задач`, `/Внешний доступ` (экстранет для `urn:flex:project:{id}:guest`); привязанные папки CRM монтируются виртуальным `shortcut_node` с пересечением Project ACL и CRM ACL.
4. `EntityDrive` (`profile = 'entity'`): привязка документов конкретной бизнес-сущности (`sales.deal:{uuid}` и др.).

#### 2.3. Гибридная синхронизация ACL (`CF-16`): `Principal-Group URN` + `files.entity_acl_mirrors` + 4-векторный `pv` забор

Для устранения как O(N) пересчёта ACL на 50k файлах проекта, так и слепых зон при смене прав сущностей CRM утверждается гибридная схема (`CF-16`):
1. **Групповые URN (`Principal-Group URN`):** на ресурсах и папках один раз назначаются права неизменяемым групповым принципалам (`urn:flex:project:{project_id}:owner|moderator|member|guest`, `urn:flex:org:dept:{ltree}`). При изменении состава проекта или оргструктуры `apps/crm` обновляет членство у себя, инкрементирует `acl_epoch` и через Outbox отправляет компактную дельту в Redis-шину `acl:principal:sync` и локальную реплику `files.acl_principal_memberships`.
2. **Зеркало прав сущностей (`files.entity_acl_mirrors`):** для карточек CRM/задач/умных процессов поддерживается таблица `files.entity_acl_mirrors` с версионным полем `acl_seq` / `acl_version`, синхронизируемая по каноническим доменным событиям `core.entity.{created,acl_changed,transferred_company,merged,archived}.v1` (`ADR-N12`), а при холодном провижининге `files.drives.ensure_entity_drive` поддерживает опциональный pull `expected_acl_seq` до TX.
3. **4-векторный `pv` забор (`FourVectorPermissionVersionService` / `4-Vector Fence`):** для живых сессий Hocuspocus v4, Univer и `files.documents.get_read_snapshot` вычисляется композитный вектор версий прав (учитывающий идентичность, `AppSeat` эпоху, `acl_epoch` групповых URN и `acl_seq` зеркала сущности). Расхождение `acl_epoch` / `pv` разрывает WebSocket-сессии Hocuspocus / Univer за **`< 200 мс`**, а в состоянии `read` или `LegalHold` выставляет `readOnly = true` и блокирует компакцию и удаление версий.

#### 2.4. Точные контракты 13+ Wire-операций (`contracts/files/wire-operations.json`)

Все Wire-операции подчиняются `CF-10` и `CF-14`: транспорт `POST /internal/v1/files/<resource>/<kebab-action>`, заголовки `FlexCrm-*` (без `X-`), HMAC-подпись на 100% ответов (вкл. 4xx/5xx), бюджет `WireDeadlineBudget` (`>= 201ms` caller / `>= 151ms` receiver; целевой SLO `<= 150ms` без жёсткого `clamp(30, 150)`), RFC 8785 JCS-идемпотентность и транзакционная проверка RLS с `InitPlan` `(SELECT nullif(current_setting('flexcrm.account_id', true), '')::uuid)`.

**13 базовых Wire-операций ядра `apps/files`:**

| № | Wire Operation ID | Статус (`276c957`) | Разрешённые `caller_service` | Идемпотентность (RFC 8785 JCS) | Авторизация, TX-бюджет и S04 | Коды ошибок RFC 9457 (v2 `DomainProblem` + N−1 `problem:files:*`) |
|---:|---|---|---|---|---|---|
| 1 | `files.nodes.get_meta_batch` | Есть (фикс `'comms'`) | `messenger`, `feed`, `crm`, `ai`, `search`, `audit`, `verticals` | Read-only | `FlexCrmDrivePermissionGuard::filterReadable()` + RLS; 1 Read (`<= 5мс`), 0 S3 I/O | `invalid_batch_size` (400), `tenant_mismatch` (403) |
| 2 | `files.nodes.detach_pointers` | Есть (фикс `'comms'`) | `messenger`, `feed`, `crm`, `verticals` | JCS `(account_id, owner_cell, owner_entity_id, pointer_ids)`, 24ч | `owner_cell === caller_service` + `LegalHold`; 1 PG TX (`<= 5мс`), S3 GC async | `blocked_by_legal_hold` (423), `caller_cell_forbidden` (403) |
| 3 | `files.nodes.copy_to_entity_drive` | Есть (фикс `'comms'`) | `messenger`, `feed`, `crm`, `ai`, `templates` | JCS `(account_id, source_node_id, target_entity, target_folder)`, 24ч | Read source + `files.nodes.create` target; 1 PG TX (CoW `blob_id`, 0 S3 копий) | `source_not_found` (404), `quota_exceeded` (507), `access_denied` (403) |
| 4 | `files.revisions.commit_rendered` | Есть (фикс `'comms'`) | `templates`, `messenger`, `feed`, `crm`, `verticals` | JCS `(account_id, render_job_id, target_node_id)`, 24ч | `ApprovedCommandContextResolver` + `LegalHold`; 1 PG TX (`<= 6мс`) | `blocked_by_legal_hold` (423), `blob_not_clean` (422), `occ_conflict` (409) |
| 5 | `files.drives.ensure_entity_drive` | Новый (P0) | `core`, `crm`, `messenger`, `feed`, `templates`, `verticals` | `ON CONFLICT` + JCS, 24ч | Read/Write в `entity_acl_mirrors`; опц. pull `expected_acl_seq` до TX → 1 PG TX (`<= 8мс`) | `unknown_drive_profile` (422), `entity_archived` (409), `access_denied` (403) |
| 6 | `files.uploads.create_session` | Новый (P0) | `messenger`, `feed`, `crm`, `ai`, `verticals` | JCS `(account_id, caller_service, client_upload_key, byte_size, sha256)`, 2ч | Делегированная загрузка + квота + `AppSeat`; 1 PG TX (`<= 4мс`), 0 S3/ClamAV I/O | `quota_exceeded` (507), `mime_not_allowed` (415), `payload_too_large` (413) |
| 7 | `files.blobs.bind_pointer` | Новый (P0) | `messenger`, `feed`, `crm`, `templates`, `verticals` | JCS `(account_id, caller_service, owner_entity_id, blob_id)`, 24ч | `blob.account_id === ScopeContext.accountId`, `owner_cell`, `scan_status=clean`, `sha256`; 1 PG TX (`<= 4мс`) | `blob_scan_pending` (425), `blob_infected` (422), `sha256_mismatch` (422), `blob_not_found` (404) |
| 8 | `files.legal_hold.place` | Новый (P0) | `compliance`, `accounting`, `legal`, `crm`, `core` | JCS `(account_id, scope_type, scope_id, hold_category, external_ref)`, 7д | `files.legal_hold.place` + `AppSeat`; 1 PG TX (`<= 6мс`) + Outbox `placed.v1` | `insufficient_capability` (403), `invalid_retention_period` (422), `target_already_erased` (410) |
| 9 | `files.legal_hold.evaluate_batch` | Новый (P0) | `compliance`, `core`, `crm`, `messenger`, `accounting` | Read-only (до 500 целей) | Системный скоуп или `files.legal_hold.read`; 1 Read CTE (`<= 8мс`) | `batch_limit_exceeded` (400), `tenant_mismatch` (403) |
| 10 | `files.documents.get_read_snapshot` | Новый (P0) | `ai`, `search`, `crm` | Read-only (AEAD `read_token`, TTL 900с) | `documents.read` + FLS + 4-Vector Fence; RPC в `vaulter-collab-hub` вне write TX | `document_not_found` (404), `access_denied` (403), `cursor_out_of_range` (416) |
| 11 | `files.documents.apply_proposal` | Новый (P0) | `ai` | JCS `(account_id, node_id, proposal_id)`, 24ч | `ApprovedCommandContextResolver` (+ HITL для `commit`); hub вне TX → PG `v_document_suggestions` | `read_token_expired` (401), `occ_revision_conflict` (409), `anchor_text_drifted` (409), `blocked_by_legal_hold` (423) |
| 12 | `files.nodes.request_erasure` | Новый (P0) | `compliance`, `core` | JCS `(account_id, orchestrator_run_id, subject_person_id)`, 30д | `compliance` + `compliance.erasure.execute`; Фаза 1 TX (DEK shred + Hold), Фаза 2 S3 Purge | `invalid_subject_scope` (422), `erasure_already_in_progress` (409) |
| 13 | `files.nodes.get_erasure_status` | Новый (P0) | `compliance`, `audit` | Read-only | `compliance.erasure.read`; 1 Read Query (`<= 3мс`) | `erasure_job_not_found` (404) |

**Сопутствующие операции расширения (`13+`, из синтезов `#07` §4 и `#08` §1.5):**
- `files.acl.evaluate_batch` — онлайн батч-проверка прав на top-40 чанков RAG (`KnowledgeRag`, 0 мс лага отзыва прав, silent exclusion).
- `files.nodes.create_collab_document`, `files.nodes.create_univer_sheet`, `files.templates.render_to_folder`, `files.nodes.promote_from_personal_drive` — операции `ProjectDrive` / `PersonalDrive` / `OfficeCollab` (`#19`, `07-synthesis` §4 конфликт 4), добавляемые в `contracts/files/wire-operations.json` по мере интеграции `Projects` и `PersonalDrive` (с выравниванием сигнатуры `ensure_entity_drive` под единую каноническую схему ниже).

**Точные JSON-схемы (2020-12) 9 новых Wire-операций (`07-synthesis` §3.2):**

```json
{
  "files.drives.ensure_entity_drive": {
    "idempotency": { "mode": "jcs_payload_hash", "ttl_seconds": 86400 },
    "allowed_callers": ["core", "crm", "messenger", "feed", "templates", "verticals"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["entity_type", "entity_id"],
      "properties": {
        "entity_type": { "type": "string", "pattern": "^[a-z][a-z0-9_]*(\\.[a-z][a-z0-9_]*)+$" },
        "entity_id": { "type": "string", "format": "uuid" },
        "drive_profile_code": { "type": ["string", "null"], "maxLength": 64 },
        "entity_display_name": { "type": "string", "maxLength": 255 },
        "expected_acl_seq": { "type": ["integer", "null"], "minimum": 0 }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["drive_id", "root_folder_id", "subfolders", "acl_seq", "created_now"],
      "properties": {
        "drive_id": { "type": "string", "format": "uuid" },
        "root_folder_id": { "type": "string", "format": "uuid" },
        "subfolders": {
          "type": "array",
          "items": {
            "type": "object",
            "required": ["slot_key", "name", "folder_id"],
            "properties": {
              "slot_key": { "type": "string" },
              "name": { "type": "string" },
              "folder_id": { "type": "string", "format": "uuid" }
            }
          }
        },
        "acl_seq": { "type": "integer" },
        "created_now": { "type": "boolean" }
      }
    }
  },
  "files.uploads.create_session": {
    "idempotency": { "mode": "jcs_payload_hash", "ttl_seconds": 7200 },
    "allowed_callers": ["messenger", "feed", "crm", "ai", "verticals"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["client_upload_key", "file_name", "mime_type", "byte_size", "expected_sha256"],
      "properties": {
        "client_upload_key": { "type": "string", "minLength": 8, "maxLength": 128 },
        "file_name": { "type": "string", "minLength": 1, "maxLength": 255 },
        "mime_type": { "type": "string", "maxLength": 127 },
        "byte_size": { "type": "integer", "minimum": 1, "maximum": 5368709120 },
        "expected_sha256": { "type": "string", "pattern": "^[a-f0-9]{64}$" },
        "target_folder_id": { "type": ["string", "null"], "format": "uuid" }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["upload_session_id", "blob_id", "protocol", "tus_endpoint", "upload_token", "chunk_size_bytes", "expires_at"],
      "properties": {
        "upload_session_id": { "type": "string", "format": "uuid" },
        "blob_id": { "type": "string", "format": "uuid" },
        "protocol": { "type": "string", "enum": ["tus-1.0.0"] },
        "tus_endpoint": { "type": "string", "format": "uri" },
        "upload_token": { "type": "string" },
        "chunk_size_bytes": { "type": "integer", "const": 4194304 },
        "expires_at": { "type": "string", "format": "date-time" }
      }
    }
  },
  "files.blobs.bind_pointer": {
    "idempotency": { "mode": "jcs_payload_hash", "ttl_seconds": 86400 },
    "allowed_callers": ["messenger", "feed", "crm", "templates", "verticals"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["upload_session_id", "blob_id", "expected_sha256", "owner_entity_type", "owner_entity_id"],
      "properties": {
        "upload_session_id": { "type": "string", "format": "uuid" },
        "blob_id": { "type": "string", "format": "uuid" },
        "expected_sha256": { "type": "string", "pattern": "^[a-f0-9]{64}$" },
        "owner_entity_type": { "type": "string", "maxLength": 64 },
        "owner_entity_id": { "type": "string", "format": "uuid" },
        "subject_person_ids": { "type": "array", "items": { "type": "string", "format": "uuid" }, "maxItems": 50 }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["pointer_id", "blob_id", "sha256_plain", "byte_size", "mime_type", "scan_status", "bound_at"],
      "properties": {
        "pointer_id": { "type": "string", "format": "uuid" },
        "blob_id": { "type": "string", "format": "uuid" },
        "sha256_plain": { "type": "string" },
        "byte_size": { "type": "integer" },
        "mime_type": { "type": "string" },
        "scan_status": { "type": "string", "const": "clean" },
        "bound_at": { "type": "string", "format": "date-time" }
      }
    }
  },
  "files.documents.get_read_snapshot": {
    "idempotency": { "mode": "none_readonly" },
    "allowed_callers": ["ai", "search", "crm"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["node_id"],
      "properties": {
        "node_id": { "type": "string", "format": "uuid" },
        "block_cursor": { "type": ["string", "null"] },
        "max_blocks": { "type": "integer", "minimum": 1, "maximum": 200, "default": 50 },
        "max_token_budget": { "type": "integer", "minimum": 256, "maximum": 12000, "default": 4000 }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["node_id", "revision_id", "read_token", "read_token_expires_at", "blocks", "has_more"],
      "properties": {
        "node_id": { "type": "string", "format": "uuid" },
        "revision_id": { "type": "integer", "minimum": 1 },
        "read_token": { "type": "string" },
        "read_token_expires_at": { "type": "string", "format": "date-time" },
        "blocks": {
          "type": "array",
          "items": {
            "type": "object",
            "required": ["block_id", "block_type", "text", "yjs_anchor_start", "yjs_anchor_end"],
            "properties": {
              "block_id": { "type": "string" },
              "block_type": { "type": "string" },
              "text": { "type": "string" },
              "yjs_anchor_start": { "type": "string" },
              "yjs_anchor_end": { "type": "string" }
            }
          }
        },
        "next_block_cursor": { "type": ["string", "null"] },
        "has_more": { "type": "boolean" }
      }
    }
  },
  "files.documents.apply_proposal": {
    "idempotency": { "mode": "jcs_payload_hash", "ttl_seconds": 86400 },
    "allowed_callers": ["ai"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["node_id", "proposal_id", "read_token", "base_revision_id", "apply_mode", "operations"],
      "properties": {
        "node_id": { "type": "string", "format": "uuid" },
        "proposal_id": { "type": "string", "format": "uuid" },
        "read_token": { "type": "string", "minLength": 32 },
        "base_revision_id": { "type": "integer", "minimum": 1 },
        "apply_mode": { "type": "string", "enum": ["suggestion", "commit"] },
        "approval_ticket": { "type": ["string", "null"] },
        "rationale": { "type": "string", "maxLength": 1000 },
        "operations": {
          "type": "array",
          "minItems": 1,
          "maxItems": 50,
          "items": {
            "type": "object",
            "required": ["op", "target_block_id", "quoted_text", "replacement_markdown"],
            "properties": {
              "op": { "type": "string", "enum": ["replace_span", "insert_after_block", "delete_span"] },
              "target_block_id": { "type": "string" },
              "quoted_text": { "type": "string" },
              "replacement_markdown": { "type": "string" }
            }
          }
        }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["proposal_id", "applied_mode", "result_revision_id", "suggestion_ids"],
      "properties": {
        "proposal_id": { "type": "string", "format": "uuid" },
        "applied_mode": { "type": "string", "enum": ["suggestion", "commit"] },
        "result_revision_id": { "type": "integer" },
        "suggestion_ids": { "type": "array", "items": { "type": "string", "format": "uuid" } }
      }
    }
  }
}
```
*(Схемы `files.legal_hold.*` и `files.nodes.*erasure*` приведены в `ADR-N27` ниже.)*

### 3. Отвергнутые альтернативы
1. **Сетевой I/O S3/ClamAV/Collab внутри транзакции PG:** отвергнут как прямой нарушитель `S04` (удержание соединений PgBouncer, деградация пула).
2. **Только `files.entity_acl_mirrors` (`#15`) ИЛИ только `Principal-Group URN` (`#19`):**
   - чистые зеркала дают взрыв O(N) при массовом изменении участников проекта на 50k файлов;
   - чистые групповые URN не покрывают унаследованные права карточек CRM и моментальный `pv` забор в Hocuspocus/Univer.
3. **Раздельные `FilesDriveRoutes`/`FilesVaultRoutes` без `OperationPipeline` и 4 локальных рендерера ошибок:** отвергнуто (`ADR-N03`, `ADR-N04`).
4. **Дублирующие MCP-инструменты `drive.*` из `#19` и точечные имена `files.search_nodes`:** отвергнуто в пользу единого автогенерируемого каталога из `#[ExposeMcp]` без точек (`CF-09`).

### 4. Тесты и гейты верификации
- **SPI & Contract (`08-synthesis` §2.3):** `VaulterStorageAndWireSpiTest`, `VaulterCollabStrictSessionSpiTest`, `VaulterDocxAndSuggestionsSpiTest`, `VaulterSheetsWorkbookAclSpiTest`, `VaulterAiDelegationAndWakeupSpiTest`.
- **Adversarial & Reliability (`08-synthesis` §2.5, `07-synthesis` §3.1):**
  - `CI-AI-03`: отзыв ACL папки Vaulter с деградацией в `EVIDENCE_NOT_FOUND` за `<= 2с` (и `< 200мс` разрыв WS-сессий по `acl_epoch` / `pv`).
  - `CI-AI-11`: проверка `IdleTxGuard::assertZeroTransactions()` / 0 сетевого I/O внутри `DB::transaction()` в `ZeroTxStream` и `vaulter-collab-hub`.
  - `CI-AI-13`: `v_ai_run_delegations` TTL `<= 900s` + Yjs `strict_profile = true` и `v_document_suggestions` без мутации основного `Y.Doc`.
  - `CI-AI-09` + RLS-тест на `files.*`: 64-поточный PgBouncer `transaction mode`, `ENABLE + FORCE RLS` с 4 покоммандовыми политиками `RlsPolicyBuilder` и `InitPlan` `flexcrm.account_id`.
  - Deptrac `VendorDomainPackages` (`0` утечек `Vaulter\*` вне `Infrastructure/` и `0` зависимостей от `agentools/*` в `apps/files`).

---

## `ADR-N27`: Двухфазная машина 152-ФЗ vs 402-ФЗ (`LegalHold` + крипто-шреддинг DEK + PITR `S12`)

### 1. Контекст

Между двумя федеральными законами РФ возникает прямая юридическая коллизия:
- **152-ФЗ (ст. 21):** требует уничтожения ПДн субъекта за **`10` рабочих дней** (ч. 3, ч. 5.1) либо **`30` дней** (ч. 4, ч. 5).
- **402-ФЗ (ст. 29) и Приказ Росархива № 236:** требуют обязательного хранения первичных учётных и архивных документов (`КС-2`, `КС-3`, `УПД`, табель `Т-13`, договоры) **`>= 5` лет** (по договорам залога — **`10` лет**).
- **Ч. 6 ст. 21 152-ФЗ:** если уничтожение ПДн в установленный срок невозможно в силу иных ФЗ, ПДн подлежат **блокированию** (карантину) до отпадения законного основания удержания.

При этом физическое удаление блоба из S3 до прохождения горизонта резервного копирования/PITR нарушает инвариант `S12` (потеря воспроизводимости и коллизия при откате кластера) либо оставляет некриптографически удалённые копии ключей DEK в бэкапах, что лишает крипто-шреддинг статуса `Purge` по **NIST SP 800-88 Rev. 2**.

### 2. Решение

#### 2.1. Двухфазная машина состояний (`files.legal_holds`, `files.erasure_jobs`, `files.erasure_job_items`)

1. **Инвентаризация субъекта:**
   `PgLegalHoldRepository::evaluateBatch()` делит объекты субъекта, собранные через `FlexCrmSubjectEnumerator` и `files.blob_pointers` (GIN-индекс по `subject_person_ids`), на две непересекающиеся ветки: удерживаемые и неудерживаемые.
2. **Ветка 1 — Удерживаемые объекты (`402-ФЗ` / судебные / налоговые):**
   - Элемент переводится в статус **`blocked_by_legal_hold`**: скрывается из поиска и ИИ/RAG, ключи DEK сохраняются.
   - Снятие удержания (`ReleaseLegalHoldAction` или истечение `retain_until`) подчиняется **строгому SoD**:
     - на уровне БД `CHECK (released_by_user_id <> placed_by_user_id)`;
     - обязательные `release_reason` `>= 20` символов и `dual_control_approver_id`;
     - **запрет `FOR DELETE` политики RLS** на `files.legal_holds` (записи удержаний не удаляются, только закрываются).
   - Событие `files.legal_hold.released.v1` автоматически переводит связанные элементы обратно в `PendingEval` для доуничтожения по 152-ФЗ.
3. **Ветка 2 — Неудерживаемые объекты (Двухфазное уничтожение, `S12`):**
   - **Фаза 1 (`<= 10 мс` в PG TX):** немедленный крипто-шреддинг: `dek_wrapped = NULL`, зачистка ПДн в метаданных, фиксация `dek_shred_lsn PG_LSN` → переход в **`awaiting_pitr_horizon`**. Поскольку `ZeroTxStream` гарантирует отсутствие plaintext на диске/в S3, а резервные копии не хранят открытый DEK после вытеснения из окна PITR, достигается критерий `Purge` по NIST SP 800-88 Rev. 2.
   - **Фаза 2 (строго после `NOW() > pitr_safe_after`, барьер `S12`):** воркер выполняет физический `S3 DeleteObject` + верифицирует **`HeadObject = 404`** (`s3_purged`) и выпускает 2 документа по **Приказу РКН от 28.10.2022 № 179** (срок хранения `>= 3` лет):
     - `rkn179_log_extract_jsonb` (выгрузка из журнала ИСПДн);
     - `rkn179_act_node_id` (Акт об уничтожении ПДн, подписанный ЭП по 63-ФЗ).

#### 2.2. Точные JSON-схемы (2020-12) 4 Wire-контрактов удержания и стирания (`07-synthesis` §3.2)

```json
{
  "files.legal_hold.place": {
    "idempotency": { "mode": "jcs_payload_hash", "ttl_seconds": 604800 },
    "allowed_callers": ["compliance", "accounting", "legal", "crm", "core"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["scope_type", "scope_id", "hold_category", "legal_basis_code", "reason"],
      "properties": {
        "scope_type": { "type": "string", "enum": ["node", "folder_subtree", "entity_drive"] },
        "scope_id": { "type": "string", "format": "uuid" },
        "hold_category": { "type": "string", "enum": ["402fz_accounting_primary", "litigation", "tax_audit", "regulatory_investigation"] },
        "legal_basis_code": { "type": "string", "examples": ["402-FZ-ART-29-5Y", "ROSARKHIV-236-ART-439-10Y", "ARBITR-CASE"] },
        "reason": { "type": "string", "minLength": 15, "maxLength": 2000 },
        "external_reference": { "type": ["string", "null"], "maxLength": 128 },
        "retain_until": { "type": ["string", "null"], "format": "date-time" }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["hold_id", "status", "placed_at", "retain_until"],
      "properties": {
        "hold_id": { "type": "string", "format": "uuid" },
        "status": { "type": "string", "const": "active" },
        "placed_at": { "type": "string", "format": "date-time" },
        "retain_until": { "type": ["string", "null"], "format": "date-time" }
      }
    }
  },
  "files.legal_hold.evaluate_batch": {
    "idempotency": { "mode": "none_readonly" },
    "allowed_callers": ["compliance", "core", "crm", "messenger", "accounting"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["targets"],
      "properties": {
        "targets": {
          "type": "array",
          "minItems": 1,
          "maxItems": 500,
          "items": {
            "type": "object",
            "required": ["target_type", "target_id"],
            "properties": {
              "target_type": { "type": "string", "enum": ["node", "blob_pointer", "entity_drive"] },
              "target_id": { "type": "string", "format": "uuid" }
            }
          }
        }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["results"],
      "properties": {
        "results": {
          "type": "array",
          "items": {
            "type": "object",
            "required": ["target_type", "target_id", "is_blocked", "active_holds"],
            "properties": {
              "target_type": { "type": "string" },
              "target_id": { "type": "string", "format": "uuid" },
              "is_blocked": { "type": "boolean" },
              "active_holds": {
                "type": "array",
                "items": {
                  "type": "object",
                  "required": ["hold_id", "hold_category", "legal_basis_code", "retain_until"],
                  "properties": {
                    "hold_id": { "type": "string", "format": "uuid" },
                    "hold_category": { "type": "string" },
                    "legal_basis_code": { "type": "string" },
                    "retain_until": { "type": ["string", "null"], "format": "date-time" }
                  }
                }
              }
            }
          }
        }
      }
    }
  },
  "files.nodes.request_erasure": {
    "idempotency": { "mode": "jcs_payload_hash", "ttl_seconds": 2592000 },
    "allowed_callers": ["compliance", "core"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["orchestrator_run_id", "legal_basis", "statutory_deadline_at"],
      "properties": {
        "orchestrator_run_id": { "type": "string", "format": "uuid" },
        "subject_person_id": { "type": ["string", "null"], "format": "uuid" },
        "explicit_node_ids": { "type": "array", "items": { "type": "string", "format": "uuid" }, "maxItems": 5000 },
        "legal_basis": { "type": "string", "enum": ["152fz_art21_p3_unlawful", "152fz_art21_p4_purpose_met", "152fz_art21_p5_consent_revoked", "152fz_art21_p5_1_subject_demand"] },
        "statutory_deadline_at": { "type": "string", "format": "date-time" }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["erasure_job_id", "state", "total_matched_items", "shredded_immediately_count", "blocked_by_legal_hold_count", "pitr_safe_after"],
      "properties": {
        "erasure_job_id": { "type": "string", "format": "uuid" },
        "state": { "type": "string", "enum": ["nothing_matched", "awaiting_pitr_horizon", "blocked_by_legal_hold", "partially_blocked_awaiting_pitr"] },
        "total_matched_items": { "type": "integer" },
        "shredded_immediately_count": { "type": "integer" },
        "blocked_by_legal_hold_count": { "type": "integer" },
        "pitr_safe_after": { "type": ["string", "null"], "format": "date-time" }
      }
    }
  },
  "files.nodes.get_erasure_status": {
    "idempotency": { "mode": "none_readonly" },
    "allowed_callers": ["compliance", "audit"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["erasure_job_id"],
      "properties": {
        "erasure_job_id": { "type": "string", "format": "uuid" }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["erasure_job_id", "orchestrator_run_id", "state", "counts", "blocked_items", "rkn_order_179_evidence"],
      "properties": {
        "erasure_job_id": { "type": "string", "format": "uuid" },
        "orchestrator_run_id": { "type": "string", "format": "uuid" },
        "state": { "type": "string", "enum": ["nothing_matched", "awaiting_pitr_horizon", "s3_purging", "completed", "blocked_by_legal_hold", "partially_completed_blocked_by_hold", "failed_retryable"] },
        "counts": {
          "type": "object",
          "required": ["total", "dek_shredded", "s3_purged", "blocked_by_hold"],
          "properties": {
            "total": { "type": "integer" },
            "dek_shredded": { "type": "integer" },
            "s3_purged": { "type": "integer" },
            "blocked_by_hold": { "type": "integer" }
          }
        },
        "blocked_items": {
          "type": "array",
          "items": {
            "type": "object",
            "required": ["node_id", "hold_ids", "earliest_retain_until"],
            "properties": {
              "node_id": { "type": "string", "format": "uuid" },
              "hold_ids": { "type": "array", "items": { "type": "string", "format": "uuid" } },
              "earliest_retain_until": { "type": ["string", "null"], "format": "date-time" }
            }
          }
        },
        "rkn_order_179_evidence": {
          "type": ["object", "null"],
          "properties": {
            "ispdn_log_extract_id": { "type": "string", "format": "uuid" },
            "destruction_act_node_id": { "type": ["string", "null"], "format": "uuid" },
            "completed_at": { "type": "string", "format": "date-time" }
          }
        }
      }
    }
  }
}
```

### 3. Отвергнутые альтернативы
1. **Немедленное физическое удаление из S3 в синхронном запросе 152-ФЗ без ожидания `pitr_safe_after`:** нарушает `S12` (неконсистентность при PITR-восстановлении и риск нарушения 402-ФЗ при невычисленных удержаниях).
2. **Безусловный отказ на весь запрос стирания при наличии хотя бы 1 документа под 402-ФЗ:** нарушает ст. 21 152-ФЗ в отношении остальных не-удерживаемых файлов субъекта (`partially_blocked_awaiting_pitr` обязателен).
3. **Односторонняя очистка метаданных без `dek_wrapped = NULL` и `HeadObject = 404` / актов по Приказу РКН № 179:** не соответствует требованиям доказуемого уничтожения ПДн и NIST SP 800-88 Rev. 2 `Purge`.

### 4. Тесты и гейты верификации
- Проверка двухфазного цикла: `files.nodes.request_erasure` при смешанном наборе (часть файлов под `402fz_accounting_primary`, часть свободна) → немедленный `dek_wrapped = NULL` и `dek_shred_lsn` для свободных (`awaiting_pitr_horizon`), блокировка удерживаемых (`blocked_by_legal_hold`), невыполнение `S3 DeleteObject` до `NOW() > pitr_safe_after`, успешный `HeadObject = 404` после окна PITR и формирование `rkn179_log_extract_jsonb` + `rkn179_act_node_id`.
- Проверка SoD на `files_release_legal_hold`: отклонение при `released_by_user_id === placed_by_user_id` (и на уровне БД `CHECK`), длине `release_reason < 20`, попытке `DELETE` из `files.legal_holds` (RLS-запрет) и автоматический возврат объекта в `PendingEval` по `files.legal_hold.released.v1`.
- Сквозная связка с `CI-AI-14`: параллельное уничтожение дистиллятов и ПДн через `ai.knowkit.purge_subject` и проверка отсутствия утечек при поиске.

---

## `ADR-N28`: Рефакторинг `EntityDiscussions` в `apps/messenger`, `read_only_merged`, барьер `internal_whisper`, `NotificationOutboxWorker` и `DigestMailer` (`S05`)

### 1. Контекст

В `apps/messenger` (`modules/messenger/` + `modules/notifications/`, владелец 4 пакетов `chatom*`, схемы `messenger` и `notifications`) и сопряжённой клетке `apps/feed` (`modules/feed/` + `modules/audit/`, владелец `sockit*`, схемы `feed` и `audit`) выявлены следующие архитектурные дефекты на `HEAD`:
1. Использование вечного флага `is_revoked` в подписках обсуждений сущностей (`EntityDiscussions`): временная смена активной роли или временная приостановка/перенос `AppSeat` безвозвратно отзывала подписку, ломая последующее восстановление доступа при возврате роли или лицензии.
2. Конфликт при слиянии сущностей (`core.entity.merged.v1` / `entity.merged`, `CF-15`): слияние истории чатов (`#6`) рисковало смешать переписки разных контекстов и могло молча раскрыть закрытые сообщения источника пользователям целевой сущности без проверки ACL цели.
3. Риск утечки внутренних комментариев («шёпота» сотрудников) во внешние омниканальные каналы при отправке через шлюз `Proxyma` / `ExternalEgress`.
4. Наличие вендорных имён в Application/Domain мессенджера (`ProxymaEgress`, `VaulterPointer`) и отсутствие унифицированного батчевого воркера уведомлений + `S05`-идемпотентного конвейера дайджест-писем.

### 2. Решение

#### 2.1. Четырёхфазный автомат подписок `EntityDiscussions`
Заменяет бинарный вечный бан `is_revoked` на обратимую 4-фазную машину состояний:
- **`active`** — действующая подписка участника на обсуждение сущности;
- **`suspended_by_role`** — временная приостановка при смене активной роли (`|active_roles| = 1`, `ADR-N18`) или отзыве доменного права/ACL; автоматически или детерминированно реактивируется в `active` при возврате необходимой роли/права;
- **`suspended_by_seat`** — временная приостановка при потере/исчерпании/заморозке `AppSeat` (`ADR-N20`/`ADR-N23`); при восстановлении/переносе места подписка восстанавливается без потери привязки;
- **`revoked`** — терминальный явный отзыв (отписка, ручное исключение администратором, прекращение допуска), не подлежащий автоматической реактивации.

#### 2.2. Режим `read_only_merged` при слиянии сущностей (`CF-15`)
При получении события `entity.merged` (`core.entity.merged.v1` от `EntityAuthority` / `Sales`):
1. Канал обсуждения сущности-источника **переводится в статус `read_only_merged`** (новые сообщения в нём запрещены, добавляется ссылка-переход на целевую сущность).
2. **История сообщений НЕ переносится** в канал целевой сущности.
3. Видимость исторического канала источника **НЕ расширяется** автоматически на участников целевой сущности: чтение архивной ленты источника возможно исключительно при прохождении проверки ACL целевой и исходной границ (`EntityAuthority` / RLS).

#### 2.3. Схемный барьер `internal_whisper` перед `Proxyma` (`ExternalEgress`)
1. Сообщения/заметки с классификатором `internal_whisper` (внутренние обсуждения команды в омниканальном треде с внешним клиентом) жёстко отделяются схемно-типовым барьером **до** передачи в транспорт внешнего egress (`SafeWebhookEgress` / `Proxyma`).
2. Адаптер внешнего egress в `apps/messenger` аппаратно отклоняет доставку любых записей/событий с признаком `internal_whisper`, гарантируя невозможность утечки внутреннего шёпота наружу через вебхуки, мессенджеры или email-ответы.
3. Все обращения к внешнему шлюзу в `Domain`/`Application` выражаются через чистый интерфейс без вендорного префикса (`SafeWebhookEgress` в `Modules\Messenger\*\Infrastructure\` поверх `Proxyma`, согласно `CF-04` и `08-synthesis` §2.3 #11), а вложения ссылаются через `FileAttachmentRef` вместо `VaulterPointer`.

#### 2.4. Батчевый `NotificationOutboxWorker`, `DigestMailer` (`S05`) и межклеточные контракты
1. **`NotificationOutboxWorker`:** вычитывает события из локального outbox мессенджера/уведомлений (схемы `messenger`, `notifications`) пачками без сетевого I/O внутри транзакций БД (`S04`, `S06` с fencing воркеров и удержанием неопределённых исходов).
2. **`DigestMailer` (`S05`, `CF-04`):**
   - Интерфейс называется строго `DigestMailer` (без суффиксов `*Port`/`*Interface`, `DECISIONS.md` §1).
   - Отправка дайджестов строго следует инварианту **`S05`**: намерение отправки и уникальный `operation_id` фиксируются (persist intent) в БД **до** выполнения удалённого SMTP/egress-эффекта, а при сбоях и повторах выполняется сверка (reconcile) по `operation_id` без дублирования писем.
3. **Межклеточные границы с `apps/ai` и `apps/files`:**
   - AI-карточки и блоки рассуждений (`agentools.ai-citation`, `artifact-ref`, `action-ref`) принимаются от `apps/ai` исключительно через Wire-контракт `messenger.messages.append_structured_blocks` (`08-synthesis` §1.3, 0 прямых SQL к таблицам `ai_agt`).
   - Работа с вложениями идёт строго через канонические Wire-операции `apps/files`: `files.uploads.create_session`, `files.blobs.bind_pointer`, `files.nodes.get_meta_batch`, `files.nodes.detach_pointers`, `files.nodes.copy_to_entity_drive`, `files.revisions.commit_rendered`, `files.drives.ensure_entity_drive`, `files.legal_hold.evaluate_batch`.

*(Примечание о полноте по источникам: конкретные DDL-столбцы таблиц `EntityDiscussions`, `internal_whisper` и батчевые параметры `NotificationOutboxWorker`/`DigestMailer` находятся в документах `artifacts/05-*`, `artifacts/06-*` и `domains/06`, не входивших в перечень разрешённых к чтению файлов.)*

### 3. Отвергнутые альтернативы
1. **Бинарный `is_revoked` в `EntityDiscussions`:** отвергнут, так как привязка к активной роли (`|active_roles| = 1`) и битемпоральному `AppSeat` требует обратимых состояний `suspended_by_role` и `suspended_by_seat`.
2. **Слияние истории чатов источника в целевой чат при `entity.merged` (`#6`):** отвергнуто (`CF-15`) из-за смешения хронологии разных сущностей и риска горизонтального обхода ACL.
3. **Общие таблицы/роли `comms.*` и `comms_social_*` между `messenger` и `feed`:** отвергнуто (`ADR-N07`), `chatom*` остаётся строго в `apps/messenger`, `sockit*` — строго в `apps/feed`.
4. **Отправка `DigestMailer` без предварительной фиксации intent (`S05`):** отвергнута из-за риска двойной рассылки или невосстановимой потери при падении воркера.

### 4. Тесты и гейты верификации
- **SPI & Contract (`08-synthesis` §2.3):** `ChatomSpacesAndOmnichannelSpiTest`, `SocKitStreamAndErasureSpiTest`, `ProxymaSsrfProtectionSpiTest`.
- **Границы кода (Deptrac + CI):** 0 упоминаний `chatom*`, `ChatomFeedStore`, `PgErasureContent` и `knowkit*` в `apps/feed`; 0 импортов `Proxyma\*` и `Vaulter\*` в `Domain`/`Application` мессенджера; успешный `append_structured_blocks` от `apps/ai` без cross-cell SQL.
- **Функциональные сценарии контракта (`ADR-N28` / `CF-15`):**
  - переходы автомата `EntityDiscussions`: `active -> suspended_by_role -> active`, `active -> suspended_by_seat -> active`, `active -> revoked` (без автовосстановления);
  - `entity.merged` → перевод канала источника в `read_only_merged`, отклонение новых сообщений в источнике, сохранение раздельной истории и проверка ACL цели перед чтением;
  - барьер `internal_whisper`: жёсткий отказ отправки через `SafeWebhookEgress` / `Proxyma`;
  - `S05` тест `DigestMailer`: падение процесса после записи intent и до/после внешнего вызова → идемпотентный reconcile по `operation_id` без дубля.

---

## `ADR-N29`: Закрепление Laravel Reverb как единственного WS-брокера текущего плана, курсор `ProjectOfficeStream`, Redis Lua circuit breaker и Redis Streams wakeup для AI без `PG LISTEN/NOTIFY`

### 1. Контекст

Между источниками синтеза возник острый конфликт по архитектуре Realtime (`CF-13` в `DECISIONS.md` vs Conflict 1 в `08-synthesis`):
- На `HEAD = 47ff495` в production-стеке уже развёрнут и работает **Laravel Reverb (`:8081`)**.
- Отчёты `#4` и `#18` (`08-synthesis` §3 Conflict 1) предлагали внедрить второй WebSocket-брокер **Centrifugo v6** для стриминга токенов `AgentRuntime` / `OfficeAiBridge` (с `history_size: 256`, `history_ttl: "300s"`, `force_recovery: true`), мотивируя это отсутствием встроенного буфера истории в Reverb.
- Пакет `vaulter-ai` на исходном `HEAD` использовал **`PostgreSQL LISTEN/NOTIFY`**, что **несовместимо с PgBouncer `pool_mode = transaction` (`ADR-N36`)**, а также местами опирался на блокирующие SSE-соединения внутри PHP-FPM и состояние circuit breaker в памяти PHP-воркера (сбрасываемое при перезапуске/ротации `pm.max_requests`).

### 2. Решение (`CF-13`, `ADR-N29`)

Конституция `DECISIONS.md` (`Quick Reference Law`, `ADR-N29`, `CF-13`) фиксирует однозначное решение:

1. **Единственный production WebSocket-брокер текущего плана — `Laravel Reverb` (`:8081`):**
   - Развёртывание второго брокера Centrifugo в текущем плане **запрещено**.
   - Все межклеточные и UI-уведомления (мессенджер, лента, коллаборативные сигналы, стриминг AI-ответов) доставляются через единый стек Laravel Reverb.
   - Для сохранения архитектурной переносимости в будущем взаимодействие прячется за чистый интерфейс **`RealtimeBroker`** (`DECISIONS.md` §1) — шов (seam) для гипотетической миграции, активируемой только при явном триггере масштаба/SLO. В upstream PR-03 для пакета `vaulter-ai` интерфейс `ChatEventWakeup` остаётся транспортно-нейтральным (поддерживая Redis Streams / Reverb).
2. **Курсорное восстановление истории (`ProjectOfficeStream` + outbox intents):**
   - Надёжность доставки при кратковременных обрывах WebSocket обеспечивается не дублирующим брокером, а **курсорным дочитыванием** из персистентного потока **`ProjectOfficeStream`** и outbox intents в БД: при переподключении клиент предъявляет последний подтверждённый курсор и детерминированно дочитывает пропущенные события из PG/потока без потери токенов/сообщений.
3. **Изоляция каналов по `{accountId}`:**
   - Авторизация и именование всех приватных/присутствия каналов Reverb жёстко изолируются по **`{accountId}`** (согласовано с L1 tenant boundary `acc_<hex>` и контекстом `flexcrm.account_id`), исключая кросс-тенантные подписки и утечки широковещательных событий.
4. **Redis Lua Circuit Breaker (вместо in-memory PHP):**
   - Для защиты от каскадных сбоев при деградации брокера или шквале публикаций используется **Redis Lua circuit breaker** с атомарным состоянием в Redis (разделяемым между всеми FPM/CLI-воркерами независимо от `pm.max_requests`), заменяющий запрещённый in-memory PHP circuit breaker.
5. **Redis Streams Wakeup для частых AI-кадров и `0` `PG LISTEN/NOTIFY`:**
   - **Полный запрет `PostgreSQL LISTEN/NOTIFY`** во всех 6 клетках (100% совместимость с PgBouncer 1.26.1 в `pool_mode = transaction`) и **полный запрет блокирующих PHP-FPM SSE**.
   - Высокочастотные чанки стриминга от `AgentHub` (после `StreamingPiiDemasker` в `AgentRuntime` / `OfficeAiBridge`) публикуются в **Redis Streams** и асинхронно пробуждают/транслируют кадры через Laravel Reverb без блокировки воркеров PHP-FPM.

*(Примечание о полноте по источникам: точная схема таблиц/полей курсора `ProjectOfficeStream` и скрипт-спецификация Redis Lua circuit breaker относятся к документу `05-RELIABILITY-MIGRATIONS-CI-AND-PROD-RUNTIME.md` / `domains/06`, не входившим в 3 разрешённых к чтению файла.)*

### 3. Отвергнутые альтернативы
1. **Centrifugo v6 в качестве второго брокера рядом с Laravel Reverb (`08-synthesis` Conflict 1):** отвергнуто в `DECISIONS.md` (`CF-13`, `ADR-N29`) во избежание удвоения операционной сложности, auth-мостов и кластеров WS-брокеров в текущем плане при уже работающем в продакшене Reverb `:8081`.
2. **`PostgreSQL LISTEN/NOTIFY` в `vaulter-ai` и Outbox:** отвергнуто — ломается за PgBouncer в режиме `transaction pooling`.
3. **Блокирующий PHP-FPM SSE:** отвергнуто — исчерпывает пул FPM-воркеров на длинных AI-генерациях.
4. **In-memory PHP circuit breaker:** отвергнуто — состояние деградации не разделяется между процессами FPM/CLI и обнуляется при замене воркеров (`pm.max_requests = 1` / `950..1050`).

### 4. Тесты и гейты верификации
- **Статический и runtime-гейт (`0` `PG LISTEN/NOTIFY` и `0` FPM SSE):** AST/raw-SQL проверка отсутствия `LISTEN`/`NOTIFY` в `modules/` и `packages/`; проверка маршрутов (`GET /mcp` возвращает `405` без блокирующих SSE-стримов в FPM).
- **Интеграционный контракт `VaulterAiDelegationAndWakeupSpiTest` (`08-synthesis` §2.3):** доставка частых AI-кадров от `StreamingPiiDemasker` через Redis Streams wakeup → Reverb (`{accountId}`-изолированный канал) при активном PgBouncer `pool_mode = transaction`.
- **Устойчивость и восстановление:**
  - тест курсорного дочитывания через `ProjectOfficeStream` при симуляции разрыва WS-соединения клиента;
  - тест изоляции `{accountId}` (отказ авторизации канала при несовпадении аккаунта субъекта);
  - тест атомарного переключения Redis Lua circuit breaker между независимыми PHP-процессами (включая сценарий замены PID при `FpmPoisonReplacementTest`);
  - сквозной `CI-AI-02` (из `08-synthesis` §2.5): побайтовая нарезка чанков стрима (шагами 1/2/3/7 байт) через `StreamingPiiDemasker` до публикации в Redis Streams / Reverb с гарантией `0` байт сырых ПДн.
