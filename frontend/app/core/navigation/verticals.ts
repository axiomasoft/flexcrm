import type { ShellBootstrap, SidebarEntry } from '~/core/contracts/shell.contracts'
import { flattenSidebarItems } from './navTree'

export const AIFINA_VERTICAL_NAME = 'aifina'
export const AIFINA_HOST_INVOICES_PREFIX = '/vertical/aifina/invoices'
export const AIFINA_HOST_INVOICE_FORM_SUFFIX = 'form'
export const AIFINA_EMBED_ROUTE = '/app/accounting/invoices'
export const F1_CONTRACT_VERSION = 'v1' as const
export const F2_FORM_CONTRACT_VERSION = 'v2' as const

const UUIDV7_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
const INVOICE_ID_RE = /^[A-Za-z0-9_-]{1,128}$/
const RETURN_KEY_RE = /^[A-Za-z0-9_-]{8,64}$/
const FILTER_KEY_RE = /^[A-Za-z0-9_.:-]{1,64}$/
const RETURN_STORAGE_PREFIX = 'flexcrm.f1.return.'
const RETURN_TTL_MS = 30 * 60 * 1000
const FORBIDDEN_PATH_SEGMENTS: ReadonlySet<string> = new Set([
  'new',
  'create',
  'edit',
  'update',
  'post',
  'delete',
  'remove',
  'pay',
  'payment',
  'memo',
  'command',
  'commands',
  'sagas',
  'mcp',
])
const FORBIDDEN_PAYLOAD_KEYS: ReadonlySet<string> = new Set([
  'command',
  'commands',
  'confirminvoice',
  'edit',
  'mutation',
  'mutations',
  'patch',
  'changes',
  'draft',
  'draftid',
  'formsessionid',
  'sessionid',
  'manualmemo',
  'ledger.manual_memo',
  'operations',
  'op',
  'action',
  'token',
  'ticket',
  'assertion',
  'siblingtoken',
  'x-sibling-token',
  'x-axioma-sibling-token',
  'x-flex-sibling-token',
  'redirect',
  'returnurl',
  'next',
  'url',
  'href',
  'sbpqrpayload',
  'vaulterref',
  '__proto__',
  'constructor',
  'prototype',
])
const ALLOWED_OPEN_TARGET_KEYS: ReadonlySet<string> = new Set([
  'kind',
  'dealUuid',
  'invoiceId',
  'orgId',
  'role',
  'snapshot',
  'revision',
  'version',
])
const ALLOWED_EMBED_QUERY_KEYS: ReadonlySet<string> = new Set([
  'invoiceId',
  'dealUuid',
  'snapshot',
  'revision',
  'version',
  'orgId',
  'role',
  'returnKey',
])
const ALLOWED_HOST_QUERY_KEYS: ReadonlySet<string> = new Set([
  'workspace',
  'company',
  'deal',
  'snapshot',
  'revision',
  'version',
  'returnKey',
  'dealChoice',
])
const FORBIDDEN_VALUE_SCHEME_RE = /^(?:https?:|\/\/|javascript:|data:|vbscript:|vault:)/i

export interface F1InvoiceOpenTarget {
  readonly kind: 'invoice'
  readonly dealUuid: string
  readonly invoiceId: string
  readonly orgId: string
  readonly role: string
  readonly snapshot: string
  readonly revision: string
  readonly version: 'v1'
}

export interface HostInvoiceRoute {
  readonly path: string
  readonly query: Record<string, string>
}

export interface F1ScopeDescriptor {
  readonly accountId: string | null
  readonly companyId: string | null
  readonly roleId: string | null
  readonly userId: string | null
  readonly sessionEpoch: number
  readonly mappingVersion?: number | null
}

export const F1_ALLOWED_LIST_FALLBACK_ROUTE = '/sales/deals' as const

export const F1_ALLOWED_READ_OPERATIONS = [
  'invoice.view',
  'invoice.list',
  'invoice.screen',
  'invoice.grid_window',
  'invoice.form_preview',
] as const

export type F1AllowedReadOperation = (typeof F1_ALLOWED_READ_OPERATIONS)[number]

export interface F1OrdinaryReadRequest {
  readonly callId: string
  readonly generation: number
  readonly scopeKey: string
  readonly receiver: 'form' | string
  readonly operation: F1AllowedReadOperation | string
  readonly target?: F1InvoiceOpenTarget | null
  readonly dealUuid?: string
  readonly cursor?: string
  readonly limit?: number
  readonly fields?: readonly string[]
}

export type F1ReadRejectReason =
  | 'command_forbidden'
  | 'plugin_action_forbidden'
  | 'receiver_forbidden'
  | 'unknown_operation'
  | 'invalid_request'
  | 'scope_mismatch'
  | 'generation_mismatch'
  | 'duplicate_call_id'

export type F1OrdinaryReadResponse =
  | {
      readonly status: 'ok'
      readonly callId: string
      readonly generation: number
      readonly receiver: 'form'
      readonly operation: F1AllowedReadOperation
      readonly data: unknown
    }
  | {
      readonly status: 'rejected'
      readonly callId: string
      readonly generation: number
      readonly receiver: 'form'
      readonly reason: F1ReadRejectReason
      readonly message: string
    }
  | {
      readonly status: 'receiver_unavailable'
      readonly callId: string
      readonly generation: number
      readonly receiver: 'form'
      readonly fallbackRoute: typeof F1_ALLOWED_LIST_FALLBACK_ROUTE
      readonly message: string
    }
  | {
      readonly status: 'cancelled'
      readonly callId: string
      readonly generation: number
      readonly receiver: 'form'
      readonly message: string
    }
  | {
      readonly status: 'error'
      readonly callId: string
      readonly generation: number
      readonly receiver: 'form'
      readonly code: string
      readonly httpStatus?: number
      readonly message: string
    }

