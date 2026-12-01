# Доменная книга 02: Access, 4-Контурный FLS, Модульные Тарифы, Биллинг и AI-Биллинг (domains/02-access-control-fls-tariffs-and-billing.md)

## 1. Общие архитектурные каноны 4 модулей и философия Open-Core

### 1.1. Конституционные каноны (`DECISIONS.md`)

| Параметр | Канон для `crm/Access`, `central/Entitlements`, `central/Billing`, `central/AiMetering` |
|---|---|
| **Топология клеток (`ADR-N07`)** | `crm` (`apps/crm`, БД `acc_<hex>`, роли `crm_core_runtime`/`crm_core_worker`) и `central` (`apps/central`, БД `flexcrm_control`, соединение `'control_plane'`, роли `cp_runtime`/`cp_worker`) |
| **Раскладка модулей (`ADR-N08`)** | Строго 2 уровня: `modules/<cell>/<Module>/src/{Domain,Application,Infrastructure,Presentation}` |
| **Каноническое имя `Access`** | Путь **`modules/crm/Access`**, PSR-4 **`FlexCrm\Modules\Access\`**, Composer **`flexcrm/mod-access`** (схема `access` в `acc_<hex>`) |
| **Остальные 3 модуля (`ADR-N08`, `CF-02`, `CF-03`)** | `modules/central/Entitlements` (`FlexCrm\Modules\Entitlements\`, `flexcrm/mod-entitlements`), `modules/central/Billing` (`FlexCrm\Modules\Billing\`, `flexcrm/mod-billing`, заменяет `SaasBilling`), `modules/central/AiMetering` (`FlexCrm\Modules\AiMetering\`, `flexcrm/mod-ai-metering`) |
| **Кольцо 0 / Кольцо 1 (`ADR-N01`, `CF-01`, `CF-04`)** | Кольцо 0: `packages/{kernel,wire,outbox,runtime,testing}` (`FlexChassis\*`, 0 продуктовых литералов `S17`). Кольцо 1: `packages/sdk` (`axiomasoft/flex-sdk`, `FlexCrm\Sdk\*`, строго 0 I/O). Канонический контракт **`TariffGate`** (`FlexCrm\Sdk\Entitlements\TariffGate`) живёт строго в **`packages/sdk`** (не в `kernel`), при этом N−1 переходные алиасы **`TariffGatePort`** внутри ядра сохраняются на окно обратной совместимости без преждевременного удаления |
| **CQRS без шины (`ADR-N03`, `CF-05`)** | Мутации: `Application/Actions/<VerbNoun>Action::execute(<VerbNoun>Input $in, OperationContext $ctx): <VerbNoun>Output` (`#[\NoDiscard]`). Чтение: `Application/Queries/<Get\|List\|SearchNoun>Query::execute(...)` (`#[\NoDiscard]`). Координаторы: `Application/Services/*Service.php`. Атрибуты `#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]` прямо на `*Action`/`*Query`; исполнение через `OperationPipeline` (`Tx0 -> Tx1 -> Tx0`) и AOT `ManifestCompiler` (`bootstrap/cache/flex_manifest.php`) |
| **Интерфейсы (`ADR-N09`, `CF-04`)** | Чистые ролевые имена без суффиксов `*Port`/`*Interface` в `packages/sdk` и доменных модулях (`DealRepository`, `EntityAuthority`, `TariffGate`, `SeatAllocator`, `TariffPriceCalculator`), реализации `Pg*Repository`, `Wire*`, `Redis*`. В `packages/kernel` сохраняются публичные `*Port` с версионированными алиасами; в `Billing` сохраняется N−1 контракт `AiFinaExportPort::pull()/acknowledge()`; вендорные FQCN (`.private-vendor/*`) неприкосновенны |
| **PG 19 схемы и RLS (`S07–S09`, `CF-06..CF-08`)** | 1 схема = 1 владелец (`access` в `acc_<hex>`; `entitlements`, `billing`, `ai_metering` в `flexcrm_control`). Строго `ENABLE + FORCE ROW LEVEL SECURITY`, 4 раздельные политики (`SELECT`, `INSERT`, `UPDATE`, `DELETE`) через `RlsPolicyBuilder` с некоррелированным `(SELECT current_setting(...))` (`InitPlan`) и префиксом GUC `flexcrm.*` (запрет `app.*`, `FOR ALL`, `BYPASSRLS`, сессионных `pg_advisory_lock`, `public` в `SECURITY DEFINER search_path`) |
| **Wire RPC и ошибки (`ADR-N04`, `CF-10`, `CF-14`)** | `POST /internal/v1/<domain>/<resource>/<kebab-action>`, заголовки строго `FlexCrm-*` (без `X-`), обязательная HMAC-подпись всех 4xx/5xx ответов, бюджет caller `>= 201ms` / receiver `>= 151ms` (`150ms` резерв), ошибки через `FlexChassis\Kernel\Problem\DomainProblem` + `ProblemProjector` (`urn:flexcrm:error:<domain>:<reason>`) |
| **MCP (`ADR-N30`, `ADR-N38`, `CF-09`)** | Stateless `McpHub` (`POST /mcp`, `knowkit/mcp-bridge`, профиль `2026-03-26` + совместимость с `2025-11-25` и `2026-07-28`), имена строго `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (`<domain>_<verb>_<noun>`, 0 точек), 2-фазный HITL `ConfirmationGate` (`at1:` JCS hash + `AppSeat`) |

### 1.2. Философия Open-Core Ready для пакетов `.private-vendor/*` (Кольцо 0.5)

Пять собственных доменно-нейтральных пакетов Axioma (`.private-vendor/*`: **`AzGuard`**, **`Tariffler`**, **`Billium`**, **`Commerz`**, **`ControLLM`**) образуют Кольцо 0.5 и подчиняются жёсткому архитектурному контракту **Open-Core Ready** (`ADR-N05`):

1. **Компактное самодостаточное ядро + чистые SPI-расширения:** каждый пакет предоставляет минимальное, строго типизированное и самодостаточное ядро с расширяемыми SPI-интерфейсами и стратегиями без раздувания под конкретные сценарии CRM.
2. **Нулевая связность с продуктовыми терминами (`FlexCrm\*`):** внутри `.private-vendor/*` запрещены любые импорты `FlexCrm\*` и хардкод бизнес-терминов FlexCRM (таких как `deal`, `construction`, `aifina`, `acc_<hex>`). Вся доменная адаптация живёт строго в `Infrastructure/`-слое модулей `Access`, `Entitlements`, `Billing` и `AiMetering`.
3. **Развитие upstream вместо обходных костылей:** при выявлении нехватки нужной точки расширения разрешается и рекомендуется дорабатывать пакеты `axiomasoft/*` upstream (чистое расширение SPI/контракта с прицелом на open-source публикацию части пакетов) вместо костыльных обёрток в `modules/*`.
4. **Нуль вендорных миграций (`S21`):** автоматическая загрузка миграций (`loadMigrationsFrom()` / `auto_load_migrations`) полностью отключена для всех 5 пакетов; структура таблиц, партиции, `FORCE ROW LEVEL SECURITY` и `SECURITY DEFINER` процедуры контролируются и мигрируются исключительно средствами самого FlexCRM (`FlexTenantMigration` и миграции Control Plane).

---

## 2. Точная структура папок и состав 4 модулей

### 2.1. Модуль `modules/crm/Access` (`FlexCrm\Modules\Access\`, `flexcrm/mod-access`)

**Зона ответственности:** 7-контурная модель доступа (`Tx0 -> Tx1`), адаптеры к реальным SPI `AzGuard\*`, AOT-компиляция `PermissionCatalogContributor`, пользовательские динамические роли (`ltree` оргструктуры + `ResourceScopeResolver` + Stage Scoping), сессионная единственная активная роль (`|active_roles| = 1`), `AntiEscalationPolicyGuard`, DB-уровневый Anti-Lockout последнего владельца, 4-контурный FLS (`FieldPolicyEnforcer` + `LeakproofQueryCompiler`), Redis-кэш 4 эпох `{authz:<accountId>}`, резолюция UI-слотов `AppPlacements` (`PlacementResolver`), делегированный SSO-шлюз `SiblingSsoDelegationService` и tenant-проекция `AppSeat` (`access.acc_seat_pool_caps`, `access.acc_app_seat_assignments`, `access.acc_seat_mutation_outbox`).

```text
modules/crm/Access/
├── composer.json                                     # flexcrm/mod-access, PSR-4 FlexCrm\Modules\Access\
└── src/
    ├── Domain/
    │   ├── Contracts/                                # Ролевые контракты: RoleRepository, AssignmentRepository, EpochFenceRepository, SeatProjectionRepository
    │   ├── Entities/                                 # Role, RoleAssignment, ActiveRoleSession, AppSeatAssignment, RolePresetLineage
    │   ├── Events/                                   # access.active_role.switched.v1, seat.custody.confirmed/released/transferred
    │   ├── Guards/
    │   │   └── AntiEscalationPolicyGuard.php         # Poset-проверка DataScope::covers() & FieldPolicyMode::covers(), запрет мутации собственной active_role_id
    │   └── ValueObjects/                             # Использует Ring 1 FlexCrm\Sdk\Access\{DataScope, FieldPolicyMode, FlsStorageKind, RiskClass, SystemRoleArchetype} + AuthzContextToken
    ├── Application/
    │   ├── Actions/
    │   │   ├── SwitchActiveRoleAction.php            # Переключение |active_roles| = 1, проверка AppSeat, role_epoch++, access.active_role.switched.v1
    │   │   ├── ReleaseAppSeatAction.php              # Снятие tenant-проекции AppSeat, app_seat_epoch++, переход в fallback_role_id или NULL
    │   │   ├── CreateRoleAction.php                  # Создание динамической роли (ConfirmationGate at1: + AntiEscalationPolicyGuard)
    │   │   ├── UpdateRoleAction.php                  # Обновление прав/FLS роли (ConfirmationGate at1: + Anti-Lockout)
    │   │   ├── AssignRoleAction.php                  # Назначение роли на account/company/department_subtree/project/pipeline/resource/own
    │   │   └── RevokeRoleAction.php                  # Отзыв назначения роли (ConfirmationGate at1: + Anti-Lockout)
    │   ├── Queries/
    │   │   ├── ListPermissionCatalogQuery.php        # Чтение скомпилированного каталога прав и FLS-полей
    │   │   ├── ListRolesQuery.php                    # Список системных пресетов и пользовательских ролей
    │   │   ├── GetRolePermissionsQuery.php           # Детализация прав, DataScope и FLS выбранной роли
    │   │   ├── ListUserAssignmentsQuery.php          # Список назначений ролей актора на орг-узлах и ресурсах
    │   │   ├── ExplainDecisionQuery.php              # 7-ступенчатая трасса access_explain_decision
    │   │   └── EvaluateAccessBatchQuery.php          # Межклеточный batch-вызов (POST /internal/v1/crm/access/evaluate-batch)
    │   ├── Services/
    │   │   ├── TenantPermissionCatalogSynchronizer.php # 3-way diff сидинг ролей в access.acc_role_preset_lineage (Critical не автодобавляется)
    │   │   ├── FieldPolicyEnforcer.php               # sanitizeRecord(), assertWritableOrFail(), 4-контурный FLS (+ isExportContext)
    │   │   ├── LeakproofQueryCompiler.php            # compile(), анти-оракул filter/sort/groupBy/sum, SavedViews, FTS, адаптивный DepartmentTree (<=128 vs >128)
    │   │   ├── PlacementResolver.php                 # 5-факторная резолюция UI-слотов AppPlacements, кэш {ui:<acc>}:placements:...
    │   │   └── SiblingSsoDelegationService.php       # OAuth 2.1 + PKCE + RFC 8707 + Ed25519 для iFina (15m / 60s launch_token)
    │   └── Contracts/                                # Внутренние контракты приложения Access
    ├── Infrastructure/
    │   ├── AzGuard/                                  # Адаптеры реальных SPI AzGuard\*:
    │   │   ├── CompiledPermissionCatalogSource.php   # ProvidesPermissions -> bootstrap/cache/access_catalog.php (~0.1 мс)
    │   │   ├── DatabaseDynamicRoleSource.php         # DynamicRoleSource -> access.acc_roles / acc_role_permissions / acc_role_assignments
    │   │   ├── TenantRoleAndGrantSource.php          # ProvidesRoles / ProvidesRoleGrants / ProvidesGrants
    │   │   ├── ActiveRoleGrantCondition.php          # GrantCondition (role_id === $ctx->activeRoleId + StageScopeGrantCondition)
    │   │   ├── TariffEntitlementRestriction.php      # Restriction + FiltersAccessQueries (EntitlementSnapshot v2, exemptsSuperAdmin = false)
    │   │   ├── AppSeatEntitlementRestriction.php     # Restriction + FiltersAccessQueries (UserAppSeat, exemptsSuperAdmin = false)
    │   │   ├── OverQuotaReadOnlyRestriction.php      # Restriction для read_only_excess (Read = true, Mutate = 403)
    │   │   ├── OrgLtreeAssignmentScopeEvaluator.php  # QueryableAssignmentScopeEvaluator (адаптивный <=128 / ltree >128)
    │   │   ├── EntityResourceScopeResolver.php       # ResourceScopeResolver (EntityRef -> AccessScope)
    │   │   ├── EpochFenceReadGuard.php               # FencesReads -> access.verify_epoch_fence_v1
    │   │   ├── AccessScopeQueryFilter.php            # FiltersAccessQueries -> LeakproofQueryCompiler
    │   │   ├── FourEpochCacheKeySaltProvider.php     # CacheKeySaltProvider (acc:cmp:role:rev:pol:rol:seat)
    │   │   ├── FlexCrmGucTransactionInitializer.php  # TransactionContextInitializer -> SET LOCAL flexcrm.*
    │   │   ├── Tx0GuardBeforeHook.php                # BeforeHook -> проверка DB::transactionLevel() === 0
    │   │   ├── ExplainTraceAfterHook.php             # AfterHook -> сбор трассы для access_explain_decision
    │   │   ├── AntiEscalationChangeParticipant.php   # ChangeParticipant -> блокировка эскалации + role_epoch++
    │   │   ├── FlexCrmActorSubject.php               # AzGuardSubject (штатный vs external per_seat_standalone)
    │   │   └── ActorSubjectResolver.php              # SubjectResolver
    │   ├── Persistence/                              # PgRoleRepository, PgAssignmentRepository, PgActiveRoleSessionRepository, PgAppSeatProjectionRepository, PgEpochFenceRepository
    │   ├── Cache/                                    # RedisAuthzEpochCache ({authz:<acc>}:epochs и :ctx:...), RedisSeatCache ({ent:<acc>}:seats:<app_seat_epoch>)
    │   └── Console/                                  # artisan access:catalog:compile (AOT-компиляция каталога прав)
    └── Presentation/
        ├── Http/                                     # Генерируемые OperationPipeline маршруты (/api/v1/ui/placements и др.)
        ├── Wire/                                     # POST /internal/v1/crm/access/evaluate-batch
        └── Mcp/                                      # Автогенерация из #[ExposeMcp] (9 тулов access_*)
```

### 2.2. Модуль `modules/central/Entitlements` (`FlexCrm\Modules\Entitlements\`, `flexcrm/mod-entitlements`)

**Зона ответственности:** Control Plane плоскости 1 (`flexcrm_control`, соединение `'control_plane'`, схема `entitlements`): версионированный GitOps-каталог `tariff-catalog.v2.json`, пулы мест аккаунта (`cp_account_seat_pools`), сериализованная выдача/пересадка/отзыв лицензий (`cp_seat_allocations`) с Ed25519 `custody_proof`, привязанным к `pool_epoch`, генерация компактного подписанного `EntitlementSnapshot v2` (`< 16 KiB`), храповик 14-дневного `grace_over_quota` → `read_only_excess` исключительно для избыточных мест, реконсиляция 30-секундных лизов (`reserved_lease`).

```text
modules/central/Entitlements/
├── composer.json                                     # flexcrm/mod-entitlements, PSR-4 FlexCrm\Modules\Entitlements\
└── src/
    ├── Domain/
    │   ├── Contracts/                                # Реализует/использует Ring 1 FlexCrm\Sdk\Entitlements\{TariffGate, SeatAllocator} + CatalogRepository, SeatPoolRepository, SeatAllocationRepository
    │   ├── Entities/                                 # AccountSeatPool, SeatAllocation, CatalogVersion, CatalogComponent, ComponentEdition
    │   └── ValueObjects/                             # Использует FlexCrm\Sdk\Entitlements\{AccessIntent, SeatReleaseReason, SeatPoolState, AppSeatAccessDecision, SeatCustodyGrant}
    ├── Application/
    │   ├── Actions/
    │   │   ├── AssignBaseSeatAction.php              # Выдача базового пула plan:base (assignBaseSeat)
    │   │   ├── ReleaseBaseSeatAction.php             # Снятие plan:base с защитой requires_base_seat (releaseBaseSeat)
    │   │   ├── AssignAppSeatAction.php               # Wire POST /internal/v1/central/seats/assign + MCP tariffs_assign_app_seat + HITL
    │   │   ├── RevokeAppSeatAction.php               # Отзыв AppSeat (releaseAppSeat) + MCP tariffs_revoke_app_seat + сжатие grace_excess_seats + pool_epoch++
    │   │   ├── TransferAppSeatAction.php             # Атомарный transferAppSeat при 10/10 + MCP tariffs_transfer_app_seat (pool_epoch++, 0 мс окна 9/10)
    │   │   ├── ReleaseAllUserSeatsAction.php         # Сага org.user.deactivated -> releaseAllUserSeats()
    │   │   ├── ConfirmSeatLeaseAction.php            # confirmSeatLease(allocationId): reserved_lease -> active
    │   │   └── ResolveOverQuotaSeatsAction.php       # Открепление избыточных мест (MCP tariffs_resolve_over_quota_seats + HITL)
    │   ├── Queries/
    │   │   ├── GetCatalogQuery.php                   # MCP tariffs_get_catalog
    │   │   ├── GetSubscriptionUsageQuery.php         # MCP tariffs_get_subscription_usage
    │   │   ├── ListAppSeatAssignmentsQuery.php       # MCP tariffs_list_app_seat_assignments
    │   │   └── GetEntitlementSnapshotQuery.php       # Pull-выдача подписанного EntitlementSnapshot v2
    │   └── Services/
    │       ├── Ed25519SnapshotSigner.php             # Подпись RFC 8785 JCS EntitlementSnapshot v2 (< 16 KiB) и custody_proof(account_id, slot_key, user_id, assignment_id, pool_epoch)
    │       ├── SeatCustodyReconcilerService.php      # Воркер reconcileSeatCustody (каждые 5 мин) + lease sweeper (каждые 30 сек)
    │       └── OverQuotaGraceTransitionService.php   # Переход grace_over_quota (14д) -> read_only_excess только для избыточных мест
    ├── Infrastructure/
    │   ├── Persistence/                              # PgCatalogRepository, PgSeatPoolRepository (ORDER BY slot_key<>'plan:base' FOR UPDATE), PgSeatAllocationRepository (PG 19 ON CONFLICT DO SELECT FOR UPDATE)
    │   ├── Tariffler/                                # Адаптеры axiomasoft/tariffler (AuthorityVerifier, CoverageContributor, FeatureEvaluator, trf_grants, trf_grant_freezes)
    │   └── Wire/                                     # Системный WireServicePrincipal('central.tariffler') для пуша снапшотов в apps/crm
    └── Presentation/
        ├── Wire/                                     # POST /internal/v1/central/seats/{assign,transfer,confirm-lease}
        └── Mcp/                                      # Автогенерация из #[ExposeMcp] (tariffs_get_catalog, tariffs_get_subscription_usage, tariffs_assign/revoke/transfer/resolve_over_quota_seats)
```

### 2.3. Модуль `modules/central/Billing` (`FlexCrm\Modules\Billing\`, `flexcrm/mod-billing`)

**Зона ответственности:** Замена `SaasBilling` (`ADR-N08`), снятие заглушки `pre_billing_stub`, точный калькулятор цен `TariffPriceCalculator` на `brick/math` (0 `float`, копейки, co-terming, посекундная прорация, НДС 22%/УСН/149.2.26, метод Гамильтона, 15-мин `quote_jcs_hash`), оркестрация `Tariffler` + `Commerz` (без `commerz-subscriptions`) + `Billium` + `ControLLM`, AR-инвойсы, Multi-Seller `OrderGroup #1..N`, 54-ФЗ (ФФД 1.2), ЭДО УПД 5.03 / УКД 5.02 и экспорт финансовых/подписочных фактов в `iFina` через Outbox (`SubledgerJournalReadyV1`) с сохранением N−1 контракта `AiFinaExportPort::pull()/acknowledge()`.

```text
modules/central/Billing/
├── composer.json                                     # flexcrm/mod-billing, PSR-4 FlexCrm\Modules\Billing\
└── src/
    ├── Domain/
    │   ├── ValueObjects/
    │   │   ├── BillingCycle.php                      # Enum: monthly | quarterly | annual
    │   │   ├── TaxRegime.php                         # Enum: vat_exempt_149_2_26 | vat_22 | vat_0 | usn_no_vat | usn_vat_5 | usn_vat_7
    │   │   └── MoneyAmount.php                       # BigInteger $minor + allocateSignedRationals() (знаковый метод Гамильтона)
    │   ├── Events/                                   # billing.subledger.journal_ready.v1 (SubledgerJournalReadyV1)
    │   └── Contracts/                                # PricingQuoteRepository, InvoiceRepository, TaxDocumentRepository
    ├── Application/
    │   ├── Contracts/
    │   │   ├── TariffPriceCalculator.php             # calculate(TariffQuoteRequest): TariffQuoteBreakdown; consumeLockedQuote(...): TariffQuoteBreakdown
    │   │   └── AiFinaExportPort.php                  # N−1 контракт совместимости: pull() / acknowledge() для экспорта в iFina
    │   ├── Actions/
    │   │   ├── CreateAmendmentDraftAction.php        # MCP billing_create_amendment_draft (фиксация quote на 15 мин, черновик счёта, checkout_url, HITL + No Auto-Charge)
    │   │   ├── FinalizePaymentSettlementAction.php   # Обработка payment.settled / net_terms.authorized -> Tariffler / ControLLM
    │   │   ├── HandlePastDueRollbackAction.php       # Откат только ревизии просроченного mid-cycle аддона в trf_assignment_revisions
    │   │   └── IssueRefundWithFreezeAction.php       # Возврат прихода после trf_grant_freezes + сверка остатка ControLLM
    │   ├── Queries/
    │   │   ├── CalculateQuoteQuery.php               # MCP tariffs_calculate_quote (pure-расчёт / lockQuote)
    │   │   └── ListInvoicesQuery.php                 # MCP billing_list_invoices (счета Billium, чеки 54-ФЗ, УПД 5.03, УКД 5.02)
    │   └── Services/
    │       ├── HamiltonTariffPriceCalculator.php     # Реализация TariffPriceCalculator на Brick\Math\BigRational
    │       ├── BillingOrchestrationService.php       # Координация Commerz -> Billium -> Tariffler / ControLLM
    │       └── MultiSellerOrderSplitterService.php   # OrderGroup #1 (FlexCRM + 1st-party + iFina) vs OrderGroup #2..N (PlatformFeeMinor / PartnerNetMinor)
    ├── Infrastructure/
    │   ├── Persistence/                              # PgPricingQuoteRepository (entitlements.cp_pricing_quotes), таблицы billium_* (FORCE RLS), trf_*
    │   ├── Vendors/                                  # Адаптеры к реальным SPI (S21: 0 вендорных миграций):
    │   │   ├── Commerz/                              # Products, Variants, StorefrontProjection, PriceResolver, DigitalDeliveryPort, B2bQuotes, OrderPlacementPort, CreditAccounts, CreditLimitValidator, Outbox
    │   │   ├── Billium/                              # MoneyMath, OperationRunner, DocumentFinalizationService, DocumentCorrectionService, DocumentTaxArithmetic, DocumentTaxSnapshotPort, LegalDocumentIssuer, DunningCaseService, DunningPolicyService, ConsentBindingService, AuthorizationCommands, DispatchEgress, CallbackCustody
    │   │   └── Tariffler/                            # BillableFeed, BillingRouteSupport, DeliveryEvidence, MeterDefinition
    │   ├── Fiscal/                                   # Адаптеры ККТ 54-ФЗ (ФФД 1.2) и ЭДО (УПД 5.03 970@, УКД 5.02 29@) поверх Billium\Documents
    │   └── Outbox/                                   # AiFinaOutboxDispatcher + реализация AiFinaExportPort::pull()/acknowledge() (billing.subledger.journal_ready.v1)
    └── Presentation/
        ├── Http/                                     # Checkout / Billing REST endpoints
        └── Mcp/                                      # tariffs_calculate_quote, billing_create_amendment_draft, billing_list_invoices
```

### 2.4. Модуль `modules/central/AiMetering` (`FlexCrm\Modules\AiMetering\`, `flexcrm/mod-ai-metering`)

**Зона ответственности:** Выделенная схема **`ai_metering`** в БД `flexcrm_control`. Интеграция с **`axiomasoft/controllm`** и **`controllm-tariffler`** через реальные SPI (`IssuerSignatureVerifier`, `QuotaDebitPort`, `RateCardRepository`, `ReceiptPolicy`, `UsageNormalizer`, `TarifflerScopeResolver`). Отвечает за расходуемые пакеты **`pack:ai_credits_1m`** (`upon_consumption`, без прорации): начисление при оплате из `Billium`, 2-фазное резервирование/списание квоты по rate cards, 7-шаговый финансовый барьер `ControLlmWireMeteringAdapter` для `apps/ai` `AgentRuntime` и сверку неизрасходованного остатка AI-кредитов перед возвратом средств (`Возврат прихода`).

```text
modules/central/AiMetering/
├── composer.json                                     # flexcrm/mod-ai-metering, PSR-4 FlexCrm\Modules\AiMetering\
└── src/
    ├── Domain/
    │   ├── Contracts/                                # AiQuotaAccountRepository, RateCardLookup, UsageReceiptRepository
    │   └── ValueObjects/                             # AiCreditPackBalance, UsageReservationId, RateCardQuote
    ├── Application/
    │   ├── Actions/
    │   │   ├── GrantCreditPackAction.php             # Начисление pack:ai_credits_1m (upon_consumption) по событию оплаты Billium
    │   │   ├── ReserveAiCreditsAction.php            # Фаза 1 2-фазного списания (резерв квоты до вызова LLM / AgentRuntime)
    │   │   ├── SettleAiUsageAction.php               # Фаза 2 2-фазного списания (нормализация факта через UsageNormalizer и квитанция)
    │   │   └── ReleaseAiReservationAction.php        # Освобождение неизрасходованного резерва при сбое
    │   ├── Queries/
    │   │   ├── GetAiCreditBalanceQuery.php           # Сверка остатка (в т.ч. перед возвратом средств в Billing)
    │   │   └── ListRateCardsQuery.php                # Тарифные карты через RateCardRepository
    │   └── Services/
    │       └── ControLlmMeteringService.php          # Оркестрация IssuerSignatureVerifier + QuotaDebitPort + ReceiptPolicy + TarifflerScopeResolver
    ├── Infrastructure/
    │   ├── ControLLM/                                # Адаптеры реальных SPI ControLLM\Contracts\* + ControLLM\Tariffler\TarifflerScopeResolver
    │   ├── Persistence/                              # Pg*-реализации в схеме ai_metering (flexcrm_control, S21: 0 вендорных миграций)
    │   └── Wire/
    │       └── ControLlmWireMeteringAdapter.php      # 7-шаговый финансовый барьер для apps/ai AgentRuntime
    └── Presentation/
        └── Wire/                                     # Внутренние Wire RPC для apps/ai и apps/central/Billing
```

---

## 3. Модель доступа, закрытый каталог прав, динамические роли и SPI `AzGuard`

### 3.1. Рантайм-контур авторизации (7 контуров и `Tx0 -> Tx1`)

Любая операция в системе проходит fail-closed пересечение 7 контуров (`Tx0 -> Tx1`):

$$\text{EffectiveAccess} = \text{Identity} \cap \text{AccountTariff} \cap \text{UserAppSeat} \cap \text{OrgMembership} \cap \text{SingleActiveRole} \cap \text{ResourceACL} \cap \text{FLS}$$

1. **Фаза `Tx0` (строго вне транзакции БД по `S04`, иначе `AuthorityInOpenTransactionException` через `Tx0GuardBeforeHook`):**
   - **Контур 1 (`Identity`):** проверка Ed25519 Assertion / PAT / Session и `rev_epoch` (при отзыве → `401 identity.revoked`).
   - **Контур 2 (`AccountTariff`):** верификация Ed25519 подписи и `policy_epoch` у `EntitlementSnapshot v2` (`TariffGate`).
   - **Контур 3 (`UserAppSeat`):** проверка персонального места в `{ent:<acc>}:seats:<app_seat_epoch>` / `access.acc_app_seat_assignments` и `custody_proof(account_id, slot_key, user_id, assignment_id, pool_epoch)`. **Запрещён `#[SuperAdmin]` bypass:** `AccountOwner` проходит `AppSeatEntitlementRestriction` наравне со всеми (4 системные capabilities `org.account.manage_ownership`, `org.seats.manage`, `entitlements.apps.manage`, `access.roles.manage` имеют `tariffSlot = 'plan:base'`, `requiresAppSeat = false`).
   - **Контур 4 (`OrgMembership`):** вычисление `company_id`, `visible_company_ids` и `org_scope_ltree` (`403 organization.company_membership_required`).
   - **Контур 5 (`SingleActiveRole`):** проверка единственной активной роли в `access.acc_active_role_sessions` на `role_epoch` (`403 access.active_role_seat_revoked` / `access.active_role_not_bound`).
   - **Контур 6 (`ResourceACL` в `AzGuard`):**
     - `CompiledPermissionCatalogSource` (`ProvidesPermissions`) отдаёт AOT-каталог `bootstrap/cache/access_catalog.php` (`~0.1 мс`), собранный из всех `PermissionCatalogContributor`.
     - `DatabaseDynamicRoleSource` (`DynamicRoleSource`) и `TenantRoleAndGrantSource` загружают динамические роли/гранты из `access.acc_*`.
     - `ActiveRoleGrantCondition` (`GrantCondition`) отфильтровывает гранты ролей, не равных `$ctx->activeRoleId`.
     - `TariffEntitlementRestriction`, `AppSeatEntitlementRestriction` и `OverQuotaReadOnlyRestriction` (`Restriction`) блокируют доступ без слота/места или мутации при `read_only_excess`.
     - `OrgLtreeAssignmentScopeEvaluator` и `EntityResourceScopeResolver` ограничивают роль узлом `ltree` или конкретным `EntityRef` (`assigned_object`), а stage scoping — массивом `allowed_stage_ids uuid[]`.
     - Кэш солится через `FourEpochCacheKeySaltProvider` в Redis Cluster с hash-tag `{authz:<accountId>}` (`:epochs` и сжатый `AuthzContextToken` `~950 B` в `:ctx:...`). При промахе соседние клетки вызывают Wire `POST /internal/v1/crm/access/evaluate-batch`.
2. **Фаза `Tx1` (внутри PG 19 транзакции `acc_<hex>`):**
   - `FlexCrmGucTransactionInitializer` выставляет `SET LOCAL flexcrm.*` (`account_id`, `active_company_id`, `company_mode`, `visible_company_ids`, `actor_user_id`, `active_role_id`, `org_scope_ltree`, `licensed_slots`, `read_verticals`, `write_verticals`).
   - `EpochFenceReadGuard` (`FencesReads`) вызывает 8-аргументный `SELECT * FROM access.verify_epoch_fence_v1(...)`, сверяющий 4 эпохи (`rev_epoch`, `policy_epoch`, `role_epoch`, `app_seat_epoch`) и привязанную `active_role_id` (`409 access.epoch_fence_stale`).
   - **Контур 7 (`FLS & RLS`):** `AccessScopeQueryFilter` + `LeakproofQueryCompiler` + 4-политичный `InitPlan` `FORCE RLS` + 4-контурный `FieldPolicyEnforcer`.

### 3.2. Грамматика ключей, Poset-решётка и закрытый каталог прав

Каждый ключ права строго подчиняется правилу **`NL-KEY-011`**:
- Продуктовые и системные права: `^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,31}$` (`<domain>.<resource>.<action>`, строго 3 сегмента, ASCII `snake_case`, `<resource>` в единственном числе).
- Инфраструктурные права межклеточного транспорта и вебхуков (`grantableToCustomRoles = false`, только `WireServicePrincipal` / системные интеграции):
  - `^wire\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$`
  - `^webhooks\.[a-z][a-z0-9_]*\.(?:inbound|outbound)$`

**Compile-time инварианты `PermissionCatalogCompilationPass` (`ManifestCompiler` → `bootstrap/cache/access_catalog.php` + `architecture/manifests/access-catalog.json`):**
1. **Единый владелец домена (`S15`):** сегмент `<domain>` обязан принадлежать модулю-контрибьютору в `architecture/manifests/modules.json`. Ни один модуль ядра (`modules/crm/*`) не вправе объявлять или ссылаться на права вертикалей (`construction.*`, `hospitality.*`) или федерации (`aifina.*`).
2. **Жёсткая связка `requiresAppSeat` и слота:** `requiresAppSeat === true` допускается **только** при `str_starts_with($tariffSlot, 'app:')`.
3. **Запрет привилегий `ai.*` в пользовательских ролях:** инфраструктурные/рантаймовые ключи (`agents.*`, `egress.*`, `mcp.*`, `knowledge.*`, `office_ai.*`) с `grantableToCustomRoles = false` не могут назначаться в пользовательские роли `access.acc_roles`; прикладное использование AI-инструментов сотрудником требует **бизнес-права целевого домена** + фичи `EntitlementSnapshot` (`ai.mcp.enabled` / `mcp.write.enabled`) + `ConfirmationGate` (`at1:`).
4. **Запрет легаси-префиксов (Hard Ban):** `wsp.*`, `tsk.*`, `mkg.*`, `att.*`, `cns.*`, `soc.*`, `sp.*`, `proc.*`, `cal.*`, `crm.crm.*`, `comms.*`, `ntf.*`, `office_files.*`, `hotel.*` допускаются исключительно в поле `legacyAliases` на время окна совместимости `N−1` (`S13`).
5. **Обязательная биекция с операциями:** каждый атрибут `#[RequiresPermission('<key>')]` на `*Action` / `*Query` обязан ссылаться на ключ из закрытого каталога.

**Области назначения (`AssignmentScopeKind`) и анти-эскалационная решётка Poset (`DataScope::covers()`):**

| `AssignmentScopeKind` | Параметр в `access.acc_role_assignments` | Покрываемые значения `DataScope` | Механизм исполнения в `Tx0` / `Tx1` |
|---|---|---|---|
| `account` | `scope_kind = 'account'` (`scope_company_id IS NULL`) | `holding_all`, `holding_subtree`, `company`, `department_tree`, `department`, `coassignee`, `own`, `assigned_object` | `visible_company_ids = all_account_companies`; `QueryableAssignmentScopeEvaluator` |
| `company` | `scope_kind = 'company'`, `scope_company_id = <uuid>` | `company`, `department_tree`, `department`, `coassignee`, `own`, `assigned_object` | `visible_company_ids = [scope_company_id]`; `company_id = ANY(...)` InitPlan RLS |
| `department_subtree` | `scope_kind = 'department_subtree'`, `scope_company_id`, `scope_ltree` | `department_tree`, `department`, `coassignee`, `own` | Адаптивный SQL: `department_id = ANY(...)` (`<= 128` узлов) или `dept_path <@ $ltree` (`> 128`, GiST `siglen=128`) |
| `project` | `scope_kind = 'project'`, `resource_ref = 'projects.project:<uuid>'` | `assigned_object`, `coassignee`, `own` | `ResourceScopeResolver` + Principal-Group URN `urn:flex:project:<id>:*` (`Tasks`, `Files`, `Messenger`, `Feed`) |
| `pipeline` | `scope_kind = 'pipeline'`, `resource_ref = 'boards.board:<uuid>'`, `allowed_stage_ids uuid[]` | `company`, `department_tree`, `department`, `coassignee`, `own`, `assigned_object` | Фильтрация по `board_id` / `pipeline_id` + стадийный забор `stage_id = ANY($allowed_stage_ids)` |
| `resource` | `scope_kind = 'resource'`, `resource_ref = '<domain>.<entity>:<uuid>'` | `assigned_object`, `own` | `EntityResourceScopeResolver` + `access.acc_entity_shares` / `files.entity_acl_mirrors` |
| `own` | `scope_kind = 'own'` | `own` *(+ `coassignee` при явном участии)* | `owner_id = (SELECT flexcrm.actor_user_id)` или таблица соисполнителей |

$$\text{HoldingAll} \succ \text{HoldingSubtree} \succ \text{Company} \succ \{\text{DepartmentTree} \succ \text{Department},\; \text{Coassignee},\; \text{AssignedObject}\} \succ \text{Own} \succ \text{None}$$

`Department` и `Coassignee` **несравнимы**; `AssignedObject` несравним с `Department` и `Coassignee`. При редактировании роли `AntiEscalationPolicyGuard` проверяет `actor.scope(p)->covers(target.scope(p))` и `actor.fls(p, f)->covers(target.fls(p, f))`; любое нарушение → `403 access.privilege_escalation_denied`.

**Закрытый словарь прав доступа по всем 33 модулям, вертикалям и федерации `iFina`:**
*(Обозначения: скоупы `acc`/`cmp`/`dept`/`prj`/`pipe`/`res`/`own`; риск `L`/`S`/`E`/`C`; `*` — системная capability `plan:base`, `requiresAppSeat = false`.)*

- **`apps/central` (5 модулей):**
  - `Provisioning`: `provisioning.tenant.{view[acc,L], provision[acc,C], archive[acc,C]}` (`plan:base`).
  - `Identity`: `identity.profile.{view[acc/cmp/own,L], update[own,S]}`, `identity.session.revoke[acc/cmp/own,E]`, `identity.invitation.manage[acc/cmp,E]`, `identity.sso.manage[acc,C]` (`plan:base`).
  - `Entitlements`: `entitlements.catalog.view[acc/cmp,L]`, `entitlements.subscription.read[acc/cmp,L]`, `entitlements.apps.manage*[acc,C]`, `entitlements.snapshot.sync[acc,E]` (`plan:base`).
  - `Billing`: `billing.invoices.read[acc/cmp,L]`, `billing.quote.calculate[acc,L]`, `billing.amendment.create_draft[acc,C]`, `billing.payment_method.manage[acc,C]`, `billing.refund.request[acc,C]` (`plan:base`).
  - `AiMetering`: `ai_metering.usage.read[acc/cmp/dept,L]`, `ai_metering.budget.manage[acc/cmp,E]`, `ai_metering.pack.purchase_draft[acc,C]` (`plan:base`).
- **`apps/crm` — Platform Ring (10 модулей):**
  - `Organization`: `org.company.{view[acc/cmp,L], manage[acc/cmp,C]}`, `org.department.{view[acc/cmp/dept,L], manage[acc/cmp/dept,E]}`, `org.member.{view[acc/cmp/dept/own,L], manage[acc/cmp/dept,E], remove[acc/cmp,C]}`, `org.seats.{read[acc/cmp,L], manage*[acc,C]}`, `org.account.manage_ownership*[acc,C]` (`plan:base`; анти-локут `>= 1` активный владелец).
  - `Access`: `access.catalog.view[acc/cmp,L]`, `access.roles.{view[acc/cmp,L], manage*[acc/cmp,C]}`, `access.assignments.{view[acc/cmp/dept,L], manage[acc/cmp/dept/prj,C]}`, `access.share.manage[cmp/dept/prj/res,E]`, `access.session.switch_role[own,S]`, `access.audit.explain[acc/cmp/own,L]` (`plan:base`).
  - `Settings`: `settings.schema.view[acc/cmp,L]`, `settings.value.{read,update}[acc/cmp/dept/own,L/E]`, `settings.lock.manage[acc/cmp,C]`, `settings.secret.rotate[acc/cmp,C]` (`plan:base`).
  - `EntityDirectory`: `entities.type.view[acc/cmp,L]`, `entities.link.{view,manage}[cmp/dept/prj/res/own,L/S]`, `entities.search.query[acc/cmp/dept/own,L]`, `entities.privacy.erase[acc/cmp,C]` (`plan:base`).
  - `SavedViews`: `views.view.{read[acc/cmp/dept/prj/own,L], manage_own[own,S], publish_shared[acc/cmp/dept/prj,E]}` (`plan:base`).
  - `Projects`: `projects.project.{view[acc/cmp/dept/prj/own,L], create[acc/cmp/dept,S], update[acc/cmp/dept/prj/own,S], archive[acc/cmp/dept/prj,E]}`, `projects.member.manage[acc/cmp/dept/prj,E]` (`plan:base`).
  - `Boards` *(+ стадийная `Automation`)*: `boards.board.{view[acc/cmp/dept/prj/pipe/own,L], manage[acc/cmp/dept/prj/pipe,E]}`, `boards.card.move[cmp/dept/prj/pipe/res/own,S]`, `boards.automation.{view,manage}[acc/cmp/dept/prj/pipe,L/E]` (`plan:base`).
  - `SmartProcesses`: `smart_process.definition.{view,manage}[acc/cmp,L/C]`, `smart_process.record.{view[acc..own,L], create[cmp..own,S], update[cmp..own,S], delete[cmp/dept/prj/res,E], export[acc/cmp/dept/prj,C]}` (`plan:base`).
  - `Workflows`: `workflows.definition.{view,manage}[acc/cmp,L/C]`, `workflows.instance.{view[acc..own,L], start[cmp..own,S], signal[cmp..own,E], cancel[acc/cmp/dept/prj/own,E]}` (`plan:base`).
  - `VerticalHost`: `vertical_host.app.{view[acc/cmp,L], install[acc,C], upgrade[acc,C], offboard[acc,C]}`, `vertical_host.placement.read[acc/cmp/own,L]` (`plan:base`).
- **`apps/crm` — Domain Ring (5 модулей + резервный `Marketing`):**
  - `Sales`: `sales.lead.{view,create,update,delete}`, `sales.contact.{view,create,update,delete,merge[C]}`, `sales.company.{view,create,update,delete}`, `sales.deal.{view,create,update,move_stage[E,stageScoping],delete[C],export[C]}`, `sales.pipeline.manage[acc/cmp,E]` (`plan:base`).
  - `Tasks`: `tasks.task.{view,create,update,assign,complete,delete[E]}`, `tasks.template.manage[E]`, `tasks.timelog.record[prj/res/own,S]` (`plan:base`).
  - `Calendar`: `calendar.event.{view,create,update,delete}`, `calendar.work_calendar.{view[acc/cmp,L], manage[acc/cmp,E]}` (`plan:base`).
  - `Attendance`: `attendance.shift.clock[own,S]`, `attendance.timesheet.{view,approve}`, `attendance.schedule.manage[E]`, `attendance.absence.{request[own,S], approve[E]}` (`plan:base`).
  - `Commerce`: `commerce.catalog.{view,manage}[acc/cmp,L/E]`, `commerce.quote.{view,manage}`, `commerce.order.{view,create,cancel[C]}` (`plan:base`).
  - *(Резерв)* `Marketing`: `marketing.campaign.{view[acc/cmp/dept,L], manage[acc/cmp/dept,E]}` (`plan:base`).
- **`apps/files` (4 модуля):**
  - `DocumentVault`: `files.drive.view[L]`, `files.node.{upload,download,update[S], delete[E], purge[acc/cmp,C]}`, `files.share.manage[E]`, `files.legal_hold.manage[acc/cmp,C]` (`plan:base`).
  - `Collab` (`addon:collab`): `collab.document.edit[S]`, `collab.comment.manage[S]`, `collab.suggestion.review[E]`, `collab.revision.pin[E]`.
  - `Spreadsheets` (`addon:sheets`): `sheets.workbook.{view[L], edit[S], export[E]}`.
  - `DocumentTemplates`: `templates.template.{view[L], manage[E]}`, `templates.document.render[S]` (`plan:base`).
- **`apps/messenger` (2 модуля):**
  - `Messenger`: `messenger.channel.{view[L], create[S], manage[E]}`, `messenger.message.{send[S], moderate[E]}`, `messenger.whisper.send[S]`, `messenger.omnichannel.{reply[E], manage[acc/cmp,C]}` (`plan:base`).
  - `Notifications`: `notifications.inbox.read[own,L]`, `notifications.preferences.update[own,S]`, `notifications.policy.manage[acc/cmp,E]` (`plan:base`).
- **`apps/feed` (2 модуля):**
  - `Feed`: `feed.post.{view[L], create[S], moderate[E]}`, `feed.announcement.publish[E]`, `feed.group.manage[E]` (`plan:base`).
  - `Audit`: `audit.log.{view[acc/cmp,E], export[acc/cmp,C]}`, `audit.webhook.{view[acc/cmp,L], manage[acc/cmp,C]}` (`plan:base`).
- **`apps/ai` (5 модулей; `ai.*` запрещены в пользовательских ролях, административные ключи модулей контролируют управление):**
  - `McpHub`: `mcp.session.connect[cmp/own,S]`, `mcp.confirmation.approve[cmp..own,C]`, `mcp.catalog.manage[acc,C]`.
  - `AgentRuntime`: `agents.run.execute[cmp/dept/prj/own,S]`, `agents.profile.manage[acc/cmp,C]`, `agents.pii_map.audit[acc,C,grantableToCustomRoles=false]`.
  - `KnowledgeRag`: `knowledge.base.query[L]`, `knowledge.mount.manage[E]`, `knowledge.source.reindex[acc/cmp,E]`.
  - `OfficeAiBridge`: `office_ai.suggestion.create[S,addon:collab]`, `office_ai.sheet.analyze[S,addon:sheets]`.
  - `ExternalEgress`: `egress.route.{view[acc,L], manage[acc,C]}`.
- **Вертикали (`modules/verticals/*`) — подключаются плагинно (0 строк в ядре `Access`):**
  - `Construction` (`app:construction` / `app:construction_external`): `construction.site.{view,manage}`, `construction.estimate.{view,manage}`, `construction.ks_act.{view,manage,sign_external[res,C,app:construction_external]}`, `construction.journal.record`, `construction.subcontractor.assign[E]`.
  - `Hospitality` (`app:hospitality`): `hospitality.property.{view,manage}`, `hospitality.rate_plan.manage[E]`, `hospitality.reservation.{view,manage}`, `hospitality.folio.{charge[E], refund[C]}`, `hospitality.housekeeping.update[S]`.
- **Федерация `iFina` (`aifina.*`, слот `app:accounting` в статусе `reserved_seam`, `trust_tier = first_party_sibling`):**
  - Подключается через `FederatedModuleContract` + `AiFinaPermissionCatalogContributor` (0 строк в ядре `Access`), требует активный слот `app:accounting` и личное `AppSeat(app:accounting)`: `aifina.workspace.access[acc/cmp,S]`, `aifina.ledger.read[acc/cmp,L]`, `aifina.reconciliation.{read[L], resolve[E]}`, `aifina.payments.draft[acc/cmp,C]`, `aifina.export.dispatch[acc/cmp,E]`, `aifina.settings.manage[acc,C]`.
- **Инфраструктурные Wire / Webhook права (`grantableToCustomRoles = false`, только `WireServicePrincipal`):** `wire.central.{entitlements_sync, seats_allocate, ai_metering, identity_assert}`, `wire.crm.{access_evaluate, entities_authority, sales_ingest, settings_snapshot}`, `wire.files.{acl_sync, render_snapshot, collab_bump_pv}`, `wire.messenger.{discussion_sync, notify_dispatch}`, `wire.feed.{audit_append, activity_publish}`, `wire.ai.{mcp_dispatch, rag_retrieve, egress_proxy}`, `webhooks.{messenger.inbound, audit.outbound, aifina.inbound, aifina.outbound, billing.inbound}`.

### 3.3. Системные пресеты ролей и Three-Way Diff (`TenantPermissionCatalogSynchronizer`)

В ядре `Access` существуют **только 5 нейтральных архетипов (`SystemRoleArchetype`)** — ядро не знает о вертикалях и `iFina`. Модули и вертикали возвращают `RolePresetContribution` через `PermissionCatalogContributor::rolePresets()`:

- **`system.account_owner`** (`AccountOwner`, `required_app_slot = NULL`): все 4 `SysCap` + полный набор `plan:base` (`DataScope::HoldingAll`). Не использует `#[SuperAdmin]`; субъект триггера Anti-Lockout (`>= 1` активный владелец); для входа в `app:*` обязан иметь личное `AppSeat`.
- **`system.company_admin`** (`CompanyAdmin`, `NULL`): администратор компании (`org.department.manage`, `org.member.manage`, `access.roles.manage`, `access.assignments.manage`, `settings.value.update`, `DataScope::Company`). Без `org.account.manage_ownership`, `entitlements.apps.manage`, `billing.payment_method.manage`.
- **`system.department_head`** (`DepartmentHead`, `NULL`): руководитель подразделения (`DataScope::DepartmentTree` по `Sales`, `Tasks`, `Calendar`, `Attendance`, `Projects`, `Boards`, `Files`, `Messenger`, `Feed`, `SavedViews::publish_shared`).
- **`system.employee`** (`StandardEmployee`, `NULL`): штатный сотрудник (`own`/`coassignee`/`project` без `export` и без `Critical` мутаций).
- **`system.external_collaborator`** (`ExternalCollaborator`, `NULL` или standalone-слот): гостевой доступ `assigned_object` в `Tasks`, `Files`, `Messenger`; закрыты `org.member.view`, `Sales`, `Audit`, `Billing` и глобальный поиск.
- **Отраслевые и федеративные пресеты (`targetArchetype === null`, `requiresAppSeat = true`, материализуются только при активации слота):**
  - `Construction`: `construction.project_manager`, `construction.site_foreman` (`margin_minor`/`cost_price_minor` = `Hidden`), `construction.subcontractor_viewer` (`app:construction_external`, `DataScope::AssignedObject`).
  - `Hospitality`: `hospitality.front_desk`, `hospitality.revenue_manager`.
  - `iFina` (`app:accounting` `reserved_seam`): пресет роли для работы с `aifina.*` и `billing.invoices.read` материализуется только при подключении `app:accounting`.

`TenantPermissionCatalogSynchronizer` ведёт `access.acc_role_preset_lineage (account_id, role_id, preset_key, last_synced_hash, customized_keys jsonb)`: обновление применяет дельту только для $k \notin \text{customized\_keys}$, а права с `RiskClass::Critical` **никогда** не добавляются автоматически в существующие роли (кроме `AccountOwner`).

### 3.4. Таблица привязки к реальным SPI `AzGuard\*` (`.private-vendor/azguard`)

Все SPI реализуются в `modules/crm/Access/src/Infrastructure/AzGuard/*` без модификации `.private-vendor/azguard` и при `auto_load_migrations = false` (`S21`):

| # | Реальный PHP-интерфейс `AzGuard\*` | Сигнатура ключевых методов | Реализация в `Access` | Назначение в FlexCRM (`Tx0` / `Tx1`) |
|---|---|---|---|---|
| **1** | `AzGuard\Contracts\Sources\ProvidesPermissions` *(extends `Source`)* | `id(): string`, `permissions(Panel, ?TenantRef): iterable`, `isDynamic(): bool` | `CompiledPermissionCatalogSource` | Статический AOT-каталог `bootstrap/cache/access_catalog.php` (`~0.1 мс`, 0 I/O) |
| **2** | `AzGuard\Contracts\Sources\DynamicRoleSource` *(extends `FiltersQueries`, `ProvidesGrants`, `Source`)* | `id()`, `catalogRevision(EvaluationContext)`, `grants(SubjectRef, array, EvaluationContext)`, `volatility()`, `contextsCovering(...)` | `DatabaseDynamicRoleSource` | Пользовательские роли из `access.acc_*`; `catalogRevision()` = `"{$policyEpoch}:{$roleEpoch}:{$catalogHash}"` |
| **3** | `AzGuard\Contracts\Scopes\QueryableAssignmentScopeEvaluator` *(extends `AssignmentScopeEvaluator`)* | `validate(...)`, `allows(...)`, `allowsMany(array)`, `eligibleContexts(AssignmentScopeRuntime, QueryableAssignmentScopeDefinition, Builder): bool` | `OrgLtreeAssignmentScopeEvaluator` | Адаптивное сужение `$contexts`: `department_id = ANY($ids)` (`<= 128`) или `dept_path <@ $ltree` (`> 128`) |
| **4** | `AzGuard\Contracts\Scopes\ResourceScopeResolver` | `resolve(object $resource, ?AccessScope $selected = null): AccessScope` | `EntityResourceScopeResolver` | Маппинг `EntityRef`/моделей в `AccessScope` (`company`/`department_subtree`/`project`/`pipeline`/`resource`) |
| **5** | `AzGuard\Contracts\Authorization\GrantCondition` | `allows(Grant\|RoleContribution, AccessRequest, EvaluationContext): bool` | `ActiveRoleGrantCondition` *(+ `StageScopeGrantCondition`)* | Инвариант `\|active_roles\| = 1` + стадийный забор `stage_id ∈ allowed_stage_ids` |
| **6** | `AzGuard\Contracts\Authorization\Restriction` *(+ `FiltersAccessQueries`)* | `key()`, `appliesTo(...)`, `check(...)`, `exemptsSuperAdmin(): bool` | `TariffEntitlementRestriction`, `AppSeatEntitlementRestriction`, `OverQuotaReadOnlyRestriction` | Непреодолимые ограничения; **`exemptsSuperAdmin()` строго `false`** во всех трёх классах |
| **7** | `AzGuard\Contracts\CacheKeySaltProvider` | `saltDimensions(EvaluationContext): array` | `FourEpochCacheKeySaltProvider` | 7-компонентная соль `acc:cmp:role:rev:pol:rol:seat` для O(1) инвалидации |
| **8** | `AzGuard\Contracts\Storage\TransactionContextInitializer` | `initialize(ConnectionInterface, ?string $panel = null): void` | `FlexCrmGucTransactionInitializer` | В `Tx1` проверяет `public.tenant_binding` и выставляет `SET LOCAL flexcrm.*` |

Сопряжённые SPI `AzGuard\*`: `FencesReads` (`EpochFenceReadGuard`), `FiltersAccessQueries` (`AccessScopeQueryFilter`), `BeforeHook`/`AfterHook` (`Tx0GuardBeforeHook`, `ExplainTraceAfterHook`), `ChangeParticipant` (`AntiEscalationChangeParticipant`), `AzGuardSubject`/`SubjectResolver` (`FlexCrmActorSubject`, `ActorSubjectResolver`).

### 3.5. Кросс-клеточный Redis-кэш 4 эпох и защита от гонок

Все ключи авторизации одного аккаунта привязаны к кластерному hash-tag **`{authz:<accountId>}`** (без ошибок `CROSSSLOT`) и отдельному hash-tag **`{ent:<accountId>}`** для слотов тарификации:

```text
{authz:<accountId>}:epochs                                           # Hash: pol, cat, rev:<actorId>, rol:<actorId>, seat:<actorId>
{authz:<accountId>}:ctx:<companyId>:<actorId>:<roleId>:<rev>:<pol>:<rol>:<seat>  # ~950 B zlib(JCS(AuthzContextPayload)).Ed25519 (TTL 300s)
{authz:<accountId>}:azg:pset:<panel>:<actorId>:<sha256(salts)>       # Внутренний кэш AzGuard (TTL 300s)
{authz:<accountId>}:app_grant_epoch:<installedAppId>                 # Мгновенный сброс федеративных грантов при отзыве AppSeat/роли
{ent:<accountId>}:snapshot:<policy_epoch>                            # Подписанный Ed25519 EntitlementSnapshot v2 (< 16 KiB)
{ent:<accountId>}:seats:<app_seat_epoch>                             # Hash: "<actorId>:<slotKey>" -> custody_proof JSON
{ui:<accountId>}:placements:<actorId>:<role_epoch>:<app_seat_epoch>  # Видимые слоты AppPlacements
```

1. **Чтение за 1 RTT (`EVALSHA_RO`):** Lua-скрипт читает вектор эпох из `{authz:<accountId>}:epochs` и возвращает соответствующий `:ctx:...` токен. При любом `NIL` — `CACHE_MISS`.
2. **O(1) инвалидация:** после коммита `Tx1` при изменении любой эпохи выполняется monotonic `MAX(old, new)` `HSET` в `{authz:<accountId>}:epochs` (без `KEYS`/`SCAN`).
3. **Защита от гонки Redis vs PG 19:** в начале `Tx1` вызывается `SELECT * FROM access.verify_epoch_fence_v1(account_id, company_id, actor_id, active_role_id, rev_epoch, policy_epoch, role_epoch, app_seat_epoch)` (`FOR SHARE`). При расхождении `Tx1` откатывается (`409 access.epoch_fence_stale`), локальный кэш сбрасывается и выполняется ровно один повтор `Tx0 -> Tx1` в пределах `WireDeadlineBudget` (`S03`).
4. **Fail-Closed в соседних клетках (`files`, `messenger`, `feed`, `ai`):** при `NIL` или отказе Redis выполняется подписанный Wire RPC `POST /internal/v1/crm/access/evaluate-batch` (`FlexCrm-*`, дедлайн caller `>= 201ms`, receiver `>= 151ms`), при отказе Wire → `503 access.authority_unavailable` (`S11`).

---

## 4. 4-Контурный Field-Level Security (FLS)

Каждый дескриптор поля `FlsFieldDefinition` в `PermissionDescriptor` имеет один из 4 упорядоченных режимов (`FieldPolicyMode`): `Hidden` (`0`), `Masked` (`1`), `ReadOnly` (`2`), `ReadWrite` (`3`). Обязательные системные поля с `isMandatorySystemVisible = true` (`id`, `entity_type`, `updated_at`, `version`) не могут быть переведены в `Hidden` или `Masked`.

### 4.1. Контур 1 — Таблица истинности `FLS Read`

| Режим поля | SQL `SELECT` (нативная колонка) | SQL `SELECT` (`SmartProcesses` JSONB) | JSON-ответ API / Wire | Агрегаты (`SUM`, `AVG`, `MIN`, `MAX`) | Карточка-превью (`EntitySummary`) |
|---|---|---|---|---|---|
| **`Hidden` (0)** | **Исключена из `SELECT`** | Вырезается: `custom_fields - $hidden_keys::text[]` | **Ключ отсутствует** (не `null`!); имя поля в `meta.redacted_fields` для UI | **`null`** (без SQL-агрегации) | Полностью отсутствует |
| **`Masked` (1)** | Буфер `FieldPolicyEnforcer`, маскировка на сервере до сериализации | Читается и маскируется по `maskPattern` до сериализации | Строка по `maskPattern` (`77****9012`, `***`), raw не покидает сервер | **`null`** (запрет раскрытия числа!) | Маскированное значение |
| **`ReadOnly` (2)** | Обычный `SELECT` | Обычный `SELECT` | Полное значение (`editable: false`) | Разрешены по видимым по RLS строкам | Полное значение |
| **`ReadWrite` (3)** | Обычный `SELECT` | Обычный `SELECT` | Полное значение (`editable: true`) | Разрешены по видимым по RLS строкам | Полное значение |

### 4.2. Контур 2 — Таблица истинности `FLS Write`

| Режим поля | `CREATE` (поле передано) | `CREATE` (не передано, есть `default`) | `PATCH` (поле передано, даже с тем же значением!) | Переход стадии (`required_on_stage = true` и `NULL`) | Bulk Update / Импорт |
|---|---|---|---|---|---|
| **`Hidden` (0)** | `403 access.fls_field_write_denied` | Серверный `default` | **`403 access.fls_field_write_denied`** *(отказ в `Tx0` до чтения БД — исключает оракул равенства!)* | `422 access.restricted_required_field` (без значения) | Батч отклоняется целиком с `403` до `Tx1` |
| **`Masked` (1)** | `403 access.fls_field_write_denied` | Серверный `default` | **`403 access.fls_field_write_denied`** *(попытка прислать `***` отклоняется)* | `422 access.restricted_required_field` | Отклоняется с `403` |
| **`ReadOnly` (2)** | `403 access.fls_field_write_denied` | Серверный `default` | `403 access.fls_field_write_denied` | `422 access.restricted_required_field` | Отклоняется с `403` |
| **`ReadWrite` (3)** | Разрешено (JSON Schema) | Разрешено | Разрешено | Требует заполнения (`422 validation.required_on_stage`) | Разрешено |

### 4.3. Контур 3 — Таблица истинности `FLS Query Anti-Oracle`

| Режим поля | `WHERE` / `filter` (`=`, `>`, `<`, `LIKE`, `IN`, `IS NULL`) | `ORDER BY` / `sort` | `GROUP BY` / `HAVING` / `SUM/AVG/COUNT(col)` | Чужой расшаренный `SavedView` | Полнотекстовый поиск (`FTS`) |
|---|---|---|---|---|---|
| **`Hidden` (0)** | **`403 access.fls_oracle_blocked`** | **`403 access.fls_oracle_blocked`** | **`403 access.fls_oracle_blocked`** | Колонка и `sort` молча удаляются (`droppedRestrictedViewColumns`); `filter` → **`403 access.saved_view_filter_restricted`** (без `COUNT(*)`) | Исключено из `field_key = ANY($unmaskedReadableFields)` (0 совпадений) |
| **`Masked` (1)** | **`403 access.fls_oracle_blocked`** *(иначе бинарным поиском восстанавливается raw!)* | **`403 access.fls_oracle_blocked`** *(иначе порядок строк раскрывает значение!)* | **`403 access.fls_oracle_blocked`** | Колонка остаётся замаскированной; `sort` молча удаляется (`ORDER BY id DESC`); `filter` → **`403 access.saved_view_filter_restricted`** | Исключено из `$unmaskedReadableFields` |
| **`ReadOnly` (2)** | Разрешено | Разрешено | Разрешено | Полностью разрешено | Включено в `$unmaskedReadableFields` |
| **`ReadWrite` (3)** | Разрешено | Разрешено | Разрешено | Полностью разрешено | Включено в `$unmaskedReadableFields` |

### 4.4. Контур 4 — `FLS Export / Print / MCP / RAG` и PG 19 защита от утечек

| Режим поля | Экспорт CSV / XLSX (курсорный) | Печать PDF / DOCX (`DocumentTemplates`) | MCP Tool Output (`McpHub`) | `KnowKit` RAG (чанки и выдача) | Webhooks / Outbox / SDUI (`iFina` / партнёры) |
|---|---|---|---|---|---|
| **`Hidden` (0)** | Столбец исключён полностью; проверка эпох перед каждой страницей | Переменная удалена (Typst получает `none`) | Ключ вырезан до LLM и до PII-шлюза | Не попадает в выдаваемые чанки (`Zero-Lag Batch Wire ACL`) | Исключено из payload |
| **`Masked` (1)** | Строго `maskPattern` | Строго `maskPattern` | Маскированная строка (+ 152-ФЗ PII-токенизация) | Исключено из RAG-выдачи (допустимо только `>= ReadOnly`) | Маскируется (если `mask_strict_152fz` или нет DPA) |
| **`ReadOnly` / `ReadWrite`** | Полное значение | Полное значение | Полное значение (+ 152-ФЗ PII-токенизация для внешнего LLM) | Индексируется и возвращается при прохождении Batch Wire ACL | Полное значение |

**PG 19 механизмы анти-утечки (`LeakproofQueryCompiler`):**
1. **Запрет не-`LEAKPROOF` операторов JSONB над RLS (`SmartProcesses`):** в `smart_process.sp_items` выделены 40 нативных типизированных leakproof-колонок (`slot_num_1..10 numeric(18,4)`, `slot_str_1..10 text`, `slot_ts_1..10 timestamptz`, `slot_uuid_1..10 uuid`), поддерживаемых триггером `BEFORE INSERT OR UPDATE` (сверх 10 полей — `smart_process.sp_field_eav_index`); фильтры/сортировки компилируются строго по ним (0 runtime DDL).
2. **Анти-оракульный FTS (`access.entity_field_search_index`):** индекс `USING gin (company_id, entity_type, field_key, search_tsv)` (`btree_gin`), обязательный предикат `field_key = ANY($unmaskedReadableFields::text[])`.
3. **Адаптивная компиляция `DepartmentTree`:** при `<= 128` видимых отделов используется `department_id = ANY($visible_dept_ids::uuid[])`, при `> 128` — `dept_path <@ $actor_ltree` по GiST-индексу (`siglen=128`).
4. **Постраничный забор эпох в длинных экспортах:** чтение страницами по `500` строк; в начале каждой страницы открывается короткая read-only `Tx1` и вызывается `access.verify_epoch_fence_v1(...)` — при смене эпохи выгрузка немедленно обрывается (`409 access.epoch_fence_stale`), временный файл удаляется, в `Audit` пишется `export.aborted_by_epoch_change`.

---

## 5. Модульные тарифы, `AppSeat` и машина состояний `ADR-N39`

### 5.1. Таксономия слотов (`CF-12`), режимы лицензирования и 4 класса квот

Слоты имеют плоский формат **`^(plan:base|app:[a-z0-9_]+|addon:[a-z0-9_]+|pack:[a-z0-9_]+)$`** (упразднены монолитные тиры `solo`/`smb_pro`/`enterprise` и подслоты вида `app:construction:external_seat`):

| Слот | `component_kind` | `licensing_mode` | `seat_dependency` | `tax_category` | `revenue_recognition` | Прайсинг (`tier_mode`) |
|---|---|---|---|---|---|---|
| **`plan:base`** | `base_plan` | `per_seat_subset` *(корень)* | `requires_base_seat` | `ru_registry_software_license` (`vat_exempt_149_2_26`) | `ratable_over_period` | `graduated` (1..10 / 11..50 / 51..200 / 201+) |
| **`app:construction`** | `app_module` | `per_seat_subset` | `requires_base_seat` | `ru_registry_software_license` | `ratable_over_period` | `flat_unit` |
| **`app:construction_external`** | `app_module` | `per_seat_standalone` | `standalone_external_allowed` | `ru_registry_software_license` | `ratable_over_period` | `flat_unit` |
| **`app:accounting`** *(резерв `reserved_seam` для `iFina`)* | `app_module` | `hybrid_base_plus_seats` | `requires_base_seat` | `ru_registry_software_license` | `ratable_over_period` | `flat_fee_minor` + `flat_unit` |
| **`app:hospitality`**, `app:clinics`, `app:logistics` | `app_module` | `per_seat_subset` | `requires_base_seat` | `ru_registry_software_license` | `ratable_over_period` | `flat_unit` |
| **`addon:collab`**, **`addon:sheets`** | `resource_addon` | `account_flat` | `none` | `ru_registry_software_license` | `ratable_over_period` | `none` (`flat_fee_minor`) |
| **`addon:storage_10gb`**, **`addon:extra_company`** | `resource_addon` | `account_flat` | `none` | `ru_registry_software_license` | `ratable_over_period` | `flat_unit` (`unit_step = 1`) |
| **`addon:implementation_support`** | `resource_addon` | `account_flat` | `none` | **`taxable_standard_service`** (`vat_22`) | `ratable_over_period` | `none` (выделена отдельно от Реестра ПО) |
| **`pack:ai_credits_1m`** | `usage_pack` | `account_flat` | `none` | `usage_metered_pack` (`vat_22` / по режиму) | **`upon_consumption`** | `flat_unit` (**без прорации и скидки цикла**) |

**Четыре класса квот:**
- **Class A (булевы фичи):** `<domain>.<item>.enabled` в `EntitlementSnapshot v2` (`crm.core.enabled`, `collab.core.enabled`, `sheets.core.enabled`, `ai.mcp.enabled`, `mcp.write.enabled`, `construction.ks2_ks3.enabled`, `accounting.aifina_federation.enabled`, `hospitality.pms_chessboard.enabled`).
- **Class B (пользовательские места):** сериализация в `flexcrm_control.entitlements.cp_account_seat_pools` + Ed25519 `custody_proof` в `acc_<hex>.access.acc_app_seat_assignments`.
- **Class C (лимиты записей):** `<domain>.<item>.limit` / `.days` (проверяются в `acc_<hex>` под `pg_try_advisory_xact_lock`, отвязаны от числа мест).
- **Class D (объёмные/расходуемые квоты):** `vaulter.storage_bytes.limit` (`BigInteger` байты), `ai_credits` в `ControLLM` (2-фазный резерв).

### 5.2. Двухплоскостное хранение, `TariffGate` (`packages/sdk`) и `custody_proof` с `pool_epoch` (`ADR-N39`)

- **Плоскость 1 (`flexcrm_control`, `entitlements.*`):**
  - `cp_account_seat_pools` (`purchased_seats`, `assigned_seats`, `pool_epoch` / `app_seat_epoch`, `pool_state`, `grace_excess_seats`, `grace_started_at`, `grace_ends_at`).
  - `cp_seat_allocations` (`id` = `assignment_id`, `state IN ('reserved_lease', 'active', 'read_only_excess', 'released')`, `is_pinned`, `pool_epoch`, `custody_proof`, `signing_kid`, `idempotency_key`, `lease_expires_at`).
- **Плоскость 2 (`acc_<hex>`, `access.*` — единственные таблицы мест в tenant-БД по `CF-11`):**
  - `access.acc_seat_pool_caps`
  - `access.acc_app_seat_assignments`
  - `access.acc_seat_mutation_outbox`
  *(Дубли `org.mod_vertical_seat_assignments` и `mod.app_seat_assignments` упразднены.)*
- **`EntitlementSnapshot v2`:** компактный RFC 8785 JCS + Ed25519 документ (`~8 KiB`, потолок `< 16 KiB`, TTL `5 мин`, `stale_until = 15 мин`) — содержит только агрегаты пулов (включая актуальный `pool_epoch` / `app_seat_epoch`), без списков пользователей.
- **Канон `TariffGate` и `custody_proof` (`ADR-N39`):**
  - Контракт **`FlexCrm\Sdk\Entitlements\TariffGate`** живёт строго в Кольце 1 **`packages/sdk`** (из Кольца 0 `packages/kernel` удалён по `S17`; переходные N−1 алиасы **`TariffGatePort`** внутри ядра сохраняются на окно совместимости).
  - **Отказ от хрупких плотных `seat_ordinal`:** подпись Ed25519 `custody_proof` криптографически связывает пятёрку **`(account_id, slot_key, user_id, assignment_id, pool_epoch)`**:
    ```text
    canonical_custody_msg = "seat_v2|" || account_id || "|" || slot_key || "|" || user_id || "|" || assignment_id || "|" || pool_epoch
    custody_proof         = Ed25519_Sign(cp_private_key[signing_kid], UTF8(canonical_custody_msg))
    ```
  - Отзыв, перенос или даунгрейд любого места в пуле **инкрементирует `pool_epoch`**, переподписывает действующие/оставшиеся строки (или сверяет актуальный `pool_epoch` пула с подписанным `custody_proof` / ревизией в кэше `{ent:<acc>}:seats:<app_seat_epoch>`), делая **невозможным replay** старой/отозванной строки `access.acc_app_seat_assignments` с устаревшим `pool_epoch` даже при компрометации tenant-БД.
- **Проверка на горячем пути (`TariffGate::requireAppSeat()`):**
  1. Проверка Ed25519 по JCS `EntitlementSnapshot v2` (отказ при дубликатах ключей по `S02`) и `now < stale_until`.
  2. Проверка `billing_state` и наличия слота (`state !== 'suspended'`).
  3. Загрузка назначения из `{ent:<acc>}:seats:<app_seat_epoch>` (fallback в `access.acc_app_seat_assignments`) и верификация Ed25519 **`custody_proof(account_id, slot_key, user_id, assignment_id, pool_epoch)`** + проверка актуальности `pool_epoch` против пула (заменяет хрупкую проверку плотного `seat_ordinal <= purchased`).
  4. Если `seat_dependency === 'requires_base_seat'` — верификация действующего `custody_proof` слота `plan:base` у того же `actorId`.
  5. Проверка статуса назначения: при **`status === 'read_only_excess'`** (или `slot.state === 'suspended'`): для `read_only_excess` `AccessIntent::Mutate` → `403 entitlements.over_quota_read_only`, `AccessIntent::Read` → `AppSeatAccessDecision(allowed: true, isReadOnlyDegraded: true)`. Оплаченные `active` назначения в том же пуле работают без каких-либо ограничений.

### 5.3. Сериализация выдачи, отзыва и атомарного переноса `transferAppSeat (10/10)`

- **Защита от deadlocks (`40P01`):** захват пулов строго в порядке `ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE "C" FOR UPDATE`; идемпотентность через PG 19 `INSERT ... ON CONFLICT (account_id, idempotency_key) DO SELECT FOR UPDATE RETURNING *`.
- **Выдача без 2PC (`S04`/`S05`):**
  1. `Tx0` (`apps/crm`): проверка capability `org.seats.manage` (без требования `AppSeat` выдающей вертикали), проверка `DB::transactionLevel() === 0`, Wire `POST /internal/v1/central/seats/assign`.
  2. Control Plane (`flexcrm_control`): проверка `pool_state = 'active'`, `assigned_seats < purchased_seats`, наличия `plan:base` (если `requires_base_seat`), инкремент `assigned_seats + 1` и `pool_epoch + 1` / `app_seat_epoch + 1`, выпуск `custody_proof(account_id, slot_key, user_id, assignment_id, pool_epoch)` в статусе `reserved_lease` (TTL `30s`).
  3. `Tx1` (`acc_<hex>`): `SET LOCAL flexcrm.*`, `verify_epoch_fence_v1`, запись в `access.acc_app_seat_assignments` + `access.acc_seat_pool_caps` + `access.acc_subject_epochs` + outbox `seat.custody.confirmed`.
  4. `Tx0-post`: обновление Redis (`{authz:<acc>}:epochs` и `{ent:<acc>}:seats:<epoch>`) и Wire `POST /internal/v1/central/seats/confirm-lease` (`reserved_lease -> active`). Воркер `reconcileSeatCustody` (каждые 5 мин) + lease sweeper (каждые 30 сек) подчищают зависшие лизы.
- **Отзыв (`releaseAppSeat` / `releaseBaseSeat` / `releaseAllUserSeats`):**
  - Одиночный отзыв `plan:base` при живых слотах с `requires_base_seat` отклоняется с `409 entitlements.active_subset_app_seats_attached`.
  - Отзыв инкрементирует `pool_epoch` / `app_seat_epoch`, переводит `cp_seat_allocations` в `released` (старые строки `custody_proof` со старым `pool_epoch` криптографически обесцениваются), сжимает `grace_excess_seats` (храповик) и, если освободилось оплаченное место при наличии `read_only_excess`, промотирует приоритетное `read_only_excess` место обратно в `active` с новым `custody_proof`.
  - В `acc_<hex>` сбрасывается `active_role_id` (на `fallback_role_id` или `NULL`), удаляется `{authz:<acc>}:app_grant_epoch:<installed_app_id>`, отправляется `Standard Webhooks 1.0` в `iFina`, а подписки `EntityDiscussions` переходят в `suspended_by_seat`.
  - `org.user.suspended` сохраняет места; `org.user.deactivated` вызывает `releaseAllUserSeats()` (`app:*` затем `plan:base`).
- **Атомарный перенос `transferAppSeat` при 10/10:**

```mermaid
sequenceDiagram
    autonumber
    participant ADM as Admin (org.seats.manage)
    participant CRM as apps/crm (SeatService)
    participant CP as apps/central (Control Plane PG)
    participant TPG as acc_<hex> (access.*)
    participant RED as Redis Cluster

    ADM->>CRM: POST /api/v1/org/seats/transfer (from -> to, app:construction)
    Note over CRM: Tx0: проверка org.seats.manage, toUserId active, DB::transactionLevel() == 0
    CRM->>CP: Wire POST /internal/v1/central/seats/transfer (FlexCrm-* + Idempotency-Key)
    Note over CP: BEGIN SERIALIZED TX
    CP->>CP: SELECT ... FROM cp_account_seat_pools WHERE slot IN ('plan:base','app:construction')<br/>ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE "C" FOR UPDATE
    CP->>CP: Assert toUserId has active plan:base; fromUserId has active app:construction; toUserId has NONE
    CP->>CP: UPDATE cp_account_seat_pools SET pool_epoch = pool_epoch + 1, app_seat_epoch = app_seat_epoch + 1<br/>(assigned_seats остаётся строго 10/10 — 0 мс окна 9/10!)
    CP->>CP: UPDATE cp_seat_allocations (fromUserId) SET state='released', release_reason='transferred_to_peer'
    CP->>CP: INSERT cp_seat_allocations (toUserId, new assignment_id, new pool_epoch,<br/>new Ed25519 custody_proof, state='reserved_lease') [ON CONFLICT DO SELECT FOR UPDATE]
    Note over CP: COMMIT
    CP-->>CRM: Signed Wire 200 SeatCustodyGrant (assignment_id, pool_epoch, new custody_proof)
    Note over CRM,TPG: Tx1 (acc_<hex>)
    CRM->>TPG: BEGIN + tenant_binding + SET LOCAL flexcrm.* + verify_epoch_fence_v1
    CRM->>TPG: DELETE acc_app_seat_assignments (fromUserId, app:construction)<br/>INSERT acc_app_seat_assignments (toUserId, assignment_id, pool_epoch, custody_proof)
    CRM->>TPG: Switch/null active_role_session для fromUserId + acc_subject_epochs + outbox ('seat.custody.transferred')
    CRM->>TPG: COMMIT
    CRM->>RED: HSET {authz:acc}:epochs seat:from, seat:to + update {ent:acc}:seats:epoch
    CRM->>CP: confirmSeatLease (reserved_lease -> active)
    CRM-->>ADM: 200 OK (pool_epoch, app_seat_epoch)
```

Перенос разрешён в `active` и `grace_over_quota` (т.к. `assigned_seats` не растёт); в режиме `read_only_over_quota` разрешён перенос только `active`-места.

### 5.4. Алгоритм 14-дневного даунгрейда (`grace_over_quota` → `read_only_excess`, `ADR-N39`)

При даунгрейде (например, с `10` до `5` купленных мест при `10` назначенных сотрудниках):

```mermaid
stateDiagram-v2
    [*] --> Active: assigned <= purchased
    Active --> GraceOverQuota: Даунгрейд (purchased: 10 -> 5)<br/>grace_excess_seats = 5, grace_ends_at = now() + 14d<br/>Все 10 работают, 11-е закрыто
    GraceOverQuota --> Active: Администратор освободил 5 мест<br/>(храповик: grace_excess_seats == 0)<br/>ИЛИ докупил места до >= assigned
    GraceOverQuota --> ReadOnlyExcessMode: День 14 (now() >= grace_ends_at)<br/>Сортировка: is_pinned DESC, приоритет назначения<br/>Оплаченные 5 -> active (полная работа!)<br/>Лишние 5 -> read_only_excess (0 байт удалено!)
    ReadOnlyExcessMode --> Active: Администратор открепил 5 excess-мест<br/>(tariffs_resolve_over_quota_seats)<br/>ИЛИ докупил 5 мест
    Active --> Suspended: purchased == 0 или полная неоплата<br/>(dunning exhausted -> 100% read-only)
    ReadOnlyExcessMode --> Suspended: Полная неоплата
    Suspended --> Active: Оплата счёта Billium settled
```

**Детерминированный алгоритм перехода на 14-й день (`EnforceOverQuotaGraceJob` каждые 15 мин в `central-scheduler`):**
1. Блокирует пул `FOR UPDATE`, пересчитывает `actual_assigned = COUNT(*)` активных мест. Если `actual_assigned <= purchased_seats` → переводит пул в `active`, сбрасывает `grace_excess_seats = 0`, `grace_ends_at = NULL`.
2. Если `actual_assigned > purchased_seats`:
   - Выбирает активные назначения пула в детерминированном порядке выживания (`ORDER BY is_pinned DESC, created_at ASC, id ASC FOR UPDATE` — без использования хрупкого `seat_ordinal`).
   - **Первые `purchased_seats` назначений** остаются в статусе **`active`** — их владельцы продолжают полноценную работу на чтение и запись без блокировки пула.
   - **Только избыточные назначения** (`actual_assigned - purchased_seats`, `row_number > purchased_seats`) переводятся в статус **`read_only_excess`**.
   - Пул инкрементирует `pool_epoch` / `app_seat_epoch`, переподписывает актуальные назначения с новым `pool_epoch` и выпускает свежий Ed25519 `EntitlementSnapshot v2`.
3. В `apps/crm` (`access.acc_app_seat_assignments`) у избыточных пользователей выставляется `status = 'read_only_excess'`: `AccessIntent::Read` → `200 OK` (`isReadOnlyDegraded = true`), `AccessIntent::Mutate` → `403 entitlements.over_quota_read_only`, базовый `plan:base` не страдает, **удаляется 0 байт данных**. В Дни 0, 7, 11, 13, 14 владелец (`org.seats.manage`) получает уведомления со ссылкой на мастер открепления (`tariffs_resolve_over_quota_seats`).

---

## 6. Коммерческий конвейер, математика `TariffPriceCalculator`, налоги и `AiMetering`

### 6.1. Оркестрация `Commerz` ↔ `Billium` ↔ `Tariffler` ↔ `ControLLM`

```mermaid
flowchart LR
    CALC["TariffPriceCalculator<br/>(brick/math, Гамильтон,<br/>15-мин quote_jcs_hash)"] --> CMZ["Commerz<br/>Витрина SKU, B2B Quotes,<br/>Multi-Seller order_groups<br/>(БЕЗ commerz-subscriptions)"]
    CMZ --> BLM["Billium<br/>AR-инвойсы, Dunning,<br/>УПД 5.03 / УКД 5.02, 54-ФЗ"]
    BLM -- "payment.settled /<br/>net_terms.authorized" --> TRF["Tariffler<br/>trf_grants, trf_assignment_revisions,<br/>EntitlementSnapshot v2 (Ed25519)"]
    BLM -- "pack:ai_credits_1m<br/>(upon_consumption)" --> CLLM["ControLLM<br/>AI-кредиты, rate cards,<br/>2-фазное списание"]
    TRF -- "EntitlementSnapshot v2<br/>+ custody_proof(pool_epoch)" --> CRM["apps/crm (Access)<br/>access.acc_seat_pool_caps<br/>access.acc_app_seat_assignments"]
    BLM -- "Outbox + AiFinaExportPort:<br/>billing.subledger.journal_ready.v1" --> IFINA["iFina (aifina seam)<br/>Главная книга и сверки"]
```

| Вендорный пакет (`.private-vendor/*`) | Верифицированные SPI-интерфейсы | Разделение ответственности (0 пересечения, `S21`: 0 вендорных миграций) |
|---|---|---|
| **`axiomasoft/tariffler`** + `tariffler-quotas`, `tariffler-sponsorship` | `Tariffler\Core\Contracts\{AuthorityVerifier, CoverageContributor, FeatureEvaluator}`; `Tariffler\Quotas\Contracts\{BillableFeed, BillingRouteSupport, DeliveryEvidence, MeterDefinition}` | Единственный владелец подписок, грантов (`trf_grants`), ревизий (`trf_assignment_revisions`), 14-дневного триала (`trial_sponsored`), заморозки (`trf_grant_freezes`) и `EntitlementSnapshot v2`. Коннект строго `'control_plane'` |
| **`axiomasoft/commerz`** + `catalog`, `pricing`, `promotions`, `sales`, `b2b` *(без `commerz-subscriptions`!)* | `Commerz\Catalog\Products\Contracts\{Products, Variants, StorefrontProjection}`; `Commerz\Ports\Prices\Contracts\{PriceResolver, DigitalDeliveryPort}`; `Commerz\B2b\Quotes\Contracts\{B2bQuotes, OrderPlacementPort, CreditAccounts, CreditLimitValidator}`; `Commerz\Outbox\Contracts\Outbox` | Витрина SKU (`cmz_sku_id`), промо-акции (только при `discountable = true`; прорационные строки имеют `discountable = false`), B2B-согласования и Multi-Seller расщепление (`OrderGroup #1` — FlexCRM + 1st-party + `iFina` с `0%` комиссией; `OrderGroup #2..N` — партнёры) |
| **`axiomasoft/billium-core`** + `ledger`, `rating`, `schedule`, `documents`, `execution`, `collection` | `Billium\Contracts\Contracts\MoneyMath`; `Billium\Core\Contracts\Runner\OperationRunner`; `Billium\Documents\Contracts\{DocumentFinalizationService, DocumentCorrectionService, DocumentTaxArithmetic, DocumentTaxSnapshotPort, LegalDocumentIssuer}`; `Billium\Collection\Contracts\{DunningCaseService, DunningPolicyService, ConsentBindingService}`; `Billium\Execution\Contracts\{AuthorizationCommands, DispatchEgress, CallbackCustody}` | Единый AR-движок (`billium_ar`, `billium_b2b_net_terms`), dunning (при просрочке B2B mid-cycle аддона откатывается **только его ревизия** в `trf_assignment_revisions`, базовые места сохраняются), ККТ 54-ФЗ, УПД 5.03 / УКД 5.02, Outbox `SubledgerJournalReadyV1`. Таблицы `billium_*` под `FORCE RLS` без `BYPASSRLS` у `cp_runtime` |
| **`axiomasoft/controllm`** + `controllm-tariffler` | `ControLLM\Contracts\Contracts\{IssuerSignatureVerifier, QuotaDebitPort, RateCardRepository, ReceiptPolicy, UsageNormalizer}`; `ControLLM\Tariffler\TarifflerScopeResolver` | Начисление и 2-фазное списание `pack:ai_credits_1m` (`upon_consumption`), 7-шаговый барьер `ControLlmWireMeteringAdapter` и сверка остатка перед возвратом средств |

### 6.2. Точная математика `TariffPriceCalculator` (`Brick\Math\BigRational`, 0 `float`)

Использование `float`/`double` в `modules/central/Billing` запрещено неигнорируемым правилом PHPStan. Промежуточные вычисления ведутся в `Brick\Math\BigRational`, финальные суммы — в `Brick\Math\BigInteger` (копейки / минорные единицы).

1. **Месячная база компонента $M_i(q_i) \in \mathbb{Z}_{\ge 0}$ (без НДС):** для $q_i \in [q_{\min}, q_{\max}]$, абонентской базы $F_i = \text{flat\_fee\_minor}$ и непересекающихся ступеней `cp_price_bands` $[a_b, b_b]$ (GiST `EXCLUDE`) со ставкой $u_b$:
   $$M_i(q_i) = \begin{cases} F_i + \displaystyle\sum_{b:\, a_b \le q_i} \bigl(\min(q_i, b_b) - a_b + 1\bigr) \cdot u_b, & \text{tier\_mode} = \texttt{graduated} \\[6pt] F_i + q_i \cdot u_1, & \text{tier\_mode} = \texttt{flat\_unit} \\[4pt] F_i + q_i \cdot u_{b^*}\ (q_i \in [a_{b^*}, b_{b^*}]), & \text{tier\_mode} = \texttt{volume} \\[4pt] F_i, & \text{tier\_mode} = \texttt{none} \end{cases}$$

2. **Полный цикл с бандл- и цикл-скидками ($P_{\text{cycle}}(i) \in \mathbb{Q}$):** при $m \in \{1, 3, 12\}$, $d_{\text{cycle}} \in \{0, 500, 1500\}$ б.п., $d_{\text{bundle}}(i) \in [0, 5000]$ б.п. (только для `^app:`: `500` б.п. при $\ge 2$ различных `app:*`, `1000` б.п. при $\ge 3$):
   - Для `ratable_over_period`:
     $$P_{\text{cycle}}(i) = M_i(q_i) \cdot m \cdot \frac{10000 - d_{\text{bundle}}(i)}{10000} \cdot \frac{10000 - d_{\text{cycle}}}{10000} \in \mathbb{Q}$$
   - Для `upon_consumption` (`pack:ai_credits_*`): $P_{\text{cycle}}(i) = M_i(q_i) \in \mathbb{Z}_{\ge 0}$ (без $m$, $d_{\text{bundle}}$, $d_{\text{cycle}}$).

3. **Co-Terming к единому `anchor_at` и посекундная прорация:** на интервале $[T_{\text{start}}, T_{\text{end}})$ в UTC (учитываются 28/29/30/31-дневные месяцы и високосные 366-дневные годы `31 622 400 s`):
   $$f_{\text{rem}} = \frac{\operatorname{epoch}(T_{\text{end}}) - \operatorname{epoch}(t_{\text{eff}})}{\operatorname{epoch}(T_{\text{end}}) - \operatorname{epoch}(T_{\text{start}})} \in \mathbb{Q} \cap (0, 1]$$
   Для `ratable_over_period` (`discountable = false`):
   - если предыдущий счёт оплачен (`settled`) или гарантирован акцептованным `billium_b2b_net_terms`: $x_i^{\text{credit}} = -D_{\text{billed}, i} \cdot f_{\text{rem}}$;
   - если предыдущий счёт не оплачен (`unpaid`/`pending`): он аннулируется (`void`), $x_i^{\text{credit}} = 0$ (исключение фантомного кредита);
   - новый дебет: $x_i^{\text{debit}} = +P_{\text{cycle}}^{\text{new}}(i) \cdot f_{\text{rem}}$.
   Для `upon_consumption`: без прорации ($x_i = +P_{\text{cycle}}^{\text{new}}(i)$).

4. **Знаковый метод наибольших остатков Гамильтона (`MoneyAmount::allocateSignedRationals`):**
   - Точный итог нетто: $T_{\text{net}} = \operatorname{round\_half\_up}(\sum_{i=1}^m x_i) \in \mathbb{Z}$ (коммерческое округление половины от нуля для знаковых сумм).
   - Математический пол к $-\infty$ поверх `BigInteger::quotientAndRemainder($n_i, $d_i)` (устраняет баг усечения к нулю у отрицательных кредитов): при $n_i < 0 \land r_i \neq 0$ берётся $\lfloor x_i \rfloor = q_i - 1$ и $\rho_i = (r_i + d_i)/d_i \in (0, 1)$; иначе $\lfloor x_i \rfloor = q_i$, $\rho_i = r_i / d_i \in [0, 1)$.
   - Дефицит $K = T_{\text{net}} - \sum \lfloor x_i \rfloor \in \{0 \dots m\}$ распределяется по $+1$ копейке первым $K$ строкам в детерминированном порядке:
     $$\text{Key}(i) = \bigl(\rho_i\ \text{DESC},\; |x_i|\ \text{DESC},\; k_i\ \text{ASC (ASCII }\texttt{strcmp}\text{)}\bigr)$$

5. **НДС и налоговые режимы (`TaxRegime`):** для облагаемых строк $S_{\text{tax}}$ со ставкой $R \in \{0, 5, 7, 22\}$ (`vat_exempt_149_2_26`/`vat_0`/`usn_no_vat` $\Rightarrow 0$, `usn_vat_5` $\Rightarrow 5$, `usn_vat_7` $\Rightarrow 7$, `vat_22` $\Rightarrow 22$ по 425-ФЗ):
   $$T_{\text{vat}} = \operatorname{round\_half\_up}\!\left(\Bigl(\sum_{i \in S_{\text{tax}}} \text{net}_i\Bigr) \cdot \frac{R}{100}\right)$$
   Построчный $\text{vat}_i$ вычисляется тем же `allocateSignedRationals` по $v_i = \text{net}_i \cdot R / 100$, $\text{gross}_i = \text{net}_i + \text{vat}_i$, что гарантирует бухгалтерские тождества с **0 коп. дрейфа**:
   $$\sum \text{net}_i \equiv T_{\text{net}}, \qquad \sum \text{vat}_i \equiv T_{\text{vat}}, \qquad \sum \text{gross}_i \equiv T_{\text{gross}}$$

6. **Multi-Seller split и фиксация котировки (`entitlements.cp_pricing_quotes`):** для `OrderGroup #1` (FlexCRM + 1st-party + `iFina`) `RevenueShareBps = 0`; для `OrderGroup #2..N` (`verified_partner`): $\text{PlatformFeeMinor}_i = \operatorname{round\_half\_up}(\text{net}_i \cdot \text{RevenueShareBps} / 10000)$, $\text{PartnerNetMinor}_i = \text{net}_i - \text{PlatformFeeMinor}_i$. Котировка фиксируется на 15 мин с `quote_jcs_hash = sha256(RFC8785-JCS(canonicalQuotePayload))` и `base_revision_id`; при устаревании `consumeLockedQuote()` возвращает `409 billing.pricing_quote_expired_or_stale`.

### 6.3. Шесть золотых тестовых векторов PHPUnit (`TariffPriceCalculatorGoldenVectorsTest`)

| Вектор | Сценарий и параметры | Ключевые промежуточные значения | Эталонные итоги (коп., `0` дрейфа) |
|---|---|---|---|
| **`GV-01`** | Mid-cycle co-terming upgrade, 30д (`f = 3331/6480`), `vat_22` (подавление дрейфа `+1` коп. у наивного округления) | 5 строк: `credit:plan:base (-1518278)`, `credit:app:construction (-244479)`, `debit:plan:base (2472548)`, `debit:app:construction (616441)`, `debit:app:accounting (529464)`; $K_{\text{net}} = 3$ (`79/81`, `68/81`, `50/81`), $K_{\text{vat}} = 2$ | `T_net = 1 855 696`, `T_vat = 408 253`, **`T_gross = 2 263 949`** (`22 639,49 ₽`) |
| **`GV-02`** | Годовая подписка (`m=12`, `-15%` цикл), 100 мест `graduated`, 4 `app:*` (`-10%` бандл), смешанный налог (`149-2-26` + `vat_22` на `pack:ai_credits_1m`) | Лицензии `108 871 740` (`0%` НДС) + `pack:ai_credits_1m` (`500 000`, НДС `110 000`) | `T_net = 109 371 740`, `T_vat = 110 000`, **`T_gross = 109 481 740`** |
| **`GV-03`** | Детерминированный 3-уровневый tie-break Гамильтона (`\rho_i DESC, |x_i| DESC, lineKey ASC`), `vat_22` | `plan:base (2/3 -> 90001)`, `alpha` vs `beta` (оба `150001/3`, побеждает `alpha < beta` -> `50001` vs `50000`), `gamma (10000)` | `T_net = 200 002`, `T_vat = 44 000`, **`T_gross = 244 002`** |
| **`GV-04`** | Отрицательный mid-cycle даунгрейд (`floor -> -∞`, високосный февраль `19/29`, `vat_22`, УКД 5.02) | `credit:app:construction (-976207)`, `debit:app:construction (488104)`, `credit:app:hospitality (-972931)` | `T_net = -1 461 034`, `T_vat = -321 427`, **`T_gross = -1 782 461`** |
| **`GV-05`** | Високосный 366-дневный год (`367/732`), `upon_consumption` пакет (не прорируется) + `usn_vat_5` (5%) | `debit:app:accounting (4541174)`, `debit:addon:storage_10gb (536963)`, `pack:ai_credits_1m (250000)` | `T_net = 5 328 137`, `T_vat = 266 407`, **`T_gross = 5 594 544`** |
| **`GV-06`** | Аннулирование неоплаченного счёта (`void`, `credit = 0`) + Multi-Seller split `OrderGroup #2` (`20%` = `2000` б.п.), `f = 14/31`, `vat_22` | `credit:plan:base (0)`, `debit:plan:base (356774)`, `debit:app:partner_telephony (203226 -> PlatformFee 40645 + PartnerNet 162581)` | `T_net = 560 000`, `T_vat = 123 200`, **`T_gross = 683 200`** |

### 6.4. Налоги, ККТ 54-ФЗ, ЭДО УПД 5.03 / УКД 5.02 и `AiMetering`

- **НДС и Реестр ПО РФ:** лицензии `plan:base`, `app:*`, `addon:*` (кроме сервисов) оформляются со ставкой **`vat_exempt_149_2_26`** («Без НДС», пп. 26 п. 2 ст. 149 НК РФ); услуги внедрения и поддержки (`addon:implementation_support`) выделяются отдельной строкой со ставкой **`vat_22`** (425-ФЗ).
- **ККТ 54-ФЗ (ФФД 1.2):** B2B-безнал по расчётному счёту освобождён от ККТ (п. 9 ст. 2 54-ФЗ); карта/СБП формирует чек `Предоплата 100%` и закрывающий `Полный расчёт` (тег 1215). Прорационный кредит на внутренний баланс чек не пробивает; `Возврат прихода` выполняется **строго после** заморозки гранта `trf_grant_freezes` в `Tariffler` и сверки неизрасходованного остатка в `AiMetering` (`ControLLM`).
- **ЭДО (`Billium\Documents`):** формализованные **УПД 5.03** (приказ ФНС № ЕД-7-26/970@, строка 5б: статус 1 с НДС / статус 2 без НДС) и **УКД 5.02** (приказ ФНС № ЕД-1-26/29@) с 0 копеек дрейфа.

---

## 7. Посадочный шов под отдельно разрабатываемую `iFina` (`aifina`, `ADR-N24`, `CF-22`)

Сама система **`iFina`** (технический slug **`aifina`**, `app_code = 'axiomasoft.aifina'`, `delivery_tier = 'external_app'`, `trust_tier = 'first_party_sibling'`) разрабатывается отдельно и **не входит** в текущий цикл реализации (`Phase 00..11`). В текущем цикле для неё закладывается **100% готовый посадочный шов (Seam)**, который проверяется и принимается на mock-провайдере (без дублирующей фантомной вертикали `Accounting` и без требования живого бэкенда `iFina` для прохождения `Phase 09–11`):

1. **Зарезервированный слот тарифа (`reserved_seam`):**
   - В каталоге `tariff-catalog.v2.json` и `entitlements.cp_account_seat_pools` резервируется слот **`app:accounting`** в статусе **`reserved_seam`** с режимом лицензирования `hybrid_base_plus_seats` (`requires_base_seat`, `vat_exempt_149_2_26`).
   - В биллинге `Commerz` `iFina` привязывается к `OrderGroup #1` (`RevenueShareBps = 0`).
2. **Единая UI-оболочка (`AppPlacements` + `PlacementResolver` + `FederatedModuleContract`):**
   - 5-факторная фильтрация в `Tx0`: $\text{InstallActive}(\text{aifina}) \cap \text{TariffAllows}(\text{app:accounting}) \cap \text{HasAppSeat}(\text{app:accounting}) \cap \text{RoleHasCaps} \cap \text{TargetMatches}$.
   - Сотрудники без места `app:accounting` не получают UI-слоты `iFina` даже в JSON-ответе `GET /api/v1/ui/placements`.
   - Для лицензированных пользователей предусмотрены слоты `declarative_sdui` (виджет в `entity.card.sidebar` под контролем `FieldPolicyEnforcer`) и **`federated_shell_mfe`** (`navigation.sidebar.item`, `entity.card.tab`) под общим **`@flexcrm/ui-kit`** без чужеродного `iframe`.
3. **SSO-делегация и транспорт (`Proxyma` + `SiblingSsoDelegationService`):**
   - Обмен строго через внутренний mTLS+HMAC контур **`Proxyma`** (`mtls_hmac_proxyma`, `certified_ru_processor_dpa` по 152-ФЗ; 0 прямых SQL-коннектов к БД друг друга).
   - OAuth 2.1 + PKCE + RFC 8707 (`aud = https://aifina.internal.flex1.ru`, 15-мин access token, 60-сек одноразовый `launch_token`, zero token passthrough токена CRM) с подписанными Ed25519 клеймами `account_id`, `active_company_id`, `actor_user_id`, `active_role_id`, `app_seat_allocation_id`, `app_seat_epoch`, `granted_scopes`.
   - При отзыве `app:accounting` или смене `active_role_id` удаляется Redis-ключ `{authz:<acc>}:app_grant_epoch:<installed_app_id>` и отправляется подписанный webhook (`Standard Webhooks 1.0`) на немедленное закрытие сессий.
4. **Экспорт финансовых фактов и сохранение N−1 `AiFinaExportPort::pull()/acknowledge()` в `Billing` (`S04`, `S05`, `S06`):**
   - **Сохранение N−1 контракта в `modules/central/Billing`:** интерфейс **`AiFinaExportPort::pull()` / `acknowledge()`** сохраняется и работает поверх устойчивого Outbox-конвейера (`integration.aifina_sync_intents` с `operation_id` и `idempotency_key` по `S05` → доставка через `Proxyma` вне транзакции БД по `S04` → удержание и реконсиляция `uncertain`-исходов по `operation_id` по `S06`).
   - **Исходящие события:** `core.finance.document_ready.v1` (`FinanceDocumentReadyV1` — суммы в `int` minor units, количества в строковом `numeric(18,6)` `quantityFixed6`, `0` `float`) и `billing.subledger.journal_ready.v1` (`SubledgerJournalReadyV1` с разделением `ratable_over_period` и `upon_consumption`).
   - **Входящие события сверки:** `aifina.posting.confirmed.v1`, `aifina.payment.reconciled.v1` (триггерит `Automation` в `Sales`/`Commerce`), `aifina.reconciliation.discrepancy.v1` (создаёт задачу в `Tasks` и алерт в `entity.card.sidebar`) + ежедневная сверка Control Totals (`0` коп. допуска).
5. **Федеративный MCP-шов (`FederatedMcpNamespaceMount`, `CF-22`, `ADR-N38`):**
   - Жёсткий regex-бан префикса `aifina` в `CanonicalToolRegistry` заменяется на манифестный механизм **`FederatedMcpNamespaceMount`** в `McpHub` (`apps/ai`).
   - Инструменты видны в `McpHub` только при активном `app:accounting` (`reserved_seam` → active) и личном `AppSeat` актора, с отдельным RFC 8707 токеном (`resource = https://aifina.internal.flex1.ru/mcp`), `schema_sha256` pinning и отключённым обратным `sampling`:
     - `aifina_get_counterparty_balance` (`aifina.ledger.read`, `auto_read_only_verified`)
     - `aifina_list_ledger_entries` (`aifina.ledger.read`, `auto_read_only_verified`)
     - `aifina_reconcile_invoice_status` (`aifina.reconciliation.read`, `auto_read_only_verified`)
     - `aifina_create_payment_order_draft` (`aifina.payments.draft`, **`confirm_on_write`** через `ConfirmationGate` + `at1:`)

---

## 8. Обязательная матрица проверок `tools/bin/gate`

| Проверка | Инвариант | Критерий приёмки |
|---|---|---|
| `PermissionCatalogCompilationPassTest` | `ADR-N17`, `S13`, `S15` | 0 коллизий ключей, 0 ссылок ядра на вертикали/`aifina`, 0 фантомной вертикали `Accounting`, 0 `ai.*` в пользовательских ролях, 0 литералов `'company_owner'`/`'company_admin'` и `SystemRoleCatalogDefinition` |
| `AzGuardSpiBindingContractTest` | `ADR-N16`, `ADR-N18`, `S21` | Контрактные тесты всех SPI против `.private-vendor/azguard`; `exemptsSuperAdmin() === false` для `TariffEntitlementRestriction` и `AppSeatEntitlementRestriction`; 0 загруженных вендорных миграций |
| `FourContourFlsAntiOracleTest` | `ADR-N19` | Проверка всех 4 таблиц истинности: `Hidden`/`Masked` в `filter`/`sort`/`groupBy` → `403 access.fls_oracle_blocked`, в `PATCH` → `403` без сравнения со старым значением, в FTS → 0 утечек, в экспорте → обрыв на смене эпох |
| `SeatCustodyConcurrencyAndTamperTest` | `ADR-N20`, `ADR-N21`, `ADR-N39` | Параллельный `transferAppSeat` при `10/10` (0 deadlock `40P01`, 0 ложных `402`); replay старой строки после отзыва/переноса блокируется через `pool_epoch` в `custody_proof`; на 14-й день просрочки `read_only_excess` выставляется **только** избыточным назначениям без блокировки оплаченных `active` мест и при `0` удалённых данных; `TariffGate` в `packages/sdk`, N−1 `TariffGatePort` алиасы сохранены |
| `TariffPriceCalculatorGoldenVectorsTest` | `ADR-N22` | 100% прохождение векторов `GV-01..GV-06`, 0 коп. дрейфа нетто/НДС/брутто, PHPStan запрет `float` в `modules/central/Billing`, тест истечения `quote_jcs_hash` (`409`) |
| `AiFinaSeamMockContractTest` | `ADR-N24`, `ADR-N38`, `CF-22` | Проверка посадочного шва `iFina` на mock-провайдере: слот `app:accounting` (`reserved_seam`), `federated_shell_mfe` в `AppPlacements`, `AiFinaExportPort::pull()/acknowledge()` поверх Outbox, `FederatedMcpNamespaceMount` + `ConfirmationGate` (`at1:`) |
