<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import { computed, inject, onMounted, onScopeDispose, ref, watch, type Component } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { FxTooltip } from '~/components/ui/controls'
import NavHorizontalBar from '~/components/navigation/NavHorizontalBar.vue'
import FxCounterBadge from '~/components/ui/FxCounterBadge.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxThemeSwitch from '~/components/ui/FxThemeSwitch.vue'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'
import ShellUserMenu from './ShellUserMenu.vue'

defineProps<{ ready: boolean }>()
const router = useRouter()
const route = useRoute()
const session = useSessionStore()
const shell = useShellStore()
const NotificationCenter = inject<Component<{ show: boolean }>>('flexcrm:notification-center')
const notificationRequested = computed(() => route.query.notifications === '1')
const mountedCenter = ref(false)
const notificationShown = computed(() => mountedCenter.value && notificationRequested.value)
const scope = computed(() => JSON.stringify(session.queryScope))
const scopedUnread = ref<number>()

function updateUnread(count: number, origin: string) {
  if (origin === scope.value) scopedUnread.value = count
}
let bell: HTMLElement | undefined

const scopedBootstrap = computed(() => {
  const bootstrap = shell.bootstrap
  if (!bootstrap) return null
  if (
    bootstrap.tenant.account_id !== session.activeAccountId ||
    bootstrap.context.company_id !== session.activeCompanyId ||
    bootstrap.context.active_role_id !== session.activeRoleId ||
    bootstrap.context.role_epoch !== session.sessionEpoch
  ) {
    return null
  }
  return bootstrap
})

let scopeChanged = false
watch(scope, () => {
  scopedUnread.value = undefined
  mountedCenter.value = false
  scopeChanged = true
  bell = undefined
}, { flush: 'sync' })

watch([scope, () => route.fullPath], () => {
  if (scopeChanged) {
    // Middleware switches the session first. Wait for the matching URL before
    // removing an old notification query, including on browser Back.
    if (!session.isAuthenticated) return
    if (route.query.workspace && route.query.workspace !== session.activeAccountId) return
    if (route.query.company && route.query.company !== session.activeCompanyId) return
    scopeChanged = false
    if (notificationRequested.value) hideNotifications()
    return
  }
  if (notificationRequested.value) mountedCenter.value = true
}, { immediate: true })

// Keep the center lazy until first use or the first return to this tab.
// Once mounted it revalidates the bell even with the drawer closed.
function activateCounter() {
  if (!document.hidden && !scopeChanged && session.isAuthenticated) mountedCenter.value = true
}

onMounted(() => {
  window.addEventListener('focus', activateCounter)
  document.addEventListener('visibilitychange', activateCounter)
})
onScopeDispose(() => {
  window.removeEventListener('focus', activateCounter)
  document.removeEventListener('visibilitychange', activateCounter)
})

function showNotifications(event: MouseEvent) {
  bell = event.currentTarget as HTMLElement
  void router.push({ query: { ...route.query, notifications: '1' }, hash: route.hash })
}

function hideNotifications() {
  const query = { ...route.query }
  delete query.notifications
  delete query['notification-settings']
  void router.replace({ query, hash: route.hash })
}

function restoreBell() {
  if (!notificationShown.value) {
    const trigger = bell?.isConnected ? bell : document.querySelector<HTMLElement>('[data-notification-bell]')
    trigger?.focus()
  }
}

const unreadNotifications = computed<number>(() => {
  if (scopedUnread.value !== undefined) return scopedUnread.value
  return scopedBootstrap.value?.topbar_actions.notifications_unread ?? 0
})
const searchEnabled = computed(
  () => scopedBootstrap.value?.topbar_actions.global_search_enabled !== false,
)

watch(searchEnabled, (enabled) => {
  if (!enabled && shell.globalSearchOpen) shell.setGlobalSearchOpen(false)
})

async function handleTopNav(route: string): Promise<void> {
  await router.push(route)
}
</script>

