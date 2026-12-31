import { defineNuxtPlugin, navigateTo, useRouter } from '#app'
import { contextSignal, setApiRuntime } from '~/core/api/clientSingleton'
import { loadRuntimeConfig, resolveTenantSubdomain } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

export default defineNuxtPlugin(async () => {
  const router = useRouter()
  const config = await loadRuntimeConfig()
  const tenantSlugHint =
    typeof window !== 'undefined'
      ? resolveTenantSubdomain(window.location.hostname, config)
      : null

  const onUnauthorized = () => {
    const session = useSessionStore()
    const shell = useShellStore()
    if (session.isAuthenticated) {
      // Reset aborts the request before the storefront can handle its 401.
      const storefront = router.currentRoute.value.path.replace(/\/+$/, '') === '/storefront'
      session.resetLocalState()
      shell.resetShell()
      void navigateTo(storefront ? '/login?redirect=/storefront' : '/login')
    }
  }
  const api =
    config.apiMode === 'live'
      ? (await import('~/core/api/httpClient')).createHttpTransport({
          config,
          contextSignal,
          onUnauthorized,
          getAccessAssertion: (forceRefresh) => useSessionStore().ensureAssertion(forceRefresh),
        })
      : (await import('~/core/api/mockTransport')).createMockTransport(tenantSlugHint)

  setApiRuntime({ api, config })

  return {
    provide: {
      runtimeConfig: config,
      tenantSlugHint,
      api,
    },
  }
})
