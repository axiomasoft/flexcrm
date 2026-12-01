# Инженерная выжимка отчётов #5–#8 (FlexCRM Core SDKs & Messenger)

---

## 1. Отчёт #5: Core Entity Registry & Universal Entity Extensions SDK

### 1.1. PHP 8.6 контракты (`packages/core-sdk/src/Entity/`)
Namespace: `FlexCrm\CoreSdk\Entity`

- **Enums:**
  - `CellId: string` = `'central' | 'crm' | 'files' | 'messenger' | 'feed' | 'ai'`
  - `EntityOriginKind: string` = `'core' | 'vertical' | 'smart_process'`
  - `EntityLifecycleState: string` = `'active' | 'archived' | 'deleted' | 'erased'`
  - `ExternalGuestPolicy: string` = `'forbidden' | 'explicit_invite_only' | 'subcontractor_portal'`
- **`final readonly class EntityTypeKey implements JsonSerializable, Stringable`**:
  - `public const string PATTERN = '/^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$/';` (5..65 байт ASCII; `<namespace>.<entity>`)
  - `public const string SMART_PROCESS_NAMESPACE = 'sp';`
  - Props: `public string $value`, `public string $namespacePart`, `public string $entityPart`
  - Methods: `fromString(string $raw): self`, `smartProcess(string $customSlug): self`, `isSmartProcess(): bool`, `toMcpSafeSlug(): string` (`str_replace('.', '-', $this->value)`), `equals(self $other): bool`, `__toString(): string`, `jsonSerialize(): string`
- **`final readonly class EntityRef implements JsonSerializable, Stringable`**:
  - `public const string UUID_V7_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';`
  - Props: `public EntityTypeKey $type`, `public string $id`
  - Methods: `fromPrimitives(string $type, string $id): self`, `fromCanonicalUri(string $uri): self` (`entity://<type>/<id>`), `toCanonicalUri(): string`, `equals(self $other): bool`, `jsonSerialize(): array{type: string, id: string}`
- **`final readonly class DiscussionProfile implements JsonSerializable`**:
  - `__construct(public bool $autoCreateOnEntityCreate = false, public array $defaultParticipantRoles = ['responsible', 'observers'], public ExternalGuestPolicy $externalGuestPolicy = ExternalGuestPolicy::Forbidden, public bool $archiveOnEntityClose = true)`
- **`final readonly class DriveProfile implements JsonSerializable`**:
  - `__construct(public string $rootFolderNameTemplate = '{entity_code} — {title}', public array $defaultSubfolders = [], public bool $inheritEntityAcl = true, public bool $legalHoldCapable = false, public int $statutoryRetentionYears = 0, public bool $eagerProvisionOnCreate = false)` (guard: `0..75`)
- **`final readonly class EntityTypeDescriptor implements JsonSerializable`**:
  - Props: `EntityTypeKey $key`, `CellId $ownerCell`, `string $ownerModule`, `EntityOriginKind $originKind`, `string $titleSingular`, `string $titlePlural`, `?string $tariffSlot = null`, `bool $requiresAppSeat = false`, `bool $supportsDiscussions = false`, `?DiscussionProfile $discussionProfile = null`, `bool $supportsFilesDrive = false`, `?DriveProfile $driveProfile = null`, `bool $supportsFeedActivity = false`, `bool $supportsTimeline = false`, `bool $supportsRelations = true`, `bool $supportsSharing = false`, `bool $supportsTasksLink = true`, `bool $supportsSavedViews = true`, `bool $supportsGlobalSearch = true`, `bool $supportsErasure152Fz = true`
  - Auto-routes: `/internal/v1/{$ownerCell->value}/entities/{resolve-access-batch|exists-batch|get-summary-batch}`
  - Timeout: `clamp($authorityRpcTimeout ?? Duration::fromMilliseconds(150), min: 30ms, max: 150ms)`
  - Invariants: `requiresAppSeat => non-empty tariffSlot`; `supportsDiscussions => non-null discussionProfile`; `supportsFilesDrive => non-null driveProfile`; `SmartProcess <=> sp.*`
- **`interface EntityTypeContributor`**:
  - `public function contributeEntityTypes(): iterable;` (`iterable<EntityTypeDescriptor>`)

### 1.2. Двухуровневый `CompositeEntityTypeRegistry`
- **Tier 1 (Core & Verticals, 0 I/O):** CLI `flexcrm:entity-registry:compile` опрашивает `EntityTypeContributor`, запрещает `sp.*`, каноникализирует по RFC 8785 JCS в `contracts/_shared/entity-registry.json` (+ SHA-256) и компилирует `bootstrap/cache/entity_registry_static.php` (OPcache shared memory во всех 6 клетках). Активность вертикали проверяется по `tariffSlot` в Tariffler.
- **Tier 2 (SmartProcesses `sp.<slug>`, 0 DDL):** запись в `core.entity_type_catalog` через Outbox `core.entity_type.registered.v1` + Redis-кеш `tenant:{acc_id}:sp_registry:v{epoch}` / `tenant:{acc}:sp_types`. Удаление типа переводит его в `lifecycle_status = 'retired'` (прямой `DELETE` запрещён; очистка в `purged` после 30 дней отклоняется с `409 Conflict`, если `existsBatch` в `apps/files` вернёт активный LegalHold по 402-ФЗ).

### 1.3. PG 19 DDL и RLS (отчёт #5)
- **Хелпер GUC (InitPlan):**
  ```sql
  CREATE SCHEMA IF NOT EXISTS core;
  CREATE OR REPLACE FUNCTION core.current_company_id()
  RETURNS uuid LANGUAGE sql STABLE PARALLEL SAFE AS $$
    SELECT error_on_null(nullif(current_setting('app.company_id', true), '')::uuid);
  $$;
  ```
- **`core.entity_type_catalog`:**
  - Columns: `catalog_id uuid PK DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `entity_type text COLLATE "C" NOT NULL`, `owner_cell text COLLATE "C" NOT NULL DEFAULT 'crm'`, `owner_module text COLLATE "C" NOT NULL DEFAULT 'dynamic_processes'`, `title_singular text NOT NULL`, `title_plural text NOT NULL`, `tariff_slot text COLLATE "C" NULL`, `requires_app_seat boolean NOT NULL DEFAULT false`, `capabilities_json jsonb NOT NULL`, `lifecycle_status text COLLATE "C" NOT NULL DEFAULT 'active'`, `schema_version bigint NOT NULL DEFAULT 1`, `created_by_actor_id uuid NOT NULL`, `created_at timestamptz NOT NULL DEFAULT now()`, `updated_at timestamptz NOT NULL DEFAULT now()`, `retired_at timestamptz NULL`
  - Constraints: `chk_sp_entity_type_format CHECK (entity_type ~ '^sp\.[a-z][a-z0-9_]{1,39}$')`, `chk_catalog_owner_cell IN ('central','crm','files','messenger','feed','ai')`, `chk_catalog_lifecycle_status IN ('active','retired','purged')`, `chk_catalog_seat_requires_slot CHECK (NOT requires_app_seat OR (tariff_slot IS NOT NULL AND tariff_slot <> ''))`, `chk_catalog_capabilities_object CHECK (capabilities_json IS JSON OBJECT)`, `uq_company_entity_type UNIQUE (company_id, entity_type)`
  - Index: `idx_entity_type_catalog_lookup (company_id, lifecycle_status, entity_type)`
  - RLS (`ENABLE` + `FORCE`, `TO PUBLIC`): `USING / WITH CHECK (company_id = (SELECT core.current_company_id()))`
- **`comms.msg_entity_channels` (вариант #5):**
  - Columns: `binding_id uuid PK DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `entity_type text COLLATE "C" NOT NULL`, `entity_id uuid NOT NULL`, `space_id uuid NOT NULL`, `tariff_slot text COLLATE "C" NULL`, `requires_app_seat boolean NOT NULL DEFAULT false`, `synced_acl_version bigint NOT NULL DEFAULT 0`, `channel_state text COLLATE "C" NOT NULL DEFAULT 'active'`, `merged_into_entity_id uuid NULL`, `created_at`, `updated_at`
  - Constraints: `chk_msg_entity_type_format` (`^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$`), `chk_msg_channel_state IN ('active','read_only_merged','archived','erased')`, `uq_msg_entity_channel UNIQUE (company_id, entity_type, entity_id)`
  - Index: `idx_msg_entity_channels_space (company_id, space_id)`; RLS: `company_id = (SELECT core.current_company_id())`
