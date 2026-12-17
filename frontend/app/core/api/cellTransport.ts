import * as v from 'valibot'
import { SwitchRoleResponseSchema } from '~/core/contracts/auth.contracts'
import { ApiError } from '~/core/contracts/problem.contracts'
import { ShellBootstrapSchema } from '~/core/contracts/shell.contracts'
import type { ApiContextHeaders } from './transport'

// Only owners with a registered browser route belong here. No path, cell or host in the DTO.
const operations = {
  'org.ui.bootstrap': {
    cell: 'crm',
    method: 'GET',
    path: '/api/v1/ui/bootstrap',
    input: v.undefined(),
    response: ShellBootstrapSchema,
  },
  'access.switch_role': {
    cell: 'crm',
    method: 'POST',
    path: '/api/v1/auth/switch-role',
    input: v.strictObject({
      company_id: v.pipe(v.string(), v.nonEmpty()),
      role_id: v.pipe(v.string(), v.nonEmpty()),
    }),
    response: SwitchRoleResponseSchema,
  },
} as const satisfies Record<string, {
  cell: 'crm'
  path: `/api/v1/${string}`
  method: 'GET' | 'POST'
  input: v.GenericSchema
  response: v.GenericSchema
}>

type Registry = typeof operations
type Operation = keyof Registry
type Context<T extends Operation> = Registry[T]['method'] extends 'GET'
  ? ApiContextHeaders
  : ApiContextHeaders & { readonly idempotencyKey: string }

export type CellCall = <T extends Operation>(
  operation: T,
  input: v.InferInput<Registry[T]['input']>,
  context: Context<T>,
  signal?: AbortSignal,
) => Promise<v.InferOutput<Registry[T]['response']>>

export function unavailable(): ApiError {
  return new ApiError({
    status: 404,
    type: 'about:blank',
    title: 'Действие недоступно в этой рабочей области.',
    error_code: 'operation_unavailable',
  })
}

type CellRequest = <S extends v.GenericSchema>(
  path: string,
  init: {
    method: 'GET' | 'POST'
    schema: S
    body?: unknown
    context: ApiContextHeaders
    idempotent?: string
    signal?: AbortSignal
    requiresAssertion: true
  },
) => Promise<v.InferOutput<S>>

export function createCellCall(request: CellRequest): CellCall {
  return async function call<T extends Operation>(
    operation: T,
    input: v.InferInput<Registry[T]['input']>,
    context: Context<T>,
    signal?: AbortSignal,
  ) {
    if (typeof operation !== 'string' || !Object.hasOwn(operations, operation)) throw unavailable()
    const route = operations[operation]
    const body = v.parse(route.input, input)
    if (route.method === 'POST') {
      if (!context.idempotencyKey || !/^[!-~]{1,96}$/.test(context.idempotencyKey) ||
          context.idempotencyKey.includes(',')) {
        throw new Error('Некорректный ключ команды.')
      }
      if (!context.activeRoleId || body?.company_id !== context.companyId) {
        throw new ApiError({ status: 409, type: 'about:blank', title: 'Рабочая область изменилась' })
      }
    }
    const result = await request<Registry[T]['response']>(route.path, {
      method: route.method,
      schema: route.response,
      body,
      context,
      signal,
      idempotent: route.method === 'GET' ? undefined : context.idempotencyKey,
      requiresAssertion: true,
    })
    signal?.throwIfAborted()
    context.signal?.throwIfAborted()
    if (
      ('context' in result && (
        (context.companyId && result.context.company_id !== context.companyId) ||
        (context.activeRoleId && result.context.active_role_id !== context.activeRoleId)
      )) ||
      ('active_role_id' in result && (
        result.company_id !== body?.company_id || result.active_role_id !== body.role_id ||
        !Number.isSafeInteger(result.session_epoch) || result.session_epoch < 1
      ))
    ) {
      throw new ApiError({ status: 409, type: 'about:blank', title: 'Рабочая область изменилась' })
    }
    return result
  }
}
