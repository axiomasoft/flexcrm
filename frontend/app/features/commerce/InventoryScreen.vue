<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { routeLocationKey } from 'vue-router'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import FxSearchInput from '~/components/ui/FxSearchInput.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxFlex, FxInput, FxSelect, FxSpin, FxTag, FxText } from '~/components/ui/controls'
import { contextSignal, getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'

export type StockDocumentKind =
  | 'receipt'
  | 'issue'
  | 'transfer'
  | 'writeoff'
  | 'count'
  | 'reversal'

export type StockDocumentState =
  | 'draft'
  | 'posting'
  | 'in_transit'
  | 'posted'
  | 'reversed'
  | 'uncertain'
  | 'cancelled'

export interface StockDocumentLine {
  id?: string
  line_no: number
  item_id: string
  from_location_id?: string | null
  to_location_id?: string | null
  unit: string
  quantity_units: number | string
  expected_on_hand?: number | string | null
  state?: string | null
  receipt_ref?: string | null
  transfer_id?: string | null
}

export interface StockDocumentRecord {
  id: string
  store_id?: string
  channel_id?: string
  source_location_id: string
  target_location_id?: string | null
  number: string
  kind: StockDocumentKind
  state: StockDocumentState
  occurred_at: string
  source_ref?: string | null
  reversed_document_id?: string | null
  reversal_reason?: string | null
  dispatch_state?: string | null
  receive_state?: string | null
  posted_at?: string | null
  dispatched_at?: string | null
  received_at?: string | null
  version: number
  lines?: StockDocumentLine[]
}

export interface InventoryOption {
  id: string
  label: string
  code?: string
}

export interface StockDocumentDraftLine {
  localKey: string
  variantId: string
  quantity: string
  expectedOnHand: string
  unit: string
}

type CreatableKind = 'receipt' | 'transfer' | 'writeoff' | 'count'
type BackendListKind = 'receipt' | 'transfer' | 'count' | 'writeoff' | 'reversal'

const props = withDefaults(defineProps<{
  storeId?: string
  channelId?: string
  documentId?: string
  documents?: StockDocumentRecord[] | null
  stores?: InventoryOption[]
  channels?: InventoryOption[]
  warehouses?: InventoryOption[]
  availableStock?: Record<string, number>
  canManageStock?: boolean
  loading?: boolean
  busy?: boolean
  error?: string | null
  errorStatus?: number | null
  sourceConnected?: boolean
}>(), {
  storeId: '',
  channelId: '',
  documentId: '',
  documents: undefined,
  stores: () => [],
  channels: () => [],
  warehouses: () => [],
  availableStock: () => ({}),
  canManageStock: true,
  loading: false,
  busy: false,
  error: null,
  errorStatus: null,
  sourceConnected: undefined,
})

const emit = defineEmits<{
  retry: []
  scopeChange: [scopeKey: string]
  storeChange: [storeId: string]
  channelChange: [channelId: string]
  documentUpdated: [document: StockDocumentRecord]
}>()

const KIND_LABELS: Record<StockDocumentKind, string> = {
  receipt: 'Приход',
  issue: 'Расход',
  transfer: 'Перемещение',
  writeoff: 'Списание',
  count: 'Инвентаризация',
  reversal: 'Сторно',
}

const KIND_TAG_TYPES: Record<StockDocumentKind, 'success' | 'warning' | 'info' | 'error' | 'default'> = {
  receipt: 'success',
  issue: 'info',
  transfer: 'info',
  writeoff: 'warning',
  count: 'default',
  reversal: 'error',
}

const STATE_LABELS: Record<StockDocumentState, string> = {
  draft: 'Черновик',
  posting: 'Проводится',
  in_transit: 'В пути',
  posted: 'Проведён',
  reversed: 'Сторнирован',
  uncertain: 'Требует сверки',
  cancelled: 'Отменён',
}

const STATE_TAG_TYPES: Record<StockDocumentState, 'success' | 'warning' | 'info' | 'error' | 'default'> = {
  draft: 'default',
  posting: 'info',
  in_transit: 'warning',
  posted: 'success',
  reversed: 'error',
  uncertain: 'warning',
  cancelled: 'default',
}

const KIND_FILTER_OPTIONS = [
  { value: 'all', label: 'Все типы' },
  { value: 'receipt', label: 'Приход' },
  { value: 'issue', label: 'Расход' },
  { value: 'transfer', label: 'Перемещение' },
  { value: 'writeoff', label: 'Списание' },
  { value: 'count', label: 'Инвентаризация' },
  { value: 'reversal', label: 'Сторно' },
]

const STATE_FILTER_OPTIONS = [
  { value: 'all', label: 'Все статусы' },
  { value: 'draft', label: 'Черновик' },
  { value: 'posting', label: 'Проводится' },
  { value: 'in_transit', label: 'В пути' },
  { value: 'posted', label: 'Проведён' },
  { value: 'reversed', label: 'Сторнирован' },
  { value: 'uncertain', label: 'Требует сверки' },
  { value: 'cancelled', label: 'Отменён' },
]

const CREATE_KIND_OPTIONS = [
  { value: 'receipt', label: 'Приход' },
  { value: 'transfer', label: 'Перемещение' },
  { value: 'writeoff', label: 'Списание' },
  { value: 'count', label: 'Инвентаризация' },
]

const BACKEND_LIST_KINDS = new Set<BackendListKind>(['receipt', 'transfer', 'count', 'writeoff', 'reversal'])
const POSITIVE_INT_RE = /^[1-9]\d*$/
const NON_NEGATIVE_INT_RE = /^\d+$/

const session = useSessionStore()
const route = inject(routeLocationKey, null)

const isControlledMode = computed(() => props.documents !== undefined)
const scopeKey = computed(() => JSON.stringify(session.queryScope))

function readRouteQueryParam(key: string): string {
  const raw = route?.query?.[key]
  if (typeof raw === 'string') return raw.trim()
  if (Array.isArray(raw) && typeof raw[0] === 'string') return raw[0].trim()
  return ''
}

const selectedStoreId = ref(props.storeId.trim() || readRouteQueryParam('store_id'))
const selectedChannelId = ref(props.channelId.trim() || readRouteQueryParam('channel_id'))
const kindFilter = ref<'all' | StockDocumentKind>('all')
const stateFilter = ref<'all' | StockDocumentState>('all')
const search = ref('')

const liveDocuments = ref<StockDocumentRecord[]>([])
const liveLoading = ref(false)
const liveBusy = ref(false)
const liveError = ref<string | null>(null)
const liveErrorStatus = ref<number | null>(null)
const forbiddenLocked = ref(false)

const actionError = ref<string | null>(null)
const actionErrorStatus = ref<number | null>(null)
const actionSuccess = ref<string | null>(null)

const detailSheetOpen = ref(false)
const activeDocument = ref<StockDocumentRecord | null>(null)
const detailLoading = ref(false)
const printPreviewMode = ref(false)

const summarySheetOpen = ref(false)
const summaryDocument = ref<StockDocumentRecord | null>(null)

const reverseSheetOpen = ref(false)
const reverseTarget = ref<StockDocumentRecord | null>(null)
const reverseReason = ref('')
const reverseError = ref<string | null>(null)

const createSheetOpen = ref(false)
const createFormError = ref<string | null>(null)
let lineSeq = 0
const draft = reactive({
  kind: 'receipt' as CreatableKind,
  warehouseId: '',
  targetWarehouseId: '',
  documentAt: new Date().toISOString().slice(0, 19) + 'Z',
  basisRef: '',
  reason: '',
  lines: [] as StockDocumentDraftLine[],
})

let listAbortController: AbortController | null = null
let detailAbortController: AbortController | null = null
const actionAbortControllers = new Set<AbortController>()
let listRequestSeq = 0
let detailRequestSeq = 0
let mounted = false

function nextLineKey(): string {
  lineSeq += 1
  return `line-${lineSeq}`
}

function createEmptyLine(): StockDocumentDraftLine {
  return {
    localKey: nextLineKey(),
    variantId: '',
    quantity: '',
    expectedOnHand: '',
    unit: 'шт',
  }
}

function resetDraft(kind: CreatableKind = 'receipt'): void {
  draft.kind = kind
  draft.warehouseId = props.warehouses[0]?.id ?? ''
  draft.targetWarehouseId = ''
  draft.documentAt = new Date().toISOString().replace(/\.\d{3}Z$/, 'Z')
  draft.basisRef = ''
  draft.reason = ''
  draft.lines = [createEmptyLine()]
  createFormError.value = null
}

function readCookie(name: string): string | null {
  if (typeof document === 'undefined') return null
  const prefix = `${encodeURIComponent(name)}=`
  for (const part of document.cookie.split(';')) {
    const trimmed = part.trim()
    if (trimmed.startsWith(prefix)) return decodeURIComponent(trimmed.slice(prefix.length))
  }
  return null
}

function buildContextHeaders(extra: Record<string, string> = {}): Record<string, string> {
  const ctx = session.contextHeaders
  const headers: Record<string, string> = {
    Accept: 'application/json',
    ...extra,
  }
  if (ctx.companyId) headers['FlexCrm-Company-Id'] = ctx.companyId
  if (ctx.activeRoleId) headers['FlexCrm-Active-Role'] = ctx.activeRoleId
  return headers
}

function combineSignals(local?: AbortSignal): AbortSignal {
  const ctxSignal = session.contextHeaders.signal ?? contextSignal()
  if (!local) return ctxSignal
  if (typeof AbortSignal.any === 'function') {
    return AbortSignal.any([ctxSignal, local])
  }
  const combined = new AbortController()
  const onAbort = () => combined.abort()
  if (ctxSignal.aborted || local.aborted) {
    combined.abort()
    return combined.signal
  }
  ctxSignal.addEventListener('abort', onAbort, { once: true })
  local.addEventListener('abort', onAbort, { once: true })
  return combined.signal
}

function apiBaseUrl(): string {
  return getRuntimeConfigSnapshot().apiBaseUrl.replace(/\/+$/, '')
}

function abortListRequest(): void {
  listAbortController?.abort()
  listAbortController = null
}

function abortDetailRequest(): void {
  detailAbortController?.abort()
  detailAbortController = null
}

function abortActionRequests(): void {
  for (const controller of actionAbortControllers) {
    controller.abort()
  }
  actionAbortControllers.clear()
}

function abortAllRequests(): void {
  abortListRequest()
  abortDetailRequest()
  abortActionRequests()
}

function isAbortError(err: unknown): boolean {
  if (!err || typeof err !== 'object') return false
  const name = 'name' in err ? String((err as { name?: unknown }).name) : ''
  return name === 'AbortError' || name === 'CanceledError'
}

function extractErrorStatus(err: unknown): number | null {
  if (!err || typeof err !== 'object') return null
  if ('status' in err && typeof (err as { status?: unknown }).status === 'number') {
    return (err as { status: number }).status
  }
  return null
}

function createIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  return `inv-${Date.now()}-${Math.random().toString(16).slice(2)}`
}

