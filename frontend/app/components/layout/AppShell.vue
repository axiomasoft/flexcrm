<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { cleanDrafts } from '~/core/drafts/storage'
import { useDisplayDensity } from '~/composables/useDisplayDensity'
import { provideWorkspaceChanges } from '~/composables/useWorkspaceChanges'
import { readDealReturnContext, sanitizeReturnKey } from '~/core/navigation/verticals'
import { flattenSidebarItems } from '~/core/navigation/navTree'
import { computed, nextTick, onBeforeUnmount, onMounted, provide, ref, shallowRef, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { FxDrawer, FxDrawerContent } from '~/components/ui/controls'
import FxButton from '~/components/ui/FxButton.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import {
  SESSION_BROADCAST_CHANNEL,
  useSessionStore,
  type SessionResumeReason,
} from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'
import ShellGlobalSearch from './ShellGlobalSearch.vue'
import ShellHeader from './ShellHeader.vue'
import ShellSidebar from './ShellSidebar.vue'

cleanDrafts()
provideWorkspaceChanges()
const router = useRouter()
const route = useRoute()
const history = router.options.history
const shell = useShellStore()
const session = useSessionStore()
const queryClient = useQueryClient()
const workspaceRef = ref<HTMLElement | null>(null)
const listRef = ref<HTMLElement | null>(null)
const safeEntryRef = ref<HTMLElement | null>(null)
let pendingReturnSeq = 0
let sessionChannel: BroadcastChannel | null = null
let themeObserver: MutationObserver | null = null
let f2AbortController: AbortController | null = null
const activeTheme = ref<'light' | 'dark'>('light')
const f2RejectionCode = shallowRef<string | null>(null)
const f2RejectedPath = shallowRef<string | null>(null)
const f2ReturnBackRef = ref<HTMLElement | null>(null)

const F2_NAV_CATALOG_VERSION = '1.0' as const
const F2_HISTORY_OWNER = 'flexcrm_host' as const
const F2_STANDALONE_ENTRY_PATH = '/app/accounting/invoices' as const
const F2_ENABLED_ROUTE_PREFIX = '/vertical/aifina' as const
const F2_ENABLED_PLACEMENT_ID = 'aifina_main_nav' as const
const F2_ALLOWED_LOCAL_ACTIONS = Object.freeze(['view', 'open', 'pdf'] as const)
const F2_PERIOD_RE = /^\d{4}-(0[1-9]|1[0-2])$/
const F2_UUIDV7_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
const F2_FILTER_STORAGE_PREFIX = 'flexcrm.f2.nav_filter.'
const F2_SESSION_LINK_KEYS: ReadonlySet<string> = new Set([
  'token',
  'ticket',
  'assertion',
  'siblingtoken',
  'x-sibling-token',
  'x-axioma-sibling-token',
  'x-flex-sibling-token',
  'session_id',
  'sessionid',
  'sid',
  'jti',
  'returnto',
  'returnurl',
  'redirect',
  'next',
])
const F2_FORBIDDEN_ACTION_KEYS: ReadonlySet<string> = new Set([
  'action',
  'op',
  'command',
  'commands',
  'confirminvoice',
  'edit',
  'mutation',
  'mutations',
  'patch',
  'draft',
  'manualmemo',
  'ledger.manual_memo',
])

const ready = computed(
  () =>
    !!shell.bootstrap &&
    !!session.identity &&
    !session.protectedViewHidden &&
    !session.isAccessExpired &&
    shell.bootstrap.tenant.account_id === session.activeAccountId &&
    shell.bootstrap.context.company_id === session.activeCompanyId &&
    shell.bootstrap.context.active_role_id === session.activeRoleId &&
    shell.bootstrap.context.role_epoch === session.sessionEpoch,
)

const f2IsCurrentRoute = computed(() => {
  const normalized = route.path.replace(/\/+$/, '') || '/'
  return (
    normalized === F2_ENABLED_ROUTE_PREFIX ||
    normalized.startsWith(`${F2_ENABLED_ROUTE_PREFIX}/`)
  )
})

