import type { RuntimeConfig } from '~/core/config/runtimeConfig'
import { contextSignal } from './clientSingleton'
import { createHttpTransport } from './httpClient'
import { createMockTransport } from './mockTransport'
import type { ApiTransport } from './transport'

export function createApiClient(
  config: RuntimeConfig,
  opts: {
    tenantSlugHint: string | null
    onUnauthorized?: () => void
    getAccessAssertion?: (forceRefresh?: boolean) => Promise<string | null>
  },
): ApiTransport {
  if (config.apiMode === 'live') {
    return createHttpTransport({
      config,
      contextSignal,
      onUnauthorized: opts.onUnauthorized,
      getAccessAssertion: opts.getAccessAssertion,
    })
  }
  return createMockTransport(opts.tenantSlugHint)
}