async function parseErrorDetail(res: Response, fallback: string): Promise<string> {
  try {
    const body = (await res.json()) as Record<string, unknown>
    if (typeof body.detail === 'string' && body.detail.trim()) return body.detail.trim()
    if (typeof body.message === 'string' && body.message.trim()) return body.message.trim()
    if (typeof body.title === 'string' && body.title.trim()) return body.title.trim()
  } catch {
    // Response may not be JSON; fall back to status-based Russian message.
  }
  if (res.status === 401) return 'Сессия истекла. Выполните вход снова.'
  if (res.status === 403) return 'Нет доступа к складским документам в текущей роли.'
  if (res.status === 404) return 'Складской документ не найден.'
  if (res.status === 409) return 'Конфликт версии или состояния документа. Обновите список.'
  if (res.status === 422) return 'Проверьте корректность полей складского документа.'
  return fallback
}

function createHttpError(status: number, message: string): Error & { status: number } {
  return Object.assign(new Error(message), { status })
}

function unwrapListPayload(payload: unknown): StockDocumentRecord[] {
  if (Array.isArray(payload)) return payload as StockDocumentRecord[]
  if (payload && typeof payload === 'object') {
    const record = payload as Record<string, unknown>
    if (Array.isArray(record.data)) return record.data as StockDocumentRecord[]
    if (Array.isArray(record.items)) return record.items as StockDocumentRecord[]
  }
  return []
}

function unwrapDocumentPayload(payload: unknown): StockDocumentRecord | null {
  if (!payload || typeof payload !== 'object') return null
  const record = payload as Record<string, unknown>
  if (record.data && typeof record.data === 'object' && !Array.isArray(record.data)) {
    return record.data as StockDocumentRecord
  }
  if (typeof record.id === 'string') {
    return record as unknown as StockDocumentRecord
  }
  return null
}

function isSameScopeAndSelectors(
  capturedScope: string,
  capturedEpoch: number,
  capturedStore: string,
  capturedChannel: string,
): boolean {
  return (
    scopeKey.value === capturedScope &&
    session.contextEpoch === capturedEpoch &&
    selectedStoreId.value === capturedStore &&
    selectedChannelId.value === capturedChannel
  )
}

function lockForbidden(): void {
  abortAllRequests()
  forbiddenLocked.value = true
  liveDocuments.value = []
  liveLoading.value = false
  liveBusy.value = false
  detailSheetOpen.value = false
  activeDocument.value = null
  detailLoading.value = false
  printPreviewMode.value = false
  summarySheetOpen.value = false
  summaryDocument.value = null
  reverseSheetOpen.value = false
  reverseTarget.value = null
  reverseReason.value = ''
  reverseError.value = null
  createSheetOpen.value = false
  createFormError.value = null
  actionError.value = null
  actionSuccess.value = null
}

function clearStoreScopedState(): void {
  abortAllRequests()
  liveDocuments.value = []
  liveError.value = null
  liveErrorStatus.value = null
  actionError.value = null
  actionErrorStatus.value = null
  actionSuccess.value = null
  detailSheetOpen.value = false
  activeDocument.value = null
  detailLoading.value = false
  printPreviewMode.value = false
  summarySheetOpen.value = false
  summaryDocument.value = null
  reverseSheetOpen.value = false
  reverseTarget.value = null
  reverseReason.value = ''
  reverseError.value = null
  createSheetOpen.value = false
  resetDraft('receipt')
}

function clearAllTransientState(resetSelectors: boolean): void {
  clearStoreScopedState()
  search.value = ''
  kindFilter.value = 'all'
  stateFilter.value = 'all'
  forbiddenLocked.value = false
  if (resetSelectors && !props.storeId.trim() && !readRouteQueryParam('store_id')) {
    selectedStoreId.value = ''
  }
  if (resetSelectors && !props.channelId.trim() && !readRouteQueryParam('channel_id')) {
    selectedChannelId.value = ''
  }
}

async function inventoryRequest(
  path: string,
  options: {
    method?: 'GET' | 'POST' | 'PATCH'
    query?: Record<string, string | number | undefined>
    body?: unknown
    idempotencyKey?: string
    signal?: AbortSignal
    fallbackError: string
  },
): Promise<unknown> {
  const method = options.method ?? 'GET'
  const params = new URLSearchParams()
  if (options.query) {
    for (const [k, v] of Object.entries(options.query)) {
      if (v !== undefined && v !== '') params.set(k, String(v))
    }
  }
  const qs = params.toString()
  const url = `${apiBaseUrl()}${path}${qs ? `?${qs}` : ''}`
  const extra: Record<string, string> = {}
  if (options.body !== undefined) extra['Content-Type'] = 'application/json'
  if (options.idempotencyKey) extra['Idempotency-Key'] = options.idempotencyKey
  if (method !== 'GET') {
    const xsrf = readCookie('XSRF-TOKEN')
    if (xsrf) extra['X-XSRF-TOKEN'] = xsrf
  }

  const res = await fetch(url, {
    method,
    credentials: 'include',
    cache: 'no-store',
    redirect: 'error',
    headers: buildContextHeaders(extra),
    signal: combineSignals(options.signal),
    body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
  })

  if (!res.ok) {
    const message = await parseErrorDetail(res, options.fallbackError)
    throw createHttpError(res.status, message)
  }

  if (res.status === 204) return null
  return res.json()
}

const isForbidden = computed(
  () => forbiddenLocked.value || props.errorStatus === 403 || liveErrorStatus.value === 403 || actionErrorStatus.value === 403,
)

const isConnected = computed(() => props.sourceConnected !== false)

const hasSelectors = computed(() => Boolean(selectedStoreId.value.trim() && selectedChannelId.value.trim()))

const storeSelectOptions = computed(() =>
  props.stores.map((s) => ({ value: s.id, label: s.code ? `${s.label} (${s.code})` : s.label })),
)

const channelSelectOptions = computed(() =>
  props.channels.map((c) => ({ value: c.id, label: c.code ? `${c.label} (${c.code})` : c.label })),
)