- **`core.entity_relations`:**
  - Columns: `relation_id uuid PK DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `from_entity_type text COLLATE "C" NOT NULL`, `from_entity_id uuid NOT NULL`, `to_entity_type text COLLATE "C" NOT NULL`, `to_entity_id uuid NOT NULL`, `relation_type_key text COLLATE "C" NOT NULL DEFAULT 'related'`, `forward_label text NULL`, `reverse_label text NULL`, `relation_state text COLLATE "C" NOT NULL DEFAULT 'active'`, `created_by_actor_id uuid NOT NULL`, `created_at timestamptz NOT NULL DEFAULT now()`
  - Constraints: regex CHECK на `from_entity_type`/`to_entity_type`, `chk_rel_no_self_loop`, `chk_rel_state IN ('active','archived')`, `uq_entity_relation_edge UNIQUE (company_id, from_entity_type, from_entity_id, to_entity_type, to_entity_id, relation_type_key)`
  - Indexes: `idx_entity_relations_from (company_id, relation_state, from_entity_type, from_entity_id)`, `idx_entity_relations_to (company_id, relation_state, to_entity_type, to_entity_id)`; RLS: `company_id = (SELECT core.current_company_id())`
- **`core.saved_views`:**
  - Columns: `view_id uuid PK DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `entity_type text COLLATE "C" NOT NULL`, `owner_actor_id uuid NOT NULL`, `is_shared_company boolean NOT NULL DEFAULT false`, `title text NOT NULL`, `layout_kind text COLLATE "C" NOT NULL DEFAULT 'table'` (`IN ('table','kanban','calendar','gantt')`), `filter_ast_json jsonb`, `sort_spec_json jsonb`, `columns_json jsonb`, `created_at`, `updated_at`
  - Index: `idx_saved_views_lookup (company_id, entity_type, owner_actor_id)`
  - RLS: `USING (company_id = (SELECT core.current_company_id()) AND (is_shared_company OR owner_actor_id = nullif(current_setting('app.actor_id', true), '')::uuid))` / `WITH CHECK (company_id = (SELECT core.current_company_id()))`

### 1.4. Wire RPC контракты (`EntityAuthority`)
Все запросы подписаны RFC 8785 JCS (`X-Flex-Jcs-Signature`) + `X-Flex-Account-Id`, `X-Flex-Company-Id`, `X-Flex-Request-Id`. Бюджет `<= 150 ms` p99, fail-closed `503` при таймауте. Предфильтрация `requiresAppSeat && !in_array($tariffSlot, $actor->userAppSeats)` в памяти за 0 ms. Батч max 100 `EntityRef`.
1. **`entities.resolve_access_batch`** (`POST /internal/v1/<cell>/entities/resolve-access-batch`):
   - `request`: `{actor: {actor_id, active_role_id, company_id, user_app_seats[], is_external_guest?}, purpose: "read_check"|"discussion_provision"|"drive_provision"|"relation_link"|"mcp_call", items[1..100]: [{type, id, min_acl_version?}]}`
   - `response`: `{evaluated_at, results[1..100]: [{type, id, exists, entity_company_id?, allowed_actions: ["view"|"comment"|"edit"|"delete"|"share"|"manage_files"|"link_relation"], acl_version, lifecycle_state: "active"|"archived"|"deleted"|"erased"|"not_found_or_denied", merged_into_id?, title_redacted?, default_participant_actor_ids?, legal_hold_active?}]}` (`exists=false` скрывает отсутствие, запрет ACL и отсутствие AppSeat; `min_acl_version` — Zanzibar Zookie, на репликах PG 19 `WAIT` по LSN).
2. **`entities.exists_batch`** (`POST /internal/v1/<cell>/entities/exists-batch`):
   - Без субъекта: `{company_id, items[{type, id}]} -> results[{type, id, exists, lifecycle_state, entity_company_id, merged_into_id, legal_hold_active}]`.
3. **`entities.get_summary_batch`** (`POST /internal/v1/<cell>/entities/get-summary-batch`):
   - `request`: `{actor, refs[1..100]: [{type, id}]}`
   - `response`: `{summaries: [{type, id, visible, acl_version?, lifecycle_state?: "active"|"archived"|"deleted"|"erased"|"hidden", card?: {entity_code?, title, subtitle?, status_label?, status_tone?, responsible_actor_id?, amount_formatted?, updated_at, url_path, fls_redacted_fields[]}}]}` (с 4-контурным FLS).

