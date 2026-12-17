import * as v from 'valibot'
import { SwitchRoleResponseSchema } from '~/core/contracts/auth.contracts'
import { ApiError } from '~/core/contracts/problem.contracts'
import { ShellBootstrapSchema } from '~/core/contracts/shell.contracts'
import type { ApiContextHeaders } from './transport'

const uuid = v.pipe(v.string(), v.regex(/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/))
const epoch = v.pipe(v.number(), v.safeInteger(), v.minValue(1))
const cursor = v.pipe(v.string(), v.regex(/^[A-Za-z0-9_-]{1,4096}$/))
const limit = v.pipe(v.number(), v.integer(), v.minValue(1), v.maxValue(100))
const search = v.pipe(v.string(), v.maxLength(200))
const etag = v.pipe(v.string(), v.regex(/^"v[0-9]+-[0-9a-f]{8}"$/))
const previewRef = v.pipe(v.string(), v.regex(/^[a-f0-9]{64}$/))
const departmentPermission = v.picklist(['org.department.edit', 'org.department.create', 'org.department.delete'])
const memberRole = v.picklist(['member', 'head', 'deputy'])
const department = {
  id: v.optional(uuid), company_id: v.optional(uuid), name: v.optional(v.string()), parent_id: v.optional(v.nullable(uuid)),
  path_ltree: v.optional(v.string()), code: v.optional(v.nullable(v.string())), head_user_id: v.optional(v.nullable(uuid)),
  sort_order: v.optional(v.number()), version: v.optional(epoch),
} as const
const departmentDetail = v.strictObject({ ...department, etag })
const departmentNode = v.strictObject({ ...department, hasChildren: v.optional(v.boolean()) })
const personName = { id: v.optional(uuid), full_name: v.optional(v.string()) }
const user = v.strictObject({
  ...personName, status: v.optional(v.string()), member_role: v.optional(memberRole),
  is_primary: v.optional(v.boolean()),
})
const page = <S extends v.GenericSchema>(item: S) => v.strictObject({
  data: v.array(item),
  permissions: v.optional(v.array(departmentPermission)),
  meta: v.strictObject({
    next_cursor: v.nullable(cursor), prev_cursor: v.nullable(cursor), has_more: v.boolean(), limit,
  }),
})
const paging = { q: v.optional(search), cursor: v.optional(cursor), limit: v.optional(limit) }
const departmentPath = (id: string) => `/api/v1/org/departments/${id}` as const
const previewInput = v.variant('change', [
  v.strictObject({
    change: v.literal('move'), departmentId: uuid, parentId: v.optional(v.nullable(uuid)), expectedVersion: epoch,
    headId: v.optional(v.nullable(uuid)),
  }),
  v.strictObject({
    change: v.literal('close'), departmentId: uuid, expectedVersion: epoch, parentId: v.optional(v.nullable(uuid)),
    headId: v.optional(v.nullable(uuid)),
  }),
  v.strictObject({
    change: v.literal('reassign'), departmentId: uuid, expectedVersion: epoch, userId: uuid,
    targetDepartmentId: uuid, memberRole: v.optional(memberRole), isPrimary: v.optional(v.boolean()),
  }),
])
const natural = v.pipe(v.number(), v.safeInteger(), v.minValue(0))
const impact = v.strictObject({
  departmentCount: v.optional(natural), memberCount: v.optional(natural),
  affectedProjectCount: v.optional(natural), affectedProjectIds: v.optional(v.array(uuid)),
  unassignedTaskCount: v.optional(natural), lostPermissions: v.optional(v.array(v.literal('projects.project.view'))),
})
const previewResponse = v.strictObject({ previewRef, expectedOrgEpoch: epoch, impact })
const confirmation = { previewRef, expectedOrgEpoch: epoch }
const updateFields = {
  parent_id: v.optional(v.nullable(uuid)), head_user_id: v.optional(v.nullable(uuid)),
  name: v.optional(v.pipe(v.string(), v.nonEmpty(), v.maxLength(200))),
}
const memberResponse = v.strictObject({
  company_id: v.optional(uuid), department_id: v.optional(uuid), user_id: v.optional(uuid),
  member_role: v.optional(memberRole), is_primary: v.optional(v.boolean()),
})