const f2MatchedSidebarGrants = computed(() => {
  if (!ready.value || !shell.bootstrap) return []
  return flattenSidebarItems(shell.bootstrap.navigation.sidebar).filter(
    (item) => item.id === F2_ENABLED_PLACEMENT_ID || item.route === F2_ENABLED_ROUTE_PREFIX,
  )
})

const f2PermissionsVersion = computed(() => {
  if (session.policyEpoch !== null) return `p${session.policyEpoch}`
  const roleEpoch = shell.bootstrap?.context.role_epoch
  if (typeof roleEpoch === 'number') return `r${roleEpoch}`
  return 'unknown'
})

const f2SafeBackPath = computed(() => {
  const rawDeal = typeof route.query.deal === 'string' ? route.query.deal : null
  if (rawDeal && F2_UUIDV7_RE.test(rawDeal)) return `/sales/deals/${rawDeal}`
  const fallback = shell.bootstrap?.navigation.default_route
  if (fallback && !fallback.startsWith(F2_ENABLED_ROUTE_PREFIX)) return fallback
  return '/sales/deals'
})

const f2FilterStorageKey = computed(() => {
  if (!session.activeAccountId || !session.activeCompanyId || !session.activeRoleId) return null
  return `${F2_FILTER_STORAGE_PREFIX}${encodeURIComponent(
    JSON.stringify([
      session.activeAccountId,
      session.activeCompanyId,
      session.activeRoleId,
      session.identity?.id ?? null,
    ]),
  )}`
})

function syncActiveTheme(): void {
  if (typeof document === 'undefined') return
  activeTheme.value = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light'
}

function abortF2InFlight(): void {
  if (f2AbortController) {
    f2AbortController.abort()
    f2AbortController = null
  }
}

function ensureF2AbortController(): AbortController {
  if (!f2AbortController || f2AbortController.signal.aborted) {
    f2AbortController = new AbortController()
  }
  return f2AbortController
}

function saveF2AllowedFilter(filter: { period: string | null; direction: 'outgoing' }): boolean {
  const key = f2FilterStorageKey.value
  if (!key || typeof window === 'undefined') return false
  if (filter.period !== null && !F2_PERIOD_RE.test(filter.period)) return false
  if (filter.direction !== 'outgoing') return false
  try {
    window.sessionStorage.setItem(
      key,
      JSON.stringify({ period: filter.period, direction: 'outgoing', catalogVersion: F2_NAV_CATALOG_VERSION }),
    )
    return true
  } catch {
    return false
  }
}

function restoreF2AllowedFilter(): { period: string | null; direction: 'outgoing' } | null {
  const key = f2FilterStorageKey.value
  if (!key || !ready.value || typeof window === 'undefined') return null
  try {
    const raw = window.sessionStorage.getItem(key)
    if (!raw) return null
    const parsed = JSON.parse(raw) as Record<string, unknown>
    if (parsed.catalogVersion !== F2_NAV_CATALOG_VERSION || parsed.direction !== 'outgoing') return null
    const period = parsed.period === null ? null : typeof parsed.period === 'string' && F2_PERIOD_RE.test(parsed.period) ? parsed.period : undefined
    if (period === undefined) return null
    return { period, direction: 'outgoing' }
  } catch {
    return null
  }
}

