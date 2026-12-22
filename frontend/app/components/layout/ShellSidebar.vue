<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import { useMessage } from '~/components/ui/controls'
import NavTree from '~/components/navigation/NavTree.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import type { SidebarEntry } from '~/core/contracts/shell.contracts'
import { useShellStore } from '~/stores/shell.store'
import ShellWorkspaceSwitcher from './ShellWorkspaceSwitcher.vue'

const props = withDefaults(
  defineProps<{
    inDrawer?: boolean
  }>(),
  {
    inDrawer: false,
  },
)

const emit = defineEmits<{
  navigate: [target: string]
}>()

const router = useRouter()
const message = useMessage()
const shell = useShellStore()

const collapsed = computed(() => shell.sidebarCollapsed)
const logoText = computed(() => shell.bootstrap?.tenant.logo_text ?? 'FlexCRM')

async function handleSelectEntry(entry: SidebarEntry): Promise<void> {
  const target = shell.resolveSectionTarget(entry)
  if (props.inDrawer) {
    emit('navigate', target)
    shell.setMobileDrawer(false)
    return
  }
  await router.push(target)
}

function handleBrandClick(event: MouseEvent): void {
  if (!props.inDrawer || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
  event.preventDefault()
  emit('navigate', shell.defaultRoute)
  shell.setMobileDrawer(false)
}

function handleQuickCreate(entry: SidebarEntry): void {
  message.info(entry.quick_create?.title ?? `Быстрое действие: ${entry.title}`)
}
</script>

<template>
  <aside
    class="fx-sidebar"
    :class="{ '--collapsed': collapsed && !inDrawer, '--drawer': inDrawer }"
    aria-label="Главное меню"
  >
    <div class="fx-sidebar__header">
      <FxButton
        v-if="!inDrawer"
        text
        class="fx-sidebar__toggle"
        data-sidebar-toggle
        :aria-label="collapsed ? 'Развернуть меню' : 'Свернуть меню'"
        :title="collapsed ? 'Развернуть меню' : 'Свернуть меню'"
        :aria-expanded="!collapsed"
        @click="shell.toggleSidebar()"
      >
        <FxIcon :name="collapsed ? 'panel-left-open' : 'panel-left-close'" :size="18" />
      </FxButton>

      <NuxtLink
        v-if="!collapsed || inDrawer"
        :to="shell.defaultRoute"
        class="fx-sidebar__brand"
        @click.capture="handleBrandClick"
      >
        <span class="fx-sidebar__brand-mark">F</span>
        <span class="fx-sidebar__brand-text">{{ logoText }}</span>
      </NuxtLink>

      <FxButton
        v-if="inDrawer"
        text
        class="fx-sidebar__close"
        aria-label="Закрыть меню"
        @click="shell.setMobileDrawer(false)"
      >
        <FxIcon name="x" :size="18" />
      </FxButton>
    </div>

    <div class="fx-sidebar__workspace">
      <ShellWorkspaceSwitcher :collapsed="collapsed && !inDrawer" />
    </div>

    <div class="fx-sidebar__body">
      <NavTree
        :entries="shell.sidebarEntries"
        :active-section-id="shell.activeMatch?.section.id ?? null"
        :expanded-group-ids="shell.expandedGroupIds"
        :collapsed="collapsed && !inDrawer"
        @toggle-group="shell.toggleGroup($event)"
        @select="handleSelectEntry"
        @quick-create="handleQuickCreate"
      />
    </div>
  </aside>
</template>

<style scoped lang="scss">
.fx-sidebar {
  display: flex;
  flex-direction: column;
  width: var(--layout-sidebar-width);
  height: 100%;
  border-right: 1px solid var(--color-border);
  @include fx-glass-surface(var(--color-shell-sidebar-bg));
  transition: width var(--duration-base) var(--ease-standard);
  z-index: $z-sidebar;
  flex-shrink: 0;

  &.--collapsed {
    width: var(--layout-sidebar-collapsed-width);
  }

  &.--drawer {
    background: var(--color-shell-backdrop);
    width: 100%;
    border-right: 0;
  }

  &__header {
    display: flex;
    align-items: center;
    gap: 10px;
    height: var(--layout-header-height);
    padding: 0 12px;
    flex-shrink: 0;
  }

  &.--collapsed &__header {
    justify-content: center;
    padding: 0 8px;
  }

  &__toggle,
  &__close {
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
    flex-shrink: 0;

    &:hover {
      background: var(--color-shell-sidebar-hover);
      color: var(--color-text);
    }
  }

  &__close {
    margin-inline-start: auto;
    width: 40px;
    height: 40px;
  }

  &__brand {
    @include fx-focus-ring;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    text-decoration: none;
    color: var(--color-text);
    font-weight: 700;
    font-size: var(--text-lg);
    letter-spacing: -0.02em;
  }

  &__brand-mark {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 26px;
    height: 26px;
    border-radius: var(--radius-sm);
    background: var(--gradient-brand);
    color: var(--color-shell-foreground);
    font-size: 14px;
    font-weight: 700;
  }

  &__workspace {
    padding: 4px 10px 8px;
    flex-shrink: 0;
  }

  &__body {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    padding: 4px 10px 12px;
    :deep(.fx-nav-item__link) { min-height: 39px; font-size: 14px; }
    @include fx-scrollbar;
  }
}
</style>
