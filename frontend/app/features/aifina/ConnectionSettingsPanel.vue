<script lang="ts">
import { registerProtectedViewCleanup } from '~/stores/session.store'

export const CONNECTION_STATUS_PLACEMENT_CODE = 'aifina_settings_panel' as const
export const CONNECTION_STATUS_SLOT = 'settings.module.panel' as const
export const CONNECTION_STATUS_REQUIRED_CAPABILITY = 'aifina.settings.manage' as const
export const CONNECTION_STATUS_MIN_TARIFF_FEATURE = 'accounting.aifina_federation.enabled' as const
export const CONNECTION_STATUS_REQUIRED_APP_SLOT = 'app:accounting' as const
export const CONNECTION_STATUS_CONTRACT_VERSION = 'connection.status.v1' as const
export const CONNECTION_STATUS_READ_PATH = '/federated/v1/connection/status' as const
export const CONNECTION_STATUS_ALLOWED_ACTION = 'check_connection' as const
export const CONNECTION_STATUS_RETURN_PARENT = '/settings' as const

/**
 * Mirrors `AiFinaFederatedModule::FORBIDDEN_SECRET_KEYS` (`C69b`).
 * Case-insensitive recursive rejection prevents leaking credentials or raw payloads into the DOM.
 */
export const CONNECTION_STATUS_FORBIDDEN_SECRET_KEYS: ReadonlySet<string> = new Set([
  'token',
  'access_token',
  'refresh_token',
  'launch_token',
  'id_token',
  'secret',
  'client_secret',
  'webhook_secret',
  'password',
  'api_key',
  'apikey',
  'authorization',
  'grant_bearer',
  'bearer',
  'cookie',
  'set-cookie',
  'dsn',
  'private_key',
  'privatekey',
  'session_id',
  'idempotency_key',
  'payload_jcs',
  'inn',
  'kpp',
  'ogrn',
  'iban',
  'bik',
  'account_number',
  'accountnumber',
])

const FORBIDDEN_DEEP_LINK_KEYS: ReadonlySet<string> = new Set([
  'token',
  'ticket',
  'assertion',
  'siblingtoken',
  'x-sibling-token',
  'x-axioma-sibling-token',
  'x-flex-sibling-token',
  'session_id',
  'sessionid',
  'sid',
  'jti',
  'returnto',
  'returnurl',
  'redirect',
  'next',
])

const FORBIDDEN_MUTATION_KEYS: ReadonlySet<string> = new Set([
  'rebind',
  'targetorgid',
  'target_org_id',
  'changeorg',
  'change_org',
  'reassign',
  'transfer',
  'command',
  'commands',
  'mutation',
  'mutations',
  'patch',
  'delete',
])

export interface ConnectionStatusPair {
  readonly company_id: string
  readonly installation_id: string
  readonly org_id: string
  readonly environment: string
  readonly mapping_version: string
  readonly mapping_confirmed: true
  readonly assignment_epoch: number
  readonly binding_count: 1
  readonly owner_decision_confirmed: boolean
  readonly owner_contact: string | null
}

export interface ConnectionStatusSeat {
  readonly status: string
  readonly app_slot: string
  readonly seat_epoch: number
  readonly pool_id: string | null
  readonly owner_matches: boolean | null
  readonly consistent: boolean | null
  readonly active_count: number | null
  readonly expires_at: string | null
}

export interface ConnectionStatusApiProbe {
  readonly status: 'reachable' | 'stale' | 'unavailable'
  readonly reachable: boolean
  readonly fresh: boolean
  readonly observed_at: string | null
  readonly age_seconds: number | null
  readonly mapping_version: string | null
  readonly org_id: string | null
  readonly installation_id: string | null
  readonly assignment_epoch: number | null
  readonly last_reconciliation_position: number | null
  readonly error_code: string | null
}

export interface ConnectionStatusReconciliation {
  readonly status: string
  readonly local_cursor_seq: number | null
  readonly api_last_position: number | null
  readonly position_in_sync: boolean | null
  readonly last_executed_at: string | null
  readonly diff_gross_minor: number | null
}

export interface ConnectionStatusIntentItem {
  readonly operation_id: string
  readonly delivery_state: string
  readonly cursor_seq: number | null
  readonly attempt_count: number
  readonly q4_verified: boolean
  readonly last_error_code: string | null
  readonly updated_at: string | null
}

export interface ConnectionStatusIntentsSummary {
  readonly total_checked: number
  readonly has_unfinished_intent: boolean
  readonly unfinished_count: number
  readonly has_unknown_o4: boolean
  readonly unknown_o4_count: number
  readonly items: readonly ConnectionStatusIntentItem[]
}

/**
 * Mirrors `AiFinaFederatedModule::authorizeAndExecuteConnectionStatusRead()` output (`connection.status.v1`).
 */
export interface ConnectionStatusPayload {
  readonly contract_version: typeof CONNECTION_STATUS_CONTRACT_VERSION
  readonly kind: 'connection_status'
  readonly placement_code: typeof CONNECTION_STATUS_PLACEMENT_CODE
  readonly required_capability: typeof CONNECTION_STATUS_REQUIRED_CAPABILITY
  readonly permissions_version: string
  readonly policy_epoch: number
  readonly overall_status: 'healthy' | 'warning' | 'unavailable'
  readonly warnings: readonly string[]
  readonly recovery_action: string
  readonly return_parent: string
  readonly pair: ConnectionStatusPair
  readonly seat: ConnectionStatusSeat
  readonly api: ConnectionStatusApiProbe
  readonly reconciliation: ConnectionStatusReconciliation
  readonly intents: ConnectionStatusIntentsSummary
  readonly read_only: true
  readonly allows_rebind: false
  readonly grants_transfer_rights: false
  readonly existing_pair_preserved: true
  readonly fallback_used: false
  readonly effects_created: 0
}

export interface ConnectionStatusGateState {
  readonly featureEnabled: boolean
  readonly placementEnabled: boolean
  readonly hasAppSeat: boolean
  readonly hasCapability: boolean
  readonly permissionsVersion: string
  readonly disabledPlacementsByCompany?: Readonly<Record<string, readonly string[]>>
  readonly f1ReadOnlyProfile?: boolean
  readonly adapterVersion?: string
  readonly uiSchemaVersion?: string
  readonly transportVersion?: string
  readonly manifestSchemaVersion?: string
}

