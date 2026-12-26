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
  clearF2ReadForm('idle', null)
  const focusTarget = options?.restoreFocus === false ? 'none' : restoreInvoiceFocus(closedInvoiceId)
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
  loadDealInvoicesViaC28,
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
