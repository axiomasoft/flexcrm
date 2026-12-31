import * as v from 'valibot'
import type { RuntimeConfig } from '~/core/config/runtimeConfig'
import {
  AccountsResponseSchema,
  type AccountsResponse,
  type ForgotPasswordRequest,
  type LoginRequest,
  type LoginResponse,
  LoginResponseSchema,
  type MeResponse,
  MeResponseSchema,
  type SwitchAccountResponse,
  SwitchAccountResponseSchema,
  type SwitchRoleResponse,
  type TwoFactorChallengeRequest,
} from '~/core/contracts/auth.contracts'
import { ApiError, ProblemDetailsSchema } from '~/core/contracts/problem.contracts'
import type { ShellBootstrap } from '~/core/contracts/shell.contracts'
import { WorkspaceActionSchema } from '~/core/contracts/workspace'
import {
  StorefrontCatalogSchema,
  StorefrontHistorySchema,
  StorefrontOrderSchema,
  StorefrontQuoteSchema,
} from '~/core/contracts/storefront.contracts'
import { newIdempotencyKey, unavailable } from './apiHelpers'
import type { CellCall } from './cellTransport'
import type { ApiContextHeaders, ApiTransport } from './transport'

export { newIdempotencyKey }

function readCookie(name: string): string | null {
  if (typeof document === 'undefined') return null
  const prefix = `${encodeURIComponent(name)}=`
  for (const part of document.cookie.split(';')) {
    const trimmed = part.trim()
    if (trimmed.startsWith(prefix)) {
      return decodeURIComponent(trimmed.slice(prefix.length))
    }
  }
  return null
}

export interface HttpClientOptions {
  readonly config: RuntimeConfig
  readonly contextSignal?: () => AbortSignal
  readonly onUnauthorized?: () => void
  readonly getAccessAssertion?: (forceRefresh?: boolean) => Promise<string | null>
}

