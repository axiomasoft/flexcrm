import { contextSignal, getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'

export const SIGNING_API_PREFIX = '/api/v1/processes/signing'
export const SIGNING_VAULT_UI_PATH = '/work/vault'
export const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i

export type SigningEnvelopeState =
  | 'draft'
  | 'ready'
  | 'pending'
  | 'complete'
  | 'refused'
  | 'expired'
  | 'cancelled'

export type SigningPartyState = 'waiting' | 'ready' | 'confirmed' | 'refused' | 'expired'

export type SigningRegistryViewMode = 'list' | 'board'
export type SigningRegistryScope = 'own' | 'department' | 'all'
export type SigningRegistrationFilter = 'registered' | 'unregistered'

export interface SigningHttpError extends Error {
  status: number
  errorCode?: string
  problem?: Record<string, unknown>
  unavailable?: boolean
}

export interface SigningRegistryItem {
  id: string
  subjectType: string
  subjectId: string
  state: string
  legalEntityRef: string
  registrationScopeId: string | null
  series: string | null
  year: number | null
  registrationNumber: number | null
  registeredAt: string | null
  version: number
  createdAt: string
}

export interface SigningRegistryPage {
  items: SigningRegistryItem[]
  nextCursor: string | null
  count: number
}

export interface SigningEnvelopePartyPayload {
  partyId: string
  ordinal: number
  identityRef: string
  authorityRef: string
  required: boolean
  state: SigningPartyState
  name?: string
  isTestParticipant?: boolean
  latestAttemptId?: string | null
  latestAttemptState?: string | null
}

export interface SigningEnvelopeDetail {
  envelopeRef: string
  state: string
  version: number
  legalEntityRef: string
  subjectRef: { kind: string; id: string }
  sourceRef: { nodeId: string; revisionKind: string; revisionId: string }
  parties: SigningEnvelopePartyPayload[]
  allowedActions: string[]
  documentTitle?: string
  counterpartyName?: string
  legalEntityName?: string
  revisionLabel?: string | null
  revisionDigest?: string | null
  revisionChanged?: boolean
  processDueAt?: string | null
  refusalReason?: string | null
  vaultDeepLink?: string | null
  isDemo?: boolean
}

export interface StartSigningAttemptPayload {
  partyId: string
  expectedVersion: number
  profileRef: string
  profileVersion: number
  confirmed: boolean
  processDueAt?: string
  providerExpiresAt?: string
}

export interface StartSigningAttemptResponse {
  attemptRef: string
  operationId: string
  state: string
  environment: string
  statusUrl: string
}

export interface ReconcileOrCancelAttemptResponse {
  attemptRef: string
  operationId: string
  state: string
  statusUrl: string
}

export const ENVELOPE_STATE_LABELS: Record<string, string> = {
  draft: 'Черновик',
  ready: 'Готов к отправке',
  pending: 'На подписании',
  complete: 'Подписано',
  refused: 'Отказ',
  expired: 'Истекло',
  cancelled: 'Отменено',
}

export const PARTY_STATE_LABELS: Record<string, string> = {
  waiting: 'Ожидает очереди',
  ready: 'Готов к подписанию',
  confirmed: 'Подтверждено',
  refused: 'Отказ',
  expired: 'Истёк срок',
}

export const ATTEMPT_STATE_LABELS: Record<string, string> = {
  intent: 'Подготовка попытки',
  queued: 'В очереди имитатора',
  sent: 'Отправлено (имитатор)',
  verifying: 'Проверка доказательства',
  uncertain: 'Ожидает сверки',
  conflict: 'Конфликт статусов — нужна проверка',
  confirmed: 'Подтверждено',
  refused: 'Отказ',
  expired: 'Срок попытки истёк',
  cancelled: 'Отменено',
  reconciling: 'Сверка запрошена',
  cancel_requested: 'Отмена запрошена',
}

const TERMINAL_ENVELOPE_STATES = new Set(['complete', 'refused', 'expired', 'cancelled'])
const ACTIVE_ATTEMPT_STATES = new Set(['intent', 'queued', 'sent', 'verifying', 'uncertain', 'conflict', 'reconciling', 'cancel_requested'])
const RECONCILABLE_ATTEMPT_STATES = new Set(['sent', 'verifying', 'uncertain', 'conflict'])
const CANCELLABLE_ATTEMPT_STATES = new Set(['intent', 'sent', 'verifying', 'uncertain'])

export function isValidUuid(value: string | null | undefined): boolean {
  return typeof value === 'string' && UUID_PATTERN.test(value.trim())
}

export function isSigningApiConfigured(): boolean {
  return getRuntimeConfigSnapshot().apiMode === 'live'
}

export function createSigningIdempotencyKey(prefix = 'signing'): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  return `${prefix}-${Date.now()}-${Math.random().toString(16).slice(2)}`
}