function inspectF2RouteQuery(): {
  rejectionCode: string | null
  hasForbiddenKeys: boolean
  period: string | null
  direction: 'outgoing'
} {
  let rejectionCode: string | null = null
  let hasForbiddenKeys = false
  for (const key of Object.keys(route.query)) {
    const lower = key.toLowerCase()
    if (F2_SESSION_LINK_KEYS.has(lower)) {
      hasForbiddenKeys = true
      rejectionCode = 'f2.nav.external_session_link_forbidden'
    } else if (F2_FORBIDDEN_ACTION_KEYS.has(lower)) {
      hasForbiddenKeys = true
      rejectionCode = rejectionCode ?? 'f2.nav.action_forbidden'
    }
  }
  const rawSection = route.query.section
  if (typeof rawSection === 'string' && rawSection !== 'primary_docs') {
    rejectionCode = rejectionCode ?? 'f2.nav.pair_not_enabled'
  }
  const rawDirection = route.query.direction
  if (typeof rawDirection === 'string' && rawDirection !== 'outgoing') {
    rejectionCode = rejectionCode ?? 'f2.nav.pair_not_enabled'
  }
  const rawPeriod = typeof route.query.period === 'string' ? route.query.period : null
  const period = rawPeriod && F2_PERIOD_RE.test(rawPeriod) ? rawPeriod : null
  if (rawPeriod && !period) {
    rejectionCode = rejectionCode ?? 'f2.nav.pair_not_enabled'
  }
  return { rejectionCode, hasForbiddenKeys, period, direction: 'outgoing' }
}

const f2QueryAudit = computed(() =>
  f2IsCurrentRoute.value
    ? inspectF2RouteQuery()
    : { rejectionCode: null, hasForbiddenKeys: false, period: null, direction: 'outgoing' as const },
)

const f2ActiveRejection = computed(() => {
  if (!f2IsCurrentRoute.value) return null
  if (f2QueryAudit.value.rejectionCode) return f2QueryAudit.value.rejectionCode
  if (f2RejectedPath.value === route.path && f2RejectionCode.value) return f2RejectionCode.value
  return null
})

const f2NavState = computed<'authorized' | 'denied' | 'hidden' | 'none'>(() => {
  if (!f2IsCurrentRoute.value) return 'none'
  if (session.protectedViewHidden || session.isAccessExpired) return 'hidden'
  if (!ready.value) return 'hidden'
  if (f2ActiveRejection.value) return 'denied'
  if (f2MatchedSidebarGrants.value.length !== 1) return 'denied'
  return 'authorized'
})

const f2NavContext = computed(() => {
  const authorized = f2NavState.value === 'authorized'
  const activePeriod = authorized ? (f2QueryAudit.value.period ?? restoreF2AllowedFilter()?.period ?? null) : null
  return Object.freeze({
    catalogVersion: F2_NAV_CATALOG_VERSION,
    historyOwner: F2_HISTORY_OWNER,
    state: f2NavState.value,
    routeKey: authorized ? ('primary_docs' as const) : null,
    period: activePeriod,
    direction: authorized ? ('outgoing' as const) : null,
    theme: activeTheme.value,
    allowedLocalActions: authorized ? F2_ALLOWED_LOCAL_ACTIONS : ([] as readonly string[]),
    permissionsVersion: f2PermissionsVersion.value,
    backPath: f2SafeBackPath.value,
    standaloneEntryPath: F2_STANDALONE_ENTRY_PATH,
    errorCode:
      f2NavState.value === 'denied'
        ? (f2ActiveRejection.value ?? 'f2.nav.pair_not_enabled')
        : f2NavState.value === 'hidden'
          ? 'f2.nav.role_epoch_changed'
          : null,
    effectsCount: 0 as const,
    get signal(): AbortSignal | null {
      return f2AbortController?.signal ?? null
    },
    saveAllowedFilter: saveF2AllowedFilter,
    restoreAllowedFilter: restoreF2AllowedFilter,
  })
})

provide('flexcrm:f2-nav-context', f2NavContext)

function focusF2BackButton(): void {
  void nextTick().then(() => {
    const backBtn = f2ReturnBackRef.value as (HTMLElement | { $el?: unknown } | null)
    const targetEl = backBtn instanceof HTMLElement
      ? backBtn
      : backBtn?.$el instanceof HTMLElement
        ? backBtn.$el
        : workspaceRef.value?.querySelector<HTMLElement>('[data-testid="f2-nav-back-btn"]') ?? null
    targetEl?.focus({ preventScroll: true })
  })
}

