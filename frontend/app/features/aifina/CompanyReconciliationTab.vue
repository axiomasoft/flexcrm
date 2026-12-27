<script lang="ts">
import { registerProtectedViewCleanup } from '~/stores/session.store'

export const RECONCILIATION_PLACEMENT_CODE = 'aifina_company_reconciliation_tab' as const
export const RECONCILIATION_REQUIRED_CAPABILITY = 'aifina.reconciliation.read' as const
export const RECONCILIATION_SETTINGS_CAPABILITY = 'aifina.settings.manage' as const
export const RECONCILIATION_MIN_TARIFF_FEATURE = 'accounting.aifina_federation.enabled' as const
export const RECONCILIATION_REQUIRED_APP_SLOT = 'app:accounting' as const
export const RECONCILIATION_ENTITY_TYPE = 'sales.company' as const
export const RECONCILIATION_CONTRACT_VERSION = 'reconciliation.comparison.v1' as const
export const RECONCILIATION_SIGN_RULE = 'OUR_MINUS_COUNTERPARTY' as const
export const RECONCILIATION_ROLLBACK_TO = 'reports.reconciliation.v1' as const
export const RECONCILIATION_NO_COUNTERPARTY_MESSAGE = 'Нет данных для сравнения' as const

export interface ReconciliationMoney {
  readonly minor: string
  readonly currency: string
}

export interface ReconciliationSourceDescriptor {
  readonly sourceId: string
  readonly owner: string
  readonly sourceKind: 'aifina.settlement.rsbu' | 'counterparty.confirmed_act_501' | 'counterparty.confirmed_statement'
  readonly sourceVersion: string
  readonly capturedAtUtc: string
  readonly verified: boolean
  readonly pinnedWatermark?: string | null
}

export interface ReconciliationDiscrepancyRow {
  readonly rowKey: string
  readonly basisDocumentId: string
  readonly basisNumber: string
  readonly occurredOn: string
  readonly entryId: string
  readonly currency: string
  readonly ourAmount: ReconciliationMoney
  readonly counterpartyAmount: ReconciliationMoney
  readonly discrepancy: ReconciliationMoney
  readonly signRule: typeof RECONCILIATION_SIGN_RULE
  readonly basisRoute?: string | null
}

export interface ReconciliationComparisonPayload {
  readonly contractVersion: typeof RECONCILIATION_CONTRACT_VERSION
  readonly kind: 'comparison'
  readonly orgId: string
  readonly companyRef: string
  readonly partyId: string
  readonly contractId: string
  readonly bookCode: 'RSBU'
  readonly periodStart: string
  readonly periodEnd: string
  readonly timeZone: string
  readonly currency: string
  readonly signRule: typeof RECONCILIATION_SIGN_RULE
  readonly comparisonStatus: 'COMPARED_MATCHED' | 'COMPARED_WITH_DISCREPANCIES' | 'NO_COUNTERPARTY_DATA'
  readonly requiredCapability: typeof RECONCILIATION_REQUIRED_CAPABILITY
  readonly rightsVersion: string
  readonly policyEpoch: number
  readonly ourSource: ReconciliationSourceDescriptor
  readonly counterpartySource: ReconciliationSourceDescriptor | null
  readonly rows: readonly ReconciliationDiscrepancyRow[]
  readonly totals: {
    readonly ourClosing: ReconciliationMoney
    readonly counterpartyClosing: ReconciliationMoney
    readonly totalDiscrepancy: ReconciliationMoney
  } | null
  readonly displayMessage: string | null
  readonly effectsCount: 0
  readonly rollbackSupportedTo: typeof RECONCILIATION_ROLLBACK_TO
}

export interface ReconciliationGateState {
  readonly featureEnabled: boolean
  readonly placementEnabled: boolean
  readonly hasAppSeat: boolean
  readonly hasCapability: boolean
  readonly canManageSettings: boolean
  readonly permissionsVersion: string
  readonly disabledPlacementsByCompany?: Readonly<Record<string, readonly string[]>>
  readonly f1ReadOnlyProfile?: boolean
}

export interface ReconciliationReadRequest {
  readonly companyRef: string
  readonly accountId: string
  readonly companyId: string
  readonly roleId: string
  readonly policyEpoch: number | null
  readonly permissionsVersion: string
  readonly periodStart: string
  readonly periodEnd: string
  readonly timeZone: string
  readonly currency: string
  readonly placementCode: typeof RECONCILIATION_PLACEMENT_CODE
  readonly requiredCapability: typeof RECONCILIATION_REQUIRED_CAPABILITY
}

export interface ReconciliationReadPort {
  readComparison(
    request: ReconciliationReadRequest,
    signal: AbortSignal,
  ): Promise<ReconciliationComparisonPayload>
}

export interface ReconciliationPeriodOption {
  readonly id: string
  readonly label: string
  readonly periodStart: string
  readonly periodEnd: string
  readonly timeZone: string
}

export interface PersistedReconciliationViewState {
  readonly admissionKey: string
  readonly periodStart: string
  readonly periodEnd: string
  readonly timeZone: string
  readonly currency: string
  readonly selectedRowKey: string | null
  readonly selectedBasisDocumentId: string | null
  readonly shouldRestoreFocusToRow: boolean
}

