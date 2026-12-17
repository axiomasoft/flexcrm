import type { QueryClient } from '@tanstack/vue-query'
import { DEFAULT_RUNTIME_CONFIG, type RuntimeConfig } from '~/core/config/runtimeConfig'
import { createMockTransport } from './mockTransport'
import type { ApiTransport } from './transport'

let context = new AbortController()

export function contextSignal(): AbortSignal {
  return context.signal
}

let activeApiClient: ApiTransport | null = null
let activeRuntimeConfig: RuntimeConfig = DEFAULT_RUNTIME_CONFIG
let activeQueryClient: QueryClient | null = null

export function setApiRuntime(opts: {
  api: ApiTransport
  config: RuntimeConfig
  queryClient?: QueryClient
}): void {
  activeApiClient = opts.api
  activeRuntimeConfig = opts.config
  if (opts.queryClient) activeQueryClient = opts.queryClient
}

export function setQueryClientInstance(client: QueryClient): void {
  activeQueryClient = client
}

export function getApiClient(): ApiTransport {
  if (!activeApiClient) {
    activeApiClient = createMockTransport()
  }
  return activeApiClient
}

export function getRuntimeConfigSnapshot(): RuntimeConfig {
  return activeRuntimeConfig
}

export function clearServerQueryCache(): void {
  const previous = context
  context = new AbortController()
  previous.abort()
  // TanStack dispatches cancellation synchronously. Clear before the new scope mounts.
  if (!activeQueryClient) return
  void activeQueryClient.cancelQueries()
  activeQueryClient.clear()
}
