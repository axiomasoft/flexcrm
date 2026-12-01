# Доменная книга `domains/05-digital-office-files-vaulter-collab-sheets-templates.md`

> **Статус:** Каноническая спецификация макро-клетки **`apps/files`** (синтез [DECISIONS.md](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) и раздела `apps/files` из [07-synthesis-crm-workspaces-boards-files.md](file:///home/vostrikov/projects/flexcrm/plan-new/artifacts/07-synthesis-crm-workspaces-boards-files.md), без чтения внешних документов и без изменений на диске).
> **Связанные ADR и конфликты:** `ADR-N01..N04`, `ADR-N07..N10`, `ADR-N16..N20`, `ADR-N26`, `ADR-N27`, `ADR-N30..N36`; `CF-01..CF-12`, `CF-14`, `CF-16`, `CF-19`, `CF-20`.
> **Примечание по полноте источников:** ниже приведены все точные имена классов, таблиц, операций и лимитов, зафиксированные в двух прочитанных документах; позиции, не развёрнутые поимённо в этих двух источниках (например, полный перечень REST-маршрутов или полные списки всех `*Service`/`*Repository` сверх названных), явно помечены как выведенные из канона `DECISIONS.md` или не детализированные в прочитанных источниках.

---

## 1. Границы макро-клетки `apps/files`, Composer и PSR-4

| Параметр | Канон (`DECISIONS.md` + `07-synthesis`) | Запрещено (Hard Ban) |
|---|---|---|
| **Путь клетки** | `apps/files` (`flexcrm/app-files`, локальный PSR-4 `App\`) | `apps/office-files`, общие исходники соседних клеток в образе |
| **Модули (строго 2 уровня)** | `modules/files/{DocumentVault,Collab,Spreadsheets,DocumentTemplates}/src/{Domain,Application,Infrastructure,Presentation}` | `OfficeCollab` (`ADR-N08` → `Collab`), плоские `modules/*/src`, namespace с привязкой к клетке `FlexCrm\Files\*`, `Infrastructure/Persistence/Http/` |
| **PSR-4 / Composer модулей** | `FlexCrm\Modules\<Module>\` · `flexcrm/mod-<kebab-slug>` (`document-vault`, `collab`, `spreadsheets`, `document-templates`) | Ручные `spl_autoload_register`, глобальные классы в `bootstrap/providers.php` |
| **Схема PG 19** | Единая схема владельца **`files`** внутри БД аккаунта `acc_<hex>` (`0` cross-schema FK) | `vaulter.*`, `sys.*`, `core.*` |
| **Роли кластера PG 19** | Профиль клетки `office_files`: `owner`, `migrator`, `maintenance`, `runtime`, `worker` (`BYPASSRLS` у `runtime`/`worker` запрещён) | Членство `*_migrator` в `*_maintenance` |
| **GUC и RLS (PG 19)** | `flexcrm.{account_id,active_company_id,company_mode,visible_company_ids,actor_user_id,active_role_id,org_scope_ltree}` + валидируемый `vaulter.tenant_id`; `ENABLE + FORCE RLS` + **4 раздельные политики** (`SELECT`/`INSERT`/`UPDATE`/`DELETE`) через `RlsPolicyBuilder` с `(SELECT current_setting(...))` (`InitPlan`) | Префикс `app.*`, прямой `current_setting(...)` без `(SELECT ...)` (дефект `#15`), `FOR ALL`, пропуск `FOR UPDATE`/`FOR DELETE`, `protected $connection = 'pgsql'` в миграциях |
| **Кольцо 0 / 1** | `packages/{kernel,wire,outbox,runtime,testing}` (`FlexChassis\*`, 0 продуктовых литералов `S17`) + `packages/sdk` (`axiomasoft/flex-sdk`, `FlexCrm\Sdk\*`, 0 I/O) | `packages/core-sdk`, `FlexCrm\Kernel\Contracts\*`, `*Port`/`*Interface` в доменных модулях |
| **Модель ошибок (`ADR-N04`)** | `FlexChassis\Kernel\Problem\DomainProblem` (`urn:flexcrm:error:<domain>:<reason>`) + `ProblemProjector` (RFC 9457 HTTP + подписанный Wire 4xx/5xx + MCP `isError: true`) | Локальные `*Problem` (`RenderVaultProblem`), 4 разрозненных рендерера (в `#15` предлагался переходный `FilesDomainProblemMapper`, по `ADR-N04` унифицируется с `ProblemProjector`) |
| **Runtime-образ (`ADR-N36`)** | `cell-files-heavy` (единый SHA-256 Typst + LibreOffice) + `<cell>-scheduler` (`Schedule::alwaysOnOneServer()`); `pm.max_requests = 1` до зелёного `FpmPoisonReplacementTest`, затем `950..1050` | Apt-дубль LibreOffice, слепое `pm.max_requests = 1000` |

### Обязательная зачистка техдолга на `HEAD 276c957` (из `#15` + `DECISIONS.md`)
1. Удалить открытый дубль маршрутов `FilesVaultRoutes.php` (без middleware `'api'` и `'auth'`).
2. Восстановить PSR-4 в `apps/files/composer.json` (`optimize-autoloader`, `classmap-authoritative`, `dont-discover: ["*"]`).
3. Удалить `spl_autoload_register` и 2 глобальных класса из `bootstrap/providers.php:39-144` (`FilesSheetsScopeServiceProvider` → `SpreadsheetsScopeServiceProvider`, `FilesSheetsTariffCommand` → `SyncSpreadsheetsTariffCommand`).
4. Исправить PSR-4 namespace в `FlexCrmNodeDeletionGuard.php:5` и `FlexCrmSubjectEnumerator.php:5` на `FlexCrm\Modules\DocumentVault\...`.
5. Перенести 21 файл уровня `Presentation` из `Infrastructure/` в `Presentation/`.
6. Удалить `protected $connection = 'pgsql';` из всех 7 миграций для работы `LaravelTenantMigrationExecutor` с БД `acc_<hex>`.
7. Закрыть пробелы RLS (`FOR UPDATE` / `FOR DELETE` на `doc_templates`, `doc_template_versions`, `doc_render_jobs`) и перевести все таблицы `files.*` на 4-политичный `RlsPolicyBuilder` с `(SELECT current_setting('flexcrm.*'))` (`CF-08`).
8. Заменить `'comms'` на `['messenger', 'feed', ...]` в `CommitRenderedRevision` и `NodeBatchWireController` (`ADR-N07`).

---

## 2. Точная структура папок и компонентов модулей

Согласно `ADR-N08` и `CF-04`/`CF-05`:
- Сценарии в `Application/Actions/<VerbNoun>Action::execute(<VerbNoun>Input $in, OperationContext $ctx): <VerbNoun>Output` (`#[\NoDiscard]`) и `Application/Queries/<Get|List|SearchNoun>Query::execute(...)` (`#[\NoDiscard]`) несут атрибуты `#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]` прямо на классе.
- В черновике `#15` сценарии названы `*Op` — при приведении к `DECISIONS.md` (`CF-05`) каждый `*Op` соответствует каноническому `*Action` (мутация) или `*Query` (чтение).
- Интерфейсы в `Domain/Contracts/` или `Application/Contracts/` имеют чистые ролевые имена без суффиксов `*Port`/`*Interface`, а реализации — `Pg*Repository` в `Infrastructure/Persistence/`.

```text
apps/files/
├── composer.json                              # flexcrm/app-files (optimize-autoloader, classmap-authoritative, dont-discover: ["*"])
├── bootstrap/
│   ├── providers.php                          # без spl_autoload_register и глобальных классов
│   └── cache/flex_manifest.php                # AOT-манифест ManifestCompiler (~0.37 мс в OPcache)
└── app/                                       # локальный PSR-4 App\ (мосты Sdk\Bridge\*, HTTP/Streaming-точки входа клетки)
    └── Http/Streaming/                        # Data-Plane (вне OperationPipeline / DB TX)
        ├── VerifyTusUploadTokenMiddleware.php # TUS 1.0.0 HEAD/PATCH аутентификация
        ├── NodeStreamDownloadController.php   # потоковое скачивание (ZeroTxStream)
        └── ZeroTxStream.php                   # 4 MiB конвейер (DB::transactionLevel() === 0)

modules/files/
├── DocumentVault/                             # flexcrm/mod-document-vault · FlexCrm\Modules\DocumentVault\
│   └── src/
│       ├── Domain/
│       │   ├── Contracts/
│       │   │   ├── LegalHoldRepository.php            # чистый контракт (реал. PgLegalHoldRepository)
│       │   │   └── ...                                # (NodeRepository, DriveRepository, ErasureJobRepository — по канону не поименованы в источниках)
│       │   └── Services/ / Guards/
│       │       ├── FlexCrmNodeDeletionGuard.php       # фикс PSR-4: FlexCrm\Modules\DocumentVault\...
│       │       ├── FlexCrmSubjectEnumerator.php       # поиск объектов субъекта для 152-ФЗ
│       │       └── FlexCrmDrivePermissionGuard.php    # filterReadable() поверх ACL + RLS
│       ├── Application/
│       │   ├── Actions/                               # в #15 обозначены суффиксом *Op → канон *Action (CF-05)
│       │   │   ├── EnsureEntityDriveAction.php        # (EnsureEntityDriveOp · files.drives.ensure_entity_drive)
│       │   │   ├── CreateFolderAction.php             # (CreateFolderOp · files_create_folder)
│       │   │   ├── MoveNodeAction.php                 # (MoveNodeOp · files_move_node [HITL])
│       │   │   ├── UpdateNodeGrantAction.php          # (UpdateNodeGrantOp · files_update_node_grant [HITL])
│       │   │   ├── CreateUploadSessionAction.php      # (files.uploads.create_session)
│       │   │   ├── BindBlobPointerAction.php          # (files.blobs.bind_pointer)
│       │   │   ├── DetachPointersAction.php           # (files.nodes.detach_pointers)
│       │   │   ├── CopyToEntityDriveAction.php        # (files.nodes.copy_to_entity_drive)
│       │   │   ├── PromoteFromPersonalDriveAction.php # (из #19: files.nodes.promote_from_personal_drive)
│       │   │   ├── PlaceLegalHoldAction.php           # (PlaceLegalHoldOp · files.legal_hold.place [HITL])
│       │   │   ├── ReleaseLegalHoldAction.php         # (ReleaseLegalHoldOp · files_release_legal_hold [HITL + SoD])
│       │   │   └── RequestErasureAction.php           # (files.nodes.request_erasure)
│       │   ├── Queries/                               # в #15 обозначены *Op → канон *Query (CF-05)
│       │   │   ├── SearchNodesQuery.php               # (SearchNodesOp · files_search_nodes)
│       │   │   ├── ListFolderQuery.php                # (ListFolderOp · files_list_folder)
│       │   │   ├── GetNodeMetaQuery.php               # (GetNodeMetaOp · files_get_node_meta)
│       │   │   ├── GetNodeMetaBatchQuery.php          # (files.nodes.get_meta_batch)
│       │   │   ├── EvaluateLegalHoldBatchQuery.php    # (files.legal_hold.evaluate_batch)
│       │   │   └── GetErasureStatusQuery.php          # (files.nodes.get_erasure_status)
│       │   └── Services/
│       │       ├── FourVectorPermissionVersionService.php # 4-векторный pv-забор (CF-16)
│       │       ├── ApprovedCommandContextResolver.php     # резолвер аппрува / HITL-контекста
│       │       └── SegmentedSecretStreamCipher.php        # шифрование 4 MiB чанков XChaCha20-Poly1305 (или Infrastructure/Crypto)
│       ├── Infrastructure/
│       │   └── Persistence/
│       │       └── PgLegalHoldRepository.php          # evaluateBatch() и др. PG-репозитории схемы files.*
│       └── Presentation/                              # + перенос 21 файла уровня Presentation из Infrastructure/
│           ├── Wire/
│           │   └── NodeBatchWireController.php        # фикс 'comms' → ['messenger','feed',...] (миграция на OperationPipeline)
│           └── Http/ / Middleware/
│               ├── EnsureScopeContext.php
│               ├── EnforceAppSeat.php
│               ├── IdleTxGuard.php                    # assertZeroTransactions() (DB::transactionLevel() === 0)
│               └── FilesDomainProblemMapper.php       # единый маппер проблем (приведение к DomainProblem + ProblemProjector)
│
├── Collab/                                    # flexcrm/mod-collab · FlexCrm\Modules\Collab\ (бывш. OfficeCollab, ADR-N08)
│   └── src/
│       ├── Domain/                            # модели комнат (files.collab_rooms), предложений (v_document_suggestions), якорей Yjs
│       ├── Application/
│       │   ├── Actions/
│       │   │   ├── CreateCollabDocumentAction.php     # (из #19: files.nodes.create_collab_document)
│       │   │   ├── ProposeDocumentEditAction.php      # (ProposeDocEditOp · office_propose_document_edit)
│       │   │   ├── CommitDocumentProposalAction.php   # (CommitDocProposalOp · files.documents.apply_proposal / office_commit_document_proposal [HITL])
│       │   │   └── AddDocumentCommentAction.php       # (AddDocCommentOp · office_add_comment)
│       │   ├── Queries/
│       │   │   ├── SearchDocContentQuery.php          # (SearchDocContentOp · office_search_content)
│       │   │   ├── DescribeDocumentQuery.php          # (DescribeDocumentOp · office_describe_document)
│       │   │   ├── ReadDocumentExcerptQuery.php       # (ReadDocExcerptOp · files.documents.get_read_snapshot / office_read_document_excerpt)
│       │   │   └── ListDocCommentsQuery.php           # (ListDocCommentsOp · office_list_comments)
│       │   └── Services/
│       │       └── OfficeAiBridge (vaulter-ai)        # внеполосные предложения в v_document_suggestions (ADR-N33)
│       ├── Infrastructure/                    # клиент к vaulter-collab-hub (Hocuspocus v4), Redis acl:principal:sync
│       └── Presentation/
│
├── Spreadsheets/                              # flexcrm/mod-spreadsheets · FlexCrm\Modules\Spreadsheets\
│   └── src/
│       ├── Domain/
│       ├── Application/
│       │   ├── Actions/
│       │   │   ├── CreateUniverSheetAction.php        # (из #19: files.nodes.create_univer_sheet)
│       │   │   └── ApplySheetProposalAction.php       # (ApplySheetProposalOp · sheets_propose_formula_or_values [HITL])
│       │   ├── Queries/
│       │   │   ├── DescribeWorkbookQuery.php          # (DescribeWorkbookOp · sheets_describe_workbook)
│       │   │   ├── ReadSheetRangeQuery.php            # (ReadSheetRangeOp · sheets_read_sheet_range)
│       │   │   └── ExportRangeCsvQuery.php            # (ExportRangeCsvOp · sheets_export_range_csv, защита CWE-1236)
│       │   └── Services/
│       │       └── GuardedWorkbookRuntime.php         # (:3100, type t=4 Force text, без права на формулы)
│       ├── Infrastructure/
│       │   └── Providers/
│       │       └── SpreadsheetsScopeServiceProvider.php # (бывш. FilesSheetsScopeServiceProvider)
│       └── Presentation/
│           └── Console/
│               └── SyncSpreadsheetsTariffCommand.php  # (бывш. FilesSheetsTariffCommand)
│
└── DocumentTemplates/                         # flexcrm/mod-document-templates · FlexCrm\Modules\DocumentTemplates\
    └── src/
        ├── Domain/                            # doc_templates, doc_template_versions, doc_render_jobs
        ├── Application/
        │   ├── Actions/
        │   │   ├── RenderFromEntityAction.php         # (RenderFromEntityOp · templates_render_template_from_entity [HITL])
        │   │   ├── RenderTemplateToFolderAction.php   # (из #19: files.templates.render_to_folder)
        │   │   └── CommitRenderedRevisionAction.php   # (CommitRenderedRevision · files.revisions.commit_rendered, фикс 'comms')
        │   ├── Queries/
        │   │   ├── ListTemplatesQuery.php             # (ListTemplatesOp · templates_list_templates)
        │   │   └── DescribeTemplateVarsQuery.php      # (DescribeVarsOp · templates_describe_template_variables)
        │   └── Services/
        │       └── FieldRedactor.php                  # предредакция FLS перед передачей payload в Typst
        ├── Infrastructure/
        │   └── Sandbox/
        │       └── RendererSandbox.php                # bwrap + cgroup v2 (/sys/fs/cgroup/flexcrm_render.slice)
        └── Presentation/
```

---

## 3. Разделение Control-Plane и Data-Plane (`ADR-N26`, S04)

### 3.1. Control-Plane (`OperationPipeline` + REST + Wire + MCP)
Все JSON-команды (REST, Wire, MCP) исполняются через единый `FlexChassis\Runtime\Operations\OperationPipeline` (`Tx0 -> Tx1 -> Tx0`, `ManifestCompiler`) с обязательным стеком middleware:
`['api', 'auth:flexcrm', EnsureScopeContext::class, EnforceAppSeat::class, IdleTxGuard::class]`.

- **REST-поверхность (`#[ExposeRest]`):** в прочитанных файлах точные URI REST-ручек поимённо не перечислены (кроме TUS/Download в Data-Plane и удаления небезопасного дубля `FilesVaultRoutes.php`). По канону `DECISIONS.md` (`ADR-N03`) REST-эндпоинты проецируются автоматически из атрибута `#[ExposeRest]` на классах `*Action`/`*Query`, а не пишутся в отдельных ручных контроллерах; ответы об ошибках формирует `ProblemProjector` в формате RFC 9457 `application/problem+json`.
- **Wire HTTP RPC (`#[ExposeWire]`, `CF-10`, `CF-14`):**
  - URL: `POST /internal/v1/<domain>/<resource>/<kebab-action>`.
  - Заголовки строго `FlexCrm-*` (без `X-`): `FlexCrm-Context`, `FlexCrm-Signature`, `FlexCrm-Content-Digest`, `FlexCrm-Operation-Id`, `FlexCrm-Idempotency-Key`, `FlexCrm-Deadline-Remaining-Ms`, `FlexCrm-Replayed`, `FlexCrm-Contract-Hash` + W3C `traceparent`.
  - Все 4xx/5xx ответы подписываются HMAC; бюджет `WireDeadlineBudget`: caller `>= 201ms`, receiver `>= 151ms` (резерв `150ms`).
  - Контракт `contracts/files/wire-operations.json`: **13** замороженных операций из `#15` + **4** дополнительные операции из `#19` (итого **17** Wire-операций `13+`).

#### Каталог всех 13+ Wire-операций (`contracts/files/wire-operations.json`)

| № | Wire Operation ID | Разрешённые `caller_service` | Идемпотентность (RFC 8785 JCS) | Авторизация, S04 и бюджет | Ошибки (`DomainProblem`) |
|---:|---|---|---|---|---|
| 1 | `files.nodes.get_meta_batch` | `messenger`, `feed`, `crm`, `ai`, `search`, `audit`, `verticals` | Read-only | `FlexCrmDrivePermissionGuard::filterReadable()` + RLS; 1 Read (`<= 5 мс`), 0 S3 I/O | `invalid_batch_size` (400), `tenant_mismatch` (403) |
| 2 | `files.nodes.detach_pointers` | `messenger`, `feed`, `crm`, `verticals` | JCS `(account_id, owner_cell, owner_entity_id, pointer_ids)`, 24ч | `owner_cell === caller_service` + `LegalHold`; 1 PG TX (`<= 5 мс`), S3 GC async | `blocked_by_legal_hold` (423), `caller_cell_forbidden` (403) |
| 3 | `files.nodes.copy_to_entity_drive` | `messenger`, `feed`, `crm`, `ai`, `templates` | JCS `(account_id, source_node_id, target_entity, target_folder)`, 24ч | Read source + `files.nodes.create` target; 1 PG TX (CoW `blob_id`, 0 S3 копий) | `source_not_found` (404), `quota_exceeded` (507), `access_denied` (403) |
| 4 | `files.revisions.commit_rendered` | `templates`, `messenger`, `feed`, `crm`, `verticals` | JCS `(account_id, render_job_id, target_node_id)`, 24ч | `ApprovedCommandContextResolver` + `LegalHold`; 1 PG TX (`<= 6 мс`) | `blocked_by_legal_hold` (423), `blob_not_clean` (422), `occ_conflict` (409) |
| 5 | `files.drives.ensure_entity_drive` | `core`, `crm`, `messenger`, `feed`, `templates`, `verticals` | `ON CONFLICT` + JCS, 24ч | Read/Write `entity_acl_mirrors`; опц. pull `acl_seq` до TX → 1 PG TX (`<= 8 мс`) | `unknown_drive_profile` (422), `entity_archived` (409), `access_denied` (403) |
| 6 | `files.uploads.create_session` | `messenger`, `feed`, `crm`, `ai`, `verticals` | JCS `(account_id, caller_service, client_upload_key, byte_size, sha256)`, 2ч | Делегированная загрузка (`<= 5 GiB`) + квота + `AppSeat`; `chunk_size_bytes = 4194304`; 1 PG TX (`<= 4 мс`), 0 S3/ClamAV I/O | `quota_exceeded` (507), `mime_not_allowed` (415), `payload_too_large` (413) |
| 7 | `files.blobs.bind_pointer` | `messenger`, `feed`, `crm`, `templates`, `verticals` | JCS `(account_id, caller_service, owner_entity_id, blob_id)`, 24ч | `blob.account_id === ScopeContext.accountId`, `owner_cell`, `scan_status=clean`, `sha256`; 1 PG TX (`<= 4 мс`) | `blob_scan_pending` (425), `blob_infected` (422), `sha256_mismatch` (422), `blob_not_found` (404) |
| 8 | `files.legal_hold.place` | `compliance`, `accounting`, `legal`, `crm`, `core` | JCS `(account_id, scope_type, scope_id, hold_category, external_ref)`, 7д | `files.legal_hold.place` + `AppSeat`; 1 PG TX (`<= 6 мс`) + Outbox `placed.v1` | `insufficient_capability` (403), `invalid_retention_period` (422), `target_already_erased` (410) |
| 9 | `files.legal_hold.evaluate_batch` | `compliance`, `core`, `crm`, `messenger`, `accounting` | Read-only (до 500 целей) | Системный скоуп или `files.legal_hold.read`; 1 Read CTE (`<= 8 мс`) | `batch_limit_exceeded` (400), `tenant_mismatch` (403) |
| 10 | `files.documents.get_read_snapshot` | `ai`, `search`, `crm` | Read-only (AEAD `read_token`, TTL 900с) | `documents.read` + FLS + 4-Vector Fence; RPC в `vaulter-collab-hub` вне write TX | `document_not_found` (404), `access_denied` (403), `cursor_out_of_range` (416) |
| 11 | `files.documents.apply_proposal` | `ai` | JCS `(account_id, node_id, proposal_id)`, 24ч | `ApprovedCommandContextResolver` (+ HITL для `commit`); hub вне TX → PG `v_document_suggestions` | `read_token_expired` (401), `occ_revision_conflict` (409), `anchor_text_drifted` (409), `blocked_by_legal_hold` (423) |
| 12 | `files.nodes.request_erasure` | `compliance`, `core` | JCS `(account_id, orchestrator_run_id, subject_person_id)`, 30д | `compliance` + `compliance.erasure.execute`; Фаза 1 TX (DEK shred + Hold), Фаза 2 S3 Purge | `invalid_subject_scope` (422), `erasure_already_in_progress` (409) |
| 13 | `files.nodes.get_erasure_status` | `compliance`, `audit` | Read-only | `compliance.erasure.read`; 1 Read Query (`<= 3 мс`) | `erasure_job_not_found` (404) |
| 14* | `files.nodes.create_collab_document` | *(из #19; синхр. с `Collab`)* | — | Создание коллаб-документа (`files.collab_rooms`, create-only seeding) | — |
| 15* | `files.nodes.create_univer_sheet` | *(из #19; синхр. с `Spreadsheets`)* | — | Создание таблицы Univer (`unitId`) | — |
| 16* | `files.templates.render_to_folder` | *(из #19; синхр. с `DocumentTemplates`)* | — | Рендеринг шаблона в целевую папку (в т.ч. для `ProjectDrive`) | — |
| 17* | `files.nodes.promote_from_personal_drive` | *(из #19)* | — | Перенос узла из `PersonalDrive` в `ProjectDrive`/`EntityDrive` без копирования блоба | — |

*\*Операции 14–17 зафиксированы в `#19` и отмечены в §4 (`Конфликт 4`) как расширение сверх базовых 13 контрактов `#15`.*

#### Каталог 23 (+3 из #19) MCP-инструментов `apps/files` (`#[ExposeMcp]`, `CF-09`, `CF-19`)
> **Нормализация имён (`CF-09`, `ADR-N09`):** в `#15` имена приведены с точками (`files.search_nodes` и т. д.), а по закону `DECISIONS.md` имена MCP строго соответствуют `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (`<domain>_<verb>_<noun>`, `<= 64` симв., **0 точек**). Ниже указано каноническое имя без точек (и в скобках — исходная форма из `#15`).
> **Лимиты и HITL:** потолок схем каталога `4 000` токенов; AEAD `read_token` с TTL `900` с; на **7** `[HITL]`-инструментах работает единый серверный 2-фазный `ConfirmationGate` (`at1:` JCS-хеш + `AppSeat` аппрувера + эпохи, через MCP `elicitation` и/или UI CRM, `CF-19`).

| № | Каноническое имя MCP (`CF-09` / исх. `#15`) | Модуль / Сценарий | AzGuard Capability (`AppSeat`) | Аннотации (`RO`/`Destr`/`Idemp`) | HITL / Ограничения |
|---:|---|---|---|---|---|
| 1 | `files_search_nodes` (`files.search_nodes`) | `DocumentVault\SearchNodes*` | `files.nodes.read` (`core_base`) | `true`/`false`/`true` | До 50 узлов, `<= 2 500` токенов, keyset cursor |
| 2 | `files_list_folder` (`files.list_folder`) | `DocumentVault\ListFolder*` | `files.nodes.read` (`core_base`) | `true`/`false`/`true` | До 100 записей, RLS + ACL фильтрация |
| 3 | `files_get_node_meta` (`files.get_node_meta`) | `DocumentVault\GetNodeMeta*` | `files.nodes.read` (`core_base`) | `true`/`false`/`true` | Метаданные, `sha256`, активные `LegalHold` |
| 4 | `files_ensure_entity_drive` (`files.ensure_entity_drive`) | `DocumentVault\EnsureEntityDrive*` | Чтение/запись сущности (`core_base`) | `false`/`false`/`true` | Идемпотентно; `drive_id`, `root_folder_id`, слоты |
| 5 | `files_create_folder` (`files.create_folder`) | `DocumentVault\CreateFolder*` | `files.nodes.create` (`core_base`) | `false`/`false`/`true` | Идемпотентно по `(parent_id, name)` |
| 6 | `files_move_node` (`files.move_node`) | `DocumentVault\MoveNode*` | `files.nodes.move` (`core_base`) | `false`/`true`/`true` | **`[HITL]`**; запрет переноса между компаниями под `LegalHold` |
| 7 | `files_update_node_grant` (`files.update_node_grant`) | `DocumentVault\UpdateNodeGrant*` | `files.acl.manage` (`core_base`) | `false`/`true`/`true` | **`[HITL]`**; локальные гранты и внешние ссылки с TTL |
| 8 | `files_place_legal_hold` (`files.place_legal_hold`) | `DocumentVault\PlaceLegalHold*` | `files.legal_hold.place` (`compliance`) | `false`/`true`/`true` | **`[HITL]`**; категория, код НПА, причина `>= 15` симв. |
| 9 | `files_release_legal_hold` (`files.release_legal_hold`) | `DocumentVault\ReleaseLegalHold*` | `files.legal_hold.release` (`compliance`) | `false`/`true`/`true` | **`[HITL]` + SoD** (`actor !== placed_by`), причина `>= 20` симв. |
| 10 | `office_search_content` (`office.search_content`) | `Collab\SearchDocContent*` | `files.documents.read` (`office`) | `true`/`false`/`true` | До 20 фрагментов с `block_id`, `<= 3 000` токенов |
| 11 | `office_describe_document` (`office.describe_document`) | `Collab\DescribeDocument*` | `files.documents.read` (`office`) | `true`/`false`/`true` | Заголовки, `revision_id`, счётчик suggestions |
| 12 | `office_read_document_excerpt` (`office.read_document_excerpt`) | `Collab\ReadDocExcerpt*` | `files.documents.read` (`office`) | `true`/`false`/`true` | **`read_token` (900с)** + `revision_id`, `<= 4 000` токенов |
| 13 | `office_propose_document_edit` (`office.propose_document_edit`) | `Collab\ProposeDocEdit*` | `files.documents.suggest` (`office`) | `false`/`false`/`true` | Проверка `read_token`, запись в `v_document_suggestions` |
| 14 | `office_commit_document_proposal` (`office.commit_document_proposal`) | `Collab\CommitDocProposal*` | `files.documents.write` (`office`) | `false`/`true`/`true` | **`[HITL]`**; одноразовый серверный `clientID` + журнал |
| 15 | `office_list_comments` (`office.list_comments`) | `Collab\ListDocComments*` | `files.documents.read` (`office`) | `true`/`false`/`true` | До 50 тредов со статусом якоря (`active`/`orphaned`) |
| 16 | `office_add_comment` (`office.add_comment`) | `Collab\AddDocComment*` | `files.documents.comment` (`office`) | `false`/`false`/`true` | `target_block_id` + `quoted_text` (`RelativePosition`) |
| 17 | `sheets_describe_workbook` (`sheets.describe_workbook`) | `Spreadsheets\DescribeWorkbook*` | `files.sheets.read` (`sheets`) | `true`/`false`/`true` | Листы, размерности, защищённые диапазоны |
| 18 | `sheets_read_sheet_range` (`sheets.read_sheet_range`) | `Spreadsheets\ReadSheetRange*` | `files.sheets.read` (`sheets`) | `true`/`false`/`true` | **`read_token` (900с)** + `workbook_rev`, до 500 ячеек |
| 19 | `sheets_propose_formula_or_values` (`sheets.propose_formula_or_values`) | `Spreadsheets\ApplySheetProposal*` | `files.sheets.write` (`sheets`) | `false`/`true`/`true` | **`[HITL]`**; проверка `read_token` + `GuardedWorkbookRuntime` (`:3100`) |
| 20 | `sheets_export_range_csv` (`sheets.export_range_csv`) | `Spreadsheets\ExportRangeCsv*` | `files.sheets.export` (`sheets`) | `true`/`false`/`true` | До 2 000 строк; нейтрализация формул **CWE-1236** |
| 21 | `templates_list_templates` (`templates.list_templates`) | `DocumentTemplates\ListTemplates*` | `files.templates.read` (`core_base`) | `true`/`false`/`true` | Системные (`КС-2`, `КС-3`, `Т-13`, `УПД`, `Счёт`) и компании |
| 22 | `templates_describe_template_variables` (`templates.describe_template_variables`) | `DocumentTemplates\DescribeVars*` | `files.templates.read` (`core_base`) | `true`/`false`/`true` | JSON Schema переменных + авто-маппинг `EntityRegistry` |
| 23 | `templates_render_template_from_entity` (`templates.render_template_from_entity`) | `DocumentTemplates\RenderFromEntity*` | `files.templates.render` + Write `EntityDrive` | `false`/`false`/`true` | **`[HITL]`**; PDF/A-2b (`pdf_a2b`) или DOCX в песочнице (`maxOutputTokens: 1024`) |

*(Из `#19` в `§4 Конфликт 5` дополнительно фигурировали `drive.ensure_project_drive`, `drive.create_document_in_project`, `drive.generate_from_template` — они пересекаются с `files_ensure_entity_drive` и `templates_render_template_from_entity` и требуют дедупликации при регистрации каталога.)*

### 3.2. Data-Plane (`ZeroTxStream`: TUS 1.0, S3 `If-None-Match: "*"`, XChaCha20-Poly1305 `4 MiB`, S04)
Бинарные потоки загрузки (`HEAD`/`PATCH` через `VerifyTusUploadTokenMiddleware`) и скачивания (`NodeStreamDownloadController`) полностью выведены из длинных транзакций БД:

1. **Короткая мета-транзакция (`<= 2–3 мс`):** проверка токена / прав и чтение/инициализация записи метаданных (`upload_sessions` / `blobs`).
2. **Барьер нулевой транзакции (`S04`):** обязательный вызов `IdleTxGuard::assertZeroTransactions()`, проверяющий `DB::transactionLevel() === 0` и возвращающий коннект в пул PgBouncer `transaction` mode.
3. **Однопроходный потоковый конвейер чанками по `4 MiB` (`4 194 304` байт):**
   - подсчёт `SHA-256`;
   - антивирусный скан в `ClamAV 1.5.5` через `zINSTREAM\0`;
   - шифрование `SegmentedSecretStreamCipher` (**XChaCha20-Poly1305**);
   - запись в S3 с условным заголовком **`If-None-Match: "*"`** (`0` байт открытого текста на диске и в S3).
4. **Финальный короткий `UPDATE` метаданных (`<= 3 мс`):** фиксация `scan_status = 'clean'`, итогового `sha256_plain` и `dek_wrapped`.

---

## 4. Drive-профили, гибридный ACL-синк и 4-векторный `pv`-забор для Hocuspocus v4 и Univer (`ADR-N26`, `CF-16`)

### 4.1. Четыре профиля `DriveProfile` (`§2.4`)
1. **`CompanyDrive` (`profile = 'company'`):** общий диск L2-компании; права выдаются исключительно на организационные URN `urn:flex:org:dept:{ltree}`.
2. **`PersonalDrive` (`profile = 'personal'`):** личные черновики сотрудника; прямой запрет ссылок из CRM и задач (используется `files.nodes.promote_from_personal_drive`, переносящий узел в `ProjectDrive`/`EntityDrive` без копирования блоба). При событии `org.employee.offboarded` переходит в `custodian_read` для руководителя с заморозкой автоочистки корзины.
3. **`ProjectDrive` (`profile = 'project'`):** детерминированный `drive_id` (`UUIDv5`), авто-папки `/Документы`, `/Таблицы`, `/Материалы задач` (авто-агрегация вложений задач) и `/Внешний доступ` (экстранет для `urn:flex:project:{id}:guest`). Привязанные папки CRM монтируются как виртуальный `shortcut_node`, требующий пересечения `Project ACL ∩ CRM ACL`.
4. **`EntityDrive` (`profile = 'entity'`):** диск/папка конкретной сущности CRM (`sales.deal:{uuid}` и др.), создаваемая лениво/идемпотентно через `files.drives.ensure_entity_drive`.

### 4.2. Гибридная синхронизация ACL (`Principal-Group URN + entity_acl_mirrors + 4-vector pv`)
Решение конфликта `CF-16` объединяет механизмы `#19` и `#15`:
- **Групповые URN (`Principal-Group URN`):** на ресурсах и папках один раз выдаются права не поимённо на 50 000 файлов, а на неизменяемые групповые URN:
  - проектные роли: `urn:flex:project:{project_id}:owner|moderator|member|guest`;
  - оргструктура: `urn:flex:org:dept:{id}:*` / `{ltree}`.
- **Зеркало и эпохи (`files.entity_acl_mirrors` + `files.acl_principal_memberships`):**
  - `apps/crm` при изменении состава участников, отделов или прав сущности инкрементирует `acl_epoch` / `acl_seq` и через Outbox отправляет компактную дельту в Redis-канал `acl:principal:sync` и локальную реплику `files.acl_principal_memberships`, а также события `core.entity.{created,acl_changed,transferred_company,merged,archived}.v1` в `files.entity_acl_mirrors`.
- **4-векторный `pv`-забор (`FourVectorPermissionVersionService`):** вычисляет актуальный вектор версий разрешений (учёт идентичности/роли, оргструктуры, `AppSeat`/тарифа и `acl_seq`/`acl_epoch` ресурса) при каждом входе и сверке сессий. Несовпадение `acl_epoch` разрывает активные WebSocket-сессии за `< 200 мс`.

### 4.3. Hocuspocus v4 (`Collab`) и Univer (`Spreadsheets`)
- **Hocuspocus v4 (`vaulter-collab-hub`, `Collab`):**
  - Таблица `files.collab_rooms` (`node_id PK`, `room_generation`) обеспечивает create-only сидинг (`INSERT ... ON CONFLICT DO NOTHING`).
  - В хуке `onAuthenticate`: валидация имени комнаты по regex `/^[A-Za-z0-9_-]{24,256}$/`, проверка 4-векторного `pv`/`acl_epoch`; при праве только `read` или активном `LegalHold` принудительно ставится `readOnly = true` и запрещаются компакция и удаление версий.
  - `strict_profile = true`: браузерный `clientID ∈ [0..2^32-1]` жёстко привязывается к сокету; серверный одноразовый `clientID` для ИИ/коммитов выделяется из диапазона `(1 << 33) + redis_monotonic_seq`.
  - Предложения `OfficeAiBridge` (`vaulter-ai`) пишутся внеполосно в `files.v_document_suggestions` с привязкой к `Y.encodeRelativePosition` (`yjs_anchor_start`, `yjs_anchor_end`) без мутации живого `Y.Doc` до явного `commit` (`[HITL]`).
- **Univer (`Spreadsheets`):**
  - Идентификатор книги `unitId`, загрузка через `univerAPI.getCollaboration().loadSheetAsync(unitId)`.
  - `GuardedWorkbookRuntime` (`:3100`): режим `t = 4` (Force text) при отсутствии права на запись формул; защита от CSV-инъекций (CWE-1236) при экспорте.

---

## 5. Рендеринг Typst + LibreOffice с SHA-256 контролем (`RendererSandbox`, `DocumentTemplates`)

- **Supply-Chain в `cell-files-heavy` (`docker/app.Dockerfile`):**
  - Удаление apt-дубля LibreOffice (`docker/app.Dockerfile:289-318`).
  - Загрузка **Typst `0.13.1`** и **LibreOffice `26.2.7`** с `downloadarchive.documentfoundation.org` со строгой верификацией `sha256sum --check --strict`.
- **Изоляция `RendererSandbox`:**
  - Запуск: `env -i bwrap --unshare-all --new-session --die-with-parent` под cgroup v2 слайсом `/sys/fs/cgroup/flexcrm_render.slice` (`6 144 MiB`, `memory.swap.max = 0`, пиковая нагрузка `5 120 MiB`).
- **Пул Typst (`8` воркеров):** `256 MiB` на слот, `pids.max = 32`, timeout `10s`, запуск с `--root` и `--input payload=...` после обязательной фильтрации FLS через `FieldRedactor`; стандарт вывода PDF/A-2b (`--pdf-standard a-2b`).
- **Пул LibreOffice (`4` воркера):** `768 MiB` на слот, `pids.max = 64`, timeout `45s`, изолированный профиль `-env:UserInstallation=file:///tmp/lo_profile_${SLOT_ID}`, батчи до `4` `.docx`; при очереди `> 16` задач — возврат `202 Accepted` (`queued_async`).
- **Фиксация результата:** бинарный артефакт шифруется в Data-Plane (`ZeroTxStream`), затем отдельной короткой TX `CommitRenderedRevision` (`files.revisions.commit_rendered`) создаёт ревизию узла.

---

## 6. Двухфазная машина `152-ФЗ` vs `402-ФЗ LegalHold`, крипто-шреддинг DEK и PITR `S12` (`ADR-N27`)

### Правовая коллизия
- **152-ФЗ (ст. 21):** требует уничтожения ПДн за `10` рабочих дней (ч. 3, ч. 5.1) или `30` дней (ч. 4, ч. 5); при невозможности уничтожения по закону — **блокирования** ПДн (ч. 6 ст. 21).
- **402-ФЗ (ст. 29) и Приказ Росархива № 236:** требуют удержания первичных учётных документов (`КС-2`, `КС-3`, `УПД`, `Т-13`, договоры) `>= 5` лет (договоры залога — `10` лет).

### Таблицы и участники контура (схема `files`)
- `files.legal_holds` (без `FOR DELETE` RLS-политики), `files.erasure_jobs`, `files.erasure_job_items`, `files.blob_pointers` (GIN по `subject_person_ids`).
- Компоненты: `FlexCrmSubjectEnumerator`, `PgLegalHoldRepository::evaluateBatch()`, `RequestErasureAction` (`files.nodes.request_erasure`), `GetErasureStatusQuery` (`files.nodes.get_erasure_status`), `PlaceLegalHoldAction`, `ReleaseLegalHoldAction`.

### Двухфазный автомат состояний
1. **Ветвь удержания (`402-ФЗ` — `blocked_by_legal_hold`):**
   - Объекты, попавшие под активный `LegalHold` (`402fz_accounting_primary`, `litigation`, `tax_audit`, `regulatory_investigation`), переводятся в карантин `blocked_by_legal_hold`: скрываются от поиска и ИИ, но DEK и блобы сохраняются.
   - Снятие удержания по истечении `retain_until` или через `ReleaseLegalHoldAction` защищено **SoD** (`CHECK (released_by_user_id <> placed_by_user_id)`), минимальной причиной `>= 20` символов и `dual_control_approver_id`; событие `files.legal_hold.released.v1` возвращает элементы в `PendingEval`.
2. **Ветвь уничтожения (`152-ФЗ`):**
   - **Фаза 1 (`<= 10 мс` в PG TX — крипто-шреддинг DEK):** немедленное обнуление обёрнутого ключа (`dek_wrapped = NULL`), очистка ПДн в метаданных, фиксация `dek_shred_lsn PG_LSN` → статус `awaiting_pitr_horizon`. Уровень `Purge` по NIST SP 800-88 Rev. 2 достигается за счёт того, что открытый текст никогда не попадал на диск/в S3 (TUS + `4 MiB` XChaCha20-Poly1305) и не существует выживших копий DEK в KMS/бэкапах за пределами окна PITR.
   - **Фаза 2 (после прохождения горизонта `NOW() > pitr_safe_after`, барьер `S12`):** физическое выполнение `S3 DeleteObject` + верификация `HeadObject = 404` (`s3_purged`) + генерация 2 обязательных документов по **Приказу РКН № 179** (срок хранения 3 года):
     - `rkn179_log_extract_jsonb` (выгрузка из журнала ИСПДн);
     - `rkn179_act_node_id` (Акт об уничтожении ПДн с ЭП по 63-ФЗ).
