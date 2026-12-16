import { defineNuxtPlugin, navigateTo } from '#app'
import { createApiClient } from '~/core/api/createApiClient'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { loadRuntimeConfig, resolveTenantSubdomain } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

export default defineNuxtPlugin(async () => {
  const config = await loadRuntimeConfig()
  const tenantSlugHint =
    typeof window !== 'undefined'
      ? resolveTenantSubdomain(window.location.hostname, config)
      : null

  const api = createApiClient(config, {
    tenantSlugHint,
    getAccessAssertion: (forceRefresh) => useSessionStore().ensureAssertion(forceRefresh),
    onUnauthorized: () => {
      const session = useSessionStore()
      const shell = useShellStore()
      if (session.isAuthenticated) {
        session.resetLocalState()
        shell.resetShell()
        void navigateTo('/login')
      }
    },
  })

  setApiRuntime({ api, config })

  return {
    provide: {
      runtimeConfig: config,
      tenantSlugHint,
      api,
    },
  }
})
