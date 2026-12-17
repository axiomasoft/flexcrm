<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { cleanDrafts } from '~/core/drafts/storage'
import { useDisplayDensity } from '~/composables/useDisplayDensity'
import { provideWorkspaceChanges } from '~/composables/useWorkspaceChanges'
import { computed, watch } from 'vue'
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
}, { flush: 'sync' })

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
    >
      <FxDrawerContent :body-content-style="{ padding: '0', height: '100%' }">
        <div class="fx-shell__drawer">
          <div class="fx-shell__drawer-sidebar">
            <ShellSidebar v-if="ready" in-drawer />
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
        <ShellHeader :ready="ready" />
        <div v-if="ready" class="fx-shell__density">
          <FxButton
            text
            aria-label="Компактные строки"
            title="Компактные строки"
            :aria-pressed="density === 'compact'"
            @click="toggleDensity"
          >
            <FxIcon name="list" />
          </FxButton>
        </div>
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
  background: var(--color-bg-page);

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
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
  }

  &__density {
    display: flex;
    align-items: center;
    padding-inline-end: var(--spacing-sm);
    border-block-end: 1px solid var(--color-border);
    background: var(--color-shell-header-bg);

    button {
      @include fx-focus-ring;
      width: var(--layout-touch-target);
      height: var(--layout-touch-target);
      border-radius: var(--radius-md);
      color: var(--color-text-muted);
    }

    button[aria-pressed='true'] {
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
    background: var(--color-shell-sidebar-bg);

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
    @include fx-scrollbar;

    @include fx-respond-below($bp-mobile) {
      padding: 8px;
    }
  }
}
</style>