watch(
  () => [f2IsCurrentRoute.value, route.fullPath, f2NavState.value] as const,
  ([isF2, , state], prev) => {
    const wasF2 = prev?.[0] ?? false
    if (!isF2) {
      if (wasF2) abortF2InFlight()
      f2RejectionCode.value = null
      f2RejectedPath.value = null
      return
    }
    if (f2QueryAudit.value.hasForbiddenKeys && f2QueryAudit.value.rejectionCode) {
      abortF2InFlight()
      f2RejectionCode.value = f2QueryAudit.value.rejectionCode
      f2RejectedPath.value = route.path
      const cleanQuery: Record<string, string | null | (string | null)[]> = {}
      for (const [key, val] of Object.entries(route.query)) {
        const lower = key.toLowerCase()
        if (F2_SESSION_LINK_KEYS.has(lower) || F2_FORBIDDEN_ACTION_KEYS.has(lower)) continue
        cleanQuery[key] = val as string | null | (string | null)[]
      }
      void router.replace({ path: route.path, query: cleanQuery, hash: route.hash })
      focusF2BackButton()
      return
    }
    if (state === 'authorized') {
      ensureF2AbortController()
      if (f2QueryAudit.value.period) {
        saveF2AllowedFilter({ period: f2QueryAudit.value.period, direction: 'outgoing' })
      }
    } else {
      abortF2InFlight()
      if (state === 'denied' && prev?.[2] !== 'denied') {
        focusF2BackButton()
      }
    }
  },
  { flush: 'sync', immediate: true },
)

watch(
  () => route.path,
  (nextPath, prevPath) => {
    if (nextPath !== prevPath) {
      f2RejectionCode.value = null
      f2RejectedPath.value = null
    }
  },
  { flush: 'sync' },
)

function handleF2BackFromRefusal(): void {
  f2RejectionCode.value = null
  f2RejectedPath.value = null
  void router.push(f2SafeBackPath.value)
}
const safeEntryHref = computed(() => session.resumeSafeEntry ?? '/login')
const safeEntryAriaLabel = computed(() => {
  if (session.resumeState === 'checking' || session.resumeState === 'suspended') {
    return 'Проверка доступа к рабочей области'
  }
  return 'Требуется повторная проверка доступа'
})
watch(() => session.protectedViewHidden, (hidden) => {
  if (!hidden) return
  pendingReturnSeq++
  abortF2InFlight()
  shell.setMobileDrawer(false)
  shell.setGlobalSearchOpen(false)
  if (workspaceRef.value) {
    workspaceRef.value.scrollTop = 0
    workspaceRef.value.scrollLeft = 0
  }
}, { flush: 'sync' })
watch(() => [session.queryScope, session.mappingVersion] as const, ([, nextMapping], [previousScope, prevMapping]) => {
  pendingReturnSeq++
  abortF2InFlight()
  void queryClient.cancelQueries({ queryKey: previousScope })
  if (prevMapping !== null && nextMapping !== prevMapping) {
    shell.setMobileDrawer(false)
    shell.setGlobalSearchOpen(false)
    return
  }
  shell.setMobileDrawer(false)
  shell.setGlobalSearchOpen(false)
  if (workspaceRef.value) {
    workspaceRef.value.scrollTop = 0
    workspaceRef.value.scrollLeft = 0
  }
}, { flush: 'sync' })