type Method = 'GET' | 'POST' | 'PATCH'
type OwnerPath = `/api/v1/${string}`
type RequestParameters = { path: OwnerPath; body?: unknown }
function query(path: OwnerPath, fields: Record<string, string | number | undefined>): OwnerPath {
  const values = new URLSearchParams()
  for (const [key, value] of Object.entries(fields)) {
    if (value !== undefined) values.set(key, String(value))
  }
  return values.size ? `${path}?${values}` : path
}

function operation<I extends v.GenericSchema, O extends v.GenericSchema, M extends Method, P extends 'ifMatch' | undefined = undefined>(
  method: M,
  input: I,
  response: O,
  prepare: (input: v.InferOutput<I>) => RequestParameters,
  options?: { precondition?: P; writeEtag?: true },
) {
  return { cell: 'crm', method, input, response, prepare, ...options } as const
}

// Only registered CRM owner operations can select a browser path or a request shape.
const operations = {
  'org.ui.bootstrap': operation('GET', v.undefined(), ShellBootstrapSchema, () => ({ path: '/api/v1/ui/bootstrap' })),
  'access.switch_role': operation('POST', v.strictObject({
    company_id: v.pipe(v.string(), v.nonEmpty()),
    role_id: v.pipe(v.string(), v.nonEmpty()),
  }), SwitchRoleResponseSchema, (body) => ({ path: '/api/v1/auth/switch-role', body })),
  'org.departments.index': operation('GET', v.strictObject({ ...paging, parentId: v.optional(v.nullable(uuid)) }),
    page(departmentNode), (params) => ({
      path: query('/api/v1/org/departments', {
        parentId: params.parentId === null ? '' : params.parentId, q: params.q ?? (params.parentId === undefined ? '' : undefined), cursor: params.cursor, limit: params.limit,
      }),
    })),
  'org.departments.show': operation('GET', v.strictObject({ id: uuid }), departmentDetail,
    ({ id }) => ({ path: departmentPath(id) }), { writeEtag: true }),
  'org.departments.leadership': operation('GET', v.strictObject({ id: uuid, cursor: v.optional(cursor), limit: v.optional(limit) }),
    v.strictObject({ head: v.optional(v.nullable(v.strictObject(personName))), deputies: v.optional(page(v.strictObject(personName))) }),
    ({ id, cursor, limit }) => ({ path: query(`${departmentPath(id)}/leadership`, { cursor, limit }) })),
  'org.users.index': operation('GET', v.strictObject({ ...paging, departmentId: v.optional(uuid) }), page(user),
    ({ departmentId, q, cursor, limit }) => ({ path: query('/api/v1/org/users', { departmentId, q, cursor, limit }) })),
  'org.departments.store': operation('POST', v.strictObject({
    name: v.pipe(v.string(), v.nonEmpty(), v.maxLength(200)),
    parent_id: v.nullable(uuid), head_user_id: v.optional(v.nullable(uuid)),
  }), departmentDetail, (body) => ({ path: '/api/v1/org/departments', body }), { writeEtag: true }),
  'org.departments.change_preview': operation('POST', previewInput, previewResponse,
    (body) => ({ path: '/api/v1/org/departments/change-preview', body })),
  'org.departments.update': operation('PATCH', v.strictObject({
    id: uuid, ...updateFields, status: v.optional(v.literal('closed')),
    previewRef: v.optional(previewRef), expectedOrgEpoch: v.optional(epoch),
  }), v.strictObject({
    ...department, etag, status: v.optional(v.literal('closed')),
    operationId: v.optional(uuid), orgEpoch: v.optional(epoch),
  }), ({ id, ...body }) => ({ path: departmentPath(id), body }), { precondition: 'ifMatch', writeEtag: true }),
  'org.departments.members.add': operation('POST', v.strictObject({
    id: uuid, user_id: uuid, member_role: memberRole, is_primary: v.literal(false),
  }), memberResponse, ({ id, ...body }) => ({ path: `${departmentPath(id)}/members`, body: { ...body, add_only: true } })),
  'org.departments.transfer_member': operation('POST', v.strictObject({
    id: uuid, userId: uuid, targetDepartmentId: uuid, memberRole, isPrimary: v.boolean(), ...confirmation,
  }), v.strictObject({ departmentId: v.optional(uuid), orgEpoch: epoch, operationId: uuid }),
  ({ id, ...body }) => ({ path: `${departmentPath(id)}/transfer-member`, body })),
} as const

