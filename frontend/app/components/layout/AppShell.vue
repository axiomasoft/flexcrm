<script setup lang="ts">
import { cleanDrafts } from '~/core/drafts/storage'
import { provideWorkspaceChanges } from '~/composables/useWorkspaceChanges'
import { computed } from 'vue'
import { FxDrawer, FxDrawerContent } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'
import ShellGlobalSearch from './ShellGlobalSearch.vue'
import ShellHeader from './ShellHeader.vue'
import ShellSidebar from './ShellSidebar.vue'

cleanDrafts()
provideWorkspaceChanges()
const shell = useShellStore()
const session = useSessionStore()
const ready = computed(
  () =>
    !!shell.bootstrap &&
    shell.bootstrap.tenant.account_id === session.activeAccountId &&
    shell.bootstrap.context.company_id === session.activeCompanyId &&
    shell.bootstrap.context.active_role_id === session.activeRoleId,
)
</script>

<template>
  <div class="fx-shell">
    <div class="fx-shell__desktop-sidebar">
      <ShellSidebar />
    </div>

    <FxDrawer
      :show="shell.mobileDrawerOpen"
      placement="left"
      :width="268"
      @update:show="shell.setMobileDrawer($event)"
    >
      <FxDrawerContent :body-content-style="{ padding: '0', height: '100%' }">
        <ShellSidebar in-drawer />
      </FxDrawerContent>
    </FxDrawer>

    <div class="fx-shell__main">
      <ShellHeader />

      <main class="fx-shell__workspace">
        <div v-if="ready" :key="JSON.stringify(session.queryScope)" style="height: 100%">
          <slot />
          <WorkspacePanelHost />
        </div>
      </main>
    </div>

    <ShellGlobalSearch />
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
