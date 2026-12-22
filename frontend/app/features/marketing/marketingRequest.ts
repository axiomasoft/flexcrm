import { contextSignal, getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'

export type MarketingChannel = 'email' | 'sms' | 'messenger' | 'voice'
export type CampaignState =
  | 'draft'
  | 'ready'
  | 'running'
  | 'paused'
  | 'completed'
  | 'cancelled'
  | 'archived'
export type CampaignScheduleMode = 'now' | 'scheduled' | 'manual'
export type CampaignWizardStep = 'channel' | 'audience' | 'email' | 'schedule' | 'review'
export type SegmentMode = 'rules' | 'static'
export type SegmentOperator = 'eq' | 'neq' | 'in' | 'gte' | 'lte' | 'exists'
export type SegmentLogic = 'AND' | 'OR'

export const ALLOWED_SEGMENT_FIELDS = [
  'contact.owner_id',
  'contact.source_id',
  'contact.has_email',
  'contact.has_phone',
  'contact.created_at',
  'deal.owner_id',
  'deal.stage_id',
  'deal.amount_minor',
  'lead.owner_id',
  'lead.source_id',
] as const

export type AllowedSegmentField = (typeof ALLOWED_SEGMENT_FIELDS)[number]

export const SEGMENT_FIELD_LABELS: Record<AllowedSegmentField, string> = {
  'contact.owner_id': 'Ответственный за контакт',
  'contact.source_id': 'Источник контакта',
  'contact.has_email': 'Есть email',
  'contact.has_phone': 'Есть телефон',
  'contact.created_at': 'Дата создания контакта',
  'deal.owner_id': 'Ответственный за сделку',
  'deal.stage_id': 'Стадия сделки',
  'deal.amount_minor': 'Сумма сделки (в минимальных ед.)',
  'lead.owner_id': 'Ответственный за лид',
  'lead.source_id': 'Источник лида',
}

export const SEGMENT_OPERATORS: readonly SegmentOperator[] = [
  'eq',
  'neq',
  'in',
  'gte',
  'lte',
  'exists',
]

export const SEGMENT_OPERATOR_LABELS: Record<SegmentOperator, string> = {
  eq: 'равно',
  neq: 'не равно',
  in: 'в списке',
  gte: 'не меньше',
  lte: 'не больше',
  exists: 'заполнено',
}

export const MARKETING_CHANNEL_LABELS: Record<MarketingChannel, string> = {
  email: 'Email',
  sms: 'SMS',
  messenger: 'Мессенджер',
  voice: 'Голос',
}

export const DEFERRED_MARKETING_CHANNELS: readonly MarketingChannel[] = ['sms']

export const CAMPAIGN_STATE_LABELS: Record<CampaignState, string> = {
  draft: 'Черновик',
  ready: 'Готова к проверке',
  running: 'В процессе (имитатор)',
  paused: 'На паузе',
  completed: 'Завершена',
  cancelled: 'Отменена',
  archived: 'В архиве',
}

export const CAMPAIGN_SCHEDULE_MODE_LABELS: Record<CampaignScheduleMode, string> = {
  now: 'Начать сейчас',
  scheduled: 'Запланировать',
  manual: 'Запустить позже вручную',
}

export const CAMPAIGN_TIMEZONES: readonly string[] = [
  'Europe/Moscow',
  'UTC',
  'Europe/Samara',
  'Asia/Yekaterinburg',
  'Asia/Novosibirsk',
  'Asia/Vladivostok',
]

export const DEFAULT_CAMPAIGN_DAILY_QUOTA = 10000
export const DEFAULT_FREQUENCY_LIMIT_PER_DAY = 1
export const UNSUBSCRIBE_TOKEN = '{{unsubscribe_url}}'

export interface CampaignRecord {
  id: string
  name: string
  segmentId: string
  segmentVersion: number
  ownerId: string
  listId: string
  channel: MarketingChannel
  purpose: string
  templateRevisionId: string | null
  scheduledAt: string | null
  state: CampaignState
  version: number
  createdAt: string
  updatedAt: string
}

export interface CampaignTestPreviewResponse {
  mode: string
  campaignId: string
  channel: string
  templateRevisionId: string
  fixtureId: string
  liveTransportBlocked: boolean
  previewBody: string
  unsubscribeIncluded: boolean
  smsParts?: number
  smsLiveBlocked?: boolean
}

export interface CampaignRecipientPreviewStats {
  eligibleCount: number
  duplicateCount: number
  excludedCount: number
  revokedCount: number
  suppressedCount: number
  missingChannelCount: number
  noConsentCount: number
}

export interface RenderedTemplatePreview {
  text: string
  detectedVariables: string[]
  missingVariables: string[]
  hasUnsubscribe: boolean
}

export const MAX_RULE_DEPTH = 5
export const MAX_RULE_CONDITIONS = 50
export const MAX_STATIC_CONTACTS = 500
export const PURPOSE_PATTERN = /^[a-z][a-z0-9_.-]{1,63}$/
export const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i

export interface SegmentCondition {
  field: string
  op: SegmentOperator
  value: string | number | boolean | string[]
}

export interface SegmentRuleGroup {
  logic: SegmentLogic
  conditions: Array<SegmentCondition | SegmentRuleGroup>
}

export interface SegmentRecord {
  id: string
  name: string
  ownerId: string
  mode: SegmentMode
  rule: SegmentRuleGroup | null
  version: number
  createdAt: string
  memberCount?: number | null
}

export interface EvaluationSummary {
  totalCandidates: number
  eligibleCount: number
  duplicateCount: number
  excludedCount: number
}

export interface EvaluationEligibleItem {
  recipientId: string
  destinationHash: string
}

export interface EvaluationDuplicateItem {
  recipientId: string
  reason: string
  duplicateOf: string
}

export interface EvaluationExcludedItem {
  recipientId: string
  reason: string
  detail: string
}

export interface SegmentEvaluationResult {
  segmentId: string
  version: number
  channel: MarketingChannel
  purpose: string
  listId: string
  summary: EvaluationSummary
  eligible: EvaluationEligibleItem[]
  duplicates: EvaluationDuplicateItem[]
  excluded: EvaluationExcludedItem[]
  previewDigest: string
  nextCursor: string | null
}

export interface SegmentCandidateInput {
  recipientId: string
  destinationKeyHex: string | null
  suppressionReason: string | null
  hasActiveConsent: boolean
  latestEvidenceAction: 'grant' | 'revoke' | null
}

export interface SegmentOverlapComparison {
  segmentAId: string
  segmentBId: string
  uniqueTotal: number
  intersectionCount: number
  onlyACount: number
  onlyBCount: number
  eligibleCount: number
  excludedRevokedOrMissingCount: number
}

export interface RuleValidationResult {
  valid: boolean
  conditionCount: number
  forbiddenFields: string[]
  error: string | null
}

export interface ParsedStaticContacts {
  validIds: string[]
  invalidTokens: string[]
  duplicateCount: number
  exceedsLimit: boolean
}

export interface MarketingHttpError extends Error {
  status: number
  errorCode?: string
  problem?: Record<string, unknown>
  unavailable?: boolean
}

export interface MarketingFetchOptions {
  method?: 'GET' | 'POST' | 'PATCH' | 'DELETE'
  query?: Record<string, string | number | undefined>
  body?: unknown
  idempotencyKey?: string
  signal?: AbortSignal
  fallbackError: string
}

export function isSegmentRuleGroup(
  node: SegmentCondition | SegmentRuleGroup,
): node is SegmentRuleGroup {
  return typeof node === 'object' && node !== null && 'logic' in node && Array.isArray(node.conditions)
}

export function isAllowedSegmentField(field: string): field is AllowedSegmentField {
  return (ALLOWED_SEGMENT_FIELDS as readonly string[]).includes(field)
}

export function isValidUuid(value: string): boolean {
  return UUID_PATTERN.test(value.trim())
}

export function isValidPurpose(value: string): boolean {
  return PURPOSE_PATTERN.test(value.trim())
}

export function buildChannelLabel(channel: string): string {
  if (channel in MARKETING_CHANNEL_LABELS) {
    return MARKETING_CHANNEL_LABELS[channel as MarketingChannel]
  }
  return channel
}

export function buildConsentActionLabel(action: string): string {
  if (action === 'grant') return 'Выдано'
  if (action === 'revoke') return 'Отозвано'
  return action
}

export function buildExclusionReasonLabel(reason: string, detail?: string): string {
  if (reason === 'missing_channel') {
    return 'Нет канала связи'
  }
  if (reason === 'suppressed') {
    if (detail === 'unsubscribe') return 'Подавлен: отписка'
    if (detail === 'complaint') return 'Подавлен: жалоба (только ручное снятие)'
    if (detail === 'hard_bounce') return 'Подавлен: недоставка адреса (только ручное снятие)'
    return detail ? `Подавлен: ${detail}` : 'Подавлен'
  }
  if (reason === 'no_consent_basis' || reason === 'no_consent_evidence') {
    return 'Нет действующего согласия'
  }
  if (reason === 'consent_revoked') {
    return 'Согласие отозвано'
  }
  if (reason === 'duplicate_destination') {
    return 'Дубль адреса'
  }
  return detail ? `${reason}: ${detail}` : reason
}

export function validateSegmentRuleTree(rule: SegmentRuleGroup | null | undefined): RuleValidationResult {
  if (!rule || !isSegmentRuleGroup(rule)) {
    return {
      valid: false,
      conditionCount: 0,
      forbiddenFields: [],
      error: 'Укажите хотя бы одну группу правил.',
    }
  }

  let conditionCount = 0
  const forbiddenFields: string[] = []
  let error: string | null = null

  function walk(node: SegmentCondition | SegmentRuleGroup, depth: number): void {
    if (depth > MAX_RULE_DEPTH) {
      error ??= `Глубина вложенности правил не должна превышать ${MAX_RULE_DEPTH}.`
      return
    }
    if (isSegmentRuleGroup(node)) {
      const logic = String(node.logic).toUpperCase()
      if (logic !== 'AND' && logic !== 'OR') {
        error ??= 'Логика группы должна быть И (AND) или ИЛИ (OR).'
        return
      }
      if (node.conditions.length === 0) {
        error ??= 'Группа правил должна содержать хотя бы одно условие.'
        return
      }
      for (const child of node.conditions) {
        walk(child, depth + 1)
      }
      return
    }

    conditionCount += 1
    if (conditionCount > MAX_RULE_CONDITIONS) {
      error ??= `Количество условий не должно превышать ${MAX_RULE_CONDITIONS}.`
    }

    const field = String(node.field ?? '').trim()
    if (!isAllowedSegmentField(field)) {
      if (!forbiddenFields.includes(field || '(пусто)')) {
        forbiddenFields.push(field || '(пусто)')
      }
      error ??= `Поле «${field || '(пусто)'}» недоступно для фильтрации (fail-closed).`
    }

    if (!SEGMENT_OPERATORS.includes(node.op)) {
      error ??= `Неподдерживаемый оператор «${String(node.op)}».`
    }
  }

  walk(rule, 1)

  return {
    valid: error === null && forbiddenFields.length === 0,
    conditionCount,
    forbiddenFields,
    error,
  }
}

export function parseStaticContactIds(raw: string): ParsedStaticContacts {
  const tokens = raw
    .split(/[\s,;]+/)
    .map((t) => t.trim())
    .filter((t) => t.length > 0)

  const seen = new Set<string>()
  const validIds: string[] = []
  const invalidTokens: string[] = []
  let duplicateCount = 0

  for (const token of tokens) {
    if (!isValidUuid(token)) {
      invalidTokens.push(token)
      continue
    }
    const normalized = token.toLowerCase()
    if (seen.has(normalized)) {
      duplicateCount += 1
      continue
    }
    seen.add(normalized)
    validIds.push(normalized)
  }

  return {
    validIds,
    invalidTokens,
    duplicateCount,
    exceedsLimit: validIds.length > MAX_STATIC_CONTACTS,
  }
}

/**
 * Deterministic client-side eligibility calculation matching EvaluateSegmentAction rules.
 * Used for checking provided candidate records (never to fabricate reach when API is offline).
 */
export function evaluateSegmentCandidates(
  candidates: readonly SegmentCandidateInput[],
  channel: MarketingChannel,
): {
  summary: EvaluationSummary
  eligible: EvaluationEligibleItem[]
  duplicates: EvaluationDuplicateItem[]
  excluded: EvaluationExcludedItem[]
} {
  const seenDestinations = new Map<string, string>()
  const eligible: EvaluationEligibleItem[] = []
  const duplicates: EvaluationDuplicateItem[] = []
  const excluded: EvaluationExcludedItem[] = []

  for (const candidate of candidates) {
    const recipientId = candidate.recipientId.toLowerCase()
    const destKey = typeof candidate.destinationKeyHex === 'string'
      ? candidate.destinationKeyHex.trim().toLowerCase()
      : ''

    if (!destKey) {
      excluded.push({
        recipientId,
        reason: 'missing_channel',
        detail: `У контакта отсутствует адрес для канала «${buildChannelLabel(channel)}».`,
      })
      continue
    }

    const existingOwner = seenDestinations.get(destKey)
    if (existingOwner !== undefined) {
      duplicates.push({
        recipientId,
        reason: 'duplicate_destination',
        duplicateOf: existingOwner,
      })
      continue
    }
    seenDestinations.set(destKey, recipientId)

    if (candidate.suppressionReason !== null && candidate.suppressionReason !== '') {
      excluded.push({
        recipientId,
        reason: 'suppressed',
        detail: candidate.suppressionReason,
      })
      continue
    }

    if (candidate.hasActiveConsent !== true || candidate.latestEvidenceAction !== 'grant') {
      excluded.push({
        recipientId,
        reason: candidate.latestEvidenceAction === 'revoke' ? 'consent_revoked' : 'no_consent_basis',
        detail:
          candidate.latestEvidenceAction === 'revoke'
            ? 'Согласие отозвано.'
            : 'Требуется действующее согласие и доказательство по каналу и цели.',
      })
      continue
    }

    eligible.push({
      recipientId,
      destinationHash: destKey.slice(0, 16),
    })
  }

  return {
    summary: {
      totalCandidates: candidates.length,
      eligibleCount: eligible.length,
      duplicateCount: duplicates.length,
      excludedCount: excluded.length,
    },
    eligible,
    duplicates,
    excluded,
  }
}

/**
 * Compares two evaluated segment results without double-counting duplicates
 * and without counting revoked/excluded recipients as eligible.
 */
export function compareEvaluatedSegments(
  segmentA: SegmentEvaluationResult,
  segmentB: SegmentEvaluationResult,
): SegmentOverlapComparison {
  const aAll = new Set<string>([
    ...segmentA.eligible.map((i) => i.recipientId.toLowerCase()),
    ...segmentA.excluded.map((i) => i.recipientId.toLowerCase()),
  ])
  const bAll = new Set<string>([
    ...segmentB.eligible.map((i) => i.recipientId.toLowerCase()),
    ...segmentB.excluded.map((i) => i.recipientId.toLowerCase()),
  ])

  const eligibleSet = new Set<string>()
  const excludedSet = new Set<string>()
  for (const item of [...segmentA.excluded, ...segmentB.excluded]) {
    excludedSet.add(item.recipientId.toLowerCase())
  }
  for (const item of [...segmentA.eligible, ...segmentB.eligible]) {
    const id = item.recipientId.toLowerCase()
    if (!excludedSet.has(id)) {
      eligibleSet.add(id)
    }
  }

  let intersectionCount = 0
  let onlyACount = 0
  for (const id of aAll) {
    if (bAll.has(id)) intersectionCount += 1
    else onlyACount += 1
  }
  let onlyBCount = 0
  for (const id of bAll) {
    if (!aAll.has(id)) onlyBCount += 1
  }

  return {
    segmentAId: segmentA.segmentId,
    segmentBId: segmentB.segmentId,
    uniqueTotal: aAll.size + onlyBCount,
    intersectionCount,
    onlyACount,
    onlyBCount,
    eligibleCount: eligibleSet.size,
    excludedRevokedOrMissingCount: excludedSet.size,
  }
}

export function isMarketingApiConfigured(): boolean {
  const config = getRuntimeConfigSnapshot()
  return config.apiMode === 'live'
}

export function createIdempotencyKey(prefix = 'mkt'): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  return `${prefix}-${Date.now()}-${Math.random().toString(16).slice(2)}`
}

