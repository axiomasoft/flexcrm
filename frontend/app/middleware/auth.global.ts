import {
  AIFINA_HOST_INVOICES_PREFIX,
  convertEmbedInvoiceFormRouteToHost,
  convertEmbedInvoiceRouteToHost,
  getHostInvoiceVerifier,
  isEmbedInvoicePath,
  isHostInvoiceFormPath,
  isHostInvoicePath,
  parseHostInvoiceRoute,
  resolveHostInvoiceFormTarget,
  resolveHostInvoiceTarget,
  routeInstalled,
  sanitizeHostInvoiceQuery,
} from '~/core/navigation/verticals'
import { createError, defineNuxtRouteMiddleware, navigateTo } from '#app'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

export default defineNuxtRouteMiddleware(async (to, from) => {
  const path = to.path.replace(/\/+$/, '') || '/'
  if (!routeInstalled(path)) throw createError({ statusCode: 404, message: 'Раздел не установлен' })
  if (isEmbedInvoicePath(path) && !routeInstalled(AIFINA_HOST_INVOICES_PREFIX)) {
    throw createError({ statusCode: 404, message: 'Раздел не установлен' })
  }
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
    let redirectTarget: string | undefined = to.fullPath && to.fullPath !== '/' ? to.fullPath : undefined
    if (isHostInvoiceFormPath(path)) {
      const converted = convertEmbedInvoiceFormRouteToHost(to.fullPath)
      if (!converted) {
        redirectTarget = undefined
      } else {
        const qs = new URLSearchParams(converted.route.query).toString()
        redirectTarget = qs ? `${converted.route.path}?${qs}` : converted.route.path
      }
    } else if (isHostInvoicePath(path)) {
      const parsed = parseHostInvoiceRoute(path)
      const cleaned = sanitizeHostInvoiceQuery(to.query as Record<string, unknown>)
      if (!parsed || cleaned.forbiddenInput || cleaned.invalidDealUuid) {
        redirectTarget = undefined
      } else {
        const qs = new URLSearchParams(cleaned.query).toString()
        redirectTarget = qs ? `${path}?${qs}` : path
      }
    } else if (isEmbedInvoicePath(path)) {
      const converted = convertEmbedInvoiceRouteToHost(to.fullPath)
      if (!converted) {
        redirectTarget = undefined
      } else {
        const qs = new URLSearchParams(converted.query).toString()
        redirectTarget = qs ? `${converted.path}?${qs}` : converted.path
      }
    }
    return navigateTo({
      path: '/login',
      query: redirectTarget ? { redirect: redirectTarget } : undefined,
    })
  }

  const { workspace, company } = to.query
  if (workspace !== undefined || company !== undefined) {
    if (
      typeof workspace !== 'string' ||
      !workspace ||
      (company !== undefined && (typeof company !== 'string' || !company))
    ) {
      throw createError({
        statusCode: 403,
        message: 'Рабочее пространство или компания недоступны',
      })
    }
    if (!(await shell.selectWorkspace(workspace, company))) {
      if (
        session.lastScopeSwitchStatus === 'cancelled' ||
        session.lastScopeSwitchStatus === 'unknown_outcome'
      ) {
        return false
      }
      throw createError({
        statusCode: 403,
        message: 'Рабочее пространство или компания недоступны',
      })
    }
  }
  const boot = await shell.fetchBootstrap()
  shell.setCurrentPath(to.path)

  if (isEmbedInvoicePath(path)) {
    const converted = convertEmbedInvoiceRouteToHost(to.fullPath, {
      expectedOrgId: boot?.context.company_id ?? session.activeCompanyId,
      expectedRoleId: boot?.context.active_role_id ?? session.activeRoleId,
    })
    if (!converted) {
      return navigateTo(
        {
          path: '/sales',
          query: {
            tab: 'deals',
            view: 'list',
            ...(boot
              ? { workspace: boot.tenant.account_id, company: boot.context.company_id }
              : {}),
          },
        },
        { replace: true },
      )
    }
    return navigateTo(
      {
        path: converted.path,
        query: {
          ...converted.query,
          ...(boot
            ? { workspace: boot.tenant.account_id, company: boot.context.company_id }
            : {}),
        },
      },
      { replace: true },
    )
  }

  if (isHostInvoiceFormPath(path)) {
    const scopeFallback: Record<string, string> = boot
      ? { workspace: boot.tenant.account_id, company: boot.context.company_id }
      : {}
    const verifier = getHostInvoiceVerifier()
    if (!verifier) {
      return navigateTo(
        { path: '/sales', query: { tab: 'deals', view: 'list', ...scopeFallback } },
        { replace: true },
      )
    }
    const scope = {
      accountId: boot?.tenant.account_id ?? session.activeAccountId,
      companyId: boot?.context.company_id ?? session.activeCompanyId,
      roleId: boot?.context.active_role_id ?? session.activeRoleId,
      userId: session.identity?.id ?? null,
      sessionEpoch: session.sessionEpoch,
      mappingVersion: session.mappingVersion,
    }
    const generation = session.contextEpoch
    const expectedMapping = session.mappingVersion
    const formResolution = await resolveHostInvoiceFormTarget({
      path,
      query: to.query as Record<string, unknown>,
      scope,
      expectedMappingVersion: expectedMapping,
      clientGeneration: generation,
      expectedOrgId: scope.companyId,
      expectedRoleId: scope.roleId,
      verifier,
      isCurrent: () =>
        session.contextEpoch === generation &&
        session.mappingVersion === expectedMapping &&
        session.activeAccountId === scope.accountId &&
        session.activeCompanyId === scope.companyId &&
        session.activeRoleId === scope.roleId &&
        session.sessionEpoch === scope.sessionEpoch,
    })
    if (formResolution.status === 'unavailable') {
      throw createError({
        statusCode: 503,
        message: 'Не удалось проверить доступ к форме счёта. Повторите попытку.',
      })
    }
    if (formResolution.status !== 'authorized') {
      if (formResolution.fallback === 'company_picker') {
        return navigateTo({ path: '/storefront' }, { replace: true })
      }
      return navigateTo(
        { path: '/sales', query: { tab: 'deals', view: 'list', ...scopeFallback } },
        { replace: true },
      )
    }
    if (formResolution.confirmInvoiceBlocked || formResolution.returnKeyStripped) {
      const cleaned = convertEmbedInvoiceFormRouteToHost(to.fullPath, {
        dealUuidFallback: formResolution.dealUuid,
        expectedOrgId: scope.companyId,
        expectedRoleId: scope.roleId,
      })
      const nextQuery: Record<string, string> = cleaned
        ? { ...cleaned.route.query, ...scopeFallback, deal: formResolution.dealUuid }
        : { ...scopeFallback, deal: formResolution.dealUuid }
      if (formResolution.returnKeyStripped) delete nextQuery.returnKey
      return navigateTo({ path, query: nextQuery }, { replace: true })
    }
    return
  }

  if (isHostInvoicePath(path)) {
    const scopeFallback: Record<string, string> = boot
      ? { workspace: boot.tenant.account_id, company: boot.context.company_id }
      : {}
    const parsed = parseHostInvoiceRoute(path)
    const cleaned = sanitizeHostInvoiceQuery(to.query as Record<string, unknown>)
    if (!parsed || cleaned.forbiddenInput || cleaned.invalidDealUuid) {
      return navigateTo(
        { path: '/sales', query: { tab: 'deals', view: 'list', ...scopeFallback } },
        { replace: true },
      )
    }
    const verifier = getHostInvoiceVerifier()
    if (!verifier) {
      return navigateTo(
        { path: '/sales', query: { tab: 'deals', view: 'list', ...scopeFallback } },
        { replace: true },
      )
    }
    const scope = {
      accountId: boot?.tenant.account_id ?? session.activeAccountId,
      companyId: boot?.context.company_id ?? session.activeCompanyId,
      roleId: boot?.context.active_role_id ?? session.activeRoleId,
      userId: session.identity?.id ?? null,
      sessionEpoch: session.sessionEpoch,
    }
    const generation = session.contextEpoch
    const resolution = await resolveHostInvoiceTarget({
      path,
      query: to.query as Record<string, unknown>,
      scope,
      clientGeneration: generation,
      expectedOrgId: scope.companyId,
      expectedRoleId: scope.roleId,
      verifier,
      isCurrent: () =>
        session.contextEpoch === generation &&
        session.activeAccountId === scope.accountId &&
        session.activeCompanyId === scope.companyId &&
        session.activeRoleId === scope.roleId &&
        session.sessionEpoch === scope.sessionEpoch,
    })
    if (resolution.status === 'ambiguous_links') {
      if (to.query.dealChoice !== 'required' || cleaned.stripped) {
        return navigateTo(
          {
            path,
            query: {
              ...cleaned.query,
              ...scopeFallback,
              dealChoice: 'required',
            },
          },
          { replace: true },
        )
      }
      return
    }
    if (resolution.status === 'unavailable') {
      throw createError({
        statusCode: 503,
        message: 'Не удалось проверить доступ к счёту. Повторите попытку.',
      })
    }
    if (resolution.status !== 'authorized') {
      if (resolution.fallback === 'company_picker') {
        return navigateTo({ path: '/storefront' }, { replace: true })
      }
      return navigateTo(
        { path: '/sales', query: { tab: 'deals', view: 'list', ...scopeFallback } },
        { replace: true },
      )
    }
    if (cleaned.stripped || resolution.returnKeyStripped) {
      const nextQuery: Record<string, string> = {
        ...cleaned.query,
        ...scopeFallback,
        deal: resolution.dealUuid,
      }
      if (resolution.returnKeyStripped) delete nextQuery.returnKey
      return navigateTo({ path, query: nextQuery }, { replace: true })
    }
  }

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