const warehouseSelectOptions = computed(() =>
  props.warehouses.map((w) => ({ value: w.id, label: w.code ? `${w.label} (${w.code})` : w.label })),
)

const storeLabelById = computed(() => new Map(props.stores.map((s) => [s.id, s.label])))
const channelLabelById = computed(() => new Map(props.channels.map((c) => [c.id, c.label])))
const warehouseLabelById = computed(() => new Map(props.warehouses.map((w) => [w.id, w.label])))

function resolveStoreLabel(id?: string | null): string {
  if (!id) return 'Склад не выбран'
  return storeLabelById.value.get(id) ?? id
}

function resolveChannelLabel(id?: string | null): string {
  if (!id) return 'Канал не выбран'
  return channelLabelById.value.get(id) ?? id
}

function resolveWarehouseLabel(id?: string | null): string {
  if (!id) return '—'
  return warehouseLabelById.value.get(id) ?? id
}

function formatRouteSides(doc: StockDocumentRecord): string {
  const src = resolveWarehouseLabel(doc.source_location_id)
  const dst = resolveWarehouseLabel(doc.target_location_id)
  switch (doc.kind) {
    case 'receipt':
      return `Поставщик → ${src}`
    case 'transfer':
      return `${src} → ${dst}`
    case 'writeoff':
      return `${src} → Списание`
    case 'issue':
      return `${src} → Расход`
    case 'count':
      return `${src} (пересчёт)`
    case 'reversal':
      return `Сторно → ${src}`
    default:
      return src
  }
}

function formatOccurredAt(raw?: string | null): string {
  if (!raw) return '—'
  const parsed = new Date(raw)
  if (Number.isNaN(parsed.getTime())) return raw
  return new Intl.DateTimeFormat('ru-RU', {
    dateStyle: 'short',
    timeStyle: 'short',
  }).format(parsed)
}

function getKindLabel(kind: StockDocumentKind): string {
  return KIND_LABELS[kind] ?? kind
}

function getKindTagType(kind: StockDocumentKind) {
  return KIND_TAG_TYPES[kind] ?? 'default'
}

function getStateLabel(state: StockDocumentState): string {
  return STATE_LABELS[state] ?? state
}

function getStateTagType(state: StockDocumentState) {
  return STATE_TAG_TYPES[state] ?? 'default'
}

function computePostingBlockers(doc: StockDocumentRecord): string[] {
  const blockers: string[] = []
  if (doc.state !== 'draft') {
    blockers.push('Проведение доступно только для документов в статусе «Черновик».')
  }
  if (!doc.source_location_id) {
    blockers.push('Не указан склад-источник.')
  }
  if (doc.kind === 'transfer') {
    if (!doc.target_location_id) {
      blockers.push('Для перемещения укажите склад-получатель.')
    } else if (doc.target_location_id === doc.source_location_id) {
      blockers.push('Склад-источник и склад-получатель не могут совпадать.')
    }
  }
  if (doc.kind === 'writeoff' && !doc.reversal_reason?.trim()) {
    blockers.push('Для списания необходимо указать причину.')
  }
  const lines = doc.lines ?? []
  if (!lines.length) {
    blockers.push('В документе нет ни одной позиции.')
    return blockers
  }
  const isOutbound = doc.kind === 'transfer' || doc.kind === 'writeoff' || doc.kind === 'issue'
  for (const line of lines) {
    const qtyNum = Number(line.quantity_units)
    if (!Number.isInteger(qtyNum) || (doc.kind === 'count' ? qtyNum < 0 : qtyNum <= 0)) {
      blockers.push(`Строка ${line.line_no}: некорректное количество (${line.quantity_units}).`)
      continue
    }
    if (isOutbound) {
      const availKey = `${doc.source_location_id}:${line.item_id}`
      if (Object.prototype.hasOwnProperty.call(props.availableStock, availKey)) {
        const available = props.availableStock[availKey]!
        if (qtyNum > available) {
          blockers.push(
            `Строка ${line.line_no} (${line.item_id}): недостаточно остатка (доступно ${available}, требуется ${qtyNum}).`,
          )
        }
      }
    }
  }
  return blockers
}

const summaryBlockers = computed(() =>
  summaryDocument.value ? computePostingBlockers(summaryDocument.value) : [],
)

const activeDocuments = computed<StockDocumentRecord[]>(() => {
  if (isForbidden.value || !isConnected.value) return []
  const source = isControlledMode.value ? (props.documents ?? []) : liveDocuments.value
  return Array.isArray(source) ? source : []
})

const hasActiveFilters = computed(
  () => kindFilter.value !== 'all' || stateFilter.value !== 'all' || search.value.trim().length > 0,
)

const filteredDocuments = computed(() => {
  const q = search.value.trim().toLowerCase()
  return activeDocuments.value.filter((doc) => {
    if (selectedStoreId.value && doc.store_id && doc.store_id !== selectedStoreId.value) return false
    if (selectedChannelId.value && doc.channel_id && doc.channel_id !== selectedChannelId.value) return false
    if (kindFilter.value !== 'all' && doc.kind !== kindFilter.value) return false
    if (stateFilter.value !== 'all' && doc.state !== stateFilter.value) return false
    if (!q) return true
    const haystack = [
      doc.number,
      doc.source_ref ?? '',
      doc.reversal_reason ?? '',
      doc.source_location_id,
      doc.target_location_id ?? '',
      resolveWarehouseLabel(doc.source_location_id),
      resolveWarehouseLabel(doc.target_location_id),
      getKindLabel(doc.kind),
      getStateLabel(doc.state),
      ...(doc.lines ?? []).map((line) => line.item_id),
    ]
      .join(' ')
      .toLowerCase()
    return haystack.includes(q)
  })
})

const effectiveLoading = computed(() => (isControlledMode.value ? props.loading : liveLoading.value))
const effectiveBusy = computed(() => (isControlledMode.value ? props.busy : liveBusy.value))
const effectiveError = computed(() => {
  if (isForbidden.value) return null
  return isControlledMode.value ? props.error : liveError.value
})

const activeDocumentLineDeltas = computed(() => {
  const doc = summaryDocument.value ?? activeDocument.value
  if (!doc) return []
  return (doc.lines ?? []).map((line) => {
    const qty = Number(line.quantity_units)
    const expected = line.expected_on_hand !== null && line.expected_on_hand !== undefined
      ? Number(line.expected_on_hand)
      : null
    let deltaText = String(line.quantity_units)
    if (doc.kind === 'receipt') deltaText = `+${line.quantity_units}`
    else if (doc.kind === 'writeoff' || doc.kind === 'issue') deltaText = `−${line.quantity_units}`
    else if (doc.kind === 'transfer') deltaText = `−${line.quantity_units} / +${line.quantity_units}`
    else if (doc.kind === 'count' && expected !== null && Number.isFinite(qty)) {
      const diff = qty - expected
      deltaText = diff > 0 ? `+${diff}` : String(diff)
    }
    return {
      line,
      expected,
      deltaText,
    }
  })
})

async function loadDocuments(): Promise<void> {
  if (isControlledMode.value) {
    emit('retry')
    return
  }
  if (isForbidden.value || !isConnected.value || !hasSelectors.value) {
    liveDocuments.value = []
    liveLoading.value = false
    return
  }

  abortListRequest()
  const controller = new AbortController()
  listAbortController = controller
  const reqId = ++listRequestSeq
  const capturedScope = scopeKey.value
  const capturedEpoch = session.contextEpoch
  const capturedStore = selectedStoreId.value.trim()
  const capturedChannel = selectedChannelId.value.trim()

  liveLoading.value = true
  liveError.value = null
  liveErrorStatus.value = null

  try {
    const backendKind =
      kindFilter.value !== 'all' && BACKEND_LIST_KINDS.has(kindFilter.value as BackendListKind)
        ? kindFilter.value
        : undefined
    const backendState = stateFilter.value !== 'all' ? stateFilter.value : undefined

    const payload = await inventoryRequest('/api/v1/commerce/stock-documents', {
      method: 'GET',
      query: {
        store_id: capturedStore,
        channel_id: capturedChannel,
        limit: 25,
        kind: backendKind,
        state: backendState,
      },
      signal: controller.signal,
      fallbackError: 'Не удалось загрузить складские документы.',
    })

    if (
      reqId !== listRequestSeq ||
      controller.signal.aborted ||
      !isSameScopeAndSelectors(capturedScope, capturedEpoch, capturedStore, capturedChannel)
    ) {
      return
    }

    liveDocuments.value = unwrapListPayload(payload)

    const targetDocId = props.documentId.trim() || readRouteQueryParam('document')
    if (targetDocId && !activeDocument.value) {
      const found = liveDocuments.value.find((d) => d.id === targetDocId)
      if (found) void openDocument(found)
    }
  } catch (err) {
    if (
      reqId !== listRequestSeq ||
      isAbortError(err) ||
      !isSameScopeAndSelectors(capturedScope, capturedEpoch, capturedStore, capturedChannel)
    ) {
      return
    }
    const status = extractErrorStatus(err)
    if (status === 403) {
      lockForbidden()
      return
    }
    liveDocuments.value = []
    liveErrorStatus.value = status
    liveError.value = err instanceof Error ? err.message : 'Не удалось загрузить складские документы.'
  } finally {
    if (reqId === listRequestSeq && listAbortController === controller) {
      listAbortController = null
      liveLoading.value = false
    }
  }
}

