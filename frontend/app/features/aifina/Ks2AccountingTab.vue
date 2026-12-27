<script lang="ts">
import { registerProtectedViewCleanup } from '~/stores/session.store'

export const KS2_ACCOUNTING_PLACEMENT_CODE = 'aifina_ks2_accounting_tab' as const
export const KS2_REQUIRED_CAPABILITY = 'aifina.ledger.read' as const
export const KS2_MIN_TARIFF_FEATURE = 'accounting.aifina_federation.enabled' as const
export const KS2_REQUIRED_APP_SLOT = 'app:accounting' as const
export const KS2_ENTITY_TYPE = 'construction.ks2_act' as const
export const KS2_RECEIPT_SCHEMA_VERSION = '2.0' as const

export interface Ks2WireMoney {
  readonly minor: string
  readonly currency: string
}

/**
 * Mirrors `FlexCrm\Verticals\Construction\Application\Queries\GetKs2ActConfirmedRevisionOutput` (`C68b`).
 */
export interface Ks2ConfirmedRevisionView {
  readonly ks2ActId: string
  readonly accountId: string
  readonly companyId: string
  readonly siteId: string
  readonly estimateId: string
  readonly actNumber: string
  readonly revisionNo: number
  readonly status: string
  readonly isHistoricalRevision: boolean
  readonly republishFinalizationAllowed: false
  readonly eventType: string
  readonly eventSchemaVersion: number
  readonly documentKind: string
  readonly supersedesKs2Id: string | null
  readonly supersedesEntityRef: string | null
  readonly predecessorAccessible: boolean
  readonly predecessorRevisionNo: number | null
  readonly predecessorStatus: string | null
  readonly documentJcsSha256: string | null
  readonly financeOperationId: string | null
  readonly placementCode: string
  readonly permissionsVersion: string
  readonly effectsCreated: 0
  readonly returnEntityRef: string
}

/**
 * Mirrors `urn:flexcrm:crm:aifina.ks2_package_receipt.v2` (`C68a`).
 */
export interface Ks2PackageReceiptV2Record {
  readonly schemaVersion: '2.0'
  readonly basis: {
    readonly installationId: string
    readonly environment: 'cloud' | 'on_prem' | 'staging' | 'local'
    readonly accountId: string
    readonly companyId: string
    readonly tenantOrgId: string
    readonly externalSystem: string
    readonly contractUuid: string
    readonly stageNumber: number
    readonly sourceKind: 'construction.ks2_act'
    readonly ks2ActId: string
    readonly revisionNo: number
    readonly primaryKind: 'ks2_act'
  }
  readonly basisKeySha256: string
  readonly correlation: {
    readonly siteId: string
    readonly estimateId: string
    readonly actNumber: string
    readonly supersedesKs2Id: string | null
    readonly accountingDirection: 'receivable_sale' | 'payable_purchase'
    readonly acceptanceKind: 'BILATERAL' | 'PARTIAL_WITH_PROTOCOL' | 'UNILATERAL_753_4'
    readonly acceptedOn: string
    readonly smeta421Digest: string
    readonly edoEnvelopeRef: string
    readonly finalizationKey: string
    readonly outboxIdempotencyKey: string
    readonly documentJcsSha256: string
    readonly ks2TotalGross: Ks2WireMoney
    readonly ks2Vat: Ks2WireMoney
    readonly acceptedNet: Ks2WireMoney
    readonly retainageGuarantee: Ks2WireMoney
  }
  readonly delivery: {
    readonly singleRecipient: string
    readonly designatedChannel: 'ks_package_command' | 'finance_document_event'
    readonly inboundChannel: 'ks_package_command' | 'finance_document_event' | 'ui_tab_read'
    readonly mode: 'create' | 'reconcile_only' | 'read_only'
    readonly operationId: string
    readonly attemptKey: string
    readonly eventId: string | null
    readonly idempotencyHeaderKey: string | null
    readonly aifinaCommandKey: 'seams.construction.ks_package.apply'
  }
  readonly receipt: {
    readonly state: 'accepted' | 'pending' | 'conflict' | 'not_received'
    readonly ks2ActId: string
    readonly revisionNo: number
    readonly basisKeySha256: string
    readonly targetDocId: string | null
    readonly cmdReceiptId: string | null
    readonly postingJournalId: string | null
    readonly retentionId: string | null
    readonly idempotencyReplayed: boolean
    readonly permissionsVersion: string
    readonly acceptedNet: Ks2WireMoney | null
    readonly ks2Vat: Ks2WireMoney | null
    readonly retainageGuarantee: Ks2WireMoney | null
    readonly payableKs3: Ks2WireMoney | null
    readonly effectsCreated: 0 | 1
  }
}

export interface Ks2RevisionOption {
  readonly ks2ActId: string
  readonly revisionNo: number
  readonly label?: string
  readonly statusHint?: string
}

export interface Ks2PlacementGateState {
  readonly featureEnabled: boolean
  readonly placementEnabled: boolean
  readonly hasAppSeat: boolean
  readonly hasCapability: boolean
  readonly permissionsVersion: string
  readonly disabledPlacementsByCompany?: Readonly<Record<string, readonly string[]>>
  readonly f1ReadOnlyProfile?: boolean
}

export interface Ks2FoundationDocumentLink {
  readonly entityRef: string
  readonly label: string
  readonly targetRoute: string
  readonly targetDocId: string | null
}