const DEFAULT_PERIOD_OPTIONS: readonly ReconciliationPeriodOption[] = Object.freeze([
  { id: '2026-11', label: 'Ноябрь 2026', periodStart: '2026-11-01', periodEnd: '2026-11-30', timeZone: 'Europe/Moscow' },
  { id: '2026-12', label: 'Декабрь 2026', periodStart: '2026-12-01', periodEnd: '2026-12-31', timeZone: 'Europe/Moscow' },
])

/**
 * State stored OUTSIDE the component tree so layout resize, panel unmount, or navigation to basis `b`
 * and Back preserves period/position ONLY while the exact admission key matches (`Z307`, `Z311`).
 */
const persistedReconciliationState = new Map<string, PersistedReconciliationViewState>()
let reconciliationCleanupRegistered = false

export function clearCompanyReconciliationState(): void {
  persistedReconciliationState.clear()
}

function ensureReconciliationCleanupRegistered(): void {
  if (reconciliationCleanupRegistered) return
  reconciliationCleanupRegistered = true
  registerProtectedViewCleanup(() => {
    clearCompanyReconciliationState()
  })
}

export function formatReconciliationMinor(minor: string | null | undefined, currency: string | null | undefined): string {
  if (!minor || !currency || !/^-?(0|[1-9][0-9]*)$/.test(minor) || !/^[A-Z]{3}$/.test(currency)) {
    return '—'
  }
  const value = BigInt(minor)
  const sign = value < 0n ? '−' : ''
  const abs = value < 0n ? -value : value
  const whole = abs / 100n
  const frac = (abs % 100n).toString().padStart(2, '0')
  return `${sign}${whole.toString()}.${frac} ${currency}`
}

export function formatReconciliationDiffMinor(minor: string | null | undefined, currency: string | null | undefined): string {
  if (!minor || !currency || !/^-?(0|[1-9][0-9]*)$/.test(minor) || !/^[A-Z]{3}$/.test(currency)) {
    return '—'
  }
  const value = BigInt(minor)
  const sign = value > 0n ? '+' : value < 0n ? '−' : ''
  const abs = value < 0n ? -value : value
  const whole = abs / 100n
  const frac = (abs % 100n).toString().padStart(2, '0')
  return `${sign}${whole.toString()}.${frac} ${currency} (${value.toString()} коп.)`
}

export function sanitizeReconciliationBasisRoute(rawRoute: string | null | undefined): string | null {
  if (!rawRoute) return null
  const trimmed = rawRoute.trim()
  if (!trimmed.startsWith('/') || trimmed.startsWith('//') || /^[a-z][a-z0-9+.-]*:/i.test(trimmed)) {
    return null
  }
  if (trimmed.includes('..') || /%2e|%2f|%5c/i.test(trimmed)) {
    return null
  }
  const qIndex = trimmed.indexOf('?')
  if (qIndex >= 0) {
    const params = new URLSearchParams(trimmed.slice(qIndex + 1))
    for (const forbidden of ['token', 'ticket', 'assertion', 'session_id', 'sid']) {
      if (params.has(forbidden)) return null
    }
  }
  return trimmed
}

export function sanitizeReconciliationDeepLink(
  rawUrl: string | null | undefined,
  expectedCompanyId: string | null,
): { readonly allowed: boolean; readonly reason: string | null } {
  if (!rawUrl) return { allowed: true, reason: null }
  const safe = sanitizeReconciliationBasisRoute(rawUrl)
  if (!safe) return { allowed: false, reason: 'unsafe_link' }
  const qIndex = safe.indexOf('?')
  if (qIndex >= 0) {
    const params = new URLSearchParams(safe.slice(qIndex + 1))
    const companyParam = params.get('company')
    if (companyParam && expectedCompanyId && companyParam !== expectedCompanyId) {
      return { allowed: false, reason: 'company_mismatch' }
    }
  }
  return { allowed: true, reason: null }
}

export function evaluateReconciliationGate(
  gate: ReconciliationGateState,
  companyId: string | null,
  companyRef?: string | null,
): { allowed: true } | { allowed: false; reasonCode: string; detail: string } {
  if (gate.f1ReadOnlyProfile === true) {
    return {
      allowed: false,
      reasonCode: 'aifina.placement_closed_in_f1',
      detail: 'Вкладка сверки закрыта в профиле F1 только для чтения.',
    }
  }
  if (!gate.featureEnabled) {
    return {
      allowed: false,
      reasonCode: 'entitlements.tariff_feature_disabled',
      detail: `Функция тарифа "${RECONCILIATION_MIN_TARIFF_FEATURE}" отключена.`,
    }
  }
  if (!gate.hasAppSeat) {
    return {
      allowed: false,
      reasonCode: 'entitlements.app_seat_required',
      detail: `Требуется персональное место "${RECONCILIATION_REQUIRED_APP_SLOT}".`,
    }
  }
  if (!gate.hasCapability) {
    return {
      allowed: false,
      reasonCode: 'aifina.reconciliation_access_denied',
      detail: `У активной роли нет права "${RECONCILIATION_REQUIRED_CAPABILITY}".`,
    }
  }
  const disabledForCompany = companyId ? gate.disabledPlacementsByCompany?.[companyId] ?? [] : []
  if (!gate.placementEnabled || disabledForCompany.includes(RECONCILIATION_PLACEMENT_CODE)) {
    return {
      allowed: false,
      reasonCode: 'vertical_host.placement_disabled',
      detail: `Размещение "${RECONCILIATION_PLACEMENT_CODE}" отключено для текущей компании.`,
    }
  }
  if (!companyId) {
    return {
      allowed: false,
      reasonCode: 'aifina.reconciliation_access_denied',
      detail: 'Требуется выбранная организация.',
    }
  }
  if (companyRef) {
    const normalized = companyRef.startsWith('urn:flex:entity:') ? companyRef.slice('urn:flex:entity:'.length) : companyRef
    if (normalized !== `${RECONCILIATION_ENTITY_TYPE}:${companyId}`) {
      return {
        allowed: false,
        reasonCode: 'aifina.reconciliation_access_denied',
        detail: 'Запрошенная компания не совпадает с активной организацией сессии.',
      }
    }
  }
  return { allowed: true }
}