export function readXsrfCookie(): string | null {
  if (typeof document === 'undefined') return null
  const prefix = `${encodeURIComponent('XSRF-TOKEN')}=`
  for (const part of document.cookie.split(';')) {
    const trimmed = part.trim()
    if (trimmed.startsWith(prefix)) {
      return decodeURIComponent(trimmed.slice(prefix.length))
    }
  }
  return null
}

export function buildMarketingContextHeaders(
  session: ReturnType<typeof useSessionStore>,
  extra: Record<string, string> = {},
): Record<string, string> {
  const ctx = session.contextHeaders
  const headers: Record<string, string> = {
    Accept: 'application/json',
    ...extra,
  }
  if (ctx.companyId) headers['FlexCrm-Company-Id'] = ctx.companyId
  if (ctx.activeRoleId) headers['FlexCrm-Active-Role'] = ctx.activeRoleId
  return headers
}

export function combineMarketingSignals(
  session: ReturnType<typeof useSessionStore>,
  local?: AbortSignal,
): AbortSignal {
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

export function isAbortError(err: unknown, localSignal?: AbortSignal): boolean {
  if (localSignal?.aborted) return true
  if (!err || typeof err !== 'object') return false
  const name = 'name' in err ? String((err as { name?: unknown }).name) : ''
  return name === 'AbortError' || name === 'CanceledError'
}

export function extractHttpStatus(err: unknown): number | null {
  if (!err || typeof err !== 'object') return null
  if ('status' in err && typeof (err as { status?: unknown }).status === 'number') {
    return (err as { status: number }).status
  }
  return null
}

export function isMarketingApiUnavailableError(err: unknown): boolean {
  if (!err || typeof err !== 'object') return false
  if ('unavailable' in err && (err as { unavailable?: unknown }).unavailable === true) return true
  const status = extractHttpStatus(err)
  if (status === 404 || status === 501 || status === 502 || status === 503) return true
  return err instanceof TypeError
}

export function createMarketingHttpError(
  status: number,
  message: string,
  opts?: { errorCode?: string; problem?: Record<string, unknown>; unavailable?: boolean },
): MarketingHttpError {
  return Object.assign(new Error(message), {
    status,
    errorCode: opts?.errorCode,
    problem: opts?.problem,
    unavailable: opts?.unavailable ?? false,
  })
}

async function parseProblemError(
  res: Response,
  fallback: string,
): Promise<{ message: string; errorCode?: string; problem?: Record<string, unknown>; unavailable: boolean }> {
  let problem: Record<string, unknown> | undefined
  let errorCode: string | undefined
  try {
    const body = (await res.json()) as unknown
    if (body && typeof body === 'object' && !Array.isArray(body)) {
      problem = body as Record<string, unknown>
      if (typeof problem.error_code === 'string' && problem.error_code.trim()) {
        errorCode = problem.error_code.trim()
      }
      if (typeof problem.detail === 'string' && problem.detail.trim()) {
        return {
          message: problem.detail.trim(),
          errorCode,
          problem,
          unavailable: res.status === 501 || res.status === 502 || res.status === 503,
        }
      }
      if (typeof problem.message === 'string' && problem.message.trim()) {
        return {
          message: problem.message.trim(),
          errorCode,
          problem,
          unavailable: res.status === 501 || res.status === 502 || res.status === 503,
        }
      }
      if (typeof problem.title === 'string' && problem.title.trim()) {
        return {
          message: problem.title.trim(),
          errorCode,
          problem,
          unavailable: res.status === 501 || res.status === 502 || res.status === 503,
        }
      }
    }
  } catch {
    // Non-JSON response; fall back to status-based Russian message.
  }

  if (res.status === 401) {
    return { message: 'Сессия истекла. Выполните вход снова.', errorCode, problem, unavailable: false }
  }
  if (res.status === 403) {
    return {
      message: 'Недостаточно прав для работы с сегментами и согласиями в текущей роли.',
      errorCode,
      problem,
      unavailable: false,
    }
  }
  if (res.status === 404) {
    return {
      message: 'Эндпоинт маркетинга не найден или объект недоступен.',
      errorCode,
      problem,
      unavailable: errorCode !== 'segment_not_found',
    }
  }
  if (res.status === 409) {
    return {
      message: 'Конфликт версии сегмента или блокировка подавления. Обновите данные.',
      errorCode,
      problem,
      unavailable: false,
    }
  }
  if (res.status === 422) {
    return {
      message: 'Проверьте корректность условий сегмента, канала, цели и идентификаторов.',
      errorCode,
      problem,
      unavailable: false,
    }
  }
  if (res.status === 501 || res.status === 502 || res.status === 503) {
    return {
      message: 'Сервис маркетинга временно недоступен или не подключён.',
      errorCode,
      problem,
      unavailable: true,
    }
  }
  return { message: fallback, errorCode, problem, unavailable: false }
}

export async function marketingApiFetch<T = Record<string, unknown>>(
  session: ReturnType<typeof useSessionStore>,
  path: string,
  options: MarketingFetchOptions,
): Promise<T> {
  if (!isMarketingApiConfigured()) {
    throw createMarketingHttpError(
      503,
      'Сервис маркетинга не подключён: реальный расчёт охвата и отправка недоступны.',
      { errorCode: 'marketing_api_disconnected', unavailable: true },
    )
  }

  const method = options.method ?? 'GET'
  const params = new URLSearchParams()
  if (options.query) {
    for (const [key, value] of Object.entries(options.query)) {
      if (value !== undefined && value !== '') {
        params.set(key, String(value))
      }
    }
  }

  const baseUrl = getRuntimeConfigSnapshot().apiBaseUrl.replace(/\/+$/, '')
  const qs = params.toString()
  const url = `${baseUrl}${path}${qs ? `?${qs}` : ''}`

  const extra: Record<string, string> = {}
  if (options.body !== undefined) extra['Content-Type'] = 'application/json'
  if (options.idempotencyKey) extra['Idempotency-Key'] = options.idempotencyKey
  if (method !== 'GET') {
    const xsrf = readXsrfCookie()
    if (xsrf) extra['X-XSRF-TOKEN'] = xsrf
  }

  let res: Response
  try {
    res = await fetch(url, {
      method,
      credentials: 'include',
      cache: 'no-store',
      redirect: 'error',
      headers: buildMarketingContextHeaders(session, extra),
      signal: combineMarketingSignals(session, options.signal),
      body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
    })
  } catch (err) {
    if (isAbortError(err, options.signal)) {
      throw err
    }
    throw createMarketingHttpError(
      503,
      'Не удалось связаться с сервисом маркетинга. Проверьте подключение API.',
      { errorCode: 'marketing_api_unreachable', unavailable: true },
    )
  }

  if (!res.ok) {
    const parsed = await parseProblemError(res, options.fallbackError)
    throw createMarketingHttpError(res.status, parsed.message, {
      errorCode: parsed.errorCode,
      problem: parsed.problem,
      unavailable: parsed.unavailable,
    })
  }

  if (res.status === 204) {
    return null as T
  }
  return (await res.json()) as T
}

export function isChannelDeferred(channel: MarketingChannel): boolean {
  return DEFERRED_MARKETING_CHANNELS.includes(channel)
}

export function buildCampaignStateLabel(state: string): string {
  if (state in CAMPAIGN_STATE_LABELS) {
    return CAMPAIGN_STATE_LABELS[state as CampaignState]
  }
  return state
}

const TEMPLATE_VAR_REGEX = /\{\{\s*([a-z][a-z0-9_]{0,31})\s*\}\}/gi

export function extractTemplateVariables(text: string): string[] {
  const seen = new Set<string>()
  const result: string[] = []
  for (const match of text.matchAll(TEMPLATE_VAR_REGEX)) {
    const key = (match[1] ?? '').toLowerCase()
    if (!key || key === 'unsubscribe_url' || seen.has(key)) continue
    seen.add(key)
    result.push(key)
  }
  return result
}

export function hasUnsubscribeMarker(body: string): boolean {
  return /\{\{\s*unsubscribe_url\s*\}\}/i.test(body)
}

function stripUnsafeTags(value: string): string {
  return value.replace(/<[^>]*>/g, '').trim()
}

export function renderTemplatePreview(
  template: string,
  variables: Record<string, string>,
  unsubscribeUrl = 'https://unsubscribe.example.test/demo-token',
): RenderedTemplatePreview {
  const detectedVariables = extractTemplateVariables(template)
  const missingVariables: string[] = []

  for (const key of detectedVariables) {
    const raw = variables[key] ?? ''
    if (stripUnsafeTags(raw).length === 0) {
      missingVariables.push(key)
    }
  }

  const text = template.replace(TEMPLATE_VAR_REGEX, (_full, rawKey: string) => {
    const key = rawKey.toLowerCase()
    if (key === 'unsubscribe_url') {
      return unsubscribeUrl
    }
    const safeVal = stripUnsafeTags(variables[key] ?? '')
    return safeVal.length > 0 ? safeVal : `{{${key}}}`
  })

  return {
    text,
    detectedVariables,
    missingVariables,
    hasUnsubscribe: hasUnsubscribeMarker(template),
  }
}

export function computeCampaignRecipientStats(
  evaluation: SegmentEvaluationResult | null,
): CampaignRecipientPreviewStats {
  if (!evaluation) {
    return {
      eligibleCount: 0,
      duplicateCount: 0,
      excludedCount: 0,
      revokedCount: 0,
      suppressedCount: 0,
      missingChannelCount: 0,
      noConsentCount: 0,
    }
  }

  let revokedCount = 0
  let suppressedCount = 0
  let missingChannelCount = 0
  let noConsentCount = 0

  for (const item of evaluation.excluded) {
    if (item.reason === 'consent_revoked') revokedCount += 1
    else if (item.reason === 'suppressed') suppressedCount += 1
    else if (item.reason === 'missing_channel') missingChannelCount += 1
    else if (item.reason === 'no_consent_basis' || item.reason === 'no_consent_evidence') {
      noConsentCount += 1
    }
  }

  return {
    eligibleCount: evaluation.summary.eligibleCount,
    duplicateCount: evaluation.summary.duplicateCount,
    excludedCount: evaluation.summary.excludedCount,
    revokedCount,
    suppressedCount,
    missingChannelCount,
    noConsentCount,
  }
}

export type CampaignDeliveryState =
  | 'pending'
  | 'excluded'
  | 'accepted'
  | 'confirmed'
  | 'failed'
  | 'uncertain'

export const DELIVERY_STATE_ORDER: readonly CampaignDeliveryState[] = [
  'pending',
  'excluded',
  'accepted',
  'confirmed',
  'failed',
  'uncertain',
]

export const DELIVERY_STATE_LABELS: Record<CampaignDeliveryState, string> = {
  pending: 'В очереди',
  excluded: 'Исключено',
  accepted: 'Принято провайдером',
  confirmed: 'Доставлено',
  failed: 'Ошибка доставки',
  uncertain: 'Неизвестный исход',
}

export const DEFAULT_ATTRIBUTION_WINDOW_DAYS = 30

export interface CampaignAttributionDiagnostic {
  code: string
  dealId?: string
  selectedSourceRequestId?: string
  leadSourceRequestId?: string
  message?: string
}

export interface CampaignReportFilters {
  from: string
  until: string
  channel: 'all' | MarketingChannel
  windowDays: number
}

export interface DeliveryReconciliation {
  deliveryRowCount: number
  deliverySummaryTotal: number
  deliveryMatchesSummary: boolean
  isDeliveryPaginated: boolean
  attributionRowCount: number
  attributionRequests: number
  attributionWonDealsSum: number
  attributionDeals: number
  attributionMatchesRequests: boolean
  attributionMatchesDeals: boolean
  isAttributionPaginated: boolean
  uniqueExceedsClicks: boolean
  hasMismatch: boolean
  warnings: string[]
}

const DELIVERY_REASON_LABELS: Record<string, string> = {
  consent_revoked: 'Согласие отозвано перед отправкой',
  no_consent_basis: 'Нет действующего согласия по каналу и цели',
  no_consent_evidence: 'Отсутствует доказательство согласия',
  suppressed: 'Адрес подавлен (отписка, жалоба или недоставка)',
  unsubscribe: 'Подавлено: отписка получателя',
  complaint: 'Подавлено: жалоба получателя',
  hard_bounce: 'Подавлено: адрес не существует (hard bounce)',
  soft_bounce: 'Временный отказ почтового сервера (soft bounce)',
  missing_channel: 'У получателя отсутствует адрес для канала',
  duplicate_destination: 'Исключён как дубль адреса',
  quota_exceeded: 'Удержано: превышена дневная квота',
  frequency_limit: 'Удержано: превышен лимит частоты отправок',
  window_closed: 'Удержано: вне временного окна отправки',
  provider_timeout: 'Нет ответа провайдера — требуется сверка',
  provider_unknown: 'Неопределённый ответ провайдера — требуется сверка',
  provider_rejected: 'Провайдер отклонил отправку',
  invalid_destination: 'Некорректный адрес получателя',
  smtp_error: 'Ошибка SMTP при доставке',
  cancelled: 'Отменено до отправки',
  live_transport_blocked: 'Реальная отправка отключена (демо-режим)',
}

export function buildDeliveryStateLabel(state: string): string {
  if (state in DELIVERY_STATE_LABELS) {
    return DELIVERY_STATE_LABELS[state as CampaignDeliveryState]
  }
  return state
}

export function buildDeliveryReasonLabel(reason: string | null | undefined): string {
  if (!reason || !reason.trim()) return '—'
  const normalized = reason.trim()
  const lower = normalized.toLowerCase()
  if (lower in DELIVERY_REASON_LABELS) {
    return DELIVERY_REASON_LABELS[lower]!
  }
  if (lower.startsWith('suppressed:')) {
    const detail = lower.slice('suppressed:'.length).trim()
    return buildExclusionReasonLabel('suppressed', detail)
  }
  return normalized
}

export function buildDiagnosticLabel(diag: CampaignAttributionDiagnostic): string {
  if (diag.code === 'deal_source_divergence') {
    const deal = diag.dealId ? ` ${diag.dealId}` : ''
    return `Расхождение источника сделки${deal}: приоритет отдан прямой заявке (${diag.selectedSourceRequestId ?? '—'}) вместо заявки из лида (${diag.leadSourceRequestId ?? '—'}).`
  }
  return diag.message || diag.code
}

export function computeDeliverySummaryFromItems(
  items: ReadonlyArray<{ state: string }>,
): Record<CampaignDeliveryState, number> {
  const counts: Record<CampaignDeliveryState, number> = {
    pending: 0,
    excluded: 0,
    accepted: 0,
    confirmed: 0,
    failed: 0,
    uncertain: 0,
  }
  for (const item of items) {
    if (item.state in counts) {
      counts[item.state as CampaignDeliveryState] += 1
    }
  }
  return counts
}

export function computeStageConversionLabel(
  numerator: number,
  denominator: number | null | undefined,
): string {
  if (denominator === null || denominator === undefined || !Number.isFinite(denominator) || denominator <= 0) {
    return 'нет данных'
  }
  if (!Number.isFinite(numerator) || numerator < 0) {
    return 'нет данных'
  }
  const pct = (numerator / denominator) * 100
  return `${pct.toFixed(1)}%`
}

export function formatCurrencyAmounts(amounts?: Record<string, number> | null): string {
  if (amounts === undefined || amounts === null) {
    return 'нет данных'
  }
  const entries = Object.entries(amounts)
  if (entries.length === 0) {
    return '0'
  }
  return entries
    .map(([currency, minor]) => {
      if (!Number.isFinite(minor)) return `нет данных ${currency}`
      const rounded = BigInt(Math.trunc(minor))
      const negative = rounded < 0n
      const abs = negative ? -rounded : rounded
      const whole = abs / 100n
      const frac = String(abs % 100n).padStart(2, '0')
      return `${negative ? '-' : ''}${whole}.${frac} ${currency}`
    })
    .join(', ')
}

export function extractReportReconciliation(params: {
  items: ReadonlyArray<{ state: string }>
  summary: Record<string, number>
  isDeliveryPaginated?: boolean
  attribution?: {
    clicks: number
    uniqueRecipients: number
    requests: number
    deals: number
    items: ReadonlyArray<{ wonDeals: number }>
  } | null
  isAttributionPaginated?: boolean
}): DeliveryReconciliation {
  const isDeliveryPaginated = Boolean(params.isDeliveryPaginated)
  const isAttributionPaginated = Boolean(params.isAttributionPaginated)
  const warnings: string[] = []

  const deliveryRowCount = params.items.length
  const deliverySummaryTotal = Object.values(params.summary).reduce(
    (acc, val) => acc + (Number.isFinite(val) ? Number(val) : 0),
    0,
  )

  const perStateFromRows = computeDeliverySummaryFromItems(params.items)
  let stateMismatch = false
  if (!isDeliveryPaginated) {
    for (const key of DELIVERY_STATE_ORDER) {
      const expected = Number.isFinite(params.summary[key]) ? Number(params.summary[key]) : 0
      if (perStateFromRows[key] !== expected) {
        stateMismatch = true
        break
      }
    }
  }

  const deliveryMatchesSummary = isDeliveryPaginated
    ? deliveryRowCount <= deliverySummaryTotal
    : deliveryRowCount === deliverySummaryTotal && !stateMismatch

  if (!deliveryMatchesSummary) {
    warnings.push(
      isDeliveryPaginated
        ? `Загружено строк (${deliveryRowCount}) больше, чем указано в сводке (${deliverySummaryTotal}).`
        : `Расхождение в доставках: строк в таблице ${deliveryRowCount}, сумма по сводке ${deliverySummaryTotal}.`,
    )
  }

  let attributionRowCount = 0
  let attributionRequests = 0
  let attributionWonDealsSum = 0
  let attributionDeals = 0
  let attributionMatchesRequests = true
  let attributionMatchesDeals = true
  let uniqueExceedsClicks = false

  if (params.attribution) {
    attributionRowCount = params.attribution.items.length
    attributionRequests = params.attribution.requests
    attributionDeals = params.attribution.deals
    attributionWonDealsSum = params.attribution.items.reduce(
      (acc, item) => acc + (Number.isFinite(item.wonDeals) ? Number(item.wonDeals) : 0),
      0,
    )

    if (params.attribution.uniqueRecipients > params.attribution.clicks) {
      uniqueExceedsClicks = true
      warnings.push(
        `Аномалия кликов: уникальных получателей (${params.attribution.uniqueRecipients}) больше, чем подтверждённых кликов (${params.attribution.clicks}).`,
      )
    }

    attributionMatchesRequests = isAttributionPaginated
      ? attributionRowCount <= attributionRequests
      : attributionRowCount === attributionRequests
    if (!attributionMatchesRequests) {
      warnings.push(
        `Расхождение по заявкам: строк в таблице ${attributionRowCount}, в воронке ${attributionRequests}.`,
      )
    }

    attributionMatchesDeals = isAttributionPaginated
      ? attributionWonDealsSum <= attributionDeals
      : attributionWonDealsSum === attributionDeals
    if (!attributionMatchesDeals) {
      warnings.push(
        `Расхождение по выигранным сделкам: сумма по строкам ${attributionWonDealsSum}, в воронке ${attributionDeals}.`,
      )
    }
  }

  return {
    deliveryRowCount,
    deliverySummaryTotal,
    deliveryMatchesSummary,
    isDeliveryPaginated,
    attributionRowCount,
    attributionRequests,
    attributionWonDealsSum,
    attributionDeals,
    attributionMatchesRequests,
    attributionMatchesDeals,
    isAttributionPaginated,
    uniqueExceedsClicks,
    hasMismatch: warnings.length > 0,
    warnings,
  }
}