async function openDocument(doc: StockDocumentRecord): Promise<void> {
  if (isForbidden.value) return
  activeDocument.value = doc
  printPreviewMode.value = false
  detailSheetOpen.value = true
  actionError.value = null
  actionSuccess.value = null

  if (isControlledMode.value || (Array.isArray(doc.lines) && doc.lines.length > 0)) {
    return
  }

  abortDetailRequest()
  const controller = new AbortController()
  detailAbortController = controller
  const reqId = ++detailRequestSeq
  const capturedScope = scopeKey.value
  const capturedEpoch = session.contextEpoch
  const capturedStore = selectedStoreId.value.trim()
  const capturedChannel = selectedChannelId.value.trim()

  detailLoading.value = true
  try {
    const payload = await inventoryRequest(`/api/v1/commerce/stock-documents/${doc.id}`, {
      method: 'GET',
      query: { store_id: capturedStore, channel_id: capturedChannel },
      signal: controller.signal,
      fallbackError: 'Не удалось загрузить позиции документа.',
    })
    if (
      reqId !== detailRequestSeq ||
      controller.signal.aborted ||
      !isSameScopeAndSelectors(capturedScope, capturedEpoch, capturedStore, capturedChannel)
    ) {
      return
    }
    const detailed = unwrapDocumentPayload(payload)
    if (detailed) {
      activeDocument.value = detailed
      liveDocuments.value = liveDocuments.value.map((row) => (row.id === detailed.id ? detailed : row))
    }
  } catch (err) {
    if (reqId !== detailRequestSeq || isAbortError(err)) return
    const status = extractErrorStatus(err)
    if (status === 403) {
      lockForbidden()
      return
    }
    actionErrorStatus.value = status
    actionError.value = err instanceof Error ? err.message : 'Не удалось загрузить позиции документа.'
  } finally {
    if (reqId === detailRequestSeq && detailAbortController === controller) {
      detailAbortController = null
      detailLoading.value = false
    }
  }
}

function openSummary(doc: StockDocumentRecord): void {
  if (isForbidden.value || !props.canManageStock) return
  actionError.value = null
  actionSuccess.value = null
  summaryDocument.value = doc
  summarySheetOpen.value = true
}

function openCreateSheet(): void {
  if (isForbidden.value || !props.canManageStock || !hasSelectors.value) return
  resetDraft('receipt')
  createSheetOpen.value = true
}

function addDraftLine(): void {
  draft.lines.push(createEmptyLine())
}

function removeDraftLine(localKey: string): void {
  if (draft.lines.length <= 1) return
  draft.lines = draft.lines.filter((line) => line.localKey !== localKey)
}

function validateAndBuildCreatePayload(): Record<string, unknown> | null {
  createFormError.value = null
  const source = draft.warehouseId.trim()
  const target = draft.targetWarehouseId.trim()
  if (!source) {
    createFormError.value = 'Укажите склад-источник.'
    return null
  }
  if (draft.kind === 'transfer') {
    if (!target) {
      createFormError.value = 'Укажите склад-получатель для перемещения.'
      return null
    }
    if (target === source) {
      createFormError.value = 'Склад-источник и склад-получатель не могут совпадать.'
      return null
    }
  }
  if (draft.kind === 'writeoff' && !draft.reason.trim()) {
    createFormError.value = 'Для списания укажите причину.'
    return null
  }
  if (!draft.lines.length) {
    createFormError.value = 'Добавьте хотя бы одну позицию.'
    return null
  }
  const lines: Array<Record<string, unknown>> = []
  for (let i = 0; i < draft.lines.length; i += 1) {
    const row = draft.lines[i]!
    const variantId = row.variantId.trim()
    const qtyRaw = row.quantity.trim()
    const unit = row.unit.trim() || 'шт'
    if (!variantId) {
      createFormError.value = `Строка ${i + 1}: укажите идентификатор позиции.`
      return null
    }
    const validQty = draft.kind === 'count' ? NON_NEGATIVE_INT_RE.test(qtyRaw) : POSITIVE_INT_RE.test(qtyRaw)
    if (!validQty) {
      createFormError.value =
        draft.kind === 'count'
          ? `Строка ${i + 1}: укажите целое неотрицательное количество (0 отличается от пустого поля).`
          : `Строка ${i + 1}: укажите целое положительное количество.`
      return null
    }
    const qty = Number(qtyRaw)
    const expRaw = row.expectedOnHand.trim()
    let expectedOnHand: number | undefined
    if (expRaw !== '') {
      if (!NON_NEGATIVE_INT_RE.test(expRaw)) {
        createFormError.value = `Строка ${i + 1}: учётный остаток должен быть целым неотрицательным числом.`
        return null
      }
      expectedOnHand = Number(expRaw)
    }
    if (draft.kind === 'count' && qty === 0 && expectedOnHand === undefined) {
      createFormError.value = `Строка ${i + 1}: для нулевого факта укажите учётный остаток.`
      return null
    }
    const isOutbound = draft.kind === 'transfer' || draft.kind === 'writeoff'
    if (isOutbound) {
      const availKey = `${source}:${variantId}`
      if (Object.prototype.hasOwnProperty.call(props.availableStock, availKey)) {
        const available = props.availableStock[availKey]!
        if (qty > available) {
          createFormError.value = `Строка ${i + 1}: недостаточно остатка (доступно ${available}, требуется ${qty}).`
          return null
        }
      }
    }
    lines.push({
      variantId,
      quantity: qty,
      unit,
      ...(expectedOnHand !== undefined ? { expectedOnHand } : {}),
    })
  }

  return {
    kind: draft.kind,
    warehouseId: source,
    ...(draft.kind === 'transfer' ? { targetWarehouseId: target } : {}),
    documentAt: draft.documentAt.trim() || new Date().toISOString().replace(/\.\d{3}Z$/, 'Z'),
    ...(draft.basisRef.trim() ? { basisRef: draft.basisRef.trim() } : {}),
    ...(draft.reason.trim() ? { reason: draft.reason.trim() } : {}),
    lines,
  }
}

async function runDocumentMutation(
  run: (signal: AbortSignal) => Promise<void>,
  fallbackError: string,
  onError?: (status: number | null, message: string) => void,
): Promise<void> {
  if (isForbidden.value || liveBusy.value) return
  const controller = new AbortController()
  actionAbortControllers.add(controller)
  const capturedScope = scopeKey.value
  const capturedEpoch = session.contextEpoch
  const capturedStore = selectedStoreId.value.trim()
  const capturedChannel = selectedChannelId.value.trim()

  liveBusy.value = true
  actionError.value = null
  actionErrorStatus.value = null
  actionSuccess.value = null

  try {
    await run(controller.signal)
  } catch (err) {
    if (
      isAbortError(err) ||
      !isSameScopeAndSelectors(capturedScope, capturedEpoch, capturedStore, capturedChannel)
    ) {
      return
    }
    const status = extractErrorStatus(err)
    if (status === 403) {
      lockForbidden()
      return
    }
    const message = err instanceof Error ? err.message : fallbackError
    if (onError) {
      onError(status, message)
    } else {
      actionErrorStatus.value = status
      actionError.value = message
    }
  } finally {
    actionAbortControllers.delete(controller)
    if (isSameScopeAndSelectors(capturedScope, capturedEpoch, capturedStore, capturedChannel)) {
      liveBusy.value = false
    }
  }
}