function validateComparisonPayload(
  payload: ReconciliationComparisonPayload,
  expected: {
    companyId: string
    periodStart: string
    periodEnd: string
    timeZone: string
    currency: string
  },
): { valid: true } | { valid: false; code: string; detail: string } {
  if (
    payload.contractVersion !== RECONCILIATION_CONTRACT_VERSION
    || payload.kind !== 'comparison'
    || payload.requiredCapability !== RECONCILIATION_REQUIRED_CAPABILITY
    || payload.signRule !== RECONCILIATION_SIGN_RULE
    || payload.effectsCount !== 0
    || payload.rollbackSupportedTo !== RECONCILIATION_ROLLBACK_TO
  ) {
    return { valid: false, code: 'aifina.reconciliation_contract_invalid', detail: 'Ответ не соответствует договору reconciliation.comparison.v1.' }
  }
  if (
    payload.companyRef !== expected.companyId
    || payload.periodStart !== expected.periodStart
    || payload.periodEnd !== expected.periodEnd
    || payload.timeZone !== expected.timeZone
  ) {
    return { valid: false, code: 'aifina.reconciliation_scope_mismatch', detail: 'Период или компания ответа не совпадают с текущим запросом.' }
  }
  if (payload.currency !== expected.currency) {
    return { valid: false, code: 'aifina.reconciliation_currency_mismatch', detail: 'Валюта ответа не совпадает с выбранной валютой.' }
  }
  if (payload.comparisonStatus === 'NO_COUNTERPARTY_DATA') {
    if (payload.counterpartySource !== null || payload.rows.length !== 0 || payload.totals !== null) {
      return { valid: false, code: 'aifina.reconciliation_contract_invalid', detail: 'При отсутствии встречной стороны запрещено подставлять строки или нули.' }
    }
    return { valid: true }
  }
  if (!payload.counterpartySource || !payload.totals) {
    return { valid: false, code: 'aifina.reconciliation_contract_invalid', detail: 'Отсутствуют подтверждённый встречный источник или итоги.' }
  }
  for (const row of payload.rows) {
    if (
      row.currency !== expected.currency
      || row.signRule !== RECONCILIATION_SIGN_RULE
      || row.ourAmount.currency !== expected.currency
      || row.counterpartyAmount.currency !== expected.currency
      || row.discrepancy.currency !== expected.currency
    ) {
      return { valid: false, code: 'aifina.reconciliation_currency_mismatch', detail: 'Смешение валют или неверное правило знака в строке сверки.' }
    }
    const diff = BigInt(row.ourAmount.minor) - BigInt(row.counterpartyAmount.minor)
    if (diff.toString() !== row.discrepancy.minor) {
      return { valid: false, code: 'aifina.reconciliation_contract_invalid', detail: 'Неверный знак расхождения в строке сверки (ожидалось OUR_MINUS_COUNTERPARTY).' }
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
    companyTitle?: string
    companyRef: string
    placementGate: ReconciliationGateState
    readPort: ReconciliationReadPort
    periodOptions?: readonly ReconciliationPeriodOption[]
    defaultPeriodId?: string
    currency?: string
    instanceKey?: string
    initialDeepLink?: string | null
    onOpenBasisDocument?: (row: ReconciliationDiscrepancyRow, safeRoute: string | null) => void
    onOpenSettings?: (companyRef: string, safeSettingsRoute: string) => void
    onReturnToCompany?: (companyRef: string, reasonCode: string | null) => void
  }>(),
  {
    companyTitle: 'Компания',
    periodOptions: () => DEFAULT_PERIOD_OPTIONS,
    defaultPeriodId: '2026-12',
    currency: 'RUB',
    instanceKey: 'default',
    initialDeepLink: null,
    onOpenBasisDocument: undefined,
    onOpenSettings: undefined,
    onReturnToCompany: undefined,
  },
)

const session = useSessionStore()

type ViewState = 'idle' | 'loading' | 'ready' | 'no_counterparty' | 'pair_missing' | 'denied' | 'not_found' | 'unavailable' | 'error'

const viewState = shallowRef<ViewState>('idle')
const payload = shallowRef<ReconciliationComparisonPayload | null>(null)
const selectedRowKey = ref<string | null>(null)
const errorCode = shallowRef<string | null>(null)
const errorDetail = shallowRef<string | null>(null)
const errorHttpStatus = shallowRef<number | null>(null)
const periodHidden = ref<boolean>(false)
const rowsHidden = ref<boolean>(true)
const activePermissionsVersion = ref<string>(props.placementGate.permissionsVersion)
const activePolicyEpoch = ref<number | null>(session.policyEpoch)
const basisWarning = shallowRef<string | null>(null)
const returnToCompanyBtnRef = ref<HTMLElement | { $el?: HTMLElement } | null>(null)
const rowButtonRefs = new Map<string, HTMLButtonElement>()

let abortController: AbortController | null = null
let activeRequestSeq = 0

function resolveDefaultPeriod(): ReconciliationPeriodOption {
  return (
    props.periodOptions.find(p => p.id === props.defaultPeriodId)
    ?? props.periodOptions[props.periodOptions.length - 1]
    ?? DEFAULT_PERIOD_OPTIONS[1]!
  )
}

const currentPeriod = ref<ReconciliationPeriodOption>(resolveDefaultPeriod())

const storageScopeKey = computed(() => {
  return [
    props.instanceKey,
    session.activeAccountId ?? 'no-acc',
    session.activeCompanyId ?? 'no-co',
    props.companyRef,
  ].join('|')
})

const isPlacementDisabledForActiveCompany = computed(() => {
  const companyId = session.activeCompanyId
  if (!companyId) return false
  const disabledForCompany = props.placementGate.disabledPlacementsByCompany?.[companyId] ?? []
  return disabledForCompany.includes(RECONCILIATION_PLACEMENT_CODE)
})

const currentAdmissionKey = computed(() => {
  return [
    session.activeAccountId ?? 'no-acc',
    session.activeCompanyId ?? 'no-co',
    props.companyRef,
    props.initialDeepLink ?? 'no-link',
    session.activeRoleId ?? 'no-role',
    String(session.policyEpoch ?? 'no-epoch'),
    props.placementGate.permissionsVersion,
    props.placementGate.featureEnabled ? 'f1' : 'f0',
    props.placementGate.placementEnabled ? 'p1' : 'p0',
    isPlacementDisabledForActiveCompany.value ? 'dp1' : 'dp0',
    props.placementGate.hasAppSeat ? 's1' : 's0',
    props.placementGate.hasCapability ? 'c1' : 'c0',
    props.placementGate.f1ReadOnlyProfile ? 'ro1' : 'ro0',
  ].join('|')
})

const gateDecision = computed(() => evaluateReconciliationGate(props.placementGate, session.activeCompanyId, props.companyRef))

const selectedRow = computed<ReconciliationDiscrepancyRow | null>(() => {
  if (!payload.value || !selectedRowKey.value || rowsHidden.value) return null
  return payload.value.rows.find(r => r.rowKey === selectedRowKey.value) ?? null
})

const selectedRowSafeRoute = computed<string | null>(() => {
  return sanitizeReconciliationBasisRoute(selectedRow.value?.basisRoute ?? null)
})

const safeSettingsRoute = computed<string>(() => {
  const companyId = session.activeCompanyId ?? ''
  return `/settings/accounting?company=${encodeURIComponent(companyId)}`
})

function setRowButtonRef(rowKey: string, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    rowButtonRefs.set(rowKey, el)
  } else {
    rowButtonRefs.delete(rowKey)
  }
}