export type F1ReadActionHandler = (
  request: F1OrdinaryReadRequest & {
    readonly receiver: 'form'
    readonly operation: F1AllowedReadOperation
  },
  signal: AbortSignal,
) => Promise<unknown>

export interface F1ReadRegistrationOptions {
  readonly scopeKey: string
  readonly generation: number
}

export interface F1ReadDispatchOptions {
  readonly signal?: AbortSignal
  readonly onDeliver?: (response: F1OrdinaryReadResponse) => void
  readonly onReceiverUnavailable?: (response: Extract<F1OrdinaryReadResponse, { status: 'receiver_unavailable' }>) => void
}

export interface F1ReadActionHost {
  register(handler: F1ReadActionHandler, options: F1ReadRegistrationOptions): () => void
  disconnect(reason?: string): void
  hasActiveReceiver(): boolean
  activeReceiverCount(): number
  pendingCallCount(): number
  dispatch(
    request: F1OrdinaryReadRequest,
    options?: F1ReadDispatchOptions,
  ): Promise<F1OrdinaryReadResponse | null>
}

export interface F1DealReturnContext {
  readonly version: 1
  readonly returnKey: string
  readonly source: 'sales.deals'
  readonly dealUuid: string
  readonly invoiceId: string
  readonly filterKey: string | null
  readonly page: number | null
  readonly scrollTop: number
  readonly scrollLeft: number
  readonly scopeKey: string
  readonly clientGeneration: number
  readonly savedAt: number
}

export interface F1ConfirmedDealLink {
  readonly dealUuid: string
  readonly orgId: string
  readonly role?: string
}

export type F1LinkConfirmResult =
  | { readonly status: 'ok'; readonly links: readonly F1ConfirmedDealLink[] }
  | { readonly status: 'not_found' }
  | { readonly status: 'forbidden' }
  | { readonly status: 'unavailable' }

export type F1InvoiceReadResult =
  | { readonly status: 'ok'; readonly target: F1InvoiceOpenTarget }
  | { readonly status: 'not_found' }
  | { readonly status: 'forbidden' }
  | { readonly status: 'conflict' }
  | { readonly status: 'unavailable' }

export type HostInvoiceResolution =
  | {
      readonly status: 'authorized'
      readonly target: F1InvoiceOpenTarget
      readonly dealUuid: string
      readonly invoiceId: string
      readonly returnContext: F1DealReturnContext | null
      readonly returnKeyStripped: boolean
      readonly removeFromHistory: false
      readonly fallback: 'none'
      readonly effectsCount: 0
    }
  | {
      readonly status: 'ambiguous_links'
      readonly invoiceId: string
      readonly choices: readonly F1ConfirmedDealLink[]
      readonly removeFromHistory: false
      readonly fallback: 'choice'
      readonly effectsCount: 0
    }
  | {
      readonly status:
        | 'module_disabled'
        | 'invalid_route'
        | 'forbidden_input'
        | 'not_found'
        | 'forbidden'
        | 'conflict'
        | 'company_mismatch'
        | 'scope_mismatch'
        | 'stale_generation'
        | 'unavailable'
      readonly removeFromHistory: boolean
      readonly fallback: 'list' | 'company_picker' | 'retry'
      readonly effectsCount: 0
    }

export interface HostInvoiceVerifier {
  confirmDealLinks(input: {
    readonly invoiceId: string
    readonly dealUuid: string | null
    readonly scope: F1ScopeDescriptor
    readonly clientGeneration: number
    readonly signal?: AbortSignal
  }): Promise<F1LinkConfirmResult>
  readInvoice(input: {
    readonly dealUuid: string
    readonly invoiceId: string
    readonly revision: string | null
    readonly snapshot: string | null
    readonly scope: F1ScopeDescriptor
    readonly clientGeneration: number
    readonly signal?: AbortSignal
  }): Promise<F1InvoiceReadResult>
}

let activeHostInvoiceVerifier: HostInvoiceVerifier | null = null

export function registerHostInvoiceVerifier(verifier: HostInvoiceVerifier | null): void {
  activeHostInvoiceVerifier = verifier
}

export function getHostInvoiceVerifier(): HostInvoiceVerifier | null {
  return activeHostInvoiceVerifier
}

function isSafeScalarToken(value: unknown, maxLen = 256): value is string {
  if (typeof value !== 'string') return false
  const trimmed = value.trim()
  if (!trimmed || trimmed !== value || value.length > maxLen) return false
  if (/[\u0000-\u001f\u007f\s\\]/.test(value)) return false
  if (FORBIDDEN_VALUE_SCHEME_RE.test(value)) return false
  if (value.includes('..') || /%2f|%5c/i.test(value)) return false
  return true
}

export function hasForbiddenF1PayloadKeys(value: unknown, seen = new WeakSet<object>()): boolean {
  if (typeof value === 'string') {
    return /^vault:\/\//i.test(value) || /^javascript:/i.test(value) || /^data:/i.test(value)
  }
  if (!value || typeof value !== 'object') return false
  if (seen.has(value)) return true
  seen.add(value)
  if (Array.isArray(value)) {
    return value.some((item) => hasForbiddenF1PayloadKeys(item, seen))
  }
  const proto = Object.getPrototypeOf(value)
  if (proto !== null && proto !== Object.prototype) return true
  for (const key of Object.keys(value)) {
    if (FORBIDDEN_PAYLOAD_KEYS.has(key.toLowerCase())) return true
    if (hasForbiddenF1PayloadKeys((value as Record<string, unknown>)[key], seen)) return true
  }
  return false
}

export function sanitizeReturnKey(raw: unknown): string | null {
  if (typeof raw !== 'string') return null
  if (!RETURN_KEY_RE.test(raw)) return null
  return raw
}