export function formatEnvelopeStateLabel(state: string): string {
  return ENVELOPE_STATE_LABELS[state] ?? state
}

export function formatPartyStateLabel(state: string): string {
  return PARTY_STATE_LABELS[state] ?? state
}

export function formatAttemptStateLabel(state: string): string {
  return ATTEMPT_STATE_LABELS[state] ?? state
}

export function isTerminalEnvelopeState(state: string): boolean {
  return TERMINAL_ENVELOPE_STATES.has(state)
}

export function isAttemptReconcilable(attemptState?: string | null): boolean {
  return typeof attemptState === 'string' && RECONCILABLE_ATTEMPT_STATES.has(attemptState)
}

export function isAttemptCancellable(attemptState?: string | null): boolean {
  return typeof attemptState === 'string' && CANCELLABLE_ATTEMPT_STATES.has(attemptState)
}

export function isAttemptUncertainOrConflict(attemptState?: string | null): boolean {
  return attemptState === 'uncertain' || attemptState === 'conflict'
}

/**
 * Resolves a safe internal UI link to the signing vault (`/work/vault`).
 * Explicitly rejects API prefixes (`/api/`, `/files/`), protocol-relative URLs,
 * and external/executable schemes so UI never navigates to a raw API endpoint.
 */
export function resolveSafeVaultHref(raw?: string | null, envelopeRef?: string | null): string | null {
  if (raw !== undefined && raw !== null && raw.trim() !== '') {
    const trimmed = raw.trim()
    const compact = trimmed.replace(/[\s\x00-\x20]+/g, '')
    if (/(?:javascript|data|vbscript):/i.test(compact)) return null
    if (trimmed.startsWith('//') || trimmed.includes('\\')) return null
    if (/^https?:/i.test(trimmed)) return null
    if (trimmed.startsWith('/api/') || trimmed.startsWith('/files/')) return null
    if (trimmed === SIGNING_VAULT_UI_PATH || trimmed.startsWith(`${SIGNING_VAULT_UI_PATH}?`)) {
      return trimmed
    }
    return null
  }
  if (isValidUuid(envelopeRef)) {
    return `${SIGNING_VAULT_UI_PATH}?envelopeRef=${encodeURIComponent(envelopeRef!.trim().toLowerCase())}`
  }
  return SIGNING_VAULT_UI_PATH
}

export function sortPartiesByOrdinal<T extends { ordinal: number; partyId: string }>(parties: readonly T[]): T[] {
  return [...parties].sort((a, b) => a.ordinal - b.ordinal || a.partyId.localeCompare(b.partyId))
}

/**
 * Enforces strict sequential signing order:
 * a party may proceed only when every required party with a lower ordinal is `confirmed`.
 */
export function arePriorRequiredPartiesConfirmed<
  T extends { ordinal: number; required: boolean; state: SigningPartyState },
>(parties: readonly T[], targetOrdinal: number): boolean {
  return parties.every((p) => {
    if (p.ordinal >= targetOrdinal || !p.required) return true
    return p.state === 'confirmed'
  })
}

export function canPartyStartAttempt<
  T extends {
    partyId: string
    ordinal: number
    required: boolean
    state: SigningPartyState
    latestAttemptState?: string | null
  },
>(
  parties: readonly T[],
  party: T,
  envelopeState: string,
  options?: { revisionChanged?: boolean; busy?: boolean },
): boolean {
  if (options?.revisionChanged || options?.busy) return false
  if (isTerminalEnvelopeState(envelopeState)) return false
  if (party.state !== 'ready') return false
  if (party.latestAttemptState && ACTIVE_ATTEMPT_STATES.has(party.latestAttemptState)) {
    return false
  }
  return arePriorRequiredPartiesConfirmed(parties, party.ordinal)
}

export function getCurrentActiveParty<
  T extends { partyId: string; ordinal: number; required: boolean; state: SigningPartyState },