export interface ConnectionStatusReadRequest {
  readonly accountId: string
  readonly companyId: string
  readonly roleId: string
  readonly policyEpoch: number | null
  readonly permissionsVersion: string
  readonly placementCode: typeof CONNECTION_STATUS_PLACEMENT_CODE
  readonly requiredCapability: typeof CONNECTION_STATUS_REQUIRED_CAPABILITY
  readonly requestedAction: typeof CONNECTION_STATUS_ALLOWED_ACTION
  readonly path: typeof CONNECTION_STATUS_READ_PATH
}

export interface ConnectionStatusReadPort {
  readConnectionStatus(
    request: ConnectionStatusReadRequest,
    signal: AbortSignal,
  ): Promise<ConnectionStatusPayload>
}

export interface ConnectionOutcomeCheckContext {
  readonly companyId: string
  readonly installationId: string
  readonly orgId: string
  readonly mappingVersion: string
  readonly operationIds: readonly string[]
  readonly hasUnknownO4: boolean
  readonly permissionsVersion: string
  readonly returnParent: string
}

export interface PersistedConnectionStatusViewState {
  readonly admissionKey: string
  readonly hasPendingOutcomeWarning: boolean
  readonly hasUnknownO4: boolean
  readonly pendingOperationIds: readonly string[]
  readonly lastObservedStatus: 'healthy' | 'warning' | 'unavailable' | null
  readonly lastReturnFocusTarget: 'verify_outcome' | 'refresh' | 'return_parent' | null
  readonly lastErrorCode: string | null
}

/**
 * State stored OUTSIDE the component tree so resize/unmount/navigation to outcome verification (`q4`)
 * preserves pending/unknown_outcome awareness and focus return ONLY while the exact admission key matches.
 */
const persistedConnectionStatusState = new Map<string, PersistedConnectionStatusViewState>()
let connectionStatusCleanupRegistered = false

export function clearConnectionSettingsPanelState(): void {
  persistedConnectionStatusState.clear()
}

function ensureConnectionStatusCleanupRegistered(): void {
  if (connectionStatusCleanupRegistered) return
  connectionStatusCleanupRegistered = true
  registerProtectedViewCleanup(() => {
    clearConnectionSettingsPanelState()
  })
}

const SUPPORTED_VERSIONS = Object.freeze({
  adapterVersion: 'v1',
  manifestSchemaVersion: '2.0',
  uiSchemaVersion: 'aifina.ui/v2',
  transportVersion: 'v1',
})

const WARNING_LABELS: Readonly<Record<string, string>> = Object.freeze({
  api_unavailable: 'API бухгалтерии недоступен. Действующая связь сохранена.',
  stale_api_response: 'Ответ API устарел или не содержит корректную метку времени.',
  unfinished_sync_intent: 'Есть незавершённая попытка синхронизации.',
  unfinished_intent_present: 'Есть незавершённая попытка синхронизации.',
  unknown_o4_outcome: 'Исход операции o4 не подтверждён (q4 отсутствует). Сверьте o4 перед повтором.',
  unfinished_intent_o4_unknown: 'Исход операции o4 не подтверждён (q4 отсутствует). Сверьте o4 перед повтором.',
  owner_decision_pending: 'Ожидается подтверждение решения владельца установки.',
  reconciliation_position_unknown: 'Позиция последней локальной сверки неизвестна.',
  reconciliation_position_lagging: 'Локальная позиция сверки отстаёт от позиции API.',
  reconciliation_discrepancy: 'В последней сверке зафиксировано расхождение.',
})

export function formatConnectionWarning(code: string): string {
  return WARNING_LABELS[code] ?? `Предупреждение диагностики: ${code}`
}

export function formatAgeSeconds(ageSeconds: number | null | undefined): string {
  if (typeof ageSeconds !== 'number' || !Number.isFinite(ageSeconds)) return '—'
  if (ageSeconds < 0) return 'некорректная метка'
  if (ageSeconds < 60) return `${Math.floor(ageSeconds)} с`
  const minutes = Math.floor(ageSeconds / 60)
  const seconds = Math.floor(ageSeconds % 60)
  return seconds > 0 ? `${minutes} мин ${seconds} с` : `${minutes} мин`
}

export function findForbiddenSecretKey(value: unknown): string | null {
  if (value === null || typeof value !== 'object') return null
  if (Array.isArray(value)) {
    for (const item of value) {
      const found = findForbiddenSecretKey(item)
      if (found) return found
    }
    return null
  }
  for (const [rawKey, entryValue] of Object.entries(value as Record<string, unknown>)) {
    const normalized = rawKey.trim().toLowerCase()
    if (CONNECTION_STATUS_FORBIDDEN_SECRET_KEYS.has(normalized)) {
      return rawKey
    }
    const nested = findForbiddenSecretKey(entryValue)
    if (nested) return nested
  }
  return null
}

export function sanitizeConnectionReturnParent(rawParent: string | null | undefined): string {
  if (!rawParent) return CONNECTION_STATUS_RETURN_PARENT
  const trimmed = rawParent.trim()
  if (!trimmed.startsWith('/') || trimmed.startsWith('//') || /^[a-z][a-z0-9+.-]*:/i.test(trimmed)) {
    return CONNECTION_STATUS_RETURN_PARENT
  }
  if (trimmed.includes('..') || /%2e|%2f|%5c/i.test(trimmed)) {
    return CONNECTION_STATUS_RETURN_PARENT
  }
  const qIndex = trimmed.indexOf('?')
  if (qIndex >= 0) {
    const params = new URLSearchParams(trimmed.slice(qIndex + 1))
    for (const key of params.keys()) {
      const lower = key.toLowerCase()
      if (FORBIDDEN_DEEP_LINK_KEYS.has(lower) || FORBIDDEN_MUTATION_KEYS.has(lower)) {
        return CONNECTION_STATUS_RETURN_PARENT
      }
    }
  }
  return trimmed
}