function abortInFlight(): void {
  activeRequestSeq += 1
  if (abortController) {
    abortController.abort()
    abortController = null
  }
}

function savePersistedState(shouldRestoreFocusToRow: boolean): void {
  if (!gateDecision.value.allowed || periodHidden.value) return
  persistedReconciliationState.set(storageScopeKey.value, {
    admissionKey: currentAdmissionKey.value,
    periodStart: currentPeriod.value.periodStart,
    periodEnd: currentPeriod.value.periodEnd,
    timeZone: currentPeriod.value.timeZone,
    currency: props.currency,
    selectedRowKey: selectedRowKey.value,
    selectedBasisDocumentId: selectedRow.value?.basisDocumentId ?? null,
    shouldRestoreFocusToRow,
  })
}

function purgePersistedForScope(): void {
  persistedReconciliationState.delete(storageScopeKey.value)
}

function hideEverythingOnDenial(code: string, detail: string, status: number | null, permissionsVer?: string, epoch?: number | null): void {
  abortInFlight()
  purgePersistedForScope()
  payload.value = null
  selectedRowKey.value = null
  periodHidden.value = true
  rowsHidden.value = true
  basisWarning.value = null
  viewState.value = 'denied'
  errorCode.value = code
  errorDetail.value = detail
  errorHttpStatus.value = status
  activePermissionsVersion.value = permissionsVer ?? props.placementGate.permissionsVersion
  activePolicyEpoch.value = epoch !== undefined ? epoch : session.policyEpoch
}

function restorePersistedIfAdmitted(): boolean {
  const saved = persistedReconciliationState.get(storageScopeKey.value)
  if (!saved) return false
  if (saved.admissionKey !== currentAdmissionKey.value) {
    purgePersistedForScope()
    return false
  }
  const matchedPeriod = props.periodOptions.find(
    p => p.periodStart === saved.periodStart && p.periodEnd === saved.periodEnd && p.timeZone === saved.timeZone,
  )
  if (matchedPeriod) {
    currentPeriod.value = matchedPeriod
  }
  selectedRowKey.value = saved.selectedRowKey
  return saved.shouldRestoreFocusToRow
}