>(parties: readonly T[], envelopeState: string): T | null {
  if (isTerminalEnvelopeState(envelopeState)) return null
  const ordered = sortPartiesByOrdinal(parties)
  for (const party of ordered) {
    if (party.state === 'confirmed') continue
    if (party.state === 'refused' || party.state === 'expired') return party
    if (arePriorRequiredPartiesConfirmed(ordered, party.ordinal)) {
      return party
    }
  }
  return null
}

function readXsrfCookie(): string | null {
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

export function buildSigningContextHeaders(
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

export function combineSigningSignals(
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

export function isSigningAbortError(err: unknown, localSignal?: AbortSignal): boolean {
  if (localSignal?.aborted) return true
  if (!err || typeof err !== 'object') return false
  const name = 'name' in err ? String((err as { name?: unknown }).name) : ''
  return name === 'AbortError' || name === 'CanceledError'
}

export function isSigningApiUnavailableError(err: unknown): boolean {
  if (!err || typeof err !== 'object') return false
  if ('unavailable' in err && (err as { unavailable?: unknown }).unavailable === true) return true
  const status = 'status' in err && typeof (err as { status?: unknown }).status === 'number'
    ? (err as { status: number }).status
    : null
  if (status === 501 || status === 502 || status === 503) return true
  return err instanceof TypeError
}

function createSigningHttpError(
  status: number,
  message: string,
  opts?: { errorCode?: string; problem?: Record<string, unknown>; unavailable?: boolean },
): SigningHttpError {
  return Object.assign(new Error(message), {
    status,
    errorCode: opts?.errorCode,
    problem: opts?.problem,
    unavailable: opts?.unavailable ?? false,
  })
}

async function parseSigningProblem(
  res: Response,
  fallback: string,
): Promise<{
  message: string
  errorCode?: string
  problem?: Record<string, unknown>
  unavailable: boolean
}> {
  let problem: Record<string, unknown> | undefined
  let errorCode: string | undefined
  try {
    const body = (await res.json()) as unknown
    if (body && typeof body === 'object' && !Array.isArray(body)) {
      problem = body as Record<string, unknown>
      if (typeof problem.error_code === 'string' && problem.error_code.trim()) {
        errorCode = problem.error_code.trim()
      }
      if (res.status !== 403) {
        if (typeof problem.detail === 'string' && problem.detail.trim()) {
          return {
            message: res.status === 409
              ? `Конфликт состояния или версии (409): ${problem.detail.trim()}. Введённые данные сохранены — обновите документ перед повтором.`
              : problem.detail.trim(),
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
      }
    }
  } catch {
    // Non-JSON response; fall back to status-specific Russian messages below.
  }

  if (res.status === 401) {
    return { message: 'Сессия истекла. Выполните вход снова.', errorCode, problem, unavailable: false }
  }
  if (res.status === 403) {
    return {
      message: 'Доступ к реестру и операциям подписания закрыт для текущей роли (403).',
      errorCode,
      problem,
      unavailable: false,
    }
  }
  if (res.status === 404) {
    return {
      message: 'Конверт или попытка подписания не найдены.',
      errorCode,
      problem,
      unavailable: false,
    }
  }
  if (res.status === 409) {
    return {
      message: 'Конфликт версии, порядка сторон или ключа операции (409). Введённые данные сохранены — обновите карточку перед повтором.',
      errorCode,
      problem,
      unavailable: false,
    }
  }
  if (res.status === 422) {
    return {
      message: 'Данные не прошли проверку (422). Введённые значения сохранены — исправьте поля и повторите.',
      errorCode,
      problem,
      unavailable: false,
    }
  }
  if (res.status === 501 || res.status === 502 || res.status === 503) {
    return {
      message: 'Сервис подписания временно недоступен. Введённые данные сохранены.',
      errorCode,
      problem,
      unavailable: true,
    }
  }
  return { message: fallback, errorCode, problem, unavailable: false }
}

export async function signingApiFetch<T = Record<string, unknown>>(
  session: ReturnType<typeof useSessionStore>,
  path: string,
  options: {
    method?: 'GET' | 'POST' | 'PUT'
    query?: Record<string, string | number | undefined>
    body?: unknown
    idempotencyKey?: string
    signal?: AbortSignal
    fallbackError: string
  },
): Promise<T> {
  if (!isSigningApiConfigured()) {
    throw createSigningHttpError(
      503,
      'Сервис подписания не подключён. Работа доступна только в демонстрационном режиме на имитаторе.',
      { errorCode: 'signing_api_disconnected', unavailable: true },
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
      headers: buildSigningContextHeaders(session, extra),
      signal: combineSigningSignals(session, options.signal),
      body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
    })
  } catch (err) {
    if (isSigningAbortError(err, options.signal)) {
      throw err
    }
    throw createSigningHttpError(
      0,
      'Ошибка сети: не удалось связаться с сервисом подписания. Введённые данные сохранены.',
      { errorCode: 'signing_network_error', unavailable: true },
    )
  }

  if (!res.ok) {
    const parsed = await parseSigningProblem(res, options.fallbackError)
    throw createSigningHttpError(res.status, parsed.message, {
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

export async function fetchSigningRegistry(
  session: ReturnType<typeof useSessionStore>,
  params: {
    view?: SigningRegistryViewMode
    scope?: SigningRegistryScope
    registration?: SigningRegistrationFilter
    q?: string
    status?: string
    from?: string
    until?: string
    cursor?: string | null
    limit?: number
  },
  signal?: AbortSignal,
): Promise<SigningRegistryPage> {
  return signingApiFetch<SigningRegistryPage>(session, `${SIGNING_API_PREFIX}/envelopes`, {
    method: 'GET',
    query: {
      view: params.view ?? 'list',
      scope: params.scope ?? 'own',
      registration: params.registration ?? 'registered',
      q: params.q?.trim() || undefined,
      status: params.status?.trim() || undefined,
      from: params.from?.trim() || undefined,
      until: params.until?.trim() || undefined,
      cursor: params.cursor || undefined,
      limit: params.limit ?? 25,
    },
    signal,
    fallbackError: 'Не удалось загрузить реестр договоров.',
  })
}

export async function fetchSigningEnvelope(
  session: ReturnType<typeof useSessionStore>,
  envelopeId: string,
  signal?: AbortSignal,
): Promise<SigningEnvelopeDetail> {
  return signingApiFetch<SigningEnvelopeDetail>(
    session,
    `${SIGNING_API_PREFIX}/envelopes/${encodeURIComponent(envelopeId)}`,
    {
      method: 'GET',
      signal,
      fallbackError: 'Не удалось загрузить карточку конверта подписания.',
    },
  )
}

export async function startSigningAttempt(
  session: ReturnType<typeof useSessionStore>,
  envelopeId: string,
  payload: StartSigningAttemptPayload,
  idempotencyKey: string,
  signal?: AbortSignal,
): Promise<StartSigningAttemptResponse> {
  return signingApiFetch<StartSigningAttemptResponse>(
    session,
    `${SIGNING_API_PREFIX}/envelopes/${encodeURIComponent(envelopeId)}/attempts`,
    {
      method: 'POST',
      body: payload,
      idempotencyKey,
      signal,
      fallbackError: 'Не удалось отправить попытку подписания.',
    },
  )
}

export async function reconcileSigningAttempt(
  session: ReturnType<typeof useSessionStore>,
  attemptId: string,
  expectedVersion: number,
  reason: string,
  idempotencyKey: string,
  signal?: AbortSignal,
): Promise<ReconcileOrCancelAttemptResponse> {
  return signingApiFetch<ReconcileOrCancelAttemptResponse>(
    session,
    `${SIGNING_API_PREFIX}/attempts/${encodeURIComponent(attemptId)}/reconcile`,
    {
      method: 'POST',
      body: { expectedVersion, reason },
      idempotencyKey,
      signal,
      fallbackError: 'Не удалось запросить сверку попытки подписания.',
    },
  )
}

export async function cancelSigningAttempt(
  session: ReturnType<typeof useSessionStore>,
  attemptId: string,
  expectedVersion: number,
  reason: string,
  idempotencyKey: string,
  signal?: AbortSignal,
): Promise<ReconcileOrCancelAttemptResponse> {
  return signingApiFetch<ReconcileOrCancelAttemptResponse>(
    session,
    `${SIGNING_API_PREFIX}/attempts/${encodeURIComponent(attemptId)}/cancel`,
    {
      method: 'POST',
      body: { expectedVersion, reason },
      idempotencyKey,
      signal,
      fallbackError: 'Не удалось запросить отмену попытки подписания.',
    },
  )
}