export function sanitizeConnectionDeepLink(
  rawUrl: string | null | undefined,
  expectedCompanyId: string | null,
): { readonly allowed: boolean; readonly errorCode: string | null; readonly reason: string | null } {
  if (!rawUrl) return { allowed: true, errorCode: null, reason: null }
  const trimmed = rawUrl.trim()
  if (!trimmed.startsWith('/') || trimmed.startsWith('//') || /^[a-z][a-z0-9+.-]*:/i.test(trimmed)) {
    return { allowed: false, errorCode: 'aifina.connection_deeplink_rejected', reason: 'unsafe_link' }
  }
  if (trimmed.includes('..') || /%2e|%2f|%5c/i.test(trimmed)) {
    return { allowed: false, errorCode: 'aifina.connection_deeplink_rejected', reason: 'unsafe_path' }
  }
  const qIndex = trimmed.indexOf('?')
  if (qIndex >= 0) {
    const params = new URLSearchParams(trimmed.slice(qIndex + 1))
    for (const [key, val] of params.entries()) {
      const lower = key.toLowerCase()
      if (FORBIDDEN_DEEP_LINK_KEYS.has(lower)) {
        return { allowed: false, errorCode: 'aifina.connection_deeplink_rejected', reason: `forbidden_key:${lower}` }
      }
      if (FORBIDDEN_MUTATION_KEYS.has(lower)) {
        return { allowed: false, errorCode: 'aifina.connection_rebind_forbidden', reason: `rebind_forbidden:${lower}` }
      }
      if (lower === 'action' && val.trim().toLowerCase() !== CONNECTION_STATUS_ALLOWED_ACTION) {
        return { allowed: false, errorCode: 'aifina.connection_rebind_forbidden', reason: 'action_forbidden' }
      }
    }
    const companyParam = params.get('company') ?? params.get('company_id')
    if (companyParam && expectedCompanyId && companyParam !== expectedCompanyId) {
      return { allowed: false, errorCode: 'aifina.connection_status_access_denied', reason: 'company_mismatch' }
    }
  }
  return { allowed: true, errorCode: null, reason: null }
}

export function evaluateConnectionStatusGate(
  gate: ConnectionStatusGateState,
  companyId: string | null,
): { readonly allowed: true } | { readonly allowed: false; readonly reasonCode: string; readonly detail: string } {
  if (gate.f1ReadOnlyProfile === true) {
    return {
      allowed: false,
      reasonCode: 'aifina.placement_closed_in_f1',
      detail: 'Панель проверки подключения закрыта в профиле F1 только для чтения.',
    }
  }
  if (!gate.featureEnabled) {
    return {
      allowed: false,
      reasonCode: 'entitlements.tariff_feature_disabled',
      detail: `Функция тарифа "${CONNECTION_STATUS_MIN_TARIFF_FEATURE}" отключена.`,
    }
  }
  if (!gate.hasAppSeat) {
    return {
      allowed: false,
      reasonCode: 'entitlements.app_seat_required',
      detail: `Требуется персональное место "${CONNECTION_STATUS_REQUIRED_APP_SLOT}".`,
    }
  }
  if (!gate.hasCapability) {
    return {
      allowed: false,
      reasonCode: 'aifina.connection_status_access_denied',
      detail: `У активной роли нет права "${CONNECTION_STATUS_REQUIRED_CAPABILITY}".`,
    }
  }
  const disabledForCompany = companyId ? gate.disabledPlacementsByCompany?.[companyId] ?? [] : []
  if (!gate.placementEnabled || disabledForCompany.includes(CONNECTION_STATUS_PLACEMENT_CODE)) {
    return {
      allowed: false,
      reasonCode: 'vertical_host.placement_disabled',
      detail: `Размещение "${CONNECTION_STATUS_PLACEMENT_CODE}" отключено для текущей компании.`,
    }
  }
  if (
    (gate.adapterVersion && gate.adapterVersion !== SUPPORTED_VERSIONS.adapterVersion)
    || (gate.manifestSchemaVersion && gate.manifestSchemaVersion !== SUPPORTED_VERSIONS.manifestSchemaVersion)
    || (gate.uiSchemaVersion && gate.uiSchemaVersion !== SUPPORTED_VERSIONS.uiSchemaVersion)
    || (gate.transportVersion && gate.transportVersion !== SUPPORTED_VERSIONS.transportVersion)
  ) {
    return {
      allowed: false,
      reasonCode: 'vertical_host.aifina_adapter_version_unsupported',
      detail: 'Неподдерживаемая версия адаптера, манифеста, UI-схемы или транспорта.',
    }
  }
  if (!companyId) {
    return {
      allowed: false,
      reasonCode: 'aifina.connection_status_access_denied',
      detail: 'Требуется выбранная организация.',
    }
  }
  return { allowed: true }
}

export function validateConnectionStatusPayload(
  payload: ConnectionStatusPayload,
  expected: { readonly companyId: string; readonly policyEpoch: number | null },
): { readonly valid: true } | { readonly valid: false; readonly code: string; readonly status: number; readonly detail: string } {
  const secretKey = findForbiddenSecretKey(payload)
  if (secretKey) {
    return {
      valid: false,
      code: 'aifina.connection_status_payload_unsafe',
      status: 422,
      detail: `Ответ диагностики содержит запрещённое поле "${secretKey}".`,
    }
  }
  if (
    payload.contract_version !== CONNECTION_STATUS_CONTRACT_VERSION
    || payload.kind !== 'connection_status'
    || payload.placement_code !== CONNECTION_STATUS_PLACEMENT_CODE
    || payload.required_capability !== CONNECTION_STATUS_REQUIRED_CAPABILITY
    || payload.read_only !== true
    || payload.allows_rebind !== false
    || payload.grants_transfer_rights !== false
    || payload.existing_pair_preserved !== true
    || payload.fallback_used !== false
    || payload.effects_created !== 0
  ) {
    return {
      valid: false,
      code: 'aifina.connection_status_contract_invalid',
      status: 422,
      detail: 'Ответ диагностики не соответствует договору connection.status.v1.',
    }
  }
  if (expected.policyEpoch !== null && payload.policy_epoch !== expected.policyEpoch) {
    return {
      valid: false,
      code: 'aifina.connection_status_access_denied',
      status: 403,
      detail: 'Эпоха прав ответа не совпадает с активной сессией.',
    }
  }
  if (
    !payload.pair
    || payload.pair.company_id !== expected.companyId
    || payload.pair.mapping_confirmed !== true
    || payload.pair.binding_count !== 1
    || !payload.pair.installation_id
    || !payload.pair.org_id
    || !payload.pair.mapping_version
  ) {
    return {
      valid: false,
      code: 'aifina.connection_pair_mismatch',
      status: 409,
      detail: 'Пара подключения в ответе не совпадает с подтверждённой привязкой активной компании.',
    }
  }
  if (payload.api.reachable) {
    if (
      payload.api.org_id !== payload.pair.org_id
      || payload.api.installation_id !== payload.pair.installation_id
      || payload.api.mapping_version !== payload.pair.mapping_version
      || payload.api.assignment_epoch !== payload.pair.assignment_epoch
    ) {
      return {
        valid: false,
        code: 'aifina.connection_pair_mismatch',
        status: 409,
        detail: 'Ответ API относится к другой паре, версии сопоставления (m3) или эпохе назначения.',
      }
    }
  }
  return { valid: true }
}
</script>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxFlex, FxTag, FxText } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'