export function createHttpTransport(options: HttpClientOptions): ApiTransport & { call: CellCall } {
  const { config } = options
  const base = config.apiBaseUrl.replace(/\/+$/, '')
  const local = config.apiMode === 'live' && config.localWorkspace === true

  async function ensureCsrfCookie(signal?: AbortSignal): Promise<void> {
    if (readCookie('XSRF-TOKEN')) return
    const response = await fetch(`${base}/sanctum/csrf-cookie`, {
      method: 'GET',
      signal,
      credentials: 'include',
      headers: { Accept: 'application/json' },
      redirect: 'error',
    })
    signal?.throwIfAborted()
    if (!response.ok) {
      throw new ApiError({ type: 'about:blank', title: 'Не удалось подтвердить сессию.', status: response.status })
    }
  }

  async function request<TSchema extends v.BaseSchema<unknown, unknown, v.BaseIssue<unknown>>>(
    path: string,
    init: {
      method: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'
      body?: unknown
      schema?: TSchema
      idempotent?: boolean | string
      ifMatch?: string
      writeEtag?: true
      context?: ApiContextHeaders
      csrf?: boolean
      signal?: AbortSignal
      requiresAssertion?: boolean
    },
  ): Promise<v.InferOutput<TSchema>> {
    // Central must revoke its session even if a CRM context retires during the CSRF handshake.
    const logout = path === '/api/v1/auth/logout' && init.method === 'POST'
    const signals = [init.signal, init.context?.signal, logout ? undefined : options.contextSignal?.()]
      .filter((signal): signal is AbortSignal => !!signal)
    const signal = signals.length > 1 ? AbortSignal.any(signals) : signals[0]
    signal?.throwIfAborted()
    const body = init.body !== undefined ? JSON.stringify(init.body) : undefined
    if (init.csrf !== false && init.method !== 'GET') {
      await ensureCsrfCookie(signal)
      signal?.throwIfAborted()
    }

    const headers = new Headers({
      Accept: 'application/json',
      'FlexCrm-UI-Version': options.config.uiVersion,
    })

    if (init.body !== undefined) {
      headers.set('Content-Type', 'application/json')
    }

    const xsrf = readCookie('XSRF-TOKEN')
    if (xsrf && init.method !== 'GET') {
      headers.set('X-XSRF-TOKEN', xsrf)
    }

    if (init.idempotent) {
      headers.set('Idempotency-Key', typeof init.idempotent === 'string' ? init.idempotent : newIdempotencyKey())
    }

    if (init.ifMatch !== undefined) {
      headers.set('If-Match', init.ifMatch)
    }

    if (init.context?.companyId) {
      headers.set('FlexCrm-Company-Id', init.context.companyId)
    }
    if (init.context?.activeRoleId) {
      headers.set('FlexCrm-Active-Role', init.context.activeRoleId)
    }

    async function send(refresh: boolean) {
      if (init.requiresAssertion && options.getAccessAssertion) {
        const token = await options.getAccessAssertion(refresh)
        signal?.throwIfAborted()
        if (!token) {
          options.onUnauthorized?.()
          throw new ApiError({ type: 'about:blank', title: 'Сессия истекла.', status: 401 })
        }
        headers.set('Authorization', `Bearer ${token}`)
      }
      const response = await fetch(`${base}${path}`, {
        method: init.method,
        signal,
        credentials: 'include',
        redirect: 'error',
        cache: 'no-store',
        headers: new Headers(headers),
        body,
      })
      signal?.throwIfAborted()
      return response
    }

    // Refresh once, keeping the original command bytes, role, company and key.
    let response = await send(false)
    if (response.status === 401 && init.requiresAssertion && options.getAccessAssertion) {
      response = await send(true)
    }
    signal?.throwIfAborted()
    if (response.status === 401) {
      options.onUnauthorized?.()
    }

    if (response.status === 204 && !init.schema) {
      return undefined as v.InferOutput<TSchema>
    }

    const text = await response.text()
    signal?.throwIfAborted()
    let parsedJson: unknown = {}
    try {
      if (text) parsedJson = JSON.parse(text)
    } catch {
      if (response.ok) throw new Error('Получены некорректные данные.')
    }

    if (!response.ok) {
      const problemResult = v.safeParse(ProblemDetailsSchema, {
        ...(typeof parsedJson === 'object' && parsedJson !== null ? parsedJson : {}),
        status: response.status,
      })
      if (problemResult.success) {
        throw new ApiError(problemResult.output)
      }
      throw new ApiError({
        type: 'about:blank',
        title: response.statusText || 'Ошибка сервера',
        status: response.status,
        detail: 'Сервер вернул неожиданный ответ.',
      })
    }

    if (!init.schema) {
      return parsedJson as v.InferOutput<TSchema>
    }
    if (init.writeEtag && typeof parsedJson === 'object' && parsedJson !== null && !Array.isArray(parsedJson)) {
      parsedJson = { ...parsedJson, etag: response.headers.get('FlexCrm-Write-ETag') }
    }
    return v.parse(init.schema, parsedJson)
  }

  let cellCallPromise: Promise<CellCall> | null = null
  const call: CellCall = ((operation, input, context, signal) => {
    cellCallPromise ??= import('./cellTransport').then(({ createCellCall }) =>
      createCellCall((path, init) => {
        if (!options.getAccessAssertion) {
          throw new ApiError({ type: 'about:blank', title: 'Не подтверждена сессия.', status: 401 })
        }
        return request(path, init)
      }),
    )
    return cellCallPromise.then((fn) => fn(operation, input, context, signal))
  }) as CellCall
  const workspace: ApiTransport['workspace'] = async (context, action, data, signal) => {
    if (!v.is(WorkspaceActionSchema, action)) throw unavailable()
    return request('/api/v1/ui/workspace' + (action ? '/' + action : ''), {
      signal,
      method: action ? 'POST' : 'GET',
      body: action ? (data ?? {}) : undefined,
      idempotent: Boolean(action),
      requiresAssertion: true,
      context,
    })
  }
  return {
    mode: 'live',
    call,
    ...(local ? { workspace } : {}),

    storefront: {
      catalog: () =>
        request('/api/v1/storefront/catalog', { method: 'GET', schema: StorefrontCatalogSchema }),
      preview: body =>
        request('/api/v1/storefront/preview', {
          method: 'POST',
          body,
          csrf: false,
          schema: StorefrontQuoteSchema,
        }),
      place: (body, key) =>
        request('/api/v1/storefront/orders', {
          method: 'POST',
          body,
          idempotent: key,
          schema: StorefrontOrderSchema,
        }),
      history: () =>
        request('/api/v1/storefront/orders', { method: 'GET', schema: StorefrontHistorySchema }),
    },

    login(payload: LoginRequest): Promise<LoginResponse> {
      return request('/api/v1/auth/login', {
        method: 'POST',
        body: payload,
        schema: LoginResponseSchema,
      })
    },

    verifyTwoFactor(payload: TwoFactorChallengeRequest): Promise<LoginResponse> {
      return request('/api/v1/auth/two-factor-challenge', {
        method: 'POST',
        body: payload,
        schema: LoginResponseSchema,
      })
    },

    forgotPassword(payload: ForgotPasswordRequest): Promise<{ status: string }> {
      return request('/api/v1/auth/forgot-password', {
        method: 'POST',
        body: payload,
        schema: v.object({ status: v.string() }),
      })
    },

    register(payload) {
      return request('/api/v1/auth/register', {
        method: 'POST',
        body: payload,
        schema: v.object({ status: v.literal('accepted') }),
      })
    },

    verifyEmail(payload) {
      return request('/api/v1/auth/verify-email', {
        method: 'POST',
        body: payload,
        schema: v.object({ status: v.literal('email_verified') }),
      })
    },

    fetchMe(context?: ApiContextHeaders): Promise<MeResponse> {
      return request('/api/v1/auth/me', {
        method: 'GET',
        context,
        schema: MeResponseSchema,
      })
    },

    fetchAccounts(): Promise<AccountsResponse> {
      return request('/api/v1/auth/accounts', {
        method: 'GET',
        schema: AccountsResponseSchema,
      })
    },

    switchAccount(accountId: string, companyId?: string | null): Promise<SwitchAccountResponse> {
      return request('/api/v1/auth/switch-account', {
        method: 'POST',
        idempotent: true,
        body: companyId
          ? { account_id: accountId, company_id: companyId }
          : { account_id: accountId },
        schema: SwitchAccountResponseSchema,
      })
    },

    switchRole(
      companyId: string,
      roleId: string,
      context?: ApiContextHeaders,
    ): Promise<SwitchRoleResponse> {
      return call('access.switch_role', { company_id: companyId, role_id: roleId }, {
        companyId,
        activeRoleId: null,
        ...context,
        idempotencyKey: context?.idempotencyKey ?? newIdempotencyKey(),
      })
    },

    fetchShellBootstrap(context?: ApiContextHeaders): Promise<ShellBootstrap> {
      return call('org.ui.bootstrap', undefined, context ?? { companyId: null, activeRoleId: null })
    },

    async logout(): Promise<void> {
      await request('/api/v1/auth/logout', {
        method: 'POST',
      })
    },
  }
}
