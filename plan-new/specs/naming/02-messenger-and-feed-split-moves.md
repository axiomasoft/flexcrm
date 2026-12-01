# S02.2 — Пофайловая карта `git mv` / `git rm` развязки `messenger` и `feed`

> **Модульный срез спецификации:** [`../S02-NAMING-AND-MECHANICAL-RENAME-MAP.md`](../S02-NAMING-AND-MECHANICAL-RENAME-MAP.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

## Таблица 2. Пофайловая карта `git mv` / `git rm` для развязки `messenger` и `feed`

> **Порядок выполнения:** сначала перенос плоских модулей на 2-й уровень (`modules/messenger/{Messenger,Notifications}` и `modules/feed/{Feed,Audit}`), затем `git mv` файлов `Audit\Webhooks` и `Audit\Erasure` в `modules/feed/Audit`, вынос общих компонентов в `packages/{runtime,wire}`, и удаление `apps/comms/` + `Chatom` из `apps/feed`. Ниже указаны точные исходные и конечные пути относительно корня репозитория.

### 2.1. Подъём 4 плоских модулей на 2-й уровень и удаление `apps/comms` / `contracts/comms`

| # | Операция | Старый путь (`HEAD = 47ff495`) | Новый путь (`plan-new`) | Смена Namespace / примечание |
|---|---|---|---|---|
| 1 | `rm -rf` | `apps/comms/` (`storage/runs/{1234abcd,c3242230,f33a46be}/logs/laravel.log`) | **УДАЛЕНО** | Удаление брошенной директории старой клетки; внести в denylist CI (`cells.json`) |
| 2 | `git rm -r` | `contracts/comms/` (`openapi.yaml`, `asyncapi.yaml`, `wire.json`, `mcp-tools.json`) | **УДАЛЕНО** *(разделено на `contracts/messenger/*` и `contracts/feed/*`)* | Сплит 46 REST, 34 AsyncAPI, Wire и 30 MCP по двум клеткам |
| 3 | `git mv` | `modules/messenger/{src,tests,config,composer.json}` | `modules/messenger/Messenger/{src,tests,config,composer.json}` | Composer `flexcrm/mod-messenger`; PSR-4 только `FlexCrm\Modules\Messenger\` |
| 4 | `git mv` | `modules/notifications/{src,tests,config,composer.json}` | `modules/messenger/Notifications/{src,tests,config,composer.json}` | Composer `flexcrm/mod-notifications`; PSR-4 `FlexCrm\Modules\Notifications\` |
| 5 | `git mv` | `modules/feed/{src,tests,composer.json}` | `modules/feed/Feed/{src,tests,composer.json}` | Composer `flexcrm/mod-feed`; удалить `axiomasoft/chatom`, PSR-4 только `FlexCrm\Modules\Feed\` |
| 6 | `git mv` | `modules/audit/{src,tests,composer.json}` | `modules/feed/Audit/{src,tests,composer.json}` | Composer `flexcrm/mod-audit`; PSR-4 `FlexCrm\Modules\Audit\` |

### 2.2. Перенос всех файлов `Audit\Webhooks` из `modules/messenger` → `modules/feed/Audit` (и смежных тестов/миграций)

| # | Операция | Старый путь (`HEAD = 47ff495`) | Новый путь (`plan-new`) | Целевой PSR-4 Namespace / судьба |
|---|---|---|---|---|
| 1 | `git mv` | `modules/messenger/src/Application/Webhooks/DeliveryResult.php` | `modules/feed/Audit/src/Application/Webhooks/DeliveryResult.php` | `FlexCrm\Modules\Audit\Application\Webhooks\DeliveryResult` |
| 2 | `SPLIT/DELETE` | `modules/messenger/src/Application/Webhooks/WebhookProblem.php` | *(удалить файл; фабрики в `modules/feed/Audit/src/Domain/Problems/AuditProblems.php`)* | Заменяется на `DomainProblem` + `AuditProblems::webhook*()` (`ADR-N04`) |
| 3 | `git mv` | `modules/messenger/src/Application/Webhooks/Actions/DeliverOutboundWebhookJob.php` | `modules/feed/Audit/src/Application/Webhooks/Actions/DeliverOutboundWebhookJob.php` | `FlexCrm\Modules\Audit\Application\Webhooks\Actions\DeliverOutboundWebhookJob` *(перенести в `Application/Jobs/`)* |
| 4 | `git mv` | `modules/messenger/src/Application/Webhooks/Ports/ProxymaWebhookDelivery.php` | `modules/feed/Audit/src/Application/Webhooks/Contracts/WebhookDeliveryGateway.php` | `FlexCrm\Modules\Audit\Application\Webhooks\Contracts\WebhookDeliveryGateway` *(убрать вендор `Proxyma` из `Application/`, `NL-PHP-005`)* |
| 5 | `git mv` | `modules/messenger/src/Application/Webhooks/Ports/WebhookControlStore.php` | `modules/feed/Audit/src/Application/Webhooks/Contracts/WebhookControlStore.php` | `FlexCrm\Modules\Audit\Application\Webhooks\Contracts\WebhookControlStore` |
| 6 | `git mv` | `modules/messenger/src/Application/Webhooks/Ports/WebhookDeliveryStore.php` | `modules/feed/Audit/src/Application/Webhooks/Contracts/WebhookDeliveryStore.php` | `FlexCrm\Modules\Audit\Application\Webhooks\Contracts\WebhookDeliveryStore` |
| 7 | `git mv` | `modules/messenger/src/Application/Webhooks/Ports/WebhookEventProjection.php` | `modules/feed/Audit/src/Application/Webhooks/Contracts/WebhookEventProjection.php` | `FlexCrm\Modules\Audit\Application\Webhooks\Contracts\WebhookEventProjection` |
| 8 | `git mv` | `modules/messenger/src/Application/Webhooks/Ports/WebhookFanoutStore.php` | `modules/feed/Audit/src/Application/Webhooks/Contracts/WebhookFanoutStore.php` | `FlexCrm\Modules\Audit\Application\Webhooks\Contracts\WebhookFanoutStore` |
| 9 | `git mv` | `modules/messenger/src/Application/Webhooks/Ports/WebhookSecretCipher.php` | `modules/feed/Audit/src/Application/Webhooks/Contracts/WebhookSecretCipher.php` | `FlexCrm\Modules\Audit\Application\Webhooks\Contracts\WebhookSecretCipher` |
| 10 | `git mv` | `modules/messenger/src/Application/Webhooks/Services/WebhookControl.php` | `modules/feed/Audit/src/Application/Webhooks/Services/WebhookControl.php` | `FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookControl` *(заменить `MessengerAccess` → `OperationContext`)* |
| 11 | `git mv` | `modules/messenger/src/Application/Webhooks/Services/WebhookDestination.php` | `modules/feed/Audit/src/Application/Webhooks/Services/WebhookDestination.php` | `FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookDestination` |
| 12 | `git mv` | `modules/messenger/src/Application/Webhooks/Services/WebhookRetryPolicy.php` | `modules/feed/Audit/src/Application/Webhooks/Services/WebhookRetryPolicy.php` | `FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookRetryPolicy` |
| 13 | `git mv` | `modules/messenger/src/Application/Webhooks/Services/WebhookSignature.php` | `modules/feed/Audit/src/Application/Webhooks/Services/WebhookSignature.php` | `FlexCrm\Modules\Audit\Application\Webhooks\Services\WebhookSignature` |
| 14 | `git mv` | `modules/messenger/src/Infrastructure/Webhooks/AesWebhookSecretCipher.php` | `modules/feed/Audit/src/Infrastructure/Webhooks/AesWebhookSecretCipher.php` | `FlexCrm\Modules\Audit\Infrastructure\Webhooks\AesWebhookSecretCipher` |
| 15 | `git mv` | `modules/messenger/src/Infrastructure/Webhooks/OutboundWebhookOutboxConsumer.php` | `modules/feed/Audit/src/Infrastructure/Webhooks/OutboundWebhookOutboxConsumer.php` | `FlexCrm\Modules\Audit\Infrastructure\Webhooks\OutboundWebhookOutboxConsumer` *(снять фильтр `producerCell === 'comms'`)* |
| 16 | `git mv` | `modules/messenger/src/Infrastructure/Webhooks/OutboundWebhookProjection.php` | `modules/feed/Audit/src/Infrastructure/Webhooks/OutboundWebhookProjection.php` | `FlexCrm\Modules\Audit\Infrastructure\Webhooks\OutboundWebhookProjection` |
| 17 | `git mv` | `modules/messenger/src/Infrastructure/Webhooks/OutboundWebhookWorker.php` | `modules/feed/Audit/src/Infrastructure/Webhooks/OutboundWebhookWorker.php` | `FlexCrm\Modules\Audit\Infrastructure\Webhooks\OutboundWebhookWorker` |
| 18 | `git mv` | `modules/messenger/src/Infrastructure/Webhooks/WireProxymaWebhookDelivery.php` | `modules/feed/Audit/src/Infrastructure/Webhooks/WireProxymaWebhookDelivery.php` | `FlexCrm\Modules\Audit\Infrastructure\Webhooks\WireProxymaWebhookDelivery` |
| 19 | `git mv` | `modules/messenger/src/Infrastructure/Webhooks/Repositories/PgWebhookControlStore.php` | `modules/feed/Audit/src/Infrastructure/Webhooks/Repositories/PgWebhookControlStore.php` | `FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories\PgWebhookControlStore` |
| 20 | `git mv` | `modules/messenger/src/Infrastructure/Webhooks/Repositories/PgWebhookDeliveryStore.php` | `modules/feed/Audit/src/Infrastructure/Webhooks/Repositories/PgWebhookDeliveryStore.php` | `FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories\PgWebhookDeliveryStore` |
| 21 | `git mv` | `modules/messenger/src/Infrastructure/Webhooks/Repositories/PgWebhookFanoutStore.php` | `modules/feed/Audit/src/Infrastructure/Webhooks/Repositories/PgWebhookFanoutStore.php` | `FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories\PgWebhookFanoutStore` |
| 22 | `git mv` | `modules/messenger/src/Infrastructure/Webhooks/Repositories/SignedCommsEntitlements.php` | `packages/runtime/src/Entitlements/RedisSignedEntitlementGate.php` | `FlexChassis\Runtime\Entitlements\RedisSignedEntitlementGate` *(вынос из модуля в Кольцо 0, `S17`)* |
| 23 | `git mv` | `modules/messenger/src/Infrastructure/OutboundWebhookBindings.php` | `modules/feed/Audit/src/Infrastructure/Webhooks/OutboundWebhookBindings.php` | `FlexCrm\Modules\Audit\Infrastructure\Webhooks\OutboundWebhookBindings` *(или вливание в `AuditServiceProvider`)* |
| 24 | `git mv` | `modules/messenger/src/Presentation/Http/Webhooks/WebhookController.php` | `modules/feed/Audit/src/Presentation/Http/Webhooks/WebhookController.php` *(далее → `Application/{Actions,Queries}/*` на `OperationPipeline`)* | На этапе 2 переносится в `Audit`, далее заменяется декларативными `*Action`/`*Query` |
| 25 | `git mv` | `modules/messenger/tests/Unit/OutboundWebhookDeliveryTest.php` | `modules/feed/Audit/tests/Unit/OutboundWebhookDeliveryTest.php` | Обновить namespace и ссылки на `audit.webhook_*` |
| 26 | `git mv` | `modules/messenger/tests/Unit/WebhookControlTest.php` | `modules/feed/Audit/tests/Unit/WebhookControlTest.php` | Обновить namespace |
| 27 | `git mv` | `apps/messenger/database/migrations/2026_06_06_000002_create_comms_outbound_webhooks_and_dlq_tables.php` | `apps/feed/database/migrations/2026_06_06_000002_create_audit_outbound_webhooks_and_dlq_tables.php` | Создаёт `audit.webhook_{subscriptions,deliveries,dlq}` под `feed_migrator` |

### 2.3. Перенос всех 21 файла `Erasure` + 2 ошибочных middleware `Messenger` + миграции `Erasure`

| # | Операция | Старый путь (`HEAD = 47ff495`) | Новый путь (`plan-new`) | Целевой PSR-4 Namespace / примечание |
|---|---|---|---|---|
| 1 | `git mv` | `modules/feed/src/Application/Erasure/ErasureCellReceipt.php` | `modules/feed/Audit/src/Application/Erasure/ErasureCellReceipt.php` | `FlexCrm\Modules\Audit\Application\Erasure\ErasureCellReceipt` |
| 2 | `git mv` | `modules/feed/src/Application/Erasure/ErasureRequest.php` | `modules/feed/Audit/src/Application/Erasure/ErasureRequest.php` | `FlexCrm\Modules\Audit\Application\Erasure\ErasureRequest` |
| 3 | `git mv` | `modules/feed/src/Application/Erasure/Ports/ErasureAuditEvidence.php` | `modules/feed/Audit/src/Application/Erasure/Contracts/ErasureAuditEvidence.php` | `FlexCrm\Modules\Audit\Application\Erasure\Contracts\ErasureAuditEvidence` |
| 4 | `git mv` | `modules/feed/src/Application/Erasure/Ports/ErasureJobs.php` | `modules/feed/Audit/src/Application/Erasure/Contracts/ErasureJobs.php` | `FlexCrm\Modules\Audit\Application\Erasure\Contracts\ErasureJobs` |
| 5 | `git mv` | `modules/feed/src/Application/Erasure/Ports/ErasureParticipants.php` | `modules/feed/Audit/src/Application/Erasure/Contracts/ErasureParticipants.php` | `FlexCrm\Modules\Audit\Application\Erasure\Contracts\ErasureParticipants` |
| 6 | `git mv` | `modules/feed/src/Application/Erasure/Ports/FinalizeErasure.php` | `modules/feed/Audit/src/Application/Erasure/Contracts/FinalizeErasure.php` | `FlexCrm\Modules\Audit\Application\Erasure\Contracts\FinalizeErasure` |
| 7 | `git mv` | `modules/feed/src/Application/Erasure/Services/SubjectErasureOrchestrator.php` | `modules/feed/Audit/src/Application/Erasure/Services/SubjectErasureOrchestrator.php` | `FlexCrm\Modules\Audit\Application\Erasure\Services\SubjectErasureOrchestrator` |
| 8 | `git mv` | `modules/feed/src/Infrastructure/Erasure/AuditErasureEvidence.php` | `modules/feed/Audit/src/Infrastructure/Erasure/AuditErasureEvidence.php` | `FlexCrm\Modules\Audit\Infrastructure\Erasure\AuditErasureEvidence` |
| 9 | `git mv` | `modules/feed/src/Infrastructure/Erasure/CommsErasureParticipants.php` | `modules/feed/Audit/src/Infrastructure/Erasure/CellErasureParticipants.php` | `FlexCrm\Modules\Audit\Infrastructure\Erasure\CellErasureParticipants` *(Wire в `messenger` + `files` + `ai` + intra-cell `FeedSubjectErasure`)* |
| 10 | `git mv` | `modules/feed/src/Infrastructure/Erasure/EraseSubjectWireEndpoint.php` | `modules/feed/Audit/src/Infrastructure/Erasure/EraseSubjectWireEndpoint.php` | `FlexCrm\Modules\Audit\Infrastructure\Erasure\EraseSubjectWireEndpoint` *(операция `feed.erasure.erase_subject_data`)* |
| 11 | `git mv` | `modules/feed/src/Infrastructure/Erasure/ErasureWireAdmission.php` | `modules/feed/Audit/src/Infrastructure/Erasure/ErasureWireAdmission.php` | `FlexCrm\Modules\Audit\Infrastructure\Erasure\ErasureWireAdmission` |
| 12 | `git mv` | `modules/feed/src/Infrastructure/Erasure/ErasureWorker.php` | `modules/feed/Audit/src/Infrastructure/Erasure/ErasureWorker.php` | `FlexCrm\Modules\Audit\Infrastructure\Erasure\ErasureWorker` |
| 13 | `git mv` | `modules/feed/src/Infrastructure/Erasure/KnowKitErasureReceiptConsumer.php` | `modules/feed/Audit/src/Infrastructure/Erasure/KnowKitErasureReceiptConsumer.php` | `FlexCrm\Modules\Audit\Infrastructure\Erasure\KnowKitErasureReceiptConsumer` |
| 14 | `git mv` | `modules/feed/src/Infrastructure/Erasure/WireErasureFiles.php` | `modules/feed/Audit/src/Infrastructure/Erasure/WireErasureFiles.php` | `FlexCrm\Modules\Audit\Infrastructure\Erasure\WireErasureFiles` |
| 15 | `git mv` | `modules/feed/src/Infrastructure/Erasure/WireKnowKitSubjectPurge.php` | `modules/feed/Audit/src/Infrastructure/Erasure/WireKnowKitSubjectPurge.php` | `FlexCrm\Modules\Audit\Infrastructure\Erasure\WireKnowKitSubjectPurge` |
| 16 | `SPLIT` | `modules/feed/src/Infrastructure/Erasure/Repositories/PgErasureContent.php` | • Feed-часть → `modules/feed/Feed/src/Infrastructure/Erasure/PgFeedSubjectErasure.php`<br>• Chatom/Messenger/Ntf-часть → `modules/messenger/Messenger/src/Infrastructure/Erasure/PgMessengerSubjectErasure.php` (за Wire `messenger.erasure.purge_subject`) | Полный разрыв прямого SQL из `feed` в `messenger.*` / `notifications.*` и удаление `Chatom\Messages` из `apps/feed` |
| 17 | `SPLIT` | `modules/feed/src/Infrastructure/Erasure/Repositories/PgErasureInventory.php` | • `audit.*` инвентаризация → `modules/feed/Audit/src/Infrastructure/Erasure/Repositories/PgErasureInventory.php`<br>• `messenger.*` инвентаризация → `modules/messenger/Messenger/src/Infrastructure/Erasure/PgMessengerErasureInventory.php` | Удалить проверку `comms.chatom_*` из `Audit` |
| 18 | `git mv` | `modules/feed/src/Infrastructure/Erasure/Repositories/PgErasureJobs.php` | `modules/feed/Audit/src/Infrastructure/Erasure/Repositories/PgErasureJobs.php` | `FlexCrm\Modules\Audit\Infrastructure\Erasure\Repositories\PgErasureJobs` (`audit.sys_erasure_{jobs,receipts}`) |
| 19 | `git mv` | `modules/feed/src/Infrastructure/Erasure/Repositories/PgFinalizeErasure.php` | `modules/feed/Audit/src/Infrastructure/Erasure/Repositories/PgFinalizeErasure.php` | `FlexCrm\Modules\Audit\Infrastructure\Erasure\Repositories\PgFinalizeErasure` |
| 20 | `git mv` | `modules/feed/src/Presentation/Http/Erasure/EraseSubjectWireController.php` | `modules/feed/Audit/src/Presentation/Http/Erasure/EraseSubjectWireController.php` *(далее → `EraseSubjectDataAction` `#[ExposeWire]`)* | `FlexCrm\Modules\Audit\Presentation\Http\Erasure\EraseSubjectWireController` |
| 21 | `git mv` | `modules/feed/src/Presentation/Http/Erasure/ErasureController.php` | `modules/feed/Audit/src/Presentation/Http/Erasure/ErasureController.php` *(далее → `RequestSubjectErasureAction`, `GetErasureJobQuery`, `GetErasureReceiptQuery`)* | `FlexCrm\Modules\Audit\Presentation\Http\Erasure\ErasureController` |
| 22 | `git mv` | `modules/feed/tests/Unit/SubjectErasureOrchestratorTest.php` | `modules/feed/Audit/tests/Unit/SubjectErasureOrchestratorTest.php` | Обновить namespace и моки Wire-участников |
| 23 | `git mv` | `modules/feed/tests/Integration/CommsWebhookAndErasureRlsTest.php` | `modules/feed/Audit/tests/Integration/AuditWebhookAndErasureRlsTest.php` | Проверка RLS под `feed_{runtime,worker}` |
| 24 | `git mv` | `apps/feed/database/migrations/2026_06_06_000001_create_comms_erasure_jobs_and_receipts_tables.php` | `apps/feed/database/migrations/2026_06_06_000001_create_audit_erasure_jobs_and_receipts_tables.php` | Создаёт `audit.sys_erasure_{jobs,receipts}` |
| 25 | `SPLIT + git rm` | `apps/feed/database/migrations/2026_06_06_000003_add_comms_worker_checkpoints.php` | • Вынести часть `messenger.msg_erasure_executions` в `apps/messenger/database/migrations/2026_06_06_000001_create_messenger_erasure_executions_and_policies.php`<br>• Удалить `2026_06_06_000003_*` | Ликвидация cross-cell `ALTER TABLE` и cross-schema RLS |
| 26 | `git mv` | `modules/messenger/src/Presentation/Http/Erasure/RequireMessengerTariff.php` | `modules/messenger/Messenger/src/Presentation/Http/Middleware/RequireMessengerTariff.php` | Исправление ошибочной папки `Erasure/` → `Middleware/` |
| 27 | `git mv` | `modules/messenger/src/Presentation/Http/Erasure/RequireOmnichannelWebhookEntitlement.php` | `modules/messenger/Messenger/src/Presentation/Http/Middleware/RequireOmnichannelWebhookEntitlement.php` | Исправление ошибочной папки `Erasure/` → `Middleware/` |

### 2.4. Вынос `Audit\Infrastructure\Security\*` в шасси и зачистка `Chatom` / `Messenger` из `apps/feed` и `modules/feed`

| # | Операция | Старый путь (`HEAD = 47ff495`) | Новый путь (`plan-new`) | Что делается |
|---|---|---|---|---|
| 1 | `git mv` | `modules/audit/src/Infrastructure/Security/AuditProcessScope.php` | `packages/runtime/src/Tenancy/CellProcessScope.php` | `FlexChassis\Runtime\Tenancy\CellProcessScope` (`S17`, общий для всех клеток) |
| 2 | `git mv` | `modules/audit/src/Infrastructure/Security/AuditActiveSession.php` | `packages/wire/src/Server/WireActiveSession.php` | `FlexChassis\Wire\Server\WireActiveSession` |
| 3 | `git mv` | `modules/audit/src/Infrastructure/Security/PgAuditEpochFence.php` | `packages/wire/src/Server/PgAccessEpochFence.php` | `FlexChassis\Wire\Server\PgAccessEpochFence` |
| 4 | `git rm` | `modules/messenger/src/Infrastructure/CommsRuntimeBindings.php` | **УДАЛЕНО** *(заменено на `FlexChassis\Runtime\CellRuntimeBindings`)* | Устранение сцепки `messenger` ↔ `audit` |
| 5 | `git rm` | `apps/feed/config/chatom.php` | **УДАЛЕНО** | Удаление конфига Chatom из клетки `feed` |
| 6 | `git rm` | `modules/feed/src/Infrastructure/ChatomFeed/ChatomFeedStore.php` | **УДАЛЕНО** *(заменяется на `SocKitPostStore` + `FeedRichDocument::fromPlainText()`)* | Удаление единственного потребителя `Chatom\Messages\MessageDocument` в `feed` |
| 7 | `git rm` | `modules/feed/src/Infrastructure/Providers/CompanyFeedServiceProvider.php` | **УДАЛЕНО** *(слито в `modules/feed/Feed/src/Infrastructure/Providers/FeedServiceProvider.php`)* | Ликвидация дубля `CompanyFeedServiceProvider` |
| 8 | `EDIT` | `apps/feed/composer.json` | `apps/feed/composer.json` | Удалить 4 пакета `axiomasoft/chatom*` из `require` и `repositories`, удалить 8 строк `Messenger\*`, `Notifications\*`, `Audit\*\Webhooks`, `Messenger\*\Erasure` |
| 9 | `EDIT` | `apps/feed/bootstrap/providers.php` | `apps/feed/bootstrap/providers.php` | Удалить `ChatomServiceProvider`, `AttachmentsServiceProvider`, `PollServiceProvider`, `VoiceMessageServiceProvider`, `FeedInfrastructureServiceProvider`, `MessengerAccess` |
| 10 | `EDIT` | `apps/feed/bootstrap/FeedFeaturesServiceProvider.php` | `apps/feed/bootstrap/FeedFeaturesServiceProvider.php` | Удалить все `use Chatom\*`, `use FlexCrm\Modules\Messenger\*`, `use FlexCrm\Modules\Notifications\*`, `CommsEventConsumer`, `ReverbRealtimePublisher` |
| 11 | `EDIT` | `apps/feed/bootstrap/ErasureBindings.php` | `apps/feed/bootstrap/ErasureBindings.php` | Перевести на `FlexCrm\Modules\Audit\*\Erasure`, удалить `Chatom\Messages`, `RealtimeSessions`, `ReverbRealtimePublisher`, `reverb_state` |
| 12 | `EDIT` | `apps/feed/config/database.php` | `apps/feed/config/database.php` | Удалить секцию `'reverb_state'` (`require modules/notifications/config/reverb-state.php`), установить `DB_DATABASE=feed`, `search_path=feed,audit,integration,ext,pg_temp`, Redis `prefix => 'feed_'` |
| 13 | `EDIT` | `apps/feed/config/broadcasting.php` | `apps/feed/config/broadcasting.php` | Убрать `require modules/notifications/config/broadcasting.php`, установить автономный `['default' => 'null']` |
| 14 | `EDIT` | `apps/feed/service.json` | `apps/feed/service.json` | Удалить `axiomasoft/chatom*`, `vendor_tables: chatom_*`, `comms_social_*` → `feed_*` |

---