const props = withDefaults(
  defineProps<{
    placementGate: ConnectionStatusGateState
    readPort: ConnectionStatusReadPort
    instanceKey?: string
    initialDeepLink?: string | null
    requestedAction?: string | null
    targetOrgId?: string | null
    onVerifyOutcome?: (ctx: ConnectionOutcomeCheckContext) => void
    onReturnToSettings?: (safeParent: string, errorCode: string | null) => void
  }>(),
  {
    instanceKey: 'default',
    initialDeepLink: null,
    requestedAction: null,
    targetOrgId: null,
    onVerifyOutcome: undefined,
    onReturnToSettings: undefined,
  },
)

const session = useSessionStore()

type ViewState = 'idle' | 'loading' | 'ready' | 'denied' | 'conflict' | 'unavailable' | 'error'

const viewState = shallowRef<ViewState>('idle')
const payload = shallowRef<ConnectionStatusPayload | null>(null)
const detailsHidden = ref<boolean>(true)
const errorCode = shallowRef<string | null>(null)
const errorDetail = shallowRef<string | null>(null)
const errorHttpStatus = shallowRef<number | null>(null)
const errorOwnerContact = shallowRef<string | null>(null)
const errorExistingPairPreserved = ref<boolean>(true)
const activePermissionsVersion = ref<string>(props.placementGate.permissionsVersion)
const activePolicyEpoch = ref<number | null>(session.policyEpoch)
const rebindWarning = shallowRef<string | null>(null)

const returnBtnRef = ref<HTMLElement | { $el?: HTMLElement } | null>(null)
const refreshBtnRef = ref<HTMLElement | { $el?: HTMLElement } | null>(null)
const verifyOutcomeBtnRef = ref<HTMLElement | { $el?: HTMLElement } | null>(null)

let abortController: AbortController | null = null
let activeRequestSeq = 0

const storageScopeKey = computed(() => [
  props.instanceKey,
  session.activeAccountId ?? 'no-acc',
  session.activeCompanyId ?? 'no-co',
  CONNECTION_STATUS_PLACEMENT_CODE,
].join('|'))

const isPlacementDisabledForActiveCompany = computed(() => {
  const companyId = session.activeCompanyId
  if (!companyId) return false
  const disabledForCompany = props.placementGate.disabledPlacementsByCompany?.[companyId] ?? []
  return disabledForCompany.includes(CONNECTION_STATUS_PLACEMENT_CODE)
})

const currentAdmissionKey = computed(() => [
  session.activeAccountId ?? 'no-acc',
  session.activeCompanyId ?? 'no-co',
  session.activeRoleId ?? 'no-role',
  String(session.policyEpoch ?? 'no-epoch'),
  String(session.sessionEpoch ?? 'no-sess'),
  session.protectedViewHidden ? 'pv1' : 'pv0',
  props.initialDeepLink ?? 'no-link',
  props.requestedAction ?? 'check_connection',
  props.targetOrgId ?? 'no-target-org',
  props.placementGate.permissionsVersion,
  props.placementGate.featureEnabled ? 'f1' : 'f0',
  props.placementGate.placementEnabled ? 'p1' : 'p0',
  isPlacementDisabledForActiveCompany.value ? 'dp1' : 'dp0',
  props.placementGate.hasAppSeat ? 's1' : 's0',
  props.placementGate.hasCapability ? 'c1' : 'c0',
  props.placementGate.f1ReadOnlyProfile ? 'ro1' : 'ro0',
  props.placementGate.adapterVersion ?? 'v1',
  props.placementGate.manifestSchemaVersion ?? '2.0',
  props.placementGate.uiSchemaVersion ?? 'aifina.ui/v2',
  props.placementGate.transportVersion ?? 'v1',
].join('|'))

const gateDecision = computed(() => evaluateConnectionStatusGate(props.placementGate, session.activeCompanyId))

const safeReturnParent = computed(() => sanitizeConnectionReturnParent(payload.value?.return_parent))

const persistedForCurrentAdmission = computed<PersistedConnectionStatusViewState | null>(() => {
  if (session.protectedViewHidden || session.isAccessExpired || !gateDecision.value.allowed || viewState.value === 'denied') {
    return null
  }
  const saved = persistedConnectionStatusState.get(storageScopeKey.value)
  if (!saved || saved.admissionKey !== currentAdmissionKey.value) return null
  return saved
})

const hasPendingOutcomeWarning = computed(() => {
  if (!detailsHidden.value && payload.value) {
    return payload.value.intents.has_unfinished_intent || payload.value.intents.has_unknown_o4
  }
  return persistedForCurrentAdmission.value?.hasPendingOutcomeWarning ?? false
})

const pendingUnknownO4 = computed(() => {
  if (!detailsHidden.value && payload.value) {
    return payload.value.intents.has_unknown_o4
  }
  return persistedForCurrentAdmission.value?.hasUnknownO4 ?? false
})

const pendingOperationIds = computed<readonly string[]>(() => {
  if (!detailsHidden.value && payload.value) {
    return payload.value.intents.items.map(item => item.operation_id).filter(Boolean)
  }
  return persistedForCurrentAdmission.value?.pendingOperationIds ?? []
})

const ownerContact = computed(() => {
  if (detailsHidden.value) return errorOwnerContact.value
  return payload.value?.pair.owner_contact ?? errorOwnerContact.value
})

const overallStatusLabel = computed(() => {
  const status = payload.value?.overall_status
  if (status === 'healthy') return 'Связь подтверждена'
  if (status === 'warning') return 'Есть предупреждения'
  if (status === 'unavailable') return 'API недоступен'
  return 'Не проверено'
})

const overallStatusTagType = computed<'success' | 'warning' | 'error' | 'default'>(() => {
  const status = payload.value?.overall_status
  if (status === 'healthy') return 'success'
  if (status === 'warning') return 'warning'
  if (status === 'unavailable') return 'error'
  return 'default'
})

function focusElement(target: HTMLElement | { $el?: HTMLElement } | null | undefined): void {
  const el = target instanceof HTMLElement ? target : target?.$el
  el?.focus()
}

function abortInFlight(): void {
  activeRequestSeq += 1
  if (abortController) {
    abortController.abort()
    abortController = null
  }
}