export function sanitizeFilterKey(raw: unknown): string | null {
  if (typeof raw !== 'string') return null
  if (!FILTER_KEY_RE.test(raw)) return null
  if (FORBIDDEN_VALUE_SCHEME_RE.test(raw) || raw.includes('/') || raw.includes('..')) return null
  return raw
}

export function buildF1ScopeKey(scope: F1ScopeDescriptor): string {
  const parts: Array<string | number | null> = [
    scope.accountId ?? null,
    scope.companyId ?? null,
    scope.roleId ?? null,
    scope.userId ?? null,
    scope.sessionEpoch,
  ]
  if (scope.mappingVersion !== undefined) {
    parts.push(scope.mappingVersion)
  }
  return JSON.stringify(parts)
}

export function parseF1InvoiceOpenTarget(raw: unknown): F1InvoiceOpenTarget | null {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null
  if (hasForbiddenF1PayloadKeys(raw)) return null
  const record = raw as Record<string, unknown>
  const keys = Object.keys(record)
  if (keys.length !== ALLOWED_OPEN_TARGET_KEYS.size) return null
  for (const key of keys) {
    if (!ALLOWED_OPEN_TARGET_KEYS.has(key)) return null
  }
  if (record.kind !== 'invoice') return null
  if (typeof record.dealUuid !== 'string' || !UUIDV7_RE.test(record.dealUuid)) return null
  if (typeof record.invoiceId !== 'string' || !INVOICE_ID_RE.test(record.invoiceId)) return null
  if (FORBIDDEN_PATH_SEGMENTS.has(record.invoiceId.toLowerCase())) return null
  if (!isSafeScalarToken(record.orgId)) return null
  if (!isSafeScalarToken(record.role)) return null
  if (!isSafeScalarToken(record.snapshot)) return null
  if (!isSafeScalarToken(record.revision)) return null
  if (record.version !== F1_CONTRACT_VERSION) return null
  return Object.freeze({
    kind: 'invoice',
    dealUuid: record.dealUuid,
    invoiceId: record.invoiceId,
    orgId: record.orgId,
    role: record.role,
    snapshot: record.snapshot,
    revision: record.revision,
    version: F1_CONTRACT_VERSION,
  })
}