async function restoreScopedReturnPosition(): Promise<'row' | 'deal' | 'list' | 'none'> {
  if (!ready.value) return 'none'
  const rawReturnTo = route.query.returnTo ?? route.query.returnUrl
  const rawReturnKey = route.query.returnKey
  if (rawReturnTo !== undefined) {
    // Strip external/untrusted returnTo parameters without navigating to them.
    const nextQuery = { ...route.query }
    delete nextQuery.returnTo
    delete nextQuery.returnUrl
    await router.replace({ path: route.path, query: nextQuery, hash: route.hash })
    return 'none'
  }
  const cleanKey = sanitizeReturnKey(rawReturnKey)
  if (!cleanKey) {
    if (rawReturnKey !== undefined) {
      const nextQuery = { ...route.query }
      delete nextQuery.returnKey
      await router.replace({ path: route.path, query: nextQuery, hash: route.hash })
    }
    return 'none'
  }
  const seq = ++pendingReturnSeq
  const expectedEpoch = session.contextEpoch
  const ctx = readDealReturnContext(cleanKey, session.f1ScopeDescriptor, expectedEpoch)
  if (!ctx) return 'none'
  await nextTick()
  if (seq !== pendingReturnSeq || session.contextEpoch !== expectedEpoch || !ready.value) {
    return 'none'
  }
  if (workspaceRef.value) {
    workspaceRef.value.scrollTop = ctx.scrollTop
    workspaceRef.value.scrollLeft = ctx.scrollLeft
  }
  const root = listRef.value
  if (!root) return 'none'
  const invoiceBtn = root.querySelector<HTMLElement>(
    `[data-f1-invoice-id="${CSS.escape(ctx.invoiceId)}"]`,
  )
  if (invoiceBtn) {
    invoiceBtn.focus({ preventScroll: true })
    return 'row'
  }
  const invoiceList = root.querySelector<HTMLElement>('[data-testid="deal-f1-invoices-list"]')
  if (invoiceList) {
    invoiceList.focus({ preventScroll: true })
    return 'list'
  }
  const dealEl = root.querySelector<HTMLElement>(
    `[data-f1-deal-id="${CSS.escape(ctx.dealUuid)}"]`,
  )
  if (dealEl) {
    dealEl.focus({ preventScroll: true })
    return 'deal'
  }
  root.focus({ preventScroll: true })
  return 'list'
}

let drawerTrigger: HTMLElement | null = null
let drawerNavigating = false

provide('flexcrm:drawer-navigate', handleDrawerNavigate)

async function handleDrawerNavigate(target: string) {
  drawerNavigating = true
  shell.setMobileDrawer(false)
  try {
    if (history.state.__fxMobileDrawer) {
      const { path, query, hash } = router.resolve(target)
      await router.replace({ path, query, hash, state: { __fxMobileDrawer: null } })
    } else {
      await router.push(target)
    }
  } finally {
    // A duplicate or cancelled navigation leaves the drawer entry in place.
    if (history.state.__fxMobileDrawer) router.back()
  }
}

watch(() => shell.mobileDrawerOpen, (open) => {
  if (typeof window === 'undefined') return
  if (open) {
    drawerNavigating = false
    const active = document.activeElement
    drawerTrigger = active instanceof HTMLElement && active !== document.body
      ? active
      : document.querySelector<HTMLElement>('[data-mobile-menu-trigger]')
    if (!history.state.__fxMobileDrawer) {
      history.push(history.location, { __fxMobileDrawer: true })
    }
  } else if (!drawerNavigating && history.state.__fxMobileDrawer) {
    router.back()
  }
})

async function handleDrawerAfterLeave() {
  if (shell.mobileDrawerOpen || drawerNavigating) {
    drawerNavigating = false
    return
  }
  const target = drawerTrigger
  drawerTrigger = null
  await nextTick()
  const trigger = target?.isConnected
    ? target
    : document.querySelector<HTMLElement>('[data-mobile-menu-trigger]')
  trigger?.focus()
}

async function handleResume(reason: SessionResumeReason): Promise<void> {
  const outcome = await session.revalidateAfterResume({
    reason,
    refreshBootstrap: () => shell.fetchBootstrap(true),
  })
  await nextTick()
  if (outcome === 'verified' && ready.value) {
    listRef.value?.focus({ preventScroll: true })
  } else if (outcome === 'denied' || outcome === 'unavailable') {
    shell.resetShell()
    safeEntryRef.value?.focus({ preventScroll: true })
  }
}

function handlePageHide(): void {
  session.suspendProtectedView('pagehide')
  shell.resetShell()
}