function savePersistedState(focusTarget: PersistedConnectionStatusViewState['lastReturnFocusTarget']): void {
  if (!gateDecision.value.allowed || session.protectedViewHidden || detailsHidden.value) return
  persistedConnectionStatusState.set(storageScopeKey.value, {
    admissionKey: currentAdmissionKey.value,
    hasPendingOutcomeWarning: hasPendingOutcomeWarning.value,
    hasUnknownO4: pendingUnknownO4.value,
    pendingOperationIds: pendingOperationIds.value,
    lastObservedStatus: payload.value?.overall_status ?? null,
    lastReturnFocusTarget: focusTarget,
    lastErrorCode: errorCode.value,
  })
}

function purgePersistedForScope(): void {
  persistedConnectionStatusState.delete(storageScopeKey.value)
}

function hideEverythingOnDenial(
  code: string,
  detail: string,
  status: number | null,
  permissionsVer?: string,
  epoch?: number | null,
  ownerContactValue?: string | null,
): void {
  abortInFlight()
  purgePersistedForScope()
  payload.value = null
  detailsHidden.value = true
  rebindWarning.value = null
  errorOwnerContact.value = ownerContactValue ?? null
  errorExistingPairPreserved.value = true
  viewState.value = 'denied'
  errorCode.value = code
  errorDetail.value = detail
  errorHttpStatus.value = status
  activePermissionsVersion.value = permissionsVer ?? props.placementGate.permissionsVersion
  activePolicyEpoch.value = epoch !== undefined ? epoch : session.policyEpoch
}

function extractErrorMeta(err: unknown): {
  status: number | null
  code: string
  detail: string
  permissionsVersion?: string
  policyEpoch?: number
  ownerContact?: string | null
  existingPairPreserved?: boolean
} {
  const e = err as {
    status?: number
    statusCode?: number
    code?: string
    errorCode?: string
    message?: string
    permissions_version?: string
    permissionsVersion?: string
    policy_epoch?: number
    owner_contact?: string | null
    ownerContact?: string | null
    existing_pair_preserved?: boolean
    context?: Record<string, unknown>
  } | null
  const ctx = e?.context
  const status = typeof e?.status === 'number' ? e.status : typeof e?.statusCode === 'number' ? e.statusCode : null
  const code =
    e?.errorCode
    ?? e?.code
    ?? (status === 403 ? 'aifina.connection_status_access_denied' : status === 409 ? 'aifina.connection_pair_ambiguous' : 'aifina.connection_status_unavailable')
  const detail = e?.message ?? 'Не удалось проверить подключение.'
  const permissionsVersion =
    e?.permissions_version
    ?? e?.permissionsVersion
    ?? (typeof ctx?.permissions_version === 'string' ? ctx.permissions_version : undefined)
  const policyEpoch =
    typeof e?.policy_epoch === 'number'
      ? e.policy_epoch
      : typeof ctx?.policy_epoch === 'number'
        ? ctx.policy_epoch
        : undefined
  const ownerContactValue =
    e?.owner_contact
    ?? e?.ownerContact
    ?? (typeof ctx?.owner_contact === 'string' ? ctx.owner_contact : null)
  const existingPairPreserved =
    typeof e?.existing_pair_preserved === 'boolean'
      ? e.existing_pair_preserved
      : typeof ctx?.existing_pair_preserved === 'boolean'
        ? ctx.existing_pair_preserved
        : true
  return {
    status,
    code,
    detail,
    permissionsVersion,
    policyEpoch,
    ownerContact: ownerContactValue,
    existingPairPreserved,
  }
}

async function restoreFocusIfSaved(): Promise<void> {
  const saved = persistedConnectionStatusState.get(storageScopeKey.value)
  if (!saved || saved.admissionKey !== currentAdmissionKey.value || !saved.lastReturnFocusTarget) return
  await nextTick()
  if (saved.lastReturnFocusTarget === 'verify_outcome' && verifyOutcomeBtnRef.value) {
    focusElement(verifyOutcomeBtnRef.value)
  } else if (saved.lastReturnFocusTarget === 'refresh' && refreshBtnRef.value) {
    focusElement(refreshBtnRef.value)
  } else if (saved.lastReturnFocusTarget === 'return_parent' && returnBtnRef.value) {
    focusElement(returnBtnRef.value)
  }
}

