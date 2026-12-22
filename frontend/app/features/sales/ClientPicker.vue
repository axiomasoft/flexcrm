<script lang="ts">
import { contextSignal, getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'

export type SalesTab = 'deals' | 'requests' | 'conversations' | 'leads'
export type SalesDealView = 'pipeline' | 'list'
export type SalesDealSort = 'id' | 'created_at' | 'updated_at' | 'amount_minor' | 'title'
export type SalesSortDir = 'asc' | 'desc'
export type LeadMode = 'enabled' | 'graceful_drain' | 'batch_convert_to_deals'
export type CounterpartyKind = 'rf_org' | 'rf_ip' | 'foreign' | 'individual' | 'other'

export interface SalesPipelineSummary {
  id: string
  code?: string
  name: string
  entity_type?: string
  is_default?: boolean
  [key: string]: unknown
}

export interface SalesDealStageSummary {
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
  deal_count?: number
  total_amount_minor?: number | string
}

export interface SalesDealRow {
  id: string
  pipeline_id: string
  stage_id: string
  status: 'open' | 'won' | 'lost'
  title: string
  amount_minor?: string | number | null
  currency?: string | null
  version: number
  owner_id?: string | null
  lost_reason_id?: string | null
  contact_id?: string | null
  crm_company_id?: string | null
  client_name?: string | null
  company_name?: string | null
  requester_company_name?: string | null
  next_activity_title?: string | null
  next_activity_at?: string | null
  win_probability?: number | null
  forecast_category?: string | null
  created_at?: string | null
  updated_at?: string | null
  sourceRef?: { type: string; id: string } | null
  [key: string]: unknown
}

export interface SalesDealCapabilities {
  can_manage_pipeline?: boolean
  can_move_stage?: boolean
  can_create_deal?: boolean
  can_edit_deal?: boolean
  can_reopen_deal?: boolean
}

export interface SalesDealsMeta {
  pipeline_id?: string | null
  next_cursor?: string | null
  amount_redacted?: boolean
  capabilities?: SalesDealCapabilities
  stages?: SalesDealStageSummary[]
}

export interface SalesDealsListResult {
  data: SalesDealRow[]
  meta: SalesDealsMeta
}

export interface SalesDealsQueryParams {
  pipeline_id?: string | null
  stage_id?: string | null
  status?: 'open' | 'won' | 'lost' | null
  owner_id?: string | null
  search?: string | null
  sort?: SalesDealSort
  dir?: SalesSortDir
  limit?: number
  after?: string | null
}

export interface SalesLostReasonOption {
  id: string
  name: string
  code: string
  entity_scope: string
  is_active?: boolean
  sort_order?: number
}

export type SalesStageSemantics = 'open' | 'won' | 'lost'
export type SalesForecastCategory = 'pipeline' | 'best_case' | 'commit' | 'omitted' | 'closed_won'
export type SalesLostReasonScope = 'all' | 'request' | 'lead' | 'deal'
export type SalesSavedViewVisibility = 'private' | 'shared'

export interface SalesCreateStagePayload {
  pipeline_id: string
  name: string
  code: string
  semantics: SalesStageSemantics
  win_probability: number
  default_forecast_category: SalesForecastCategory
  sort_order?: number
  color_hex?: string | null
}

export interface SalesUpdateStagePayload {
  pipeline_id?: string
  name?: string
  code?: string
  semantics?: SalesStageSemantics
  win_probability?: number
  default_forecast_category?: Exclude<SalesForecastCategory, 'closed_won'>
  sort_order?: number
  color_hex?: string | null
}

export interface SalesCreateLostReasonPayload {
  name: string
  code: string
  entity_scope: SalesLostReasonScope
  is_active?: boolean
  sort_order?: number
}

export interface SalesUpdateLostReasonPayload {
  name?: string
  code?: string
  entity_scope?: SalesLostReasonScope
  is_active?: boolean
  sort_order?: number
}

export interface SalesUpdateSavedViewPayload {
  expectedVersion: number
  title?: string
  visibility?: SalesSavedViewVisibility
  filterAstJson?: string
  sortSpecJson?: string
  displayFields?: string[]
  creatorTimezone?: string
}

export interface SalesCreateDealPayload {
  title: string
  pipeline_id?: string
  amount_minor?: string
  currency?: string
}

export interface SalesUpdateDealPayload {
  version: number
  title?: string
  amount_minor?: string
  win_probability?: number
  forecast_category?: string
}

export interface SalesMoveStagePayload {
  stage_id: string
  version: number
  status?: string
  reopen_reason?: string
  lost_reason_id?: string
}

export interface SalesCurrencyTotal {
  currency: string
  amountMinor: string
}

export interface SalesMeta {
  lead_mode?: LeadMode
  lead_mode_enabled?: boolean
  can_manage_lead_mode?: boolean
  open_legacy_leads_count?: number
}

export interface SalesRequestRow {
  id: string
  subject: string
  description?: string | null
  intake_channel?: string | null
  requester_name?: string | null
  requester_company_name?: string | null
  estimated_amount_minor?: string | number | null
  currency?: string | null
  pipeline_id?: string | null
  status: string
  version: number
  converted_deal_id?: string | null
  converted_lead_id?: string | null
  owner_id?: string | null
  sourceRef?: { type: string; id: string } | null
  created_at?: string | null
  updated_at?: string | null
  [key: string]: unknown
}

export interface SalesConversationRow {
  id: string
  channel_type?: string | null
  chatom_channel_id?: string | null
  status: string
  assigned_user_id?: string | null
  queue_department_id?: string | null
  match_confidence?: number | string | null
  priority_rank?: number | null
  unread_count?: number | null
  last_message_at?: string | null
  last_message_preview?: string | null
  snippet_hidden?: boolean
  can_read_conversation?: boolean
  visibility?: 'visible' | 'restricted'
  sla_due_at?: string | null
  created_at?: string | null
  version: number
  [key: string]: unknown
}

export interface SalesLeadRow {
  id: string
  title: string
  estimated_amount_minor?: string | number | null
  currency?: string | null
  pipeline_id?: string | null
  crm_company_id?: string | null
  contact_id?: string | null
  owner_id?: string | null
  status: string
  version: number
  converted_deal_id?: string | null
  created_at?: string | null
  updated_at?: string | null
  [key: string]: unknown
}

export interface SalesListResult<T> {
  data: T[]
  meta: SalesMeta
}

export interface LeadModeResult {
  enabled: boolean
  mode?: LeadMode
  open_legacy_leads_count: number
}

export interface SavedViewItem {
  id: string
  title: string
  entityType: string
  viewType: string
  visibility: string
  version?: number
  filterAst?: Record<string, unknown>
  sortSpec?: unknown[]
  displayFields?: string[]
  creatorTimezone?: string
}

export interface SavedViewExecuteResult {
  viewId: string
  entityType: string
  viewType: string
  rows: Record<string, unknown>[]
  _fls_masked_fields: string[]
  nextCursor?: string | null
}

export interface CounterpartyContact {
  id: string
  full_name: string
  primary_phone?: string | null
  primary_email?: string | null
}

export interface CounterpartyCompany {
  id: string
  name: string
  entity_kind?: CounterpartyKind | null
  inn?: string | null
  kpp?: string | null
  ogrn?: string | null
  primary_phone?: string | null
  primary_email?: string | null
  domain_root?: string | null
}

export interface ContactCompanyLink {
  id: string
  crm_contact_id: string
  crm_company_id: string
  role_label?: string | null
  position_title?: string | null
  department_name?: string | null
  is_primary?: boolean
  is_active?: boolean
}

export interface CompanyRequisite {
  id: string
  crm_company_id: string
  preset_type: 'rf_org' | 'rf_ip' | 'foreign'
  label?: string | null
  full_legal_name: string
  inn?: string | null
  kpp?: string | null
  ogrn?: string | null
  is_primary?: boolean
}

export interface MergePreviewField {
  field: string
  survivor_value: string | null
  victim_value: string | null
  default_source: 'survivor' | 'victim'
  allowed_sources: ('survivor' | 'victim')[]
}

export interface MergePreviewResult {
  entity_type: 'contact' | 'company'
  survivor_id: string
  victim_id: string
  expected_versions: Record<string, number>
  fields: MergePreviewField[]
  transferable_links: Record<string, number>
}

export interface MergeEntityPayload {
  survivor_id: string
  victim_id: string
  expected_versions?: Record<string, number>
  selection?: Record<string, 'survivor' | 'victim'>
}

export interface DuplicateMatch {
  visibility: 'visible' | 'restricted'
  entity_id?: string
  match_score: number
  matched_signals: string[]
  owner_department_name?: string | null
}

export interface ClientPickerValue {
  contactMode: 'existing' | 'new'
  contactId: string | null
  contactName: string
  contactPhone: string
  contactEmail: string
  companyMode: 'existing' | 'new'
  companyId: string | null
  companyName: string
  companyKind: CounterpartyKind
  companyInn: string
  companyPhone: string
  companyEmail: string
}

export interface QualificationSource {
  entity: 'request' | 'lead'
  id: string
  title: string
  version: number
  status: string
  pipelineId?: string | null
  description?: string | null
  intakeChannel?: string | null
  requesterName?: string | null
  requesterCompanyName?: string | null
  estimatedAmountMinor?: string | number | null
  currency?: string | null
  contactId?: string | null
  companyId?: string | null
  ownerId?: string | null
  createdAt?: string | null
  convertedDealId?: string | null
  convertedLeadId?: string | null
  sourceRef?: { type: string; id: string } | null
  conversationRestricted?: boolean
}

export interface QualificationPayload {
  version: number
  pipeline_id?: string
  crm_company_id?: string
  contact_id?: string
  company_name?: string
  contact_name?: string
  title?: string
}

export interface QualificationOutcome {
  entity_type: 'lead' | 'deal'
  entity_id: string
  source_version: number
  path: 'direct' | 'via_lead'
  contactId?: string
  companyId?: string
}

export interface SalesApiError extends Error {
  status: number
  errorCode: string | null
  problem: Record<string, unknown> | null
}

export interface SalesDealClosePreview {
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

export interface SalesTimelineEntryRow {
  id: string
  occurred_at: string
  entry_type: string
  visibility_scope: string
  source_module: string
  source_ref_type?: string | null
  source_ref_id?: string | null
  title?: string | null
  body?: string | null
  actionable?: boolean
  status?: string | null
}

export interface SalesTimelineListResult {
  data: SalesTimelineEntryRow[]
  next_cursor: { id: string; occurred_at: string } | null
}

export interface SalesActivityRow {
  id: string
  activity_type: 'call' | 'meeting' | 'email'
  status: 'planned' | 'done' | 'canceled' | 'missed'
  direction: 'in' | 'out'
  subject: string
  description?: string | null
  starts_at?: string | null
  ends_at?: string | null
  scheduled_at?: string | null
  due_at?: string | null
  completed_at?: string | null
  etag?: string | null
  [key: string]: unknown
}

export interface SalesCreateActivityPayload {
  activity_type: 'call' | 'meeting' | 'email'
  status: 'planned' | 'done' | 'canceled' | 'missed'
  direction: 'in' | 'out'
  subject: string
  description?: string | null
  scheduled_at?: string | null
  due_at?: string | null
  targets: Array<{ entity_type: 'company' | 'contact' | 'request' | 'lead' | 'deal'; entity_id: string; is_primary?: boolean }>
}

export interface SalesUpdateActivityPayload {
  status?: 'planned' | 'done' | 'canceled' | 'missed'
  subject?: string
  body?: string | null
  starts_at?: string | null
  ends_at?: string | null
}

const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i
const IDEMPOTENCY_KEY_RE = /^[!-~]{1,128}$/
export interface DealRelation {
  relation_id: string
  relation_kind: string
  relation_state: string
  source: { type: string; id: string }
  target: { type: string; id: string }
  created_at: string
}

const SALES_PATH_RE =
  /^\/api\/v1\/(?:tasks\/tasks\/[0-9a-f-]{36}|entities\/(?:sales\.deal\/[0-9a-f-]{36}\/)?relations|crm\/(?:requests(?:\/[0-9a-f-]{36}(?:\/convert)?)?|leads(?:\/[0-9a-f-]{36}(?:\/convert)?)?|deals(?:\/[0-9a-f-]{36}(?:\/(?:stage|close-preview))?)?|timeline|activities(?:\/[0-9a-f-]{36})?|pipelines(?:\/[0-9a-f-]{36})?|stages(?:\/[0-9a-f-]{36})?|lost-reasons(?:\/[0-9a-f-]{36})?|conversations(?:\/claim-next|\/[0-9a-f-]{36}\/claim)?|settings\/lead-mode|contacts(?:\/duplicates|\/merge-preview|\/merge|\/[0-9a-f-]{36}(?:\/companies)?)?|companies(?:\/duplicates|\/merge-preview|\/merge|\/[0-9a-f-]{36}(?:\/requisites)?)?)|views\/saved-views(?:\/[0-9a-f-]{36}(?:\/(?:execute|shares))?)?)$/i

export function isValidUuid(value: string | null | undefined): value is string {
  return typeof value === 'string' && UUID_RE.test(value)
}

export function newSalesIdempotencyKey(prefix?: string): string {
  const base =
    typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
      ? crypto.randomUUID()
      : `fx-sales-${Date.now()}-${Math.random().toString(16).slice(2)}`
  const cleanPrefix = prefix ? prefix.replace(/[^A-Za-z0-9_-]/g, '') : ''
  return cleanPrefix ? `${cleanPrefix}-${base}`.slice(0, 128) : base
}

export function isSalesConflict(error: unknown): error is SalesApiError {
  return typeof error === 'object' && error !== null && (error as SalesApiError).status === 409
}

export function isSalesForbidden(error: unknown): error is SalesApiError {
  return typeof error === 'object' && error !== null && (error as SalesApiError).status === 403
}

export function isSalesUnprocessable(error: unknown): error is SalesApiError {
  return typeof error === 'object' && error !== null && (error as SalesApiError).status === 422
}

export function isSalesAbortError(error: unknown): boolean {
  return (
    (typeof DOMException !== 'undefined' && error instanceof DOMException && error.name === 'AbortError') ||
    (error instanceof Error && error.name === 'AbortError')
  )
}

export function isSalesNetworkError(error: unknown): boolean {
  if (isSalesAbortError(error)) return false
  if (typeof error === 'object' && error !== null && typeof (error as { status?: unknown }).status === 'number') {
    return (error as { status: number }).status === 0
  }
  return error instanceof TypeError
}

export function extractSalesConflictEntityId(error: unknown): string | null {
  if (!isSalesConflict(error) || !error.problem || typeof error.problem !== 'object') return null
  const p = error.problem
  const candidates: unknown[] = [
    p.existing_id,
    p.entity_id,
    p.duplicate_id,
    p.conflict_id,
    p.data && typeof p.data === 'object' ? (p.data as Record<string, unknown>).id : null,
  ]
  for (const candidate of candidates) {
    if (typeof candidate === 'string' && isValidUuid(candidate)) return candidate
  }
  return null
}

const NAME_ONLY_SIGNALS = new Set(['name', 'full_name', 'fuzzy_name'])

export function isNameOnlyDuplicateMatch(match: DuplicateMatch): boolean {
  if (!Array.isArray(match.matched_signals) || match.matched_signals.length === 0) return false
  return match.matched_signals.every((sig) => NAME_ONLY_SIGNALS.has(sig))
}

export function extractSalesValidationDetails(error: unknown): string[] {
  if (!error || typeof error !== 'object') return []
  const problem = (error as SalesApiError).problem
  if (!problem || typeof problem !== 'object') return []
  const details: string[] = []
  const errors = problem.errors
  if (errors && typeof errors === 'object' && !Array.isArray(errors)) {
    for (const [field, value] of Object.entries(errors as Record<string, unknown>)) {
      if (Array.isArray(value)) {
        for (const msg of value) {
          if (typeof msg === 'string' && msg.trim()) details.push(`${field}: ${msg.trim()}`)
        }
      } else if (typeof value === 'string' && value.trim()) {
        details.push(`${field}: ${value.trim()}`)
      }
    }
  }
  const invalidParams = problem.invalid_params
  if (Array.isArray(invalidParams)) {
    for (const entry of invalidParams) {
      if (entry && typeof entry === 'object') {
        const obj = entry as Record<string, unknown>
        const name = typeof obj.name === 'string' ? obj.name : ''
        const reason = typeof obj.reason === 'string' ? obj.reason : ''
        if (reason) details.push(name ? `${name}: ${reason}` : reason)
      }
    }
  }
  return details
}

export function isConversationRestricted(conv: SalesConversationRow): boolean {
  return (
    conv.can_read_conversation === false ||
    conv.visibility === 'restricted' ||
    conv.snippet_hidden === true
  )
}

export function formatWaitTime(value: string | null | undefined, nowMs = Date.now()): string {
  if (!value || typeof value !== 'string') return '—'
  const parsed = Date.parse(value)
  if (Number.isNaN(parsed)) return '—'
  const diffMin = Math.max(0, Math.floor((nowMs - parsed) / 60_000))
  if (diffMin < 1) return '< 1 мин'
  if (diffMin < 60) return `${diffMin} мин`
  const hours = Math.floor(diffMin / 60)
  const minutes = diffMin % 60
  if (hours < 24) return minutes > 0 ? `${hours} ч ${minutes} мин` : `${hours} ч`
  const days = Math.floor(hours / 24)
  return `${days} дн`
}

export function getSalesErrorMessage(error: unknown, fallback = 'Не удалось выполнить запрос.'): string {
  if (isSalesNetworkError(error)) {
    return 'Нет соединения с сервером. Проверьте сеть и повторите попытку.'
  }
  if (error instanceof Error && error.message.trim()) return error.message
  return fallback
}

export function formatMinorAmount(value: string | number | null | undefined, currency?: string | null): string {
  if (value === null || value === undefined || value === '') return '—'
  const raw = String(value).trim()
  if (!/^-?\d+$/.test(raw)) return raw
  const digits = raw.replace(/^-/, '').padStart(3, '0')
  const whole = BigInt(digits.slice(0, -2))
  const cur = currency && /^[A-Z]{3}$/.test(currency) ? currency : 'RUB'
  const formatter = new Intl.NumberFormat('ru-RU', {
    style: 'currency', currency: cur, minimumFractionDigits: 2, maximumFractionDigits: 2,
  })
  const signed = raw.startsWith('-') ? (whole === 0n ? -0 : -whole) : whole
  return formatter.formatToParts(signed)
    .map(part => part.type === 'fraction' ? digits.slice(-2) : part.value)
    .join('')
}

export function parseMajorToMinorString(raw: string): string | null {
  const trimmed = raw.trim().replace(/\s+/g, '').replace(',', '.')
  if (!trimmed) return null
  const match = /^(\d+)(?:\.(\d{1,2}))?$/.exec(trimmed)
  if (!match) return null
  const whole = match[1]!
  const frac = (match[2] ?? '').padEnd(2, '0')
  return (BigInt(whole) * 100n + BigInt(frac)).toString()
}

export function aggregateMinorByCurrency(
  deals: readonly SalesDealRow[],
  redacted = false,
): SalesCurrencyTotal[] {
  if (redacted) return []
  const totals = new Map<string, bigint>()
  for (const deal of deals) {
    const raw = deal.amount_minor
    if (raw === null || raw === undefined || raw === '') continue
    const str = String(raw).trim()
    if (!/^-?\d+$/.test(str)) continue
    const cur =
      typeof deal.currency === 'string' && /^[A-Z]{3}$/.test(deal.currency)
        ? deal.currency
        : 'RUB'
    totals.set(cur, (totals.get(cur) ?? 0n) + BigInt(str))
  }
  return [...totals.entries()]
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([currency, sum]) => ({ currency, amountMinor: sum.toString() }))
}

export function formatCurrencyTotals(
  totals: readonly SalesCurrencyTotal[],
  redacted = false,
): string {
  if (redacted) return 'Скрыто'
  if (totals.length === 0) return '—'
  return totals.map((t) => formatMinorAmount(t.amountMinor, t.currency)).join(' · ')
}

export function emptyClientPickerValue(
  init?: Partial<Pick<ClientPickerValue, 'contactId' | 'contactName' | 'companyId' | 'companyName'>>,
): ClientPickerValue {
  return {
    contactMode: init?.contactId ? 'existing' : 'existing',
    contactId: init?.contactId ?? null,
    contactName: init?.contactName ?? '',
    contactPhone: '',
    contactEmail: '',
    companyMode: init?.companyId ? 'existing' : 'existing',
    companyId: init?.companyId ?? null,
    companyName: init?.companyName ?? '',
    companyKind: 'rf_org',
    companyInn: '',
    companyPhone: '',
    companyEmail: '',
  }
}

export function createSalesApi(options?: { signal?: AbortSignal }) {
  const session = useSessionStore()
  const ownerEpoch = session.contextEpoch
  const scopeCompanyId = session.activeCompanyId
  const scopeRoleId = session.activeRoleId
  const scopeKey = JSON.stringify(session.queryScope)
  const retired = options?.signal ? AbortSignal.any([contextSignal(), options.signal]) : contextSignal()
  const base = getRuntimeConfigSnapshot().apiBaseUrl.replace(/\/+$/, '')
  const origin = new URL(base || window.location.origin, window.location.origin).origin

  function readCookie(name: string): string | null {
    if (typeof document === 'undefined') return null
    const prefix = `${encodeURIComponent(name)}=`
    for (const part of document.cookie.split(';')) {
      const trimmed = part.trim()
      if (trimmed.startsWith(prefix)) return decodeURIComponent(trimmed.slice(prefix.length))
    }
    return null
  }

  function assertCurrent(): void {
    retired.throwIfAborted()
    if (
      session.contextEpoch !== ownerEpoch ||
      session.activeCompanyId !== scopeCompanyId ||
      session.activeRoleId !== scopeRoleId ||
      JSON.stringify(session.queryScope) !== scopeKey
    ) {
      throw Object.assign(new Error('Рабочая область изменилась. Обновите страницу.'), {
        status: 409,
        errorCode: 'context_changed',
        problem: null,
      })
    }
  }

  async function ensureCsrf(signal: AbortSignal): Promise<void> {
    if (readCookie('XSRF-TOKEN')) return
    await fetch(`${base}/sanctum/csrf-cookie`, {
      method: 'GET',
      signal,
      credentials: 'include',
      headers: { Accept: 'application/json' },
      redirect: 'error',
    }).catch(() => undefined)
    signal.throwIfAborted()
  }

  async function sendRequest<T>(
    method: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE',
    path: string,
    opts?: {
      body?: unknown
      idempotencyKey?: string
      ifMatch?: string
      signal?: AbortSignal
      expectNoContent?: boolean
    },
  ): Promise<{ status: number; data: T; etag: string | null }> {
    assertCurrent()
    const target = new URL(`${base}${path}`, window.location.origin)
    if (target.origin !== origin || !SALES_PATH_RE.test(target.pathname)) {
      throw Object.assign(new Error('Некорректный адрес CRM API.'), {
        status: 400,
        errorCode: 'invalid_path',
        problem: null,
      })
    }
    const signal = opts?.signal ? AbortSignal.any([retired, opts.signal]) : retired
    if (method !== 'GET') {
      await ensureCsrf(signal)
      assertCurrent()
    }

    const headers = new Headers({ Accept: 'application/json' })
    if (scopeCompanyId) headers.set('FlexCrm-Company-Id', scopeCompanyId)
    if (scopeRoleId) headers.set('FlexCrm-Active-Role', scopeRoleId)
    if (method !== 'GET') {
      const xsrf = readCookie('XSRF-TOKEN')
      if (xsrf) headers.set('X-XSRF-TOKEN', xsrf)
    }
    if (opts?.ifMatch) {
      headers.set('If-Match', opts.ifMatch)
    }
    if (opts?.idempotencyKey) {
      if (!IDEMPOTENCY_KEY_RE.test(opts.idempotencyKey)) {
        throw Object.assign(new Error('Некорректный Idempotency-Key.'), {
          status: 400,
          errorCode: 'invalid_idempotency_key',
          problem: null,
        })
      }
      headers.set('Idempotency-Key', opts.idempotencyKey)
    }

    let serialized: string | undefined
    if (opts?.body !== undefined) {
      headers.set('Content-Type', 'application/json')
      serialized = JSON.stringify(opts.body)
    }

    async function dispatch(refresh = false): Promise<Response> {
      const assertion = await session.ensureAssertion(refresh)
      assertCurrent()
      signal.throwIfAborted()
      if (!assertion) {
        throw Object.assign(new Error('Сессия истекла. Войдите снова.'), {
          status: 401,
          errorCode: 'unauthenticated',
          problem: null,
        })
      }
      headers.set('Authorization', `Bearer ${assertion}`)
      return fetch(`${base}${path}`, {
        method,
        headers: new Headers(headers),
        body: serialized,
        signal,
        credentials: 'include',
        cache: 'no-store',
        redirect: 'error',
      })
    }

    let response = await dispatch(false)
    if (response.status === 401) {
      response = await dispatch(true)
    }
    assertCurrent()
    signal.throwIfAborted()

    if (!response.ok) {
      const problem = (await response.json().catch(() => null)) as Record<string, unknown> | null
      assertCurrent()
      const title =
        typeof problem?.title === 'string' && problem.title.trim()
          ? problem.title
          : typeof problem?.detail === 'string' && problem.detail.trim()
            ? problem.detail
            : `Ошибка запроса (${response.status})`
      const errorCode =
        typeof problem?.error_code === 'string'
          ? problem.error_code
          : typeof problem?.code === 'string'
            ? problem.code
            : null
      const err: SalesApiError = Object.assign(new Error(title), {
        status: response.status,
        errorCode,
        problem,
      })
      throw err
    }

    const etag = response.headers?.get('ETag') ?? null
    if (response.status === 204 || opts?.expectNoContent) {
      return { status: response.status, data: undefined as T, etag }
    }
    const text = await response.text()
    assertCurrent()
    const parsed = text ? (JSON.parse(text) as T) : (undefined as T)
    return { status: response.status, data: parsed, etag }
  }

  function unwrapList<T>(payload: unknown): SalesListResult<T> {
    if (Array.isArray(payload)) return { data: payload as T[], meta: {} }
    if (payload && typeof payload === 'object') {
      const obj = payload as Record<string, unknown>
      const items = Array.isArray(obj.data)
        ? (obj.data as T[])
        : Array.isArray(obj.items)
          ? (obj.items as T[])
          : []
      const meta = (obj.meta && typeof obj.meta === 'object' ? obj.meta : {}) as SalesMeta
      return { data: items, meta }
    }
    return { data: [], meta: {} }
  }

  function unwrapData<T>(payload: unknown): T {
    if (payload && typeof payload === 'object' && 'data' in payload) {
      return (payload as { data: T }).data
    }
    return payload as T
  }

  return {
    async listRequests(signal?: AbortSignal): Promise<SalesListResult<SalesRequestRow>> {
      const res = await sendRequest<unknown>('GET', '/api/v1/crm/requests', { signal })
      return unwrapList<SalesRequestRow>(res.data)
    },
    async getRequest(id: string, signal?: AbortSignal): Promise<SalesRequestRow> {
      const res = await sendRequest<unknown>('GET', `/api/v1/crm/requests/${encodeURIComponent(id)}`, { signal })
      return unwrapData<SalesRequestRow>(res.data)
    },
    async convertRequest(
      id: string,
      payload: QualificationPayload,
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<{ entity_type: 'lead' | 'deal'; entity_id: string; source_version: number }> {
      const res = await sendRequest<unknown>('POST', `/api/v1/crm/requests/${encodeURIComponent(id)}/convert`, {
        body: payload,
        idempotencyKey,
        signal,
      })
      return unwrapData(res.data)
    },
    async listConversations(signal?: AbortSignal): Promise<SalesListResult<SalesConversationRow>> {
      const res = await sendRequest<unknown>('GET', '/api/v1/crm/conversations', { signal })
      return unwrapList<SalesConversationRow>(res.data)
    },
    async claimNextConversation(
      idempotencyKey: string,
      queueDepartmentId?: string | null,
      signal?: AbortSignal,
    ): Promise<SalesConversationRow | null> {
      const body = queueDepartmentId ? { queue_department_id: queueDepartmentId } : {}
      const res = await sendRequest<unknown>('POST', '/api/v1/crm/conversations/claim-next', {
        body,
        idempotencyKey,
        signal,
      })
      if (res.status === 204 || !res.data) return null
      return unwrapData<SalesConversationRow>(res.data)
    },
    async claimConversation(
      id: string,
      version: number,
      idempotencyKey: string,
      queueDepartmentId?: string | null,
      signal?: AbortSignal,
    ): Promise<SalesConversationRow | null> {
      const body: Record<string, unknown> = { version }
      if (queueDepartmentId) body.queue_department_id = queueDepartmentId
      const res = await sendRequest<unknown>('POST', `/api/v1/crm/conversations/${encodeURIComponent(id)}/claim`, {
        body,
        idempotencyKey,
        signal,
      })
      if (res.status === 204 || !res.data) return null
      return unwrapData<SalesConversationRow>(res.data)
    },
    async listLeads(signal?: AbortSignal): Promise<SalesListResult<SalesLeadRow>> {
      const res = await sendRequest<unknown>('GET', '/api/v1/crm/leads', { signal })
      return unwrapList<SalesLeadRow>(res.data)
    },
    async getLead(id: string, signal?: AbortSignal): Promise<SalesLeadRow> {
      const res = await sendRequest<unknown>('GET', `/api/v1/crm/leads/${encodeURIComponent(id)}`, { signal })
      return unwrapData<SalesLeadRow>(res.data)
    },
    async convertLead(
      id: string,
      payload: QualificationPayload,
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<{ entity_type: 'deal'; entity_id: string; source_version: number }> {
      const res = await sendRequest<unknown>('POST', `/api/v1/crm/leads/${encodeURIComponent(id)}/convert`, {
        body: payload,
        idempotencyKey,
        signal,
      })
      return unwrapData(res.data)
    },
    async setLeadMode(mode: LeadMode, idempotencyKey: string, signal?: AbortSignal): Promise<LeadModeResult> {
      const res = await sendRequest<unknown>('PUT', '/api/v1/crm/settings/lead-mode', {
        body: { mode },
        idempotencyKey,
        signal,
      })
      return unwrapData<LeadModeResult>(res.data)
    },
    async listContacts(signal?: AbortSignal, after?: string): Promise<CounterpartyContact[]> {
      const qs = after ? `?${new URLSearchParams({ after }).toString()}` : ''
      const res = await sendRequest<unknown>('GET', `/api/v1/crm/contacts${qs}`, { signal })
      return unwrapList<CounterpartyContact>(res.data).data
    },
    async createContact(
      body: { full_name: string; primary_phone?: string; primary_email?: string },
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<CounterpartyContact> {
      const res = await sendRequest<unknown>('POST', '/api/v1/crm/contacts', {
        body,
        idempotencyKey,
        signal,
      })
      return unwrapData<CounterpartyContact>(res.data)
    },
    async updateContact(
      id: string,
      body: { full_name?: string; primary_phone?: string | null; primary_email?: string | null },
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<CounterpartyContact> {
      const res = await sendRequest<unknown>('PATCH', `/api/v1/crm/contacts/${encodeURIComponent(id)}`, {
        body,
        idempotencyKey,
        signal,
      })
      return unwrapData<CounterpartyContact>(res.data)
    },
    async findContactDuplicates(
      probe: { full_name?: string; primary_phone?: string; primary_email?: string },
      signal?: AbortSignal,
    ): Promise<DuplicateMatch[]> {
      const res = await sendRequest<unknown>('POST', '/api/v1/crm/contacts/duplicates', {
        body: probe,
        signal,
      })
      return unwrapList<DuplicateMatch>(res.data).data
    },
    async listCompanies(signal?: AbortSignal, after?: string): Promise<CounterpartyCompany[]> {
      const qs = after ? `?${new URLSearchParams({ after }).toString()}` : ''
      const res = await sendRequest<unknown>('GET', `/api/v1/crm/companies${qs}`, { signal })
      return unwrapList<CounterpartyCompany>(res.data).data
    },
    async createCompany(
      body: {
        name: string
        entity_kind: CounterpartyKind
        inn?: string
        primary_phone?: string
        primary_email?: string
      },
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<CounterpartyCompany> {
      const res = await sendRequest<unknown>('POST', '/api/v1/crm/companies', {
        body,
        idempotencyKey,
        signal,
      })
      return unwrapData<CounterpartyCompany>(res.data)
    },
    async updateCompany(
      id: string,
      body: {
        name?: string
        entity_kind?: CounterpartyKind
        inn?: string | null
        primary_phone?: string | null
        primary_email?: string | null
      },
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<CounterpartyCompany> {
      const res = await sendRequest<unknown>('PATCH', `/api/v1/crm/companies/${encodeURIComponent(id)}`, {
        body,
        idempotencyKey,
        signal,
      })
      return unwrapData<CounterpartyCompany>(res.data)
    },
    async findCompanyDuplicates(
      probe: {
        name?: string
        inn?: string
        kpp?: string
        ogrn?: string
        primary_phone?: string
        primary_email?: string
        domain_root?: string
      },
      signal?: AbortSignal,
    ): Promise<DuplicateMatch[]> {
      const res = await sendRequest<unknown>('POST', '/api/v1/crm/companies/duplicates', {
        body: probe,
        signal,
      })
      return unwrapList<DuplicateMatch>(res.data).data
    },
    async getContact(id: string, signal?: AbortSignal): Promise<CounterpartyContact> {
      const res = await sendRequest<unknown>('GET', `/api/v1/crm/contacts/${encodeURIComponent(id)}`, { signal })
      return unwrapData<CounterpartyContact>(res.data)
    },
    async getCompany(id: string, signal?: AbortSignal): Promise<CounterpartyCompany> {
      const res = await sendRequest<unknown>('GET', `/api/v1/crm/companies/${encodeURIComponent(id)}`, { signal })
      return unwrapData<CounterpartyCompany>(res.data)
    },
    async listContactCompanies(contactId: string, signal?: AbortSignal): Promise<ContactCompanyLink[]> {
      const res = await sendRequest<unknown>(
        'GET',
        `/api/v1/crm/contacts/${encodeURIComponent(contactId)}/companies`,
        { signal },
      )
      return unwrapList<ContactCompanyLink>(res.data).data
    },
    async createContactCompanyLink(
      contactId: string,
      body: { crm_company_id: string; role_label?: string; position_title?: string; is_primary?: boolean },
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<ContactCompanyLink> {
      const res = await sendRequest<unknown>(
        'POST',
        `/api/v1/crm/contacts/${encodeURIComponent(contactId)}/companies`,
        { body, idempotencyKey, signal },
      )
      return unwrapData<ContactCompanyLink>(res.data)
    },
    async listCompanyRequisites(companyId: string, signal?: AbortSignal): Promise<CompanyRequisite[]> {
      const res = await sendRequest<unknown>(
        'GET',
        `/api/v1/crm/companies/${encodeURIComponent(companyId)}/requisites`,
        { signal },
      )
      return unwrapList<CompanyRequisite>(res.data).data
    },
    async mergePreview(
      entityType: 'contact' | 'company',
      survivorId: string,
      victimId: string,
      signal?: AbortSignal,
    ): Promise<MergePreviewResult> {
      const segment = entityType === 'contact' ? 'contacts' : 'companies'
      const res = await sendRequest<unknown>('POST', `/api/v1/crm/${segment}/merge-preview`, {
        body: { survivor_id: survivorId, victim_id: victimId },
        signal,
      })
      return unwrapData<MergePreviewResult>(res.data)
    },
    async mergeEntities(
      entityType: 'contact' | 'company',
      payload: MergeEntityPayload,
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<void> {
      const segment = entityType === 'contact' ? 'contacts' : 'companies'
      await sendRequest<void>('POST', `/api/v1/crm/${segment}/merge`, {
        body: payload,
        idempotencyKey,
        signal,
        expectNoContent: true,
      })
    },
    async listPipelines(signal?: AbortSignal): Promise<SalesPipelineSummary[]> {
      const res = await sendRequest<unknown>('GET', '/api/v1/crm/pipelines', { signal })
      return unwrapList<SalesPipelineSummary>(res.data).data
    },
    async listLostReasons(signal?: AbortSignal): Promise<SalesLostReasonOption[]> {
      const res = await sendRequest<unknown>('GET', '/api/v1/crm/lost-reasons', { signal })
      return unwrapList<SalesLostReasonOption>(res.data).data
    },
    async createLostReason(
      payload: SalesCreateLostReasonPayload,
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<SalesLostReasonOption> {
      const res = await sendRequest<unknown>('POST', '/api/v1/crm/lost-reasons', {
        body: payload,
        idempotencyKey,
        signal,
      })
      return unwrapData<SalesLostReasonOption>(res.data)
    },
    async updateLostReason(
      id: string,
      payload: SalesUpdateLostReasonPayload,
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<SalesLostReasonOption> {
      const res = await sendRequest<unknown>(
        'PATCH',
        `/api/v1/crm/lost-reasons/${encodeURIComponent(id)}`,
        {
          body: payload,
          idempotencyKey,
          signal,
        },
      )
      return unwrapData<SalesLostReasonOption>(res.data)
    },
    async deleteLostReason(
      id: string,
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<void> {
      await sendRequest<void>('DELETE', `/api/v1/crm/lost-reasons/${encodeURIComponent(id)}`, {
        idempotencyKey,
        signal,
        expectNoContent: true,
      })
    },
    async listStages(signal?: AbortSignal): Promise<SalesDealStageSummary[]> {
      const res = await sendRequest<unknown>('GET', '/api/v1/crm/stages', { signal })
      return unwrapList<SalesDealStageSummary>(res.data).data
    },
    async createStage(
      payload: SalesCreateStagePayload,
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<SalesDealStageSummary> {
      const res = await sendRequest<unknown>('POST', '/api/v1/crm/stages', {
        body: payload,
        idempotencyKey,
        signal,
      })
      return unwrapData<SalesDealStageSummary>(res.data)
    },
    async updateStage(
      id: string,
      payload: SalesUpdateStagePayload,
      idempotencyKey: string,
      ifMatch?: string,
      signal?: AbortSignal,
    ): Promise<SalesDealStageSummary> {
      const res = await sendRequest<unknown>(
        'PATCH',
        `/api/v1/crm/stages/${encodeURIComponent(id)}`,
        {
          body: payload,
          idempotencyKey,
          ifMatch,
          signal,
        },
      )
      return unwrapData<SalesDealStageSummary>(res.data)
    },
    async deleteStage(
      id: string,
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<void> {
      await sendRequest<void>('DELETE', `/api/v1/crm/stages/${encodeURIComponent(id)}`, {
        idempotencyKey,
        signal,
        expectNoContent: true,
      })
    },
    async listDeals(params?: SalesDealsQueryParams, signal?: AbortSignal): Promise<SalesDealsListResult> {
      const query = new URLSearchParams()
      if (params?.pipeline_id) query.set('pipeline_id', params.pipeline_id)
      if (params?.stage_id) query.set('stage_id', params.stage_id)
      if (params?.status) query.set('status', params.status)
      if (params?.owner_id) query.set('owner_id', params.owner_id)
      if (params?.search && params.search.trim()) query.set('search', params.search.trim())
      if (params?.sort) query.set('sort', params.sort)
      if (params?.dir) query.set('dir', params.dir)
      if (params?.limit) query.set('limit', String(params.limit))
      if (params?.after) query.set('after', params.after)
      const qs = query.toString() ? `?${query.toString()}` : ''
      const res = await sendRequest<unknown>('GET', `/api/v1/crm/deals${qs}`, { signal })
      if (Array.isArray(res.data)) return { data: res.data as SalesDealRow[], meta: {} }
      if (res.data && typeof res.data === 'object') {
        const obj = res.data as Record<string, unknown>
        const items = Array.isArray(obj.data)
          ? (obj.data as SalesDealRow[])
          : Array.isArray(obj.items)
            ? (obj.items as SalesDealRow[])
            : []
        const meta = (obj.meta && typeof obj.meta === 'object' ? obj.meta : {}) as SalesDealsMeta
        return { data: items, meta }
      }
      return { data: [], meta: {} }
    },
    async readLinkedTask(id: string, signal: AbortSignal) {
      const res = await sendRequest<unknown>('GET', `/api/v1/tasks/tasks/${encodeURIComponent(id)}`, { signal })
      const task = unwrapData<SalesDealClosePreview['openTasks'][number]>(res.data)
      if (task?.id !== id || !task.status) throw new Error('Не удалось проверить статус задачи.')
      return task
    },
    async listDealRelations(dealId: string, signal: AbortSignal): Promise<DealRelation[]> {
      const path = `/api/v1/entities/sales.deal/${encodeURIComponent(dealId)}/relations`
      const links: DealRelation[] = []
      let cursor: string | null = null
      do {
        const query = new URLSearchParams({ direction: 'outgoing' })
        if (cursor) query.set('afterId', cursor)
        const res = await sendRequest<unknown>('GET', `${path}?${query}`, { signal })
        const page = unwrapData<{ relations: DealRelation[]; nextAfterId?: string | null }>(res.data)
        for (const link of page.relations ?? []) {
          if (link.source.type === 'sales.deal' && link.source.id === dealId && link.relation_state === 'active') {
            links.push(link)
          }
        }
        if (cursor && page.nextAfterId === cursor) throw new Error('Не удалось прочитать связи сделки.')
        cursor = page.nextAfterId ?? null
      } while (cursor)
      return links
    },
    async linkDealEntity(dealId: string, targetType: 'sales.contact' | 'sales.company' | 'tasks.task', targetId: string, key: string, signal: AbortSignal) {
      const res = await sendRequest<unknown>('POST', '/api/v1/entities/relations', {
        body: { relationKind: targetType === 'tasks.task' ? 'related' : 'client', sourceType: 'sales.deal', sourceId: dealId, targetType, targetId },
        idempotencyKey: key,
        signal,
      })
      const { relation } = unwrapData<{ relation: DealRelation }>(res.data)
      if (!relation?.relation_id) throw new Error('Сервер не подтвердил создание связи.')
      return relation
    },
    async getDeal(id: string, signal?: AbortSignal): Promise<SalesDealRow> {
      const res = await sendRequest<unknown>('GET', `/api/v1/crm/deals/${encodeURIComponent(id)}`, { signal })
      return unwrapData<SalesDealRow>(res.data)
    },
    async createDeal(
      payload: SalesCreateDealPayload,
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<SalesDealRow> {
      const res = await sendRequest<unknown>('POST', '/api/v1/crm/deals', {
        body: payload,
        idempotencyKey,
        signal,
      })
      return unwrapData<SalesDealRow>(res.data)
    },
    async updateDeal(
      id: string,
      payload: SalesUpdateDealPayload,
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<SalesDealRow> {
      const res = await sendRequest<unknown>('PATCH', `/api/v1/crm/deals/${encodeURIComponent(id)}`, {
        body: payload,
        idempotencyKey,
        signal,
      })
      return unwrapData<SalesDealRow>(res.data)
    },
    async moveDealStage(
      id: string,
      payload: SalesMoveStagePayload,
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<SalesDealRow> {
      const res = await sendRequest<unknown>(
        'POST',
        `/api/v1/crm/deals/${encodeURIComponent(id)}/stage`,
        {
          body: payload,
          idempotencyKey,
          signal,
        },
      )
      return unwrapData<SalesDealRow>(res.data)
    },
    async previewDealClose(
      id: string,
      targetStageId: string,
      expectedVersion: number,
      signal?: AbortSignal,
    ): Promise<SalesDealClosePreview> {
      const res = await sendRequest<unknown>(
        'POST',
        `/api/v1/crm/deals/${encodeURIComponent(id)}/close-preview`,
        {
          body: { targetStageId, expectedVersion },
          signal,
        },
      )
      return unwrapData<SalesDealClosePreview>(res.data)
    },
    async listTimeline(
      params: {
        entity_type: 'company' | 'contact' | 'request' | 'lead' | 'deal'
        entity_id: string
        actionable?: boolean | null
        source?: string | null
        after_id?: string | null
        after_at?: string | null
        limit?: number
      },
      signal?: AbortSignal,
    ): Promise<SalesTimelineListResult> {
      const query = new URLSearchParams({
        entity_type: params.entity_type,
        entity_id: params.entity_id,
      })
      if (params.actionable === true) query.set('actionable', 'true')
      else if (params.actionable === false) query.set('actionable', 'false')
      if (params.source) query.set('source', params.source)
      if (params.after_id && params.after_at) {
        query.set('after_id', params.after_id)
        query.set('after_at', params.after_at)
      }
      if (params.limit) query.set('limit', String(params.limit))
      const res = await sendRequest<unknown>('GET', `/api/v1/crm/timeline?${query.toString()}`, { signal })
      const obj = (res.data && typeof res.data === 'object' ? res.data : {}) as Record<string, unknown>
      const items = Array.isArray(obj.data) ? (obj.data as SalesTimelineEntryRow[]) : []
      const nextCursor =
        obj.next_cursor && typeof obj.next_cursor === 'object'
          ? (obj.next_cursor as { id: string; occurred_at: string })
          : null
      return { data: items, next_cursor: nextCursor }
    },
    async addTimelineNote(
      payload: {
        entity_type: 'company' | 'contact' | 'request' | 'lead' | 'deal'
        entity_id: string
        body: string
        visibility_scope?: 'public_to_record' | 'internal_team' | 'finance_restricted' | 'private_author'
      },
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<SalesTimelineEntryRow> {
      const res = await sendRequest<unknown>('POST', '/api/v1/crm/timeline', {
        body: payload,
        idempotencyKey,
        signal,
      })
      return unwrapData<SalesTimelineEntryRow>(res.data)
    },
    async listActivities(
      params: { target_type?: string; target_id?: string; status?: string },
      signal?: AbortSignal,
    ): Promise<SalesActivityRow[]> {
      const query = new URLSearchParams()
      if (params.target_type) query.set('target_type', params.target_type)
      if (params.target_id) query.set('target_id', params.target_id)
      if (params.status) query.set('status', params.status)
      const qs = query.toString() ? `?${query.toString()}` : ''
      const res = await sendRequest<unknown>('GET', `/api/v1/crm/activities${qs}`, { signal })
      return unwrapList<SalesActivityRow>(res.data).data
    },
    async createActivity(
      payload: SalesCreateActivityPayload,
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<{ id: string; created: boolean }> {
      const res = await sendRequest<unknown>('POST', '/api/v1/crm/activities', {
        body: payload,
        idempotencyKey,
        signal,
      })
      return unwrapData<{ id: string; created: boolean }>(res.data)
    },
    async updateActivity(
      id: string,
      payload: SalesUpdateActivityPayload,
      idempotencyKey: string,
      ifMatch?: string | null,
      signal?: AbortSignal,
    ): Promise<SalesActivityRow> {
      const res = await sendRequest<unknown>('PATCH', `/api/v1/crm/activities/${encodeURIComponent(id)}`, {
        body: payload,
        idempotencyKey,
        ifMatch: ifMatch ?? undefined,
        signal,
      })
      const data = unwrapData<SalesActivityRow>(res.data)
      return res.etag ? { ...data, etag: res.etag } : data
    },
    async listSavedViews(entityType: string, signal?: AbortSignal): Promise<SavedViewItem[]> {
      const qs = new URLSearchParams({ entityType }).toString()
      const res = await sendRequest<unknown>('GET', `/api/v1/views/saved-views?${qs}`, { signal })
      return unwrapList<SavedViewItem & { view_id: string; entity_type: string; view_type: string }>(res.data).data
        .map(item => ({
          ...item,
          id: item.id ?? item.view_id,
          entityType: item.entityType ?? item.entity_type,
          viewType: item.viewType ?? item.view_type,
        }))
    },
    async createSavedView(
      body: {
        title: string
        entityType: string
        viewType: 'list'
        visibility: SalesSavedViewVisibility
        filterAstJson: string
        sortSpecJson: string
        displayFields: string[]
        creatorTimezone: string
      },
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<SavedViewItem> {
      const res = await sendRequest<unknown>('POST', '/api/v1/views/saved-views', {
        body,
        idempotencyKey,
        signal,
      })
      const created = unwrapData<SavedViewItem & { viewId: string }>(res.data)
      return { ...created, id: created.id ?? created.viewId }
    },
    async updateSavedView(
      viewId: string,
      body: SalesUpdateSavedViewPayload,
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<SavedViewItem> {
      const res = await sendRequest<unknown>(
        'PATCH',
        `/api/v1/views/saved-views/${encodeURIComponent(viewId)}`,
        {
          body,
          idempotencyKey,
          signal,
        },
      )
      return unwrapData<SavedViewItem>(res.data)
    },
    async deleteSavedView(
      viewId: string,
      idempotencyKey: string,
      signal?: AbortSignal,
    ): Promise<void> {
      await sendRequest<void>(
        'DELETE',
        `/api/v1/views/saved-views/${encodeURIComponent(viewId)}`,
        {
          idempotencyKey,
          signal,
          expectNoContent: true,
        },
      )
    },
    async executeSavedView(viewId: string, signal?: AbortSignal): Promise<SavedViewExecuteResult> {
      const res = await sendRequest<unknown>(
        'POST',
        `/api/v1/views/saved-views/${encodeURIComponent(viewId)}/execute`,
        { body: { limit: 50 }, signal },
      )
      return unwrapData<SavedViewExecuteResult>(res.data)
    },
  }
}

export type SalesApi = ReturnType<typeof createSalesApi>
</script>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxInput from '~/components/ui/FxInput.vue'
import { FxFlex, FxFormItem, FxSelect, FxTag, FxText } from '~/components/ui/controls'

const props = withDefaults(
  defineProps<{
    modelValue: ClientPickerValue
    api?: SalesApi
    disabled?: boolean
    active?: boolean
  }>(),
  {
    api: undefined,
    disabled: false,
    active: true,
  },
)

const emit = defineEmits<{
  'update:modelValue': [value: ClientPickerValue]
  'open-client': [payload: { entityType: 'contact' | 'company'; id: string }]
}>()

const session = useSessionStore()
let scopeController = new AbortController()
let listSeq = 0
let contactDupSeq = 0
let companyDupSeq = 0
let contactCreateSeq = 0
let companyCreateSeq = 0

const SIGNAL_LABELS: Record<string, string> = {
  inn: 'ИНН',
  kpp: 'КПП',
  ogrn: 'ОГРН',
  primary_phone: 'Телефон',
  primary_email: 'Email',
  domain_root: 'Домен',
  name: 'Название',
  full_name: 'ФИО',
  exact_inn: 'ИНН (точно)',
  exact_phone: 'Телефон (точно)',
  exact_email: 'Email (точно)',
  fuzzy_name: 'Похожее название',
}

const ENTITY_KIND_OPTIONS: { label: string; value: CounterpartyKind }[] = [
  { label: 'Российская организация (ЮЛ)', value: 'rf_org' },
  { label: 'ИП', value: 'rf_ip' },
  { label: 'Иностранная компания', value: 'foreign' },
  { label: 'Физлицо', value: 'individual' },
  { label: 'Другое', value: 'other' },
]

const contacts = ref<CounterpartyContact[]>([])
const companies = ref<CounterpartyCompany[]>([])
const loadingLists = ref(false)
const listError = ref<string | null>(null)
const listForbidden = ref(false)

const contactDuplicates = ref<DuplicateMatch[]>([])
const contactDupChecked = ref(false)
const contactDupBusy = ref(false)
const contactCreateBusy = ref(false)
const contactError = ref<string | null>(null)
const contactValidationDetails = ref<string[]>([])
const contactConflictId = ref<string | null>(null)
const contactConflictActive = ref(false)
const contactForbidden = ref(false)
const contactCanRetrySameKey = ref(false)
const lastContactIdempotencyKey = ref<string | null>(null)

const companyDuplicates = ref<DuplicateMatch[]>([])
const companyDupChecked = ref(false)
const companyDupBusy = ref(false)
const companyCreateBusy = ref(false)
const companyError = ref<string | null>(null)
const companyValidationDetails = ref<string[]>([])
const companyConflictId = ref<string | null>(null)
const companyConflictActive = ref(false)
const companyForbidden = ref(false)
const companyCanRetrySameKey = ref(false)
const lastCompanyIdempotencyKey = ref<string | null>(null)

const resolvedApi = computed(() => props.api ?? createSalesApi())

const contactOptions = computed(() =>
  contacts.value.map((c) => ({
    value: c.id,
    label: [c.full_name, c.primary_phone || c.primary_email].filter(Boolean).join(' · '),
  })),
)

const companyOptions = computed(() =>
  companies.value.map((c) => ({
    value: c.id,
    label: [c.name, c.inn ? `ИНН ${c.inn}` : null, c.primary_phone || c.primary_email]
      .filter(Boolean)
      .join(' · '),
  })),
)

const hasNameOnlyContactMatch = computed(() =>
  contactDuplicates.value.some((dup) => isNameOnlyDuplicateMatch(dup)),
)

const hasNameOnlyCompanyMatch = computed(() =>
  companyDuplicates.value.some((dup) => isNameOnlyDuplicateMatch(dup)),
)

function patch(updates: Partial<ClientPickerValue>): void {
  if (
    'contactName' in updates ||
    'contactPhone' in updates ||
    'contactEmail' in updates
  ) {
    lastContactIdempotencyKey.value = null
    contactCanRetrySameKey.value = false
    contactConflictActive.value = false
    contactConflictId.value = null
  }
  if (
    'companyName' in updates ||
    'companyKind' in updates ||
    'companyInn' in updates ||
    'companyPhone' in updates ||
    'companyEmail' in updates
  ) {
    lastCompanyIdempotencyKey.value = null
    companyCanRetrySameKey.value = false
    companyConflictActive.value = false
    companyConflictId.value = null
  }
  emit('update:modelValue', { ...props.modelValue, ...updates })
}

function signalLabel(signal: string): string {
  return SIGNAL_LABELS[signal] ?? signal
}

function formatScore(score: number): string {
  if (score <= 1) return `${Math.round(score * 100)}%`
  return `${Math.round(score)}%`
}

function contactLabelById(id: string | undefined): string {
  if (!id) return 'Найденный контакт'
  return contacts.value.find((c) => c.id === id)?.full_name ?? `Контакт ${id.slice(0, 8)}`
}

function companyLabelById(id: string | undefined): string {
  if (!id) return 'Найденный контрагент'
  return companies.value.find((c) => c.id === id)?.name ?? `Контрагент ${id.slice(0, 8)}`
}

async function loadCounterparties(): Promise<void> {
  const seq = ++listSeq
  const signal = scopeController.signal
  loadingLists.value = true
  listError.value = null
  listForbidden.value = false
  try {
    const [ct, co] = await Promise.all([
      resolvedApi.value.listContacts(signal),
      resolvedApi.value.listCompanies(signal),
    ])
    if (seq !== listSeq || signal.aborted) return
    contacts.value = ct
    companies.value = co
  } catch (err) {
    if (seq !== listSeq || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      listForbidden.value = true
      contacts.value = []
      companies.value = []
      contactDuplicates.value = []
      companyDuplicates.value = []
      contactDupChecked.value = false
      companyDupChecked.value = false
      listError.value = 'Нет доступа к справочнику контактов и контрагентов (403).'
      return
    }
    listError.value = getSalesErrorMessage(err, 'Не удалось загрузить контакты и контрагентов.')
  } finally {
    if (seq === listSeq) loadingLists.value = false
  }
}

async function checkContactDuplicates(): Promise<void> {
  if (listForbidden.value || contactForbidden.value) return
  contactError.value = null
  contactValidationDetails.value = []
  const probe: { full_name?: string; primary_phone?: string; primary_email?: string } = {}
  if (props.modelValue.contactName.trim()) probe.full_name = props.modelValue.contactName.trim()
  if (props.modelValue.contactPhone.trim()) probe.primary_phone = props.modelValue.contactPhone.trim()
  if (props.modelValue.contactEmail.trim()) probe.primary_email = props.modelValue.contactEmail.trim()
  if (Object.keys(probe).length === 0) {
    contactError.value = 'Укажите ФИО, телефон или email для проверки дублей.'
    return
  }
  const seq = ++contactDupSeq
  const signal = scopeController.signal
  contactDupBusy.value = true
  try {
    const found = await resolvedApi.value.findContactDuplicates(probe, signal)
    if (seq !== contactDupSeq || signal.aborted) return
    contactDuplicates.value = found
    contactDupChecked.value = true
  } catch (err) {
    if (seq !== contactDupSeq || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      contactDuplicates.value = []
      contactDupChecked.value = false
      contactError.value = 'Нет доступа к проверке дублей контакта (403).'
      return
    }
    if (isSalesUnprocessable(err)) {
      contactValidationDetails.value = extractSalesValidationDetails(err)
    }
    contactError.value = getSalesErrorMessage(err, 'Не удалось проверить дубли контакта.')
  } finally {
    if (seq === contactDupSeq) contactDupBusy.value = false
  }
}

async function createContactNow(reuseKey = false): Promise<void> {
  if (listForbidden.value || contactForbidden.value) return
  contactError.value = null
  contactValidationDetails.value = []
  contactConflictActive.value = false
  contactConflictId.value = null
  const fullName = props.modelValue.contactName.trim()
  if (!fullName) {
    contactError.value = 'Введите ФИО контакта.'
    return
  }
  const seq = ++contactCreateSeq
  const signal = scopeController.signal
  const key =
    reuseKey && lastContactIdempotencyKey.value
      ? lastContactIdempotencyKey.value
      : newSalesIdempotencyKey()
  lastContactIdempotencyKey.value = key
  contactCanRetrySameKey.value = false
  contactCreateBusy.value = true
  try {
    const body: { full_name: string; primary_phone?: string; primary_email?: string } = { full_name: fullName }
    if (props.modelValue.contactPhone.trim()) body.primary_phone = props.modelValue.contactPhone.trim()
    if (props.modelValue.contactEmail.trim()) body.primary_email = props.modelValue.contactEmail.trim()
    const created = await resolvedApi.value.createContact(body, key, signal)
    if (seq !== contactCreateSeq || signal.aborted) return
    lastContactIdempotencyKey.value = null
    contactCanRetrySameKey.value = false
    contacts.value = [created, ...contacts.value.filter((c) => c.id !== created.id)]
    patch({ contactMode: 'existing', contactId: created.id })
  } catch (err) {
    if (seq !== contactCreateSeq || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      contactForbidden.value = true
      contactDuplicates.value = []
      contactDupChecked.value = false
      lastContactIdempotencyKey.value = null
      contactCanRetrySameKey.value = false
      contactError.value = 'Недостаточно прав для создания контакта (403).'
      return
    }
    if (isSalesConflict(err)) {
      lastContactIdempotencyKey.value = null
      contactCanRetrySameKey.value = false
      contactConflictActive.value = true
      contactConflictId.value = extractSalesConflictEntityId(err)
      contactError.value = contactConflictId.value
        ? 'Контакт с такими реквизитами уже существует. Вы можете перейти к существующей записи.'
        : getSalesErrorMessage(
            err,
            'Обнаружен конфликт или дубликат контакта. Проверьте дубли перед созданием.',
          )
      return
    }
    if (isSalesUnprocessable(err)) {
      lastContactIdempotencyKey.value = null
      contactCanRetrySameKey.value = false
      contactValidationDetails.value = extractSalesValidationDetails(err)
      contactError.value = getSalesErrorMessage(err, 'Проверьте корректность полей контакта.')
      return
    }
    if (isSalesNetworkError(err)) {
      contactCanRetrySameKey.value = true
      contactError.value = getSalesErrorMessage(err, 'Нет соединения с сервером.')
      return
    }
    lastContactIdempotencyKey.value = null
    contactError.value = getSalesErrorMessage(err, 'Не удалось создать контакт.')
  } finally {
    if (seq === contactCreateSeq) contactCreateBusy.value = false
  }
}

async function checkCompanyDuplicates(): Promise<void> {
  if (listForbidden.value || companyForbidden.value) return
  companyError.value = null
  companyValidationDetails.value = []
  const probe: {
    name?: string
    inn?: string
    primary_phone?: string
    primary_email?: string
  } = {}
  if (props.modelValue.companyName.trim()) probe.name = props.modelValue.companyName.trim()
  if (props.modelValue.companyInn.trim()) probe.inn = props.modelValue.companyInn.trim()
  if (props.modelValue.companyPhone.trim()) probe.primary_phone = props.modelValue.companyPhone.trim()
  if (props.modelValue.companyEmail.trim()) probe.primary_email = props.modelValue.companyEmail.trim()
  if (Object.keys(probe).length === 0) {
    companyError.value = 'Укажите название, ИНН, телефон или email для проверки дублей.'
    return
  }
  const seq = ++companyDupSeq
  const signal = scopeController.signal
  companyDupBusy.value = true
  try {
    const found = await resolvedApi.value.findCompanyDuplicates(probe, signal)
    if (seq !== companyDupSeq || signal.aborted) return
    companyDuplicates.value = found
    companyDupChecked.value = true
  } catch (err) {
    if (seq !== companyDupSeq || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      companyDuplicates.value = []
      companyDupChecked.value = false
      companyError.value = 'Нет доступа к проверке дублей контрагента (403).'
      return
    }
    if (isSalesUnprocessable(err)) {
      companyValidationDetails.value = extractSalesValidationDetails(err)
    }
    companyError.value = getSalesErrorMessage(err, 'Не удалось проверить дубли контрагента.')
  } finally {
    if (seq === companyDupSeq) companyDupBusy.value = false
  }
}

async function createCompanyNow(reuseKey = false): Promise<void> {
  if (listForbidden.value || companyForbidden.value) return
  companyError.value = null
  companyValidationDetails.value = []
  companyConflictActive.value = false
  companyConflictId.value = null
  const name = props.modelValue.companyName.trim()
  if (!name) {
    companyError.value = 'Введите название клиентской компании.'
    return
  }
  const seq = ++companyCreateSeq
  const signal = scopeController.signal
  const key =
    reuseKey && lastCompanyIdempotencyKey.value
      ? lastCompanyIdempotencyKey.value
      : newSalesIdempotencyKey()
  lastCompanyIdempotencyKey.value = key
  companyCanRetrySameKey.value = false
  companyCreateBusy.value = true
  try {
    const body: {
      name: string
      entity_kind: CounterpartyKind
      inn?: string
      primary_phone?: string
      primary_email?: string
    } = { name, entity_kind: props.modelValue.companyKind }
    if (props.modelValue.companyInn.trim()) body.inn = props.modelValue.companyInn.trim()
    if (props.modelValue.companyPhone.trim()) body.primary_phone = props.modelValue.companyPhone.trim()
    if (props.modelValue.companyEmail.trim()) body.primary_email = props.modelValue.companyEmail.trim()
    const created = await resolvedApi.value.createCompany(body, key, signal)
    if (seq !== companyCreateSeq || signal.aborted) return
    lastCompanyIdempotencyKey.value = null
    companyCanRetrySameKey.value = false
    companies.value = [created, ...companies.value.filter((c) => c.id !== created.id)]
    patch({ companyMode: 'existing', companyId: created.id })
  } catch (err) {
    if (seq !== companyCreateSeq || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      companyForbidden.value = true
      companyDuplicates.value = []
      companyDupChecked.value = false
      lastCompanyIdempotencyKey.value = null
      companyCanRetrySameKey.value = false
      companyError.value = 'Недостаточно прав для создания контрагента (403).'
      return
    }
    if (isSalesConflict(err)) {
      lastCompanyIdempotencyKey.value = null
      companyCanRetrySameKey.value = false
      companyConflictActive.value = true
      companyConflictId.value = extractSalesConflictEntityId(err)
      companyError.value = companyConflictId.value
        ? 'Контрагент с такими реквизитами уже существует. Вы можете перейти к существующей записи.'
        : getSalesErrorMessage(
            err,
            'Обнаружен конфликт или дубликат контрагента. Проверьте дубли перед созданием.',
          )
      return
    }
    if (isSalesUnprocessable(err)) {
      lastCompanyIdempotencyKey.value = null
      companyCanRetrySameKey.value = false
      companyValidationDetails.value = extractSalesValidationDetails(err)
      companyError.value = getSalesErrorMessage(err, 'Проверьте корректность полей контрагента.')
      return
    }
    if (isSalesNetworkError(err)) {
      companyCanRetrySameKey.value = true
      companyError.value = getSalesErrorMessage(err, 'Нет соединения с сервером.')
      return
    }
    lastCompanyIdempotencyKey.value = null
    companyError.value = getSalesErrorMessage(err, 'Не удалось создать контрагента.')
  } finally {
    if (seq === companyCreateSeq) companyCreateBusy.value = false
  }
}

function selectContactDuplicate(match: DuplicateMatch): void {
  if (match.visibility !== 'visible' || !match.entity_id) return
  patch({ contactMode: 'existing', contactId: match.entity_id })
}

function selectCompanyDuplicate(match: DuplicateMatch): void {
  if (match.visibility !== 'visible' || !match.entity_id) return
  patch({ companyMode: 'existing', companyId: match.entity_id })
}

function openExistingContactConflict(): void {
  if (!contactConflictId.value) return
  const id = contactConflictId.value
  contactConflictActive.value = false
  contactConflictId.value = null
  contactError.value = null
  patch({ contactMode: 'existing', contactId: id })
  emit('open-client', { entityType: 'contact', id })
}

function openExistingCompanyConflict(): void {
  if (!companyConflictId.value) return
  const id = companyConflictId.value
  companyConflictActive.value = false
  companyConflictId.value = null
  companyError.value = null
  patch({ companyMode: 'existing', companyId: id })
  emit('open-client', { entityType: 'company', id })
}

function resetScopeState(): void {
  scopeController.abort()
  scopeController = new AbortController()
  listSeq++
  contactDupSeq++
  companyDupSeq++
  contactCreateSeq++
  companyCreateSeq++
  contacts.value = []
  companies.value = []
  contactDuplicates.value = []
  companyDuplicates.value = []
  contactDupChecked.value = false
  companyDupChecked.value = false
  listError.value = null
  listForbidden.value = false
  contactError.value = null
  contactValidationDetails.value = []
  contactConflictId.value = null
  contactConflictActive.value = false
  contactForbidden.value = false
  contactCanRetrySameKey.value = false
  lastContactIdempotencyKey.value = null
  companyError.value = null
  companyValidationDetails.value = []
  companyConflictId.value = null
  companyConflictActive.value = false
  companyForbidden.value = false
  companyCanRetrySameKey.value = false
  lastCompanyIdempotencyKey.value = null
  loadingLists.value = false
  contactDupBusy.value = false
  companyDupBusy.value = false
  contactCreateBusy.value = false
  companyCreateBusy.value = false
}

watch(
  () => JSON.stringify(session.queryScope),
  async () => {
    resetScopeState()
    await nextTick()
    if (props.active) void loadCounterparties()
  },
)

watch(
  () => props.active,
  (isActive) => {
    if (isActive && contacts.value.length === 0 && companies.value.length === 0) {
      void loadCounterparties()
    }
  },
)

onMounted(() => {
  if (props.active) void loadCounterparties()
})

onBeforeUnmount(() => {
  scopeController.abort()
})
</script>

<template>
  <div class="fx-client-picker" data-client-picker>
    <FxAlert
      v-if="listError"
      :type="listForbidden ? 'error' : 'warning'"
      :retry-label="listForbidden ? '' : 'Повторить'"
      :retrying="loadingLists"
      data-client-picker-error
      @retry="loadCounterparties"
    >
      {{ listError }}
    </FxAlert>

    <section class="fx-client-picker__card" data-client-contact-section>
      <header class="fx-client-picker__head">
        <div class="fx-client-picker__title">
          <FxIcon name="user" :size="16" />
          <strong>Контакт клиента</strong>
        </div>
        <div class="fx-client-picker__modes" role="group" aria-label="Режим выбора контакта">
          <FxButton
            size="tiny"
            :type="modelValue.contactMode === 'existing' ? 'primary' : 'default'"
            :secondary="modelValue.contactMode !== 'existing'"
            :disabled="disabled"
            data-contact-mode="existing"
            @click="patch({ contactMode: 'existing' })"
          >
            Выбрать
          </FxButton>
          <FxButton
            size="tiny"
            :type="modelValue.contactMode === 'new' ? 'primary' : 'default'"
            :secondary="modelValue.contactMode !== 'new'"
            :disabled="disabled"
            data-contact-mode="new"
            @click="patch({ contactMode: 'new', contactId: null })"
          >
            Новый
          </FxButton>
        </div>
      </header>

      <div v-if="modelValue.contactMode === 'existing'" class="fx-client-picker__body">
        <FxFormItem label="Существующий контакт" :show-feedback="false">
          <FxSelect
            :value="modelValue.contactId"
            :options="contactOptions"
            :loading="loadingLists"
            :disabled="disabled || listForbidden"
            filterable
            clearable
            placeholder="Выберите контакт…"
            data-contact-select
            @update:value="(val: string | null) => patch({ contactId: val })"
          />
          <FxButton
            v-if="modelValue.contactId && !listForbidden"
            secondary
            :disabled="disabled"
            data-open-contact
            @click="emit('open-client', { entityType: 'contact', id: modelValue.contactId })"
          >
            Открыть карточку
          </FxButton>
        </FxFormItem>
      </div>

      <div v-else class="fx-client-picker__body">
        <FxFormItem label="ФИО контакта" :show-feedback="false">
          <FxInput
            :model-value="modelValue.contactName"
            placeholder="Иван Петров"
            :disabled="disabled"
            data-contact-name
            @update:model-value="(val: string) => patch({ contactName: val })"
          />
        </FxFormItem>
        <div class="fx-client-picker__grid">
          <FxFormItem label="Телефон" :show-feedback="false">
            <FxInput
              :model-value="modelValue.contactPhone"
              placeholder="+7 999 000-00-00"
              :disabled="disabled"
              data-contact-phone
              @update:model-value="(val: string) => patch({ contactPhone: val })"
            />
          </FxFormItem>
          <FxFormItem label="Email" :show-feedback="false">
            <FxInput
              :model-value="modelValue.contactEmail"
              placeholder="ivan@client.ru"
              :disabled="disabled"
              data-contact-email
              @update:model-value="(val: string) => patch({ contactEmail: val })"
            />
          </FxFormItem>
        </div>

        <FxFlex :size="8" align="center" wrap>
          <FxButton
            size="small"
            secondary
            :loading="contactDupBusy"
            :disabled="disabled || listForbidden || contactForbidden"
            data-duplicate-check-contact
            @click="checkContactDuplicates"
          >
            Проверить дубли
          </FxButton>
          <FxButton
            size="small"
            :loading="contactCreateBusy"
            :disabled="disabled || listForbidden || contactForbidden || !modelValue.contactName.trim()"
            data-create-contact
            @click="createContactNow(false)"
          >
            Создать контакт
          </FxButton>
          <FxButton
            v-if="contactCanRetrySameKey && !contactForbidden"
            size="small"
            type="warning"
            secondary
            :loading="contactCreateBusy"
            :disabled="disabled || listForbidden"
            data-retry-create-contact
            @click="createContactNow(true)"
          >
            Повторить с тем же ключом
          </FxButton>
        </FxFlex>

        <FxAlert
          v-if="contactError"
          :type="contactConflictActive ? 'warning' : 'error'"
          data-contact-error
        >
          <div>{{ contactError }}</div>
          <ul v-if="contactValidationDetails.length > 0" class="fx-client-picker__validation-list" data-contact-validation>
            <li v-for="(item, idx) in contactValidationDetails" :key="idx">{{ item }}</li>
          </ul>
          <template v-if="contactConflictActive && contactConflictId" #actions>
            <FxButton
              size="small"
              type="primary"
              secondary
              data-open-contact-conflict
              @click="openExistingContactConflict"
            >
              Перейти к существующей записи
            </FxButton>
          </template>
        </FxAlert>

        <div
          v-if="contactDupChecked"
          class="fx-client-picker__dups"
          data-duplicate-list-contact
        >
          <FxText v-if="contactDuplicates.length === 0" depth="3" class="fx-client-picker__hint">
            Дубли не найдены.
          </FxText>
          <template v-else>
            <FxAlert
              v-if="hasNameOnlyContactMatch"
              type="info"
              data-name-only-warning-contact
            >
              Совпадение только по имени — автоматическое слияние не выполняется. Проверьте телефон или email перед выбором.
            </FxAlert>
            <ul class="fx-dup-list">
            <li
              v-for="(dup, idx) in contactDuplicates"
              :key="dup.entity_id ?? `restricted-${idx}`"
              class="fx-dup-item"
              data-duplicate-item
              :data-duplicate-visibility="dup.visibility"
            >
              <div class="fx-dup-item__main">
                <span class="fx-dup-item__name">
                  {{ dup.visibility === 'visible' ? contactLabelById(dup.entity_id) : 'Скрытый контакт' }}
                </span>
                <FxTag size="small" type="warning" data-duplicate-score>
                  {{ formatScore(dup.match_score) }}
                </FxTag>
                <FxTag v-if="dup.visibility === 'restricted'" size="small">
                  Ограниченный доступ
                </FxTag>
              </div>
              <div class="fx-dup-item__signals" data-duplicate-signals>
                <FxTag v-for="sig in dup.matched_signals" :key="sig" size="small" :bordered="false">
                  {{ signalLabel(sig) }}
                </FxTag>
                <FxText v-if="dup.owner_department_name" depth="3">
                  Отдел: {{ dup.owner_department_name }}
                </FxText>
              </div>
              <FxButton
                v-if="dup.visibility === 'visible' && dup.entity_id"
                size="tiny"
                secondary
                type="primary"
                :data-use-contact-duplicate="dup.entity_id"
                @click="selectContactDuplicate(dup)"
              >
                Выбрать
              </FxButton>
            </li>
            </ul>
          </template>
        </div>
      </div>
    </section>

    <section class="fx-client-picker__card fx-client-picker__card--counterparty" data-client-company-section>
      <header class="fx-client-picker__head">
        <div class="fx-client-picker__title-group">
          <div class="fx-client-picker__title">
            <FxIcon name="building" :size="16" />
            <strong>Клиентская компания (контрагент)</strong>
          </div>
          <p class="fx-client-picker__org-note" data-counterparty-separation-note>
            Внешний клиент — не ваша собственная организация (переключатель компании в шапке).
          </p>
        </div>
        <div class="fx-client-picker__modes" role="group" aria-label="Режим выбора клиентской компании">
          <FxButton
            size="tiny"
            :type="modelValue.companyMode === 'existing' ? 'primary' : 'default'"
            :secondary="modelValue.companyMode !== 'existing'"
            :disabled="disabled"
            data-company-mode="existing"
            @click="patch({ companyMode: 'existing' })"
          >
            Выбрать
          </FxButton>
          <FxButton
            size="tiny"
            :type="modelValue.companyMode === 'new' ? 'primary' : 'default'"
            :secondary="modelValue.companyMode !== 'new'"
            :disabled="disabled"
            data-company-mode="new"
            @click="patch({ companyMode: 'new', companyId: null })"
          >
            Новая
          </FxButton>
        </div>
      </header>

      <div v-if="modelValue.companyMode === 'existing'" class="fx-client-picker__body">
        <FxFormItem label="Существующий контрагент" :show-feedback="false">
          <FxSelect
            :value="modelValue.companyId"
            :options="companyOptions"
            :loading="loadingLists"
            :disabled="disabled || listForbidden"
            filterable
            clearable
            placeholder="Выберите клиентскую компанию…"
            data-company-select
            @update:value="(val: string | null) => patch({ companyId: val })"
          />
          <FxButton
            v-if="modelValue.companyId && !listForbidden"
            secondary
            :disabled="disabled"
            data-open-company
            @click="emit('open-client', { entityType: 'company', id: modelValue.companyId })"
          >
            Открыть карточку
          </FxButton>
        </FxFormItem>
      </div>

      <div v-else class="fx-client-picker__body">
        <div class="fx-client-picker__grid">
          <FxFormItem label="Название контрагента" :show-feedback="false">
            <FxInput
              :model-value="modelValue.companyName"
              placeholder="ООО «Ромашка»"
              :disabled="disabled"
              data-company-name
              @update:model-value="(val: string) => patch({ companyName: val })"
            />
          </FxFormItem>
          <FxFormItem label="Тип" :show-feedback="false">
            <FxSelect
              :value="modelValue.companyKind"
              :options="ENTITY_KIND_OPTIONS"
              :disabled="disabled"
              data-company-kind
              @update:value="(val: CounterpartyKind) => patch({ companyKind: val })"
            />
          </FxFormItem>
        </div>
        <div class="fx-client-picker__grid fx-client-picker__grid--three">
          <FxFormItem label="ИНН" :show-feedback="false">
            <FxInput
              :model-value="modelValue.companyInn"
              placeholder="7707083893"
              :disabled="disabled"
              data-company-inn
              @update:model-value="(val: string) => patch({ companyInn: val })"
            />
          </FxFormItem>
          <FxFormItem label="Телефон" :show-feedback="false">
            <FxInput
              :model-value="modelValue.companyPhone"
              placeholder="+7 495 000-00-00"
              :disabled="disabled"
              data-company-phone
              @update:model-value="(val: string) => patch({ companyPhone: val })"
            />
          </FxFormItem>
          <FxFormItem label="Email" :show-feedback="false">
            <FxInput
              :model-value="modelValue.companyEmail"
              placeholder="info@client.ru"
              :disabled="disabled"
              data-company-email
              @update:model-value="(val: string) => patch({ companyEmail: val })"
            />
          </FxFormItem>
        </div>

        <FxFlex :size="8" align="center" wrap>
          <FxButton
            size="small"
            secondary
            :loading="companyDupBusy"
            :disabled="disabled || listForbidden || companyForbidden"
            data-duplicate-check-company
            @click="checkCompanyDuplicates"
          >
            Проверить дубли
          </FxButton>
          <FxButton
            size="small"
            :loading="companyCreateBusy"
            :disabled="disabled || listForbidden || companyForbidden || !modelValue.companyName.trim()"
            data-create-company
            @click="createCompanyNow(false)"
          >
            Создать контрагента
          </FxButton>
          <FxButton
            v-if="companyCanRetrySameKey && !companyForbidden"
            size="small"
            type="warning"
            secondary
            :loading="companyCreateBusy"
            :disabled="disabled || listForbidden"
            data-retry-create-company
            @click="createCompanyNow(true)"
          >
            Повторить с тем же ключом
          </FxButton>
        </FxFlex>

        <FxAlert
          v-if="companyError"
          :type="companyConflictActive ? 'warning' : 'error'"
          data-company-error
        >
          <div>{{ companyError }}</div>
          <ul v-if="companyValidationDetails.length > 0" class="fx-client-picker__validation-list" data-company-validation>
            <li v-for="(item, idx) in companyValidationDetails" :key="idx">{{ item }}</li>
          </ul>
          <template v-if="companyConflictActive && companyConflictId" #actions>
            <FxButton
              size="small"
              type="primary"
              secondary
              data-open-company-conflict
              @click="openExistingCompanyConflict"
            >
              Перейти к существующей записи
            </FxButton>
          </template>
        </FxAlert>

        <div
          v-if="companyDupChecked"
          class="fx-client-picker__dups"
          data-duplicate-list-company
        >
          <FxText v-if="companyDuplicates.length === 0" depth="3" class="fx-client-picker__hint">
            Дубли не найдены.
          </FxText>
          <template v-else>
            <FxAlert
              v-if="hasNameOnlyCompanyMatch"
              type="info"
              data-name-only-warning-company
            >
              Совпадение только по названию — автоматическое слияние не выполняется. Проверьте ИНН, телефон или email перед выбором.
            </FxAlert>
            <ul class="fx-dup-list">
            <li
              v-for="(dup, idx) in companyDuplicates"
              :key="dup.entity_id ?? `restricted-${idx}`"
              class="fx-dup-item"
              data-duplicate-item
              :data-duplicate-visibility="dup.visibility"
            >
              <div class="fx-dup-item__main">
                <span class="fx-dup-item__name">
                  {{ dup.visibility === 'visible' ? companyLabelById(dup.entity_id) : 'Скрытый контрагент' }}
                </span>
                <FxTag size="small" type="warning" data-duplicate-score>
                  {{ formatScore(dup.match_score) }}
                </FxTag>
                <FxTag v-if="dup.visibility === 'restricted'" size="small">
                  Ограниченный доступ
                </FxTag>
              </div>
              <div class="fx-dup-item__signals" data-duplicate-signals>
                <FxTag v-for="sig in dup.matched_signals" :key="sig" size="small" :bordered="false">
                  {{ signalLabel(sig) }}
                </FxTag>
                <FxText v-if="dup.owner_department_name" depth="3">
                  Отдел: {{ dup.owner_department_name }}
                </FxText>
              </div>
              <FxButton
                v-if="dup.visibility === 'visible' && dup.entity_id"
                size="tiny"
                secondary
                type="primary"
                :data-use-company-duplicate="dup.entity_id"
                @click="selectCompanyDuplicate(dup)"
              >
                Выбрать
              </FxButton>
            </li>
            </ul>
          </template>
        </div>
      </div>
    </section>
  </div>
</template>

<style scoped lang="scss">
.fx-client-picker {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.fx-client-picker__card {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
  padding: var(--spacing-sm) var(--spacing-md);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.fx-client-picker__card--counterparty {
  border-style: dashed;
  border-color: var(--color-border-strong);
  background: var(--color-bg-elevated);
}

.fx-client-picker__head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: var(--spacing-sm);
  flex-wrap: wrap;
}

.fx-client-picker__title-group {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.fx-client-picker__title {
  display: flex;
  align-items: center;
  gap: var(--spacing-xs);
  color: var(--color-text);
  font-size: 14px;
}

.fx-client-picker__org-note {
  margin: 0;
  font-size: 12px;
  color: var(--color-text-muted);
}

.fx-client-picker__modes {
  display: flex;
  gap: var(--spacing-2xs);
}

.fx-client-picker__body {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.fx-client-picker__grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--spacing-sm);
}

.fx-client-picker__grid--three {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}

.fx-client-picker__dups {
  border-top: 1px solid var(--color-border);
  padding-top: var(--spacing-xs);
}

.fx-client-picker__hint {
  font-size: 12px;
}

.fx-client-picker__validation-list {
  margin: var(--spacing-2xs) 0 0;
  padding-left: 18px;
  font-size: 12px;
}

.fx-dup-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
}

.fx-dup-item {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--spacing-2xs);
  padding: var(--spacing-xs) var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  background: var(--color-bg-page);
}

.fx-dup-item__main {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
}

.fx-dup-item__name {
  font-weight: 600;
  font-size: 13px;
}

.fx-dup-item__signals {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--spacing-2xs);
  font-size: 12px;
}

@media (max-width: 640px) {
  .fx-client-picker__grid,
  .fx-client-picker__grid--three {
    grid-template-columns: 1fr;
  }
}
</style>
