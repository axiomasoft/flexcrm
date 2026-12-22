import { contextSignal, getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'

export interface InventoryHttpError extends Error {
  status: number
  errorCode?: string
  problem?: Record<string, unknown>
}

export interface InventoryFetchOptions {
  method?: 'GET' | 'POST' | 'PATCH' | 'DELETE'
  query?: Record<string, string | number | undefined>
  body?: unknown
  idempotencyKey?: string
  signal?: AbortSignal
  fallbackError: string
}

const NON_NEGATIVE_INT_RE = /^\d+$/

export function parseNonNegativeInt(raw: string): number | null {
  const trimmed = raw.trim()
  if (!NON_NEGATIVE_INT_RE.test(trimmed)) return null
  const value = Number(trimmed)
  if (!Number.isSafeInteger(value) || value < 0) return null
  return value
}

export function createIdempotencyKey(prefix = 'inv'): string {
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

export function buildInventoryContextHeaders(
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

export function combineInventorySignals(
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

export function createInventoryHttpError(
  status: number,
  message: string,
  errorCode?: string,
  problem?: Record<string, unknown>,
): InventoryHttpError {
  return Object.assign(new Error(message), { status, errorCode, problem })
}

async function parseProblemError(
  res: Response,
  fallback: string,
): Promise<{ message: string; errorCode?: string; problem?: Record<string, unknown> }> {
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
        return { message: problem.detail.trim(), errorCode, problem }
      }
      if (typeof problem.message === 'string' && problem.message.trim()) {
        return { message: problem.message.trim(), errorCode, problem }
      }
      if (typeof problem.title === 'string' && problem.title.trim()) {
        return { message: problem.title.trim(), errorCode, problem }
      }
    }
  } catch {
    // Non-JSON error response; fall back to status-based message.
  }
  if (res.status === 401) {
    return { message: 'Сессия истекла. Выполните вход снова.', errorCode, problem }
  }
  if (res.status === 403) {
    return { message: 'Недостаточно прав для складской операции в текущей роли.', errorCode, problem }
  }
  if (res.status === 404) {
    return { message: 'Складской объект не найден.', errorCode, problem }
  }
  if (res.status === 409) {
    return { message: 'Конфликт версии или остатков. Выполните повторную сверку.', errorCode, problem }
  }
  if (res.status === 422) {
    return { message: 'Проверьте корректность введённых значений.', errorCode, problem }
  }
  return { message: fallback, errorCode, problem }
}

export async function inventoryApiFetch<T = Record<string, unknown>>(
  session: ReturnType<typeof useSessionStore>,
  path: string,
  options: InventoryFetchOptions,
): Promise<T> {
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

  const res = await fetch(url, {
    method,
    credentials: 'include',
    cache: 'no-store',
    redirect: 'error',
    headers: buildInventoryContextHeaders(session, extra),
    signal: combineInventorySignals(session, options.signal),
    body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
  })

  if (!res.ok) {
    const parsed = await parseProblemError(res, options.fallbackError)
    throw createInventoryHttpError(res.status, parsed.message, parsed.errorCode, parsed.problem)
  }

  if (res.status === 204) {
    return null as T
  }
  return (await res.json()) as T
}
