<script setup lang="ts">
import { NDrawer, NDrawerContent } from 'naive-ui'
import { useShellStore } from '~/stores/shell.store'
import ShellGlobalSearch from './ShellGlobalSearch.vue'
import ShellHeader from './ShellHeader.vue'
import ShellSidebar from './ShellSidebar.vue'

const shell = useShellStore()
</script>

<template>
  <div class="fx-shell">
    <div class="fx-shell__desktop-sidebar">
      <ShellSidebar />
    </div>

    <NDrawer
      :show="shell.mobileDrawerOpen"
      placement="left"
      :width="268"
      @update:show="shell.setMobileDrawer($event)"
    >
      <NDrawerContent :body-content-style="{ padding: '0', height: '100%' }">
        <ShellSidebar in-drawer />
      </NDrawerContent>
    </NDrawer>

    <div class="fx-shell__main">
      <ShellHeader />

      <main class="fx-shell__workspace">
        <div
          :key="
            [
              shell.bootstrap?.tenant.account_id,
              shell.bootstrap?.context.company_id,
              shell.bootstrap?.context.active_role_id,
            ].join('/')
          "
          style="height: 100%"
        >
          <slot />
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
