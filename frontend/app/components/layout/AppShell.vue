<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { cleanDrafts } from '~/core/drafts/storage'
import { useDisplayDensity } from '~/composables/useDisplayDensity'
import { provideWorkspaceChanges } from '~/composables/useWorkspaceChanges'
import { readDealReturnContext, sanitizeReturnKey } from '~/core/navigation/verticals'
import { computed, nextTick, onBeforeUnmount, onMounted, provide, ref, watch } from 'vue'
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
  shell.setMobileDrawer(false)
  shell.setGlobalSearchOpen(false)
  if (workspaceRef.value) {
    workspaceRef.value.scrollTop = 0
    workspaceRef.value.scrollLeft = 0
  }
}, { flush: 'sync' })
watch(() => [session.queryScope, session.mappingVersion] as const, ([, nextMapping], [previousScope, prevMapping]) => {
  pendingReturnSeq++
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
        shell.resetShell()
        void nextTick().then(() => {
          safeEntryRef.value?.focus({ preventScroll: true })
        })
      }
    } catch {
      sessionChannel = null
    }
  }
  if (session.isAccessExpired && (session.identity || shell.bootstrap)) {
    session.suspendProtectedView('visibility_visible')
    shell.resetShell()
    void handleResume('manual_revalidate')
  }
})

onBeforeUnmount(() => {
  stopListening()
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

defineExpose({ restoreScopedReturnPosition })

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

      <main ref="workspaceRef" class="fx-shell__workspace">
        <div v-if="ready" :key="JSON.stringify(session.queryScope)" style="height: 100%">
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