async function loadConnectionStatus(): Promise<void> {
  ensureConnectionStatusCleanupRegistered()

  if (session.protectedViewHidden || session.isAccessExpired) {
    hideEverythingOnDenial(
      'aifina.connection_status_access_denied',
      'Сеанс скрыт или истёк. Состояние подключения очищено.',
      403,
    )
    return
  }

  const deepLinkCheck = sanitizeConnectionDeepLink(props.initialDeepLink, session.activeCompanyId)
  if (!deepLinkCheck.allowed) {
    hideEverythingOnDenial(
      deepLinkCheck.errorCode ?? 'aifina.connection_deeplink_rejected',
      deepLinkCheck.errorCode === 'aifina.connection_rebind_forbidden'
        ? 'Панель проверки подключения не позволяет перепривязку или смену организации.'
        : `Прямая ссылка отклонена (${deepLinkCheck.reason}).`,
      403,
    )
    return
  }

  const gate = gateDecision.value
  if (!gate.allowed) {
    hideEverythingOnDenial(gate.reasonCode, gate.detail, 403)
    return
  }

  // Strictly block rebind / org-change actions even when `aifina.settings.manage` is active.
  const normalizedAction = (props.requestedAction ?? CONNECTION_STATUS_ALLOWED_ACTION).trim().toLowerCase()
  if (normalizedAction !== CONNECTION_STATUS_ALLOWED_ACTION) {
    hideEverythingOnDenial(
      'aifina.connection_rebind_forbidden',
      'Панель работает только на чтение; даже право aifina.settings.manage не разрешает перепривязку.',
      403,
    )
    return
  }
  if (props.targetOrgId && props.targetOrgId.trim() !== '') {
    const boundOrg = payload.value?.pair.org_id
    if (!boundOrg || props.targetOrgId.trim() !== boundOrg) {
      rebindWarning.value = 'Смена организации из панели запрещена; действующая связь сохранена.'
      hideEverythingOnDenial(
        'aifina.connection_rebind_forbidden',
        'Смена организации из панели проверки подключения запрещена. Действующая связь сохранена.',
        403,
        props.placementGate.permissionsVersion,
        session.policyEpoch,
        payload.value?.pair.owner_contact ?? null,
      )
      return
    }
  }

  const companyId = session.activeCompanyId
  const accountId = session.activeAccountId
  const roleId = session.activeRoleId
  const policyEpoch = session.policyEpoch
  if (!companyId || !accountId || !roleId) {
    hideEverythingOnDenial('aifina.connection_status_access_denied', 'Отсутствует активная сессия организации.', 403)
    return
  }

  abortInFlight()
  const controller = new AbortController()
  abortController = controller
  const requestSeq = activeRequestSeq
  const requestAdmissionKey = currentAdmissionKey.value

  errorCode.value = null
  errorDetail.value = null
  errorHttpStatus.value = null
  errorOwnerContact.value = null
  rebindWarning.value = null
  viewState.value = 'loading'
  activePermissionsVersion.value = props.placementGate.permissionsVersion
  activePolicyEpoch.value = policyEpoch

  try {
    const response = await props.readPort.readConnectionStatus(
      {
        accountId,
        companyId,
        roleId,
        policyEpoch,
        permissionsVersion: props.placementGate.permissionsVersion,
        placementCode: CONNECTION_STATUS_PLACEMENT_CODE,
        requiredCapability: CONNECTION_STATUS_REQUIRED_CAPABILITY,
        requestedAction: CONNECTION_STATUS_ALLOWED_ACTION,
        path: CONNECTION_STATUS_READ_PATH,
      },
      controller.signal,
    )

    // Discard late response if superseded, aborted, or admission/context changed in flight (Z311).
    if (controller.signal.aborted || requestSeq !== activeRequestSeq) return
    if (
      session.protectedViewHidden
      || session.isAccessExpired
      || !gateDecision.value.allowed
      || requestAdmissionKey !== currentAdmissionKey.value
      || session.activeCompanyId !== companyId
      || session.activeRoleId !== roleId
      || session.policyEpoch !== policyEpoch
    ) {
      hideEverythingOnDenial(
        'aifina.connection_status_access_denied',
        'Ответ диагностики отброшен из-за изменения допуска во время доставки.',
        403,
      )
      return
    }

    const validation = validateConnectionStatusPayload(response, { companyId, policyEpoch })
    if (!validation.valid) {
      payload.value = null
      detailsHidden.value = true
      purgePersistedForScope()
      viewState.value = validation.status === 409 ? 'conflict' : validation.status === 403 ? 'denied' : 'error'
      errorCode.value = validation.code
      errorDetail.value = validation.detail
      errorHttpStatus.value = validation.status
      errorExistingPairPreserved.value = true
      return
    }

    payload.value = response
    detailsHidden.value = false
    activePermissionsVersion.value = response.permissions_version
    activePolicyEpoch.value = response.policy_epoch
    errorOwnerContact.value = response.pair.owner_contact
    viewState.value = 'ready'

    const saved = persistedConnectionStatusState.get(storageScopeKey.value)
    savePersistedState(saved?.admissionKey === currentAdmissionKey.value ? saved.lastReturnFocusTarget : null)
    await restoreFocusIfSaved()
  } catch (err) {
    if (controller.signal.aborted || requestSeq !== activeRequestSeq) return
    const meta = extractErrorMeta(err)
    if (meta.status === 401 || meta.status === 403) {
      hideEverythingOnDenial(
        meta.code,
        meta.detail,
        meta.status,
        meta.permissionsVersion,
        meta.policyEpoch,
        meta.ownerContact,
      )
      return
    }
    if (meta.status === 409) {
      payload.value = null
      detailsHidden.value = true
      purgePersistedForScope()
      viewState.value = 'conflict'
      errorCode.value = meta.code
      errorDetail.value = meta.detail
      errorHttpStatus.value = 409
      errorOwnerContact.value = meta.ownerContact ?? null
      errorExistingPairPreserved.value = meta.existingPairPreserved ?? true
      activePermissionsVersion.value = meta.permissionsVersion ?? props.placementGate.permissionsVersion
      return
    }
    if (meta.status === 503 || meta.status === 504) {
      // Never retain revoked or unverified details on service unavailability; preserve warning banner if already admitted.
      const prevDetails = payload.value
      payload.value = null
      detailsHidden.value = true
      if (prevDetails && gateDecision.value.allowed && !session.protectedViewHidden) {
        persistedConnectionStatusState.set(storageScopeKey.value, {
          admissionKey: currentAdmissionKey.value,
          hasPendingOutcomeWarning: prevDetails.intents.has_unfinished_intent || prevDetails.intents.has_unknown_o4,
          hasUnknownO4: prevDetails.intents.has_unknown_o4,
          pendingOperationIds: prevDetails.intents.items.map(i => i.operation_id).filter(Boolean),
          lastObservedStatus: 'unavailable',
          lastReturnFocusTarget: 'refresh',
          lastErrorCode: meta.code,
        })
      }
      viewState.value = 'unavailable'
      errorCode.value = meta.code
      errorDetail.value = meta.detail
      errorHttpStatus.value = meta.status
      errorOwnerContact.value = meta.ownerContact ?? null
      errorExistingPairPreserved.value = true
      return
    }
    payload.value = null
    detailsHidden.value = true
    purgePersistedForScope()
    viewState.value = 'error'
    errorCode.value = meta.code
    errorDetail.value = meta.detail
    errorHttpStatus.value = meta.status
    errorExistingPairPreserved.value = true
  } finally {
    if (abortController === controller) {
      abortController = null
    }
  }
}

function handleVerifyOutcome(): void {
  if (!payload.value || detailsHidden.value || !gateDecision.value.allowed) return
  savePersistedState('verify_outcome')
  props.onVerifyOutcome?.({
    companyId: payload.value.pair.company_id,
    installationId: payload.value.pair.installation_id,
    orgId: payload.value.pair.org_id,
    mappingVersion: payload.value.pair.mapping_version,
    operationIds: payload.value.intents.items.map(item => item.operation_id).filter(Boolean),
    hasUnknownO4: payload.value.intents.has_unknown_o4,
    permissionsVersion: activePermissionsVersion.value,
    returnParent: safeReturnParent.value,
  })
}

function handleReturnToSettings(): void {
  if (gateDecision.value.allowed && !detailsHidden.value) {
    savePersistedState('return_parent')
  }
  focusElement(returnBtnRef.value)
  props.onReturnToSettings?.(safeReturnParent.value, errorCode.value)
}

function handlePageShow(event: PageTransitionEvent): void {
  if (event.persisted) {
    abortInFlight()
    purgePersistedForScope()
    payload.value = null
    detailsHidden.value = true
    void loadConnectionStatus()
  }
}

