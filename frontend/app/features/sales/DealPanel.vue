<script lang="ts">
import { registerProtectedViewCleanup } from '~/stores/session.store'

export type DraftAttemptStage =
  | 'idle'
  | 'checking'
  | 'pending'
  | 'unknown'
  | 'committed'
  | 'conflict'
  | 'forbidden'
  | 'stale_epoch'
  | 'unavailable'

export interface DraftAttemptSourceRef {
  readonly sourceKind: string
  readonly sourceId: string
  readonly settlementPartId?: string | null
}

/**
 * Lookup request sent strictly to the host server adapter.
 * NEVER carries `attemptKey` (`k4`), `bodyDigestSha256` (`h4`), launch tokens, or tab state.
 */
export interface DraftAttemptLookupRequest {
  readonly dealUuid: string
  readonly source: DraftAttemptSourceRef
  readonly accountId: string
  readonly companyId: string
  readonly roleId: string
  readonly mappingVersion: number | null
  readonly policyEpoch: number | null
  readonly grantEpoch: number | null
  readonly generation: number
  readonly workerId?: string | null
  readonly reconcile: true
}

/**
 * Sanitized reconciliation result returned by the host server adapter (C49b + C51).
 * The server resolves `k4` and verifies `h4`, `d`, `q4`, and worker lease ownership.
 */
export interface DraftAttemptServerResult {
  readonly outcome: 'committed' | 'pending' | 'unknown' | 'conflict' | 'forbidden' | 'stale_epoch' | 'unavailable'
  readonly attemptId?: string | null
  readonly orgId?: string | null
  readonly companyId?: string | null
  readonly dealId?: string | null
  readonly sourceKind?: string | null
  readonly sourceId?: string | null
  readonly settlementPartId?: string | null
  readonly invoiceId?: string | null
  readonly cmdReceiptId?: string | null
  readonly targetDocState?: string | null
  readonly documentVersion?: number | null
  readonly digestVerified?: boolean
  readonly receiptSchemaVersion?: string | null
  readonly workerCurrent?: boolean
  readonly staleFenceToken?: boolean
  readonly linkCommitted?: boolean
  readonly retryAllowed?: boolean
  readonly seatAcquired?: boolean
  readonly seatReadOnlyOverQuota?: boolean
  readonly policyEpoch?: number | null
  readonly mappingVersion?: number | null
  readonly postedConfirmed?: boolean
  readonly rightsVersion?: string | number | null
  readonly comparisonNotice?: string | null
  readonly backRoute?: string | null
  readonly httpStatus?: number
  readonly errorCode?: string | null
}

export type DraftAttemptLookupPort = (
  request: DraftAttemptLookupRequest,
  signal: AbortSignal,
) => Promise<DraftAttemptServerResult>

/**
 * Minimal target and stage passed to the widget once the server confirms `q4`/`d`/`h4`.
 * Contains zero `k4`, zero `h4`, zero tokens, and never asserts accounting posting.
 */
export interface WidgetDraftTarget {
  readonly invoiceId: string
  readonly cmdReceiptId: string
  readonly documentVersion: number
  readonly stage: 'draft_saved'
  readonly targetDocState: 'DRAFT'
  readonly dealUuid: string
  readonly source: DraftAttemptSourceRef
  readonly postedConfirmed: false
  readonly retryAllowed: false
}

export interface PersistedDraftAttemptEntry {
  readonly scopeKey: string
  readonly accountId: string
  readonly companyId: string
  readonly roleId: string
  readonly mappingVersion: number | null
  readonly policyEpoch: number | null
  readonly grantEpoch: number | null
  readonly dealUuid: string
  readonly source: DraftAttemptSourceRef
  readonly stage: DraftAttemptStage
  readonly message: string | null
  readonly attemptId: string | null
  readonly target: WidgetDraftTarget | null
  readonly rightsVersion: string | number | null
  readonly seatAcquired: false
  readonly retryAllowed: false
  readonly postedConfirmed: false
  readonly backRoute: string
  readonly lastHttpStatus: number | null
  readonly lastErrorCode: string | null
  readonly updatedAt: number
}

// Stored OUTSIDE component instances so pending/unknown_outcome survives resize, close, or remount
// within the exact same verified scope, and is wiped immediately on session/scope/epoch drift.
const pendingDraftAttemptRegistry = new Map<string, PersistedDraftAttemptEntry>()
let draftAttemptCleanupRegistered = false

export type DraftExitDecision = 'cancel' | 'discard' | 'leave_for_reconciliation' | 'saved_in_origin'

export interface DraftSaveBeforeExitResult {
  readonly status: 'confirmed' | 'pending_reconciliation' | 'paused_f3_disabled' | 'forbidden' | 'stale_epoch' | 'conflict'
  readonly attemptId?: string | null
  readonly companyId?: string | null
  readonly policyEpoch?: number | null
  readonly message?: string | null
}

export type DraftSaveBeforeExitPort = (
  input: {
    readonly dealUuid: string
    readonly source: DraftAttemptSourceRef | null
    readonly companyId: string
    readonly roleId: string
    readonly accountId: string
    readonly policyEpoch: number | null
    readonly mappingVersion: number | null
    readonly draftNote: string
  },
  signal: AbortSignal,
) => Promise<DraftSaveBeforeExitResult>

export interface PersistedDraftInputEntry {
  readonly scopeKey: string
  readonly companyId: string
  readonly dealUuid: string
  readonly draftNote: string
  readonly dirty: boolean
  readonly pendingExitTargetCompanyId: string | null
}

// Stored OUTSIDE component instances so dirty P3 input & exit fate survive resize/remount
// within the exact same verified scope, and are wiped immediately on discard/revocation/scope switch.
const pendingDraftInputRegistry = new Map<string, PersistedDraftInputEntry>()

export function clearPendingDraftInputRegistry(): void {
  pendingDraftInputRegistry.clear()
}

export type SettlementSummaryViewState = 'idle' | 'fresh' | 'stale' | 'offline' | 'incomplete' | 'conflict' | 'revoked'

export interface SettlementCurrencyTotal {
  readonly currency: string
  readonly totalGross: { readonly minor: string; readonly currency: string }
  readonly paid: { readonly minor: string; readonly currency: string }
  readonly due: { readonly minor: string; readonly currency: string }
  readonly invoiceCount: number
}

export interface DealSettlementSummarySnapshot {
  readonly dealUuid: string
  readonly orgId?: string
  readonly companyId: string
  readonly roleId: string
  readonly policyEpoch: number
  readonly grantEpoch?: number | null
  readonly settlementVersion: string
  readonly sourceTimeUtc: string | null
  readonly stalenessSeconds: number | null
  readonly complete: boolean
  readonly disconnected?: boolean
  readonly pageAborted?: boolean
  readonly hiddenDirection?: boolean
  readonly delayedPage?: boolean
  readonly currencyMismatch?: boolean
  readonly repeatedCursor?: boolean
  readonly accessRevoked?: boolean
  readonly httpStatus?: number | null
  readonly errorCode?: string | null
  readonly reason?: string | null
  readonly totalsByCurrency: readonly SettlementCurrencyTotal[] | null
  readonly items?: readonly {
    readonly invoiceId: string
    readonly number: string
    readonly currency: string
    readonly paidMinor: string
    readonly dueMinor: string
    readonly settlementState: string
  }[]
}

export interface EvaluatedSettlementSummary {
  readonly state: SettlementSummaryViewState
  readonly statusLabel: string
  readonly message: string
  readonly tooltip: string
  readonly showAmounts: boolean
  readonly showAge: boolean
  readonly showTotals: boolean
  readonly ageSeconds: number | null
  readonly sourceTimeUtc: string | null
  readonly settlementVersion: string | null
  readonly totalsByCurrency: readonly SettlementCurrencyTotal[]
  readonly items: readonly {
    readonly invoiceId: string
    readonly number: string
    readonly currency: string
    readonly paidMinor: string
    readonly dueMinor: string
    readonly settlementState: string
  }[]
  readonly financialCommandsDisabled: boolean
  readonly acceptedAsFullSuccess: boolean
  readonly retryFromPage1: boolean
  readonly effectsCount: 0
}

const SETTLEMENT_STALE_THRESHOLD_SECONDS = 90
const settlementSummaryCache = new Map<string, DealSettlementSummarySnapshot>()

export function clearSettlementSummaryCache(): void {
  settlementSummaryCache.clear()
}

export function parseSettlementVersionNum(version: string | null | undefined): number | null {
  if (typeof version !== 'string') return null
  const match = /^r([0-9]+)$/.exec(version.trim())
  return match ? Number.parseInt(match[1]!, 10) : null
}

export function clearPendingDraftAttemptRegistry(): void {
  pendingDraftAttemptRegistry.clear()
  pendingDraftInputRegistry.clear()
  settlementSummaryCache.clear()
}

function ensureDraftAttemptCleanupRegistered(): void {
  if (draftAttemptCleanupRegistered) return
  draftAttemptCleanupRegistered = true
  registerProtectedViewCleanup(() => {
    clearPendingDraftAttemptRegistry()
  })
}
</script>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxFlex, FxInput, FxSelect, FxTag, FxText } from '~/components/ui/controls'
import {
  AIFINA_HOST_INVOICES_PREFIX,
  buildHostInvoiceFormLocation,
  buildHostInvoiceLocation,
  convertEmbedInvoiceFormRouteToHost,
  convertEmbedInvoiceRouteToHost,
  hasForbiddenF1PayloadKeys,
  parseF1InvoiceOpenTarget,
  readDealReturnContext,
  routeInstalled,
  sanitizeExternalReturnParam,
  sanitizeFilterKey,
  saveDealReturnContext,
  type F1DealReturnContext,
  type F1InvoiceOpenTarget,
  type F1ScopeDescriptor,
  type HostInvoiceRoute,
} from '~/core/navigation/verticals'
import { useSessionStore } from '~/stores/session.store'
import type { F1ReadActionHost } from '~/features/aifina/f1ReadActionReceiver'
import ActivityTimeline, { type DealTimelineEntry } from './ActivityTimeline.vue'
import ClientPicker, { emptyClientPickerValue, formatMinorAmount, newSalesIdempotencyKey, type SalesApi } from './ClientPicker.vue'
import NextActivity from './NextActivity.vue'

export interface DealClosePreview {
  dealId: string
  targetStageId: string
  currentVersion: number
  canClose: boolean
  partial: boolean
  blockers: Array<{ kind: string; [key: string]: unknown }>
  openTasks: Array<{ id: string; title: string; status: string; version: number }>
  activeQuotes: Array<{ id: string; quote_id: string; kind: string; status: string; number?: string | null; version?: number }>
  openActivities: Array<{ id: string; subject: string; status: string; activity_type?: string; starts_at?: string | null; ends_at?: string | null }>
}

export interface DealStageSummary {
  id: string
  pipeline_id: string
  code: string
  name: string
  semantics: 'open' | 'won' | 'lost'
  sort_order: number
  color_hex: string | null
  win_probability: number
  default_forecast_category: string
  required_fields: string[]
  deal_count: number
  dealCountConfirmed?: boolean
  total_amount_minor?: number | string
}

export interface DealStageHistoryEntry {
  id: string
  from_stage_id: string | null
  to_stage_id: string
  transition_kind: string
  visit_seq: number
  entered_at: string
  exited_at: string | null
}

export interface DealRecord {
  id: string
  pipeline_id: string
  stage_id: string
  status: 'open' | 'won' | 'lost'
  title: string
  amount_minor?: number | string | null
  currency?: string
  version: number
  lost_reason_id?: string | null
  owner_id?: string | null
  client_name?: string | null
  company_name?: string | null
  requester_company_name?: string | null
  contact_id?: string | null
  crm_company_id?: string | null
  next_activity_title?: string | null
  next_activity_at?: string | null
  stage_history?: DealStageHistoryEntry[]
  sourceRef?: { type: string; id: string } | null
}

export interface LostReasonOption {
  id: string
  name: string
  code: string
  entity_scope: string
  is_active?: boolean
}

export interface DealInvoiceLinkItem {
  invoiceId: string
  number: string
  date?: string
  status?: string
  revision?: string
  snapshot?: string
  balanceMinor?: string | number
  currency?: string
  allowedActions?: readonly string[]
}

export interface F1InvoicePdfRequest {
  dealUuid: string
  invoiceId: string
  revision?: string
  snapshot?: string
}

export interface F1InvoicePdfResponse {
  dealUuid: string
  invoiceId: string
  orgId: string
  role: string
  revision?: string
  snapshot?: string
  contentType: string
  bytes: Uint8Array
  sha256Hex?: string
  /** Optional raw reference returned by a faulty upstream; MUST be rejected if non-empty. */
  externalUrl?: string | null
}

export type F1InvoicePdfLoader = (
  request: F1InvoicePdfRequest,
  signal: AbortSignal,
) => Promise<F1InvoicePdfResponse>

export type F1PdfViewerState = 'idle' | 'loading' | 'ready' | 'unavailable' | 'forbidden' | 'conflict' | 'error'

const FORBIDDEN_PDF_SCHEME_RE = /^(?:vault|https?|file|javascript|data):/i
const PDF_HEADER_RE = /^%PDF-[12]\.\d/

function hasValidPdfBytes(bytes: Uint8Array): boolean {
  if (!(bytes instanceof Uint8Array) || bytes.byteLength < 8) return false
  const head = new TextDecoder('ascii', { fatal: false }).decode(bytes.subarray(0, 10))
  if (!PDF_HEADER_RE.test(head)) return false
  const tailStart = Math.max(0, bytes.byteLength - 2048)
  const tail = new TextDecoder('ascii', { fatal: false }).decode(bytes.subarray(tailStart))
  return tail.includes('%%EOF')
}

function pdfMediaTypeIsValid(raw: string): boolean {
  const media = raw.split(';', 1)[0]?.trim().toLowerCase() ?? ''
  return media === 'application/pdf'
}

function containsVaultScheme(text: string): boolean {
  return /vault:\/\//i.test(text)
}

const props = withDefaults(
  defineProps<{
    api?: SalesApi
    overlayOpen?: boolean
    deal: DealRecord | null
    stages: DealStageSummary[]
    lostReasons: LostReasonOption[]
    canMoveStage: boolean
    canEditDeal: boolean
    amountRedacted?: boolean
    forbidden?: boolean
    timeline?: DealTimelineEntry[]
    timelineHasMore?: boolean
    timelineLoading?: boolean
    timelineError?: string | null
    timelineForbidden?: boolean
    canCompleteActivity?: boolean
    completingActivityId?: string | null
    canAddTimelineNote?: boolean
    noteBusy?: boolean
    noteError?: string | null
    noteSuccessSeq?: number
    closePreview?: DealClosePreview | null
    closePreviewError?: string | null
    closePreviewForbidden?: boolean
    showNextActivityPrompt?: boolean
    nextActivityBusy?: boolean
    nextActivityError?: string | null
    nextActivityForbidden?: boolean
    nextActivityValidationDetails?: string[]
    nextActivityInitialType?: 'call' | 'meeting' | 'email'
    nextActivitySuccessSeq?: number
    busy?: boolean
    error?: string | null
    errorStatus?: number | null
    validationDetails?: string[]
    f1InvoiceModuleInstalled?: boolean
    f1ReturnFilterKey?: string | null
    f1ReturnPage?: number | null
    f1ReturnScrollTop?: number
    f1ReturnScrollLeft?: number
    f1ActiveInvoiceId?: string | null
    f1InvoiceRows?: readonly DealInvoiceLinkItem[]
    f1ClientGeneration?: number
    f1ReturnKey?: string | null
    f1PdfLoader?: F1InvoicePdfLoader
    f1ReadActionHost?: F1ReadActionHost
    f1InvoicesTabLabel?: string
    f1FilterLabel?: string | null
    draftAttemptLookup?: DraftAttemptLookupPort
    draftAttemptSource?: DraftAttemptSourceRef | null
    draftAttemptWorkerId?: string | null
    draftAttemptBackRoute?: string | null
    f3DeliveryEnabled?: boolean
    isLegacyWidget?: boolean
    draftSaveBeforeExit?: DraftSaveBeforeExitPort
    settlementSummary?: DealSettlementSummarySnapshot | null
    settlementNowMs?: number | null
    canReadSettlement?: boolean
  }>(),
  {
    amountRedacted: false,
    forbidden: false,
    timeline: undefined,
    timelineHasMore: false,
    timelineLoading: false,
    timelineError: null,
    timelineForbidden: false,
    canCompleteActivity: false,
    completingActivityId: null,
    canAddTimelineNote: false,
    noteBusy: false,
    noteError: null,
    noteSuccessSeq: 0,
    closePreview: null,
    closePreviewError: null,
    closePreviewForbidden: false,
    showNextActivityPrompt: false,
    nextActivityBusy: false,
    nextActivityError: null,
    nextActivityForbidden: false,
    nextActivityValidationDetails: () => [],
    nextActivityInitialType: 'call',
    nextActivitySuccessSeq: 0,
    busy: false,
    error: null,
    errorStatus: null,
    validationDetails: () => [],
    f1InvoiceModuleInstalled: undefined,
    f1ReturnFilterKey: null,
    f1ReturnPage: null,
    f1ReturnScrollTop: 0,
    f1ReturnScrollLeft: 0,
    f1ActiveInvoiceId: null,
    f1InvoiceRows: () => [],
    f1ClientGeneration: undefined,
    f1ReturnKey: null,
    f1PdfLoader: undefined,
    f1ReadActionHost: undefined,
    f1InvoicesTabLabel: 'Счета',
    f1FilterLabel: null,
    draftAttemptLookup: undefined,
    draftAttemptSource: null,
    draftAttemptWorkerId: null,
    draftAttemptBackRoute: null,
    f3DeliveryEnabled: true,
    isLegacyWidget: false,
    draftSaveBeforeExit: undefined,
    settlementSummary: null,
    settlementNowMs: null,
    canReadSettlement: true,
  },
)