function handlePageShow(event: PageTransitionEvent): void {
  if (!event.persisted && !session.protectedViewHidden) return
  void handleResume('pageshow_persisted')
}

function handleVisibilityChange(): void {
  if (typeof document === 'undefined') return
  if (document.hidden) {
    session.suspendProtectedView('visibility_hidden')
    shell.resetShell()
  } else if (session.protectedViewHidden || session.isAccessExpired) {
    void handleResume('visibility_visible')
  }
}

const stopListening = history.listen(() => {
  const open = Boolean(history.state.__fxMobileDrawer)
  if (open !== shell.mobileDrawerOpen) shell.setMobileDrawer(open)
  if (route.query.returnKey !== undefined || route.query.returnTo !== undefined || route.query.returnUrl !== undefined) {
    void restoreScopedReturnPosition()
  }
})

onMounted(() => {
  if (typeof window !== 'undefined') {
    window.addEventListener('pagehide', handlePageHide)
    window.addEventListener('pageshow', handlePageShow)
  }
  if (typeof document !== 'undefined') {
    document.addEventListener('visibilitychange', handleVisibilityChange)
  }
  if (typeof BroadcastChannel !== 'undefined') {
    try {
      sessionChannel = new BroadcastChannel(SESSION_BROADCAST_CHANNEL)
      sessionChannel.onmessage = (event: MessageEvent) => {
        const applied = session.handleCrossTabSignal(event.data)
        if (applied !== 'applied') return
        cleanDrafts(session.identity?.id)
        abortF2InFlight()
        shell.resetShell()
        void nextTick().then(() => {
          safeEntryRef.value?.focus({ preventScroll: true })
        })
      }
    } catch {
      sessionChannel = null
    }
  }
  syncActiveTheme()
  if (typeof MutationObserver !== 'undefined' && typeof document !== 'undefined') {
    themeObserver = new MutationObserver(() => syncActiveTheme())
    themeObserver.observe(document.documentElement, {
      attributes: true,
      attributeFilter: ['data-theme'],
    })
  }
  if (session.isAccessExpired && (session.identity || shell.bootstrap)) {
    session.suspendProtectedView('visibility_visible')
    shell.resetShell()
    void handleResume('manual_revalidate')
  }
})

onBeforeUnmount(() => {
  stopListening()
  abortF2InFlight()
  if (themeObserver) {
    themeObserver.disconnect()
    themeObserver = null
  }
  if (typeof window !== 'undefined') {
    window.removeEventListener('pagehide', handlePageHide)
    window.removeEventListener('pageshow', handlePageShow)
  }
  if (typeof document !== 'undefined') {
    document.removeEventListener('visibilitychange', handleVisibilityChange)
  }
  if (sessionChannel) {
    sessionChannel.onmessage = null
    sessionChannel.close()
    sessionChannel = null
  }
})

watch(
  () => [ready.value, route.fullPath] as const,
  ([isReady]) => {
    if (!isReady) return
    if (route.query.returnKey !== undefined || route.query.returnTo !== undefined || route.query.returnUrl !== undefined) {
      void restoreScopedReturnPosition()
    }
  },
)

defineExpose({ restoreScopedReturnPosition, f2NavContext })

const { density, setDensity } = useDisplayDensity(() => {
  const { activeAccountId, activeCompanyId, activeRoleId, identity } = session
  if (
    !ready.value ||
    shell.loading ||
    !session.hydrated ||
    session.hydrating ||
    !activeAccountId ||
    !activeCompanyId ||
    !activeRoleId ||
    !identity?.id
  ) return null

  return {
    accountId: activeAccountId,
    companyId: activeCompanyId,
    userId: identity.id,
    roleId: activeRoleId,
  }
})

function toggleDensity() {
  setDensity(density.value === 'compact' ? 'comfortable' : 'compact')
}
</script>

