# S02.4 — Пофайловая консолидация всех 54 классов `*Problem` / `*Exception` в `DomainProblem`

> **Модульный срез спецификации:** [`../S02-NAMING-AND-MECHANICAL-RENAME-MAP.md`](../S02-NAMING-AND-MECHANICAL-RENAME-MAP.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

## Таблица 4. Пофайловая судьба всех 54 классов `*Problem.php` / `*Exception.php`

> **Закон (`ADR-N04`):** все 32 разрозненных класса ошибок в `modules/**` консолидируются в единый `FlexChassis\Kernel\Problem\DomainProblem` (`ProblemCategory`, `errorCode` `<domain>.<snake_reason>`, `urn:flexcrm:error:<domain>:<reason>`) + 1 статическую фабрику `<Module>Problems` в `src/Domain/Problems/<Module>Problems.php` (эталон — [`SalesProblems.php`](file:///home/vostrikov/projects/flexcrm/plan-new/examples/modules/SalesProblems.php)); все 4 локальных HTTP-рендерера (`Render*Problem`, `HttpProblemException`) удаляются в пользу глобального `FlexChassis\Runtime\Http\ProblemProjector`. Все 22 исключения в `packages/**` сохраняются в Кольце 0 (`S17`), при этом 21 runtime-исключение (`kernel`, `outbox`, `wire`) наследуют/проектируются через `DomainProblem` + `ProblemProjector`, а `UnsafeDatabaseTargetException` остаётся test-гардом в `packages/testing`.

### 4.1. Классы ошибок модулей и вертикалей (32 файла из 54)

| # | Старый путь (`02-head-47ff495-mechanical-codebase-map.md` §2) | Старый конструктор / роль | Целевой класс-фабрика / действие | Канонический `errorCode` & `ProblemCategory` |
|---:|---|---|---|---|
| 1 | `modules/central/AiMetering/src/Domain/MeteringProblem.php` | `(string $errorCode, int $status, string $message)` | `git mv` → `modules/central/AiMetering/src/Domain/Problems/AiMeteringProblems.php` | `DomainProblem` (`ai_metering.credits_exhausted`, `ai_metering.conflict`, `ai_metering.unavailable`; `QuotaExceeded`, `Conflict`, `ExternalUnavailable`) |
| 2 | `modules/central/Entitlements/src/Contracts/EntitlementProblem.php` | `(string $errorCode, int $status, string $detail, bool $retryable, ?int $retryAfter)` | `git mv` → `modules/central/Entitlements/src/Domain/Problems/EntitlementsProblems.php` | `DomainProblem` (`entitlements.tariff_slot_required`, `entitlements.snapshot_stale`, `entitlements.app_seat_required`; `EntitlementDenied`, `PreconditionFailed`) |
| 3 | `modules/central/GlobalIdentity/src/Domain/IdentityProblem.php` | `(string $errorCode, int $status)` | `git mv` → `modules/central/Identity/src/Domain/Problems/IdentityProblems.php` | `DomainProblem` (`identity.revoked`, `identity.invalid_credentials`, `identity.token_expired`; `Unauthenticated`, `Forbidden`) |
| 4 | `modules/central/Provisioning/src/Contracts/ProvisioningProblem.php` | `(string $errorCode, int $status, string $detail, bool $retryable, ?int $retryAfter)` | `git mv` → `modules/central/Provisioning/src/Domain/Problems/ProvisioningProblems.php` | `DomainProblem` (`provisioning.*`) |
| 5 | `modules/central/Provisioning/src/Domain/ActivatedDatabaseDropForbiddenException.php` | Без `__construct` | **DELETE** → фабрика `ProvisioningProblems::activatedDatabaseDropForbidden()` | `DomainProblem(ProblemCategory::Conflict, 'provisioning.activated_database_drop_forbidden', ...)` |
| 6 | `modules/central/SaasBilling/src/Domain/BillingAdmissionDeniedException.php` | Без `__construct` | **DELETE** → `modules/central/Billing/src/Domain/Problems/BillingProblems::admissionDenied()` | `DomainProblem(ProblemCategory::EntitlementDenied, 'billing.admission_denied', ...)` |
| 7 | `modules/crm/AccessControl/src/Application/AuthorityInOpenTransactionException.php` | Без `__construct` | **DELETE** → `modules/crm/Access/src/Domain/Problems/AccessControlProblems::authorityInOpenTransaction()` | `DomainProblem(ProblemCategory::InvariantViolation, 'access.authority_in_open_transaction', ...)` |
| 8 | `modules/crm/Calendar/src/Domain/CalendarProblem.php` | `(string $errorCode, int $status, string $message)` | `git mv` → `modules/crm/Calendar/src/Domain/Problems/CalendarProblems.php` | `DomainProblem` (`calendar.permission_denied`, `calendar.event_not_found`, `calendar.slot_conflict`, `calendar.invalid_rrule`) |
| 9 | `modules/crm/Crm/src/Contracts/CrmProblem.php` | `(string $errorCode, int $status, string $message, bool $retryable)` | `git mv` → `modules/crm/Sales/src/Domain/Problems/SalesProblems.php` | `DomainProblem` (`sales.deal_not_found`, `sales.deal_version_conflict`, `sales.deal_stage_gate_failed`) |
| 10 | `modules/crm/DynamicProcesses/src/Domain/Runtime/WorkflowProblem.php` | `(string $errorCode, int $status = 422)` | `git mv` → `modules/crm/Workflows/src/Domain/Problems/WorkflowsProblems.php` | `DomainProblem` (`workflows.*`) |
| 11 | `modules/crm/DynamicProcesses/src/Domain/SmartProcess/SmartProcessProblem.php` | `(string $errorCode, int $status = 422)` | `git mv` → `modules/crm/SmartProcesses/src/Domain/Problems/SmartProcessesProblems.php` | `DomainProblem` (`smart_process.*`) |
| 12 | `modules/crm/OrgStructure/src/Contracts/Exceptions/OrgConcurrencyException.php` | `(string $message, ?Throwable $previous)` | **DELETE** → фабрика `OrganizationProblems::concurrencyConflict()` | `DomainProblem(ProblemCategory::Conflict, 'org.concurrency_conflict', ...)` |
| 13 | `modules/crm/OrgStructure/src/Contracts/Exceptions/OrgHierarchyCycleException.php` | `(string $message, ?Throwable $previous)` | **DELETE** → фабрика `OrganizationProblems::hierarchyCycle()` | `DomainProblem(ProblemCategory::Validation, 'org.hierarchy_cycle', ...)` |
| 14 | `modules/crm/OrgStructure/src/Contracts/Exceptions/OrgNotFoundException.php` | `(string $message, ?Throwable $previous)` | **DELETE** → фабрика `OrganizationProblems::nodeNotFound()` | `DomainProblem(ProblemCategory::NotFound, 'org.node_not_found', ...)` |
| 15 | `modules/crm/OrgStructure/src/Contracts/Exceptions/OrgStructureException.php` | `(string $errorCode, int $status, string $message, ?Throwable $previous)` | `git mv` → `modules/crm/Organization/src/Domain/Problems/OrganizationProblems.php` | `DomainProblem` (`org.*`, единый контейнер фабрик модуля `Organization`) |
| 16 | `modules/crm/OrgStructure/src/Contracts/Exceptions/OrgValidationException.php` | `(string $message, string $errorCode, ?Throwable $previous)` | **DELETE** → фабрика `OrganizationProblems::validationFailed()` | `DomainProblem(ProblemCategory::Validation, 'org.validation_failed', ...)` |
| 17 | `modules/crm/OrgStructure/src/Contracts/HttpProblemException.php` | `(string $errorCode, int $status, bool $retryable)` | **DELETE** (рендеринг перенесён в `ProblemProjector`) | Заменено на `ProblemProjector` |
| 18 | `modules/crm/OrgStructure/src/Presentation/Http/Requests/OrgProblem.php` | `(string $errorCode, int $status, bool $retryable)` | **DELETE** (консолидирован в `OrganizationProblems`) | Заменено на `OrganizationProblems::*` + `ProblemProjector` |
| 19 | `modules/crm/TenantCommerce/src/Domain/TenantCommerceException.php` | `(string $errorCode, int $status)` | `git mv` → `modules/crm/Commerce/src/Domain/Problems/CommerceProblems.php` | `DomainProblem` (`commerce.*`: `denied`, `missing`, `invalid`, `conflict`) |
| 20 | `modules/crm/TenantCommerce/src/Infrastructure/CommercePersistenceProblem.php` | `map()` | **DELETE** → фабрика `CommerceProblems::persistenceFailure()` | `DomainProblem(ProblemCategory::Conflict / InvariantViolation, 'commerce.persistence_failure', ...)` |
| 21 | `modules/crm/VerticalHost/src/Domain/VerticalPurgeHoldException.php` | Без `__construct` | **DELETE** → `modules/crm/VerticalHost/src/Domain/Problems/VerticalHostProblems::purgeHoldActive()` | `DomainProblem(ProblemCategory::LegalHoldLocked, 'vertical_host.purge_hold_active', ...)` |
| 22 | `modules/crm/VerticalHost/src/Presentation/Http/Resources/VerticalProblem.php` | `response()` | `git mv` → `modules/crm/VerticalHost/src/Domain/Problems/VerticalHostProblems.php` *(HTTP-рендер в `ProblemProjector`)* | `DomainProblem` (`vertical_host.*`) |
| 23 | `modules/feed/src/Contracts/FeedProblem.php` | **Инвертированный:** `(int $status, string $problem)` | `git mv` → `modules/feed/Feed/src/Domain/Problems/FeedProblems.php` | `DomainProblem` (`feed.*`, без `int $status` в домене) |
| 24 | `modules/files/DocumentTemplates/src/Domain/Render/RenderProblem.php` | `(string $problem, int $status = 422)` | `git mv` → `modules/files/DocumentTemplates/src/Domain/Problems/DocumentTemplatesProblems.php` | `DomainProblem` (`templates.*`) |
| 25 | `modules/files/DocumentVault/src/Infrastructure/Http/RenderVaultProblem.php` | `handle()`, `problem()` | **DELETE** | Заменено на `FlexChassis\Runtime\Http\ProblemProjector` |
| 26 | `modules/files/DocumentVault/src/Infrastructure/Vaulter/RenderLegalHoldMoveProblem.php` | `register()` | **DELETE** → фабрика `DocumentVaultProblems::legalHoldLocked()` | `DomainProblem(ProblemCategory::LegalHoldLocked, 'files.blocked_by_legal_hold', ...)` + `ProblemProjector` |
| 27 | `modules/files/DocumentVault/src/Presentation/Http/Controllers/FilesProblem.php` | `response()` | `git mv` → `modules/files/DocumentVault/src/Domain/Problems/DocumentVaultProblems.php` | `DomainProblem` (`files.*`) |
| 28 | `modules/files/DocumentVault/src/Presentation/Http/Routes/RenderFilesProblem.php` | `handle()`, `safeCode()` | **DELETE** | Заменено на `FlexChassis\Runtime\Http\ProblemProjector` |
| 29 | `modules/files/Spreadsheets/src/Domain/Shared/SpreadsheetProblem.php` | `(string $problem, int $status, array $detail)` | `git mv` → `modules/files/Spreadsheets/src/Domain/Problems/SpreadsheetsProblems.php` | `DomainProblem` (`sheets.*`) |
| 30 | `modules/messenger/src/Application/Webhooks/WebhookProblem.php` | **Инвертированный:** `(int $status, string $code)` | **DELETE** → `modules/feed/Audit/src/Domain/Problems/AuditProblems::webhook*()` | `DomainProblem` (`audit.webhook_*`) |
| 31 | `modules/messenger/src/Domain/MessengerProblem.php` | **Инвертированный:** `(int $status, string $problemCode)` | `git mv` → `modules/messenger/Messenger/src/Domain/Problems/MessengerProblems.php` | `DomainProblem` (`messenger.*`) |
| 32 | `modules/verticals/Construction/src/Presentation/Http/Resources/ConstructionProblem.php` | `handle()`, `databaseProblem()`, `problem()` | `git mv` → `modules/verticals/Construction/src/Domain/Problems/ConstructionProblems.php` | `DomainProblem` (`construction.*`, HTTP-рендеринг передаётся `ProblemProjector`) |

### 4.2. Исключения Кольца 0 — Нейтральное шасси (22 файла из 54, сохраняются в `packages/*`, `S17`)

| # | Старый путь (`02-head-47ff495-mechanical-codebase-map.md` §2) | Пакет / Namespace | Судьба в `plan-new` | `ProblemCategory` / проекция через `ProblemProjector` |
|---:|---|---|---|---|
| 33 | `packages/kernel/src/Database/CrossModuleTransactionException.php` | `FlexChassis\Kernel\Database` | Сохранить в Ring 0 (наследует/проецируется как `DomainProblem`) | `ProblemCategory::InvariantViolation` (`chassis.cross_module_transaction`) |
| 34 | `packages/kernel/src/Database/DirectStateMutationException.php` | `FlexChassis\Kernel\Database` | Сохранить в Ring 0 | `ProblemCategory::InvariantViolation` (`chassis.direct_state_mutation`) |
| 35 | `packages/kernel/src/Database/TenantBindingMismatchException.php` | `FlexChassis\Kernel\Database` | Сохранить в Ring 0 | `ProblemCategory::Forbidden` / `InvariantViolation` (`chassis.tenant_binding_mismatch`) |
| 36 | `packages/kernel/src/Database/TenantConnectionLostException.php` | `FlexChassis\Kernel\Database` | Сохранить в Ring 0 | `ProblemCategory::ExternalUnavailable` (`chassis.tenant_connection_lost`) |
| 37 | `packages/kernel/src/Database/TenantContextSwitchException.php` | `FlexChassis\Kernel\Database` | Сохранить в Ring 0 | `ProblemCategory::InvariantViolation` (`chassis.tenant_context_switch`) |
| 38 | `packages/kernel/src/Database/UnsafeMigrationDownException.php` | `FlexChassis\Kernel\Database` | Сохранить в Ring 0 | `ProblemCategory::InvariantViolation` (`chassis.unsafe_migration_down`) |
| 39 | `packages/kernel/src/StateMachine/InvalidTransitionException.php` | `FlexChassis\Kernel\StateMachine` | Сохранить в Ring 0 | `ProblemCategory::Conflict` (`chassis.invalid_state_transition`) |
| 40 | `packages/outbox/src/Consumer/OutOfOrderDeliveryException.php` | `FlexChassis\Outbox\Consumer` | Сохранить в Ring 0 | `ProblemCategory::Conflict` (`outbox.out_of_order_delivery`) |
| 41 | `packages/outbox/src/Consumer/WorkerLeaseLostException.php` | `FlexChassis\Outbox\Consumer` | Сохранить в Ring 0 | `ProblemCategory::Conflict` (`outbox.worker_lease_lost`) |
| 42 | `packages/outbox/src/DirtySet/RuntimePoisonedException.php` | `FlexChassis\Outbox\DirtySet` | Сохранить в Ring 0 | `ProblemCategory::ExternalUnavailable` (`outbox.runtime_poisoned`) |
| 43 | `packages/outbox/src/Intent/CustodyCasConflictException.php` | `FlexChassis\Outbox\Intent` | Сохранить в Ring 0 | `ProblemCategory::Conflict` (`outbox.custody_cas_conflict`) |
| 44 | `packages/outbox/src/Intent/CustodyDigestMismatchException.php` | `FlexChassis\Outbox\Intent` | Сохранить в Ring 0 | `ProblemCategory::Conflict` (`outbox.custody_digest_mismatch`) |
| 45 | `packages/outbox/src/Intent/InvalidIntentTransitionException.php` | `FlexChassis\Outbox\Intent` | Сохранить в Ring 0 | `ProblemCategory::Conflict` (`outbox.invalid_intent_transition`) |
| 46 | `packages/outbox/src/Writer/OutboxEnvelopeMismatchException.php` | `FlexChassis\Outbox\Writer` | Сохранить в Ring 0 | `ProblemCategory::InvariantViolation` (`outbox.envelope_mismatch`) |
| 47 | `packages/outbox/src/Writer/OutboxIoInTransactionException.php` | `FlexChassis\Outbox\Writer` | Сохранить в Ring 0 | `ProblemCategory::InvariantViolation` (`outbox.io_in_transaction`) |
| 48 | `packages/outbox/src/Writer/OutboxTransactionRequiredException.php` | `FlexChassis\Outbox\Writer` | Сохранить в Ring 0 | `ProblemCategory::InvariantViolation` (`outbox.transaction_required`) |
| 49 | `packages/testing/src/UnsafeDatabaseTargetException.php` | `FlexChassis\Testing` | Сохранить в Ring 0 (`require-dev` гард) | Тестовый барьер, в prod не загружается |
| 50 | `packages/wire/src/Client/WireInTransactionException.php` | `FlexChassis\Wire\Client` | Сохранить в Ring 0 | `ProblemCategory::InvariantViolation` (`wire.call_in_transaction`) |
| 51 | `packages/wire/src/Client/WireTransportException.php` | `FlexChassis\Wire\Client` | Сохранить в Ring 0 | `ProblemCategory::ExternalUnavailable` (`wire.transport_failure`) |
| 52 | `packages/wire/src/Jcs/DuplicateJsonKeyException.php` | `FlexChassis\Wire\Jcs` | Сохранить в Ring 0 | `ProblemCategory::Validation` (`wire.duplicate_json_key`, HTTP `400` + подпись) |
| 53 | `packages/wire/src/Server/CommandInProgressException.php` | `FlexChassis\Wire\Server` | Сохранить в Ring 0 | `ProblemCategory::Conflict` (`wire.command_in_progress`, HTTP `409` + подпись) |
| 54 | `packages/wire/src/Server/PolicyEpochDriftException.php` | `FlexChassis\Wire\Server` | Сохранить в Ring 0 | `ProblemCategory::PreconditionFailed` (`wire.policy_epoch_drift`, HTTP `409/412` + подпись) |

---