const emit = defineEmits<{
  close: []
  moveStage: [payload: { dealId: string; stageId: string; version: number; lostReasonId?: string; idempotencyKey: string }]
  previewClose: [payload: { dealId: string; targetStageId: string; expectedVersion: number }]
  dismissClosePreview: []
  createNextActivity: [payload: { dealId: string; activityType: 'call' | 'meeting' | 'email'; subject: string; startsAt: string; endsAt: string; idempotencyKey: string }]
  dismissNextActivity: []
  requestNextActivity: [kind: 'call' | 'meeting' | 'email']
  timelineFilterChange: [payload: { actionable: boolean | null; source: string | null }]
  timelineLoadMore: []
  timelineRetry: []
  completeActivity: [payload: { activityId: string; idempotencyKey: string }]
  createNote: [payload: { body: string; idempotencyKey: string }]
  createTask: []
  openTask: [id: string]
  openClient: [client: { entityType: 'contact' | 'company'; id: string }]
  linkClient: [client: { entityType: 'contact' | 'company'; id: string }]
  openTimelineEntry: [entry: DealTimelineEntry]
  saveFields: [payload: { dealId: string; version: number; fields: Record<string, unknown>; idempotencyKey: string }]
  refresh: [dealId: string]
  openQuote: [payload: { dealId: string; dealVersion: number }]
  openInvoice: [payload: { target: F1InvoiceOpenTarget; route: HostInvoiceRoute; returnContext: F1DealReturnContext | null; generation: number }]
  openLegacyInvoiceRoute: [payload: { route: HostInvoiceRoute; generation: number }]
  openInvoiceForm: [payload: {
    route: HostInvoiceRoute
    invoice: DealInvoiceLinkItem
    returnContext: F1DealReturnContext | null
    historyMode: 'push' | 'replace'
    confirmInvoiceBlocked: boolean
    generation: number
    mappingVersion: number | null
    effectsCount: 0
    intentsCreated: 0
    draftsCreated: 0
    leasesAcquired: 0
    dispatchesSent: 0
  }]
  closeInvoiceForm: [payload: {
    dealUuid: string
    invoiceId: string | null
    focusTarget: 'row' | 'list' | 'heading' | 'none'
    generation: number
    effectsCount: 0
  }]
  returnFromInvoice: [payload: { dealUuid: string; invoiceId?: string; generation: number }]
  f1NavigationBlocked: [payload: { reason: string; eventName: string }]
  verifiedReturn: [payload: {
    dealUuid: string
    invoiceId: string | null
    filterKey: string | null
    page: number | null
    scrollTop: number
    scrollLeft: number
    focusTarget: 'row' | 'list' | 'heading' | 'none'
    source: 'button' | 'keyboard' | 'event'
    generation: number
    effectsCount: 0
  }]
  requestSavedFilter: [payload: { companyId: string; filterKey: string; generation: number }]
  pdfViewerClosed: [payload: { dealUuid: string; invoiceId: string | null; focusTarget: 'row' | 'list' | 'heading' | 'none'; generation: number; effectsCount: 0 }]
  draftAttemptUpdated: [payload: {
    stage: DraftAttemptStage
    dealUuid: string
    companyId: string | null
    attemptId: string | null
    target: WidgetDraftTarget | null
    rightsVersion: string | number | null
    policyEpoch: number | null
    mappingVersion: number | null
    backRoute: string
    seatAcquired: false
    retryAllowed: false
    postedConfirmed: false
    commandsSent: 0
    effectsCount: 0
  }]
  openVerifiedDraft: [payload: {
    route: HostInvoiceRoute
    target: WidgetDraftTarget
    generation: number
    mappingVersion: number | null
    policyEpoch: number | null
    postedConfirmed: false
    retryAllowed: false
    seatAcquired: false
    commandsSent: 0
    effectsCount: 0
  }]
  exitDraftPrompted: [payload: {
    dealUuid: string
    fromCompanyId: string | null
    toCompanyId: string | null
    hasAcceptedAttempt: boolean
    commandsSent: 0
    effectsCount: 0
  }]
  exitDraftResolved: [payload: {
    decision: DraftExitDecision
    dealUuid: string
    fromCompanyId: string | null
    toCompanyId: string | null
    serverAttemptPreserved: boolean
    attemptId: string | null
    rightsVersion: string | number | null
    localInputCleared: boolean
    commandsSent: number
    effectsCount: 0
  }]
  exitDraftRevoked: [payload: {
    dealUuid: string
    fromCompanyId: string | null
    rightsVersion: string | number | null
    serverAttemptPreserved: boolean
    localInputCleared: true
    disclosedFieldsCount: 0
    commandsSent: 0
    effectsCount: 0
  }]
  refreshSettlement: [payload: { dealUuid: string; fromPage: 1; reason: string | null; effectsCount: 0 }]
  dirtyChange: [dirty: boolean]
}>()

const session = useSessionStore()

