<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { cleanDrafts } from '~/core/drafts/storage'
import { useDisplayDensity } from '~/composables/useDisplayDensity'
import { provideWorkspaceChanges } from '~/composables/useWorkspaceChanges'
import { computed, nextTick, onBeforeUnmount, provide, watch } from 'vue'
import { useRouter } from 'vue-router'
import { FxDrawer, FxDrawerContent } from '~/components/ui/controls'
import FxButton from '~/components/ui/FxButton.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'
import ShellGlobalSearch from './ShellGlobalSearch.vue'
import ShellHeader from './ShellHeader.vue'
import ShellSidebar from './ShellSidebar.vue'

cleanDrafts()
provideWorkspaceChanges()
const router = useRouter()
const history = router.options.history
const shell = useShellStore()
const session = useSessionStore()
const queryClient = useQueryClient()
const ready = computed(
  () =>
    !!shell.bootstrap &&
    !!session.identity &&
    shell.bootstrap.tenant.account_id === session.activeAccountId &&
    shell.bootstrap.context.company_id === session.activeCompanyId &&
    shell.bootstrap.context.active_role_id === session.activeRoleId &&
    shell.bootstrap.context.role_epoch === session.sessionEpoch,
)
watch(() => session.queryScope, (_, previous) => {
  void queryClient.cancelQueries({ queryKey: previous })
  shell.setMobileDrawer(false)
  shell.setGlobalSearchOpen(false)
}, { flush: 'sync' })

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

const stopListening = history.listen(() => {
  const open = Boolean(history.state.__fxMobileDrawer)
  if (open !== shell.mobileDrawerOpen) shell.setMobileDrawer(open)
})
onBeforeUnmount(stopListening)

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

      <main class="fx-shell__workspace">
        <div v-if="ready" :key="JSON.stringify(session.queryScope)" style="height: 100%">
          <div data-workspace-list tabindex="-1" style="height: 100%"><slot /></div>
          <WorkspacePanelHost />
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
