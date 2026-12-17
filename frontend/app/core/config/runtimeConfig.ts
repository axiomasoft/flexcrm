import * as v from 'valibot'

export const RuntimeConfigSchema = v.object({
  schemaVersion: v.optional(v.string(), 'runtime-config/v1'),
  apiBaseUrl: v.optional(v.string(), ''),
  apiMode: v.optional(v.picklist(['live', 'mock']), 'live'),
  localWorkspace: v.optional(v.boolean(), false),
  tenantResolution: v.optional(v.picklist(['subdomain', 'session']), 'subdomain'),
  baseDomain: v.optional(v.string(), 'flex1.ru'),
  uiVersion: v.optional(v.string(), '0.1.0'),
})

export type RuntimeConfig = v.InferOutput<typeof RuntimeConfigSchema>

export const DEFAULT_RUNTIME_CONFIG: RuntimeConfig = {
  schemaVersion: 'runtime-config/v1',
  apiBaseUrl: '',
  apiMode: 'mock',
  localWorkspace: false,
  tenantResolution: 'subdomain',
  baseDomain: 'flex1.ru',
  uiVersion: '0.1.0',
}

/**
 * Extracts a tenant subdomain hint from `hostname` (e.g. `buro-sever.flex1.ru` -> `buro-sever`).
 * Never treated as an authorization proof; backend enforces session/token tenant binding.
 */
export function resolveTenantSubdomain(hostname: string, config: RuntimeConfig): string | null {
  if (config.tenantResolution !== 'subdomain') return null
  const host = hostname.trim().toLowerCase().split(':')[0] ?? ''
  if (!host || host === 'localhost' || /^\d+\.\d+\.\d+\.\d+$/.test(host)) return null

  const suffixes = [`.${config.baseDomain.toLowerCase()}`, '.flexcrm.localhost']
  for (const suffix of suffixes) {
    if (host.endsWith(suffix) && host.length > suffix.length) {
      const sub = host.slice(0, -suffix.length)
      if (sub && !['app', 'admin', 'id', 'www'].includes(sub) && /^[a-z0-9-]+$/.test(sub)) {
        return sub
      }
    }
  }
  return null
}

/**
 * Fetches `/runtime-config.json` with `no-store` caching and validates against Valibot schema.
 */
export async function loadRuntimeConfig(): Promise<RuntimeConfig> {
  if (typeof window === 'undefined') return DEFAULT_RUNTIME_CONFIG
  const closed: RuntimeConfig = { ...DEFAULT_RUNTIME_CONFIG, apiMode: 'live' }
  try {
    const res = await fetch('/runtime-config.json', { cache: 'no-store', redirect: 'error' })
    if (!res.ok) return closed
    const raw: unknown = await res.json()
    return v.parse(RuntimeConfigSchema, raw)
  } catch {
    return closed
  }
}