function focusElement(target: HTMLElement | { $el?: HTMLElement } | null | undefined): void {
  const el = target instanceof HTMLElement ? target : target?.$el
  el?.focus()
}

function selectRow(row: ReconciliationDiscrepancyRow): void {
  if (viewState.value !== 'ready' || rowsHidden.value || !gateDecision.value.allowed) return
  selectedRowKey.value = row.rowKey
  basisWarning.value = null
  savePersistedState(false)
}

function handleRowKeydown(event: KeyboardEvent, index: number, row: ReconciliationDiscrepancyRow): void {
  const rows = payload.value?.rows ?? []
  if (event.key === 'Enter' || event.key === ' ') {
    event.preventDefault()
    selectRow(row)
    return
  }
  if (event.key === 'ArrowDown' && index < rows.length - 1) {
    event.preventDefault()
    const next = rows[index + 1]
    if (next) rowButtonRefs.get(next.rowKey)?.focus()
    return
  }
  if (event.key === 'ArrowUp' && index > 0) {
    event.preventDefault()
    const prev = rows[index - 1]
    if (prev) rowButtonRefs.get(prev.rowKey)?.focus()
  }
}

function openSelectedBasisDocument(): void {
  const row = selectedRow.value
  if (!row || !gateDecision.value.allowed || rowsHidden.value) return
  if (row.basisRoute && !selectedRowSafeRoute.value) {
    basisWarning.value = 'Небезопасная ссылка основания отклонена.'
    return
  }
  savePersistedState(true)
  props.onOpenBasisDocument?.(row, selectedRowSafeRoute.value)
}

function openPairSettings(): void {
  if (!props.placementGate.canManageSettings) return
  props.onOpenSettings?.(props.companyRef, safeSettingsRoute.value)
}

function returnToCompany(): void {
  focusElement(returnToCompanyBtnRef.value)
  props.onReturnToCompany?.(props.companyRef, errorCode.value)
}

async function restoreFocusToSavedRowIfRequested(): Promise<void> {
  const saved = persistedReconciliationState.get(storageScopeKey.value)
  if (!saved || saved.admissionKey !== currentAdmissionKey.value || !saved.shouldRestoreFocusToRow || !saved.selectedRowKey) {
    return
  }
  await nextTick()
  const btn = rowButtonRefs.get(saved.selectedRowKey)
  if (btn) {
    btn.focus()
    savePersistedState(false)
  }
}

function extractErrorMeta(err: unknown): { status: number | null; code: string; detail: string; permissionsVersion?: string } {
  const e = err as {
    status?: number
    statusCode?: number
    code?: string
    errorCode?: string
    message?: string
    permissionsVersion?: string
    rightsVersion?: string
  } | null
  const status = typeof e?.status === 'number' ? e.status : typeof e?.statusCode === 'number' ? e.statusCode : null
  const code = e?.errorCode ?? e?.code ?? (status === 403 ? 'aifina.reconciliation_access_denied' : status === 409 ? 'aifina.reconciliation_pair_link_missing' : status === 404 ? 'aifina.reconciliation_not_found' : 'aifina.reconciliation_unavailable')
  const detail = e?.message ?? 'Не удалось загрузить сверку.'
  const permissionsVersion = e?.permissionsVersion ?? e?.rightsVersion
  return { status, code, detail, permissionsVersion }
}

