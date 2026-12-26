import type { Component } from 'vue'

export const F1_HOST_ADAPTER_VERSION = 'v1' as const
export const F1_MANIFEST_SCHEMA_VERSION = '2.0' as const
export const F1_UI_SCHEMA_VERSION = 'aifina.ui/v2' as const
export const F1_TRANSPORT_VERSION = 'v1' as const
export const F1_STANDALONE_ENTRY_PATH = '/app/accounting/invoices' as const
export const F1_ADAPTER_UNSUPPORTED_ERROR_CODE =
  'vertical_host.aifina_adapter_version_unsupported' as const

export const F1_ENABLED_PLACEMENTS = [
  'aifina_main_nav',
  'aifina_deal_postings_tab',
] as const

export type F1EnabledPlacement = (typeof F1_ENABLED_PLACEMENTS)[number]

export interface F1HostVersionTuple {
  readonly adapterVersion: string
  readonly manifestSchemaVersion: string
  readonly uiSchemaVersion: string
  readonly transportVersion: string
}

export const F1_SUPPORTED_VERSIONS: F1HostVersionTuple = Object.freeze({
  adapterVersion: F1_HOST_ADAPTER_VERSION,
  manifestSchemaVersion: F1_MANIFEST_SCHEMA_VERSION,
  uiSchemaVersion: F1_UI_SCHEMA_VERSION,
  transportVersion: F1_TRANSPORT_VERSION,
})

export const F1_FORBIDDEN_COMMAND_NAMES: ReadonlySet<string> = new Set([
  'new_receipt',
  'create_invoice',
  'create_document',
  'post_entry',
  'edit_invoice',
  'delete_invoice',
  'ledger.manual_memo',
  'aifina_create_payment_order_draft',
])

export type F1VersionCheckResult =
  | { readonly compatible: true; readonly versions: F1HostVersionTuple }
  | {
      readonly compatible: false
      readonly errorCode: typeof F1_ADAPTER_UNSUPPORTED_ERROR_CODE
      readonly mismatchedKeys: readonly string[]
      readonly fallback: 'standalone_entry_without_ticket'
      readonly message: string
    }

export interface F1HostModuleShape {
  readonly F1_SUPPORTED_VERSIONS?: Partial<F1HostVersionTuple>
  readonly F1AccountingReadView?: Component
  readonly F1_STANDALONE_ENTRY_PATH?: string
  readonly loadF1AccountingReadView?: () => Promise<Component>
}

export interface F1ReadTransportPort {
  getInvoiceScreen(
    input: { readonly version: 'aifina.ui/v2' },
    signal?: AbortSignal,
  ): Promise<unknown>
  listInvoices(
    input: {
      readonly dealUuid: string
      readonly version: 'v1'
      readonly cursor?: string
      readonly limit?: number
    },
    signal?: AbortSignal,
  ): Promise<unknown>
  getInvoice(
    input: {
      readonly dealUuid: string
      readonly invoiceId: string
      readonly version: 'v1'
      readonly revision?: string
      readonly snapshot?: string
    },
    signal?: AbortSignal,
  ): Promise<unknown>
  gridWindow(
    input: {
      readonly dealUuid: string
      readonly version?: 'v1'
      readonly snapshot?: string
      readonly cursor?: string
      readonly limit?: number
    },
    signal?: AbortSignal,
  ): Promise<unknown>
  formPreview(
    input: {
      readonly dealUuid: string
      readonly invoiceId: string
      readonly version?: 'v1'
      readonly snapshot?: string
      readonly revision?: string
      readonly fields?: readonly string[]
    },
    signal?: AbortSignal,
  ): Promise<unknown>
}

const VERSION_KEYS: readonly (keyof F1HostVersionTuple)[] = [
  'adapterVersion',
  'manifestSchemaVersion',
  'uiSchemaVersion',
  'transportVersion',
]

let registeredServerVersions: Partial<F1HostVersionTuple> | null = null
let registeredTransport: F1ReadTransportPort | null = null

export function registerF1ServerVersions(versions: Partial<F1HostVersionTuple> | null): void {
  registeredServerVersions = versions ? { ...versions } : null
}

export function getF1ServerVersions(): Partial<F1HostVersionTuple> | null {
  return registeredServerVersions ? { ...registeredServerVersions } : null
}

export function registerF1HostTransport(transport: F1ReadTransportPort | null): void {
  registeredTransport = transport
}

export function getF1HostTransport(): F1ReadTransportPort | null {
  return registeredTransport
}