async function submitCreateDocument(): Promise<void> {
  const payload = validateAndBuildCreatePayload()
  if (!payload) return
  const capturedStore = selectedStoreId.value.trim()
  const capturedChannel = selectedChannelId.value.trim()
  await runDocumentMutation(
    async (signal) => {
      const response = await inventoryRequest('/api/v1/commerce/stock-documents', {
        method: 'POST',
        query: { store_id: capturedStore, channel_id: capturedChannel },
        body: payload,
        signal,
        fallbackError: 'Не удалось создать складской документ.',
      })
      const created = unwrapDocumentPayload(response)
      createSheetOpen.value = false
      resetDraft('receipt')
      actionSuccess.value = created ? `Создан документ ${created.number}.` : 'Документ создан.'
      if (created) emit('documentUpdated', created)
      await loadDocuments()
    },
    'Не удалось создать складской документ.',
    (_status, message) => {
      createFormError.value = message
    },
  )
}

async function confirmPostDocument(doc: StockDocumentRecord): Promise<void> {
  const blockers = computePostingBlockers(doc)
  if (blockers.length > 0) {
    actionError.value = blockers[0]!
    return
  }
  const capturedStore = selectedStoreId.value.trim()
  const capturedChannel = selectedChannelId.value.trim()
  await runDocumentMutation(
    async (signal) => {
      await inventoryRequest(`/api/v1/commerce/stock-documents/${doc.id}/post`, {
        method: 'POST',
        query: { store_id: capturedStore, channel_id: capturedChannel },
        idempotencyKey: createIdempotencyKey(),
        body: { expectedVersion: doc.version },
        signal,
        fallbackError: 'Не удалось провести документ.',
      })
      summarySheetOpen.value = false
      summaryDocument.value = null
      detailSheetOpen.value = false
      actionSuccess.value = `Документ ${doc.number} отправлен на проведение.`
      await loadDocuments()
    },
    'Не удалось провести документ.',
  )
}

async function receiveTransferDocument(doc: StockDocumentRecord): Promise<void> {
  if (doc.kind !== 'transfer' || doc.state !== 'in_transit') return
  const capturedStore = selectedStoreId.value.trim()
  const capturedChannel = selectedChannelId.value.trim()
  await runDocumentMutation(
    async (signal) => {
      await inventoryRequest(`/api/v1/commerce/stock-documents/${doc.id}/receive`, {
        method: 'POST',
        query: { store_id: capturedStore, channel_id: capturedChannel },
        idempotencyKey: createIdempotencyKey(),
        body: { expectedVersion: doc.version },
        signal,
        fallbackError: 'Не удалось подтвердить приёмку перемещения.',
      })
      detailSheetOpen.value = false
      actionSuccess.value = `Приёмка перемещения ${doc.number} поставлена в обработку.`
      await loadDocuments()
    },
    'Не удалось подтвердить приёмку перемещения.',
  )
}

async function cancelDraftDocument(doc: StockDocumentRecord): Promise<void> {
  if (doc.state !== 'draft') return
  const capturedStore = selectedStoreId.value.trim()
  const capturedChannel = selectedChannelId.value.trim()
  await runDocumentMutation(
    async (signal) => {
      await inventoryRequest(`/api/v1/commerce/stock-documents/${doc.id}/cancel`, {
        method: 'POST',
        query: { store_id: capturedStore, channel_id: capturedChannel },
        body: { expectedVersion: doc.version },
        signal,
        fallbackError: 'Не удалось отменить черновик документа.',
      })
      detailSheetOpen.value = false
      summarySheetOpen.value = false
      actionSuccess.value = `Черновик ${doc.number} отменён.`
      await loadDocuments()
    },
    'Не удалось отменить черновик документа.',
  )
}

function openReverseSheet(doc: StockDocumentRecord): void {
  if (isForbidden.value || !props.canManageStock) return
  if (doc.state !== 'posted' && doc.state !== 'in_transit') return
  reverseTarget.value = doc
  reverseReason.value = ''
  reverseError.value = null
  reverseSheetOpen.value = true
}

async function submitReverseDocument(): Promise<void> {
  const doc = reverseTarget.value
  if (!doc) return
  const reason = reverseReason.value.trim()
  if (!reason) {
    reverseError.value = 'Укажите причину отмены проведения.'
    return
  }
  reverseError.value = null
  const capturedStore = selectedStoreId.value.trim()
  const capturedChannel = selectedChannelId.value.trim()
  await runDocumentMutation(
    async (signal) => {
      await inventoryRequest(`/api/v1/commerce/stock-documents/${doc.id}/reverse`, {
        method: 'POST',
        query: { store_id: capturedStore, channel_id: capturedChannel },
        idempotencyKey: createIdempotencyKey(),
        body: { expectedVersion: doc.version, reason },
        signal,
        fallbackError: 'Не удалось сторнировать документ.',
      })
      reverseSheetOpen.value = false
      reverseTarget.value = null
      reverseReason.value = ''
      detailSheetOpen.value = false
      actionSuccess.value = `Запрос на сторнирование ${doc.number} поставлен в обработку.`
      await loadDocuments()
    },
    'Не удалось сторнировать документ.',
    (_status, message) => {
      reverseError.value = message
    },
  )
}

function resetFilters(): void {
  kindFilter.value = 'all'
  stateFilter.value = 'all'
  search.value = ''
}

function triggerPrint(): void {
  printPreviewMode.value = true
  if (typeof window !== 'undefined' && typeof window.print === 'function') {
    window.print()
  }
}

watch(
  () => props.errorStatus,
  (status) => {
    if (status === 403) lockForbidden()
  },
  { immediate: true },
)

watch(
  () => props.storeId,
  (nextStore) => {
    const trimmed = nextStore.trim()
    if (trimmed !== selectedStoreId.value) {
      selectedStoreId.value = trimmed
    }
  },
)

watch(
  () => props.channelId,
  (nextChannel) => {
    const trimmed = nextChannel.trim()
    if (trimmed !== selectedChannelId.value) {
      selectedChannelId.value = trimmed
    }
  },
)

watch(
  () => [route?.query?.store_id, route?.query?.channel_id] as const,
  () => {
    if (!props.storeId.trim()) {
      const qStore = readRouteQueryParam('store_id')
      if (qStore && qStore !== selectedStoreId.value) selectedStoreId.value = qStore
    }
    if (!props.channelId.trim()) {
      const qChannel = readRouteQueryParam('channel_id')
      if (qChannel && qChannel !== selectedChannelId.value) selectedChannelId.value = qChannel
    }
  },
)

watch(
  () => draft.kind,
  (kind) => {
    if (kind !== 'transfer') draft.targetWarehouseId = ''
  },
)

watch([selectedStoreId, selectedChannelId], ([nextStore, nextChannel], [prevStore, prevChannel]) => {
  if (nextStore === prevStore && nextChannel === prevChannel) return
  clearStoreScopedState()
  if (nextStore !== prevStore) emit('storeChange', nextStore)
  if (nextChannel !== prevChannel) emit('channelChange', nextChannel)
  if (mounted && !isControlledMode.value) {
    void loadDocuments()
  }
})

watch([kindFilter, stateFilter], () => {
  if (mounted && !isControlledMode.value && hasSelectors.value && !isForbidden.value) {
    void loadDocuments()
  }
})

watch(scopeKey, (nextScope, prevScope) => {
  if (prevScope === undefined || nextScope === prevScope) return
  clearAllTransientState(!props.storeId.trim() && !props.channelId.trim())
  emit('scopeChange', nextScope)
  if (mounted && !isControlledMode.value && hasSelectors.value) {
    void loadDocuments()
  }
})

onMounted(() => {
  mounted = true
  if (!isControlledMode.value && hasSelectors.value && !isForbidden.value) {
    void loadDocuments()
  }
})

onBeforeUnmount(() => {
  mounted = false
  abortAllRequests()
})
</script>