<template>
  <div class="fx-shell" :data-display-density="density">
    <div class="fx-shell__desktop-sidebar">
      <ShellSidebar v-if="ready" />
    </div>

    <FxDrawer
      :show="ready && shell.mobileDrawerOpen"
      placement="left"
      :width="268"
      @update:show="shell.setMobileDrawer($event)"
      @after-leave="handleDrawerAfterLeave"
    >
      <FxDrawerContent :body-content-style="{ padding: '0', height: '100%' }">
        <div class="fx-shell__drawer">
          <div class="fx-shell__drawer-sidebar">
            <ShellSidebar v-if="ready" in-drawer @navigate="handleDrawerNavigate" />
          </div>
          <div v-if="ready" class="fx-shell__drawer-density">
            <FxButton
              text
              :aria-pressed="density === 'compact'"
              @click="toggleDensity"
            >
              <FxIcon name="list" />
              Компактные строки
            </FxButton>
          </div>
        </div>
      </FxDrawerContent>
    </FxDrawer>

    <div class="fx-shell__main">
      <div class="fx-shell__header">
        <ShellHeader :ready="ready">
          <template v-if="ready" #utility>
            <FxButton
              text
              class="fx-shell__density-btn"
              aria-label="Компактные строки"
              title="Компактные строки"
              :aria-pressed="density === 'compact'"
              @click="toggleDensity"
            >
              <FxIcon name="list" :size="18" />
            </FxButton>
          </template>
        </ShellHeader>
      </div>

      <main
        ref="workspaceRef"
        class="fx-shell__workspace"
        :data-f2-history-owner="f2IsCurrentRoute ? F2_HISTORY_OWNER : undefined"
        :data-f2-nav-state="f2IsCurrentRoute ? f2NavState : undefined"
        :data-f2-permissions-version="f2IsCurrentRoute ? f2PermissionsVersion : undefined"
        :data-f2-effects-count="f2IsCurrentRoute ? '0' : undefined"
      >
        <div
          v-if="ready && f2IsCurrentRoute && f2NavState === 'denied'"
          role="alert"
          data-testid="f2-nav-denied"
          :data-f2-error-code="f2NavContext.errorCode ?? 'f2.nav.pair_not_enabled'"
          :data-f2-permissions-version="f2PermissionsVersion"
          :data-f2-back-path="f2SafeBackPath"
          data-f2-effects-count="0"
          class="fx-shell__safe-entry"
        >
          <p data-testid="f2-nav-denied-message">
            Запрошенный раздел, действие или ссылка отклонены политикой каталога чтений F2.
          </p>
          <div class="fx-shell__safe-entry-actions">
            <FxButton
              ref="f2ReturnBackRef"
              data-testid="f2-nav-back-btn"
              @click="handleF2BackFromRefusal"
            >
              Вернуться
            </FxButton>
            <a :href="F2_STANDALONE_ENTRY_PATH" data-testid="f2-standalone-link">
              Открыть бухгалтерию самостоятельно
            </a>
          </div>
        </div>
        <div v-else-if="ready" :key="JSON.stringify(session.queryScope)" style="height: 100%">
          <div ref="listRef" data-workspace-list tabindex="-1" style="height: 100%"><slot /></div>
          <WorkspacePanelHost />
        </div>
        <div
          v-else-if="session.protectedViewHidden"
          ref="safeEntryRef"
          tabindex="-1"
          role="region"
          :aria-label="safeEntryAriaLabel"
          data-testid="shell-safe-entry"
          :data-f2-permissions-version="f2IsCurrentRoute ? f2PermissionsVersion : undefined"
          :data-f2-back-path="f2IsCurrentRoute ? f2SafeBackPath : undefined"
          :data-f2-effects-count="f2IsCurrentRoute ? '0' : undefined"
          class="fx-shell__safe-entry"
        >
          <p v-if="session.resumeState === 'checking' || session.resumeState === 'suspended'">
            Выполняется повторная проверка доступа…
          </p>
          <template v-else>
            <p data-testid="shell-safe-entry-message">
              {{
                session.resumeState === 'unavailable'
                  ? 'Не удалось подтвердить доступ. Рабочая область скрыта.'
                  : 'Сеанс или права изменились. Рабочая область скрыта.'
              }}
            </p>
            <p v-if="session.resumeOperatorNotice" role="alert" data-testid="shell-operator-notice">
              {{ session.resumeOperatorNotice }}
            </p>
            <div class="fx-shell__safe-entry-actions">
              <FxButton
                v-if="session.resumeState === 'unavailable'"
                data-testid="shell-resume-retry"
                @click="handleResume('manual_revalidate')"
              >
                Повторить проверку
              </FxButton>
              <a
                v-if="f2IsCurrentRoute"
                :href="F2_STANDALONE_ENTRY_PATH"
                data-testid="f2-safe-standalone-link"
              >
                Открыть бухгалтерию самостоятельно
              </a>
              <a :href="safeEntryHref" data-testid="shell-safe-login-link">Войти заново</a>
            </div>
          </template>
        </div>
      </main>
    </div>

    <ShellGlobalSearch v-if="ready" />
  </div>