async function loadReconciliation(resetSelection = false): Promise<void> {
  ensureReconciliationCleanupRegistered()

  const deepLinkCheck = sanitizeReconciliationDeepLink(props.initialDeepLink, session.activeCompanyId)
  if (!deepLinkCheck.allowed) {
    hideEverythingOnDenial(
      'aifina.reconciliation_deeplink_rejected',
      `Прямая ссылка отклонена (${deepLinkCheck.reason}).`,
      403,
    )
    return
  }

  const gate = gateDecision.value
  if (!gate.allowed) {
    hideEverythingOnDenial(gate.reasonCode, gate.detail, 403)
    return
  }

  const companyId = session.activeCompanyId
  const accountId = session.activeAccountId
  const roleId = session.activeRoleId
  const policyEpoch = session.policyEpoch
  if (!companyId || !accountId || !roleId) {
    hideEverythingOnDenial('aifina.reconciliation_access_denied', 'Отсутствует активная сессия организации.', 403)
    return
  }

  if (resetSelection) {
    selectedRowKey.value = null
  }

  abortInFlight()
  const controller = new AbortController()
  abortController = controller
  const requestSeq = activeRequestSeq
  const requestAdmissionKey = currentAdmissionKey.value
  const requestPeriod = currentPeriod.value

  periodHidden.value = false
  rowsHidden.value = true
  errorCode.value = null
  errorDetail.value = null
  errorHttpStatus.value = null
  basisWarning.value = null
  viewState.value = 'loading'
  activePermissionsVersion.value = props.placementGate.permissionsVersion
  activePolicyEpoch.value = policyEpoch

  try {
    const response = await props.readPort.readComparison(
      {
        companyRef: props.companyRef,
        accountId,
        companyId,
        roleId,
        policyEpoch,
        permissionsVersion: props.placementGate.permissionsVersion,
        periodStart: requestPeriod.periodStart,
        periodEnd: requestPeriod.periodEnd,
        timeZone: requestPeriod.timeZone,
        currency: props.currency,
        placementCode: RECONCILIATION_PLACEMENT_CODE,
        requiredCapability: RECONCILIATION_REQUIRED_CAPABILITY,
      },
      controller.signal,
    )

    // Discard late response if superseded, aborted, or admission/context changed while in flight (Z311).
    if (controller.signal.aborted || requestSeq !== activeRequestSeq) return
    if (
      !gateDecision.value.allowed
      || requestAdmissionKey !== currentAdmissionKey.value
      || session.activeCompanyId !== companyId
      || session.activeRoleId !== roleId
      || session.policyEpoch !== policyEpoch
    ) {
      hideEverythingOnDenial(
        'aifina.reconciliation_access_denied',
        'Ответ сверки отброшен из-за изменения допуска во время доставки.',
        403,
      )
      return
    }

    const validation = validateComparisonPayload(response, {
      companyId,
      periodStart: requestPeriod.periodStart,
      periodEnd: requestPeriod.periodEnd,
      timeZone: requestPeriod.timeZone,
      currency: props.currency,
    })
    if (!validation.valid) {
      payload.value = null
      selectedRowKey.value = null
      rowsHidden.value = true
      viewState.value = 'error'
      errorCode.value = validation.code
      errorDetail.value = validation.detail
      errorHttpStatus.value = 422
      return
    }

    payload.value = response
    activePermissionsVersion.value = response.rightsVersion
    activePolicyEpoch.value = response.policyEpoch

    if (response.comparisonStatus === 'NO_COUNTERPARTY_DATA') {
      selectedRowKey.value = null
      rowsHidden.value = true
      viewState.value = 'no_counterparty'
      savePersistedState(false)
      return
    }

    rowsHidden.value = false
    viewState.value = 'ready'

    // Never auto-substitute a disappeared row with another row!
    if (selectedRowKey.value && !response.rows.some(r => r.rowKey === selectedRowKey.value)) {
      selectedRowKey.value = null
    }

    savePersistedState(persistedReconciliationState.get(storageScopeKey.value)?.shouldRestoreFocusToRow ?? false)
    await restoreFocusToSavedRowIfRequested()
  } catch (err) {
    if (controller.signal.aborted || requestSeq !== activeRequestSeq) return
    const meta = extractErrorMeta(err)
    if (meta.status === 403 || meta.status === 401) {
      hideEverythingOnDenial(meta.code, meta.detail, meta.status, meta.permissionsVersion)
      return
    }
    if (meta.status === 409) {
      purgePersistedForScope()
      payload.value = null
      selectedRowKey.value = null
      periodHidden.value = false
      rowsHidden.value = true
      viewState.value = 'pair_missing'
      errorCode.value = meta.code
      errorDetail.value = meta.detail
      errorHttpStatus.value = 409
      activePermissionsVersion.value = meta.permissionsVersion ?? props.placementGate.permissionsVersion
      return
    }
    if (meta.status === 404) {
      purgePersistedForScope()
      payload.value = null
      selectedRowKey.value = null
      rowsHidden.value = true
      viewState.value = 'not_found'
      errorCode.value = meta.code
      errorDetail.value = meta.detail
      errorHttpStatus.value = 404
      return
    }
    if (meta.status === 503 || meta.status === 504) {
      payload.value = null
      selectedRowKey.value = null
      rowsHidden.value = true
      viewState.value = 'unavailable'
      errorCode.value = meta.code
      errorDetail.value = meta.detail
      errorHttpStatus.value = meta.status
      return
    }
    payload.value = null
    selectedRowKey.value = null
    rowsHidden.value = true
    viewState.value = 'error'
    errorCode.value = meta.code
    errorDetail.value = meta.detail
    errorHttpStatus.value = meta.status
  } finally {
    if (abortController === controller) {
      abortController = null
    }
  }
}

function handlePeriodChange(event: Event): void {
  const select = event.target as HTMLSelectElement
  const next = props.periodOptions.find(p => p.id === select.value)
  if (!next) return
  currentPeriod.value = next
  selectedRowKey.value = null
  void loadReconciliation(true)
}

function handlePageShow(event: PageTransitionEvent): void {
  if (event.persisted) {
    abortInFlight()
    purgePersistedForScope()
    void loadReconciliation(true)
  }
}

watch(
  currentAdmissionKey,
  (nextKey, prevKey) => {
    if (nextKey === prevKey) return
    abortInFlight()
    const saved = persistedReconciliationState.get(storageScopeKey.value)
    if (saved && saved.admissionKey !== nextKey) {
      purgePersistedForScope()
    }
    if (!gateDecision.value.allowed) {
      hideEverythingOnDenial(
        gateDecision.value.reasonCode,
        gateDecision.value.detail,
        403,
      )
      return
    }
    // On fresh re-admission after revocation, reload the selected placement cleanly (period starts fresh).
    selectedRowKey.value = null
    void loadReconciliation(true)
  },
)

onMounted(() => {
  ensureReconciliationCleanupRegistered()
  window.addEventListener('pageshow', handlePageShow)
  restorePersistedIfAdmitted()
  void loadReconciliation(false)
})

