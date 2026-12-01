# Phase 08 — Закалка макро-клетки `apps/files` (`Vaulter*`, `Collab`, `Spreadsheets`, `DocumentTemplates`)

> **Источники истины:** `plan-new/DECISIONS.md` (`ADR-N01..N04`, `ADR-N07..N10`, `ADR-N16..N20`, `ADR-N26`, `ADR-N27`, `ADR-N30..N36`, `CF-01..CF-12`, `CF-14`, `CF-16`, `CF-19`, `CF-20`, инварианты `S00..S21`), `plan-new/06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md`, `plan-new/domains/05-digital-office-files-vaulter-collab-sheets-templates.md`, `plan-new/specs/S04-OPERATIONS-REST-WIRE-EVENTS-AND-MCP-MATRIX.md`.
> **Предусловия фазы:** `E6.6` (Phase 06 завершена: `AzGuard`, 4-контурный FLS, `EntitlementSnapshot v2`, `access.acc_app_seat_assignments`). Ветка `P08` в мастер-DAG выполняется параллельно с `P07`, но внутри монорепозитория карточки `E8.1 -> E8.2 -> E8.3 -> E8.4` интегрируются строго последовательно (`parallel = 1`, `git merge --ff-only`).
> **Выход в Phase 09 (`E9.1`):** закалённая клетка `apps/files` (composer `flexcrm/app-files`, локальный PSR-4 `App\`) с 4 двухуровневыми модулями `modules/files/{DocumentVault,Collab,Spreadsheets,DocumentTemplates}`, чистым Data-Plane (`ZeroTxStream`, TUS 1.0, S3 `If-None-Match: "*"`, XChaCha20-Poly1305 `4 MiB`, `S04`), всеми `13+` Wire-операциями + `3` методами `EntityAuthority`, гибридным ACL (`Principal-Group URN` + `files.entity_acl_mirrors` + 4-векторным `pv` забором), двухфазной машиной `152-ФЗ` vs `402-ФЗ LegalHold` с PITR `S12` и РКН № 179, песочницей `Typst 0.13.1` + `LibreOffice 26.2.7` и полным автосгенерированным каталогом из 23 (+2 в `S04`) MCP-тулов.

---

## 1. Граф карточек Phase 08 и распределение ролей (`executor != reviewer`)

| Card ID | Файл карточки | Модули / Слой | Зависимости | Исполнитель (Primary) | Независимый ревьюер |
|---|---|---|---|---|---|
| **`E8.1`** | `E8.1-files-unified-upload-s04-streaming-and-9-missing-wire-operations.md` | `apps/files`, `modules/files/DocumentVault` | `E6.6` | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (xhigh)` |
| **`E8.2`** | `E8.2-files-hybrid-principal-urn-acl-sync-and-collab-sheets-4vector-pv.md` | `modules/files/{DocumentVault,Collab,Spreadsheets}` | `E8.1` | `agy/gemini-4-neon-high` | `codex/gpt-6.2-astra (high)` |
| **`E8.3`** | `E8.3-files-152fz-crypto-shredding-vs-402fz-legal-hold-and-pitr-s12.md` | `modules/files/DocumentVault` | `E8.2` | `agy/gemini-4-neon-high` | `codex/gpt-6.2-astra (xhigh)` |
| **`E8.4`** | `E8.4-document-templates-typst-ooxml-fls-redactor-and-23-files-mcp-tools.md` | `modules/files/DocumentTemplates`, `apps/files` | `E8.3` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` |

---

## 2. Сводная матрица распределения `13+` Wire-операций и `EntityAuthority` в Phase 08

Все Wire-маршруты подчиняются `NL-WIRE-015` (`POST /internal/v1/<domain>/<resource>/<kebab-action>`), строгим заголовкам `FlexCrm-*` (без `X-`), HMAC-подписи всех `4xx/5xx` ответов (`DomainProblem` + `ProblemProjector`), бюджету `WireDeadlineBudget` (caller `>= 201ms`, receiver `>= 151ms`) и `OperationPipeline` (`Tx0 -> Tx1 -> Tx0`).

| # | Wire Operation ID (`domains/05` / `S04`) | Wire RPC Path | Сценарий (`*Action` / `*Query`) | Карточка-владелец |
|---:|---|---|---|---|
| 1 | `files.nodes.get_meta_batch` | `/internal/v1/files/nodes/get-meta-batch` | `DocumentVault\GetNodeMetaBatchQuery` | **`E8.1`** |
| 2 | `files.nodes.detach_pointers` | `/internal/v1/files/nodes/detach-pointers` | `DocumentVault\DetachNodePointersAction` | **`E8.1`** |
| 3 | `files.nodes.copy_to_entity_drive` | `/internal/v1/files/nodes/copy-to-entity-drive` | `DocumentVault\CopyNodeToEntityDriveAction` | **`E8.1`** |
| 4 | `files.revisions.commit_rendered` | `/internal/v1/files/revisions/commit-rendered` | `DocumentTemplates`/`DocumentVault\CommitRenderedRevisionAction` | **`E8.4`** |
| 5 | `files.drives.ensure_entity_drive` | `/internal/v1/files/drives/ensure-entity-drive` | `DocumentVault\EnsureEntityDriveAction` | **`E8.1`** |
| 6 | `files.uploads.create_session` | `/internal/v1/files/uploads/create-session` | `DocumentVault\CreateUploadSessionAction` | **`E8.1`** |
| 7 | `files.blobs.bind_pointer` | `/internal/v1/files/blobs/bind-pointer` | `DocumentVault\BindBlobPointerAction` | **`E8.1`** |
| 8 | `files.legal_hold.place` | `/internal/v1/files/legal-holds/place` | `DocumentVault\PlaceLegalHoldAction` | **`E8.3`** |
| 9 | `files.legal_hold.evaluate_batch` | `/internal/v1/files/legal-holds/evaluate-batch` | `DocumentVault\EvaluateLegalHoldBatchQuery` | **`E8.3`** |
| 10 | `files.documents.get_read_snapshot` | `/internal/v1/files/documents/get-read-snapshot` | `Collab\GetDocumentReadSnapshotQuery` | **`E8.2`** |
| 11 | `files.documents.apply_proposal` | `/internal/v1/files/documents/apply-proposal` | `Collab\ApplyDocumentProposalAction` | **`E8.2`** |
| 12 | `files.nodes.request_erasure` | `/internal/v1/files/nodes/request-erasure` | `DocumentVault\RequestNodesErasureAction` | **`E8.3`** |
| 13 | `files.nodes.get_erasure_status` | `/internal/v1/files/nodes/get-erasure-status` | `DocumentVault\GetNodesErasureStatusQuery` | **`E8.3`** |
| 14* | `files.nodes.create_collab_document` | `/internal/v1/files/nodes/create-collab-document` | `Collab\CreateCollabDocumentAction` | **`E8.2`** |
| 15* | `files.nodes.create_univer_sheet` | `/internal/v1/files/nodes/create-univer-sheet` | `Spreadsheets\CreateUniverSheetAction` | **`E8.2`** |
| 16* | `files.templates.render_to_folder` | `/internal/v1/files/templates/render-to-folder` | `DocumentTemplates\RenderTemplateToFolderAction` | **`E8.4`** |
| 17* | `files.nodes.promote_from_personal_drive` | `/internal/v1/files/nodes/promote-from-personal-drive` | `DocumentVault\PromotePersonalNodeAction` | **`E8.1`** |
| 18+ | `files.acl.evaluate_batch` | `/internal/v1/files/acl/evaluate-batch` | `DocumentVault\EvaluateFilesAclBatchQuery` | **`E8.2`** |
| 19+ | `files.acl.bump_permission_version` | `/internal/v1/files/acl/bump-permission-version` | `Collab\BumpPermissionVersionAction` | **`E8.2`** |
| 20+ | `files.legal_hold.release` | `/internal/v1/files/legal-holds/release` | `DocumentVault\ReleaseLegalHoldAction` | **`E8.3`** |
| EA1 | `files.entities.resolve_access_batch` | `/internal/v1/files/entities/resolve-access-batch` | `DocumentVault\ResolveFilesAccessBatchQuery` | **`E8.1`** |
| EA2 | `files.entities.get_summary_batch` | `/internal/v1/files/entities/get-summary-batch` | `DocumentVault\GetFilesSummaryBatchQuery` | **`E8.1`** |
| EA3 | `files.entities.exists_batch` | `/internal/v1/files/entities/exists-batch` | `DocumentVault\CheckFilesExistBatchQuery` | **`E8.1`** |

*(Кроме того, все 23/25 `#[ExposeMcp]`-операций `files.*`, `collab.*`, `sheets.*`, `templates.*` автоматически получают внутренние Wire-маршруты через `ManifestCompiler`, а Data-Plane TUS `1.0` и Download идут вне `OperationPipeline` через `ZeroTxStream` в `E8.1`.)*

---

## 3. Сводная матрица распределения 23 (+2 в `S04`) MCP-тулов `apps/files`

Все имена подчиняются `CF-09` (`^(?!mcp__)[a-z][a-z0-9_]{2,63}$`, `0` точек), компилируются `ManifestCompiler` из `#[ExposeMcp]` в `contracts/files/mcp-tools.json`, потолок схем каталога `4 000` токенов; **7** `[HITL]`-инструментов проходят 2-фазный `ConfirmationGate` (`at1:` JCS + личный `AppSeat` аппрувера + эпохи, `CF-19`).

| # | Канонический MCP Tool (`CF-09`) | Сценарий | HITL | Карточка |
|---:|---|---|---|---|
| 1 | `files_search_nodes` | `DocumentVault\SearchNodesQuery` | `None` | `E8.1` |
| 2 | `files_list_folder` | `DocumentVault\ListFolderQuery` | `None` | `E8.1` |
| 3 | `files_get_node_meta` | `DocumentVault\GetNodeMetaQuery` | `None` | `E8.1` |
| 4 | `files_ensure_entity_drive` | `DocumentVault\EnsureEntityDriveAction` | `ConditionalOnTaint` | `E8.1` |
| 5 | `files_create_folder` | `DocumentVault\CreateFolderAction` | `ConditionalOnTaint` | `E8.1` |
| 6 | `files_move_node` | `DocumentVault\MoveNodeAction` | **`[HITL]`** | `E8.1` |
| 7 | `files_update_node_grant` | `DocumentVault\UpdateNodeGrantAction` | **`[HITL]`** | `E8.1` |
| 8 | `files_place_legal_hold` | `DocumentVault\PlaceLegalHoldAction` | **`[HITL]`** | `E8.3` |
| 9 | `files_release_legal_hold` | `DocumentVault\ReleaseLegalHoldAction` | **`[HITL + SoD]`** | `E8.3` |
| 10 | `office_search_content` | `Collab\SearchDocumentContentQuery` | `None` | `E8.2` |
| 11 | `office_describe_document` | `Collab\DescribeDocumentQuery` | `None` | `E8.2` |
| 12 | `office_read_document_excerpt` | `Collab\ReadDocumentExcerptQuery` | `None` (`read_token` 900с) | `E8.2` |
| 13 | `office_propose_document_edit` | `Collab\ProposeDocumentEditAction` | `ConditionalOnTaint` | `E8.2` |
| 14 | `office_commit_document_proposal` | `Collab\CommitDocumentProposalAction` | **`[HITL]`** | `E8.2` |
| 15 | `office_list_comments` | `Collab\ListDocumentCommentsQuery` | `None` | `E8.2` |
| 16 | `office_add_comment` | `Collab\AddDocumentCommentAction` | `ConditionalOnTaint` | `E8.2` |
| 17 | `sheets_describe_workbook` | `Spreadsheets\DescribeWorkbookQuery` | `None` | `E8.2` |
| 18 | `sheets_read_sheet_range` | `Spreadsheets\ReadSheetRangeQuery` | `None` (`read_token` 900с) | `E8.2` |
| 19 | `sheets_propose_formula_or_values` | `Spreadsheets\ApplySheetProposalAction` | **`[HITL]`** | `E8.2` |
| 20 | `sheets_export_range_csv` | `Spreadsheets\ExportRangeCsvAction` | `ConditionalOnTaint` (CWE-1236) | `E8.2` |
| 21 | `templates_list_templates` | `DocumentTemplates\ListTemplatesQuery` | `None` | `E8.4` |
| 22 | `templates_describe_template_variables` | `DocumentTemplates\DescribeTemplateVariablesQuery` | `None` | `E8.4` |
| 23 | `templates_render_template_from_entity` | `DocumentTemplates\RenderTemplateFromEntityAction` | **`[HITL]`** | `E8.4` |
| +24 (`S04`) | `files_promote_from_personal_drive` | `DocumentVault\PromotePersonalNodeAction` | `ConditionalOnTaint` | `E8.1` |
| +25 (`S04`) | `office_get_proposal_status` | `Collab\GetProposalStatusQuery` | `None` | `E8.2` |

*(Алиасы `#19` `drive.ensure_project_drive`, `drive.create_document_in_project`, `drive.generate_from_template` дедуплицируются при регистрации каталога в `E8.4` в пользу `files_ensure_entity_drive`, `Collab`/`Spreadsheets` и `templates_render_template_from_entity`.)*

---

## 4. Общие инварианты зачистки техдолга и безопасности `apps/files`

1. Удалить открытый дубль маршрутов `FilesVaultRoutes.php` без `'api'` / `'auth'` (`E8.1`).
2. Привести `apps/files/composer.json` к `optimize-autoloader`, `classmap-authoritative`, `dont-discover: ["*"]`; убрать `spl_autoload_register` и глобальные классы из `apps/files/bootstrap/providers.php:39-144` (`E8.1`, `E8.2`).
3. Перенести 21 файл уровня `Presentation` из `Infrastructure/` в `Presentation/` (`E8.1`).
4. Убрать `protected $connection = 'pgsql';` из всех 7 миграций `apps/files` и перевести таблицы схемы `files` на 4-политичный `RlsPolicyBuilder` с `(SELECT current_setting('flexcrm.*'))` (`InitPlan`, `CF-08`) — за исключением намеренно защищённой от удаления `files.legal_holds` (без `FOR DELETE` RLS-политики, `E8.1`–`E8.4`).
5. Заменить `'comms'` на `['messenger', 'feed', ...]` в `NodeBatchWireController` (`E8.1`) и `CommitRenderedRevisionAction` (`E8.4`).
6. Заменить локальный `RenderVaultProblem` и переходный `FilesDomainProblemMapper` на канонический `FlexChassis\Kernel\Problem\DomainProblem` + `ProblemProjector` (`ADR-N04`).
7. Обеспечить `pm.max_requests = 1` до зелёного `FpmPoisonReplacementTest` в Phase 11 (`CF-20`).