### 1.5. 7 канонических Outbox-событий (`EntityLifecycleOutboxEmitter`)
Заголовок конверта: `event_id (UUIDv7), occurred_at, account_id, company_id, actor_id, entity_ref: {type, id}, tariff_slot, acl_version, capabilities_flags`.
1. `core.entity.created.v1` — `{title_redacted, responsible_actor_id, participant_actor_ids[], drive_template_vars}`
2. `core.entity.updated.v1` — `{changed_field_keys[], status_from, status_to, is_closed: bool, summary_patch}`
3. `core.entity.acl_changed.v1` — `{previous_acl_version, new_acl_version, added_actor_ids[], revoked_actor_ids[], share_rules_changed: bool}`
4. `core.entity.transferred_company.v1` — `{from_company_id, to_company_id, transfer_operation_id, new_acl_version}` (pre-flight проверка `checkTransferEligibility` в Vaulter на неотчуждаемый LegalHold 402-ФЗ; при отказе `409 Conflict`).
5. `core.entity.merged.v1` — `{source_ref, target_ref, merge_operation_id, surviving_acl_version}` (в #5: при двух каналах `source` -> `read_only_merged` с перекрёстной ссылкой; в Vaulter папка `source` -> `target/Merged_<short_id>_<date>/` с сохранением LegalHold).
6. `core.entity.archived.v1` / `core.entity.deleted.v1` — `{deletion_mode: archived|soft_deleted|hard_deleted, retention_until}`
7. `core.entity.erasure_requested.v1` — `{erasure_request_id, subject_dek_id, legal_basis, deadline_at (<=30д по 152-ФЗ)}`: приоритет 5-летнего хранения первички по 402-ФЗ/125-ФЗ (`RetentionExemption` под LegalHold); для Audit Merkle — Crypto-Shredding (уничтожение DEK + запись листа `ERASURE`) + Акт об уничтожении ПДн (10 реквизитов) и Выгрузка из журнала (5 реквизитов) по Приказу РКН № 179 (хранение 3 года).

### 1.6. 6 универсальных MCP-инструментов и CI-гейты (#5)
(Автотрансляция `.` -> `_` в `knowkit/mcp-bridge` для хостов с regex `^[a-zA-Z0-9_-]{1,64}$`):
1. `entities.list_types` (`RO:true, Destr:false, Idemp:true, OpenW:false`)
2. `entities.get_summary` (`RO:true, Destr:false, Idemp:true, OpenW:false`, 1..50 `EntityRef`)
3. `entities.link_related` (`RO:false, Destr:false, Idemp:true, OpenW:false`)
4. `entities.list_related` (`RO:true, Destr:false, Idemp:true, OpenW:false`, max 50, dual-end `getSummaryBatch` скрывает рёбра к недоступным/неоплаченным объектам)
5. `entities.get_discussion` (`RO:true, Destr:false, Idemp:true, OpenW:false`)
6. `entities.list_files` (`RO:true, Destr:false, Idemp:true, OpenW:false`)

**PHPStan 2.0 Rule (`ForbidHardcodedEntityTypeListsRule`):** `->nonIgnorable()`, блокирует `entity_type IN (...)`, массивы из `>= 3` типов вне `EntityTypeContributor` и `match()` с `>= 2` строковыми литералами типов. Миграция Expand-Contract (4 фазы, `NOT VALID` -> Backfill по 5000 + `REPACK (CONCURRENTLY)` -> `VALIDATE CONSTRAINT`, аудит-листья Merkle не перезаписываются).

---

## 2. Отчёт #6: Архитектурный аудит Мессенджера и Уведомлений (`apps/messenger`)

### 2.1. PHP 8.6 контракты и классы (#6)
- `FlexCrm\Core\EntityRegistry\Contracts`:
  - `enum ProvisioningMode: string` (`LAZY_ON_FIRST_ACTIVITY = 'lazy_on_first_activity'`, `EAGER_ON_CREATE = 'eager_on_create'`)
  - `enum HistoryVisibilityMode: string` (`SHARED = 'shared'`, `JOINED = 'joined'`)
  - `final readonly class DiscussionProfile(bool $enabled = true, ProvisioningMode $provisioningMode = LAZY_ON_FIRST_ACTIVITY, HistoryVisibilityMode $historyVisibility = SHARED, bool $supportsExternalOmnichannel = false, bool $supportsThreads = true, bool $supportsVoiceAndPolls = true)`
  - `final readonly class EntityTypeDescriptor(string $canonicalType, string $authorityCell, string $requiredAppModuleKey, DiscussionProfile $discussion = new DiscussionProfile(), array $legacyAliases = [], string $authorityRpcMethod = 'entities.resolve_access_batch', string $authorityEndpoint = '/internal/v1/entities/resolve-access-batch')`
  - `interface EntityTypeRegistryInterface`: `resolve(string $typeOrAlias): EntityTypeDescriptor`, `has(string $typeOrAlias): bool`
- `Modules\Messenger\Infrastructure\Acl\UniversalEntityAclAuthority implements EntityAclAuthorityInterface`:
  - `$rpcTimeout = Duration::fromMilliseconds(clamp($rpcBudgetMilliseconds, 50, 500))`
  - `evaluate(ActorSecurityContext $ctx, EntityRef $entity, bool $provisioning = false, ?string $signedCapabilityToken = null, bool $forceFreshRpc = false): AclDecision` (Tx0: `readEpochs` -> `SignedEntityCapability` TTL<=45s -> Redis decision cache 60s allow / 10s deny -> Wire `evaluateBatchRpc`)
  - `evaluateBatch(ActorSecurityContext $ctx, array $entities, bool $provisioning = false): array` (группировка по `authorityCell|authorityEndpoint`, чанки по 100; для `files` сохраняет `/internal/v1/files/acl/evaluate-batch`)
- `Modules\Messenger\Application\Handlers\EnsureEntityDiscussionHandler`:
  - `ensureMaterialized(ActorSecurityContext $ctx, EntityRef $rawEntity, ?string $signedCapabilityToken = null): AuthorizedChannelContext`
  - Фаза **Tx0** (вне БД транзакции): `aclAuthority->evaluate(provisioning: true)`.
  - Фаза **Tx1** (`DB::connection('tenant')->transaction()`): `applyTenantRlsContext` (`app.current_company_id`, `app.current_actor_id`, `app.current_scope_ltree`), `findForShare`, при отсутствии — создание Chatom Space + `upsertChannel`, проверка `needsFreshAuthorityRecheck` (`!$decision->isFromFreshRpc && ($sub !== null && $sub->accessState !== ACTIVE || $channel->authorityAclVersion > $decision->authorityAclVersion)`), иначе `activateOrRestoreCas`.
  - При `recheck_required`: вне транзакции `evaluate(..., forceFreshRpc: true)`, затем **Tx2** — при `ALLOW` `activateOrRestoreCas`, при `DENY` `recordDeniedState` + throw `EntityAccessDeniedException`.
- `Modules\Messenger\Presentation\Wire\EntityDiscussionWireController::revokeOrSyncEntityAccess(Request $request): JsonResponse` -> `$wireKernel->executeFenced($request, 'comms.entity_discussion.sync_acl', fn(VerifiedWireEnvelope $env) => $aclMutationHandler->executeInCurrentTx($env->payload, $env->callerCell))`
- `Modules\Messenger\Application\Realtime\ChannelAuthorizationService` (заменяет 168 строк `channels.php`): `authorizeUserSession`, `authorizeEntityChannel`, `authorizeCompanyPresence` (возвращает `id: "{$accountId}:{$principal->actorId}"`)
- `Modules\Messenger\Presentation\Http\Controllers\RealtimeSyncController`: `authenticateUser` (HMAC-SHA256 `"{$socketId}::user::{$userDataJson}"` для `pusher:signin`), `syncBootstrap` (`/api/v1/messenger/realtime/sync`)
- `Modules\Messenger\Infrastructure\Realtime\ResilientReverbRealtimePublisher implements RealtimePublisherInterface`: `publishBatch(array $envelopes): void`, `terminateActorConnections(string $accountId, string $actorId): void`; Redis 3-phase CB (`CLOSED -> OPEN -> HALF_OPEN`, key `msg:sys:cb:reverb_primary`, `failureThreshold = 5`, `openWindowMs = 15_000`, `probeLeaseMs = 3_000`, Lua `CHECK_LUA` / `FAILURE_LUA`)
- `FlexCrm\Core\Mcp\Contracts`:
  - `enum HitlPolicy: string` (`NONE = 'none'`, `AGENT_POLICY_OR_TAINT = 'agent_policy_or_taint'`, `ALWAYS_REQUIRED = 'always_required'`)
  - `final readonly class ToolBehaviorAnnotations(string $title, bool $readOnlyHint = false, bool $destructiveHint = false, bool $idempotentHint = false, bool $openWorldHint = false)`
  - `final readonly class OperationDefinition(string $name, string $description, string $requiredAzguardScope, HitlPolicy $hitlPolicy, ToolBehaviorAnnotations $annotations, array $inputSchema, array $outputSchema, bool $maskPiiOnOutput = true, bool $propagateExternalTaint = false)`

### 2.2. 4-фазный автомат подписок Мессенджера (`messenger.entity_subscriptions`)
Устраняет поглощающий флаг `is_revoked = true`. Состояния: `active`, `suspended_by_role`, `suspended_by_seat`, `revoked` (+ входное виртуальное `None`).
- **Переходы:**
  - `None -> Active` (`Authority == ALLOW`) | `Revoked` (`DENY_ENTITY_FORBIDDEN`) | `SuspendedByRole` (`DENY_ROLE_MISMATCH`) | `SuspendedBySeat` (`DENY_SEAT_MISSING`)
  - `Active -> Revoked` (`Wire/Outbox entity_acl_revoked [acl_version++]`) | `SuspendedByRole` (`Role Switch -> open [DENY_ROLE_MISMATCH]`) | `SuspendedBySeat` (`entitlements.app_seat.revoked [app_module_key match]`)
  - `SuspendedByRole -> Active` (`Role Switch back / open [Fresh Authority == ALLOW]`, сохраняет `last_read_message_id`, `is_muted`, `visible_from_message_id`) | `Revoked` | `SuspendedBySeat`
  - `SuspendedBySeat -> Active` (`entitlements.app_seat.granted / open [Fresh Authority == ALLOW]`) | `Revoked`
  - `Revoked -> Active` (`Push re-grant OR open [Fresh Authority == ALLOW]`; в режиме `history_visibility = 'joined'` CAS сдвигает водяной знак `visible_from_message_id = channel_last_message_id`) | `Revoked` (`10s Redis deny-cache` или `Fresh Authority == DENY`)
- **CAS SQL (`activateOrRestoreCas`):** `INSERT ... ON CONFLICT (channel_id, actor_id) DO UPDATE ... WHERE COALESCE(revoked_at_acl_version, 0) <= :effective_acl_version RETURNING *` с пересчётом `regranted_at_acl_version = GREATEST(...)` и условным обновлением `visible_from_message_id` только при `access_state = 'revoked' AND :history_visibility = 'joined'`.

### 2.3. PG 19 DDL и RLS (отчёт #6)
- **`comms.msg_entity_channels` (ALTER в #6):** добавляет `app_module_key text DEFAULT 'core.crm'`, `authority_cell text DEFAULT 'crm'`, `authority_acl_version bigint DEFAULT 0`, `history_visibility text DEFAULT 'shared'` (`IN ('shared','joined')`), `merged_into_channel_id uuid REFERENCES comms.msg_entity_channels(id)`, `company_path extensions.ltree DEFAULT 'root'::extensions.ltree`; CHECK `entity_type ~ '^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$'`; index `idx_msg_entity_channels_module_company (app_module_key, company_id)`; RESTRICTIVE RLS по `app.current_company_id` OR `company_path <@ app.current_scope_ltree`.
- **`messenger.entity_subscriptions`:** `id uuid PK DEFAULT uuidv7()`, `company_id`, `company_path extensions.ltree`, `channel_id uuid REFERENCES comms.msg_entity_channels(id) ON DELETE CASCADE`, `actor_id`, `access_state` (`active|suspended_by_role|suspended_by_seat|revoked`), `last_verified_role_id`, `granted_at_acl_version bigint DEFAULT 1`, `revoked_at_acl_version`, `regranted_at_acl_version`, `visible_from_message_id`, `last_read_message_id`, `is_muted boolean DEFAULT false`, `notification_level` (`all|mentions_only|none`), `created_at`, `updated_at`. Constraints: `UNIQUE (channel_id, actor_id)`, `CHECK (access_state <> 'revoked' OR revoked_at_acl_version IS NOT NULL)`. Indexes: `idx_entity_subs_active_fanout (channel_id, notification_level) WHERE access_state='active' AND is_muted=false`, `idx_entity_subs_actor_state (actor_id, access_state, company_id)`. RESTRICTIVE RLS.
- **`comms.wire_inbox_fences` (S01 Replay Fence):** `PRIMARY KEY (caller_cell, request_nonce)`, `rpc_method`, `received_at`, `expires_at` + index `idx_wire_inbox_fences_expires_at` + RLS `app.wire_kernel_active = '1'`. Очистка батчами + `REPACK (CONCURRENTLY)` в PG 19.
- **`comms.msg_messages` (ALTER):** `visibility` (`internal_only|internal_whisper|external_client`), `security_taint` (`internal_verified|untrusted_external`), `UNIQUE (id, visibility)`, триггер `trg_forbid_message_visibility_mutation` (`SQLSTATE 42501` при изменении `visibility`).
- **`comms.msg_omnichannel_egress_intents`:** `id uuid PK`, `company_id`, `channel_id`, `message_id`, `message_visibility`, `external_provider`, `external_recipient_ref`, `idempotency_key UNIQUE`, `state` (`pending|leased|sent|uncertain|failed_permanent|suppressed_suspended`), `lease_token`, `lease_expires_at`, `provider_message_id`. Барьер: `CHECK (message_visibility = 'external_client')` + `FOREIGN KEY (message_id, message_visibility) REFERENCES comms.msg_messages (id, visibility) ON DELETE RESTRICT`. RESTRICTIVE RLS по `app.current_company_id`.
- **`notifications.ntf_digest_buckets`:** `id uuid PK`, `company_id`, `recipient_actor_id`, `window_start_at`, `flush_after_at`, `status` (`collecting|intent_created|flushed|suppressed_empty`), `items_jsonb`, `total_events_count`, `UNIQUE (company_id, recipient_actor_id, window_start_at, flush_after_at)`, index `WHERE status = 'collecting'`, RESTRICTIVE RLS.
- **`notifications.ntf_email_intents` (S05):** `id uuid PK`, `company_id`, `bucket_id REFERENCES ntf_digest_buckets(id) ON DELETE CASCADE`, `recipient_actor_id`, `recipient_email`, `idempotency_key UNIQUE`, `state` (`pending|leased|sent|uncertain|failed_permanent|suppressed_suspended`), `lease_token`, `lease_expires_at`, `attempt_count`, `rendered_subject`, `rendered_payload_jsonb`, `provider_message_id`, `last_error_code`, `next_retry_at`, `sent_at`, partial index `(next_retry_at) WHERE state IN ('pending','leased','uncertain')`, RESTRICTIVE RLS.

### 2.4. 18 FencedConsumers (`service.json`), Account-Scoped Redis, Realtime, Vaulter, Notifications
- **18 событий (`[NEW]` 1..11, `[REFACTORED]` 12..18 без фильтра `producerCell !== 'comms'`):**
  1. `core.entity.acl_changed.v1` -> `CoreEntityAclChangedConsumer` (<150ms Wire / <1.5s Outbox)
  2. `crm.deal.acl_changed` -> `LegacyCrmDealAclChangedConsumer` (<150ms / <1.5s)
  3. `core.entity.merged.v1` -> `EntityMergedDiscussionConsumer` (<2.0s)
  4. `core.entity.company_transferred.v1` -> `EntityCompanyTransferredConsumer` (<500ms)
  5. `access.acl.changed` -> `AccessPolicyChangedConsumer` (<500ms)
  6. `access.active_role.switched` -> `ActiveRoleSwitchedConsumer` (<250ms)
  7. `entitlements.app_seat.revoked` -> `AppSeatRevokedConsumer` (<500ms)
  8. `entitlements.app_seat.granted` -> `AppSeatGrantedConsumer` (<1.0s)
  9. `entitlements.policy_epoch.bumped` -> `AccountPolicyEpochBumpedConsumer` (<500ms)
  10. `identity.revocation_epoch.bumped` -> `IdentityRevocationEpochConsumer` (<250ms)
  11. `tenancy.account.suspended` -> `TenantAccountSuspendedConsumer` (<500ms)
  12. `core.entity.created.v1` -> `EagerEntityDiscussionProvisionConsumer` (<2.0s)
  13. `comms.message.posted.v1` -> `MessagePostedFanoutConsumer` (<300ms)
  14. `comms.message.mentioned.v1` -> `MessageMentionedConsumer` (<300ms)
  15. `comms.thread.replied.v1` -> `ThreadRepliedConsumer` (<300ms)
  16. `comms.omnichannel.inbound_received.v1` -> `OmnichannelInboundConsumer` (<300ms)
  17. `comms.session.revoked` -> `CommsSessionRevokedConsumer` (<200ms; дубль в `apps/feed` удаляется)
  18. `files.upload.scan_completed.v1` -> `AttachmentScanCompletedConsumer` (<1.0s)
- **Redis Keys (`msg:{accountId}:*`):** `msg:{acc}:acl:acc_ep`, `msg:{acc}:acl:u_ep:{actorId}`, `msg:{acc}:acl:e_ep:{companyId}:{type}:{id}`, `msg:{acc}:acl:dec:{accEp}:{companyId}:{actorId}:{activeRoleId}:{uEp}:{type}:{id}:{eEp}`, `msg:{acc}:ws:ep:{actorId}`, `msg:{acc}:unread:{actorId}:{companyId}` (Hash: `{channelId}`, `_total`, `_mentions`), `msg:{acc}:suspended`. Lua epoch bump проверяет префикс `msg:<accountId>:` (`ERR CROSS_ACCOUNT_KEY_VIOLATION`) и `nextEpoch = max(currentEpoch + 1, candidate)`.
- **Vaulter Wire (`apps/files`):** `files.uploads.create_session` (`POST /internal/v1/files/uploads/create-session`) и `files.blobs.bind_pointer` (`POST /internal/v1/files/blobs/bind-pointer`, `external_share_allowed = (visibility === 'external_client')`, ClamAV `clean` check).
- **4-tier Omnichannel Whisper Barrier:** (1) PG composite FK `(message_id, message_visibility)` + `CHECK (message_visibility = 'external_client')` + immutable `visibility` trigger; (2) раздельные контроллеры/DTO и скоупы `messenger.whisper` vs `messenger.omnichannel.reply_external`; (3) `OmnichannelEgressWorker` (S05 lease -> Proxyma -> finalize); (4) MCP HITL `elicitation/create` (`ALWAYS_REQUIRED`).
- **Realtime:** Фаза 1 — Hardened Reverb 1.14 (`pusher:signin` `{accountId}:{actorId}`, ext-uv / PHP 8.6 `Io\Poll`, Redis CB); Фаза 2 — Centrifugo >= 6.10 через `RealtimeIntentWorker` -> HTTP `POST /api/batch` (`idempotency_key`), `/api/unsubscribe` (code `2000`), `/api/disconnect` (`3014` / `3503`).
- **Notifications Engine:** `FaultIsolatedWorkerLoop` (`FOR UPDATE SKIP LOCKED LIMIT 150`, 0ms пауза при полном батче, 50-500ms jitter при пустом; ~4286 evt/s на воркер) + `DigestDeliveryPipeline` S05 (quiet hours + TZ из Core Settings SDK, скраббинг `access_state = 'active'` в TX1, `sha256(acc:user:window)` idempotency key, TX2 `sent`/`uncertain` + Reconcile).

### 2.5. 18 MCP-инструментов (#6)
1. `messenger.discussion.ensure_or_get` (READ, `messenger.read`, RO/Idemp, HITL:`NONE`)
2. `messenger.discussion.list_messages` (READ, `messenger.read`, RO/Idemp, `NONE`, `[PII:*]` + Spotlighting + `_meta.security_taint`, `id >= visible_from_message_id`)
3. `messenger.discussion.get_thread_replies` (READ, `messenger.read`, RO/Idemp, `NONE`)
4. `messenger.discussion.search_messages` (READ, `messenger.search`, RO/Idemp, `NONE`, `evaluateBatch` + `visible_from_message_id`)
5. `messenger.discussion.post_internal_message` (MUTATE, `messenger.post_internal`, Idemp, `AGENT_POLICY_OR_TAINT`)
6. `messenger.discussion.post_whisper_note` (MUTATE, `messenger.whisper`, Idemp, `AGENT_POLICY_OR_TAINT`)
7. `messenger.omnichannel.send_external_reply` (MUTATE, `messenger.omnichannel.reply_external`, Destr/Idemp/OpenW, `ALWAYS_REQUIRED` `elicitation/create` `mode: form`)
8. `messenger.omnichannel.list_channels` (READ, `messenger.read`, RO/Idemp, `NONE`)
9. `messenger.discussion.bind_attachment` (MUTATE, `messenger.attach`, Idemp, `ALWAYS_REQUIRED` при `external_client` иначе `AGENT_POLICY_OR_TAINT`)
10. `messenger.discussion.toggle_reaction` (MUTATE, `messenger.react`, Idemp, `NONE`)
11. `messenger.discussion.mark_read` (MUTATE, `messenger.read`, Idemp, `NONE`)
12. `messenger.space.get_unread_summary` (READ, `messenger.read`, RO/Idemp, `NONE`)
13. `notifications.inbox.list` (READ, `notifications.read`, RO/Idemp, `NONE`)
14. `notifications.inbox.mark_read` (MUTATE, `notifications.write`, Idemp, `NONE`)
15. `notifications.subscriptions.get_entity_state` (READ, `notifications.read`, RO/Idemp, `NONE`)
16. `notifications.subscriptions.update_entity_mute` (MUTATE, `notifications.write`, Idemp, `NONE`)
17. `notifications.preferences.get_quiet_hours` (READ, `notifications.preferences.read`, RO/Idemp, `NONE`)
18. `notifications.preferences.update_quiet_hours` (MUTATE, `notifications.preferences.write`, Idemp, `AGENT_POLICY_OR_TAINT`)

---

## 3. Отчёт #7: Core Access Control SDK (`packages/kernel/src/AccessControl`)

### 3.1. 7-ступенчатая fail-closed формула (`Tx0 -> Tx1`) и ActiveRole / AppSeat
Вычисляется **строго в Tx0** до `DB::transaction()` (иначе `AuthorityInOpenTransactionException`) и проверяется в БД на **Tx1**:
1. **Stage 1 — Identity Proof & Revocation Fence (Tx0):** Ed25519 Assertion / PAT / session + `rev_epoch` -> `401 problem+json` (`identity_revoked`).
2. **Stage 2 — Account Tariff Entitlement (Tx0):** Ed25519 `EntitlementSnapshot v2` (`account_billing_state IN {'active','trial','grace'}`, `tariffSlot`, `policy_epoch`) -> `403 .../tariff-slot-required`. Неоплата переводит роли/гранты в `dormant_unlicensed` (Zero-Deletion Grace & Hide).
3. **Stage 3 — User App Seat Gate (Tx0):** если `PermissionDescriptor::$requiresAppSeat === true` или `#[RequiresAppSeat($slot)]`, проверка `acc_app_seat_assignments` на `app_seat_epoch`. **`exemptsSuperAdmin: false` — даже `AccountOwner` получает `403 .../app-seat-required`** (`app_slot`, `used_seats`, `allowed_seats`, `can_manage_seats: true`), но `org.seats.manage` имеет `requiresAppSeat: false` (`core.org`).
4. **Stage 4 — L2 Org Scope Boundary (Tx0):** активное членство `actor_id` в `company_id`, расчёт `visible_company_ids` и `visible_dept_ids` по `ltree`.
5. **Stage 5 — Active Role Binding & Seat-Revocation State Machine (Tx0):** ровно 1 `active_role_id` в `access.acc_active_role_sessions` на `role_epoch`. Правила: (a) `SwitchActiveRoleAction` на роль с `required_app_slot` без AppSeat -> `403 app_seat_required`; (b) `ReleaseAppSeatAction` инкрементирует `app_seat_epoch` и при требовании отозванного слота сбрасывает `active_role_id` на `fallback_role_id` (или `NULL` -> `403 active_role_seat_revoked`); (c) сквозная роль (`required_app_slot IS NULL`) не сбрасывается, но её права с `requiresAppSeat=true` режутся на Stage 3/6.
6. **Stage 6 — AzGuard RBAC/ABAC/Stage Evaluation (Tx0):** `ActiveRoleGrantCondition -> ABAC caveats -> StagePolicy -> TariffEntitlementRestriction & AppSeatEntitlementRestriction(exemptsSuperAdmin: false) -> verify_epoch_fence_v1`.
7. **Stage 7 — FLS, Resource ACL & PG 19 FORCE RLS (Tx1):** `BEGIN; SET LOCAL (app.actor_id, app.company_id, app.visible_companies, app.licensed_slots);` + `LeakproofQueryCompiler::compile()` (`acc_entity_shares` / Vaulter ACL) + `ENABLE/FORCE RLS` + `FlsPolicyEnforcer::sanitizeRecord()`.

### 3.2. PHP 8.6 контракты (`FlexCrm\Kernel\AccessControl\...`)
- **Catalog (`FlexCrm\Kernel\AccessControl\Catalog`):**
  - `enum DataScope: string`: `None`, `Own`, `Coassignee`, `Department`, `DepartmentTree`, `Company`, `HoldingSubtree`, `HoldingAll`; poset `covers(self $requested): bool` (**`Department` и `Coassignee` несравнимы**).
  - `enum FieldPolicyMode: string`: `Hidden (0) < Masked (1) < ReadOnly (2) < ReadWrite (3)` + `covers(self $requested): bool`.
  - `enum FlsStorageKind: string`: `SqlColumn`, `JsonbPath`, `ProjectedSlot`.
  - `enum RiskClass: string`: `Low`, `Standard`, `Elevated`, `Critical`.
  - `enum SystemRoleArchetype: string`: `AccountOwner = 'account_owner'`, `CompanyAdmin = 'company_admin'`, `DepartmentHead = 'department_head'`, `StandardEmployee = 'employee'`, `ExternalCollaborator = 'external_collaborator'` (полная замена `SystemRoleCode`).
  - `final readonly class FlsFieldDefinition(string $fieldKey, FlsStorageKind $storageKind, string $sqlTarget, string $valueType, array $allowedModes = [...], FieldPolicyMode $defaultMode = ReadWrite, bool $isMandatorySystemVisible = false, ?string $maskPattern = null)`
  - `final readonly class PermissionDescriptor(string $key, string $module, string $resource, string $action, array $allowedScopes, bool $supportsStageScoping, array $flsFields, ?array $conditionSchema, string $tariffSlot, bool $requiresAppSeat, RiskClass $riskClass = Standard, array $legacyAliases = [], bool $isSystemCapability = false)`
  - `final readonly class RolePresetContribution(string $presetKey, string $module, ?SystemRoleArchetype $targetArchetype, ?string $displayNameKey, string $tariffSlot, bool $requiresAppSeat, array $permissionScopes, array $flsPolicies = [], int $schemaVersion = 1)`
  - `interface PermissionCatalogContributor`: `contributorId(): string`, `permissions(): array`, `rolePresets(): array` -> компиляция `artisan access:catalog:compile` в `bootstrap/cache/access_catalog.php` (нейминг `<module>.<resource>.<action>`) + Three-Way Diff сидинг `TenantPermissionCatalogSynchronizer` через `access.acc_role_preset_lineage(role_id, preset_key, last_synced_hash, customized_keys jsonb)` (новые `Critical` права не добавляются автоматически, кроме `AccountOwner`).
- **Contracts (`FlexCrm\Kernel\AccessControl\Contracts`):**
  - `#[RequiresPermission(string $permissionKey, ?string $resourceIdParam = null, ?string $stageParam = null)]` (repeatable, class/method)
  - `#[RequiresAppSeat(string $appSlot)]` (repeatable, class/method)
  - `final readonly class AuthorizationDecision(bool $allowed, string $permissionKey, DataScope $grantedScope = None, ?array $allowedStageIds = null, array $fieldPolicies = [], ?string $denyProblemTypeUri = null, ?string $denyReasonCode = null, array $problemExtensions = [])`
  - `interface AuthorizationPort`: `authorizeOrFail(AuthzSubjectContext $subject, string $permissionKey, ?ResourceTarget $resource = null): AuthorizationDecision`, `evaluateBatch(AuthzSubjectContext $subject, array $permissionKeys, ?ResourceTarget $resource = null): array`
- **Query / FLS (`FlexCrm\Kernel\AccessControl\Query`):**
  - `SortClause(string $fieldKey, \SortDirection $direction = SortDirection::Ascending)` (PHP 8.6 `\SortDirection`)
  - `FilterPredicate(string $fieldKey, string $operator, mixed $value)`
  - `StructuredQuerySpec(string $entityType, array $selectFields, array $filters = [], array $sorts = [], array $groupByFields = [], array $sumFields = [], ?string $searchQuery = null, bool $isSavedViewExecution = false)`
  - `VisibilityScopePredicate(string $whereSql, array $bindings, array $projectedColumns, array $droppedRestrictedViewColumns = [])`
  - `interface LeakproofQueryCompiler`: `compile(Builder $query, StructuredQuerySpec $spec, AuthzSubjectContext $subject, AuthorizationDecision $decision): VisibilityScopePredicate`
  - `interface FlsPolicyEnforcer`: `assertWritableOrFail(array $inputPayload, array $fieldPolicies): void`, `sanitizeRecord(array $record, array $fieldPolicies, bool $isExportContext = false): array`

### 3.3. Динамические роли, Anti-Lockout и 4-контурный FLS
- **Anti-Lockout & Anti-Escalation:**
  - 4 системные capabilities взамен `company_owner`/`company_admin` в 8 файлах: `org.account.manage_ownership`, `org.seats.manage` (alias `org.seat.manage`), `entitlements.apps.manage`, `access.roles.manage`. Межклеточный пуш из `apps/central` использует `WireServicePrincipal('central.tariffler')` (или `entitlements.snapshot.sync` для ручного синка).
  - `AntiEscalationPolicyGuard`: `target ⊑ actor.active_role` по решёткам `DataScope::covers()` и `FieldPolicyMode::covers()`, запрет редактирования собственной `active_role_id`.
- **4-контурный FLS (SQL + SmartProcesses JSONB + Вертикали):**
  1. **Read:** `Hidden` вырезается из SELECT/JSON (в JSONB `custom_fields - $hidden_keys::text[]`) и обнуляет суммы канбана; `Masked` необратимо маскируется на сервере, `SUM/AVG` = `null`.
  2. **Write:** `ReadOnly`, `Masked`, `Hidden` -> `403 fls_field_write_denied` (включая CREATE); обязательное скрытое поле на стадии -> `422 restricted_required_field`.
  3. **Filter / Sort / Search / GroupBy:** `Masked` или `Hidden` в AST -> `403 fls_oracle_blocked`; в чужом `SavedView` скрытая колонка/сорт удаляется, но скрытый фильтр -> `403 saved_view_filter_restricted`.
     - **SmartProcesses JSONB Leakproof Slots:** таблица `sp_items` содержит пул нативных колонок `slot_num_1..10 numeric(18,4)`, `slot_str_1..10 text`, `slot_ts_1..10 timestamptz`, `slot_uuid_1..10 uuid` (триггер `BEFORE INSERT OR UPDATE`, + `sp_field_eav_index` сверх пула), т.к. JSONB `->`/`->>` имеют `proleakproof = false`.
     - **Поиск:** `access.entity_field_search_index (company_id, entity_type, entity_id, field_key, search_tsv)` с `btree_gin` и `field_key = ANY($unmaskedReadableFields)`.
     - **DepartmentTree:** при `<= 128` видимых отделов `department_id = ANY($visible_dept_ids::uuid[])`, при `> 128` — `dept_path <@ $actor_ltree` по GiST `(company_id, dept_path gist_ltree_ops(siglen=128))`.
  4. **Export / Print / MCP:** `Hidden` удаляется, `Masked` маскируется; курсорный экспорт сверяет `verify_epoch_fence_v1` перед каждой страницей.

### 3.4. PG 19 DDL и функции (отчёт #7)
- **`access.acc_app_seat_pools`:** `app_slot varchar(64) PK`, `allowed_seats int >= 0`, `used_seats int DEFAULT 0 >= 0`, `billing_state varchar(32) DEFAULT 'active'`, `synced_pol_epoch bigint DEFAULT 0`, `updated_at`, `CONSTRAINT chk_app_seat_pool_bounds CHECK (used_seats <= allowed_seats OR billing_state IN ('grace','read_only_overage'))` (блокировка при захвате: `SELECT ... FOR UPDATE`).
- **`access.acc_app_seat_assignments`:** `id uuid PK DEFAULT uuidv7()`, `app_slot varchar(64) REFERENCES access.acc_app_seat_pools(app_slot) ON DELETE RESTRICT`, `actor_id uuid`, `status varchar(24) DEFAULT 'active' CHECK (status IN ('active','revoked'))`, `assigned_by`, `assigned_at`, `revoked_by`, `revoked_at`, `CREATE UNIQUE INDEX uq_acc_app_seat_active ON (actor_id, app_slot) WHERE status = 'active'`.
- **Anti-Lockout Trigger:** `access.assert_account_ownership_not_locked_out()` (`SECURITY DEFINER SET search_path = access, org, public`) с `pg_advisory_xact_lock(hashtextextended('flexcrm.access.anti_lockout_owner', 0))`, проверяет `COUNT(DISTINCT m.actor_id) >= 1` для `org.account.manage_ownership` (`m.status = 'active' AND m.is_root_company = true`); 4 `CONSTRAINT TRIGGER ... DEFERRABLE INITIALLY IMMEDIATE` на `azg_role_grants`, `azg_permission_grants`, `acc_roles`, `org_memberships`.
- **Канонический 8-аргументный `access.verify_epoch_fence_v1`:**
  `(p_account_id uuid, p_company_id uuid, p_actor_id uuid, p_active_role_id uuid, p_expected_rev_epoch bigint, p_expected_policy_epoch bigint, p_expected_role_epoch bigint, p_expected_app_seat_epoch bigint) RETURNS TABLE (fence_ok boolean, stale_dimension varchar(32), actual_rev_epoch bigint, actual_policy_epoch bigint, actual_role_epoch bigint, actual_app_seat_epoch bigint)` (`STABLE PARALLEL SAFE SECURITY DEFINER SET search_path = access, public`, сверяет `acc_account_epochs`, `acc_subject_epochs`, `acc_active_role_sessions`).
- **RLS GUC функции и шаблон вертикалей:** `access.ctx_visible_companies()` (`app.visible_companies`), `access.ctx_licensed_slots()` (`app.licensed_slots`); `vert_construction.work_orders` с `ENABLE + FORCE RLS` `AS RESTRICTIVE FOR ALL` `USING/WITH CHECK (company_id = ANY((SELECT access.ctx_visible_companies())) AND 'app:construction' = ANY((SELECT access.ctx_licensed_slots())))`.

### 3.5. Кросс-клеточный Redis-кеш (4 эпохи) и 9 MCP-инструментов (#7)
- **Redis Keys:** `authz:epochs:{account_id}` (`pol`, `rev:{actor}`, `rol:{actor}`, `seat:{actor}`), `authz:ctx:{account_id}:{company_id}:{actor_id}:{active_role_id}:{rev_epoch}:{policy_epoch}:{role_epoch}:{app_seat_epoch}` -> zlib+base64url+Ed25519 `AuthzContextToken` (~951 B). При `NIL` — fail-closed Wire RPC `crm.access.evaluate_batch`.
- **9 MCP-инструментов (`access.*`):**
  1. `access.list_permission_catalog` (`access.catalog.view`, RO:true, Destr:false)
  2. `access.list_roles` (`access.roles.view`, RO:true, Destr:false)
  3. `access.get_role_permissions` (`access.roles.view`, RO:true, Destr:false)
  4. `access.list_user_assignments` (`access.assignments.view`, RO:true, Destr:false)
  5. `access.explain_decision` (`access.audit.explain`, RO:true, Destr:false; input: `{target_actor_id, company_id, permission_key, evaluated_role_id?, entity_type?, entity_id?, field_key?}`, output: `{verdict, blocking_stage, blocking_reason_code?, active_role_id, effective_scope?, effective_field_mode?, inactive_roles_with_permission[], stages[{stage, name, outcome, detail}], remediation_hint}`)
  6. `access.create_role` (`access.roles.manage`, RO:false, Destr:false, HITL `elicitation/create` + Poset Anti-Escalation)
  7. `access.update_role` (`access.roles.manage`, RO:false, Destr:true, HITL + no self-role edit + Anti-Lockout)
  8. `access.assign_role` (`access.assignments.manage`, RO:false, Destr:false, HITL + Poset dominance)
  9. `access.revoke_role` (`access.assignments.manage`, RO:false, Destr:true, HITL + Poset dominance + Anti-Lockout)
  *(Тикет `elicitation/create` привязывается к `SHA-256(payload)` + 4 эпохам; `mode: "form"` или `"url"` для `RiskClass::Critical`).*

---

## 4. Отчёт #8: Core Module Settings & Configuration SDK (`packages/core-settings-sdk`)

### 4.1. PHP 8.6 контракты (`FlexCrm\Core\Settings\Contract` & `Security`)
- **Enums:**
  - `SettingScope: string` (ranks): `SystemDefault = 'system_default' (0, non-DB)`, `PlanAppDefault = 'plan_default' (1, non-DB)`, `Account = 'account' (2)`, `Company = 'company' (3)`, `Department = 'department' (4)`, `ActiveRole = 'active_role' (5)`, `User = 'user' (6)`. Methods: `rank(): int`, `isPersistableInTenantDb(): bool`, `__debugInfo()`.
  - `SettingSensitivity: string`: `Public = 'public'`, `Internal = 'internal'`, `Secret = 'secret'` + `__debugInfo()`.
  - `DepartmentConflictPolicy: string`: `ContextOrPrimary = 'context_or_primary'`, `StrictestLockWins = 'strictest_lock'`.
  - `SettingWidget: string`: `Switch`, `Text`, `Textarea`, `SecretInput`, `Integer`, `Decimal`, `Duration`, `Select`, `MultiSelect`, `TimeOfDay`, `Timezone`, `CodeJson`.
  - `UiRuleEffect: string`: `Show = 'SHOW'`, `Hide = 'HIDE'`, `Enable = 'ENABLE'`, `Disable = 'DISABLE'`.
- **DTOs & Interfaces (`Contract`):**
  - `UiVisibilityRule(UiRuleEffect $effect, string $dependsOnSettingKey, array $conditionSchema, bool $failWhenUndefined = true)`
  - `SettingUiMeta(string $sectionKey, string $labelKey, string $descriptionKey, SettingWidget $widget, int $order = 100, ?string $helpUrl = null, array $rules = [], array $enumLabelKeys = [], array $widgetOptions = [])`
  - `SettingDefinition`: `public string $schemaDraft = 'https://json-schema.org/draft/2020-12/schema'`; constructor `(string $key, string $module, string $group, array $valueSchema, int|string|bool|array|null $defaultValue, array $allowedScopes, array $lockableAtScopes, SettingSensitivity $sensitivity, string $readPermission, string $writePermission, SettingUiMeta $uiMeta, ?string $lockPermission = null, ?string $requiredTariffFeature = null, bool $requiresAppSeat = false, int|string|bool|array|null $disabledByTariffValue = null, DepartmentConflictPolicy $departmentPolicy = ContextOrPrimary, int $version = 1)`. Запрещён `float` (`"type": "number"`) в `settings:compile` — только `integer` или `string` с `x-flex-type: "decimal"` / `\BcMath\Number` / `\Time\Duration`.
  - `SettingResolutionContext(string $accountId, ?string $companyId = null, array $companyHierarchyIds = [], ?string $contextDepartmentId = null, array $primaryDepartmentPathIds = [], array $allMemberDepartmentPaths = [], ?string $activeRoleId = null, ?string $userId = null)`
  - `CascadeTraceStep(SettingScope $scope, string $scopeId, string $status, int|string|bool|array|null $maskedOrPlainValue, bool $lockedFlag, ?int $rowVersion = null)`
  - `EffectiveSetting(..., private $resolvedValue, ..., array $trace = [])`: `value()` бросает `SecretPlaintextForbiddenException` для `Secret`; `toSafePublicPayload()` возвращает безопасные метаданные.
  - `CrossValidationViolation(string $errorCode, string $messageKey, array $involvedKeys)`
  - `interface ModuleSettingsCrossValidator`: `validate(array $effectiveModuleValues, SettingResolutionContext $context): array`
  - `interface ModuleSettingsContributor`: `public const int CONTRACT_VERSION = 1;`, `moduleKey(): string`, `definitions(): array`, `crossValidators(): array`
  - `#[Attribute(TARGET_PROPERTY | TARGET_PARAMETER)] final readonly class BindSetting(public string $key)`
  - `interface TypedSettingsReader`: `getBool`, `getInt`, `getString`, `getDecimal(...): \BcMath\Number`, `getDuration(...): \Time\Duration`, `getEnum`, `getStringList`, `getDto`, `inspect(...): EffectiveSetting`
- **Security (`FlexCrm\Core\Settings\Security`):**
  - `ConcealedSecret(#[SensitiveParameter] private string $plaintext)` (`expose(): string`, `__debugInfo(): ['concealed' => true]`)
  - `interface SecretSettingReader`: `readSecret(string $key, SettingResolutionContext $context, ModuleSecretCapability $capability): ?ConcealedSecret`
  - `EncryptedSecretEnvelope(string $encryptedCiphertext, string $encryptedDek, string $kekId, array $secretMeta)`
  - `SodiumEnvelopeCipher`: `encryptSecret`, `decryptSecret`, `rewrapDek`, `static paeEncode(array $pieces): string`

### 4.2. Каскад настроек (Rank 0 + Ranks 1..6) и `locked_by_parent`
1. **Tariff & AppSeat Gate:** если `requiredTariffFeature` выключен или (`requiresAppSeat` и нет AppSeat у `userId`) -> возврат `disabledByTariffValue ?? defaultValue`, `sourceScope = SystemDefault`, `isForcedByTariffGate = true`, `isLocked = true`, строки БД помечаются `dormant_unentitled_tariff` без удаления.
2. **Rank 0 (`SystemDefault`):** база из `SettingDefinition::$defaultValue`.
3. **Сборка цепи Ranks 1..6:** `PlanAppDefault (1)` -> `Account (2)` -> `Company ltree (3, nlevel ASC)` -> `Department ltree (4, nlevel ASC по ContextOrPrimary или StrictestLockWins)` -> `ActiveRole (5)` -> `User (6)`.
4. **Прямой проход (1 -> 6):** пропуск узла не из `allowedScopes` (`ignored_disallowed_scope`); если `lockedBy !== null` — игнор значения (`shadowed_by_lock`); иначе применение значения и при `N.locked === true` (если разрешено в `lockableAtScopes` или `PlanAppDefault`) установка `lockedBy` (`applied_and_locked`).
5. **Запись (PATCH/reset):** `pg_advisory_xact_lock(hashtextextended(account_id::text || ':' || setting_key, 0))`, проверка `locked = true` у **строгих предков** (`rank < targetScope.rank()`, а для Company/Department также `scope_path @> :target_path AND scope_path <> :target_path`) -> `403 setting_locked_by_parent` (сам запирающий узел себя не блокирует). Затем OCC `version`, `ModuleSettingsCrossValidator` на полном эффективном срезе (`422 settings_cross_validation_failed`).

### 4.3. PG 19 DDL и RLS (отчёт #8, владелец — `apps/crm`, роль `crm_core_runtime`)
- **`core.settings_epochs`:** `account_id UUID PK`, `current_epoch BIGINT DEFAULT 1 CHECK (>=1)`, `updated_at`.
- **`core.module_settings`:**
  - `id UUID PK DEFAULT uuidv7()`, `account_id UUID NOT NULL`, `module_key TEXT` (`^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)?$`), `setting_key TEXT` (`^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){2,4}$`), `scope_level` (`account|company|department|active_role|user`), `scope_id TEXT (1..128)`, `scope_path LTREE NULL`, `sensitivity` (`public|internal|secret`), `value_jsonb JSONB NULL`, `encrypted_ciphertext BYTEA NULL`, `encrypted_dek BYTEA NULL`, `kek_id TEXT NULL`, `secret_meta_jsonb JSONB NULL`, `locked BOOLEAN DEFAULT FALSE`, `schema_version INTEGER DEFAULT 1`, `version BIGINT DEFAULT 1`, `updated_by UUID`, `updated_via_role_id UUID`, `created_at`, `updated_at`
  - Constraints: `uq_core_module_settings_scope (account_id, setting_key, scope_level, scope_id)`, `chk_core_module_settings_no_user_lock`, `chk_core_module_settings_account_scope_id`, `chk_core_module_settings_ltree_presence`, `chk_core_module_settings_secret_isolation` (`octet_length(encrypted_ciphertext) >= 42`, `octet_length(encrypted_dek) = 73`, `secret_meta_jsonb ? 'is_set' & 'fingerprint_last4' & 'hmac_sha256'`).
  - Indexes: `idx_core_module_settings_module_snapshot ... INCLUDE (...) WHERE scope_level <> 'user'`, `idx_core_module_settings_user_overrides ... WHERE scope_level = 'user'`, `idx_core_module_settings_scope_path_gist USING GIST (scope_path gist_ltree_ops(siglen=64))`, `idx_core_module_settings_kek_rotation (kek_id, id) WHERE sensitivity = 'secret'`.
- **`core.module_settings_history`:** append-only (`trg_core_module_settings_history_immutable` BEFORE UPDATE/DELETE -> SQLSTATE `42501`), `chk_history_secret_zero_leakage` (никакого plaintext/ciphertext для `secret`, только мета с `hmac_sha256`).
- **`core.idempotency_keys`:** `PK (account_id, actor_id, idempotency_key)`, `request_sha256 (32B)`, `response_status`, `response_body_jsonb`, `expires_at (+24h)`.
- **RLS & Grants:** на всех 4 таблицах `ENABLE + FORCE RLS` с `(SELECT NULLIF(current_setting('app.account_id', true), '')::uuid)` (InitPlan); `REVOKE ALL ON ALL TABLES IN SCHEMA core FROM PUBLIC; GRANT ... TO crm_core_runtime;`.

### 4.4. Кросс-клеточный кэш (< 1ms), Sodium AAD, REST и 6 MCP-инструментов
- **Redis Cluster Hash-Tagged Keys (`{cfg:<acc>}`):** `{cfg:<acc>}:epoch`, `{cfg:<acc>}:tariff`, `{cfg:<acc>}:m:<module>:org`, `{cfg:<acc>}:u:<userId>`, `{cfg:<acc>}:lock:m:<module>`. Чтение через `EVALSHA_RO` (KEYS[1..4]) + локальный `CascadeEvaluator`; при расхождении эпохи — singleflight Wire RPC `POST /internal/wire/v1/settings/snapshot`. Продвижение эпохи: post-commit Lua + Outbox `core.settings.changed.v1`.
- **Sodium Envelope AAD (PASETO PAE):** `AAD_data = PAE(["flexcrm.cfg.val.v1", account_id, scope_level, scope_id, setting_key, (string)row_version])`, `AAD_wrap = PAE(["flexcrm.cfg.dek.v1", kek_id, account_id, setting_key])`; Per-Tenant KEK через `sodium_crypto_kdf_derive_from_key`. `rewrapDek()` ротирует KEK без расшифровки `encrypted_ciphertext`.
- **Консолидация:** удаляются `org.org_settings`, `OrgSettingsCascadeService`, оба дубля `PgOrgSettingsRepository`, `resolveLocale()`, `crm_settings`; `ntf_preferences` расщепляется на `CoreSettings` (`quiet_hours`, мастер-тумблеры) и доменную `ntf_channel_routing_matrix`.
- **6 REST endpoints:** `GET /api/v1/settings/schema`, `GET /api/v1/settings/{module}`, `PATCH /api/v1/settings/{module}` (`Idempotency-Key`), `POST /api/v1/settings/{module}/reset`, `GET /api/v1/settings/{module}/history` (cursor по UUIDv7 `history_id`), `POST /api/v1/settings/{module}/rollback` (`secret` запрещён -> `422 secret_rollback_prohibited`).
- **6 MCP-инструментов (`settings.*`):**
  1. `settings.list_modules` (`RO:true, Destr:false, Idemp:true, OpenW:false`)
  2. `settings.get_schema` (`RO:true, Destr:false, Idemp:true, OpenW:false`, secret -> `x-mcp-writable: false`)
  3. `settings.get_effective` (`RO:true, Destr:false, Idemp:true, OpenW:false`, secret -> `{is_configured}` без `last4`)
  4. `settings.explain` (`RO:true, Destr:false, Idemp:true, OpenW:false`, secret -> `[REDACTED_SECRET]`)
  5. `settings.update` (`RO:false, Destr:true, Idemp:true, OpenW:false`, 2-phase HITL: Phase 1 `proposal_id` в Redis 300s -> `approval_token` / `elicitation/create` -> Phase 2 commit; для `secret` — `isError: true` + URL Mode Elicitation)
  6. `settings.reset` (`RO:false, Destr:true, Idemp:true, OpenW:false`, 2-phase HITL; запрет для `secret`)

---

## 5. CONFLICTS (#5–#8)

1. **Несовместимые PHP-контракты и namespace-ы Core Entity Registry (#5 vs #6):**
   - #5 задаёт `packages/core-sdk/src/Entity/` (`FlexCrm\CoreSdk\Entity`): `EntityTypeKey` (VO), `EntityRef(EntityTypeKey, string)`, `CellId`, `EntityOriginKind`, `DiscussionProfile(autoCreateOnEntityCreate, defaultParticipantRoles, externalGuestPolicy, archiveOnEntityClose)`, `EntityTypeDescriptor` с маршрутами `/internal/v1/<cell>/entities/{resolve-access-batch,exists-batch,get-summary-batch}` и таймаутом `clamp(..., 30ms, 150ms)`.
   - #6 задаёт `FlexCrm\Core\EntityRegistry\Contracts`: `DiscussionProfile(enabled, provisioningMode, historyVisibility, supportsExternalOmnichannel, supportsThreads, supportsVoiceAndPolls)`, `EntityTypeDescriptor(string $canonicalType, string $authorityCell, string $requiredAppModuleKey, ..., $authorityEndpoint = '/internal/v1/entities/resolve-access-batch')` (без `<cell>` в пути!), `Modules\Messenger\Domain\ValueObjects\EntityRef(string $type, string $id)`, а `UniversalEntityAclAuthority` клампит таймаут в `50..500 ms` (нарушая жёсткий потолок `<= 150 ms` в #5).
2. **Расхождение Wire-схемы `entities.resolve_access_batch` (#5 vs #6):**
   - В #5 JSON Schema `EntitiesResolveAccessBatchV1` требует `request: {actor: {..., user_app_seats, is_external_guest}, purpose, items: [{type, id, min_acl_version}]}` и возвращает `results[{type, id, exists, allowed_actions, acl_version, lifecycle_state, ...}]`.
   - В #6 `UniversalEntityAclAuthority::evaluateBatchRpc()` шлёт плоский payload `{account_id, company_id, actor_id, active_role_id, required_app_module, provisioning, items: [{entity_type, entity_id}]}` — несовпадающие ключи (`provisioning` vs `purpose`, `entity_type`/`entity_id` vs `type`/`id`, отсутствие `actor` и `user_app_seats`, нет `min_acl_version`).
3. **Разные схемы `comms.msg_entity_channels` и политики `entity_type` regex (#5 vs #6):**
   - В #5 таблица имеет PK `binding_id uuid`, `tariff_slot`, `requires_app_seat`, `synced_acl_version`, `channel_state`, `merged_into_entity_id`, regex CHECK `^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$` (строго 2 сегмента), RLS через `(SELECT core.current_company_id())`.
   - В #6 `ALTER TABLE comms.msg_entity_channels` опирается на PK `id uuid` (на него ссылаются FK из `entity_subscriptions` и `msg_omnichannel_egress_intents`), добавляет `app_module_key`, `authority_cell`, `authority_acl_version`, `history_visibility`, `merged_into_channel_id`, `company_path extensions.ltree`, и использует более слабый regex `^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$` (разрешает 1-символьные и 3+ сегментные ключи).
4. **Противоречивая семантика `core.entity.merged.v1` в Мессенджере (#5 vs #6):**
   - #5: при наличии каналов у `source` и `target` канал `source` **не объединяет сообщения**, а переводится в `channel_state = 'read_only_merged'` с перекрёстной ссылкой.
   - #6: `EntityMergedDiscussionConsumer` **переносит сообщения, треды и вложения** из `source_channel` в `target_channel`, объединяет подписки и выставляет `merged_into_channel_id`.
5. **Расхождение имён Outbox-событий (#5 vs #6 vs #8):**
   - Перенос компании: `core.entity.transferred_company.v1` (#5) vs `core.entity.company_transferred.v1` (#6).
   - Отзыв AppSeat / тарифа: `central.entitlement.seat_revoked.v1` (#5) vs `entitlements.app_seat.revoked` / `entitlements.policy_epoch.bumped` (#6) vs `tariffler.subscription.updated.v1` (#8).
   - В 18-событийной матрице `service.json` (#6) отсутствуют `core.entity.updated.v1`, `core.entity.archived.v1`/`deleted.v1` и `core.entity.erasure_requested.v1` из 7 канонических событий #5, зато присутствует `crm.deal.acl_changed`.
6. **Конфликт GUC-имён, InitPlan RLS и модели мульти-компаний (#5 vs #6 vs #7 vs #8):**
   - Имена GUC: `app.company_id` + `app.actor_id` (#5) vs `app.current_company_id` + `app.current_actor_id` + `app.current_scope_ltree` (#6) vs `app.company_id` + `app.actor_id` + `app.visible_companies` + `app.licensed_slots` (#7) vs `app.account_id` (#8).
   - **Прямое нарушение #7 и #5 в #6:** RLS-политики в #6 (`msg_entity_channels`, `entity_subscriptions`, `msg_omnichannel_egress_intents`, `ntf_digest_buckets`, `ntf_email_intents`) вызывают `current_setting(...)` напрямую без обёртки `(SELECT ...)`, что отключает InitPlan-оптимизацию PG 19 (деградация производительности согласно бенчмаркам #5 и #7). Кроме того, в #6 мульти-компанейный доступ реализован через `OR company_path <@ app.current_scope_ltree`, а в #7 — через `company_id = ANY((SELECT access.ctx_visible_companies()))`.
7. **Владение схемой `core` в PG 19 (`TO PUBLIC` vs `REVOKE ALL`) (#5 vs #8):**
   - #8 закрывает всю схему `core` (`REVOKE ALL ON ALL TABLES IN SCHEMA core FROM PUBLIC; GRANT ... TO crm_core_runtime;`) строго за `apps/crm` и запрещает другим клеткам коннектиться к `core.*`.
   - #5 размещает `core.entity_type_catalog`, `core.entity_relations`, `core.saved_views` в той же схеме `core` с политиками `TO PUBLIC` для кросс-режущих сервисов (Relations, SavedViews, Consumer Tier 2b), что несовместимо с монополией `crm_core_runtime` в #8 без разделения схем или Wire-проксирования.
8. **Несовместимость схем Redis-эпох и риска `CROSSSLOT` (#6 vs #7 vs #8):**
   - #6 хранит 3 ACL-эпохи + WS-эпоху (`msg:{acc}:acl:acc_ep`, `u_ep:{actor}`, `e_ep:...`, `ws:ep:{actor}`) без кластерного hash-tag `{...}`, при этом в диаграмме (строка 121) выполняет `MGET` по 3 ключам одновременно — в Redis Cluster это вызовет ошибку `CROSSSLOT` (в отличие от #8, где `{cfg:<acc>}` специально вынесен в hash-tag для `EVALSHA_RO`).
   - #7 хранит 4 отдельные ACL-эпохи (`rev`, `pol`, `rol`, `seat`) в `authz:epochs:{account_id}` и композитном `authz:ctx:...`. #6 в ключе кэша `msg:{acc}:acl:dec:{accEp}:...:{uEp}:...:{eEp}` не разделяет `rev_epoch`, `role_epoch` и `app_seat_epoch`, схлопывая всё в `u_ep`.
9. **Обход каскада, блокировок и 2-фазного HITL настроек для `quiet_hours` (#6 vs #8):**
   - #8 переносит `notifications.quiet_hours.*` из `ntf_preferences` в `CoreSettings` (`core.module_settings`) с 6-уровневым каскадом, `locked_by_parent`, OCC `expected_version`, `WorkdayAndQuietHoursCrossValidator` и строгим 2-фазным HITL (`proposal_id` + `approval_token`) в `settings.update`.
   - #6 публикует отдельный MCP-инструмент `notifications.preferences.update_quiet_hours` со схемой `{enabled, quiet_start, quiet_end, timezone, digest_window_minutes}` и политикой `AGENT_POLICY_OR_TAINT` (без HITL в чистом ходе и без `scope_level`/`locked_by_parent`/`approval_token`), а также добавляет поле `digest_window_minutes`, отсутствующее в #8.
10. **Конфликт стандартов именования `tariffSlot`, Azguard-прав и MCP-инструментов (#5 vs #6 vs #7 vs #8):**
    - **`tariffSlot`:** `app:construction`, `app:hotel`, `core.org`, `core.tasks` (#5, #6, #7) vs `vertical.construction`, `vertical.construction.edo`, `files.byos` (#8).
    - **Права Azguard:** #7 стандартизирует 3 сегмента `<module>.<resource>.<action>` (`org.seats.manage`), тогда как #6 использует 2-сегментные (`messenger.read`, `messenger.whisper`, `notifications.write`), а #8 — 4-сегментные (`vertical.construction.settings.read`, `vertical.construction.edo.manage`).
    - **MCP имена и протокол HITL:** #5 требует трансляции точек в `_` (`entities_list_types`, `<= 64` символов для Claude Desktop / Snowflake Cortex), тогда как #6/#7/#8 используют имена с точками (`<= 128` символов в #8). #6 и #7 опираются на нативный `elicitation/create`, а #8 вводит двухфазный Redis-драфт `proposal_id` + `approval_token` с фоллбэком `human_approval_required` в UI для клиентов без `elicitation`.
    - **Префикс `sp`:** #5 резервирует `sp.*` под SmartProcesses (`EntityTypeKey`), а #7 вводит `smart_process.*` для ключей прав.