<template>
  <section class="commerce-inventory" aria-label="Складские документы и движения">
    <FxPageHeader
      title="Склад"
      description="Складские документы, стороны движения, проведение и сторнирование."
    >
      <template v-if="canManageStock && !isForbidden && hasSelectors && isConnected" #primary>
        <FxButton type="primary" :disabled="effectiveBusy" @click="openCreateSheet">
          Новый документ
        </FxButton>
      </template>
      <template v-if="!isForbidden && isConnected" #actions>
        <FxButton secondary :loading="effectiveLoading" :disabled="effectiveLoading || !hasSelectors" @click="loadDocuments">
          Обновить
        </FxButton>
      </template>
      <template #search>
        <FxFlex class="commerce-inventory__filters" :wrap="true" align="center" :size="[8, 8]">
          <FxSelect
            v-if="storeSelectOptions.length"
            :value="selectedStoreId || null"
            class="commerce-inventory__filter"
            :options="storeSelectOptions"
            placeholder="Выберите склад"
            aria-label="Склад"
            clearable
            :disabled="isForbidden"
            @update:value="(val: string | null) => { selectedStoreId = val ?? '' }"
          />
          <FxInput
            v-else
            :value="selectedStoreId"
            class="commerce-inventory__filter"
            placeholder="ID склада (store_id)"
            aria-label="Склад (store_id)"
            clearable
            :disabled="isForbidden"
            @update:value="(val: string) => { selectedStoreId = val }"
          />

          <FxSelect
            v-if="channelSelectOptions.length"
            :value="selectedChannelId || null"
            class="commerce-inventory__filter"
            :options="channelSelectOptions"
            placeholder="Выберите канал"
            aria-label="Канал продаж"
            clearable
            :disabled="isForbidden"
            @update:value="(val: string | null) => { selectedChannelId = val ?? '' }"
          />
          <FxInput
            v-else
            :value="selectedChannelId"
            class="commerce-inventory__filter"
            placeholder="ID канала (channel_id)"
            aria-label="Канал продаж (channel_id)"
            clearable
            :disabled="isForbidden"
            @update:value="(val: string) => { selectedChannelId = val }"
          />

          <FxSelect
            :value="kindFilter"
            class="commerce-inventory__filter"
            :options="KIND_FILTER_OPTIONS"
            aria-label="Тип операции"
            :disabled="isForbidden"
            @update:value="(val: string | null) => { kindFilter = (val as 'all' | StockDocumentKind) || 'all' }"
          />

          <FxSelect
            :value="stateFilter"
            class="commerce-inventory__filter"
            :options="STATE_FILTER_OPTIONS"
            aria-label="Статус документа"
            :disabled="isForbidden"
            @update:value="(val: string | null) => { stateFilter = (val as 'all' | StockDocumentState) || 'all' }"
          />

          <div class="commerce-inventory__search">
            <FxSearchInput
              v-model="search"
              placeholder="Номер, основание, причина или позиция…"
              label="Поиск по складским документам"
              :disabled="isForbidden"
            />
          </div>
        </FxFlex>
      </template>
    </FxPageHeader>

    <div v-if="hasSelectors && !isForbidden" class="commerce-inventory__context-strip" role="status">
      <FxText strong>Склад:</FxText> <span>{{ resolveStoreLabel(selectedStoreId) }}</span>
      <span aria-hidden="true">·</span>
      <FxText strong>Канал:</FxText> <span>{{ resolveChannelLabel(selectedChannelId) }}</span>
    </div>

    <FxAlert
      v-if="actionSuccess && !isForbidden"
      type="success"
      closable
      @close="actionSuccess = null"
    >
      {{ actionSuccess }}
    </FxAlert>

    <FxAlert
      v-if="actionError && !isForbidden"
      type="error"
      closable
      @close="actionError = null; actionErrorStatus = null"
    >
      {{ actionError }}
    </FxAlert>

    <FxSurface v-if="isForbidden" class="commerce-inventory__state">
      <FxEmptyState
        variant="forbidden"
        title="Недостаточно прав"
        description="В текущей роли нет доступа к складским документам. Переключите роль или обратитесь к администратору."
      />
    </FxSurface>

    <FxSurface v-else-if="!isConnected" class="commerce-inventory__state">
      <FxEmptyState
        icon="folder"
        title="Складской источник недоступен"
        description="Не удалось подключиться к API склада. Повторите попытку позже."
        action-label="Повторить"
        @action="loadDocuments"
      />
    </FxSurface>

    <FxSurface v-else-if="!hasSelectors && !isControlledMode" class="commerce-inventory__state">
      <FxEmptyState
        icon="folder"
        title="Выберите склад и канал"
        description="Чтобы загрузить реестр складских документов, укажите склад (store_id) и канал продаж (channel_id)."
      />
    </FxSurface>

    <template v-else>
      <FxAlert
        v-if="effectiveError"
        type="error"
        title="Не удалось загрузить документы"
        retry-label="Повторить"
        :retrying="effectiveLoading"
        @retry="loadDocuments"
      >
        {{ effectiveError }}
      </FxAlert>

      <FxSurface v-if="effectiveLoading" class="commerce-inventory__state" role="status">
        <FxSpin />
        <FxText depth="3">Загрузка складских документов…</FxText>
      </FxSurface>

      <FxSurface v-else-if="!filteredDocuments.length && !effectiveError" class="commerce-inventory__state">
        <FxEmptyState
          v-if="hasActiveFilters"
          variant="search"
          title="Документы не найдены"
          description="Измените тип операции, статус или поисковый запрос."
          reset-label="Сбросить фильтры"
          @reset="resetFilters"
        />
        <FxEmptyState
          v-else
          title="Документов нет"
          description="Создайте приход, перемещение, списание или ведомость инвентаризации."
          :action-label="canManageStock ? 'Новый документ' : ''"
          @action="openCreateSheet"
        />
      </FxSurface>

      <ul v-else-if="filteredDocuments.length" class="commerce-inventory__list" aria-label="Реестр складских документов">
        <li
          v-for="doc in filteredDocuments"
          :key="doc.id"
          class="commerce-inventory__item"
          :data-document-id="doc.id"
          :data-document-state="doc.state"
        >
          <div class="commerce-inventory__item-head">
            <div class="commerce-inventory__item-main">
              <button type="button" class="commerce-inventory__title-btn" @click="openDocument(doc)">
                {{ doc.number }}
              </button>
              <FxTag :type="getKindTagType(doc.kind)" size="small">{{ getKindLabel(doc.kind) }}</FxTag>
              <FxTag :type="getStateTagType(doc.state)" size="small">{{ getStateLabel(doc.state) }}</FxTag>
              <FxText depth="3">v{{ doc.version }}</FxText>
            </div>
            <FxText depth="3">{{ formatOccurredAt(doc.occurred_at) }}</FxText>
          </div>

          <div class="commerce-inventory__item-meta">
            <span><strong>Движение:</strong> {{ formatRouteSides(doc) }}</span>
            <span v-if="doc.source_ref"><strong>Основание:</strong> {{ doc.source_ref }}</span>
            <span v-if="doc.reversal_reason"><strong>Причина:</strong> {{ doc.reversal_reason }}</span>
          </div>

          <div class="commerce-inventory__item-actions">
            <FxButton size="small" secondary @click="openDocument(doc)">Открыть</FxButton>
            <FxButton
              v-if="canManageStock && doc.state === 'draft'"
              size="small"
              type="primary"
              secondary
              :disabled="effectiveBusy"
              @click="openSummary(doc)"
            >
              Провести
            </FxButton>
            <FxButton
              v-if="canManageStock && doc.state === 'draft'"
              size="small"
              secondary
              :disabled="effectiveBusy"
              @click="cancelDraftDocument(doc)"
            >
              Отменить
            </FxButton>
            <FxButton
              v-if="canManageStock && doc.kind === 'transfer' && doc.state === 'in_transit'"
              size="small"
              type="primary"
              secondary
              :disabled="effectiveBusy"
              @click="receiveTransferDocument(doc)"
            >
              Принять
            </FxButton>
            <FxButton
              v-if="canManageStock && (doc.state === 'posted' || doc.state === 'in_transit')"
              size="small"
              secondary
              :disabled="effectiveBusy"
              @click="openReverseSheet(doc)"
            >
              Сторнировать
            </FxButton>
          </div>
        </li>
      </ul>
    </template>

    <!-- Document Detail / Printable Sheet -->
    <FxSheet
      :show="detailSheetOpen && !isForbidden && Boolean(activeDocument)"
      :title="activeDocument ? `Документ ${activeDocument.number}` : 'Складской документ'"
      :width="680"
      variant="panel"
      mode="view"
      :busy="effectiveBusy"
      @close="detailSheetOpen = false; printPreviewMode = false"
    >
      <template v-if="activeDocument">
        <article class="commerce-inventory__detail" :class="{ 'commerce-inventory__detail--print': printPreviewMode }">
          <header class="commerce-inventory__detail-head">
            <div class="commerce-inventory__detail-badges">
              <FxTag :type="getKindTagType(activeDocument.kind)">{{ getKindLabel(activeDocument.kind) }}</FxTag>
              <FxTag :type="getStateTagType(activeDocument.state)">{{ getStateLabel(activeDocument.state) }}</FxTag>
              <FxText depth="3">Версия {{ activeDocument.version }}</FxText>
            </div>
            <FxText depth="3">{{ formatOccurredAt(activeDocument.occurred_at) }}</FxText>
          </header>

          <dl class="commerce-inventory__facts">
            <div><dt>Склад / Канал</dt><dd>{{ resolveStoreLabel(activeDocument.store_id ?? selectedStoreId) }} · {{ resolveChannelLabel(activeDocument.channel_id ?? selectedChannelId) }}</dd></div>
            <div><dt>Стороны движения</dt><dd>{{ formatRouteSides(activeDocument) }}</dd></div>
            <div v-if="activeDocument.source_ref"><dt>Основание</dt><dd>{{ activeDocument.source_ref }}</dd></div>
            <div v-if="activeDocument.reversal_reason"><dt>Причина</dt><dd>{{ activeDocument.reversal_reason }}</dd></div>
          </dl>

          <div v-if="detailLoading" class="commerce-inventory__inline-loading" role="status">
            <FxSpin />
            <FxText depth="3">Загрузка позиций…</FxText>
          </div>

          <section v-else aria-label="Позиции документа">
            <h3 class="commerce-inventory__subheading">Позиции</h3>
            <p v-if="!activeDocument.lines?.length" class="commerce-inventory__muted">Позиции не загружены.</p>
            <table v-else class="commerce-inventory__table">
              <thead>
                <tr>
                  <th>№</th>
                  <th>Позиция</th>
                  <th>Кол-во</th>
                  <th>Ед.</th>
                  <th>Изменение</th>
                  <th>Статус</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="entry in activeDocumentLineDeltas" :key="entry.line.id ?? entry.line.line_no">
                  <td>{{ entry.line.line_no }}</td>
                  <td class="commerce-inventory__mono">{{ entry.line.item_id }}</td>
                  <td>{{ entry.line.quantity_units }}</td>
                  <td>{{ entry.line.unit }}</td>
                  <td>
                    {{ entry.deltaText }}
                    <span v-if="entry.expected !== null"> (учёт: {{ entry.expected }})</span>
                  </td>
                  <td>{{ entry.line.state ?? '—' }}</td>
                </tr>
              </tbody>
            </table>
          </section>
        </article>
      </template>

      <template v-if="activeDocument" #footer>
        <FxButton secondary @click="triggerPrint">Печатная версия</FxButton>
        <FxButton
          v-if="canManageStock && activeDocument.state === 'draft'"
          type="primary"
          :disabled="effectiveBusy"
          @click="openSummary(activeDocument)"
        >
          Сводка и проведение
        </FxButton>
        <FxButton
          v-if="canManageStock && activeDocument.state === 'draft'"
          secondary
          :disabled="effectiveBusy"
          @click="cancelDraftDocument(activeDocument)"
        >
          Отменить черновик
        </FxButton>
        <FxButton
          v-if="canManageStock && activeDocument.kind === 'transfer' && activeDocument.state === 'in_transit'"
          type="primary"
          :disabled="effectiveBusy"
          @click="receiveTransferDocument(activeDocument)"
        >
          Принять на склад
        </FxButton>
        <FxButton
          v-if="canManageStock && (activeDocument.state === 'posted' || activeDocument.state === 'in_transit')"
          secondary
          :disabled="effectiveBusy"
          @click="openReverseSheet(activeDocument)"
        >
          Отменить проведение
        </FxButton>
      </template>
    </FxSheet>

    <!-- Pre-post Summary Sheet (full-screen on mobile via FxSheet) -->
    <FxSheet
      :show="summarySheetOpen && !isForbidden && Boolean(summaryDocument)"
      :title="summaryDocument ? `Сводка перед проведением: ${summaryDocument.number}` : 'Сводка перед проведением'"
      :width="600"
      variant="dialog"
      :busy="effectiveBusy"
      @close="summarySheetOpen = false; summaryDocument = null"
    >
      <template v-if="summaryDocument">
        <div class="commerce-inventory__summary">
          <p><strong>Операция:</strong> {{ getKindLabel(summaryDocument.kind) }}</p>
          <p><strong>Движение:</strong> {{ formatRouteSides(summaryDocument) }}</p>
          <p v-if="summaryDocument.reversal_reason"><strong>Причина:</strong> {{ summaryDocument.reversal_reason }}</p>

          <FxAlert v-if="summaryBlockers.length" type="error" title="Проведение заблокировано">
            <ul class="commerce-inventory__blockers">
              <li v-for="(blocker, idx) in summaryBlockers" :key="idx">{{ blocker }}</li>
            </ul>
          </FxAlert>

          <table v-if="summaryDocument.lines?.length" class="commerce-inventory__table">
            <thead>
              <tr>
                <th>Позиция</th>
                <th>Кол-во</th>
                <th>Ед.</th>
                <th>Изменение</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="entry in activeDocumentLineDeltas" :key="entry.line.id ?? entry.line.line_no">
                <td class="commerce-inventory__mono">{{ entry.line.item_id }}</td>
                <td>{{ entry.line.quantity_units }}</td>
                <td>{{ entry.line.unit }}</td>
                <td>{{ entry.deltaText }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </template>

      <template v-if="summaryDocument" #footer>
        <FxButton secondary :disabled="effectiveBusy" @click="summarySheetOpen = false; summaryDocument = null">
          Назад
        </FxButton>
        <FxButton
          type="primary"
          :loading="effectiveBusy"
          :disabled="effectiveBusy || summaryBlockers.length > 0"
          @click="confirmPostDocument(summaryDocument)"
        >
          Подтвердить проведение
        </FxButton>
      </template>
    </FxSheet>

    <!-- Reverse Document Sheet -->
    <FxSheet
      :show="reverseSheetOpen && !isForbidden && Boolean(reverseTarget)"
      :title="reverseTarget ? `Сторнирование: ${reverseTarget.number}` : 'Сторнирование'"
      :width="520"
      variant="dialog"
      mode="edit"
      :busy="effectiveBusy"
      @close="reverseSheetOpen = false; reverseTarget = null"
    >
      <div class="commerce-inventory__form">
        <FxAlert v-if="reverseError" type="error">{{ reverseError }}</FxAlert>
        <label class="commerce-inventory__field">
          <span>Причина отмены проведения *</span>
          <FxInput
            :value="reverseReason"
            type="textarea"
            placeholder="Например: ошибка в количестве или пересортица"
            aria-label="Причина отмены проведения"
            :disabled="effectiveBusy"
            @update:value="(val: string) => { reverseReason = val }"
          />
        </label>
      </div>
      <template #footer>
        <FxButton secondary :disabled="effectiveBusy" @click="reverseSheetOpen = false; reverseTarget = null">
          Отмена
        </FxButton>
        <FxButton
          type="primary"
          :loading="effectiveBusy"
          :disabled="effectiveBusy"
          @click="submitReverseDocument"
        >
          Сторнировать
        </FxButton>
      </template>
    </FxSheet>

    <!-- Create Draft Document Sheet -->
    <FxSheet
      :show="createSheetOpen && !isForbidden"
      title="Новый складской документ"
      :width="660"
      variant="panel"
      mode="edit"
      :busy="effectiveBusy"
      @close="createSheetOpen = false"
    >
      <form class="commerce-inventory__form" @submit.prevent="submitCreateDocument">
        <FxAlert v-if="createFormError" type="error">{{ createFormError }}</FxAlert>

        <div class="commerce-inventory__form-grid">
          <label class="commerce-inventory__field">
            <span>Тип операции</span>
            <FxSelect
              :value="draft.kind"
              :options="CREATE_KIND_OPTIONS"
              aria-label="Тип нового документа"
              :disabled="effectiveBusy"
              @update:value="(val: string | null) => { draft.kind = (val as CreatableKind) || 'receipt' }"
            />
          </label>

          <label class="commerce-inventory__field">
            <span>Дата документа (ISO 8601)</span>
            <FxInput
              :value="draft.documentAt"
              placeholder="2026-12-22T12:00:00Z"
              aria-label="Дата документа"
              :disabled="effectiveBusy"
              @update:value="(val: string) => { draft.documentAt = val }"
            />
          </label>

          <label class="commerce-inventory__field">
            <span>{{ draft.kind === 'transfer' ? 'Склад-источник *' : 'Склад *' }}</span>
            <FxSelect
              v-if="warehouseSelectOptions.length"
              :value="draft.warehouseId || null"
              :options="warehouseSelectOptions"
              placeholder="Выберите склад"
              aria-label="Склад-источник"
              :disabled="effectiveBusy"
              @update:value="(val: string | null) => { draft.warehouseId = val ?? '' }"
            />
            <FxInput
              v-else
              :value="draft.warehouseId"
              placeholder="UUID склада"
              aria-label="Склад-источник"
              :disabled="effectiveBusy"
              @update:value="(val: string) => { draft.warehouseId = val }"
            />
          </label>

          <label v-if="draft.kind === 'transfer'" class="commerce-inventory__field">
            <span>Склад-получатель *</span>
            <FxSelect
              v-if="warehouseSelectOptions.length"
              :value="draft.targetWarehouseId || null"
              :options="warehouseSelectOptions"
              placeholder="Выберите склад-получатель"
              aria-label="Склад-получатель"
              :disabled="effectiveBusy"
              @update:value="(val: string | null) => { draft.targetWarehouseId = val ?? '' }"
            />
            <FxInput
              v-else
              :value="draft.targetWarehouseId"
              placeholder="UUID склада-получателя"
              aria-label="Склад-получатель"
              :disabled="effectiveBusy"
              @update:value="(val: string) => { draft.targetWarehouseId = val }"
            />
          </label>

          <label class="commerce-inventory__field">
            <span>Основание</span>
            <FxInput
              :value="draft.basisRef"
              placeholder="Номер накладной или заказа"
              aria-label="Основание"
              :disabled="effectiveBusy"
              @update:value="(val: string) => { draft.basisRef = val }"
            />
          </label>

          <label class="commerce-inventory__field">
            <span>{{ draft.kind === 'writeoff' ? 'Причина списания *' : 'Комментарий / причина' }}</span>
            <FxInput
              :value="draft.reason"
              placeholder="Причина операции"
              aria-label="Причина операции"
              :disabled="effectiveBusy"
              @update:value="(val: string) => { draft.reason = val }"
            />
          </label>
        </div>

        <section class="commerce-inventory__lines-editor" aria-label="Позиции документа">
          <div class="commerce-inventory__lines-head">
            <h3 class="commerce-inventory__subheading">Позиции</h3>
            <FxButton size="small" secondary :disabled="effectiveBusy" @click="addDraftLine">
              Добавить позицию
            </FxButton>
          </div>

          <div
            v-for="(row, idx) in draft.lines"
            :key="row.localKey"
            class="commerce-inventory__line-row"
          >
            <label class="commerce-inventory__field">
              <span>Позиция {{ idx + 1 }} *</span>
              <FxInput
                :value="row.variantId"
                placeholder="UUID варианта товара"
                :aria-label="`Идентификатор позиции ${idx + 1}`"
                :disabled="effectiveBusy"
                @update:value="(val: string) => { row.variantId = val }"
              />
            </label>

            <label class="commerce-inventory__field">
              <span>{{ draft.kind === 'count' ? 'Факт *' : 'Количество *' }}</span>
              <FxInput
                :value="row.quantity"
                placeholder="0"
                :aria-label="`Количество по строке ${idx + 1}`"
                :input-props="{ inputmode: 'numeric' }"
                :disabled="effectiveBusy"
                @update:value="(val: string) => { row.quantity = val }"
              />
            </label>

            <label v-if="draft.kind === 'count'" class="commerce-inventory__field">
              <span>Учётный остаток</span>
              <FxInput
                :value="row.expectedOnHand"
                placeholder="Необязательно"
                :aria-label="`Учётный остаток по строке ${idx + 1}`"
                :input-props="{ inputmode: 'numeric' }"
                :disabled="effectiveBusy"
                @update:value="(val: string) => { row.expectedOnHand = val }"
              />
            </label>

            <label class="commerce-inventory__field commerce-inventory__field--unit">
              <span>Ед.</span>
              <FxInput
                :value="row.unit"
                placeholder="шт"
                :aria-label="`Единица измерения по строке ${idx + 1}`"
                :disabled="effectiveBusy"
                @update:value="(val: string) => { row.unit = val }"
              />
            </label>

            <FxButton
              size="small"
              secondary
              :disabled="effectiveBusy || draft.lines.length <= 1"
              @click="removeDraftLine(row.localKey)"
            >
              Удалить
            </FxButton>
          </div>
        </section>
      </form>

      <template #footer>
        <FxButton secondary :disabled="effectiveBusy" @click="createSheetOpen = false">
          Отмена
        </FxButton>
        <FxButton
          type="primary"
          :loading="effectiveBusy"
          :disabled="effectiveBusy"
          @click="submitCreateDocument"
        >
          Сохранить черновик
        </FxButton>
      </template>
    </FxSheet>
  </section>
</template>

<style scoped lang="scss">
.commerce-inventory {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
  min-width: 0;
}

.commerce-inventory__filters {
  width: 100%;
}

.commerce-inventory__filter {
  min-width: 160px;
  max-width: 240px;
  flex: 1 1 160px;
}

.commerce-inventory__search {
  flex: 2 1 240px;
  min-width: 200px;
}

.commerce-inventory__context-strip {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
  padding: var(--spacing-xs) var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
  font-size: var(--text-sm, 13px);
  overflow-wrap: anywhere;
}

.commerce-inventory__state {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--spacing-xs);
  padding: var(--spacing-lg);
}

