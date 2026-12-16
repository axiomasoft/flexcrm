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
  SwitchRoleResponseSchema,
  type TwoFactorChallengeRequest,
} from '~/core/contracts/auth.contracts'
import { ApiError, ProblemDetailsSchema } from '~/core/contracts/problem.contracts'
import { type ShellBootstrap, ShellBootstrapSchema } from '~/core/contracts/shell.contracts'
import {
  StorefrontCatalogSchema,
  StorefrontHistorySchema,
  StorefrontOrderSchema,
  StorefrontQuoteSchema,
} from '~/core/contracts/storefront.contracts'
import type { ApiContextHeaders, ApiTransport } from './transport'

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

export function newIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  return `fx-${Date.now()}-${Math.random().toString(16).slice(2)}`
}

export interface HttpClientOptions {
  readonly config: RuntimeConfig
  readonly onUnauthorized?: () => void
  readonly getAccessAssertion?: (forceRefresh?: boolean) => Promise<string | null>
}

export function createHttpTransport(options: HttpClientOptions): ApiTransport {
  const base = options.config.apiBaseUrl.replace(/\/+$/, '')

  async function ensureCsrfCookie(signal?: AbortSignal): Promise<void> {
    if (readCookie('XSRF-TOKEN')) return
    await fetch(`${base}/sanctum/csrf-cookie`, {
      method: 'GET',
      signal,
      credentials: 'include',
      headers: { Accept: 'application/json' },
    })
  }

  async function request<TSchema extends v.BaseSchema<unknown, unknown, v.BaseIssue<unknown>>>(
    path: string,
    init: {
      method: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'
      body?: unknown
      schema?: TSchema
      idempotent?: boolean | string
      context?: ApiContextHeaders
      csrf?: boolean
      signal?: AbortSignal
      requiresAssertion?: boolean
    },
    retryingAssertion = false,
  ): Promise<v.InferOutput<TSchema>> {
    if (init.csrf !== false && init.method !== 'GET') {
      await ensureCsrfCookie(init.signal)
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

    if (init.context?.companyId) {
      headers.set('FlexCrm-Company-Id', init.context.companyId)
    }
    if (init.context?.activeRoleId) {
      headers.set('FlexCrm-Active-Role', init.context.activeRoleId)
    }

    if (init.requiresAssertion && options.getAccessAssertion) {
      const token = await options.getAccessAssertion(retryingAssertion)
      if (token) {
        headers.set('Authorization', `Bearer ${token}`)
      }
    }

    const response = await fetch(`${base}${path}`, {
      method: init.method,
      signal: init.signal,
      credentials: 'include',
      headers,
      body: init.body !== undefined ? JSON.stringify(init.body) : undefined,
    })

    if (
      response.status === 401 &&
      init.requiresAssertion &&
      !retryingAssertion &&
      options.getAccessAssertion
    ) {
      const refreshed = await options.getAccessAssertion(true)
      if (refreshed) {
        return request(path, init, true)
      }
    }

    if (response.status === 401) {
      options.onUnauthorized?.()
    }

    if (response.status === 204 && !init.schema) {
      return undefined as v.InferOutput<TSchema>
    }

    const text = await response.text()
    const parsedJson: unknown = text ? JSON.parse(text) : {}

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
    return v.parse(init.schema, parsedJson)
  }

  return {
    mode: 'live',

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
      return request('/api/v1/auth/switch-role', {
        method: 'POST',
        idempotent: true,
        requiresAssertion: true,
        context,
        body: { company_id: companyId, role_id: roleId },
        schema: SwitchRoleResponseSchema,
      })
    },

    fetchShellBootstrap(context?: ApiContextHeaders): Promise<ShellBootstrap> {
      return request('/api/v1/ui/bootstrap', {
        method: 'GET',
        requiresAssertion: true,
        context,
        schema: ShellBootstrapSchema,
      })
    },

    workspace(context, action, data, signal) {
      return request('/api/v1/ui/workspace' + (action ? '/' + action : ''), {
        signal,
        method: action ? 'POST' : 'GET',
        body: action ? (data ?? {}) : undefined,
        idempotent: Boolean(action),
        requiresAssertion: true,
        context,
      })
    },

    async logout(): Promise<void> {
      await request('/api/v1/auth/logout', {
        method: 'POST',
      })
    },
  }
}