export function validateF1HostVersions(
  candidate: Partial<F1HostVersionTuple> | null | undefined,
  expected: F1HostVersionTuple = F1_SUPPORTED_VERSIONS,
): F1VersionCheckResult {
  if (!candidate || typeof candidate !== 'object') {
    return Object.freeze({
      compatible: false,
      errorCode: F1_ADAPTER_UNSUPPORTED_ERROR_CODE,
      mismatchedKeys: [...VERSION_KEYS],
      fallback: 'standalone_entry_without_ticket',
      message:
        'Версия модуля бухгалтерии несовместима с текущей версией CRM. Встроенный раздел временно закрыт.',
    })
  }

  const mismatchedKeys: string[] = []
  for (const key of VERSION_KEYS) {
    const value = candidate[key]
    if (typeof value !== 'string' || !value.trim() || value !== expected[key]) {
      mismatchedKeys.push(key)
    }
  }

  if (mismatchedKeys.length > 0) {
    return Object.freeze({
      compatible: false,
      errorCode: F1_ADAPTER_UNSUPPORTED_ERROR_CODE,
      mismatchedKeys,
      fallback: 'standalone_entry_without_ticket',
      message:
        'Версия модуля бухгалтерии несовместима с текущей версией CRM. Встроенный раздел временно закрыт.',
    })
  }

  return Object.freeze({
    compatible: true,
    versions: Object.freeze({
      adapterVersion: candidate.adapterVersion!,
      manifestSchemaVersion: candidate.manifestSchemaVersion!,
      uiSchemaVersion: candidate.uiSchemaVersion!,
      transportVersion: candidate.transportVersion!,
    }),
  })
}

export function validateF1HostModule(
  mod: unknown,
  expected: F1HostVersionTuple = F1_SUPPORTED_VERSIONS,
):
  | { readonly compatible: true; readonly component: Component; readonly versions: F1HostVersionTuple }
  | {
      readonly compatible: false
      readonly errorCode: typeof F1_ADAPTER_UNSUPPORTED_ERROR_CODE
      readonly mismatchedKeys: readonly string[]
      readonly fallback: 'standalone_entry_without_ticket'
      readonly message: string
    } {
  if (!mod || typeof mod !== 'object') {
    const failed = validateF1HostVersions(null, expected)
    return failed.compatible
      ? {
          compatible: false,
          errorCode: F1_ADAPTER_UNSUPPORTED_ERROR_CODE,
          mismatchedKeys: [...VERSION_KEYS],
          fallback: 'standalone_entry_without_ticket',
          message:
            'Версия модуля бухгалтерии несовместима с текущей версией CRM. Встроенный раздел временно закрыт.',
        }
      : failed
  }
  const candidate = mod as F1HostModuleShape
  const versionCheck = validateF1HostVersions(candidate.F1_SUPPORTED_VERSIONS, expected)
  if (!versionCheck.compatible) {
    return versionCheck
  }
  const view = candidate.F1AccountingReadView
  if (!view || (typeof view !== 'object' && typeof view !== 'function')) {
    return Object.freeze({
      compatible: false,
      errorCode: F1_ADAPTER_UNSUPPORTED_ERROR_CODE,
      mismatchedKeys: ['F1AccountingReadView'],
      fallback: 'standalone_entry_without_ticket',
      message:
        'Версия модуля бухгалтерии несовместима с текущей версией CRM. Встроенный раздел временно закрыт.',
    })
  }
  return Object.freeze({
    compatible: true,
    component: view,
    versions: versionCheck.versions,
  })
}

/**
 * Ensures the standalone entry link never carries a sibling ticket, assertion,
 * query token, fragment secret, or external origin (C23 standalone login only).
 */
export function resolveSafeStandaloneEntryUrl(raw?: string | null): string {
  if (typeof raw !== 'string') return F1_STANDALONE_ENTRY_PATH
  const trimmed = raw.trim()
  if (!trimmed) return F1_STANDALONE_ENTRY_PATH
  if (trimmed.startsWith('//') || /^[a-z][a-z0-9+.-]*:/i.test(trimmed)) {
    return F1_STANDALONE_ENTRY_PATH
  }
  if (!trimmed.startsWith('/app/')) return F1_STANDALONE_ENTRY_PATH
  if (/[\u0000-\u001f\u007f\s\\?#]/.test(trimmed) || trimmed.includes('..') || /%2f|%5c/i.test(trimmed)) {
    return F1_STANDALONE_ENTRY_PATH
  }
  return trimmed
}

/**
 * Fail-closed read-only transport used when no live F1 server gateway adapter is registered.
 * Exposes zero write/command operations and returns no synthetic business data.
 */
export function createFailClosedF1Transport(): F1ReadTransportPort {
  const fail = () => {
    const err = new Error('Шлюз чтения Aifina недоступен.') as Error & { code: string; status: number }
    err.code = 'receiver_missing'
    err.status = 503
    return Promise.reject(err)
  }
  return Object.freeze({
    getInvoiceScreen: fail,
    listInvoices: fail,
    getInvoice: fail,
    gridWindow: fail,
    formPreview: fail,
  })
}