<template>
  <header class="fx-header --blurred">
    <div class="fx-header__top">
      <div class="fx-header__left">
        <FxButton
          v-if="ready"
          text
          class="fx-header__burger"
          data-mobile-menu-trigger
          aria-label="Открыть меню разделов"
          aria-haspopup="dialog"
          :aria-expanded="shell.mobileDrawerOpen"
          @click="shell.setMobileDrawer(true)"
        >
          <FxIcon name="menu" :size="20" />
        </FxButton>

        <FxTooltip v-if="ready && searchEnabled" trigger="hover">
          <template #trigger>
            <FxButton
              text
              class="fx-header__search-btn"
              aria-label="Глобальный поиск"
              aria-keyshortcuts="Control+K Meta+K"
              aria-haspopup="dialog"
              :aria-expanded="shell.globalSearchOpen"
              @click="shell.setGlobalSearchOpen(true)"
            >
              <FxIcon name="search" :size="16" />
              <span class="fx-header__search-label">Поиск</span>
              <kbd class="fx-header__kbd">Ctrl K</kbd>
            </FxButton>
          </template>
          Глобальный поиск (Ctrl/Cmd + K)
        </FxTooltip>
      </div>

      <div class="fx-header__right">
        <FxButton v-if="ready" text class="fx-header__icon-btn" aria-label="Уведомления"
          data-notification-bell aria-haspopup="dialog" :aria-expanded="notificationShown" @click="showNotifications">
          <FxIcon name="bell" :size="18" />
          <FxCounterBadge v-if="unreadNotifications > 0" :count="unreadNotifications" tone="alert" class="fx-header__bell-badge" />
        </FxButton>

        <NotificationCenter v-if="ready && mountedCenter && NotificationCenter" :key="scope"
          :show="notificationShown" @close="hideNotifications" @unread="updateUnread" @after-leave="restoreBell" />

        <FxThemeSwitch />

        <slot name="utility" />

        <ShellUserMenu v-if="ready" />
      </div>
    </div>

    <div v-if="ready && shell.activeTopMenu.length > 0" class="fx-header__subnav">
      <NavHorizontalBar
        :items="shell.activeTopMenu"
        :active-item-id="shell.activeMatch?.topItem?.id ?? null"
        @navigate="handleTopNav"
      />
    </div>
  </header>
</template>

<style scoped lang="scss">
.fx-header {
  display: flex;
  flex-direction: column;
  z-index: $z-header;
  flex-shrink: 0;
  border-bottom: 1px solid var(--color-border);

  &.--blurred {
    @include fx-glass-surface(var(--color-shell-header-bg));
  }

  &__top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    height: 48px;
    padding: 0 16px;

    @include fx-respond-below($bp-mobile) {
      gap: 6px;
      height: 52px;
      padding: 0 10px;
    }
  }

  &__subnav {
    display: flex;
    align-items: center;
    height: 40px;
    padding: 0 16px;
    border-top: 1px solid var(--color-border);
    min-width: 0;

    @include fx-respond-below($bp-mobile) {
      height: 42px;
      padding: 0 10px;
    }
  }

  &__left {
    display: flex;
    align-items: center;
    gap: 8px;
    flex: 1;
    min-width: 0;
    height: 100%;
  }

  &__burger {
    @include fx-focus-ring;
    @include fx-interactive-item;
    display: none;
    align-items: center;
    justify-content: center;
    width: 40px;
    height: 40px;
    border: 0;
    border-radius: var(--radius-md);
    background: transparent;
    color: var(--color-text);
    cursor: pointer;
    flex-shrink: 0;

    @include fx-respond-below($bp-mobile) {
      display: inline-flex;
    }

    &:hover {
      background: var(--color-shell-sidebar-hover);
    }
  }

  &__right {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-shrink: 0;
  }

  &__search-btn {
    @include fx-focus-ring;
    @include fx-interactive-item;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    height: 34px;
    padding: 0 10px;
    @media (min-width: 769px) {
      width: clamp(192px, 24vw, 340px);
    }
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-bg-subtle);
    color: var(--color-text-muted);
    font-size: var(--text-sm);
    cursor: pointer;

    &:hover {
      border-color: var(--color-border-strong);
      color: var(--color-text);
    }

    @include fx-respond-below($bp-mobile) {
      width: 40px;
      height: 40px;
      padding: 0;
      justify-content: center;
    }
  }

  &__search-label,
  &__kbd {
    @include fx-respond-below($bp-tablet) {
      display: none;
    }
  }

  &__kbd {
    margin-inline-start: auto;
    padding: 1px 5px;
    border: 1px solid var(--color-border);
    border-radius: 4px;
    background: var(--color-bg-elevated);
    font-family: var(--font-mono);
    font-size: 11px;
    line-height: 1.3;
  }

  &__icon-btn {
    @include fx-focus-ring;
    @include fx-interactive-item;
    position: relative;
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

    @include fx-respond-below($bp-mobile) {
      width: 40px;
      height: 40px;
    }

    &:hover {
      background: var(--color-shell-sidebar-hover);
      color: var(--color-text);
    }
  }

  &__bell-badge {
    position: absolute;
    top: 2px;
    right: 2px;
    transform: scale(0.86);
  }
}
</style>