onBeforeUnmount(() => {
  window.removeEventListener('pageshow', handlePageShow)
  abortInFlight()
})
</script>

<template>
  <section
    class="company-reconciliation-tab"
    data-testid="company-reconciliation-tab"
    :data-placement-code="RECONCILIATION_PLACEMENT_CODE"
    :data-view-state="viewState"
    :data-period-hidden="periodHidden ? 'true' : 'false'"
    :data-rows-hidden="rowsHidden ? 'true' : 'false'"
    :data-permissions-version="activePermissionsVersion"
    :data-policy-epoch="activePolicyEpoch ?? ''"
    :data-return-ref="companyRef"
    data-effects-created="0"
  >
    <FxFlex justify="space-between" align="center" gap="sm">
      <FxFlex direction="column" gap="xs">
        <FxText size="md" weight="semibold">
          Сверка расчётов · {{ companyTitle }}
        </FxText>
        <FxText v-if="!periodHidden" size="xs" muted data-testid="recon-period-label">
          Период: {{ currentPeriod.label }} ({{ currentPeriod.periodStart }} — {{ currentPeriod.periodEnd }}, {{ currentPeriod.timeZone }}) · {{ currency }}
        </FxText>
      </FxFlex>

      <FxFlex gap="xs" align="center">
        <FxTag size="small" type="info" data-testid="recon-readonly-tag">
          Только чтение
        </FxTag>
        <FxButton
          ref="returnToCompanyBtnRef"
          quaternary
          size="small"
          data-testid="recon-return-company"
          @click="returnToCompany"
        >
          Вернуться к компании
        </FxButton>
      </FxFlex>
    </FxFlex>

    <!-- Denied state: period and rows strictly hidden, rights version, return path, and 0 effects recorded -->
    <FxAlert
      v-if="viewState === 'denied'"
      type="error"
      data-testid="recon-denied"
      :data-error-code="errorCode ?? ''"
      :data-http-status="errorHttpStatus ?? ''"
    >
      <FxFlex direction="column" gap="xs">
        <FxText size="sm">
          {{ errorDetail || 'Доступ к сверке расчётов закрыт.' }}
        </FxText>
        <FxText size="xs" muted data-testid="recon-denied-meta">
          Код: {{ errorCode }} · Версия прав: {{ activePermissionsVersion }} · Эпоха: {{ activePolicyEpoch ?? '—' }} · Эффектов: 0
        </FxText>
      </FxFlex>
    </FxAlert>

    <!-- Active controls (hidden completely when periodHidden is true) -->
    <FxFlex v-if="!periodHidden" justify="space-between" align="center" gap="sm" data-testid="recon-controls">
      <label class="recon-period-select-label">
        <FxText size="sm">Период</FxText>
        <select
          class="recon-period-select"
          data-testid="recon-period-select"
          :value="currentPeriod.id"
          @change="handlePeriodChange"
        >
          <option v-for="option in periodOptions" :key="option.id" :value="option.id">
            {{ option.label }}
          </option>
        </select>
      </label>

      <FxButton
        secondary
        size="small"
        data-testid="recon-refresh-btn"
        :disabled="viewState === 'loading'"
        @click="loadReconciliation(false)"
      >
        Обновить
      </FxButton>
    </FxFlex>

    <div v-if="viewState === 'loading'" data-testid="recon-loading">
      <FxText size="sm" muted>Загрузка сверки…</FxText>
    </div>

    <!-- 409 pair link missing: offer settings by right or contact admin -->
    <FxAlert
      v-else-if="viewState === 'pair_missing'"
      type="warning"
      data-testid="recon-pair-missing"
      :data-error-code="errorCode ?? ''"
      data-http-status="409"
    >
      <FxFlex direction="column" gap="xs">
        <FxText size="sm">
          {{ errorDetail || 'Связь сторон сверки отсутствует или неоднозначна. Строки скрыты.' }}
        </FxText>
        <FxFlex gap="xs" align="center">
          <FxButton
            v-if="placementGate.canManageSettings"
            secondary
            size="small"
            data-testid="recon-setup-pair-btn"
            @click="openPairSettings"
          >
            Настроить связь сторон
          </FxButton>
          <FxText v-else size="sm" data-testid="recon-contact-admin">
            Обратитесь к администратору для настройки связи сторон.
          </FxText>
        </FxFlex>
        <FxText size="xs" muted>
          После восстановления пары заново выберите период. Эффектов: 0.
        </FxText>
      </FxFlex>
    </FxAlert>

    <!-- NO_COUNTERPARTY_DATA: explicit message without fabricated zeros -->
    <FxAlert
      v-else-if="viewState === 'no_counterparty'"
      type="info"
      data-testid="recon-no-counterparty"
    >
      <FxText size="sm">
        {{ payload?.displayMessage || RECONCILIATION_NO_COUNTERPARTY_MESSAGE }}
      </FxText>
    </FxAlert>

    <!-- 404 / 503 / contract errors -->
    <FxAlert
      v-else-if="viewState === 'not_found' || viewState === 'unavailable' || viewState === 'error'"
      type="error"
      :data-testid="`recon-${viewState}`"
      :data-error-code="errorCode ?? ''"
      :data-http-status="errorHttpStatus ?? ''"
    >
      <FxFlex direction="column" gap="xs">
        <FxText size="sm">
          {{ errorDetail }}
        </FxText>
        <FxText size="xs" muted>
          Код: {{ errorCode }} · HTTP: {{ errorHttpStatus ?? '—' }} · Эффектов: 0
        </FxText>
        <FxButton
          secondary
          size="small"
          data-testid="recon-retry-btn"
          @click="loadReconciliation(false)"
        >
          Повторить чтение
        </FxButton>
      </FxFlex>
    </FxAlert>

    <!-- Compared rows (shown ONLY when ready and rowsHidden is false) -->
    <div v-if="viewState === 'ready' && !rowsHidden && payload" data-testid="recon-results">
      <div class="recon-sources" data-testid="recon-sources">
        <FxText size="xs" muted>
          Наш источник: {{ payload.ourSource.sourceId }} ({{ payload.ourSource.sourceVersion }}) ·
          Встречный источник: {{ payload.counterpartySource?.sourceId }} ({{ payload.counterpartySource?.sourceVersion }}) ·
          Правило знака: {{ payload.signRule }}
        </FxText>
      </div>

      <div role="list" class="recon-rows" data-testid="recon-rows">
        <button
          v-for="(row, index) in payload.rows"
          :key="row.rowKey"
          :ref="(el) => setRowButtonRef(row.rowKey, el)"
          type="button"
          class="recon-row-btn"
          :class="{ 'is-selected': selectedRowKey === row.rowKey }"
          :data-testid="`recon-row-btn-${row.basisNumber}`"
          :data-row-key="row.rowKey"
          :aria-pressed="selectedRowKey === row.rowKey ? 'true' : 'false'"
          @click="selectRow(row)"
          @keydown="handleRowKeydown($event, index, row)"
        >
          <span class="recon-row-basis">Основание №{{ row.basisNumber }} ({{ row.occurredOn }})</span>
          <span class="recon-row-our">Мы: {{ formatReconciliationMinor(row.ourAmount.minor, row.currency) }}</span>
          <span class="recon-row-cp">Контрагент: {{ formatReconciliationMinor(row.counterpartyAmount.minor, row.currency) }}</span>
          <span class="recon-row-diff" :data-testid="`recon-row-diff-${row.basisNumber}`">
            Разница: {{ formatReconciliationDiffMinor(row.discrepancy.minor, row.currency) }}
          </span>
        </button>
      </div>

      <div v-if="payload.totals" class="recon-totals" data-testid="recon-totals">
        <FxText size="sm">
          Итого: мы {{ formatReconciliationMinor(payload.totals.ourClosing.minor, payload.currency) }},
          контрагент {{ formatReconciliationMinor(payload.totals.counterpartyClosing.minor, payload.currency) }},
          расхождение {{ formatReconciliationDiffMinor(payload.totals.totalDiscrepancy.minor, payload.currency) }}
        </FxText>
      </div>

      <div v-if="selectedRow" class="recon-detail" data-testid="recon-selected-detail">
        <FxText size="sm" weight="semibold">
          Выбрано основание №{{ selectedRow.basisNumber }} ({{ selectedRow.basisDocumentId }})
        </FxText>
        <FxText size="sm">
          Период: {{ payload.periodStart }} — {{ payload.periodEnd }} ({{ payload.timeZone }}) ·
          Наши данные: {{ formatReconciliationMinor(selectedRow.ourAmount.minor, selectedRow.currency) }} ·
          Встречные данные: {{ formatReconciliationMinor(selectedRow.counterpartyAmount.minor, selectedRow.currency) }} ·
          Разница: {{ formatReconciliationDiffMinor(selectedRow.discrepancy.minor, selectedRow.currency) }}
        </FxText>
        <FxAlert v-if="basisWarning" type="warning" data-testid="recon-basis-warning">
          {{ basisWarning }}
        </FxAlert>
        <FxButton
          type="primary"
          size="small"
          data-testid="recon-open-basis-btn"
          @click="openSelectedBasisDocument"
        >
          Открыть основание
        </FxButton>
      </div>
    </div>
  </section>
</template>

<style scoped>
.company-reconciliation-tab {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}

.recon-period-select-label {
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
}

.recon-period-select {
  padding: 0.25rem 0.5rem;
  border: 1px solid var(--fx-border-default, #cbd5e1);
  border-radius: 0.375rem;
  background: var(--fx-surface-default, #ffffff);
  color: inherit;
}

.recon-rows {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  margin-top: 0.5rem;
}

.recon-row-btn {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 0.5rem;
  text-align: left;
  padding: 0.625rem 0.75rem;
  border: 1px solid var(--fx-border-default, #cbd5e1);
  border-radius: 0.375rem;
  background: var(--fx-surface-default, #ffffff);
  color: inherit;
  cursor: pointer;
}

.recon-row-btn.is-selected {
  border-color: var(--fx-accent-primary, #2563eb);
  box-shadow: 0 0 0 1px var(--fx-accent-primary, #2563eb);
}

.recon-totals,
.recon-detail {
  margin-top: 0.75rem;
  padding: 0.75rem;
  border: 1px solid var(--fx-border-default, #cbd5e1);
  border-radius: 0.375rem;
}
</style>