export interface Ks2AccountingLookupRequest {
  readonly ks2ActId: string
  readonly revisionNo: number
  readonly accountId: string
  readonly companyId: string
  readonly roleId: string
  readonly policyEpoch: number | null
  readonly permissionsVersion: string
  readonly placementCode: typeof KS2_ACCOUNTING_PLACEMENT_CODE
}

export interface Ks2AccountingLookupResponse {
  readonly revision: Ks2ConfirmedRevisionView | null
  readonly receipts: readonly Ks2PackageReceiptV2Record[]
  readonly predecessorRevision?: Ks2ConfirmedRevisionView | null
  readonly predecessorReceipt?: Ks2PackageReceiptV2Record | null
  readonly foundationLinks?: readonly Ks2FoundationDocumentLink[]
  readonly permissionsVersion?: string
  readonly stageHint?: string | null
}

/**
 * Strictly read-only lookup port for `aifina_ks2_accounting_tab` (`C68d`).
 * Zero write, republish, dispatch, or mutation methods exist on this port.
 */
export interface Ks2AccountingLookupPort {
  readRevision(
    request: Ks2AccountingLookupRequest,
    signal: AbortSignal,
  ): Promise<Ks2AccountingLookupResponse>
}

export interface ReconciledKs2ReceiptSummary {
  readonly status: 'accepted' | 'pending' | 'conflict' | 'not_received' | 'invalid_cross_revision'
  readonly verifiedBasisCount: number
  readonly receiptCount: number
  readonly basisKeySha256: string | null
  readonly primaryReceipt: Ks2PackageReceiptV2Record | null
  readonly collapsedReplays: number
  readonly observedChannels: readonly string[]
  readonly conflictReasons: readonly string[]
  readonly uiTabEffectsCreated: 0
}

export interface Ks2RevisionComparison {
  readonly hasPredecessor: boolean
  readonly accessible: boolean
  readonly predecessorKs2ActId: string | null
  readonly predecessorRevisionNo: number | null
  readonly predecessorStatus: string | null
  readonly predecessorEntityRef: string | null
  readonly digestChanged: boolean | null
  readonly grossDelta: Ks2WireMoney | null
  readonly netDelta: Ks2WireMoney | null
  readonly vatDelta: Ks2WireMoney | null
  readonly retainageDelta: Ks2WireMoney | null
  readonly currencyMismatch: boolean
  readonly summaryText: string
}

export interface PersistedKs2TabState {
  readonly scopeKey: string
  readonly selectedActId: string
  readonly selectedRevisionNo: number
  readonly lastStatus: 'idle' | 'loading' | 'ready' | 'denied' | 'error'
  readonly lastErrorCode: string | null
  readonly lastHttpStatus: number | null
  readonly lastPermissionsVersion: string
  readonly updatedAt: number
}

const persistedKs2TabStateMap = new Map<string, PersistedKs2TabState>()
let ks2CleanupRegistered = false

export function clearKs2AccountingTabState(): void {
  persistedKs2TabStateMap.clear()
}

function ensureKs2CleanupRegistered(): void {
  if (ks2CleanupRegistered) return
  ks2CleanupRegistered = true
  registerProtectedViewCleanup(() => {
    clearKs2AccountingTabState()
  })
}

const FORBIDDEN_ROUTE_SCHEME_RE = /^(?:[a-z][a-z0-9+.-]*:|\/\/)/i