type Registry = typeof operations
export type CellOperation = keyof Registry
export type CellResult<T extends CellOperation> = v.InferOutput<Registry[T]['response']>
type Operation = CellOperation
type Context<T extends Operation> = Registry[T]['method'] extends 'GET'
  ? ApiContextHeaders
  : ApiContextHeaders & { readonly idempotencyKey: string } &
    (Registry[T]['precondition'] extends 'ifMatch' | undefined
      ? 'ifMatch' extends Registry[T]['precondition'] ? { readonly ifMatch: string } : object
      : object)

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

function contextChanged(): ApiError {
  return new ApiError({ status: 409, type: 'about:blank', title: 'Рабочая область изменилась' })
}

type CellRequest = <S extends v.GenericSchema>(
  path: string,
  init: {
    method: Method
    schema: S
    body?: unknown
    context: ApiContextHeaders
    idempotent?: string
    ifMatch?: string
    writeEtag?: true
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
    const parsed: unknown = v.parse(route.input, input)
    // Each callback is paired with its validator by operation() before entering the closed registry.
    const { path, body } = (route.prepare as (value: unknown) => RequestParameters)(parsed)
    if (operation !== 'org.ui.bootstrap' && operation !== 'access.switch_role' &&
        (!v.is(uuid, context.companyId) || !v.is(uuid, context.activeRoleId))) {
      throw contextChanged()
    }
    const roleSwitch = operation === 'access.switch_role' ? v.parse(operations['access.switch_role'].input, parsed) : null
    if (roleSwitch && (!context.activeRoleId || roleSwitch.company_id !== context.companyId)) {
      throw contextChanged()
    }
    if (route.method !== 'GET' &&
        (!context.idempotencyKey || !/^[!-~]{1,96}$/.test(context.idempotencyKey) || context.idempotencyKey.includes(','))) {
      throw new Error('Некорректный ключ команды.')
    }
    const ifMatch = route.precondition === 'ifMatch'
      ? v.parse(etag, 'ifMatch' in context ? context.ifMatch : undefined)
      : undefined
    const result = await request<Registry[T]['response']>(path, {
      method: route.method,
      schema: route.response,
      body,
      context,
      signal,
      ifMatch,
      writeEtag: route.writeEtag,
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
        !roleSwitch || result.company_id !== roleSwitch.company_id || result.active_role_id !== roleSwitch.role_id ||
        !Number.isSafeInteger(result.session_epoch) || result.session_epoch < 1
      )) ||
      (!roleSwitch && 'company_id' in result && result.company_id !== undefined && result.company_id !== context.companyId)
    ) {
      throw contextChanged()
    }
    if (operation === 'org.departments.index' && 'data' in result &&
        result.data.some((row) => 'company_id' in row && row.company_id !== undefined && row.company_id !== context.companyId)) {
      throw contextChanged()
    }
    if (operation === 'org.departments.transfer_member' && 'departmentId' in result && result.departmentId !== undefined &&
        result.departmentId !== v.parse(operations['org.departments.transfer_member'].input, parsed).targetDepartmentId) {
      throw contextChanged()
    }
    if (operation === 'org.departments.members.add' && 'department_id' in result && result.department_id !== undefined &&
        result.department_id !== v.parse(operations['org.departments.members.add'].input, parsed).id) {
      throw contextChanged()
    }
    return result
  }
}
