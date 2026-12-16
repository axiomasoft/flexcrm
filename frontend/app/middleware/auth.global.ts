import { routeInstalled } from '~/core/navigation/verticals'
import { createError, defineNuxtRouteMiddleware, navigateTo } from '#app'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

export default defineNuxtRouteMiddleware(async (to, from) => {
  const path = to.path.replace(/\/+$/, '') || '/'
  if (!routeInstalled(path)) throw createError({ statusCode: 404, message: 'Раздел не установлен' })
  // Verification must never pass its fragment through the login redirect or shell bootstrap.
  if (path === '/verify-email' || path === '/register') return

  const session = useSessionStore()
  const shell = useShellStore()

  const authenticated = await session.hydrateSession()

  if (path === '/storefront') return
  if (authenticated && !session.activeAccountId) return navigateTo('/storefront')

  if (path === '/login') {
    if (authenticated) {
      await shell.fetchBootstrap()
      return navigateTo(shell.defaultRoute)
    }
    return
  }

  if (!authenticated) {
    return navigateTo({
      path: '/login',
      query: to.fullPath && to.fullPath !== '/' ? { redirect: to.fullPath } : undefined,
    })
  }

  const { workspace, company } = to.query
  if (workspace !== undefined || company !== undefined) {
    if (
      typeof workspace !== 'string' ||
      !workspace ||
      (company !== undefined && (typeof company !== 'string' || !company)) ||
      !(await shell.selectWorkspace(workspace, company))
    ) {
      throw createError({
        statusCode: 403,
        message: 'Рабочее пространство или компания недоступны',
      })
    }
  }
  const boot = await shell.fetchBootstrap()
  shell.setCurrentPath(to.path)
  // Preserve old unscoped links. Ambiguous workspaces get explicit context on every CRM route.
  if (
    boot &&
    to.path !== '/' &&
    (to.path === '/drive/files' ||
      session.accounts.length > 1 ||
      boot.context.companies.length > 1) &&
    (workspace !== boot.tenant.account_id || company !== boot.context.company_id)
  ) {
    return navigateTo(
      {
        path: to.path,
        hash: to.hash,
        query: { ...to.query, workspace: boot.tenant.account_id, company: boot.context.company_id },
      },
      { replace: from.matched.length === 0 },
    )
  }

  if (to.path === '/') {
    return navigateTo(shell.defaultRoute)
  }
})