export function sanitizeKs2FoundationRoute(raw: string | null | undefined): string | null {
  if (typeof raw !== 'string') return null
  const trimmed = raw.trim()
  if (!trimmed || !trimmed.startsWith('/')) return null
  if (FORBIDDEN_ROUTE_SCHEME_RE.test(trimmed)) return null
  if (/[\u0000-\u001f\u007f\s\\?#]/.test(trimmed)) return null
  if (trimmed.includes('..') || /%2f|%5c/i.test(trimmed)) return null
  return trimmed
}

export function formatKs2WireMoney(money: Ks2WireMoney | null | undefined): string {
  if (!money || !/^-?[0-9]+$/.test(money.minor) || !/^[A-Z]{3}$/.test(money.currency)) {
    return '—'
  }
  const value = BigInt(money.minor)
  const sign = value < 0n ? '−' : ''
  const abs = value < 0n ? -value : value
  const whole = abs / 100n
  const frac = (abs % 100n).toString().padStart(2, '0')
  return `${sign}${whole.toString()}.${frac} ${money.currency}`
}

function diffWireMoney(
  current: Ks2WireMoney | null | undefined,
  previous: Ks2WireMoney | null | undefined,
): { delta: Ks2WireMoney | null; mismatch: boolean } {
  if (!current || !previous) return { delta: null, mismatch: false }
  if (current.currency !== previous.currency) return { delta: null, mismatch: true }
  if (!/^-?[0-9]+$/.test(current.minor) || !/^-?[0-9]+$/.test(previous.minor)) {
    return { delta: null, mismatch: false }
  }
  return {
    delta: {
      minor: (BigInt(current.minor) - BigInt(previous.minor)).toString(),
      currency: current.currency,
    },
    mismatch: false,
  }
}

/**
 * Deduplicates simultaneous event and manual-command replay deliveries for a single
 * `(ks2ActId, revisionNo, basisKeySha256)` into at most 1 verified basis and 1 receipt (`Z308`).
 * Never merges records belonging to another act, revision, company, or basis hash.
 */
export function reconcileKs2ReceiptsForRevision(
  records: readonly Ks2PackageReceiptV2Record[],
  expected: { readonly ks2ActId: string; readonly revisionNo: number; readonly companyId: string },
): ReconciledKs2ReceiptSummary {
  const zeroUi = { uiTabEffectsCreated: 0 as const }
  if (records.length === 0) {
    return {
      status: 'not_received',
      verifiedBasisCount: 0,
      receiptCount: 0,
      basisKeySha256: null,
      primaryReceipt: null,
      collapsedReplays: 0,
      observedChannels: [],
      conflictReasons: [],
      ...zeroUi,
    }
  }

  const matching: Ks2PackageReceiptV2Record[] = []
  const conflictReasons: string[] = []
  for (const rec of records) {
    if (
      rec.schemaVersion !== KS2_RECEIPT_SCHEMA_VERSION ||
      rec.basis.companyId !== expected.companyId ||
      rec.basis.ks2ActId !== expected.ks2ActId ||
      rec.basis.revisionNo !== expected.revisionNo ||
      rec.receipt.ks2ActId !== expected.ks2ActId ||
      rec.receipt.revisionNo !== expected.revisionNo ||
      rec.receipt.basisKeySha256 !== rec.basisKeySha256
    ) {
      conflictReasons.push('cross_revision_or_scope_mismatch')
      continue
    }
    matching.push(rec)
  }

  if (matching.length === 0) {
    return {
      status: 'invalid_cross_revision',
      verifiedBasisCount: 0,
      receiptCount: 0,
      basisKeySha256: null,
      primaryReceipt: null,
      collapsedReplays: 0,
      observedChannels: [],
      conflictReasons,
      ...zeroUi,
    }
  }

  const basisSet = new Set(matching.map((r) => r.basisKeySha256))
  if (basisSet.size > 1) {
    conflictReasons.push('multiple_basis_hashes_for_revision')
  }

  const accepted = matching.filter((r) => r.receipt.state === 'accepted')
  const receiptIds = new Set(
    accepted.map((r) => `${r.receipt.cmdReceiptId ?? ''}|${r.receipt.targetDocId ?? ''}`),
  )
  if (receiptIds.size > 1) {
    conflictReasons.push('conflicting_receipt_ids_for_revision')
  }

  const channels = [...new Set(matching.map((r) => r.delivery.inboundChannel))].sort()

  // Prefer the single accepted writer record (mode === 'create' with receipt) over reconcile_only replays.
  const ranked = [...matching].sort((a, b) => {
    const score = (r: Ks2PackageReceiptV2Record): number => {
      if (r.receipt.state === 'accepted' && r.delivery.mode === 'create') return 4
      if (r.receipt.state === 'accepted' && !r.receipt.idempotencyReplayed) return 3
      if (r.receipt.state === 'accepted') return 2
      if (r.receipt.state === 'conflict') return 1
      return 0
    }
    return score(b) - score(a)
  })
  const primary = ranked[0]!

  if (conflictReasons.length > 0 || primary.receipt.state === 'conflict') {
    return {
      status: 'conflict',
      verifiedBasisCount: basisSet.size,
      receiptCount: accepted.length > 0 ? receiptIds.size : 0,
      basisKeySha256: primary.basisKeySha256,
      primaryReceipt: primary,
      collapsedReplays: Math.max(0, matching.length - 1),
      observedChannels: channels,
      conflictReasons: conflictReasons.length > 0 ? conflictReasons : ['receipt_state_conflict'],
      ...zeroUi,
    }
  }

  if (primary.receipt.state === 'accepted') {
    return {
      status: 'accepted',
      verifiedBasisCount: 1,
      receiptCount: 1,
      basisKeySha256: primary.basisKeySha256,
      primaryReceipt: primary,
      collapsedReplays: Math.max(0, matching.length - 1),
      observedChannels: channels,
      conflictReasons: [],
      ...zeroUi,
    }
  }

  return {
    status: primary.receipt.state,
    verifiedBasisCount: 1,
    receiptCount: 0,
    basisKeySha256: primary.basisKeySha256,
    primaryReceipt: primary,
    collapsedReplays: Math.max(0, matching.length - 1),
    observedChannels: channels,
    conflictReasons: [],
    ...zeroUi,
  }
}

export function computeKs2RevisionComparison(
  current: Ks2ConfirmedRevisionView | null,
  currentReceipt: Ks2PackageReceiptV2Record | null,
  predecessor: Ks2ConfirmedRevisionView | null | undefined,
  predecessorReceipt: Ks2PackageReceiptV2Record | null | undefined,
): Ks2RevisionComparison {
  if (!current || !current.supersedesKs2Id) {
    return {
      hasPredecessor: false,
      accessible: false,
      predecessorKs2ActId: null,
      predecessorRevisionNo: null,
      predecessorStatus: null,
      predecessorEntityRef: null,
      digestChanged: null,
      grossDelta: null,
      netDelta: null,
      vatDelta: null,
      retainageDelta: null,
      currencyMismatch: false,
      summaryText: 'Предыдущей редакции нет (первичная редакция).',
    }
  }

  if (!current.predecessorAccessible) {
    return {
      hasPredecessor: true,
      accessible: false,
      predecessorKs2ActId: current.supersedesKs2Id,
      predecessorRevisionNo: null,
      predecessorStatus: null,
      predecessorEntityRef: null,
      digestChanged: null,
      grossDelta: null,
      netDelta: null,
      vatDelta: null,
      retainageDelta: null,
      currencyMismatch: false,
      summaryText: 'Предыдущая редакция недоступна в текущей области прав (данные не раскрываются).',
    }
  }

  const predRevNo = predecessor?.revisionNo ?? current.predecessorRevisionNo
  const predStatus = predecessor?.status ?? current.predecessorStatus
  const predDigest = predecessor?.documentJcsSha256 ?? predecessorReceipt?.correlation.documentJcsSha256 ?? null
  const curDigest = current.documentJcsSha256 ?? currentReceipt?.correlation.documentJcsSha256 ?? null
  const digestChanged = predDigest !== null && curDigest !== null ? predDigest !== curDigest : null

  const gross = diffWireMoney(currentReceipt?.correlation.ks2TotalGross, predecessorReceipt?.correlation.ks2TotalGross)
  const net = diffWireMoney(currentReceipt?.correlation.acceptedNet, predecessorReceipt?.correlation.acceptedNet)
  const vat = diffWireMoney(currentReceipt?.correlation.ks2Vat, predecessorReceipt?.correlation.ks2Vat)
  const retainage = diffWireMoney(
    currentReceipt?.correlation.retainageGuarantee,
    predecessorReceipt?.correlation.retainageGuarantee,
  )
  const currencyMismatch = gross.mismatch || net.mismatch || vat.mismatch || retainage.mismatch

  const parts: string[] = [
    `Отличие от редакции ${predRevNo ?? '?'} (${predStatus ?? 'unknown'})`,
  ]
  if (digestChanged === true) parts.push('документ изменён (новый JCS SHA-256)')
  if (digestChanged === false) parts.push('содержание совпадает (JCS SHA-256 без изменений)')
  if (currencyMismatch) parts.push('валюты редакций различаются (вычитание запрещено)')
  if (net.delta) parts.push(`Δ нетто: ${formatKs2WireMoney(net.delta)}`)

  return {
    hasPredecessor: true,
    accessible: true,
    predecessorKs2ActId: current.supersedesKs2Id,
    predecessorRevisionNo: predRevNo,
    predecessorStatus: predStatus,
    predecessorEntityRef: current.supersedesEntityRef,
    digestChanged,
    grossDelta: gross.delta,
    netDelta: net.delta,
    vatDelta: vat.delta,
    retainageDelta: retainage.delta,
    currencyMismatch,
    summaryText: parts.join(' · '),
  }
}

export function evaluateKs2PlacementGate(
  gate: Ks2PlacementGateState,
  companyId: string | null,
): { allowed: true } | { allowed: false; reasonCode: string; detail: string } {
  if (gate.f1ReadOnlyProfile === true) {
    return {
      allowed: false,
      reasonCode: 'aifina.placement_closed_in_f1',
      detail: 'Вкладка учёта КС-2 закрыта в профиле F1 только для чтения.',
    }
  }
  if (!gate.featureEnabled) {
    return {
      allowed: false,
      reasonCode: 'entitlements.tariff_feature_disabled',
      detail: `Функция тарифа "${KS2_MIN_TARIFF_FEATURE}" отключена.`,
    }
  }
  if (!gate.hasAppSeat) {
    return {
      allowed: false,
      reasonCode: 'entitlements.app_seat_required',
      detail: `Требуется персональное место "${KS2_REQUIRED_APP_SLOT}".`,
    }
  }
  if (!gate.hasCapability) {
    return {
      allowed: false,
      reasonCode: 'access.missing_capability',
      detail: `У активной роли нет права "${KS2_REQUIRED_CAPABILITY}".`,
    }
  }
  const disabledForCompany = companyId ? gate.disabledPlacementsByCompany?.[companyId] ?? [] : []
  if (!gate.placementEnabled || disabledForCompany.includes(KS2_ACCOUNTING_PLACEMENT_CODE)) {
    return {
      allowed: false,
      reasonCode: 'vertical_host.placement_disabled',
      detail: `Размещение "${KS2_ACCOUNTING_PLACEMENT_CODE}" отключено для текущей компании.`,
    }
  }
  if (!companyId) {
    return {
      allowed: false,
      reasonCode: 'construction.active_company_required',
      detail: 'Требуется выбранная организация.',
    }
  }
  return { allowed: true }
}
</script>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxFlex, FxTag, FxText } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'

const props = withDefaults(
  defineProps<{
    actTitle?: string
    revisions: readonly Ks2RevisionOption[]
    initialRevisionNo?: number
    placementGate: Ks2PlacementGateState
    lookupPort: Ks2AccountingLookupPort
    parentRoute?: string
    onOpenDocument?: (route: string, link: Ks2FoundationDocumentLink) => void
    onReturnToParent?: (route: string, reasonCode: string | null) => void
  }>(),
  {
    actTitle: 'Акт КС-2',
    initialRevisionNo: undefined,
    parentRoute: '/construction/ks2-acts',
    onOpenDocument: undefined,
    onReturnToParent: undefined,
  },
)

const session = useSessionStore()

type ViewState = 'idle' | 'loading' | 'ready' | 'denied' | 'error'

const viewState = shallowRef<ViewState>('idle')
const selectedRevisionNo = ref<number>(
  props.initialRevisionNo ?? props.revisions[0]?.revisionNo ?? 1,
)
const activeRevision = shallowRef<Ks2ConfirmedRevisionView | null>(null)
const activeReceipts = shallowRef<readonly Ks2PackageReceiptV2Record[]>([])
const activePredecessor = shallowRef<Ks2ConfirmedRevisionView | null>(null)
const activePredecessorReceipt = shallowRef<Ks2PackageReceiptV2Record | null>(null)
const activeFoundationLinks = shallowRef<readonly Ks2FoundationDocumentLink[]>([])
const activeStageHint = shallowRef<string | null>(null)
const activePermissionsVersion = ref<string>(props.placementGate.permissionsVersion)
const errorCode = shallowRef<string | null>(null)
const errorDetail = shallowRef<string | null>(null)
const errorHttpStatus = shallowRef<number | null>(null)
const historyClearedNotice = shallowRef(false)
const navigatedDocumentRef = shallowRef<string | null>(null)
const lastFocusedRevisionNo = ref<number | null>(null)

const actHeadingRef = ref<HTMLElement | null>(null)
const revisionButtonRefs = new Map<number, HTMLElement>()

let requestSeq = 0
let abortController: AbortController | null = null
let activeScopeKey = ''
let unregisterCleanup: (() => void) | null = null

const selectedOption = computed<Ks2RevisionOption | null>(
  () => props.revisions.find((r) => r.revisionNo === selectedRevisionNo.value) ?? null,
)

const currentScopeKey = computed(() =>
  JSON.stringify([
    session.activeAccountId,
    session.activeCompanyId,
    session.activeRoleId,
    session.policyEpoch,
    session.sessionEpoch,
    session.contextEpoch,
  ]),
)

const persistenceKey = computed(() =>
  `${currentScopeKey.value}::${selectedOption.value?.ks2ActId ?? 'none'}`,
)

const returnEntityRef = computed(
  () => `${KS2_ENTITY_TYPE}:${selectedOption.value?.ks2ActId ?? 'unknown'}`,
)

const reconciledReceipt = computed<ReconciledKs2ReceiptSummary>(() => {
  const opt = selectedOption.value
  const companyId = session.activeCompanyId ?? ''
  if (!opt || !companyId) {
    return reconcileKs2ReceiptsForRevision([], { ks2ActId: '', revisionNo: 0, companyId: '' })
  }
  return reconcileKs2ReceiptsForRevision(activeReceipts.value, {
    ks2ActId: opt.ks2ActId,
    revisionNo: opt.revisionNo,
    companyId,
  })
})

const comparison = computed<Ks2RevisionComparison>(() =>
  computeKs2RevisionComparison(
    activeRevision.value,
    reconciledReceipt.value.primaryReceipt,
    activePredecessor.value,
    activePredecessorReceipt.value,
  ),
)

const safeParentRoute = computed(
  () => sanitizeKs2FoundationRoute(props.parentRoute) ?? '/construction/ks2-acts',
)

const resolvedStageLabel = computed(() => {
  if (activeStageHint.value) return activeStageHint.value
  if (activeRevision.value?.status) return activeRevision.value.status
  if (reconciledReceipt.value.status === 'pending') return 'pending'
  if (reconciledReceipt.value.status === 'conflict') return 'conflict'
  if (reconciledReceipt.value.status === 'not_received') return 'not_received'
  return selectedOption.value?.statusHint ?? 'unknown'
})

const revisionReceiptStateTag = computed(() => {
  switch (reconciledReceipt.value.status) {
    case 'accepted':
      return { type: 'success' as const, label: 'Передано (1 квитанция)' }
    case 'pending':
      return { type: 'warning' as const, label: 'В передаче' }
    case 'conflict':
    case 'invalid_cross_revision':
      return { type: 'error' as const, label: 'Конфликт корреляции' }
    default:
      return { type: 'info' as const, label: 'Ещё не передано' }
  }
})

function setRevisionButtonRef(revNo: number, el: unknown): void {
  if (el instanceof HTMLElement) {
    revisionButtonRefs.set(revNo, el)
  } else {
    revisionButtonRefs.delete(revNo)
  }
}

function abortInFlight(): void {
  if (abortController) {
    abortController.abort()
    abortController = null
  }
}

function wipeRevisionData(): void {
  activeRevision.value = null
  activeReceipts.value = []
  activePredecessor.value = null
  activePredecessorReceipt.value = null
  activeFoundationLinks.value = []
  activeStageHint.value = null
}

function wipeHistoryAndScope(): void {
  requestSeq++
  abortInFlight()
  wipeRevisionData()
  navigatedDocumentRef.value = null
  clearKs2AccountingTabState()
  historyClearedNotice.value = true
}

function persistState(status: PersistedKs2TabState['lastStatus']): void {
  const opt = selectedOption.value
  if (!opt || viewState.value === 'denied') return
  persistedKs2TabStateMap.set(persistenceKey.value, {
    scopeKey: currentScopeKey.value,
    selectedActId: opt.ks2ActId,
    selectedRevisionNo: opt.revisionNo,
    lastStatus: status,
    lastErrorCode: errorCode.value,
    lastHttpStatus: errorHttpStatus.value,
    lastPermissionsVersion: activePermissionsVersion.value,
    updatedAt: Date.now(),
  })
}

async function loadSelectedRevision(overrideRevNo?: number): Promise<void> {
  if (overrideRevNo !== undefined) {
    selectedRevisionNo.value = overrideRevNo
  }
  const opt = selectedOption.value
  const scopeSnapshot = currentScopeKey.value
  const seq = ++requestSeq
  abortInFlight()
  wipeRevisionData()
  errorCode.value = null
  errorDetail.value = null
  errorHttpStatus.value = null
  activePermissionsVersion.value = props.placementGate.permissionsVersion

  const gateCheck = evaluateKs2PlacementGate(props.placementGate, session.activeCompanyId)
  if (!gateCheck.allowed) {
    wipeHistoryAndScope()
    errorCode.value = gateCheck.reasonCode
    errorDetail.value = gateCheck.detail
    errorHttpStatus.value = 403
    viewState.value = 'denied'
    return
  }

  if (!opt || !session.activeAccountId || !session.activeCompanyId || !session.activeRoleId) {
    errorCode.value = 'construction.ks2_not_found'
    errorDetail.value = 'Выбранная редакция акта недоступна.'
    errorHttpStatus.value = 404
    viewState.value = 'error'
    return
  }

  const controller = new AbortController()
  abortController = controller
  historyClearedNotice.value = false
  viewState.value = 'loading'
  persistState('loading')

  const requestedRevNo = opt.revisionNo
  const requestedActId = opt.ks2ActId
  const requestedCompanyId = session.activeCompanyId

  try {
    const response = await props.lookupPort.readRevision(
      {
        ks2ActId: requestedActId,
        revisionNo: requestedRevNo,
        accountId: session.activeAccountId,
        companyId: requestedCompanyId,
        roleId: session.activeRoleId,
        policyEpoch: session.policyEpoch,
        permissionsVersion: props.placementGate.permissionsVersion,
        placementCode: KS2_ACCOUNTING_PLACEMENT_CODE,
      },
      controller.signal,
    )

    // Strictly discard stale, aborted, out-of-order, or cross-scope responses (Z308, Z311).
    if (
      seq !== requestSeq ||
      controller.signal.aborted ||
      currentScopeKey.value !== scopeSnapshot ||
      selectedRevisionNo.value !== requestedRevNo
    ) {
      return
    }

    const postGate = evaluateKs2PlacementGate(props.placementGate, session.activeCompanyId)
    if (!postGate.allowed) {
      wipeHistoryAndScope()
      errorCode.value = postGate.reasonCode
      errorDetail.value = postGate.detail
      errorHttpStatus.value = 403
      viewState.value = 'denied'
      return
    }

    if (response.permissionsVersion) {
      activePermissionsVersion.value = response.permissionsVersion
    }

    // Never allow a response belonging to another act/revision/company to overwrite the selected revision.
    if (
      response.revision &&
      (response.revision.ks2ActId !== requestedActId ||
        response.revision.revisionNo !== requestedRevNo ||
        response.revision.companyId !== requestedCompanyId)
    ) {
      wipeRevisionData()
      errorCode.value = 'construction.ks2_revision_mismatch'
      errorDetail.value = `Ответ редакции ${response.revision.revisionNo} не соответствует выбранной редакции ${requestedRevNo}.`
      errorHttpStatus.value = 409
      viewState.value = 'error'
      persistState('error')
      return
    }

    activeRevision.value = response.revision
    activeReceipts.value = response.receipts
    activePredecessor.value = response.predecessorRevision ?? null
    activePredecessorReceipt.value = response.predecessorReceipt ?? null
    activeFoundationLinks.value = (response.foundationLinks ?? []).filter(
      (link) => sanitizeKs2FoundationRoute(link.targetRoute) !== null,
    )
    activeStageHint.value = response.stageHint ?? null
    viewState.value = 'ready'
    persistState('ready')
  } catch (err) {
    if (
      seq !== requestSeq ||
      controller.signal.aborted ||
      currentScopeKey.value !== scopeSnapshot ||
      selectedRevisionNo.value !== requestedRevNo
    ) {
      return
    }
    const typed = err as { status?: number; code?: string; message?: string; permissionsVersion?: string } | null
    const httpStatus = typeof typed?.status === 'number' ? typed.status : 503
    const code = typeof typed?.code === 'string' && typed.code ? typed.code : 'construction.ks2_lookup_failed'
    if (typeof typed?.permissionsVersion === 'string' && typed.permissionsVersion) {
      activePermissionsVersion.value = typed.permissionsVersion
    }
    errorHttpStatus.value = httpStatus
    errorCode.value = code
    errorDetail.value =
      typeof typed?.message === 'string' && typed.message
        ? typed.message
        : httpStatus === 403
          ? 'Доступ к разделу учёта акта отклонён.'
          : httpStatus === 409
            ? 'Редакция или статус акта изменились во время чтения. Перечитайте акт.'
            : 'Не удалось получить сведения о передаче акта.'
    if (httpStatus === 401 || httpStatus === 403) {
      wipeHistoryAndScope()
      viewState.value = 'denied'
      return
    }
    wipeRevisionData()
    viewState.value = 'error'
    persistState('error')
  }
}

function selectRevision(revNo: number): void {
  if (revNo === selectedRevisionNo.value && viewState.value === 'ready') return
  lastFocusedRevisionNo.value = revNo
  void loadSelectedRevision(revNo)
}

function openFoundationDocument(link: Ks2FoundationDocumentLink): void {
  const safe = sanitizeKs2FoundationRoute(link.targetRoute)
  if (!safe) return
  lastFocusedRevisionNo.value = selectedRevisionNo.value
  navigatedDocumentRef.value = link.entityRef
  props.onOpenDocument?.(safe, link)
}

async function restoreActFocus(): Promise<void> {
  await nextTick()
  const revEl = lastFocusedRevisionNo.value !== null
    ? revisionButtonRefs.get(lastFocusedRevisionNo.value)
    : undefined
  if (revEl && revEl.isConnected) {
    revEl.focus({ preventScroll: true })
    return
  }
  const heading = actHeadingRef.value
  if (heading && heading.isConnected) {
    heading.focus({ preventScroll: true })
  }
}

function returnFromDocument(): void {
  navigatedDocumentRef.value = null
  void restoreActFocus()
}

function returnToParent(): void {
  void restoreActFocus()
  props.onReturnToParent?.(safeParentRoute.value, errorCode.value)
}

function handlePageShow(event: PageTransitionEvent): void {
  if (!event.persisted) return
  wipeHistoryAndScope()
  void loadSelectedRevision()
}

watch(
  () => [
    currentScopeKey.value,
    props.placementGate.featureEnabled,
    props.placementGate.placementEnabled,
    props.placementGate.hasAppSeat,
    props.placementGate.hasCapability,
    props.placementGate.f1ReadOnlyProfile,
    props.placementGate.permissionsVersion,
    props.placementGate.disabledPlacementsByCompany,
  ],
  () => {
    const nextScope = currentScopeKey.value
    if (activeScopeKey && activeScopeKey !== nextScope) {
      wipeHistoryAndScope()
    }
    activeScopeKey = nextScope
    void loadSelectedRevision()
  },
  { deep: true },
)

onMounted(() => {
  ensureKs2CleanupRegistered()
  unregisterCleanup = registerProtectedViewCleanup(() => {
    wipeHistoryAndScope()
    viewState.value = 'denied'
  })
  activeScopeKey = currentScopeKey.value
  if (typeof window !== 'undefined') {
    window.addEventListener('pageshow', handlePageShow)
  }
  void loadSelectedRevision()
})

onBeforeUnmount(() => {
  requestSeq++
  abortInFlight()
  wipeRevisionData()
  if (unregisterCleanup) {
    unregisterCleanup()
    unregisterCleanup = null
  }
  if (typeof window !== 'undefined') {
    window.removeEventListener('pageshow', handlePageShow)
  }
})

defineExpose({
  selectRevision,
  loadSelectedRevision,
  returnFromDocument,
  restoreActFocus,
  selectedRevisionNo,
  viewState,
  reconciledReceipt,
  comparison,
  historyClearedNotice,
  activePermissionsVersion,
})
</script>

<template>
  <section
    class="ks2-accounting-tab"
    data-testid="ks2-accounting-tab"
    :data-placement-code="KS2_ACCOUNTING_PLACEMENT_CODE"
    :data-selected-revision="selectedRevisionNo"
    :data-view-state="viewState"
  >
    <FxFlex justify="space-between" align="center" wrap gap="sm" class="ks2-accounting-tab__header">
      <h3
        ref="actHeadingRef"
        tabindex="-1"
        class="ks2-accounting-tab__title"
        data-testid="ks2-act-heading"
      >
        {{ actTitle }} · Учёт · Связанные документы
      </h3>
      <FxFlex gap="xs" align="center" wrap>
        <FxTag size="small" type="default" data-testid="ks2-readonly-badge">
          Только чтение · 0 записей
        </FxTag>
        <FxButton
          size="small"
          secondary
          data-testid="ks2-refresh-btn"
          @click="loadSelectedRevision()"
        >
          Обновить
        </FxButton>
      </FxFlex>
    </FxFlex>

    <FxFlex
      v-if="viewState !== 'denied'"
      gap="xs"
      wrap
      class="ks2-accounting-tab__revisions"
      role="tablist"
      aria-label="Редакции КС-2"
    >
      <button
        v-for="rev in revisions"
        :key="`${rev.ks2ActId}-${rev.revisionNo}`"
        :ref="(el) => setRevisionButtonRef(rev.revisionNo, el)"
        type="button"
        role="tab"
        :aria-selected="rev.revisionNo === selectedRevisionNo"
        class="ks2-accounting-tab__rev-btn"
        :class="{ 'is-active': rev.revisionNo === selectedRevisionNo }"
        :data-testid="`ks2-revision-btn-${rev.revisionNo}`"
        @click="selectRevision(rev.revisionNo)"
      >
        {{ rev.label ?? `Редакция ${rev.revisionNo}` }}
      </button>
    </FxFlex>

    <FxSurface
      :state="viewState === 'loading' ? 'pending' : 'ready'"
      pending-label="Загрузка связанных документов редакции КС-2…"
      data-testid="ks2-accounting-body-surface"
    >

    <FxAlert
      v-if="viewState === 'denied'"
      type="warning"
      title="Раздел учёта КС-2 недоступен"
      data-testid="ks2-tab-denied"
      :data-error-code="errorCode ?? ''"
      :data-permissions-version="activePermissionsVersion"
      :data-return-ref="returnEntityRef"
      data-effects-created="0"
    >
      <FxFlex direction="column" gap="xs">
        <FxText size="sm">{{ errorDetail }}</FxText>
        <FxText size="xs" muted>
          Код: {{ errorCode }} · Версия прав: {{ activePermissionsVersion }} · Эффектов: 0
        </FxText>
        <FxText v-if="historyClearedNotice" size="xs" muted data-testid="ks2-history-cleared">
          Локальная история и кэш ответов очищены.
        </FxText>
        <FxFlex gap="sm" align="center">
          <FxButton
            size="small"
            secondary
            data-testid="ks2-return-parent-btn"
            @click="returnToParent"
          >
            Вернуться к разрешённому родителю
          </FxButton>
        </FxFlex>
      </FxFlex>
    </FxAlert>

    <FxAlert
      v-else-if="viewState === 'error'"
      type="error"
      title="Не удалось перечитать редакцию акта"
      data-testid="ks2-tab-error"
      :data-error-code="errorCode ?? ''"
      :data-http-status="errorHttpStatus ?? ''"
      :data-permissions-version="activePermissionsVersion"
      data-effects-created="0"
    >
      <FxFlex direction="column" gap="xs">
        <FxText size="sm">{{ errorDetail }}</FxText>
        <FxText size="xs" muted>
          Код: {{ errorCode }} · HTTP: {{ errorHttpStatus }} · Версия прав: {{ activePermissionsVersion }} · Эффектов: 0
        </FxText>
        <FxFlex gap="sm" align="center">
          <FxButton size="small" secondary data-testid="ks2-retry-btn" @click="loadSelectedRevision()">
            Повторить чтение
          </FxButton>
          <FxButton size="small" secondary data-testid="ks2-return-parent-btn" @click="returnToParent">
            Вернуться к акту
          </FxButton>
        </FxFlex>
      </FxFlex>
    </FxAlert>

    <div
      v-else-if="viewState === 'ready'"
      class="ks2-accounting-tab__body"
      data-testid="ks2-revision-panel"
      :data-revision-no="selectedRevisionNo"
      :data-act-id="selectedOption?.ks2ActId ?? ''"
      :data-stage="resolvedStageLabel"
      :data-receipt-status="reconciledReceipt.status"
      :data-basis-count="reconciledReceipt.verifiedBasisCount"
      :data-receipt-count="reconciledReceipt.receiptCount"
    >
      <FxFlex gap="sm" align="center" wrap>
        <FxText size="sm" weight="medium" data-testid="ks2-current-revision-label">
          Редакция {{ activeRevision?.revisionNo ?? selectedRevisionNo }}
        </FxText>
        <FxTag size="small" type="info" data-testid="ks2-stage-tag">
          Стадия: {{ resolvedStageLabel }}
        </FxTag>
        <FxTag size="small" :type="revisionReceiptStateTag.type" data-testid="ks2-receipt-tag">
          {{ revisionReceiptStateTag.label }}
        </FxTag>
        <FxTag v-if="activeRevision?.isHistoricalRevision" size="small" type="warning" data-testid="ks2-historical-tag">
          Историческая редакция
        </FxTag>
      </FxFlex>

      <div class="ks2-accounting-tab__section" data-testid="ks2-receipt-summary">
        <FxText size="xs" muted>
          Проверенных оснований: {{ reconciledReceipt.verifiedBasisCount }} ·
          Квитанций: {{ reconciledReceipt.receiptCount }} ·
          Свёрнуто повторов: {{ reconciledReceipt.collapsedReplays }} ·
          Записей из вкладки: {{ reconciledReceipt.uiTabEffectsCreated }}
        </FxText>
        <FxText v-if="reconciledReceipt.primaryReceipt?.receipt.cmdReceiptId" size="xs" data-testid="ks2-cmd-receipt-id">
          Квитанция: {{ reconciledReceipt.primaryReceipt.receipt.cmdReceiptId }}
          · Документ: {{ reconciledReceipt.primaryReceipt.receipt.targetDocId }}
        </FxText>
        <FxText v-if="reconciledReceipt.basisKeySha256" size="xs" muted data-testid="ks2-basis-hash">
          Основание (basisKeySha256): {{ reconciledReceipt.basisKeySha256 }}
        </FxText>
        <FxText v-if="reconciledReceipt.conflictReasons.length > 0" size="xs" data-testid="ks2-receipt-conflict">
          Причины конфликта: {{ reconciledReceipt.conflictReasons.join(', ') }}
        </FxText>
      </div>

      <div class="ks2-accounting-tab__section" data-testid="ks2-comparison">
        <FxText size="xs" weight="medium">Сравнение с предыдущей редакцией</FxText>
        <FxText size="xs" muted data-testid="ks2-comparison-text">
          {{ comparison.summaryText }}
        </FxText>
      </div>

      <div v-if="activeFoundationLinks.length > 0" class="ks2-accounting-tab__section" data-testid="ks2-foundation-links">
        <FxText size="xs" weight="medium">Разрешённые основания</FxText>
        <FxFlex gap="xs" wrap>
          <FxButton
            v-for="link in activeFoundationLinks"
            :key="link.entityRef"
            size="tiny"
            secondary
            :data-testid="`ks2-open-foundation-${link.entityRef}`"
            @click="openFoundationDocument(link)"
          >
            {{ link.label }}
          </FxButton>
        </FxFlex>
        <FxButton
          v-if="navigatedDocumentRef"
          size="tiny"
          secondary
          data-testid="ks2-return-from-doc-btn"
          @click="returnFromDocument"
        >
          Вернуться к выбранному акту
        </FxButton>
      </div>

      <FxText size="xs" muted data-testid="ks2-meta-footer">
        Версия события: v{{ activeRevision?.eventSchemaVersion ?? '—' }} ·
        Версия прав: {{ activePermissionsVersion }} ·
        Повторная публикация: запрещена
      </FxText>
    </div>
    </FxSurface>
  </section>
</template>

<style scoped>
.ks2-accounting-tab {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-width: 0;
}
.ks2-accounting-tab__title {
  margin: 0;
  font-size: var(--text-md);
  font-weight: 600;
}
.ks2-accounting-tab__title:focus {
  outline: 2px solid var(--color-focus);
  outline-offset: 2px;
}
.ks2-accounting-tab__rev-btn {
  padding: 4px 10px;
  border-radius: 6px;
  border: 1px solid var(--color-border);
  background: transparent;
  cursor: pointer;
  font-size: var(--text-xs);
}
.ks2-accounting-tab__rev-btn.is-active {
  border-color: var(--color-primary);
  font-weight: 600;
}
.ks2-accounting-tab__body,
.ks2-accounting-tab__section {
  display: flex;
  flex-direction: column;
  gap: 4px;
}
</style>