.commerce-inventory__list {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  margin: 0;
  padding: 0;
  list-style: none;
  min-width: 0;
}

.commerce-inventory__item {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  padding: var(--spacing-sm) var(--spacing-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
  min-width: 0;
}

.commerce-inventory__item-head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--spacing-xs);
}

.commerce-inventory__item-main {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
  min-width: 0;
}

.commerce-inventory__title-btn {
  padding: 0;
  border: 0;
  background: transparent;
  color: var(--color-text);
  font: inherit;
  font-weight: 600;
  text-align: left;
  cursor: pointer;
}

.commerce-inventory__title-btn:hover {
  color: var(--color-link);
}

.commerce-inventory__item-meta {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs) var(--spacing-md);
  font-size: var(--text-sm, 13px);
  color: var(--color-text-muted);
  overflow-wrap: anywhere;
}

.commerce-inventory__item-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
  padding-top: var(--spacing-2xs, 4px);
}

.commerce-inventory__detail,
.commerce-inventory__summary,
.commerce-inventory__form {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.commerce-inventory__detail-head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--spacing-xs);
}

.commerce-inventory__detail-badges {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
}

.commerce-inventory__facts {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: var(--spacing-xs) var(--spacing-md);
  margin: 0;
  padding: var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  background: var(--color-bg-subtle);
}