export function parseHostInvoiceRoute(path: string): { invoiceId: string } | null {
  if (typeof path !== 'string' || !path.startsWith('/')) return null
  if (/[\u0000-\u001f\u007f\s\\?#]/.test(path)) return null
  if (path.includes('..') || /%2f|%5c/i.test(path)) return null
  const match = /^\/vertical\/aifina\/invoices\/([^/]+)\/?$/.exec(path)
  if (!match) return null
  let invoiceId = match[1]!
  try {
    invoiceId = decodeURIComponent(invoiceId)
  } catch {
    return null
  }
  if (!INVOICE_ID_RE.test(invoiceId)) return null
  if (FORBIDDEN_PATH_SEGMENTS.has(invoiceId.toLowerCase())) return null
  return { invoiceId }
}

export function isHostInvoicePath(path: string): boolean {
  const normalized = path.replace(/\/+$/, '') || '/'
  return (
    normalized === AIFINA_HOST_INVOICES_PREFIX ||
    normalized.startsWith(`${AIFINA_HOST_INVOICES_PREFIX}/`)
  )
}

export function isEmbedInvoicePath(path: string): boolean {
  const normalized = path.replace(/\/+$/, '') || '/'
  return normalized === AIFINA_EMBED_ROUTE || normalized.startsWith(`${AIFINA_EMBED_ROUTE}/`)
}

export function isHostInvoiceFormPath(path: string): boolean {
  const normalized = path.replace(/\/+$/, '') || '/'
  return /^\/vertical\/aifina\/invoices\/[^/]+\/form$/.test(normalized)
}

export function parseHostInvoiceFormRoute(path: string): { invoiceId: string } | null {
  if (typeof path !== 'string' || !path.startsWith('/')) return null
  if (/[\u0000-\u001f\u007f\s\\?#]/.test(path)) return null
  if (path.includes('..') || /%2f|%5c/i.test(path)) return null
  const match = /^\/vertical\/aifina\/invoices\/([^/]+)\/form\/?$/.exec(path)
  if (!match) return null
  let invoiceId = match[1]!
  try {
    invoiceId = decodeURIComponent(invoiceId)
  } catch {
    return null
  }
  if (!INVOICE_ID_RE.test(invoiceId)) return null
  if (FORBIDDEN_PATH_SEGMENTS.has(invoiceId.toLowerCase())) return null
  return { invoiceId }
}

export function buildHostInvoiceFormLocation(
  target: F1InvoiceOpenTarget,
  scope: { readonly accountId?: string | null; readonly companyId?: string | null },
  returnKey?: string | null,
): HostInvoiceRoute {
  const base = buildHostInvoiceLocation(target, scope, returnKey)
  return {
    path: `${base.path}/${AIFINA_HOST_INVOICE_FORM_SUFFIX}`,
    query: base.query,
  }
}

export interface HostInvoiceFormConversion {
  readonly route: HostInvoiceRoute
  readonly historyMode: 'replace'
  readonly strippedConfirmInvoice: boolean
  readonly strippedOtherKeys: boolean
  readonly effectsCount: 0
}

/**
 * Normalizes a legacy invoice/form address (`/app/accounting/invoices/{id}[/form]?...`) to the
 * single read-only F2 host target `/vertical/aifina/invoices/{id}/form`.
 * Explicitly strips `confirmInvoice` so F2 NEVER triggers a write command, intent, draft, or dispatch.
 */
export function convertEmbedInvoiceFormRouteToHost(
  rawPathOrUrl: string,
  options?: {
    readonly dealUuidFallback?: string
    readonly expectedOrgId?: string | null
    readonly expectedRoleId?: string | null
  },
): HostInvoiceFormConversion | null {
  if (typeof rawPathOrUrl !== 'string' || !rawPathOrUrl.startsWith('/')) return null
  if (rawPathOrUrl.startsWith('//')) return null
  if (/[\u0000-\u001f\u007f\s\\#]/.test(rawPathOrUrl)) return null
  if (rawPathOrUrl.includes('..') || /%2f|%5c/i.test(rawPathOrUrl)) return null

  const qIndex = rawPathOrUrl.indexOf('?')
  const rawPath = qIndex >= 0 ? rawPathOrUrl.slice(0, qIndex) : rawPathOrUrl
  const rawQuery = qIndex >= 0 ? rawPathOrUrl.slice(qIndex + 1) : ''

  let normalizedPath = rawPath.replace(/\/+$/, '') || '/'
  if (normalizedPath.endsWith(`/${AIFINA_HOST_INVOICE_FORM_SUFFIX}`)) {
    normalizedPath = normalizedPath.slice(0, -(AIFINA_HOST_INVOICE_FORM_SUFFIX.length + 1))
  }
  if (isHostInvoicePath(normalizedPath)) {
    const parsedHost = parseHostInvoiceRoute(normalizedPath)
    if (!parsedHost) return null
    normalizedPath = `${AIFINA_EMBED_ROUTE}/${encodeURIComponent(parsedHost.invoiceId)}`
  }

  let strippedConfirmInvoice = false
  let strippedOtherKeys = false
  const filteredParams = new URLSearchParams()
  if (rawQuery) {
    const params = new URLSearchParams(rawQuery)
    for (const [key, value] of params.entries()) {
      const lower = key.toLowerCase()
      if (lower === 'confirminvoice') {
        strippedConfirmInvoice = true
        continue
      }
      if (FORBIDDEN_PAYLOAD_KEYS.has(lower)) {
        return null
      }
      if (!ALLOWED_EMBED_QUERY_KEYS.has(key) && key !== 'deal' && key !== 'workspace' && key !== 'company') {
        strippedOtherKeys = true
        continue
      }
      if (key === 'deal') {
        filteredParams.set('dealUuid', value)
      } else if (key === 'workspace' || key === 'company') {
        // Scope comes from authoritative session bootstrap, not legacy query hints.
        strippedOtherKeys = true
      } else {
        filteredParams.set(key, value)
      }
    }
  }

  const rebuilt = filteredParams.toString()
    ? `${normalizedPath}?${filteredParams.toString()}`
    : normalizedPath
  const converted = convertEmbedInvoiceRouteToHost(rebuilt, options)
  if (!converted) return null

  return {
    route: {
      path: `${converted.path}/${AIFINA_HOST_INVOICE_FORM_SUFFIX}`,
      query: converted.query,
    },
    historyMode: 'replace',
    strippedConfirmInvoice,
    strippedOtherKeys,
    effectsCount: 0,
  }
}

export type HostInvoiceFormResolution =
  | (Extract<HostInvoiceResolution, { readonly status: 'authorized' }> & {
      readonly historyMode: 'push' | 'replace'
      readonly confirmInvoiceBlocked: boolean
      readonly intentsCreated: 0
      readonly draftsCreated: 0
      readonly leasesAcquired: 0
      readonly dispatchesSent: 0
    })
  | {
      readonly status:
        | Exclude<HostInvoiceResolution['status'], 'authorized'>
        | 'mapping_mismatch'
      readonly historyMode: 'replace'
      readonly confirmInvoiceBlocked: boolean
      readonly removeFromHistory: boolean
      readonly fallback: 'list' | 'company_picker' | 'retry' | 'choice'
      readonly effectsCount: 0
      readonly intentsCreated: 0
      readonly draftsCreated: 0
      readonly leasesAcquired: 0
      readonly dispatchesSent: 0
    }

/**
 * Resolves the dedicated F2 read-only draft-form route (`/vertical/aifina/invoices/{id}/form`)
 * with strict `m3` (`mappingVersion`) and generation checks. Guarantees zero writes, zero intents,
 * zero drafts, zero leases, and zero dispatches — even when `confirmInvoice` is supplied (`C40a`, `Z285`).
 */
export async function resolveHostInvoiceFormTarget(input: {
  readonly path: string
  readonly query: Readonly<Record<string, unknown>>
  readonly scope: F1ScopeDescriptor
  readonly expectedMappingVersion: number | null
  readonly clientGeneration: number
  readonly expectedOrgId?: string | null
  readonly expectedRoleId?: string | null
  readonly installedVerticals?: readonly string[]
  readonly verifier: HostInvoiceVerifier
  readonly isCurrent: () => boolean
  readonly signal?: AbortSignal
  readonly storage?: Storage | null
  readonly now?: number
}): Promise<HostInvoiceFormResolution> {
  const zeroEffects = {
    effectsCount: 0 as const,
    intentsCreated: 0 as const,
    draftsCreated: 0 as const,
    leasesAcquired: 0 as const,
    dispatchesSent: 0 as const,
  }
  const hasConfirmInvoice = Object.keys(input.query).some((k) => k.toLowerCase() === 'confirminvoice')
  if (
    input.expectedMappingVersion === null ||
    input.scope.mappingVersion === undefined ||
    input.scope.mappingVersion === null ||
    input.scope.mappingVersion !== input.expectedMappingVersion
  ) {
    return {
      status: 'mapping_mismatch',
      historyMode: 'replace',
      confirmInvoiceBlocked: hasConfirmInvoice,
      removeFromHistory: true,
      fallback: 'company_picker',
      ...zeroEffects,
    }
  }

  const parsedForm = parseHostInvoiceFormRoute(input.path)
  if (!parsedForm) {
    return {
      status: 'invalid_route',
      historyMode: 'replace',
      confirmInvoiceBlocked: hasConfirmInvoice,
      removeFromHistory: true,
      fallback: 'list',
      ...zeroEffects,
    }
  }

  const cleanedQuery: Record<string, unknown> = {}
  for (const key of Object.keys(input.query)) {
    if (key.toLowerCase() === 'confirminvoice') continue
    cleanedQuery[key] = input.query[key]
  }

  const basePath = `${AIFINA_HOST_INVOICES_PREFIX}/${encodeURIComponent(parsedForm.invoiceId)}`
  const baseRes = await resolveHostInvoiceTarget({
    ...input,
    path: basePath,
    query: cleanedQuery,
    isCurrent: () =>
      input.isCurrent() &&
      input.scope.mappingVersion === input.expectedMappingVersion,
  })

  if (baseRes.status !== 'authorized') {
    return {
      status: baseRes.status,
      historyMode: 'replace',
      confirmInvoiceBlocked: hasConfirmInvoice,
      removeFromHistory: baseRes.removeFromHistory,
      fallback: baseRes.fallback,
      ...zeroEffects,
    }
  }

  return {
    ...baseRes,
    historyMode: hasConfirmInvoice || baseRes.returnKeyStripped ? 'replace' : 'push',
    confirmInvoiceBlocked: hasConfirmInvoice,
    ...zeroEffects,
  }
}

export function convertEmbedInvoiceRouteToHost(
  rawPathOrUrl: string,
  options?: {
    readonly dealUuidFallback?: string
    readonly expectedOrgId?: string | null
    readonly expectedRoleId?: string | null
  },
): HostInvoiceRoute | null {
  if (typeof rawPathOrUrl !== 'string' || !rawPathOrUrl.startsWith('/')) return null
  if (rawPathOrUrl.startsWith('//')) return null
  if (/[\u0000-\u001f\u007f\s\\#]/.test(rawPathOrUrl)) return null
  if (rawPathOrUrl.includes('..') || /%2f|%5c/i.test(rawPathOrUrl)) return null
  const qIndex = rawPathOrUrl.indexOf('?')
  const pathPart = qIndex >= 0 ? rawPathOrUrl.slice(0, qIndex) : rawPathOrUrl
  const queryPart = qIndex >= 0 ? rawPathOrUrl.slice(qIndex + 1) : ''

  let pathInvoiceId: string | null = null
  const trimmedPath = pathPart.length > 1 ? pathPart.replace(/\/+$/, '') : pathPart
  if (trimmedPath !== AIFINA_EMBED_ROUTE) {
    if (!trimmedPath.startsWith(`${AIFINA_EMBED_ROUTE}/`)) return null
    const rest = trimmedPath.slice(AIFINA_EMBED_ROUTE.length + 1)
    if (rest.includes('/')) return null
    if (FORBIDDEN_PATH_SEGMENTS.has(rest.toLowerCase())) return null
    if (!INVOICE_ID_RE.test(rest)) return null
    pathInvoiceId = rest
  }

  const parsed = new Map<string, string>()
  if (queryPart) {
    const params = new URLSearchParams(queryPart)
    for (const [key, value] of params.entries()) {
      if (parsed.has(key)) return null
      if (FORBIDDEN_PAYLOAD_KEYS.has(key.toLowerCase())) return null
      if (!ALLOWED_EMBED_QUERY_KEYS.has(key)) return null
      if (!isSafeScalarToken(value)) return null
      parsed.set(key, value)
    }
  }

  const queryInvoiceId = parsed.get('invoiceId') ?? null
  if (queryInvoiceId && (!INVOICE_ID_RE.test(queryInvoiceId) || FORBIDDEN_PATH_SEGMENTS.has(queryInvoiceId.toLowerCase()))) {
    return null
  }
  if (pathInvoiceId && queryInvoiceId && pathInvoiceId !== queryInvoiceId) return null
  const invoiceId = pathInvoiceId ?? queryInvoiceId
  if (!invoiceId) return null

  const queryDeal = parsed.get('dealUuid') ?? null
  const fallbackDeal = options?.dealUuidFallback ?? null
  if (queryDeal && !UUIDV7_RE.test(queryDeal)) return null
  if (fallbackDeal && !UUIDV7_RE.test(fallbackDeal)) return null
  if (queryDeal && fallbackDeal && queryDeal !== fallbackDeal) return null
  const dealUuid = queryDeal ?? fallbackDeal

  const orgId = parsed.get('orgId') ?? null
  if (orgId && options?.expectedOrgId && orgId !== options.expectedOrgId) return null
  const role = parsed.get('role') ?? null
  if (role && options?.expectedRoleId && role !== options.expectedRoleId) return null

  const version = parsed.get('version') ?? F1_CONTRACT_VERSION
  if (version !== F1_CONTRACT_VERSION) return null

  const query: Record<string, string> = { version: F1_CONTRACT_VERSION }
  if (dealUuid) query.deal = dealUuid
  const snapshot = parsed.get('snapshot')
  if (snapshot) query.snapshot = snapshot
  const revision = parsed.get('revision')
  if (revision) query.revision = revision
  const returnKeyRaw = parsed.get('returnKey')
  if (returnKeyRaw !== undefined) {
    const cleanKey = sanitizeReturnKey(returnKeyRaw)
    if (!cleanKey) return null
    query.returnKey = cleanKey
  }

  return {
    path: `${AIFINA_HOST_INVOICES_PREFIX}/${encodeURIComponent(invoiceId)}`,
    query,
  }
}

export function buildHostInvoiceLocation(
  target: F1InvoiceOpenTarget,
  scope: { readonly accountId?: string | null; readonly companyId?: string | null },
  returnKey?: string | null,
): HostInvoiceRoute {
  const query: Record<string, string> = {
    deal: target.dealUuid,
    snapshot: target.snapshot,
    revision: target.revision,
    version: target.version,
  }
  if (scope.accountId) query.workspace = scope.accountId
  if (scope.companyId) query.company = scope.companyId
  const cleanReturn = sanitizeReturnKey(returnKey)
  if (cleanReturn) query.returnKey = cleanReturn
  return {
    path: `${AIFINA_HOST_INVOICES_PREFIX}/${encodeURIComponent(target.invoiceId)}`,
    query,
  }
}

export function sanitizeHostInvoiceQuery(rawQuery: Readonly<Record<string, unknown>>): {
  query: Record<string, string>
  stripped: boolean
  invalidDealUuid: boolean
  forbiddenInput: boolean
} {
  const query: Record<string, string> = {}
  let stripped = false
  let invalidDealUuid = false
  let forbiddenInput = false
  for (const key of Object.keys(rawQuery)) {
    const value = rawQuery[key]
    if (FORBIDDEN_PAYLOAD_KEYS.has(key.toLowerCase())) {
      stripped = true
      forbiddenInput = true
      continue
    }
    if (!ALLOWED_HOST_QUERY_KEYS.has(key)) {
      stripped = true
      continue
    }
    if (typeof value !== 'string' || !isSafeScalarToken(value)) {
      stripped = true
      if (key === 'deal') invalidDealUuid = true
      continue
    }
    if (key === 'returnKey') {
      const clean = sanitizeReturnKey(value)
      if (!clean) {
        stripped = true
        continue
      }
      query.returnKey = clean
      continue
    }
    if (key === 'deal') {
      if (!UUIDV7_RE.test(value)) {
        stripped = true
        invalidDealUuid = true
        continue
      }
      query.deal = value
      continue
    }
    if (key === 'version' && value !== F1_CONTRACT_VERSION) {
      stripped = true
      continue
    }
    if (key === 'dealChoice' && value !== 'required') {
      stripped = true
      continue
    }
    query[key] = value
  }
  return { query, stripped, invalidDealUuid, forbiddenInput }
}

function defaultSessionStorage(): Storage | null {
  if (typeof window === 'undefined') return null
  try {
    return window.sessionStorage
  } catch {
    return null
  }
}

export function saveDealReturnContext(
  input: {
    readonly returnKey: string
    readonly dealUuid: string
    readonly invoiceId: string
    readonly filterKey?: string | null
    readonly page?: number | null
    readonly scrollTop?: number
    readonly scrollLeft?: number
    readonly scope: F1ScopeDescriptor
    readonly clientGeneration: number
    readonly now?: number
  },
  storage: Storage | null = defaultSessionStorage(),
): F1DealReturnContext | null {
  const returnKey = sanitizeReturnKey(input.returnKey)
  if (!returnKey) return null
  if (!UUIDV7_RE.test(input.dealUuid)) return null
  if (!INVOICE_ID_RE.test(input.invoiceId) || FORBIDDEN_PATH_SEGMENTS.has(input.invoiceId.toLowerCase())) {
    return null
  }
  const filterKey = input.filterKey === undefined || input.filterKey === null ? null : sanitizeFilterKey(input.filterKey)
  if (input.filterKey !== undefined && input.filterKey !== null && !filterKey) return null
  const page =
    typeof input.page === 'number' && Number.isInteger(input.page) && input.page >= 1 && input.page <= 10_000
      ? input.page
      : null
  const scrollTop =
    typeof input.scrollTop === 'number' && Number.isFinite(input.scrollTop) && input.scrollTop >= 0
      ? input.scrollTop
      : 0
  const scrollLeft =
    typeof input.scrollLeft === 'number' && Number.isFinite(input.scrollLeft) && input.scrollLeft >= 0
      ? input.scrollLeft
      : 0

  const record: F1DealReturnContext = Object.freeze({
    version: 1,
    returnKey,
    source: 'sales.deals',
    dealUuid: input.dealUuid,
    invoiceId: input.invoiceId,
    filterKey,
    page,
    scrollTop,
    scrollLeft,
    scopeKey: buildF1ScopeKey(input.scope),
    clientGeneration: input.clientGeneration,
    savedAt: input.now ?? Date.now(),
  })
  if (storage) {
    storage.setItem(RETURN_STORAGE_PREFIX + returnKey, JSON.stringify(record))
  }
  return record
}

export function readDealReturnContext(
  returnKeyRaw: unknown,
  scope: F1ScopeDescriptor,
  expectedGeneration: number,
  options?: {
    readonly dealUuid?: string
    readonly invoiceId?: string
    readonly now?: number
    readonly storage?: Storage | null
  },
): F1DealReturnContext | null {
  const storage = options?.storage === undefined ? defaultSessionStorage() : options.storage
  const returnKey = sanitizeReturnKey(returnKeyRaw)
  if (!returnKey || !storage) return null
  const storageKey = RETURN_STORAGE_PREFIX + returnKey
  const raw = storage.getItem(storageKey)
  if (!raw) return null
  let parsed: unknown
  try {
    parsed = JSON.parse(raw)
  } catch {
    storage.removeItem(storageKey)
    return null
  }
  if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed) || hasForbiddenF1PayloadKeys(parsed)) {
    storage.removeItem(storageKey)
    return null
  }
  const rec = parsed as Record<string, unknown>
  const now = options?.now ?? Date.now()
  const expectedScopeKey = buildF1ScopeKey(scope)
  if (
    rec.version !== 1 ||
    rec.returnKey !== returnKey ||
    rec.source !== 'sales.deals' ||
    typeof rec.dealUuid !== 'string' ||
    !UUIDV7_RE.test(rec.dealUuid) ||
    typeof rec.invoiceId !== 'string' ||
    !INVOICE_ID_RE.test(rec.invoiceId) ||
    rec.scopeKey !== expectedScopeKey ||
    rec.clientGeneration !== expectedGeneration ||
    typeof rec.savedAt !== 'number' ||
    !Number.isFinite(rec.savedAt) ||
    now - rec.savedAt > RETURN_TTL_MS ||
    now + 5_000 < rec.savedAt
  ) {
    storage.removeItem(storageKey)
    return null
  }
  if (options?.dealUuid && rec.dealUuid !== options.dealUuid) {
    storage.removeItem(storageKey)
    return null
  }
  if (options?.invoiceId && rec.invoiceId !== options.invoiceId) {
    storage.removeItem(storageKey)
    return null
  }
  const filterKey = rec.filterKey === null ? null : sanitizeFilterKey(rec.filterKey)
  if (rec.filterKey !== null && !filterKey) {
    storage.removeItem(storageKey)
    return null
  }
  const page =
    rec.page === null || (typeof rec.page === 'number' && Number.isInteger(rec.page) && rec.page >= 1 && rec.page <= 10_000)
      ? (rec.page as number | null)
      : null
  const scrollTop = typeof rec.scrollTop === 'number' && Number.isFinite(rec.scrollTop) && rec.scrollTop >= 0 ? rec.scrollTop : 0
  const scrollLeft = typeof rec.scrollLeft === 'number' && Number.isFinite(rec.scrollLeft) && rec.scrollLeft >= 0 ? rec.scrollLeft : 0
  return Object.freeze({
    version: 1,
    returnKey,
    source: 'sales.deals',
    dealUuid: rec.dealUuid,
    invoiceId: rec.invoiceId,
    filterKey,
    page,
    scrollTop,
    scrollLeft,
    scopeKey: expectedScopeKey,
    clientGeneration: expectedGeneration,
    savedAt: rec.savedAt,
  })
}

export function clearDealReturnContext(
  returnKeyRaw: unknown,
  storage: Storage | null = defaultSessionStorage(),
): void {
  const returnKey = sanitizeReturnKey(returnKeyRaw)
  if (!returnKey || !storage) return
  storage.removeItem(RETURN_STORAGE_PREFIX + returnKey)
}

export function clearAllDealReturnContexts(
  storage: Storage | null = defaultSessionStorage(),
): void {
  if (!storage) return
  const keysToDelete: string[] = []
  for (let i = 0; i < storage.length; i++) {
    const key = storage.key(i)
    if (key && key.startsWith(RETURN_STORAGE_PREFIX)) {
      keysToDelete.push(key)
    }
  }
  for (const key of keysToDelete) {
    storage.removeItem(key)
  }
}

export function sanitizeExternalReturnParam(raw: unknown): string | null {
  if (typeof raw !== 'string') return null
  const trimmed = raw.trim()
  if (!trimmed) return null
  // External origins, protocol-relative, non-http schemes, traversal, and fragments are strictly forbidden.
  if (FORBIDDEN_VALUE_SCHEME_RE.test(trimmed)) return null
  if (!trimmed.startsWith('/') || trimmed.startsWith('//')) return null
  if (/[\u0000-\u001f\u007f\s\\]/.test(trimmed) || trimmed.includes('..') || /%2f|%5c/i.test(trimmed)) {
    return null
  }
  return trimmed
}

export async function resolveHostInvoiceTarget(input: {
  readonly path: string
  readonly query: Readonly<Record<string, unknown>>
  readonly scope: F1ScopeDescriptor
  readonly clientGeneration: number
  readonly expectedOrgId?: string | null
  readonly expectedRoleId?: string | null
  readonly installedVerticals?: readonly string[]
  readonly verifier: HostInvoiceVerifier
  readonly isCurrent: () => boolean
  readonly signal?: AbortSignal
  readonly storage?: Storage | null
  readonly now?: number
}): Promise<HostInvoiceResolution> {
  if (!routeInstalled(input.path, input.installedVerticals)) {
    return { status: 'module_disabled', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
  }
  const parsedRoute = parseHostInvoiceRoute(input.path)
  if (!parsedRoute) {
    return { status: 'invalid_route', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
  }
  const sanitized = sanitizeHostInvoiceQuery(input.query)
  if (sanitized.forbiddenInput) {
    return { status: 'forbidden_input', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
  }
  if (sanitized.invalidDealUuid) {
    return { status: 'invalid_route', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
  }
  const rawReturnPresent = Object.hasOwn(input.query, 'returnKey') && input.query.returnKey !== undefined
  const cleanReturnKey = sanitized.query.returnKey ?? null
  let returnKeyStripped = rawReturnPresent && !cleanReturnKey
  const requestedDealUuid = sanitized.query.deal ?? null
  const requestedRevision = sanitized.query.revision ?? null
  const requestedSnapshot = sanitized.query.snapshot ?? null

  const linkRes = await input.verifier.confirmDealLinks({
    invoiceId: parsedRoute.invoiceId,
    dealUuid: requestedDealUuid,
    scope: input.scope,
    clientGeneration: input.clientGeneration,
    signal: input.signal,
  })
  if (!input.isCurrent()) {
    return { status: 'stale_generation', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
  }
  if (linkRes.status === 'forbidden') {
    return { status: 'forbidden', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
  }
  if (linkRes.status === 'unavailable') {
    return { status: 'unavailable', removeFromHistory: false, fallback: 'retry', effectsCount: 0 }
  }
  if (linkRes.status === 'not_found' || linkRes.links.length === 0) {
    return { status: 'not_found', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
  }

  const expectedOrg = input.expectedOrgId ?? input.scope.companyId
  const sameCompanyLinks = expectedOrg
    ? linkRes.links.filter((link) => link.orgId === expectedOrg)
    : [...linkRes.links]
  const foreignLinks = expectedOrg
    ? linkRes.links.filter((link) => link.orgId !== expectedOrg)
    : []

  if (requestedDealUuid) {
    const foreignMatch = foreignLinks.find((link) => link.dealUuid === requestedDealUuid)
    if (foreignMatch) {
      return { status: 'company_mismatch', removeFromHistory: true, fallback: 'company_picker', effectsCount: 0 }
    }
  }

  if (sameCompanyLinks.length === 0) {
    return { status: 'company_mismatch', removeFromHistory: true, fallback: 'company_picker', effectsCount: 0 }
  }

  let confirmed: F1ConfirmedDealLink
  if (requestedDealUuid) {
    const matched = sameCompanyLinks.filter((link) => link.dealUuid === requestedDealUuid)
    if (matched.length === 0) {
      return { status: 'not_found', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
    }
    if (matched.length > 1) {
      return {
        status: 'ambiguous_links',
        invoiceId: parsedRoute.invoiceId,
        choices: matched,
        removeFromHistory: false,
        fallback: 'choice',
        effectsCount: 0,
      }
    }
    confirmed = matched[0]!
  } else if (sameCompanyLinks.length === 1) {
    if (foreignLinks.length > 0) {
      return { status: 'company_mismatch', removeFromHistory: true, fallback: 'company_picker', effectsCount: 0 }
    }
    confirmed = sameCompanyLinks[0]!
  } else {
    return {
      status: 'ambiguous_links',
      invoiceId: parsedRoute.invoiceId,
      choices: sameCompanyLinks,
      removeFromHistory: false,
      fallback: 'choice',
      effectsCount: 0,
    }
  }

  if (!UUIDV7_RE.test(confirmed.dealUuid)) {
    return { status: 'invalid_route', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
  }

  const readRes = await input.verifier.readInvoice({
    dealUuid: confirmed.dealUuid,
    invoiceId: parsedRoute.invoiceId,
    revision: requestedRevision,
    snapshot: requestedSnapshot,
    scope: input.scope,
    clientGeneration: input.clientGeneration,
    signal: input.signal,
  })
  if (!input.isCurrent()) {
    return { status: 'stale_generation', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
  }
  if (readRes.status === 'not_found') {
    return { status: 'not_found', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
  }
  if (readRes.status === 'forbidden') {
    return { status: 'forbidden', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
  }
  if (readRes.status === 'conflict') {
    return { status: 'conflict', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
  }
  if (readRes.status === 'unavailable') {
    return { status: 'unavailable', removeFromHistory: false, fallback: 'retry', effectsCount: 0 }
  }

  const target = parseF1InvoiceOpenTarget(readRes.target)
  if (!target) {
    return { status: 'scope_mismatch', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
  }
  if (target.dealUuid !== confirmed.dealUuid || target.invoiceId !== parsedRoute.invoiceId) {
    return { status: 'scope_mismatch', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
  }
  if (expectedOrg && target.orgId !== expectedOrg) {
    return { status: 'company_mismatch', removeFromHistory: true, fallback: 'company_picker', effectsCount: 0 }
  }
  const expectedRole = input.expectedRoleId ?? input.scope.roleId
  if (expectedRole && target.role !== expectedRole) {
    return { status: 'scope_mismatch', removeFromHistory: true, fallback: 'list', effectsCount: 0 }
  }

  let returnContext: F1DealReturnContext | null = null
  if (cleanReturnKey) {
    returnContext = readDealReturnContext(cleanReturnKey, input.scope, input.clientGeneration, {
      dealUuid: confirmed.dealUuid,
      invoiceId: parsedRoute.invoiceId,
      now: input.now,
      storage: input.storage,
    })
    if (!returnContext) returnKeyStripped = true
  }

  return {
    status: 'authorized',
    target,
    dealUuid: confirmed.dealUuid,
    invoiceId: parsedRoute.invoiceId,
    returnContext,
    returnKeyStripped,
    removeFromHistory: false,
    fallback: 'none',
    effectsCount: 0,
  }
}

declare const __FLEXCRM_VERTICALS__: string[]
const installed = typeof __FLEXCRM_VERTICALS__ === 'undefined' ? [] : __FLEXCRM_VERTICALS__

export function routeInstalled(path: string, names: readonly string[] = installed) {
  const match = /^\/vertical\/([^/?#]+)/.exec(path)
  return !match || names.includes(match[1]!)
}

// The server supplies the role-specific subset. A build may ship an even smaller set.
export function installedNavigation(nav: ShellBootstrap['navigation'], names = installed) {
  const keep = ({ route }: { route?: string }) => !route || routeInstalled(route, names)
  function filter(entries: SidebarEntry[]): SidebarEntry[] {
    return entries.filter(keep).flatMap((entry) => {
      const item = { ...entry }
      // F1 accounting entry never exposes standalone quick-create commands in the host menu (C29, Z274).
      if (item.id === 'aifina_main_nav' || (item.route && /^\/vertical\/aifina(?:\/|$)/.test(item.route))) {
        delete item.quick_create
      }
      if (item.children) item.children = filter(item.children)
      if (item.type === 'group' && !item.children?.length) return []
      if (item.top_menu)
        item.top_menu = item.top_menu
          .filter(keep)
          .map((link) => (link.children ? { ...link, children: link.children.filter(keep) } : link))
      if (item.workspace_rail)
        item.workspace_rail = {
          ...item.workspace_rail,
          tabs: item.workspace_rail.tabs.filter(keep),
        }
      return [item]
    })
  }
  const sidebar = filter(nav.sidebar)
  const fallback = flattenSidebarItems(sidebar).find((item) => item.route)?.route
  return {
    sidebar,
    default_route: routeInstalled(nav.default_route, names)
      ? nav.default_route
      : (fallback ?? '/messenger/chats'),
  }
}