</template>

<style lang="scss" src="~/assets/styles/_workspace.scss"></style>

<style scoped lang="scss">
.fx-shell {
  display: flex;
  width: 100%;
  height: 100dvh;
  overflow: hidden;
  isolation: isolate;
  position: relative;
  background: var(--color-shell-backdrop);

  &::before, &::after {
    content: '';
    position: absolute;
    inset: 0;
    z-index: -1;
    pointer-events: none;
  }
  &::before {
    background: url('~/assets/wave.webp') center / cover no-repeat;
    filter: hue-rotate(calc(var(--layout-wallpaper-hue) * 1deg));
  }
  &::after {
    background: linear-gradient(var(--color-shell-header-bg), transparent 55%), var(--color-shell-shade);
  }

  &__desktop-sidebar {
    height: 100%;
    flex-shrink: 0;

    @include fx-respond-below($bp-mobile) {
      display: none;
    }
  }

  &__main {
    flex: 1;
    min-width: 0;
    min-height: 0;
    display: flex;
    flex-direction: column;
  }

  &__header {
    flex-shrink: 0;
  }

  &__density-btn {
    @include fx-focus-ring;
    @include fx-interactive-item;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 34px;
    height: 34px;
    border: 0;
    border-radius: var(--radius-md);
    background: transparent;
    color: var(--color-text-muted);
    cursor: pointer;

    &:hover {
      background: var(--color-shell-sidebar-hover);
      color: var(--color-text);
    }

    &[aria-pressed='true'] {
      background: var(--color-shell-sidebar-active);
      color: var(--color-link);
    }

    @include fx-respond-below($bp-mobile) {
      display: none;
    }
  }

  &__drawer {
    display: flex;
    flex-direction: column;
    height: 100%;
  }

  &__drawer-sidebar {
    flex: 1;
    min-height: 0;
  }

  &__drawer-density {
    padding: var(--spacing-2xs) var(--spacing-sm);
    border-block-start: 1px solid var(--color-border);
    background: var(--color-shell-backdrop);

    button {
      @include fx-focus-ring;
      gap: var(--spacing-xs);
      min-height: var(--layout-touch-target);
      padding-inline: var(--spacing-xs);
      border-radius: var(--radius-md);
      color: var(--color-text-muted);
    }

    button[aria-pressed='true'] {
      background: var(--color-shell-sidebar-active);
      color: var(--color-link);
    }
  }

  &__workspace {
    flex: 1;
    min-height: 0;
    overflow: auto;
    padding: 14px;
    background: var(--color-bg-page);
    &:has(.drive-browser) {
      background: transparent;
      padding: clamp(14px, 1.65vw, 32px);
    }
    @include fx-scrollbar;

    @include fx-respond-below($bp-mobile) {
      &, &:has(.drive-browser) { padding: 10px; }
    }
  }
}
</style>