watch(
  currentAdmissionKey,
  (nextKey, prevKey) => {
    if (nextKey === prevKey) return
    abortInFlight()
    const saved = persistedConnectionStatusState.get(storageScopeKey.value)
    if (saved && saved.admissionKey !== nextKey) {
      purgePersistedForScope()
    }
    // Always wipe previous details immediately on scope/admission change so no stale frame renders.
    payload.value = null
    detailsHidden.value = true
    if (session.protectedViewHidden || session.isAccessExpired || !gateDecision.value.allowed) {
      hideEverythingOnDenial(
        gateDecision.value.allowed ? 'aifina.connection_status_access_denied' : gateDecision.value.reasonCode,
        gateDecision.value.allowed ? 'Сеанс скрыт или истёк. Состояние подключения очищено.' : gateDecision.value.detail,
        403,
      )
      return
    }
    void loadConnectionStatus()
  },
)

onMounted(() => {
  ensureConnectionStatusCleanupRegistered()
  window.addEventListener('pageshow', handlePageShow)
  const saved = persistedConnectionStatusState.get(storageScopeKey.value)
  if (saved && saved.admissionKey !== currentAdmissionKey.value) {
    purgePersistedForScope()
  }
  void loadConnectionStatus()
})

onBeforeUnmount(() => {
  window.removeEventListener('pageshow', handlePageShow)
  abortInFlight()
})
</script>