const heading = ref<HTMLElement | null>(null)
const f1HostRef = ref<HTMLElement | null>(null)
const f1ListRef = ref<HTMLElement | null>(null)
const f1BlockedNotice = ref<string | null>(null)
const f2FormState = ref<'idle' | 'open' | 'blocked'>('idle')
const f2FormInvoice = ref<DealInvoiceLinkItem | null>(null)
const f2FormNotice = ref<string | null>(null)
const f2FormReturnKey = ref<string | null>(null)
const f2FormHistoryMode = ref<'push' | 'replace' | null>(null)
const f2FormMappingVersion = ref<number | null>(null)
const f2FormOpenedFromAttempt = ref(false)
const draftOpenBtnRef = ref<HTMLElement | null>(null)
const draftP3InputRef = ref<HTMLInputElement | null>(null)
const draftP3Note = ref<string>('')
const draftP3Dirty = ref(false)
const exitDialogOpen = ref(false)
const pendingExitCompanyId = ref<string | null>(null)
const exitBusy = ref(false)
const exitNotice = ref<string | null>(null)
const exitNoticeType = ref<'info' | 'warning' | 'error'>('info')
let exitAbortController: AbortController | null = null
let exitSaveSeq = 0
let allowNextScopeSwitchOnce = false
let unregisterScopeSwitchGuard: (() => void) | null = null
const draftAttemptState = ref<DraftAttemptStage>('idle')
const draftAttemptMessage = ref<string | null>(null)
const draftAttemptId = ref<string | null>(null)
const draftAttemptTarget = ref<WidgetDraftTarget | null>(null)
const draftAttemptRightsVersion = ref<string | number | null>(null)
const draftAttemptLastBackRoute = ref<string>('/sales/deals')
let draftAttemptAbortController: AbortController | null = null
let draftAttemptSeq = 0
let lastDraftAttemptScopeKey: string | null = null
const FORBIDDEN_TAB_LOOKUP_KEYS: ReadonlySet<string> = new Set([
  'attemptkey',
  'attempt_key',
  'k4',
  'bodydigestsha256',
  'body_digest_sha256',
  'h4',
  'basiskeysha256',
  'basis_key_sha256',
  'token',
  'ticket',
  'launchtoken',
  'launch_token',
  'sessionid',
  'session_id',
])
const DRAFT_DOC_ID_RE = /^[a-z]{3,4}_[0-7][0-9A-HJKMNP-TV-Z]{25}$|^[A-Za-z0-9_-]{1,128}$/
const DRAFT_RECEIPT_ID_RE = /^(rcp|cmd)_[0-9A-HJKMNP-TV-Z]{26}$|^[A-Za-z0-9_-]{1,128}$/
const DRAFT_BACK_ROUTE_RE = /^\/(?:sales|crm)(?:\/[A-Za-z0-9._~:/?#[\]@!$&'()*+,;=-]*)?$/
const pdfState = ref<F1PdfViewerState>('idle')
const pdfMessage = ref<string | null>(null)
const pdfObjectUrl = ref<string | null>(null)
const pdfInvoiceId = ref<string | null>(null)
const pdfRevision = ref<string | null>(null)
const pdfSnapshot = ref<string | null>(null)
let pdfAbortController: AbortController | null = null
let pdfRequestSeq = 0
let lastPdfInvoiceId: string | null = null
const pickingClient = ref(false)
const picked = ref(emptyClientPickerValue())
const pendingLostStageId = ref<string | null>(null)
const selectedLostReasonId = ref<string>('')
const pendingRequiredStage = ref<DealStageSummary | null>(null)
const missingFieldNames = ref<string[]>([])
const editTitle = ref<string>('')
const editAmount = ref<string>('')
const fieldsDirty = ref(false)
const localFieldError = ref<string | null>(null)
const lostReasonError = ref<string | null>(null)
const mobileTab = ref<'data' | 'history' | 'items'>('data')

const patchIdempotencyKey = ref<string | null>(null)
const stageIdempotencyKey = ref<string | null>(null)
const stageIdempotencyTarget = ref<string | null>(null)
const lostIdempotencyKey = ref<string | null>(null)
const closeIdempotencyKey = ref<string | null>(null)

const isF1ModuleEnabled = computed(() =>
  props.f1InvoiceModuleInstalled !== undefined
    ? props.f1InvoiceModuleInstalled
    : routeInstalled(AIFINA_HOST_INVOICES_PREFIX),
)

type F1InvoiceListState = 'idle' | 'loading' | 'ready' | 'empty' | 'forbidden' | 'unavailable' | 'conflict' | 'error'

const f1LoadedRows = ref<DealInvoiceLinkItem[]>([])
const f1NextCursor = ref<string | null>(null)
const f1ListState = ref<F1InvoiceListState>('idle')
const f1ListError = ref<string | null>(null)
let f1ListSeq = 0
let f1ListAbortController: AbortController | null = null
const f1SeenCursors = new Set<string>()

const displayInvoiceRows = computed<readonly DealInvoiceLinkItem[]>(() =>
  props.f1ReadActionHost ? f1LoadedRows.value : props.f1InvoiceRows,
)

function clearF1LoadedList(nextState: F1InvoiceListState = 'idle', message: string | null = null): void {
  ++f1ListSeq
  if (f1ListAbortController) {
    f1ListAbortController.abort()
    f1ListAbortController = null
  }
  f1LoadedRows.value = []
  f1NextCursor.value = null
  f1SeenCursors.clear()
  f1ListState.value = nextState
  f1ListError.value = message
}

function normalizeC28InvoiceRow(raw: unknown): DealInvoiceLinkItem | null {
  if (!raw || typeof raw !== 'object') return null
  const r = raw as Record<string, unknown>
  const invoiceId = typeof r.invoiceId === 'string' ? r.invoiceId.trim() : ''
  const number = typeof r.number === 'string' ? r.number.trim() : ''
  if (!invoiceId || !/^[A-Za-z0-9_-]{1,128}$/.test(invoiceId) || !number) return null
  const balanceObj = r.balance && typeof r.balance === 'object' ? (r.balance as Record<string, unknown>) : null
  const balanceMinor =
    balanceObj && (typeof balanceObj.minor === 'string' || typeof balanceObj.minor === 'number')
      ? balanceObj.minor
      : typeof r.balanceMinor === 'string' || typeof r.balanceMinor === 'number'
        ? r.balanceMinor
        : undefined
  const currency =
    balanceObj && typeof balanceObj.currency === 'string'
      ? balanceObj.currency
      : typeof r.currency === 'string'
        ? r.currency
        : undefined
  const allowedActions = Array.isArray(r.allowedActions)
    ? r.allowedActions.filter((a): a is string => typeof a === 'string')
    : undefined
  return {
    invoiceId,
    number,
    ...(typeof r.date === 'string' ? { date: r.date } : {}),
    ...(typeof r.status === 'string' ? { status: r.status } : {}),
    ...(typeof r.revision === 'string' ? { revision: r.revision } : {}),
    ...(typeof r.snapshot === 'string' ? { snapshot: r.snapshot } : {}),
    ...(balanceMinor !== undefined ? { balanceMinor } : {}),
    ...(currency !== undefined ? { currency } : {}),
    ...(allowedActions !== undefined ? { allowedActions } : {}),
  }
}

function extractC28ListPayload(data: unknown): { items: DealInvoiceLinkItem[]; nextCursor: string | null } {
  if (!data || typeof data !== 'object') return { items: [], nextCursor: null }
  const root = data as Record<string, unknown>
  const container =
    root.data && typeof root.data === 'object' && !Array.isArray(root.data)
      ? (root.data as Record<string, unknown>)
      : root
  const rawList = Array.isArray(container.invoices)
    ? container.invoices
    : Array.isArray(container.rows)
      ? container.rows
      : []
  const items: DealInvoiceLinkItem[] = []
  for (const raw of rawList) {
    const normalized = normalizeC28InvoiceRow(raw)
    if (normalized) items.push(normalized)
  }
  const nextCursor =
    typeof container.nextCursor === 'string' && container.nextCursor.trim().length > 0
      ? container.nextCursor.trim()
      : null
  return { items, nextCursor }
}

async function loadDealInvoicesViaC28(options: { cursor?: string; append?: boolean } = {}): Promise<boolean> {
  if (!props.f1ReadActionHost) return false
  if (props.forbidden || !props.deal || !isF1ModuleEnabled.value) {
    clearF1LoadedList('unavailable', 'Список счетов недоступен для текущей сделки или роли.')
    clearPdfViewer('idle', null)
    return false
  }
  const cursor = options.cursor?.trim() || undefined
  const append = Boolean(options.append && cursor)
  if (append && cursor && f1SeenCursors.has(cursor)) {
    f1ListState.value = 'conflict'
    f1ListError.value = 'Повтор курсора списка счетов. Повторите загрузку с начала.'
    emit('f1NavigationBlocked', { reason: 'repeated_cursor', eventName: 'invoice-list' })
    return false
  }
  if (!append) {
    clearF1LoadedList('loading', null)
  } else {
    f1ListState.value = 'loading'
    f1ListError.value = null
  }
  const seq = ++f1ListSeq
  const dealId = props.deal.id
  const activeGeneration = currentF1Generation()
  const expectedCompany = session.activeCompanyId
  const expectedRole = session.activeRoleId
  const scopeKey = JSON.stringify([
    session.activeAccountId,
    session.activeCompanyId,
    session.activeRoleId,
    session.sessionEpoch,
    session.contextEpoch,
  ])
  if (f1ListAbortController) f1ListAbortController.abort()
  const controller = new AbortController()
  f1ListAbortController = controller
  if (cursor) f1SeenCursors.add(cursor)

  const res = await props.f1ReadActionHost.dispatch(
    {
      callId: `deal-invoices-${dealId}-${activeGeneration}-${seq}`,
      generation: activeGeneration,
      scopeKey,
      receiver: 'form',
      operation: 'invoice.list',
      dealUuid: dealId,
      ...(cursor ? { cursor } : {}),
      limit: 50,
    },
    { signal: controller.signal },
  )
  if (
    seq !== f1ListSeq ||
    controller.signal.aborted ||
    props.deal?.id !== dealId ||
    currentF1Generation() !== activeGeneration ||
    session.activeCompanyId !== expectedCompany ||
    session.activeRoleId !== expectedRole ||
    !res
  ) {
    return false
  }
  if (res.status === 'ok') {
    const parsed = extractC28ListPayload(res.data)
    if (append) {
      const existingIds = new Set(f1LoadedRows.value.map((r) => r.invoiceId))
      f1LoadedRows.value = [
        ...f1LoadedRows.value,
        ...parsed.items.filter((r) => !existingIds.has(r.invoiceId)),
      ]
    } else {
      f1LoadedRows.value = parsed.items
    }
    f1NextCursor.value = parsed.nextCursor
    f1ListState.value = f1LoadedRows.value.length > 0 ? 'ready' : 'empty'
    f1ListError.value = null
    return true
  }
  if (res.status === 'receiver_unavailable') {
    clearPdfViewer('idle', null)
    clearF1LoadedList('unavailable', res.message || 'Получатель чтения отключён. Возврат к сделке.')
    emit('f1NavigationBlocked', { reason: 'receiver_unavailable', eventName: 'invoice-list' })
    return false
  }
  if (res.status === 'error' && (res.httpStatus === 401 || res.httpStatus === 403)) {
    clearPdfViewer('idle', null)
    clearF1LoadedList('forbidden', 'Нет прав для просмотра счетов. Обратитесь к администратору.')
    emit('f1NavigationBlocked', { reason: 'invoice_list_forbidden', eventName: 'invoice-list' })
    return false
  }
  if (res.status === 'error' && res.httpStatus === 409) {
    clearPdfViewer('idle', null)
    clearF1LoadedList('conflict', 'Конфликт версий списка счетов. Повторите загрузку с начала.')
    return false
  }
  if (res.status === 'cancelled') {
    return false
  }
  clearPdfViewer('idle', null)
  clearF1LoadedList('error', res.message || 'Не удалось загрузить список счетов.')
  return false
}

function currentF1Scope(): F1ScopeDescriptor {
  return {
    accountId: session.activeAccountId,
    companyId: session.activeCompanyId,
    roleId: session.activeRoleId,
    userId: session.identity?.id ?? null,
    sessionEpoch: session.sessionEpoch,
  }
}

function currentF2Scope(): F1ScopeDescriptor {
  return {
    ...currentF1Scope(),
    mappingVersion: session.mappingVersion,
  }
}

function clearF2ReadForm(nextState: 'idle' | 'blocked' = 'idle', notice: string | null = null): void {
  f2FormState.value = nextState
  f2FormInvoice.value = null
  f2FormNotice.value = notice
  f2FormReturnKey.value = null
  f2FormHistoryMode.value = null
  f2FormMappingVersion.value = null
  f2FormOpenedFromAttempt.value = false
}

function sanitizeDraftBackRoute(raw?: string | null): string {
  if (typeof raw !== 'string') return '/sales/deals'
  const trimmed = raw.trim()
  if (!trimmed || trimmed.startsWith('//') || !DRAFT_BACK_ROUTE_RE.test(trimmed)) return '/sales/deals'
  if (trimmed.includes('..') || /[\u0000-\u001f\u007f\\]/.test(trimmed)) return '/sales/deals'
  return trimmed
}

function resolvedDraftAttemptSource(): DraftAttemptSourceRef | null {
  if (props.draftAttemptSource?.sourceKind && props.draftAttemptSource?.sourceId) {
    return Object.freeze({
      sourceKind: props.draftAttemptSource.sourceKind.trim(),
      sourceId: props.draftAttemptSource.sourceId.trim(),
      ...(props.draftAttemptSource.settlementPartId
        ? { settlementPartId: props.draftAttemptSource.settlementPartId.trim() }
        : {}),
    })
  }
  if (props.deal?.sourceRef?.type && props.deal?.sourceRef?.id) {
    return Object.freeze({
      sourceKind: props.deal.sourceRef.type.trim(),
      sourceId: props.deal.sourceRef.id.trim(),
    })
  }
  if (props.deal?.id) {
    return Object.freeze({
      sourceKind: 'crm.deal',
      sourceId: props.deal.id,
    })
  }
  return null
}

function currentDraftAttemptScopeKey(): string | null {
  if (
    !props.deal ||
    !session.activeAccountId ||
    !session.activeCompanyId ||
    !session.activeRoleId ||
    session.protectedViewHidden
  ) {
    return null
  }
  const src = resolvedDraftAttemptSource()
  if (!src) return null
  return JSON.stringify([
    session.activeAccountId,
    session.activeCompanyId,
    session.activeRoleId,
    session.identity?.id ?? null,
    session.sessionEpoch,
    session.contextEpoch,
    session.mappingVersion ?? null,
    session.policyEpoch ?? null,
    session.grantEpoch ?? null,
    props.deal.id,
    src.sourceKind,
    src.sourceId,
    src.settlementPartId ?? null,
  ])
}

function abortDraftAttemptRequest(): void {
  ++draftAttemptSeq
  if (draftAttemptAbortController) {
    draftAttemptAbortController.abort()
    draftAttemptAbortController = null
  }
}

function resetDraftAttemptView(nextState: DraftAttemptStage = 'idle', message: string | null = null): void {
  abortDraftAttemptRequest()
  draftAttemptState.value = nextState
  draftAttemptMessage.value = message
  draftAttemptId.value = null
  draftAttemptTarget.value = null
  draftAttemptRightsVersion.value = null
  draftAttemptLastBackRoute.value = sanitizeDraftBackRoute(props.draftAttemptBackRoute)
}

function applyDraftAttemptEntry(entry: PersistedDraftAttemptEntry): void {
  draftAttemptState.value = entry.stage
  draftAttemptMessage.value = entry.message
  draftAttemptId.value = entry.attemptId
  draftAttemptTarget.value = entry.target
  draftAttemptRightsVersion.value = entry.rightsVersion
  draftAttemptLastBackRoute.value = entry.backRoute
}

function persistAndEmitDraftAttempt(
  scopeKey: string | null,
  next: Omit<PersistedDraftAttemptEntry, 'scopeKey' | 'updatedAt'>,
): void {
  const entry: PersistedDraftAttemptEntry = Object.freeze({
    ...next,
    scopeKey: scopeKey ?? '',
    updatedAt: Date.now(),
  })
  if (scopeKey && next.stage !== 'idle') {
    pendingDraftAttemptRegistry.set(scopeKey, entry)
  }
  applyDraftAttemptEntry(entry)
  emit('draftAttemptUpdated', {
    stage: entry.stage,
    dealUuid: entry.dealUuid,
    companyId: entry.companyId || null,
    attemptId: entry.attemptId,
    target: entry.target,
    rightsVersion: entry.rightsVersion,
    policyEpoch: entry.policyEpoch,
    mappingVersion: entry.mappingVersion,
    backRoute: entry.backRoute,
    seatAcquired: false,
    retryAllowed: false,
    postedConfirmed: false,
    commandsSent: 0,
    effectsCount: 0,
  })
}

function restoreDraftAttemptFromRegistry(): void {
  ensureDraftAttemptCleanupRegistered()
  const scopeKey = currentDraftAttemptScopeKey()
  if (!scopeKey) {
    lastDraftAttemptScopeKey = null
    resetDraftAttemptView('idle', null)
    return
  }
  lastDraftAttemptScopeKey = scopeKey
  const saved = pendingDraftAttemptRegistry.get(scopeKey)
  if (
    saved &&
    saved.companyId === session.activeCompanyId &&
    saved.accountId === session.activeAccountId &&
    saved.roleId === session.activeRoleId &&
    saved.mappingVersion === (session.mappingVersion ?? null) &&
    saved.policyEpoch === (session.policyEpoch ?? null) &&
    saved.grantEpoch === (session.grantEpoch ?? null) &&
    saved.dealUuid === props.deal?.id
  ) {
    applyDraftAttemptEntry(saved)
    return
  }
  resetDraftAttemptView('idle', null)
}

const hasActiveDraftOrAttempt = computed(
  () =>
    draftP3Dirty.value ||
    fieldsDirty.value ||
    draftAttemptState.value === 'checking' ||
    draftAttemptState.value === 'pending' ||
    draftAttemptState.value === 'unknown',
)

const hasAcceptedPendingAttempt = computed(
  () =>
    draftAttemptId.value !== null &&
    (draftAttemptState.value === 'checking' ||
      draftAttemptState.value === 'pending' ||
      draftAttemptState.value === 'unknown'),
)

const isDraftWriteBlocked = computed(
  () => props.isLegacyWidget || !props.f3DeliveryEnabled || settlementFinancialCommandsDisabled.value,
)

function syncDraftP3ToRegistry(): void {
  ensureDraftAttemptCleanupRegistered()
  const scopeKey = currentDraftAttemptScopeKey()
  if (!scopeKey || !props.deal || !session.activeCompanyId) return
  if (!draftP3Dirty.value && !exitDialogOpen.value) {
    pendingDraftInputRegistry.delete(scopeKey)
    return
  }
  pendingDraftInputRegistry.set(scopeKey, Object.freeze({
    scopeKey,
    companyId: session.activeCompanyId,
    dealUuid: props.deal.id,
    draftNote: draftP3Note.value,
    dirty: draftP3Dirty.value,
    pendingExitTargetCompanyId: pendingExitCompanyId.value,
  }))
}

function restoreDraftP3FromRegistry(): void {
  ensureDraftAttemptCleanupRegistered()
  const scopeKey = currentDraftAttemptScopeKey()
  if (!scopeKey || !props.deal || !session.activeCompanyId) {
    draftP3Note.value = ''
    draftP3Dirty.value = false
    exitDialogOpen.value = false
    pendingExitCompanyId.value = null
    return
  }
  const saved = pendingDraftInputRegistry.get(scopeKey)
  if (saved && saved.companyId === session.activeCompanyId && saved.dealUuid === props.deal.id) {
    draftP3Note.value = saved.draftNote
    draftP3Dirty.value = saved.dirty
    pendingExitCompanyId.value = saved.pendingExitTargetCompanyId
    exitDialogOpen.value = saved.pendingExitTargetCompanyId !== null
    return
  }
  draftP3Note.value = ''
  draftP3Dirty.value = false
  pendingExitCompanyId.value = null
  exitDialogOpen.value = false
}

function abortExitSaveRequest(): void {
  ++exitSaveSeq
  if (exitAbortController) {
    exitAbortController.abort()
    exitAbortController = null
  }
  exitBusy.value = false
}

function clearLocalDraftInput(options?: { readonly clearRegistry?: boolean }): void {
  abortExitSaveRequest()
  draftP3Note.value = ''
  draftP3Dirty.value = false
  editTitle.value = props.deal?.title ?? ''
  editAmount.value =
    props.deal?.amount_minor !== undefined && props.deal?.amount_minor !== null
      ? String(props.deal.amount_minor)
      : ''
  fieldsDirty.value = false
  patchIdempotencyKey.value = null
  exitDialogOpen.value = false
  pendingExitCompanyId.value = null
  exitNotice.value = null
  if (options?.clearRegistry !== false) {
    pendingDraftInputRegistry.clear()
  }
}

function onDraftP3Input(value: string): boolean {
  if (props.isLegacyWidget) {
    emit('f1NavigationBlocked', { reason: 'legacy_widget_read_only', eventName: 'draft-p3-input' })
    return false
  }
  if (props.forbidden || session.protectedViewHidden || !session.activeCompanyId) {
    return false
  }
  draftP3Note.value = value
  draftP3Dirty.value = true
  exitNotice.value = null
  syncDraftP3ToRegistry()
  emit('dirtyChange', true)
  return true
}

function requestCompanySwitchWithDraftCheck(targetCompanyId: string | null): boolean {
  if (!hasActiveDraftOrAttempt.value) {
    return true
  }
  if (props.deal && targetCompanyId && targetCompanyId === session.activeCompanyId) {
    return true
  }
  pendingExitCompanyId.value = targetCompanyId ?? 'other_company'
  exitDialogOpen.value = true
  exitNotice.value = null
  syncDraftP3ToRegistry()
  if (props.deal) {
    emit('exitDraftPrompted', {
      dealUuid: props.deal.id,
      fromCompanyId: session.activeCompanyId,
      toCompanyId: targetCompanyId,
      hasAcceptedAttempt: hasAcceptedPendingAttempt.value,
      commandsSent: 0,
      effectsCount: 0,
    })
  }
  return false
}

async function cancelCompanySwitch(): Promise<void> {
  abortExitSaveRequest()
  const targetCompanyId = pendingExitCompanyId.value
  exitDialogOpen.value = false
  pendingExitCompanyId.value = null
  exitNotice.value = null
  syncDraftP3ToRegistry()
  if (props.deal) {
    emit('exitDraftResolved', {
      decision: 'cancel',
      dealUuid: props.deal.id,
      fromCompanyId: session.activeCompanyId,
      toCompanyId: targetCompanyId,
      serverAttemptPreserved: hasAcceptedPendingAttempt.value,
      attemptId: draftAttemptId.value,
      rightsVersion: draftAttemptRightsVersion.value ?? session.policyEpoch ?? null,
      localInputCleared: false,
      commandsSent: 0,
      effectsCount: 0,
    })
  }
  await nextTick()
  draftP3InputRef.value?.focus()
}

function confirmDiscardDraftExit(): void {
  const targetCompanyId = pendingExitCompanyId.value
  const hadAttempt = draftAttemptId.value !== null
  const preservedAttemptId = draftAttemptId.value
  const rightsVersion = draftAttemptRightsVersion.value ?? session.policyEpoch ?? null
  clearLocalDraftInput({ clearRegistry: true })
  allowNextScopeSwitchOnce = true
  if (props.deal) {
    emit('exitDraftResolved', {
      decision: 'discard',
      dealUuid: props.deal.id,
      fromCompanyId: session.activeCompanyId,
      toCompanyId: targetCompanyId,
      serverAttemptPreserved: hadAttempt,
      attemptId: preservedAttemptId,
      rightsVersion,
      localInputCleared: true,
      commandsSent: 0,
      effectsCount: 0,
    })
  }
  emit('dirtyChange', false)
}

function leaveAttemptForReconciliation(): void {
  const targetCompanyId = pendingExitCompanyId.value
  const preservedAttemptId = draftAttemptId.value
  const rightsVersion = draftAttemptRightsVersion.value ?? session.policyEpoch ?? null
  clearLocalDraftInput({ clearRegistry: true })
  allowNextScopeSwitchOnce = true
  if (props.deal) {
    emit('exitDraftResolved', {
      decision: 'leave_for_reconciliation',
      dealUuid: props.deal.id,
      fromCompanyId: session.activeCompanyId,
      toCompanyId: targetCompanyId,
      serverAttemptPreserved: preservedAttemptId !== null,
      attemptId: preservedAttemptId,
      rightsVersion,
      localInputCleared: true,
      commandsSent: 0,
      effectsCount: 0,
    })
  }
  emit('dirtyChange', false)
}

async function saveDraftAndWaitBeforeExit(): Promise<boolean> {
  if (props.isLegacyWidget) {
    exitNoticeType.value = 'warning'
    exitNotice.value = 'Старый виджет работает только на чтение: запись запрещена.'
    emit('f1NavigationBlocked', { reason: 'legacy_widget_read_only', eventName: 'draft-save-exit' })
    return false
  }
  if (!props.f3DeliveryEnabled) {
    exitNoticeType.value = 'warning'
    exitNotice.value = hasAcceptedPendingAttempt.value
      ? 'Доставка F3 отключена: попытка o4 на паузе, новых документов нет.'
      : 'Доставка F3 отключена: новые отправки остановлены.'
    emit('f1NavigationBlocked', { reason: 'f3_delivery_disabled', eventName: 'draft-save-exit' })
    return false
  }
  if (settlementFinancialCommandsDisabled.value) {
    const reasonState = settlementView.value?.state ?? 'unavailable'
    exitNoticeType.value = 'warning'
    exitNotice.value =
      reasonState === 'offline'
        ? 'Нет связи со сверкой: финансовые команды заблокированы до восстановления.'
        : reasonState === 'revoked'
          ? 'Доступ к сводке расчётов ограничен: финансовые команды заблокированы.'
          : reasonState === 'stale'
            ? 'Данные сверки устарели: финансовые команды заблокированы до обновления.'
            : 'Сводка расчётов неполная или конфликтует: финансовые команды заблокированы.'
    emit('f1NavigationBlocked', { reason: `settlement_${reasonState}`, eventName: 'draft-save-exit' })
    return false
  }
  if (
    !props.draftSaveBeforeExit ||
    !props.deal ||
    props.forbidden ||
    session.protectedViewHidden ||
    !session.activeAccountId ||
    !session.activeCompanyId ||
    !session.activeRoleId
  ) {
    exitNoticeType.value = 'warning'
    exitNotice.value = 'Сохранение недоступно. Отмените уход или выйдите без отправки.'
    return false
  }

  const expectedDealId = props.deal.id
  const expectedCompany = session.activeCompanyId
  const expectedRole = session.activeRoleId
  const expectedAccount = session.activeAccountId
  const expectedPolicyEpoch = session.policyEpoch ?? null
  const expectedMapping = session.mappingVersion ?? null
  const expectedContextEpoch = session.contextEpoch
  const targetCompanyId = pendingExitCompanyId.value

  abortExitSaveRequest()
  const seq = exitSaveSeq
  const controller = new AbortController()
  exitAbortController = controller
  exitBusy.value = true
  exitNotice.value = null

  const isCurrent = () =>
    seq === exitSaveSeq &&
    !controller.signal.aborted &&
    !session.protectedViewHidden &&
    props.deal?.id === expectedDealId &&
    session.activeAccountId === expectedAccount &&
    session.activeCompanyId === expectedCompany &&
    session.activeRoleId === expectedRole &&
    (session.policyEpoch ?? null) === expectedPolicyEpoch &&
    (session.mappingVersion ?? null) === expectedMapping &&
    session.contextEpoch === expectedContextEpoch

  try {
    const res = await props.draftSaveBeforeExit(
      {
        dealUuid: expectedDealId,
        source: resolvedDraftAttemptSource(),
        companyId: expectedCompany,
        roleId: expectedRole,
        accountId: expectedAccount,
        policyEpoch: expectedPolicyEpoch,
        mappingVersion: expectedMapping,
        draftNote: draftP3Note.value,
      },
      controller.signal,
    )
    if (!isCurrent()) {
      return false
    }
    if (res.companyId && res.companyId !== expectedCompany) {
      exitNoticeType.value = 'warning'
      exitNotice.value = 'Старый ответ другой компании скрыт.'
      emit('f1NavigationBlocked', { reason: 'company_mismatch', eventName: 'draft-save-exit' })
      return false
    }
    if (
      res.policyEpoch !== undefined &&
      res.policyEpoch !== null &&
      expectedPolicyEpoch !== null &&
      res.policyEpoch !== expectedPolicyEpoch
    ) {
      exitNoticeType.value = 'warning'
      exitNotice.value = 'Права изменились. Старый ответ скрыт.'
      emit('f1NavigationBlocked', { reason: 'stale_policy_epoch', eventName: 'draft-save-exit' })
      return false
    }
    if (res.status === 'confirmed') {
      clearLocalDraftInput({ clearRegistry: true })
      allowNextScopeSwitchOnce = true
      emit('exitDraftResolved', {
        decision: 'saved_in_origin',
        dealUuid: expectedDealId,
        fromCompanyId: expectedCompany,
        toCompanyId: targetCompanyId,
        serverAttemptPreserved: true,
        attemptId: res.attemptId ?? draftAttemptId.value,
        rightsVersion: expectedPolicyEpoch,
        localInputCleared: true,
        commandsSent: 1,
        effectsCount: 0,
      })
      emit('dirtyChange', false)
      return true
    }
    if (res.status === 'pending_reconciliation') {
      exitNoticeType.value = 'info'
      exitNotice.value = res.message || 'Попытка принята и остаётся на сверке в исходной компании.'
      return false
    }
    exitNoticeType.value = res.status === 'forbidden' ? 'error' : 'warning'
    exitNotice.value = res.message || 'Сохранение не подтверждено. Повторная команда не отправлена.'
    return false
  } catch {
    if (!isCurrent()) return false
    exitNoticeType.value = 'warning'
    exitNotice.value = 'Не удалось дождаться подтверждения. Вы можете оставить попытку на сверке.'
    return false
  } finally {
    if (exitAbortController === controller) {
      exitAbortController = null
    }
    exitBusy.value = false
  }
}

function purgeDraftAttemptsForContextChange(): void {
  // Never keep A's attempt state across company/role/mapping/policyEpoch/grantEpoch/session switches.
  const hadLocalInput = draftP3Dirty.value || fieldsDirty.value || exitDialogOpen.value
  const hadAttempt = draftAttemptId.value !== null
  const prevDealId = props.deal?.id ?? null
  const prevCompany = session.activeCompanyId
  const prevRights = draftAttemptRightsVersion.value ?? session.policyEpoch ?? null
  clearPendingDraftAttemptRegistry()
  lastDraftAttemptScopeKey = null
  resetDraftAttemptView('idle', null)
  clearLocalDraftInput({ clearRegistry: true })
  if (hadLocalInput && prevDealId && (session.protectedViewHidden || props.forbidden)) {
    emit('exitDraftRevoked', {
      dealUuid: prevDealId,
      fromCompanyId: prevCompany,
      rightsVersion: prevRights,
      serverAttemptPreserved: hadAttempt,
      localInputCleared: true,
      disclosedFieldsCount: 0,
      commandsSent: 0,
      effectsCount: 0,
    })
  }
}

async function reconcilePendingDraftAttempt(callerOptions?: Record<string, unknown>): Promise<boolean> {
  ensureDraftAttemptCleanupRegistered()
  // Reject any attempt to pass k4/attemptKey/h4/tokens from browser tab, DOM, or query params.
  if (callerOptions && typeof callerOptions === 'object') {
    for (const key of Object.keys(callerOptions)) {
      if (FORBIDDEN_TAB_LOOKUP_KEYS.has(key.toLowerCase())) {
        emit('f1NavigationBlocked', { reason: 'tab_key_forbidden', eventName: 'draft-attempt-lookup' })
        return false
      }
    }
  }
  const backRoute = sanitizeDraftBackRoute(props.draftAttemptBackRoute)
  if (props.forbidden || !props.deal || !isF1ModuleEnabled.value || session.protectedViewHidden) {
    resetDraftAttemptView('forbidden', 'Уточнение результата недоступно для текущей сделки или роли.')
    emit('f1NavigationBlocked', { reason: 'attempt_lookup_forbidden', eventName: 'draft-attempt-lookup' })
    return false
  }
  if (!session.activeAccountId || !session.activeCompanyId || !session.activeRoleId) {
    resetDraftAttemptView('forbidden', 'Выберите компанию и роль для уточнения результата.')
    emit('f1NavigationBlocked', { reason: 'scope_missing', eventName: 'draft-attempt-lookup' })
    return false
  }
  const source = resolvedDraftAttemptSource()
  if (!source) {
    resetDraftAttemptView('unavailable', 'Источник сделки не определён для сверки попытки.')
    emit('f1NavigationBlocked', { reason: 'attempt_source_missing', eventName: 'draft-attempt-lookup' })
    return false
  }
  if (!props.draftAttemptLookup) {
    resetDraftAttemptView('unavailable', 'Сервис сверки попыток недоступен.')
    emit('f1NavigationBlocked', { reason: 'attempt_lookup_unavailable', eventName: 'draft-attempt-lookup' })
    return false
  }

  const scopeKey = currentDraftAttemptScopeKey()
  if (!scopeKey) return false
  lastDraftAttemptScopeKey = scopeKey

  const expectedAccount = session.activeAccountId
  const expectedCompany = session.activeCompanyId
  const expectedRole = session.activeRoleId
  const expectedDealId = props.deal.id
  const expectedMapping = session.mappingVersion ?? null
  const expectedPolicyEpoch = session.policyEpoch ?? null
  const expectedGrantEpoch = session.grantEpoch ?? null
  const expectedSessionEpoch = session.sessionEpoch
  const expectedContextEpoch = session.contextEpoch
  const expectedGeneration = currentF1Generation()

  abortDraftAttemptRequest()
  const seq = draftAttemptSeq
  const controller = new AbortController()
  draftAttemptAbortController = controller

  const baseEntry = {
    accountId: expectedAccount,
    companyId: expectedCompany,
    roleId: expectedRole,
    mappingVersion: expectedMapping,
    policyEpoch: expectedPolicyEpoch,
    grantEpoch: expectedGrantEpoch,
    dealUuid: expectedDealId,
    source,
    seatAcquired: false as const,
    retryAllowed: false as const,
    postedConfirmed: false as const,
    backRoute,
  }

  // First state is ALWAYS "Уточняем результат" before awaiting server response (Z289).
  persistAndEmitDraftAttempt(scopeKey, {
    ...baseEntry,
    stage: 'checking',
    message: 'Уточняем результат',
    attemptId: draftAttemptId.value,
    target: null,
    rightsVersion: draftAttemptRightsVersion.value,
    lastHttpStatus: null,
    lastErrorCode: null,
  })

  const isCurrent = () =>
    seq === draftAttemptSeq &&
    !controller.signal.aborted &&
    !session.protectedViewHidden &&
    props.deal?.id === expectedDealId &&
    session.activeAccountId === expectedAccount &&
    session.activeCompanyId === expectedCompany &&
    session.activeRoleId === expectedRole &&
    (session.mappingVersion ?? null) === expectedMapping &&
    (session.policyEpoch ?? null) === expectedPolicyEpoch &&
    (session.grantEpoch ?? null) === expectedGrantEpoch &&
    session.sessionEpoch === expectedSessionEpoch &&
    session.contextEpoch === expectedContextEpoch &&
    currentF1Generation() === expectedGeneration

  const request: DraftAttemptLookupRequest = Object.freeze({
    dealUuid: expectedDealId,
    source,
    accountId: expectedAccount,
    companyId: expectedCompany,
    roleId: expectedRole,
    mappingVersion: expectedMapping,
    policyEpoch: expectedPolicyEpoch,
    grantEpoch: expectedGrantEpoch,
    generation: expectedGeneration,
    ...(props.draftAttemptWorkerId ? { workerId: props.draftAttemptWorkerId } : {}),
    reconcile: true,
  })

  try {
    const res = await props.draftAttemptLookup(request, controller.signal)
    if (!isCurrent()) {
      return false
    }

    const resBackRoute = sanitizeDraftBackRoute(res.backRoute ?? backRoute)
    const resRights = res.rightsVersion ?? expectedPolicyEpoch ?? null
    const safeAttemptId =
      typeof res.attemptId === 'string' && /^[A-Za-z0-9._:-]{1,128}$/.test(res.attemptId.trim())
        ? res.attemptId.trim()
        : null

    // Enforce strict company, deal, mapping, and policyEpoch binding on the server response (Z292).
    if (res.companyId && res.companyId !== expectedCompany) {
      persistAndEmitDraftAttempt(scopeKey, {
        ...baseEntry,
        backRoute: resBackRoute,
        stage: 'stale_epoch',
        message: 'Старый ответ другой компании скрыт. Выполните новое чтение в текущей компании.',
        attemptId: null,
        target: null,
        rightsVersion: resRights,
        lastHttpStatus: res.httpStatus ?? 409,
        lastErrorCode: 'company_mismatch',
      })
      emit('f1NavigationBlocked', { reason: 'company_mismatch', eventName: 'draft-attempt-lookup' })
      return false
    }
    if (res.dealId && res.dealId !== expectedDealId) {
      persistAndEmitDraftAttempt(scopeKey, {
        ...baseEntry,
        backRoute: resBackRoute,
        stage: 'conflict',
        message: 'Ответ относится к другой сделке и скрыт.',
        attemptId: null,
        target: null,
        rightsVersion: resRights,
        lastHttpStatus: res.httpStatus ?? 409,
        lastErrorCode: 'deal_mismatch',
      })
      emit('f1NavigationBlocked', { reason: 'deal_mismatch', eventName: 'draft-attempt-lookup' })
      return false
    }
    if (
      res.policyEpoch !== undefined &&
      res.policyEpoch !== null &&
      expectedPolicyEpoch !== null &&
      res.policyEpoch !== expectedPolicyEpoch
    ) {
      persistAndEmitDraftAttempt(scopeKey, {
        ...baseEntry,
        backRoute: resBackRoute,
        stage: 'stale_epoch',
        message: 'Права изменились. Старый ответ скрыт — выполните новое чтение.',
        attemptId: null,
        target: null,
        rightsVersion: resRights,
        lastHttpStatus: 409,
        lastErrorCode: 'policy_epoch_stale',
      })
      emit('f1NavigationBlocked', { reason: 'stale_policy_epoch', eventName: 'draft-attempt-lookup' })
      return false
    }
    if (
      res.mappingVersion !== undefined &&
      res.mappingVersion !== null &&
      expectedMapping !== null &&
      res.mappingVersion !== expectedMapping
    ) {
      persistAndEmitDraftAttempt(scopeKey, {
        ...baseEntry,
        backRoute: resBackRoute,
        stage: 'stale_epoch',
        message: 'Связь компании изменилась. Старый ответ скрыт — выберите компанию заново.',
        attemptId: null,
        target: null,
        rightsVersion: resRights,
        lastHttpStatus: 409,
        lastErrorCode: 'mapping_mismatch',
      })
      emit('f1NavigationBlocked', { reason: 'mapping_mismatch', eventName: 'draft-attempt-lookup' })
      return false
    }

    if (res.outcome === 'committed') {
      // Stale worker response MUST never finalize link or unlock "Открыть" (Z289).
      if (res.staleFenceToken === true || res.workerCurrent === false) {
        persistAndEmitDraftAttempt(scopeKey, {
          ...baseEntry,
          backRoute: resBackRoute,
          stage: 'unknown',
          message: 'Ответ устаревшего обработчика отклонён. Уточните результат текущим работником.',
          attemptId: safeAttemptId,
          target: null,
          rightsVersion: resRights,
          lastHttpStatus: 409,
          lastErrorCode: 'stale_fence_token',
        })
        emit('f1NavigationBlocked', { reason: 'stale_fence_token', eventName: 'draft-attempt-lookup' })
        return false
      }
      const docState = typeof res.targetDocState === 'string' ? res.targetDocState.trim() : ''
      const invoiceId = typeof res.invoiceId === 'string' ? res.invoiceId.trim() : ''
      const cmdReceiptId = typeof res.cmdReceiptId === 'string' ? res.cmdReceiptId.trim() : ''
      const docVersion = res.documentVersion
      const validDoc =
        res.digestVerified === true &&
        res.receiptSchemaVersion === '2.0' &&
        DRAFT_DOC_ID_RE.test(invoiceId) &&
        DRAFT_RECEIPT_ID_RE.test(cmdReceiptId) &&
        (docState === 'DRAFT' || docState === 'draft') &&
        typeof docVersion === 'number' &&
        Number.isInteger(docVersion) &&
        docVersion >= 1

      if (!validDoc) {
        const isDigestOrStateConflict = res.digestVerified === false || (docState !== '' && docState !== 'DRAFT' && docState !== 'draft')
        persistAndEmitDraftAttempt(scopeKey, {
          ...baseEntry,
          backRoute: resBackRoute,
          stage: isDigestOrStateConflict ? 'conflict' : 'unknown',
          message: isDigestOrStateConflict
            ? 'Расхождение отпечатка или статуса документа — требуется проверка.'
            : 'Неполная квитанция сверки — повторная команда заблокирована.',
          attemptId: safeAttemptId,
          target: null,
          rightsVersion: resRights,
          lastHttpStatus: res.httpStatus ?? (isDigestOrStateConflict ? 409 : 202),
          lastErrorCode: isDigestOrStateConflict ? 'receipt_verification_conflict' : 'incomplete_receipt_v2',
        })
        emit('f1NavigationBlocked', {
          reason: isDigestOrStateConflict ? 'receipt_verification_conflict' : 'incomplete_receipt_v2',
          eventName: 'draft-attempt-lookup',
        })
        return false
      }

      // Pass ONLY the sanitized target and stage to the widget (no k4, no h4, postedConfirmed=false).
      const target: WidgetDraftTarget = Object.freeze({
        invoiceId,
        cmdReceiptId,
        documentVersion: docVersion,
        stage: 'draft_saved',
        targetDocState: 'DRAFT',
        dealUuid: expectedDealId,
        source,
        postedConfirmed: false,
        retryAllowed: false,
      })
      persistAndEmitDraftAttempt(scopeKey, {
        ...baseEntry,
        backRoute: resBackRoute,
        stage: 'committed',
        message: 'Черновик сохранён',
        attemptId: safeAttemptId,
        target,
        rightsVersion: resRights,
        lastHttpStatus: res.httpStatus ?? 200,
        lastErrorCode: null,
      })
      return true
    }

    if (res.outcome === 'pending') {
      persistAndEmitDraftAttempt(scopeKey, {
        ...baseEntry,
        backRoute: resBackRoute,
        stage: 'pending',
        message: 'Уточняем результат',
        attemptId: safeAttemptId,
        target: null,
        rightsVersion: resRights,
        lastHttpStatus: res.httpStatus ?? 202,
        lastErrorCode: res.errorCode ?? null,
      })
      return true
    }

    if (res.outcome === 'conflict') {
      persistAndEmitDraftAttempt(scopeKey, {
        ...baseEntry,
        backRoute: resBackRoute,
        stage: 'conflict',
        message: res.comparisonNotice?.trim() || 'Конфликт основания или отпечатка — требуется проверка.',
        attemptId: safeAttemptId,
        target: null,
        rightsVersion: resRights,
        lastHttpStatus: res.httpStatus ?? 409,
        lastErrorCode: res.errorCode ?? 'attempt_conflict',
      })
      emit('f1NavigationBlocked', { reason: res.errorCode ?? 'attempt_conflict', eventName: 'draft-attempt-lookup' })
      return false
    }

    if (res.outcome === 'stale_epoch') {
      persistAndEmitDraftAttempt(scopeKey, {
        ...baseEntry,
        backRoute: resBackRoute,
        stage: 'stale_epoch',
        message: 'Права изменились. Старый ответ скрыт — выполните новое чтение.',
        attemptId: null,
        target: null,
        rightsVersion: resRights,
        lastHttpStatus: res.httpStatus ?? 409,
        lastErrorCode: res.errorCode ?? 'policy_epoch_stale',
      })
      emit('f1NavigationBlocked', { reason: 'stale_policy_epoch', eventName: 'draft-attempt-lookup' })
      return false
    }

    if (res.outcome === 'forbidden') {
      persistAndEmitDraftAttempt(scopeKey, {
        ...baseEntry,
        backRoute: resBackRoute,
        stage: 'forbidden',
        message: 'Недостаточно прав для уточнения результата.',
        attemptId: null,
        target: null,
        rightsVersion: resRights,
        lastHttpStatus: res.httpStatus ?? 403,
        lastErrorCode: res.errorCode ?? 'forbidden',
      })
      emit('f1NavigationBlocked', { reason: 'attempt_lookup_forbidden', eventName: 'draft-attempt-lookup' })
      return false
    }

    if (res.outcome === 'unavailable') {
      persistAndEmitDraftAttempt(scopeKey, {
        ...baseEntry,
        backRoute: resBackRoute,
        stage: 'unavailable',
        message: 'Сервис сверки недоступен. Повторите уточнение позже.',
        attemptId: safeAttemptId,
        target: null,
        rightsVersion: resRights,
        lastHttpStatus: res.httpStatus ?? 503,
        lastErrorCode: res.errorCode ?? 'unavailable',
      })
      return false
    }

    persistAndEmitDraftAttempt(scopeKey, {
      ...baseEntry,
      backRoute: resBackRoute,
      stage: 'unknown',
      message: res.comparisonNotice?.trim() || 'Результат неизвестен — повторная команда заблокирована.',
      attemptId: safeAttemptId,
      target: null,
      rightsVersion: resRights,
      lastHttpStatus: res.httpStatus ?? 202,
      lastErrorCode: res.errorCode ?? 'unknown_outcome',
    })
    return false
  } catch (err) {
    if (seq !== draftAttemptSeq || controller.signal.aborted || !isCurrent()) return false
    const typed = err as { status?: unknown; code?: unknown } | null
    const status = typeof typed?.status === 'number' ? typed.status : null
    const code = typeof typed?.code === 'string' && typed.code ? typed.code : null
    if (status === 401 || status === 403) {
      persistAndEmitDraftAttempt(scopeKey, {
        ...baseEntry,
        stage: 'forbidden',
        message: 'Недостаточно прав для уточнения результата.',
        attemptId: null,
        target: null,
        rightsVersion: expectedPolicyEpoch,
        lastHttpStatus: status,
        lastErrorCode: code ?? 'forbidden',
      })
      emit('f1NavigationBlocked', { reason: 'attempt_lookup_forbidden', eventName: 'draft-attempt-lookup' })
      return false
    }
    if (status === 409) {
      const isEpoch = Boolean(code && code.includes('epoch'))
      persistAndEmitDraftAttempt(scopeKey, {
        ...baseEntry,
        stage: isEpoch ? 'stale_epoch' : 'conflict',
        message: isEpoch
          ? 'Права изменились. Старый ответ скрыт — выполните новое чтение.'
          : 'Конфликт основания или отпечатка — требуется проверка.',
        attemptId: null,
        target: null,
        rightsVersion: expectedPolicyEpoch,
        lastHttpStatus: 409,
        lastErrorCode: code ?? 'conflict',
      })
      emit('f1NavigationBlocked', { reason: isEpoch ? 'stale_policy_epoch' : 'attempt_conflict', eventName: 'draft-attempt-lookup' })
      return false
    }
    persistAndEmitDraftAttempt(scopeKey, {
      ...baseEntry,
      stage: 'unavailable',
      message: 'Сервис сверки недоступен. Повторите уточнение позже.',
      attemptId: draftAttemptId.value,
      target: null,
      rightsVersion: expectedPolicyEpoch,
      lastHttpStatus: status ?? 503,
      lastErrorCode: code ?? 'unavailable',
    })
    return false
  } finally {
    if (draftAttemptAbortController === controller) {
      draftAttemptAbortController = null
    }
  }
}

function openVerifiedDraftTarget(): boolean {
  const target = draftAttemptTarget.value
  if (
    draftAttemptState.value !== 'committed' ||
    !target ||
    !props.deal ||
    props.forbidden ||
    session.protectedViewHidden ||
    !session.activeCompanyId ||
    !session.activeRoleId ||
    target.dealUuid !== props.deal.id
  ) {
    emit('f1NavigationBlocked', { reason: 'verified_draft_unavailable', eventName: 'draft-open' })
    return false
  }
  const activeScopeKey = currentDraftAttemptScopeKey()
  if (!activeScopeKey || activeScopeKey !== lastDraftAttemptScopeKey) {
    purgeDraftAttemptsForContextChange()
    emit('f1NavigationBlocked', { reason: 'stale_scope', eventName: 'draft-open' })
    return false
  }
  const draftInvoice: DealInvoiceLinkItem = {
    invoiceId: target.invoiceId,
    number: target.invoiceId,
    status: 'DRAFT',
    revision: `v${target.documentVersion}`,
    allowedActions: ['view'],
  }
  const activeGeneration = currentF1Generation()
  const activeMapping = session.mappingVersion
  const route = buildHostInvoiceFormLocation(
    Object.freeze({
      kind: 'invoice',
      dealUuid: props.deal.id,
      invoiceId: target.invoiceId,
      orgId: session.activeCompanyId,
      role: session.activeRoleId,
      snapshot: `v${target.documentVersion}`,
      revision: `v${target.documentVersion}`,
      version: 'v1',
    }),
    { accountId: session.activeAccountId, companyId: session.activeCompanyId },
    null,
  )
  f2FormState.value = 'open'
  f2FormInvoice.value = draftInvoice
  f2FormHistoryMode.value = 'push'
  f2FormMappingVersion.value = activeMapping
  f2FormOpenedFromAttempt.value = true
  f2FormNotice.value = 'Черновик сохранён (F2): просмотр документа без повторной команды.'

  emit('openVerifiedDraft', {
    route,
    target,
    generation: activeGeneration,
    mappingVersion: activeMapping,
    policyEpoch: session.policyEpoch ?? null,
    postedConfirmed: false,
    retryAllowed: false,
    seatAcquired: false,
    commandsSent: 0,
    effectsCount: 0,
  })
  return true
}

function openInvoiceReadForm(
  invoice: DealInvoiceLinkItem,
  options?: {
    readonly rawPath?: string
    readonly confirmInvoice?: boolean
    readonly expectedGeneration?: number
    readonly expectedMappingVersion?: number | null
  },
): boolean {
  const activeGeneration = currentF1Generation()
  const activeMapping = session.mappingVersion
  if (props.forbidden || !props.deal || !isF1ModuleEnabled.value) {
    clearF2ReadForm('blocked', 'Форма просмотра недоступна.')
    emit('f1NavigationBlocked', { reason: 'module_or_deal_unavailable', eventName: 'invoice-form' })
    return false
  }
  if (options?.expectedGeneration !== undefined && options.expectedGeneration !== activeGeneration) {
    clearF2ReadForm('blocked', 'Устаревшее поколение ответа. Обновите список счетов.')
    emit('f1NavigationBlocked', { reason: 'stale_generation', eventName: 'invoice-form' })
    return false
  }
  if (
    options?.expectedMappingVersion !== undefined &&
    options.expectedMappingVersion !== activeMapping
  ) {
    clearF2ReadForm('blocked', 'Связь компании изменилась. Выберите компанию заново.')
    emit('f1NavigationBlocked', { reason: 'mapping_mismatch', eventName: 'invoice-form' })
    return false
  }
  if (!session.activeCompanyId || !session.activeRoleId) {
    clearF2ReadForm('blocked', 'Выберите компанию и роль для просмотра формы.')
    emit('f1NavigationBlocked', { reason: 'scope_missing', eventName: 'invoice-form' })
    return false
  }

  let historyMode: 'push' | 'replace' = 'push'
  let confirmInvoiceBlocked = options?.confirmInvoice === true
  let route: HostInvoiceRoute
  const returnKey = makeReturnKey()
  const returnContext = saveDealReturnContext({
    returnKey,
    dealUuid: props.deal.id,
    invoiceId: invoice.invoiceId,
    filterKey: props.f1ReturnFilterKey,
    page: props.f1ReturnPage,
    scrollTop: props.f1ReturnScrollTop,
    scrollLeft: props.f1ReturnScrollLeft,
    scope: currentF2Scope(),
    clientGeneration: activeGeneration,
  })

  if (options?.rawPath) {
    const converted = convertEmbedInvoiceFormRouteToHost(options.rawPath, {
      dealUuidFallback: props.deal.id,
      expectedOrgId: session.activeCompanyId,
      expectedRoleId: session.activeRoleId,
    })
    if (!converted) {
      clearF2ReadForm('blocked', 'Неподдерживаемый адрес формы счёта.')
      emit('f1NavigationBlocked', { reason: 'invalid_legacy_form_route', eventName: 'invoice-form' })
      return false
    }
    historyMode = converted.historyMode
    confirmInvoiceBlocked = confirmInvoiceBlocked || converted.strippedConfirmInvoice
    const query: Record<string, string> = { ...converted.route.query }
    if (session.activeAccountId) query.workspace = session.activeAccountId
    if (session.activeCompanyId) query.company = session.activeCompanyId
    if (returnContext) query.returnKey = returnContext.returnKey
    route = { path: converted.route.path, query }
  } else {
    const target: F1InvoiceOpenTarget = Object.freeze({
      kind: 'invoice',
      dealUuid: props.deal.id,
      invoiceId: invoice.invoiceId,
      orgId: session.activeCompanyId,
      role: session.activeRoleId,
      snapshot: invoice.snapshot ?? 'current',
      revision: invoice.revision ?? 'r1',
      version: 'v1',
    })
    route = buildHostInvoiceFormLocation(
      target,
      { accountId: session.activeAccountId, companyId: session.activeCompanyId },
      returnContext?.returnKey ?? null,
    )
    if (confirmInvoiceBlocked) {
      historyMode = 'replace'
    }
  }

  f2FormState.value = 'open'
  f2FormInvoice.value = invoice
  f2FormReturnKey.value = returnContext?.returnKey ?? null
  f2FormHistoryMode.value = historyMode
  f2FormMappingVersion.value = activeMapping
  f2FormNotice.value = confirmInvoiceBlocked
    ? 'Режим просмотра (F2): параметр confirmInvoice отклонён — намерения, черновики, аренды и отправки не создавались.'
    : 'Режим просмотра (F2): создание и отправка недоступны.'
  f1BlockedNotice.value = null

  emit('openInvoiceForm', {
    route,
    invoice,
    returnContext,
    historyMode,
    confirmInvoiceBlocked,
    generation: activeGeneration,
    mappingVersion: activeMapping,
    effectsCount: 0,
    intentsCreated: 0,
    draftsCreated: 0,
    leasesAcquired: 0,
    dispatchesSent: 0,
  })
  return true
}

function closeInvoiceReadForm(options?: { readonly restoreFocus?: boolean }): 'row' | 'list' | 'heading' | 'none' {
  const closedInvoiceId = f2FormInvoice.value?.invoiceId ?? props.f1ActiveInvoiceId ?? null
  const openedFromAttempt = f2FormOpenedFromAttempt.value
  clearF2ReadForm('idle', null)
  let focusTarget: 'row' | 'list' | 'heading' | 'none' = 'none'
  if (options?.restoreFocus !== false) {
    if (openedFromAttempt && draftOpenBtnRef.value) {
      draftOpenBtnRef.value.focus()
      focusTarget = 'list'
    } else {
      focusTarget = restoreInvoiceFocus(closedInvoiceId)
    }
  }
  if (props.deal) {
    emit('closeInvoiceForm', {
      dealUuid: props.deal.id,
      invoiceId: closedInvoiceId,
      focusTarget,
      generation: currentF1Generation(),
      effectsCount: 0,
    })
  }
  return focusTarget
}

watch(
  [() => session.mappingVersion, () => session.contextEpoch, () => session.activeCompanyId, () => session.activeRoleId],
  ([nextMapping, nextEpoch, nextCompany, nextRole], [prevMapping, prevEpoch, prevCompany, prevRole]) => {
    if (f2FormState.value === 'idle') return
    if (nextMapping !== prevMapping) {
      clearF2ReadForm('blocked', 'Связь компании изменилась. Выберите компанию заново.')
      emit('f1NavigationBlocked', { reason: 'mapping_mismatch', eventName: 'invoice-form' })
      return
    }
    if (nextEpoch !== prevEpoch || nextCompany !== prevCompany || nextRole !== prevRole) {
      clearF2ReadForm('idle', null)
    }
  },
  { flush: 'sync' },
)

function currentF1Generation(): number {
  return props.f1ClientGeneration ?? session.contextEpoch
}

function makeReturnKey(): string {
  const bytes = new Uint8Array(16)
  if (typeof globalThis.crypto?.getRandomValues === 'function') {
    globalThis.crypto.getRandomValues(bytes)
    return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')
  }
  return `ret_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 12)}`
}

function handleF1OpenInvoiceEvent(event: Event, expectedGeneration?: number): boolean {
  const custom = event as CustomEvent<unknown>
  const activeGeneration = currentF1Generation()
  if (props.forbidden || !props.deal) {
    event.preventDefault()
    event.stopPropagation()
    f1BlockedNotice.value = 'Сделка недоступна для перехода к счёту.'
    emit('f1NavigationBlocked', { reason: 'deal_unavailable', eventName: event.type })
    return false
  }
  if (!isF1ModuleEnabled.value) {
    event.preventDefault()
    event.stopPropagation()
    f1BlockedNotice.value = 'Модуль счетов отключён.'
    emit('f1NavigationBlocked', { reason: 'module_disabled', eventName: event.type })
    return false
  }
  if (expectedGeneration !== undefined && expectedGeneration !== activeGeneration) {
    event.preventDefault()
    event.stopPropagation()
    f1BlockedNotice.value = 'Устаревшее поколение ответа. Обновите список счетов.'
    emit('f1NavigationBlocked', { reason: 'stale_generation', eventName: event.type })
    return false
  }
  const detail = custom.detail
  if (hasForbiddenF1PayloadKeys(detail)) {
    event.preventDefault()
    event.stopPropagation()
    f1BlockedNotice.value = 'Запрещённая команда или параметр в переходе F1.'
    emit('f1NavigationBlocked', { reason: 'forbidden_payload', eventName: event.type })
    return false
  }
  const target = parseF1InvoiceOpenTarget(detail)
  if (!target) {
    event.preventDefault()
    event.stopPropagation()
    f1BlockedNotice.value = 'Некорректная цель счёта.'
    emit('f1NavigationBlocked', { reason: 'invalid_target', eventName: event.type })
    return false
  }
  if (target.dealUuid !== props.deal.id) {
    event.preventDefault()
    event.stopPropagation()
    f1BlockedNotice.value = 'Счёт относится к другой сделке.'
    emit('f1NavigationBlocked', { reason: 'deal_mismatch', eventName: event.type })
    return false
  }
  if (session.activeCompanyId && target.orgId !== session.activeCompanyId) {
    event.preventDefault()
    event.stopPropagation()
    f1BlockedNotice.value = 'Счёт относится к другой компании.'
    emit('f1NavigationBlocked', { reason: 'company_mismatch', eventName: event.type })
    return false
  }
  if (session.activeRoleId && target.role !== session.activeRoleId) {
    event.preventDefault()
    event.stopPropagation()
    f1BlockedNotice.value = 'Роль счёта не соответствует текущей сессии.'
    emit('f1NavigationBlocked', { reason: 'role_mismatch', eventName: event.type })
    return false
  }
  const returnKey = makeReturnKey()
  const returnContext = saveDealReturnContext({
    returnKey,
    dealUuid: target.dealUuid,
    invoiceId: target.invoiceId,
    filterKey: props.f1ReturnFilterKey,
    page: props.f1ReturnPage,
    scrollTop: props.f1ReturnScrollTop,
    scrollLeft: props.f1ReturnScrollLeft,
    scope: currentF1Scope(),
    clientGeneration: activeGeneration,
  })
  const route = buildHostInvoiceLocation(
    target,
    { accountId: session.activeAccountId, companyId: session.activeCompanyId },
    returnContext?.returnKey ?? null,
  )
  f1BlockedNotice.value = null
  emit('openInvoice', { target, route, returnContext, generation: activeGeneration })
  return true
}

function handleF1BlockedLedgerEvent(event: Event): void {
  event.preventDefault()
  event.stopPropagation()
  f1BlockedNotice.value = 'Переход во внешнюю бухгалтерию запрещён в режиме F1.'
  emit('f1NavigationBlocked', { reason: 'external_ledger_forbidden', eventName: event.type })
}

function handleF1ReturnToDealEvent(event: Event, expectedGeneration?: number): boolean {
  const activeGeneration = currentF1Generation()
  if (props.forbidden || !props.deal) return false
  if (expectedGeneration !== undefined && expectedGeneration !== activeGeneration) {
    emit('f1NavigationBlocked', { reason: 'stale_generation', eventName: event.type })
    return false
  }
  const detail = (event as CustomEvent<unknown>).detail
  if (!detail || typeof detail !== 'object' || Array.isArray(detail) || hasForbiddenF1PayloadKeys(detail)) {
    emit('f1NavigationBlocked', { reason: 'invalid_return_event', eventName: event.type })
    return false
  }
  const rec = detail as Record<string, unknown>
  if (rec.dealUuid !== props.deal.id) {
    emit('f1NavigationBlocked', { reason: 'deal_mismatch', eventName: event.type })
    return false
  }
  const invoiceId = typeof rec.invoiceId === 'string' && /^[A-Za-z0-9_-]{1,128}$/.test(rec.invoiceId)
    ? rec.invoiceId
    : undefined
  emit('returnFromInvoice', { dealUuid: props.deal.id, invoiceId, generation: activeGeneration })
  return true
}

function openLegacyInvoiceRoute(rawPath: string, expectedGeneration?: number): boolean {
  const activeGeneration = currentF1Generation()
  if (props.forbidden || !props.deal || !isF1ModuleEnabled.value) {
    f1BlockedNotice.value = 'Переход к счёту недоступен.'
    emit('f1NavigationBlocked', { reason: 'module_or_deal_unavailable', eventName: 'legacy-route' })
    return false
  }
  if (expectedGeneration !== undefined && expectedGeneration !== activeGeneration) {
    f1BlockedNotice.value = 'Устаревшее поколение ответа. Обновите список счетов.'
    emit('f1NavigationBlocked', { reason: 'stale_generation', eventName: 'legacy-route' })
    return false
  }
  const converted = convertEmbedInvoiceRouteToHost(rawPath, {
    dealUuidFallback: props.deal.id,
    expectedOrgId: session.activeCompanyId,
    expectedRoleId: session.activeRoleId,
  })
  if (!converted) {
    f1BlockedNotice.value = 'Неподдерживаемый адрес счёта.'
    emit('f1NavigationBlocked', { reason: 'invalid_legacy_route', eventName: 'legacy-route' })
    return false
  }
  const invoiceId = converted.path.slice(`${AIFINA_HOST_INVOICES_PREFIX}/`.length)
  const returnKey = converted.query.returnKey ?? makeReturnKey()
  const returnContext = saveDealReturnContext({
    returnKey,
    dealUuid: converted.query.deal ?? props.deal.id,
    invoiceId: decodeURIComponent(invoiceId),
    filterKey: props.f1ReturnFilterKey,
    page: props.f1ReturnPage,
    scrollTop: props.f1ReturnScrollTop,
    scrollLeft: props.f1ReturnScrollLeft,
    scope: currentF1Scope(),
    clientGeneration: activeGeneration,
  })
  const query: Record<string, string> = { ...converted.query }
  if (session.activeAccountId) query.workspace = session.activeAccountId
  if (session.activeCompanyId) query.company = session.activeCompanyId
  if (returnContext) query.returnKey = returnContext.returnKey
  f1BlockedNotice.value = null
  emit('openLegacyInvoiceRoute', {
    route: { path: converted.path, query },
    generation: activeGeneration,
  })
  return true
}

function resolveVerifiedReturn(options: {
  source: 'button' | 'keyboard' | 'event'
  returnKey?: string | null
  returnTo?: unknown
  invoiceId?: string | null
  expectedGeneration?: number
}): {
  ok: boolean
  focusTarget: 'row' | 'list' | 'heading' | 'none'
  returnContext: F1DealReturnContext | null
} {
  const activeGeneration = currentF1Generation()
  if (props.forbidden || !props.deal) {
    emit('f1NavigationBlocked', { reason: 'deal_unavailable', eventName: `return:${options.source}` })
    return { ok: false, focusTarget: 'none', returnContext: null }
  }
  if (options.expectedGeneration !== undefined && options.expectedGeneration !== activeGeneration) {
    f1BlockedNotice.value = 'Устаревшее поколение ответа. Обновите список счетов.'
    emit('f1NavigationBlocked', { reason: 'stale_generation', eventName: `return:${options.source}` })
    return { ok: false, focusTarget: 'none', returnContext: null }
  }
  if (options.returnTo !== undefined && options.returnTo !== null) {
    const safeTo = sanitizeExternalReturnParam(options.returnTo)
    if (!safeTo || !safeTo.startsWith('/sales')) {
      f1BlockedNotice.value = 'Внешний адрес возврата запрещён.'
      emit('f1NavigationBlocked', { reason: 'external_return_forbidden', eventName: `return:${options.source}` })
      return { ok: false, focusTarget: 'none', returnContext: null }
    }
  }
  const keyToRead = options.returnKey ?? props.f1ReturnKey
  const targetInvoiceId = options.invoiceId ?? props.f1ActiveInvoiceId ?? null
  const ctx = keyToRead
    ? readDealReturnContext(keyToRead, currentF1Scope(), activeGeneration, {
        dealUuid: props.deal.id,
        ...(targetInvoiceId ? { invoiceId: targetInvoiceId } : {}),
      })
    : null
  const resolvedInvoiceId = ctx?.invoiceId ?? targetInvoiceId
  const focusTarget = restoreInvoiceFocus(resolvedInvoiceId)
  if (ctx?.filterKey && session.activeCompanyId) {
    emit('requestSavedFilter', {
      companyId: session.activeCompanyId,
      filterKey: ctx.filterKey,
      generation: activeGeneration,
    })
  }
  f1BlockedNotice.value = null
  emit('verifiedReturn', {
    dealUuid: props.deal.id,
    invoiceId: resolvedInvoiceId,
    filterKey: ctx?.filterKey ?? null,
    page: ctx?.page ?? null,
    scrollTop: ctx?.scrollTop ?? 0,
    scrollLeft: ctx?.scrollLeft ?? 0,
    focusTarget,
    source: options.source,
    generation: activeGeneration,
    effectsCount: 0,
  })
  return { ok: true, focusTarget, returnContext: ctx }
}

function requestSavedFilterForCurrentCompany(rawFilterKey: unknown): boolean {
  const activeGeneration = currentF1Generation()
  if (props.forbidden || !session.activeCompanyId) return false
  const filterKey = sanitizeFilterKey(rawFilterKey)
  if (!filterKey) {
    emit('f1NavigationBlocked', { reason: 'invalid_filter_key', eventName: 'saved-filter' })
    return false
  }
  emit('requestSavedFilter', {
    companyId: session.activeCompanyId,
    filterKey,
    generation: activeGeneration,
  })
  return true
}

function onF1HostKeydown(event: KeyboardEvent): void {
  if (event.altKey && event.key === 'ArrowLeft') {
    event.preventDefault()
    resolveVerifiedReturn({ source: 'keyboard' })
  }
}

function restoreInvoiceFocus(invoiceId?: string | null): 'row' | 'list' | 'heading' | 'none' {
  const targetId = invoiceId ?? props.f1ActiveInvoiceId
  if (targetId && f1ListRef.value) {
    const rowBtn = f1ListRef.value.querySelector<HTMLElement>(
      `[data-f1-invoice-id="${CSS.escape(targetId)}"]`,
    )
    if (rowBtn) {
      rowBtn.focus()
      return 'row'
    }
    f1ListRef.value.focus()
    return 'list'
  }
  if (f1ListRef.value) {
    f1ListRef.value.focus()
    return 'list'
  }
  if (heading.value) {
    heading.value.focus()
    return 'heading'
  }
  return 'none'
}

watch(fieldsDirty, (dirty) => {
  emit('dirtyChange', dirty)
})

watch(
  [() => props.f1ActiveInvoiceId, () => props.f1InvoiceRows?.length ?? 0],
  async ([nextId]) => {
    if (!nextId) return
    await nextTick()
    restoreInvoiceFocus(nextId)
  },
)

function syncFieldsFromDeal(deal: DealRecord | null) {
  editTitle.value = deal?.title ?? ''
  editAmount.value =
    deal?.amount_minor !== undefined && deal?.amount_minor !== null ? String(deal.amount_minor) : ''
  fieldsDirty.value = false
  localFieldError.value = null
  patchIdempotencyKey.value = null
}

function canOpenInvoicePdf(inv: DealInvoiceLinkItem): boolean {
  if (!isF1ModuleEnabled.value || !props.f1PdfLoader) return false
  if (inv.allowedActions === undefined) return false
  return inv.allowedActions.includes('pdf')
}

function revokePdfObjectUrl(): void {
  if (pdfAbortController) {
    pdfAbortController.abort()
    pdfAbortController = null
  }
  if (pdfObjectUrl.value) {
    if (typeof URL !== 'undefined' && typeof URL.revokeObjectURL === 'function') {
      URL.revokeObjectURL(pdfObjectUrl.value)
    }
    pdfObjectUrl.value = null
  }
}

function clearPdfViewer(nextState: F1PdfViewerState = 'idle', message: string | null = null): void {
  ++pdfRequestSeq
  revokePdfObjectUrl()
  pdfState.value = nextState
  pdfMessage.value = message
  pdfInvoiceId.value = null
  pdfRevision.value = null
  pdfSnapshot.value = null
}

function abortInvoicePdf(): void {
  clearPdfViewer('unavailable', 'Загрузка PDF прервана. Вернитесь к строке или запросите документ у ответственного.')
}

function closeInvoicePdf(options: { restoreFocus?: boolean } = {}): 'row' | 'list' | 'heading' | 'none' {
  const targetInvoiceId = pdfInvoiceId.value ?? lastPdfInvoiceId
  clearPdfViewer('idle', null)
  const focusTarget = options.restoreFocus !== false ? restoreInvoiceFocus(targetInvoiceId) : 'none'
  if (props.deal) {
    emit('pdfViewerClosed', {
      dealUuid: props.deal.id,
      invoiceId: targetInvoiceId,
      focusTarget,
      generation: currentF1Generation(),
      effectsCount: 0,
    })
  }
  return focusTarget
}

function rejectPdfAccess(
  nextState: F1PdfViewerState,
  reason: string,
  message: string,
): false {
  clearPdfViewer(nextState, message)
  emit('f1NavigationBlocked', { reason, eventName: 'invoice-pdf' })
  return false
}

async function openInvoicePdf(options: {
  invoiceId: string
  revision?: string
  snapshot?: string
  expectedGeneration?: number
  rawUrl?: unknown
}): Promise<boolean> {
  const activeGeneration = currentF1Generation()
  lastPdfInvoiceId = options.invoiceId
  if (props.forbidden || !props.deal || !isF1ModuleEnabled.value) {
    return rejectPdfAccess(
      'unavailable',
      'pdf_module_or_deal_unavailable',
      'Просмотр PDF недоступен. Вернитесь к строке или запросите документ у ответственного.',
    )
  }
  if (options.expectedGeneration !== undefined && options.expectedGeneration !== activeGeneration) {
    return rejectPdfAccess(
      'conflict',
      'stale_generation',
      'Устаревшее поколение ответа. Обновите список счетов.',
    )
  }
  if (typeof options.rawUrl === 'string' && options.rawUrl.trim().length > 0) {
    if (FORBIDDEN_PDF_SCHEME_RE.test(options.rawUrl.trim())) {
      return rejectPdfAccess(
        'unavailable',
        'pdf_external_scheme_forbidden',
        'Внешняя ссылка хранилища запрещена. Закройте просмотр и запросите документ у ответственного.',
      )
    }
  }
  if (!/^[A-Za-z0-9_-]{1,128}$/.test(options.invoiceId)) {
    return rejectPdfAccess(
      'error',
      'invalid_invoice_id',
      'Некорректный идентификатор счёта. Вернитесь к списку.',
    )
  }
  const row = displayInvoiceRows.value.find((item) => item.invoiceId === options.invoiceId)
  if (!row) {
    return rejectPdfAccess(
      'unavailable',
      'pdf_row_not_found',
      'Счёт недоступен в текущем списке. Вернитесь к сделке.',
    )
  }
  if (!props.f1PdfLoader || !row.allowedActions?.includes('pdf')) {
    return rejectPdfAccess(
      'unavailable',
      'pdf_viewer_unavailable',
      'Просмотр PDF недоступен для этого счёта или роли. Запросите документ у ответственного.',
    )
  }
  const expectedRevision = options.revision ?? row.revision
  const expectedSnapshot = options.snapshot ?? row.snapshot
  const dealId = props.deal.id
  const expectedCompany = session.activeCompanyId
  const expectedRole = session.activeRoleId

  clearPdfViewer('loading', 'Загрузка PDF…')
  const seq = pdfRequestSeq
  const controller = new AbortController()
  pdfAbortController = controller
  pdfInvoiceId.value = options.invoiceId
  pdfRevision.value = expectedRevision ?? null
  pdfSnapshot.value = expectedSnapshot ?? null

  const isCurrent = () =>
    seq === pdfRequestSeq &&
    !controller.signal.aborted &&
    activeGeneration === currentF1Generation() &&
    props.deal?.id === dealId &&
    session.activeCompanyId === expectedCompany &&
    session.activeRoleId === expectedRole

  try {
    const resp = await props.f1PdfLoader(
      {
        dealUuid: dealId,
        invoiceId: options.invoiceId,
        ...(expectedRevision !== undefined ? { revision: expectedRevision } : {}),
        ...(expectedSnapshot !== undefined ? { snapshot: expectedSnapshot } : {}),
      },
      controller.signal,
    )
    if (!isCurrent()) return false
    if (
      (typeof resp.externalUrl === 'string' && resp.externalUrl.trim().length > 0) ||
      !pdfMediaTypeIsValid(resp.contentType)
    ) {
      return rejectPdfAccess(
        'unavailable',
        'pdf_invalid_response',
        'Получен неподдерживаемый формат или внешняя ссылка. Закройте просмотр или запросите документ у ответственного.',
      )
    }
    if (
      resp.dealUuid !== dealId ||
      resp.invoiceId !== options.invoiceId ||
      (expectedCompany && resp.orgId !== expectedCompany) ||
      (expectedRole && resp.role !== expectedRole) ||
      (expectedRevision !== undefined && resp.revision !== undefined && resp.revision !== expectedRevision) ||
      (expectedSnapshot !== undefined && resp.snapshot !== undefined && resp.snapshot !== expectedSnapshot)
    ) {
      return rejectPdfAccess(
        'conflict',
        'pdf_binding_mismatch',
        'Вложение не соответствует выбранному счёту или версии. Закройте просмотр и обновите список.',
      )
    }
    if (!hasValidPdfBytes(resp.bytes)) {
      return rejectPdfAccess(
        'error',
        'pdf_invalid_bytes',
        'Файл PDF повреждён или имеет неверный формат. Запросите документ у ответственного.',
      )
    }
    const rawPreview = new TextDecoder('ascii', { fatal: false }).decode(
      resp.bytes.subarray(0, Math.min(resp.bytes.byteLength, 4096)),
    )
    if (containsVaultScheme(rawPreview)) {
      return rejectPdfAccess(
        'unavailable',
        'pdf_vault_scheme_leaked',
        'Ответ содержит запрещённую ссылку хранилища. Запросите документ у ответственного.',
      )
    }
    if (!isCurrent()) return false
    const copy = new Uint8Array(resp.bytes.byteLength)
    copy.set(resp.bytes)
    const blob = new Blob([copy], { type: 'application/pdf' })
    pdfObjectUrl.value = URL.createObjectURL(blob)
    pdfState.value = 'ready'
    pdfMessage.value = null
    pdfRevision.value = resp.revision ?? expectedRevision ?? null
    pdfSnapshot.value = resp.snapshot ?? expectedSnapshot ?? null
    return true
  } catch (err) {
    if (seq !== pdfRequestSeq) return false
    const status = typeof (err as { status?: unknown } | null)?.status === 'number'
      ? (err as { status: number }).status
      : 0
    if (controller.signal.aborted) {
      clearPdfViewer(
        'unavailable',
        'Загрузка PDF прервана. Вернитесь к строке или запросите документ у ответственного.',
      )
      return false
    }
    if (status === 403) {
      return rejectPdfAccess(
        'forbidden',
        'pdf_forbidden',
        'Нет права на просмотр файла счёта. Закройте просмотр и запросите документ у ответственного.',
      )
    }
    if (status === 409) {
      return rejectPdfAccess(
        'conflict',
        'pdf_conflict',
        'Версия файла изменилась. Закройте просмотр и обновите список счетов.',
      )
    }
    return rejectPdfAccess(
      'unavailable',
      'pdf_unavailable',
      'PDF недоступен. Закройте просмотр и вернитесь к строке или запросите документ у ответственного.',
    )
  } finally {
    if (pdfAbortController === controller) {
      pdfAbortController = null
    }
  }
}

function resetAllLocalState(deal: DealRecord | null) {
  pickingClient.value = false
  picked.value = emptyClientPickerValue()
  pendingLostStageId.value = null
  selectedLostReasonId.value = ''
  pendingRequiredStage.value = null
  missingFieldNames.value = []
  lostReasonError.value = null
  stageIdempotencyKey.value = null
  stageIdempotencyTarget.value = null
  lostIdempotencyKey.value = null
  closeIdempotencyKey.value = null
  f1BlockedNotice.value = null
  clearF1LoadedList('idle', null)
  clearPdfViewer('idle', null)
  lastPdfInvoiceId = null
  mobileTab.value = 'data'
  syncFieldsFromDeal(deal)
}

watch(
  isF1ModuleEnabled,
  (enabled) => {
    if (!enabled) {
      clearF1LoadedList('idle', null)
      clearPdfViewer('idle', null)
      lastPdfInvoiceId = null
      f1BlockedNotice.value = null
      return
    }
    if (props.f1ReadActionHost && props.deal && !props.forbidden) {
      void loadDealInvoicesViaC28()
    }
  },
)

watch(
  () => props.deal,
  (next, prev) => {
    if (!next || next.id !== prev?.id) {
      resetAllLocalState(next ?? null)
      return
    }
    // Same deal refreshed (e.g. after 409 conflict): preserve user edits/drafts when dirty or errored.
    if (!fieldsDirty.value && !props.error) {
      syncFieldsFromDeal(next)
    }
    // Version changed: rotate pending close/stage keys so retry targets fresh state cleanly.
    if (next.version !== prev?.version) {
      if (pendingRequiredStage.value && !findMissingFields(next, pendingRequiredStage.value).length) {
        pendingRequiredStage.value = null
        missingFieldNames.value = []
      }
      stageIdempotencyKey.value = null
      stageIdempotencyTarget.value = null
      lostIdempotencyKey.value = null
      closeIdempotencyKey.value = null
      patchIdempotencyKey.value = null
    }
  },
  { immediate: true },
)

watch(
  [
    () => session.activeAccountId,
    () => session.activeCompanyId,
    () => session.activeRoleId,
    () => session.mappingVersion,
    () => session.policyEpoch,
    () => session.grantEpoch,
    () => session.sessionEpoch,
    () => session.contextEpoch,
    () => session.protectedViewHidden,
  ],
  (next, prev) => {
    if (
      next[0] !== prev[0] ||
      next[1] !== prev[1] ||
      next[2] !== prev[2] ||
      next[3] !== prev[3] ||
      next[4] !== prev[4] ||
      next[5] !== prev[5] ||
      next[6] !== prev[6] ||
      next[7] !== prev[7] ||
      next[8] !== prev[8]
    ) {
      purgeDraftAttemptsForContextChange()
    }
  },
  { flush: 'sync' },
)

watch(
  () => [props.deal?.id, props.draftAttemptSource?.sourceId, props.draftAttemptSource?.sourceKind] as const,
  () => {
    restoreDraftAttemptFromRegistry()
    restoreDraftP3FromRegistry()
  },
  { immediate: true },
)

watch(
  () => session.protectedViewHidden,
  (hidden) => {
    if (!hidden) return
    const hadLocalInput = draftP3Dirty.value || fieldsDirty.value || exitDialogOpen.value
    const hadAttempt = draftAttemptId.value !== null
    const dealId = props.deal?.id ?? ''
    const fromCompanyId = session.activeCompanyId
    const rightsVersion = draftAttemptRightsVersion.value ?? session.policyEpoch ?? null
    clearPendingDraftAttemptRegistry()
    resetDraftAttemptView('idle', null)
    clearLocalDraftInput({ clearRegistry: true })
    if (hadLocalInput && dealId) {
      emit('exitDraftRevoked', {
        dealUuid: dealId,
        fromCompanyId,
        rightsVersion,
        serverAttemptPreserved: hadAttempt,
        localInputCleared: true,
        disclosedFieldsCount: 0,
        commandsSent: 0,
        effectsCount: 0,
      })
    }
  },
  { flush: 'sync' },
)

watch(
  () => props.forbidden,
  (isForbidden) => {
    if (!isForbidden) return
    const hadLocalInput = draftP3Dirty.value || fieldsDirty.value || exitDialogOpen.value
    const hadAttempt = draftAttemptId.value !== null
    const dealId = props.deal?.id ?? ''
    clearPendingDraftAttemptRegistry()
    resetDraftAttemptView('idle', null)
    clearLocalDraftInput({ clearRegistry: true })
    if (hadLocalInput && dealId) {
      emit('exitDraftRevoked', {
        dealUuid: dealId,
        fromCompanyId: session.activeCompanyId,
        rightsVersion: session.policyEpoch ?? null,
        serverAttemptPreserved: hadAttempt,
        localInputCleared: true,
        disclosedFieldsCount: 0,
        commandsSent: 0,
        effectsCount: 0,
      })
    }
  },
  { flush: 'sync' },
)

watch(
  () => JSON.stringify(session.queryScope),
  () => {
    resetAllLocalState(null)
  },
)

watch(
  () => [props.deal?.id, props.f1ReadActionHost, currentF1Generation()] as const,
  ([dealId, host]) => {
    if (!host || !dealId || props.forbidden || !isF1ModuleEnabled.value) return
    void loadDealInvoicesViaC28()
  },
  { immediate: true },
)

const orderedStages = computed(() =>
  props.stages.filter(stage => !props.deal || stage.pipeline_id === props.deal.pipeline_id).sort((a, b) => a.sort_order - b.sort_order || a.id.localeCompare(b.id)),
)

const lostReasonOptions = computed(() =>
  props.lostReasons
    .filter((r) => r.is_active !== false && (r.entity_scope === 'deal' || r.entity_scope === 'all'))
    .map((r) => ({ value: r.id, label: r.name })),
)

const stageNameById = computed(() => {
  const map = new Map<string, string>()
  for (const s of props.stages) map.set(s.id, s.name)
  return map
})

const settlementScopeKey = computed<string | null>(() => {
  if (
    !props.deal ||
    !session.activeCompanyId ||
    !session.activeRoleId ||
    session.protectedViewHidden ||
    session.isAccessExpired
  ) {
    return null
  }
  return JSON.stringify([
    session.activeAccountId,
    session.activeCompanyId,
    session.activeRoleId,
    session.policyEpoch ?? null,
    session.grantEpoch ?? null,
    props.deal.id,
  ])
})

const effectiveSettlementSummary = computed<DealSettlementSummarySnapshot | null>(() => {
  const incoming = props.settlementSummary
  if (!incoming || !props.deal) return null
  const scopeKey = settlementScopeKey.value
  if (!scopeKey) return incoming

  const scopeMatches =
    incoming.dealUuid === props.deal.id &&
    incoming.companyId === session.activeCompanyId &&
    incoming.roleId === session.activeRoleId &&
    (session.policyEpoch === null || incoming.policyEpoch === session.policyEpoch) &&
    (session.grantEpoch === null || incoming.grantEpoch === undefined || incoming.grantEpoch === null || incoming.grantEpoch === session.grantEpoch)

  if (!scopeMatches || incoming.accessRevoked || incoming.httpStatus === 401 || incoming.httpStatus === 403) {
    settlementSummaryCache.delete(scopeKey)
    return incoming
  }

  const cached = settlementSummaryCache.get(scopeKey)
  const incomingVer = parseSettlementVersionNum(incoming.settlementVersion)
  const cachedVer = parseSettlementVersionNum(cached?.settlementVersion)
  if (cached && incomingVer !== null && cachedVer !== null && incomingVer < cachedVer) {
    // Z299: monotonically ignore older r12 arriving after r13 within the exact same valid scope.
    return cached
  }
  return incoming
})

const settlementView = computed<EvaluatedSettlementSummary | null>(() => {
  const raw = effectiveSettlementSummary.value
  if (!raw) return null

  const revokedBase: EvaluatedSettlementSummary = {
    state: 'revoked',
    statusLabel: 'Доступ ограничен',
    message: 'Доступ к сводке расчётов отозван или ограничен.',
    tooltip: 'Доступ к сводке расчётов ограничен',
    showAmounts: false,
    showAge: false,
    showTotals: false,
    ageSeconds: null,
    sourceTimeUtc: null,
    settlementVersion: null,
    totalsByCurrency: [],
    items: [],
    financialCommandsDisabled: true,
    acceptedAsFullSuccess: false,
    retryFromPage1: false,
    effectsCount: 0,
  }

  if (
    props.forbidden ||
    !props.canReadSettlement ||
    session.protectedViewHidden ||
    session.isAccessExpired ||
    raw.accessRevoked === true ||
    raw.httpStatus === 401 ||
    raw.httpStatus === 403 ||
    !props.deal ||
    raw.dealUuid !== props.deal.id ||
    raw.companyId !== session.activeCompanyId ||
    raw.roleId !== session.activeRoleId ||
    (session.policyEpoch !== null && raw.policyEpoch !== session.policyEpoch) ||
    (session.grantEpoch !== null && raw.grantEpoch !== undefined && raw.grantEpoch !== null && raw.grantEpoch !== session.grantEpoch)
  ) {
    return revokedBase
  }

  let ageSeconds = raw.stalenessSeconds
  if (raw.sourceTimeUtc && typeof props.settlementNowMs === 'number' && Number.isFinite(props.settlementNowMs)) {
    const srcMs = Date.parse(raw.sourceTimeUtc)
    if (Number.isFinite(srcMs)) {
      ageSeconds = Math.max(0, Math.floor((props.settlementNowMs - srcMs) / 1000))
    }
  }

  if (raw.currencyMismatch || raw.repeatedCursor || raw.httpStatus === 409) {
    const reasonLabel = raw.currencyMismatch
      ? 'Конфликт валют — общий итог скрыт. Повторите с первой страницы.'
      : raw.repeatedCursor
        ? 'Повтор курсора — общий итог скрыт. Повторите с первой страницы.'
        : 'Снимок устарел (409) — общий итог скрыт. Повторите с первой страницы.'
    return {
      state: 'conflict',
      statusLabel: 'Конфликт данных',
      message: reasonLabel,
      tooltip: reasonLabel,
      showAmounts: false,
      showAge: false,
      showTotals: false,
      ageSeconds: null,
      sourceTimeUtc: null,
      settlementVersion: null,
      totalsByCurrency: [],
      items: [],
      financialCommandsDisabled: true,
      acceptedAsFullSuccess: false,
      retryFromPage1: true,
      effectsCount: 0,
    }
  }

  const isIncomplete = raw.complete === false || raw.pageAborted === true || raw.hiddenDirection === true
  const isOffline = raw.disconnected === true
  const isStale = ageSeconds !== null && ageSeconds >= SETTLEMENT_STALE_THRESHOLD_SECONDS
  const safeItems = raw.items ?? []
  const ageSuffix = ageSeconds !== null ? `Возраст сверки: ${ageSeconds} с` : ''

  if (isOffline) {
    const hasPermittedSlice = safeItems.length > 0 && raw.sourceTimeUtc !== null
    const label = hasPermittedSlice ? 'Нет связи' : 'Нет связи'
    const msg = hasPermittedSlice
      ? `Нет связи. Показан прежний разрешённый срез (${raw.settlementVersion})${ageSeconds !== null ? `, возраст ${ageSeconds} с` : ''}. Финансовые команды недоступны.`
      : 'Нет связи. Нажмите «Обновить». Финансовые команды недоступны.'
    return {
      state: 'offline',
      statusLabel: label,
      message: msg,
      tooltip: hasPermittedSlice ? `Нет связи · ${raw.sourceTimeUtc}${ageSuffix ? ` · ${ageSuffix}` : ''}` : 'Нет связи',
      showAmounts: hasPermittedSlice,
      showAge: hasPermittedSlice && ageSeconds !== null,
      // Strict Z301 invariant: never show overall totals while offline/incomplete.
      showTotals: false,
      ageSeconds: hasPermittedSlice ? ageSeconds : null,
      sourceTimeUtc: hasPermittedSlice ? raw.sourceTimeUtc : null,
      settlementVersion: hasPermittedSlice ? raw.settlementVersion : null,
      totalsByCurrency: [],
      items: hasPermittedSlice ? safeItems : [],
      financialCommandsDisabled: true,
      acceptedAsFullSuccess: false,
      retryFromPage1: true,
      effectsCount: 0,
    }
  }

  if (isIncomplete) {
    const msg = raw.pageAborted
      ? 'Неполная выдача: страница оборвана. Общий итог скрыт. Повторите с первой страницы.'
      : raw.hiddenDirection
        ? 'Неполная выдача: часть направлений скрыта. Общий итог скрыт.'
        : 'Неполная выдача: общий итог скрыт. Повторите с первой страницы.'
    return {
      state: 'incomplete',
      statusLabel: 'Неполная выдача',
      message: msg,
      tooltip: msg,
      showAmounts: safeItems.length > 0,
      showAge: ageSeconds !== null,
      showTotals: false,
      ageSeconds,
      sourceTimeUtc: raw.sourceTimeUtc,
      settlementVersion: raw.settlementVersion,
      totalsByCurrency: [],
      items: safeItems,
      financialCommandsDisabled: true,
      acceptedAsFullSuccess: false,
      retryFromPage1: true,
      effectsCount: 0,
    }
  }

  if (isStale) {
    const msg = `Устаревшие данные (${raw.settlementVersion})${ageSeconds !== null ? ` · возраст ${ageSeconds} с` : ''}. Финансовые команды заблокированы до обновления.`
    return {
      state: 'stale',
      statusLabel: 'Устаревшие данные',
      message: msg,
      tooltip: `${raw.sourceTimeUtc ?? ''}${ageSuffix ? ` · ${ageSuffix}` : ''}`.trim() || 'Устаревшие данные',
      showAmounts: true,
      showAge: ageSeconds !== null,
      showTotals: Array.isArray(raw.totalsByCurrency) && raw.totalsByCurrency.length > 0,
      ageSeconds,
      sourceTimeUtc: raw.sourceTimeUtc,
      settlementVersion: raw.settlementVersion,
      totalsByCurrency: raw.totalsByCurrency ?? [],
      items: safeItems,
      financialCommandsDisabled: true,
      acceptedAsFullSuccess: false,
      retryFromPage1: true,
      effectsCount: 0,
    }
  }

  return {
    state: 'fresh',
    statusLabel: 'Актуально',
    message: `Сверка актуальна (${raw.settlementVersion})${ageSeconds !== null ? ` · возраст ${ageSeconds} с` : ''}.`,
    tooltip: `${raw.sourceTimeUtc ?? ''}${ageSuffix ? ` · ${ageSuffix}` : ''}`.trim() || 'Сверка актуальна',
    showAmounts: true,
    showAge: ageSeconds !== null,
    showTotals: Array.isArray(raw.totalsByCurrency),
    ageSeconds,
    sourceTimeUtc: raw.sourceTimeUtc,
    settlementVersion: raw.settlementVersion,
    totalsByCurrency: raw.totalsByCurrency ?? [],
    items: safeItems,
    financialCommandsDisabled: false,
    acceptedAsFullSuccess: true,
    retryFromPage1: false,
    effectsCount: 0,
  }
})

const settlementFinancialCommandsDisabled = computed<boolean>(
  () => settlementView.value?.financialCommandsDisabled ?? false,
)

function requestSettlementRefresh(): void {
  if (!props.deal) return
  emit('refreshSettlement', {
    dealUuid: props.deal.id,
    fromPage: 1,
    reason: props.settlementSummary?.reason ?? settlementView.value?.state ?? null,
    effectsCount: 0,
  })
}

watch(
  () => [props.settlementSummary, settlementScopeKey.value, props.forbidden, props.canReadSettlement] as const,
  ([incoming, scopeKey, isForbidden, canRead]) => {
    if (!scopeKey || isForbidden || !canRead || !incoming) {
      if (!scopeKey || isForbidden || !canRead) {
        clearSettlementSummaryCache()
      }
      return
    }
    if (
      incoming.accessRevoked ||
      incoming.httpStatus === 401 ||
      incoming.httpStatus === 403 ||
      incoming.companyId !== session.activeCompanyId ||
      incoming.roleId !== session.activeRoleId ||
      (session.policyEpoch !== null && incoming.policyEpoch !== session.policyEpoch)
    ) {
      settlementSummaryCache.delete(scopeKey)
      return
    }
    if (!incoming.currencyMismatch && !incoming.repeatedCursor && incoming.httpStatus !== 409) {
      const existing = settlementSummaryCache.get(scopeKey)
      const incomingVer = parseSettlementVersionNum(incoming.settlementVersion)
      const existingVer = parseSettlementVersionNum(existing?.settlementVersion)
      if (!existing || (incomingVer !== null && (existingVer === null || incomingVer >= existingVer))) {
        if ((incoming.items?.length ?? 0) > 0 && incoming.sourceTimeUtc !== null) {
          settlementSummaryCache.set(scopeKey, incoming)
        }
      }
    }
  },
  { flush: 'sync', immediate: true },
)

watch(
  () => [
    session.activeAccountId,
    session.activeCompanyId,
    session.activeRoleId,
    session.mappingVersion,
    session.policyEpoch,
    session.grantEpoch,
    session.sessionEpoch,
    session.contextEpoch,
    session.protectedViewHidden,
  ] as const,
  (next, prev) => {
    if (
      prev &&
      (
        next[0] !== prev[0] ||
        next[1] !== prev[1] ||
        next[2] !== prev[2] ||
        next[3] !== prev[3] ||
        next[4] !== prev[4] ||
        next[5] !== prev[5] ||
        next[6] !== prev[6] ||
        next[7] !== prev[7] ||
        next[8] !== prev[8]
      )
    ) {
      clearSettlementSummaryCache()
    }
  },
  { flush: 'sync' },
)

const isConflictError = computed(() => props.errorStatus === 409)

const FIELD_LABELS: Record<string, string> = {
  title: 'Название сделки',
  amount_minor: 'Сумма сделки',
}

function fieldLabel(field: string): string {
  return FIELD_LABELS[field] ?? field
}

function findMissingFields(deal: DealRecord, stage: DealStageSummary): string[] {
  const missing: string[] = []
  for (const field of stage.required_fields ?? []) {
    if (field === 'title') {
      if (!deal.title.trim()) missing.push(field)
    } else if (field === 'amount_minor') {
      if (props.amountRedacted) continue
      const val = deal.amount_minor
      if (val === null || val === undefined || String(val).trim() === '') missing.push(field)
    } else if (field !== 'lost_reason_id' || stage.semantics !== 'lost') {
      const value = deal[field as keyof DealRecord]
      if (value == null || String(value).trim() === '') missing.push(field)
    }
  }
  return missing
}

function onTitleInput(value: string) {
  if (value !== editTitle.value) {
    patchIdempotencyKey.value = null
    fieldsDirty.value = true
  }
  editTitle.value = value
  localFieldError.value = null
}

function onAmountInput(value: string) {
  if (value !== editAmount.value) {
    patchIdempotencyKey.value = null
    fieldsDirty.value = true
  }
  editAmount.value = value
  localFieldError.value = null
}

function onLostReasonChange(value: string | null) {
  const next = value ?? ''
  if (next !== selectedLostReasonId.value) {
    lostIdempotencyKey.value = null
  }
  selectedLostReasonId.value = next
  lostReasonError.value = null
}

const previewStage = computed(() => props.stages.find(s => s.id === props.closePreview?.targetStageId))
const canConfirmClose = computed(() => {
  const preview = props.closePreview
  return Boolean(preview && props.deal && props.canMoveStage && !props.closePreviewForbidden &&
    preview.dealId === props.deal.id && preview.currentVersion === props.deal.version &&
    preview.canClose && !preview.partial && !preview.blockers.length && previewStage.value &&
    !(props.amountRedacted && previewStage.value.required_fields.includes('amount_minor')) &&
    !findMissingFields(props.deal, previewStage.value).length)
})

function cancelPreview() {
  pendingLostStageId.value = null
  emit('dismissClosePreview')
}

function onStageClick(stage: DealStageSummary) {
  if (!props.deal || props.forbidden || !props.canMoveStage || props.busy) return
  if (stage.id === props.deal.stage_id || stage.pipeline_id !== props.deal.pipeline_id) return
  pendingRequiredStage.value = null
  missingFieldNames.value = []
  lostReasonError.value = null

  cancelPreview()
  if (props.amountRedacted && stage.required_fields?.includes('amount_minor')) {
    localFieldError.value = 'Для перехода нужна сумма, скрытая политикой доступа.'
    return
  }
  localFieldError.value = null
  const missing = findMissingFields(props.deal, stage)
  if (missing.length > 0) {
    pendingLostStageId.value = null
    if (missing.some(field => !['title', 'amount_minor'].includes(field))) {
      localFieldError.value = 'Для перехода нужны недоступные в карточке поля: ' + missing.map(fieldLabel).join(', ')
      return
    }
    pendingRequiredStage.value = stage
    missingFieldNames.value = missing
    return
  }

  if (stage.semantics !== 'open') {
    pendingLostStageId.value = stage.semantics === 'lost' ? stage.id : null
    selectedLostReasonId.value = ''
    lostIdempotencyKey.value = null
    closeIdempotencyKey.value = null
    emit('previewClose', {
      dealId: props.deal.id,
      targetStageId: stage.id,
      expectedVersion: props.deal.version,
    })
    return
  }
  if (stageIdempotencyTarget.value !== stage.id || !stageIdempotencyKey.value) {
    stageIdempotencyTarget.value = stage.id
    stageIdempotencyKey.value = newSalesIdempotencyKey('deal-stage')
  }
  emit('moveStage', {
    dealId: props.deal.id,
    stageId: stage.id,
    version: props.deal.version,
    idempotencyKey: stageIdempotencyKey.value,
  })
}

defineExpose({
  onStageClick,
  handleF1OpenInvoiceEvent,
  handleF1ReturnToDealEvent,
  openLegacyInvoiceRoute,
  resolveVerifiedReturn,
  requestSavedFilterForCurrentCompany,
  restoreInvoiceFocus,
  openInvoicePdf,
  closeInvoicePdf,
  abortInvoicePdf,
  openInvoiceReadForm,
  closeInvoiceReadForm,
  reconcilePendingDraftAttempt,
  openVerifiedDraftTarget,
  onDraftP3Input,
  requestCompanySwitchWithDraftCheck,
  cancelCompanySwitch,
  confirmDiscardDraftExit,
  leaveAttemptForReconciliation,
  saveDraftAndWaitBeforeExit,
  loadDealInvoicesViaC28,
  draftExitViewState: computed(() => ({
    draftP3Note: draftP3Note.value,
    draftP3Dirty: draftP3Dirty.value,
    exitDialogOpen: exitDialogOpen.value,
    pendingExitCompanyId: pendingExitCompanyId.value,
    isDraftWriteBlocked: isDraftWriteBlocked.value,
    hasActiveDraftOrAttempt: hasActiveDraftOrAttempt.value,
  })),
  draftAttemptViewState: computed(() => ({
    stage: draftAttemptState.value,
    message: draftAttemptMessage.value,
    attemptId: draftAttemptId.value,
    target: draftAttemptTarget.value,
    rightsVersion: draftAttemptRightsVersion.value,
    backRoute: draftAttemptLastBackRoute.value,
    seatAcquired: false as const,
    retryAllowed: false as const,
    postedConfirmed: false as const,
  })),
  f1ListState: computed(() => f1ListState.value),
  f2FormViewState: computed(() => ({
    state: f2FormState.value,
    invoice: f2FormInvoice.value,
    notice: f2FormNotice.value,
    historyMode: f2FormHistoryMode.value,
    mappingVersion: f2FormMappingVersion.value,
    returnKey: f2FormReturnKey.value,
  })),
  pdfViewerState: computed(() => ({
    state: pdfState.value,
    invoiceId: pdfInvoiceId.value,
    revision: pdfRevision.value,
    snapshot: pdfSnapshot.value,
    hasObjectUrl: pdfObjectUrl.value !== null,
    objectUrl: pdfObjectUrl.value,
    message: pdfMessage.value,
  })),
  hasDirtyDraft: computed(() => fieldsDirty.value),
  currentF1Generation,
})

function confirmLostMove() {
  if (!props.deal || props.forbidden || !pendingLostStageId.value || props.busy) return
  if (!canConfirmClose.value || previewStage.value?.id !== pendingLostStageId.value) return
  if (!lostReasonOptions.value.some(opt => opt.value === selectedLostReasonId.value)) {
    lostReasonError.value = 'Выберите причину проигрыша.'
    return
  }
  lostReasonError.value = null
  if (!lostIdempotencyKey.value) {
    lostIdempotencyKey.value = newSalesIdempotencyKey('deal-lost')
  }
  emit('moveStage', {
    dealId: props.deal.id,
    stageId: pendingLostStageId.value,
    version: props.deal.version,
    lostReasonId: selectedLostReasonId.value,
    idempotencyKey: lostIdempotencyKey.value,
  })
  pendingLostStageId.value = null
}

function confirmCloseWon() {
  if (!props.deal || props.forbidden || !props.closePreview || !canConfirmClose.value || previewStage.value?.semantics !== 'won' || props.busy) return
  if (!closeIdempotencyKey.value) {
    closeIdempotencyKey.value = newSalesIdempotencyKey('deal-close')
  }
  emit('moveStage', {
    dealId: props.deal.id,
    stageId: props.closePreview.targetStageId,
    version: props.closePreview.currentVersion,
    idempotencyKey: closeIdempotencyKey.value,
  })
}

function saveDealFields() {
  if (!props.deal || props.forbidden || !props.canEditDeal || props.busy) return
  localFieldError.value = null
  const fields: Record<string, unknown> = {}
  const trimmedTitle = editTitle.value.trim()
  if (!trimmedTitle) {
    localFieldError.value = 'Название сделки не может быть пустым.'
    return
  }
  if (trimmedTitle !== props.deal.title) {
    fields.title = trimmedTitle
  }
  if (!props.amountRedacted) {
    const trimmedAmount = editAmount.value.trim()
    if (trimmedAmount !== '') {
      if (!/^\d+$/.test(trimmedAmount)) {
        localFieldError.value = 'Сумма должна содержать только целые цифры (minor units).'
        return
      }
      if (String(props.deal.amount_minor ?? '') !== trimmedAmount) {
        fields.amount_minor = trimmedAmount
      }
    }
  }
  if (Object.keys(fields).length === 0) return
  if (!patchIdempotencyKey.value) {
    patchIdempotencyKey.value = newSalesIdempotencyKey('deal-patch')
  }
  emit('saveFields', {
    dealId: props.deal.id,
    version: props.deal.version,
    fields,
    idempotencyKey: patchIdempotencyKey.value,
  })
}

function saveRequiredFieldsAndRetry() {
  saveDealFields()
}

function resetFieldDrafts() {
  syncFieldsFromDeal(props.deal)
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape' && !props.overlayOpen && !event.defaultPrevented) {
    if (pdfState.value !== 'idle') {
      event.preventDefault()
      closeInvoicePdf({ restoreFocus: true })
      return
    }
    emit('close')
  }
}

function onHostOpenInvoice(event: Event) {
  handleF1OpenInvoiceEvent(event)
}

function onHostReturnToDeal(event: Event) {
  handleF1ReturnToDealEvent(event)
}

function onPageShow(event: PageTransitionEvent) {
  if (!event.persisted) return
  clearPdfViewer('idle', null)
  if (props.f1ReadActionHost && props.deal && !props.forbidden && isF1ModuleEnabled.value) {
    void loadDealInvoicesViaC28()
  }
}

onMounted(() => {
  unregisterScopeSwitchGuard = session.registerScopeSwitchGuard(() => {
    if (allowNextScopeSwitchOnce) {
      allowNextScopeSwitchOnce = false
      return true
    }
    return requestCompanySwitchWithDraftCheck(null)
  })
  window.addEventListener('keydown', onKeydown)
  window.addEventListener('pageshow', onPageShow)
  if (f1HostRef.value) {
    f1HostRef.value.addEventListener('aifina:open-invoice', onHostOpenInvoice)
    f1HostRef.value.addEventListener('aifina:open-full-ledger', handleF1BlockedLedgerEvent)
    f1HostRef.value.addEventListener('aifina:return-to-deal', onHostReturnToDeal)
    f1HostRef.value.addEventListener('keydown', onF1HostKeydown)
  }
  if (props.f1ActiveInvoiceId) {
    void nextTick().then(() => restoreInvoiceFocus(props.f1ActiveInvoiceId))
  } else {
    heading.value?.focus()
  }
})
onBeforeUnmount(() => {
  unregisterScopeSwitchGuard?.()
  unregisterScopeSwitchGuard = null
  abortExitSaveRequest()
  abortDraftAttemptRequest()
  clearF1LoadedList('idle', null)
  clearPdfViewer('idle', null)
  lastPdfInvoiceId = null
  window.removeEventListener('keydown', onKeydown)
  window.removeEventListener('pageshow', onPageShow)
  if (f1HostRef.value) {
    f1HostRef.value.removeEventListener('aifina:open-invoice', onHostOpenInvoice)
    f1HostRef.value.removeEventListener('aifina:open-full-ledger', handleF1BlockedLedgerEvent)
    f1HostRef.value.removeEventListener('aifina:return-to-deal', onHostReturnToDeal)
    f1HostRef.value.removeEventListener('keydown', onF1HostKeydown)
  }
})
</script>

<template>
  <FxSurface v-if="forbidden" class="deal-panel" data-testid="deal-panel">
    <FxFlex justify="space-between" align="center" gap="sm">
      <FxText as="h2" size="lg" weight="semibold">Карточка сделки</FxText>
      <FxButton size="small" quaternary data-testid="deal-panel-close" @click="emit('close')">Закрыть</FxButton>
    </FxFlex>
    <FxAlert
      type="error"
      title="Доступ к карточке сделки запрещён (403)."
      data-testid="deal-panel-forbidden"
    >
      Поля, стадии, закрытие и хронология скрыты политикой доступа.
    </FxAlert>
  </FxSurface>

  <FxSurface v-else-if="deal" class="deal-panel" data-testid="deal-panel">
    <FxFlex justify="space-between" align="center" gap="sm" wrap>
      <div ref="heading" tabindex="-1">
        <FxText as="h2" size="lg" weight="semibold">{{ deal.title }}</FxText>
        <FxFlex gap="xs" align="center" wrap>
          <FxTag :type="deal.status === 'won' ? 'success' : deal.status === 'lost' ? 'error' : 'info'" size="small">
            {{ deal.status }}
          </FxTag>
          <FxText size="xs" muted>v{{ deal.version }}</FxText>
          <FxText v-if="amountRedacted" size="xs" muted data-testid="deal-amount-redacted">
            Сумма скрыта (FLS)
          </FxText>
          <FxText v-else-if="deal.amount_minor !== undefined && deal.amount_minor !== null" size="sm" weight="medium">
            {{ formatMinorAmount(deal.amount_minor, deal.currency ?? 'RUB') }}
          </FxText>
        </FxFlex>
      </div>
      <FxFlex gap="xs">
        <FxButton size="small" quaternary :disabled="busy" data-testid="deal-panel-refresh" @click="emit('refresh', deal.id)">
          Обновить
        </FxButton>
        <FxButton size="small" quaternary data-testid="deal-panel-close" @click="emit('close')">Закрыть</FxButton>
      </FxFlex>
    </FxFlex>

    <FxAlert
      v-if="error"
      :type="isConflictError ? 'warning' : 'error'"
      :title="error"
      :retry-label="isConflictError ? 'Обновить сделку' : ''"
      data-testid="deal-panel-error"
      @retry="emit('refresh', deal.id)"
    >
      <ul v-if="validationDetails.length > 0" class="deal-panel__details">
        <li v-for="(detail, idx) in validationDetails" :key="idx">{{ detail }}</li>
      </ul>
    </FxAlert>

    <div class="stage-strip" role="list" aria-label="Стадии сделки" data-testid="deal-stage-strip">
      <button
        v-for="stage in orderedStages"
        :key="stage.id"
        type="button"
        role="listitem"
        class="stage-pill"
        :class="{ active: stage.id === deal.stage_id }"
        :disabled="!canMoveStage || busy"
        :data-stage-id="stage.id"
        @click="onStageClick(stage)"
      >
        {{ stage.name }}
      </button>
    </div>

    <div class="deal-mobile-tabs" role="tablist" aria-label="Разделы карточки сделки" data-testid="deal-mobile-tabs">
      <button
        type="button"
        role="tab"
        class="deal-mobile-tab"
        :aria-selected="mobileTab === 'data'"
        :class="{ active: mobileTab === 'data' }"
        data-testid="deal-tab-data"
        @click="mobileTab = 'data'"
      >
        Данные
      </button>
      <button
        type="button"
        role="tab"
        class="deal-mobile-tab"
        :aria-selected="mobileTab === 'history'"
        :class="{ active: mobileTab === 'history' }"
        data-testid="deal-tab-history"
        @click="mobileTab = 'history'"
      >
        История
      </button>
      <button
        type="button"
        role="tab"
        class="deal-mobile-tab"
        :aria-selected="mobileTab === 'items'"
        :class="{ active: mobileTab === 'items' }"
        data-testid="deal-tab-items"
        @click="mobileTab = 'items'"
      >
        Товары
      </button>
    </div>

    <FxSurface v-if="pendingRequiredStage" data-testid="deal-required-fields-box" class="deal-inline-box">
      <FxFlex direction="column" gap="xs">
        <FxText size="sm" weight="semibold">
          Для перехода на «{{ pendingRequiredStage.name }}» заполните обязательные поля:
          {{ missingFieldNames.map(fieldLabel).join(', ') }}
        </FxText>
        <FxFlex gap="xs" wrap>
          <FxButton size="small" type="primary" :disabled="busy || !canEditDeal" @click="saveRequiredFieldsAndRetry">
            Сохранить поля
          </FxButton>
          <FxButton size="small" quaternary @click="pendingRequiredStage = null">Отмена</FxButton>
        </FxFlex>
      </FxFlex>
    </FxSurface>

    <FxSurface v-if="pendingLostStageId" data-testid="deal-lost-reason-box" class="deal-inline-box">
      <FxFlex direction="column" gap="xs">
        <FxText size="sm" weight="medium">Выберите причину проигрыша</FxText>
        <FxAlert v-if="!lostReasonOptions.length" type="warning">Нет доступных причин проигрыша.</FxAlert>
        <FxSelect
          :value="selectedLostReasonId"
          :options="lostReasonOptions"
          placeholder="Причина потери"
          data-testid="deal-lost-reason-select"
          @update:value="onLostReasonChange"
        />
        <FxAlert v-if="lostReasonError" type="warning" :title="lostReasonError" />
        <FxFlex gap="xs">
          <FxButton
            size="small"
            type="primary"
            :disabled="!selectedLostReasonId || busy || !canConfirmClose"
            data-testid="deal-lost-confirm"
            @click="confirmLostMove"
          >
            Подтвердить
          </FxButton>
          <FxButton size="small" quaternary data-testid="deal-lost-cancel" @click="cancelPreview">
            Отмена
          </FxButton>
        </FxFlex>
      </FxFlex>
    </FxSurface>

    <FxAlert
      v-if="closePreviewForbidden"
      type="error"
      title="Предпросмотр закрытия сделки запрещён (403)."
      data-testid="deal-close-preview-forbidden"
    />
    <FxAlert
      v-else-if="closePreviewError"
      type="error"
      :title="closePreviewError"
      data-testid="deal-close-preview-error"
    />
    <FxSurface v-if="closePreview && !closePreviewForbidden" data-testid="deal-close-preview" class="deal-inline-box">
      <FxFlex direction="column" gap="xs">
        <FxText size="sm" weight="semibold">Предпросмотр закрытия сделки</FxText>
        <FxAlert v-if="closePreview.partial" type="warning" title="Часть источников недоступна: показан неполный предпросмотр." />
        <FxText v-if="closePreview.blockers.length > 0" size="xs" muted>
          Причины запрета: {{ closePreview.blockers.length }} (задач: {{ closePreview.openTasks.length }}, предложений: {{ closePreview.activeQuotes.length }}, дел: {{ closePreview.openActivities.length }})
        </FxText>
        <ul v-if="closePreview.openTasks.length > 0" class="deal-blocker-list" data-testid="deal-close-open-tasks">
          <li v-for="task in closePreview.openTasks" :key="task.id">
            <FxButton secondary size="small" @click="emit('openTask', task.id)">
              Задача: {{ task.title }} ({{ task.status }})
            </FxButton>
          </li>
        </ul>
        <ul v-if="closePreview.activeQuotes.length > 0" class="deal-blocker-list" data-testid="deal-close-active-quotes">
          <li v-for="quote in closePreview.activeQuotes" :key="quote.id">
            Предложение: {{ quote.number || quote.quote_id }} ({{ quote.status }})
          </li>
        </ul>
        <ul v-if="closePreview.openActivities.length > 0" class="deal-blocker-list" data-testid="deal-close-open-activities">
          <li v-for="act in closePreview.openActivities" :key="act.id">
            Дело: {{ act.subject }} ({{ act.status }})
          </li>
        </ul>
        <FxFlex gap="xs">
          <FxButton
            size="small"
            type="primary"
            v-if="previewStage?.semantics === 'won'"
            :disabled="!canConfirmClose || busy"
            data-testid="deal-close-confirm"
            @click="confirmCloseWon"
          >
            Закрыть сделку
          </FxButton>
          <FxButton size="small" quaternary data-testid="deal-close-cancel" @click="cancelPreview">
            Отмена
          </FxButton>
        </FxFlex>
      </FxFlex>
    </FxSurface>

    <div class="deal-panel__grid">
      <div class="deal-panel__col" :class="{ 'mobile-hidden': mobileTab !== 'data' && mobileTab !== 'items' }">
        <div v-if="mobileTab === 'data'" class="deal-fields" data-deal-client>
          <FxText>Клиент · {{ deal.client_name || deal.company_name || deal.requester_company_name || '—' }}</FxText>
          <FxText>Следующее дело · {{ deal.next_activity_title || deal.next_activity_at || '—' }}</FxText>
          <FxButton v-if="deal.contact_id" secondary @click="emit('openClient', { entityType: 'contact', id: deal.contact_id })">Контакт</FxButton>
          <FxButton v-if="deal.crm_company_id" secondary @click="emit('openClient', { entityType: 'company', id: deal.crm_company_id })">Компания</FxButton>
          <FxButton v-if="api && canEditDeal" secondary data-pick-client @click="pickingClient = !pickingClient">
            {{ pickingClient ? 'Свернуть' : 'Выбрать клиента' }}
          </FxButton>
        </div>
        <template v-if="api && pickingClient && canEditDeal">
          <ClientPicker v-model="picked" :api="api" :disabled="busy" @open-client="emit('openClient', $event)" />
          <FxButton
            v-if="picked.contactMode === 'existing' && picked.contactId && picked.contactId !== deal.contact_id"
            :disabled="busy"
            data-link-contact
            @click="emit('linkClient', { entityType: 'contact', id: picked.contactId })"
          >Связать контакт</FxButton>
          <FxButton
            v-if="picked.companyMode === 'existing' && picked.companyId && picked.companyId !== deal.crm_company_id"
            :disabled="busy"
            data-link-company
            @click="emit('linkClient', { entityType: 'company', id: picked.companyId })"
          >Связать компанию</FxButton>
        </template>
        <div v-if="canEditDeal && mobileTab !== 'items'" class="deal-fields" data-testid="deal-fields-form">
          <FxInput
            :value="editTitle"
            placeholder="Название сделки"
            :disabled="busy"
            data-testid="deal-edit-title"
            @update:value="onTitleInput"
          />
          <FxInput
            v-if="!amountRedacted"
            :value="editAmount"
            placeholder="Сумма (minor units)"
            :disabled="busy"
            data-testid="deal-edit-amount"
            @update:value="onAmountInput"
          />
          <FxButton size="small" type="primary" :disabled="busy" data-testid="deal-save-fields" @click="saveDealFields">
            Сохранить поля
          </FxButton>
          <FxButton v-if="fieldsDirty" size="small" quaternary :disabled="busy" data-testid="deal-reset-fields" @click="resetFieldDrafts">
            Сбросить
          </FxButton>
        </div>
        <FxAlert v-if="localFieldError" type="warning" :title="localFieldError" data-testid="deal-field-validation-error" />

        <div v-if="deal.sourceRef && mobileTab !== 'items'" class="deal-chatom-link" data-testid="deal-chatom-link">
          <FxText size="xs" muted>Связанный чат Chatom: {{ deal.sourceRef.id }}</FxText>
        </div>

        <div ref="f1HostRef" class="deal-items-entry" :class="{ 'mobile-hidden': mobileTab !== 'items' }" data-testid="deal-items-section">
          <FxFlex justify="space-between" align="center" gap="xs">
            <FxText as="h3" size="sm" weight="semibold">Позиции и предложения</FxText>
            <FxButton
              size="small"
              secondary
              :disabled="busy"
              data-testid="deal-open-quote"
              @click="emit('openQuote', { dealId: deal.id, dealVersion: deal.version })"
            >
              Открыть предложения
            </FxButton>
          </FxFlex>
          <FxAlert
            v-if="f1BlockedNotice"
            type="warning"
            :title="f1BlockedNotice"
            data-testid="deal-f1-blocked-notice"
          />
          <div
            v-if="isF1ModuleEnabled"
            class="deal-f1-invoices-tab-bar"
            data-testid="deal-f1-invoices-tab"
            data-placement-id="aifina_deal_postings_tab"
          >
            <FxFlex justify="space-between" align="center" gap="xs" wrap>
              <nav aria-label="Путь вкладки счетов" class="deal-f1-breadcrumbs" data-testid="deal-f1-breadcrumbs">
                <span>Сделка</span><span aria-hidden="true"> / </span><span>{{ f1InvoicesTabLabel }}</span>
                <span v-if="f1FilterLabel" class="deal-f1-filter-label" data-testid="deal-f1-filter-label">
                  · {{ f1FilterLabel }}
                </span>
              </nav>
              <FxButton
                v-if="draftAttemptLookup"
                size="tiny"
                secondary
                data-testid="deal-draft-reconcile-btn"
                @click="reconcilePendingDraftAttempt()"
              >
                Уточнить результат
              </FxButton>
              <FxButton
                v-if="f1ReadActionHost"
                size="tiny"
                quaternary
                data-testid="deal-f1-refresh-btn"
                @click="loadDealInvoicesViaC28()"
              >
                Обновить
              </FxButton>
            </FxFlex>
          </div>
          <div
            v-if="isF1ModuleEnabled && settlementView"
            class="deal-settlement-summary"
            :data-state="settlementView.state"
            :data-accepted-as-full-success="settlementView.acceptedAsFullSuccess ? 'true' : 'false'"
            :data-financial-commands-disabled="settlementView.financialCommandsDisabled ? 'true' : 'false'"
            :title="settlementView.tooltip"
            data-testid="deal-settlement-summary"
            aria-live="polite"
          >
            <FxFlex justify="space-between" align="center" gap="xs" wrap>
              <FxFlex gap="xs" align="center" wrap>
                <FxTag
                  :type="settlementView.state === 'fresh' ? 'success' : settlementView.state === 'revoked' || settlementView.state === 'conflict' ? 'error' : 'warning'"
                  size="small"
                  data-testid="deal-settlement-status"
                >
                  {{ settlementView.statusLabel }}
                </FxTag>
                <FxText
                  v-if="settlementView.showAge && settlementView.ageSeconds !== null"
                  size="xs"
                  muted
                  data-testid="deal-settlement-age"
                >
                  Возраст сверки: {{ settlementView.ageSeconds }} с
                </FxText>
                <FxText
                  v-if="settlementView.showAge && settlementView.sourceTimeUtc"
                  size="xs"
                  muted
                  data-testid="deal-settlement-source-time"
                >
                  {{ settlementView.sourceTimeUtc }}
                </FxText>
              </FxFlex>
              <FxButton
                v-if="settlementView.state !== 'revoked'"
                size="tiny"
                secondary
                data-testid="deal-settlement-refresh-btn"
                @click="requestSettlementRefresh()"
              >
                Обновить
              </FxButton>
            </FxFlex>
            <FxAlert
              :type="settlementView.state === 'fresh' ? 'info' : settlementView.state === 'revoked' || settlementView.state === 'conflict' ? 'error' : 'warning'"
              :title="settlementView.message"
              data-testid="deal-settlement-message"
            />
            <ul
              v-if="settlementView.showAmounts && settlementView.items.length > 0"
              class="deal-settlement-items"
              data-testid="deal-settlement-items"
            >
              <li
                v-for="row in settlementView.items"
                :key="`${row.invoiceId}:${row.currency}`"
                :data-settlement-invoice-id="row.invoiceId"
              >
                №{{ row.number }} · оплачено {{ row.paidMinor }} {{ row.currency }} · остаток {{ row.dueMinor }} {{ row.currency }} · {{ row.settlementState }}
              </li>
            </ul>
            <div
              v-if="settlementView.showTotals && settlementView.totalsByCurrency.length > 0"
              class="deal-settlement-totals"
              data-testid="deal-settlement-totals"
            >
              <span
                v-for="tot in settlementView.totalsByCurrency"
                :key="tot.currency"
                :data-settlement-total-currency="tot.currency"
              >
                Итого {{ tot.currency }}: оплачено {{ tot.paid.minor }}, остаток {{ tot.due.minor }} ({{ tot.invoiceCount }})
              </span>
            </div>
          </div>
          <FxAlert
            v-if="isF1ModuleEnabled && isLegacyWidget"
            type="warning"
            title="Старый виджет работает только на чтение — запись черновика заблокирована."
            data-testid="deal-legacy-widget-notice"
          />
          <FxAlert
            v-if="isF1ModuleEnabled && !f3DeliveryEnabled"
            type="warning"
            :title="hasAcceptedPendingAttempt ? 'Доставка F3 отключена: принятая попытка на паузе, новых документов нет.' : 'Доставка F3 отключена: новые отправки остановлены.'"
            data-testid="deal-f3-paused-notice"
          />
          <div
            v-if="isF1ModuleEnabled && (draftAttemptLookup || draftSaveBeforeExit || isLegacyWidget || !f3DeliveryEnabled)"
            class="deal-draft-p3-editor"
            data-testid="deal-draft-p3-editor"
          >
            <input
              ref="draftP3InputRef"
              type="text"
              class="deal-draft-p3-input"
              :value="draftP3Note"
              :disabled="isLegacyWidget || forbidden || session.protectedViewHidden"
              placeholder="Комментарий к вводу P3"
              data-testid="deal-draft-p3-input"
              @input="onDraftP3Input(($event.target as HTMLInputElement).value)"
            />
          </div>
          <div
            v-if="isF1ModuleEnabled && exitDialogOpen"
            role="alertdialog"
            aria-label="Несохранённый ввод перед сменой компании"
            class="deal-exit-draft-dialog"
            data-testid="deal-exit-draft-dialog"
          >
            <FxText size="xs" weight="semibold">
              Есть несохранённый ввод или ожидающая попытка. Выберите действие перед сменой компании.
            </FxText>
            <FxAlert v-if="exitNotice" :type="exitNoticeType" :title="exitNotice" data-testid="deal-exit-draft-notice" />
            <FxFlex gap="xs" wrap>
              <FxButton
                size="tiny"
                type="primary"
                data-testid="deal-exit-cancel-btn"
                @click="cancelCompanySwitch()"
              >
                Вернуться к вводу
              </FxButton>
              <FxButton
                v-if="draftSaveBeforeExit"
                size="tiny"
                secondary
                :disabled="exitBusy || isDraftWriteBlocked"
                data-testid="deal-exit-save-btn"
                @click="saveDraftAndWaitBeforeExit()"
              >
                Сохранить в А
              </FxButton>
              <FxButton
                v-if="hasAcceptedPendingAttempt"
                size="tiny"
                secondary
                data-testid="deal-exit-keep-pending-btn"
                @click="leaveAttemptForReconciliation()"
              >
                Оставить на сверке
              </FxButton>
              <FxButton
                size="tiny"
                quaternary
                data-testid="deal-exit-discard-btn"
                @click="confirmDiscardDraftExit()"
              >
                Выйти без сохранения
              </FxButton>
            </FxFlex>
          </div>
          <div
            v-if="isF1ModuleEnabled && draftAttemptState !== 'idle'"
            class="deal-draft-attempt-panel"
            :data-state="draftAttemptState"
            data-testid="deal-draft-attempt-panel"
            aria-live="polite"
          >
            <FxFlex justify="space-between" align="center" gap="xs" wrap>
              <FxText size="xs" weight="semibold" data-testid="deal-draft-attempt-status">
                {{ draftAttemptMessage }}
              </FxText>
              <button
                v-if="draftAttemptState === 'committed' && draftAttemptTarget"
                ref="draftOpenBtnRef"
                type="button"
                class="deal-draft-open-btn"
                data-testid="deal-draft-open-btn"
                @click="openVerifiedDraftTarget()"
              >
                Открыть
              </button>
            </FxFlex>
            <FxText v-if="draftAttemptId" size="xs" muted data-testid="deal-draft-attempt-id">
              Попытка: {{ draftAttemptId }}
            </FxText>
            <FxText v-if="draftAttemptState === 'committed' && draftAttemptTarget" size="xs" muted data-testid="deal-draft-target-summary">
              {{ draftAttemptTarget.invoiceId }} · {{ draftAttemptTarget.cmdReceiptId }} · DRAFT v{{ draftAttemptTarget.documentVersion }}
            </FxText>
          </div>
          <FxAlert
            v-if="isF1ModuleEnabled && f1ListError"
            :type="f1ListState === 'forbidden' ? 'error' : 'warning'"
            :title="f1ListError"
            :data-testid="f1ListState === 'forbidden' ? 'deal-f1-invoices-forbidden' : 'deal-f1-invoices-error'"
          />
          <ul
            v-if="isF1ModuleEnabled && displayInvoiceRows.length > 0"
            ref="f1ListRef"
            tabindex="-1"
            class="deal-f1-invoices"
            data-testid="deal-f1-invoices-list"
            aria-label="Связанные счета"
          >
            <li v-for="inv in displayInvoiceRows" :key="inv.invoiceId">
              <button
                type="button"
                class="deal-f1-invoice-btn"
                :data-f1-invoice-id="inv.invoiceId"
                :aria-current="f1ActiveInvoiceId === inv.invoiceId ? 'true' : undefined"
                @click="
                  openLegacyInvoiceRoute(
                    `/app/accounting/invoices/${encodeURIComponent(inv.invoiceId)}?dealUuid=${encodeURIComponent(deal.id)}${inv.snapshot ? `&snapshot=${encodeURIComponent(inv.snapshot)}` : ''}${inv.revision ? `&revision=${encodeURIComponent(inv.revision)}` : ''}`,
                  )
                "
              >
                №{{ inv.number }}<span v-if="inv.date"> от {{ inv.date }}</span><span v-if="inv.balanceMinor !== undefined"> · {{ inv.balanceMinor }} {{ inv.currency === 'RUB' ? 'копеек' : (inv.currency ?? 'minor') }} к оплате</span>
              </button>
              <button
                type="button"
                class="deal-f1-invoice-form-btn"
                :data-f1-invoice-form-id="inv.invoiceId"
                @click="openInvoiceReadForm(inv)"
              >
                Открыть форму
              </button>
              <button
                v-if="canOpenInvoicePdf(inv)"
                type="button"
                class="deal-f1-invoice-pdf-btn"
                :data-f1-invoice-pdf-id="inv.invoiceId"
                @click="openInvoicePdf({ invoiceId: inv.invoiceId, revision: inv.revision, snapshot: inv.snapshot })"
              >
                PDF
              </button>
              <span
                v-else-if="inv.allowedActions !== undefined && !inv.allowedActions.includes('pdf')"
                class="deal-f1-invoice-pdf-unavailable"
                :data-f1-invoice-pdf-unavailable="inv.invoiceId"
              >
                PDF недоступен — запросите у ответственного
              </span>
            </li>
          </ul>
          <div
            v-else-if="isF1ModuleEnabled && f1ActiveInvoiceId"
            ref="f1ListRef"
            tabindex="-1"
            class="deal-f1-invoices-empty"
            data-testid="deal-f1-invoices-list"
            aria-label="Связанные счета"
          >
            <FxText size="xs" muted>Счёт недоступен в текущем списке.</FxText>
          </div>
          <FxButton
            v-if="isF1ModuleEnabled && f1ReadActionHost && f1NextCursor"
            size="small"
            secondary
            data-testid="deal-f1-load-more"
            @click="loadDealInvoicesViaC28({ cursor: f1NextCursor, append: true })"
          >
            Загрузить ещё
          </FxButton>
          <div
            v-if="isF1ModuleEnabled && pdfState !== 'idle'"
            class="deal-f1-pdf-panel"
            :data-state="pdfState"
            data-testid="deal-f1-pdf-panel"
          >
            <FxFlex justify="space-between" align="center" gap="xs">
              <FxText size="xs" weight="semibold">
                Просмотр PDF<span v-if="pdfInvoiceId"> · {{ pdfInvoiceId }}</span><span v-if="pdfRevision"> · rev {{ pdfRevision }}</span>
              </FxText>
              <FxButton
                size="small"
                quaternary
                data-testid="deal-f1-pdf-close"
                @click="closeInvoicePdf({ restoreFocus: true })"
              >
                Закрыть PDF
              </FxButton>
            </FxFlex>
            <FxAlert
              v-if="pdfMessage"
              :type="pdfState === 'loading' ? 'info' : 'warning'"
              :title="pdfMessage"
              data-testid="deal-f1-pdf-notice"
            />
            <object
              v-if="pdfState === 'ready' && pdfObjectUrl"
              :data="pdfObjectUrl"
              type="application/pdf"
              class="deal-f1-pdf-object"
              data-testid="deal-f1-pdf-viewer"
              aria-label="Просмотр счёта PDF"
            >
              <FxText size="xs" muted>
                Встроенный просмотр PDF не поддерживается браузером. Закройте просмотр и запросите документ у ответственного.
              </FxText>
            </object>
          </div>
          <div
            v-if="isF1ModuleEnabled && f2FormState !== 'idle'"
            class="deal-f2-form-panel"
            :data-state="f2FormState"
            data-testid="deal-f2-form-panel"
            aria-label="Форма просмотра счёта"
          >
            <FxFlex justify="space-between" align="center" gap="xs">
              <FxText size="xs" weight="semibold">
                Форма счёта<span v-if="f2FormInvoice"> · №{{ f2FormInvoice.number }}</span><span v-if="f2FormInvoice?.revision"> · {{ f2FormInvoice.revision }}</span>
              </FxText>
              <FxButton
                size="small"
                quaternary
                data-testid="deal-f2-form-close"
                @click="closeInvoiceReadForm({ restoreFocus: true })"
              >
                Закрыть форму
              </FxButton>
            </FxFlex>
            <FxText v-if="f2FormState === 'open' && f2FormInvoice?.balanceMinor !== undefined" size="xs" data-testid="deal-f2-form-balance">
              Остаток: {{ f2FormInvoice.balanceMinor }} {{ f2FormInvoice.currency === 'RUB' ? 'копеек RUB' : (f2FormInvoice.currency ?? 'minor') }}
            </FxText>
            <FxAlert
              v-if="f2FormNotice"
              :type="f2FormState === 'blocked' ? 'warning' : 'info'"
              :title="f2FormNotice"
              data-testid="deal-f2-form-notice"
            />
          </div>
          <FxButton
            v-if="isF1ModuleEnabled && (f1ActiveInvoiceId || f1ReturnKey)"
            size="small"
            quaternary
            data-testid="deal-f1-return-btn"
            @click="resolveVerifiedReturn({ source: 'button' })"
          >
            Назад к списку счетов
          </FxButton>
        </div>

        <div class="deal-history" :class="{ 'mobile-hidden': mobileTab !== 'data' }" data-testid="deal-stage-history">
          <FxText as="h3" size="sm" weight="semibold">Хронология стадий</FxText>
          <ul v-if="deal.stage_history && deal.stage_history.length > 0">
            <li v-for="entry in deal.stage_history" :key="entry.id">
              <span>#{{ entry.visit_seq }} · {{ entry.transition_kind }} · </span>
              <span>{{ stageNameById.get(entry.to_stage_id) ?? entry.to_stage_id }}</span>
            </li>
          </ul>
          <FxText v-else size="xs" muted>История переходов пуста.</FxText>
        </div>
      </div>

      <div class="deal-panel__col" :class="{ 'mobile-hidden': mobileTab !== 'history' }">
        <NextActivity
          v-if="showNextActivityPrompt"
          :deal-id="deal.id"
          :stage-name="stageNameById.get(deal.stage_id)"
          :busy="nextActivityBusy || busy"
          :error="nextActivityError"
          :forbidden="nextActivityForbidden"
          :validation-details="nextActivityValidationDetails"
          :initial-type="nextActivityInitialType"
          :success-seq="nextActivitySuccessSeq"
          @create="emit('createNextActivity', $event)"
          @cancel="emit('dismissNextActivity')"
        />

        <ActivityTimeline
          :key="deal.id"
          @create-task="emit('createTask')"          v-if="timeline !== undefined || timelineForbidden || timelineError || timelineLoading"
          :entries="timeline ?? []"
          :has-more="timelineHasMore"
          :busy="busy"
          :loading="timelineLoading"
          :error="timelineError"
          :forbidden="timelineForbidden"
          :can-complete="canCompleteActivity"
          :completing-id="completingActivityId"
          :can-add-note="canAddTimelineNote"
          :note-busy="noteBusy"
          :note-error="noteError"
          :note-success-seq="noteSuccessSeq"
          @filter-change="emit('timelineFilterChange', $event)"
          @load-more="emit('timelineLoadMore')"
          @retry="emit('timelineRetry')"
          @complete-activity="emit('completeActivity', $event)"
          @create-note="emit('createNote', $event)"
          @open-entry="emit('openTimelineEntry', $event)"
          @quick-action="emit('requestNextActivity', $event)"
        />
      </div>
    </div>
  </FxSurface>
</template>

<style scoped>
.deal-panel {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: var(--spacing-md, 16px);
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-md, 8px);
  background: var(--color-bg-elevated, transparent);
}
.deal-panel__details,
.deal-blocker-list {
  margin: 4px 0 0;
  padding-left: 18px;
  font-size: 12px;
}
.deal-inline-box {
  padding: var(--spacing-sm, 12px);
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: 6px;
}
.stage-strip {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.stage-pill {
  padding: 6px 10px;
  border-radius: 6px;
  border: 1px solid var(--fx-border, var(--color-border, #d0d7de));
  background: transparent;
  cursor: pointer;
}
.stage-pill.active {
  font-weight: 600;
  border-color: var(--fx-accent, var(--color-action-primary, #2563eb));
}
.stage-pill:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}
.deal-panel__grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  gap: 12px;
  align-items: start;
}
.deal-panel__col {
  display: flex;
  flex-direction: column;
  gap: 10px;
  min-width: 0;
}
.deal-fields {
  display: flex;
  gap: 8px;
  align-items: center;
  flex-wrap: wrap;
}
.deal-items-entry {
  padding: 8px 10px;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: 6px;
}
.deal-mobile-tabs {
  display: none;
  gap: 6px;
}
.deal-mobile-tab {
  flex: 1 1 0;
  padding: 6px 8px;
  border-radius: 6px;
  border: 1px solid var(--color-border, #d0d7de);
  background: transparent;
  cursor: pointer;
}
.deal-mobile-tab.active {
  font-weight: 600;
  border-color: var(--color-action-primary, #2563eb);
}
@media (max-width: 768px) {
  .deal-panel__grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .deal-mobile-tabs {
    display: flex;
  }
  .mobile-hidden {
    display: none;
  }
}
</style>