.commerce-inventory__facts dt {
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
}

.commerce-inventory__facts dd {
  margin: 0;
  overflow-wrap: anywhere;
}

.commerce-inventory__subheading {
  margin: 0;
  font-size: var(--text-md, 15px);
  font-weight: 600;
}

.commerce-inventory__muted {
  margin: 0;
  color: var(--color-text-muted);
}

.commerce-inventory__inline-loading {
  display: flex;
  align-items: center;
  gap: var(--spacing-xs);
  padding: var(--spacing-sm) 0;
}

.commerce-inventory__table {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--text-sm, 13px);
}

.commerce-inventory__table th,
.commerce-inventory__table td {
  padding: var(--spacing-xs);
  border-bottom: 1px solid var(--color-border);
  text-align: left;
  vertical-align: top;
}

.commerce-inventory__mono {
  font-family: var(--font-mono, monospace);
  overflow-wrap: anywhere;
}

.commerce-inventory__blockers {
  margin: 0;
  padding-inline-start: var(--spacing-md);
}

.commerce-inventory__form-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: var(--spacing-sm);
}

.commerce-inventory__field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
  font-size: var(--text-sm, 13px);
}

.commerce-inventory__field--unit {
  max-width: 96px;
}

.commerce-inventory__lines-editor {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
}

.commerce-inventory__lines-head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--spacing-xs);
}

.commerce-inventory__line-row {
  display: grid;
  grid-template-columns: minmax(180px, 2fr) minmax(90px, 1fr) minmax(90px, 1fr) auto;
  gap: var(--spacing-xs);
  align-items: end;
  padding: var(--spacing-xs);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  background: var(--color-bg-subtle);
}

@media (max-width: 767px) {
  .commerce-inventory__filter,
  .commerce-inventory__search {
    max-width: none;
    flex: 1 1 100%;
  }

  .commerce-inventory__line-row {
    grid-template-columns: 1fr;
  }

  .commerce-inventory__field--unit {
    max-width: none;
  }

  .commerce-inventory__title-btn,
  .commerce-inventory__item-actions :deep(button) {
    min-height: var(--layout-touch-target);
  }
}

@media print {
  .commerce-inventory__filters,
  .commerce-inventory__item-actions,
  .commerce-inventory__list {
    display: none;
  }

  .commerce-inventory__detail--print {
    color: #000;
    background: #fff;
  }
}
</style>