<template>
  <section
    class="connection-settings-panel"
    data-testid="connection-settings-panel"
    :data-placement-code="CONNECTION_STATUS_PLACEMENT_CODE"
    :data-view-state="viewState"
    :data-details-hidden="detailsHidden ? 'true' : 'false'"
    :data-overall-status="payload?.overall_status ?? ''"
    :data-permissions-version="activePermissionsVersion"
    :data-policy-epoch="activePolicyEpoch ?? ''"
    :data-return-parent="safeReturnParent"
    data-allows-rebind="false"
    data-grants-transfer-rights="false"
    data-effects-created="0"
  >
    <FxFlex justify="space-between" align="center" gap="sm">
      <FxFlex direction="column" gap="xs">
        <FxText size="md" weight="semibold">
          Проверка подключения к бухгалтерии
        </FxText>
        <FxText size="xs" muted>
          Только диагностика без перепривязки и без прав переноса данных.
        </FxText>
      </FxFlex>

      <FxFlex gap="xs" align="center">
        <FxTag size="small" type="info" data-testid="conn-readonly-tag">
          Только чтение
        </FxTag>
        <FxTag
          v-if="viewState === 'ready' && !detailsHidden && payload"
          size="small"
          :type="overallStatusTagType"
          data-testid="conn-overall-status-tag"
        >
          {{ overallStatusLabel }}
        </FxTag>
        <FxButton
          ref="refreshBtnRef"
          secondary
          size="small"
          data-testid="conn-refresh-btn"
          :disabled="viewState === 'loading' || viewState === 'denied'"
          @click="loadConnectionStatus"
        >
          Обновить диагностику
        </FxButton>
        <FxButton
          ref="returnBtnRef"
          quaternary
          size="small"
          data-testid="conn-return-settings-btn"
          @click="handleReturnToSettings"
        >
          Вернуться в настройки
        </FxButton>
      </FxFlex>
    </FxFlex>

    <!-- Denied state: all previous status, pair, API, seat, and reconciliation details are strictly hidden -->
    <FxAlert
      v-if="viewState === 'denied'"
      type="error"
      data-testid="conn-denied"
      :data-error-code="errorCode ?? ''"
      :data-http-status="errorHttpStatus ?? ''"
    >
      <FxFlex direction="column" gap="xs">
        <FxText size="sm">
          {{ errorDetail || 'Доступ к диагностике подключения закрыт.' }}
        </FxText>
        <FxText size="xs" muted data-testid="conn-denied-meta">
          Код: {{ errorCode }} · Версия прав: {{ activePermissionsVersion }} · Эпоха: {{ activePolicyEpoch ?? '—' }} · Возврат: {{ safeReturnParent }} · Эффектов: 0
        </FxText>
        <FxText v-if="errorOwnerContact" size="xs" muted data-testid="conn-owner-contact">
          Контакт владельца: {{ errorOwnerContact }}
        </FxText>
      </FxFlex>
    </FxAlert>

    <div v-else-if="viewState === 'loading'" data-testid="conn-loading">
      <FxText size="sm" muted>Проверка подключения…</FxText>
    </div>

    <!-- 409 conflict: ambiguous / missing / unconfirmed pair -->
    <FxAlert
      v-else-if="viewState === 'conflict'"
      type="warning"
      data-testid="conn-conflict"
      :data-error-code="errorCode ?? ''"
      data-http-status="409"
    >
      <FxFlex direction="column" gap="xs">
        <FxText size="sm">
          {{ errorDetail }}
        </FxText>
        <FxText size="xs" muted data-testid="conn-conflict-meta">
          Код: {{ errorCode }} · Связь сохранена: {{ errorExistingPairPreserved ? 'да' : 'нет' }} · Версия прав: {{ activePermissionsVersion }} · Эффектов: 0
        </FxText>
        <FxText v-if="ownerContact" size="xs" data-testid="conn-owner-contact">
          Контакт владельца: {{ ownerContact }}
        </FxText>
      </FxFlex>
    </FxAlert>

    <!-- 503/504 unavailable or other errors -->
    <FxAlert
      v-else-if="viewState === 'unavailable' || viewState === 'error'"
      type="error"
      :data-testid="`conn-${viewState}`"
      :data-error-code="errorCode ?? ''"
      :data-http-status="errorHttpStatus ?? ''"
    >
      <FxFlex direction="column" gap="xs">
        <FxText size="sm">
          {{ errorDetail }}
        </FxText>
        <FxText size="xs" muted>
          Код: {{ errorCode }} · HTTP: {{ errorHttpStatus ?? '—' }} · Связь сохранена: да · Эффектов: 0
        </FxText>
        <FxText v-if="hasPendingOutcomeWarning" size="xs" data-testid="conn-persisted-o4-warning">
          Сохранено предупреждение о незавершённом намерении o4 ({{ pendingOperationIds.join(', ') || 'проверьте журнал' }}).
        </FxText>
        <FxButton
          secondary
          size="small"
          data-testid="conn-retry-btn"
          @click="loadConnectionStatus"
        >
          Повторить диагностику
        </FxButton>
      </FxFlex>
    </FxAlert>

    <!-- Ready state: shown ONLY when authorized and detailsHidden is false -->
    <div v-if="viewState === 'ready' && !detailsHidden && payload" class="conn-details" data-testid="conn-details">
      <FxAlert
        v-if="rebindWarning"
        type="warning"
        data-testid="conn-rebind-warning"
      >
        {{ rebindWarning }}
      </FxAlert>

      <FxAlert
        v-if="payload.warnings.length > 0"
        :type="payload.overall_status === 'unavailable' ? 'error' : 'warning'"
        data-testid="conn-warnings"
      >
        <FxFlex direction="column" gap="xs">
          <div
            v-for="warningCode in payload.warnings"
            :key="warningCode"
            :data-testid="`conn-warning-${warningCode}`"
          >
            <FxText size="sm">{{ formatConnectionWarning(warningCode) }}</FxText>
          </div>
          <FxText v-if="ownerContact" size="xs" data-testid="conn-owner-contact">
            Контакт владельца: {{ ownerContact }}
          </FxText>
        </FxFlex>
      </FxAlert>

      <div class="conn-grid">
        <div class="conn-card" data-testid="conn-pair-card">
          <FxText size="xs" muted>Подтверждённая пара (m3)</FxText>
          <FxText size="sm" weight="semibold">
            {{ payload.pair.org_id }}
          </FxText>
          <FxText size="xs">
            Установка: {{ payload.pair.installation_id }} · Среда: {{ payload.pair.environment }}
          </FxText>
          <FxText size="xs">
            Сопоставление: {{ payload.pair.mapping_version }} · Эпоха назначения: {{ payload.pair.assignment_epoch }} · Привязок: {{ payload.pair.binding_count }}
          </FxText>
        </div>

        <div class="conn-card" data-testid="conn-seat-card">
          <FxText size="xs" muted>Персональное место</FxText>
          <FxText size="sm" weight="semibold">
            {{ payload.seat.app_slot }} · {{ payload.seat.status }}
          </FxText>
          <FxText size="xs">
            Эпоха места: {{ payload.seat.seat_epoch }}
            <template v-if="payload.seat.pool_id"> · Пул: {{ payload.seat.pool_id }}</template>
          </FxText>
          <FxText size="xs">
            Владелец совпадает: {{ payload.seat.owner_matches === null ? '—' : payload.seat.owner_matches ? 'да' : 'нет' }} ·
            Консистентно: {{ payload.seat.consistent === null ? '—' : payload.seat.consistent ? 'да' : 'нет' }}
          </FxText>
        </div>

        <div class="conn-card" data-testid="conn-api-card">
          <FxText size="xs" muted>Состояние API</FxText>
          <FxText size="sm" weight="semibold" :data-api-status="payload.api.status">
            {{ payload.api.status === 'reachable' ? 'Доступен' : payload.api.status === 'stale' ? 'Устаревший ответ' : 'Недоступен' }}
          </FxText>
          <FxText size="xs">
            Снимок: {{ payload.api.observed_at ?? '—' }} · Возраст: {{ formatAgeSeconds(payload.api.age_seconds) }}
          </FxText>
          <FxText v-if="payload.api.error_code" size="xs">
            Ошибка API: {{ payload.api.error_code }}
          </FxText>
        </div>

        <div class="conn-card" data-testid="conn-reconciliation-card">
          <FxText size="xs" muted>Последняя сверка</FxText>
          <FxText size="sm" weight="semibold">
            {{ payload.reconciliation.status }}
          </FxText>
          <FxText size="xs">
            Локальная позиция: {{ payload.reconciliation.local_cursor_seq ?? '—' }} ·
            API позиция: {{ payload.reconciliation.api_last_position ?? '—' }} ·
            Синхронно: {{ payload.reconciliation.position_in_sync === null ? '—' : payload.reconciliation.position_in_sync ? 'да' : 'нет' }}
          </FxText>
          <FxText size="xs">
            Время: {{ payload.reconciliation.last_executed_at ?? '—' }}
          </FxText>
        </div>
      </div>

      <div
        v-if="payload.intents.has_unfinished_intent || payload.intents.has_unknown_o4"
        class="conn-intents"
        data-testid="conn-intents-section"
      >
        <FxFlex justify="space-between" align="center" gap="sm">
          <FxFlex direction="column" gap="xs">
            <FxText size="sm" weight="semibold">
              Незавершённые попытки: {{ payload.intents.unfinished_count }} · Неизвестный o4: {{ payload.intents.unknown_o4_count }}
            </FxText>
            <FxText size="xs" muted>
              Действующая связь сохранена. Перепривязка из этой панели запрещена.
            </FxText>
          </FxFlex>

          <FxButton
            ref="verifyOutcomeBtnRef"
            secondary
            size="small"
            data-testid="conn-verify-outcome-btn"
            @click="handleVerifyOutcome"
          >
            Проверить исход (q4)
          </FxButton>
        </FxFlex>

        <ul class="conn-intents-list" data-testid="conn-intents-list">
          <li
            v-for="item in payload.intents.items"
            :key="item.operation_id"
            :data-testid="`conn-intent-item-${item.operation_id}`"
          >
            <FxText size="xs">
              {{ item.operation_id }} · {{ item.delivery_state }} · q4: {{ item.q4_verified ? 'подтверждён' : 'ожидается' }} · попыток: {{ item.attempt_count }}
              <template v-if="item.cursor_seq !== null"> · курсор: {{ item.cursor_seq }}</template>
              <template v-if="item.last_error_code"> · ошибка: {{ item.last_error_code }}</template>
            </FxText>
          </li>
        </ul>
      </div>

      <div class="conn-footer" data-testid="conn-footer">
        <FxText size="xs" muted>
          Версия прав: {{ activePermissionsVersion }} · Контракт: {{ payload.contract_version }} · Перепривязка: запрещена · Права переноса: нет · Эффектов: 0
        </FxText>
      </div>
    </div>
  </section>
</template>

<style scoped>
.connection-settings-panel {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.conn-details {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.conn-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.75rem;
}

@media (max-width: 720px) {
  .conn-grid {
    grid-template-columns: 1fr;
  }
}

.conn-card,
.conn-intents {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  padding: 0.75rem;
  border: 1px solid var(--fx-border-default, #cbd5e1);
  border-radius: 0.375rem;
  background: var(--fx-surface-default, #ffffff);
}

.conn-intents-list {
  margin: 0.5rem 0 0;
  padding-left: 1.25rem;
}

.conn-footer {
  padding-top: 0.25rem;
}
</style>
