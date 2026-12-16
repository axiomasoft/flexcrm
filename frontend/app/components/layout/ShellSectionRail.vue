<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import { computed } from 'vue'
import { FxTooltip } from '~/components/ui/controls'
import FxCounterBadge from '~/components/ui/FxCounterBadge.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import type { WorkspaceRailTab } from '~/core/contracts/shell.contracts'

const props = withDefaults(
  defineProps<{
    tabs: readonly WorkspaceRailTab[]
    activeTabId?: string | null
    showSecondaryList?: boolean
  }>(),
  {
    activeTabId: null,
    showSecondaryList: true,
  },
)

const emit = defineEmits<{
  selectTab: [tab: WorkspaceRailTab]
}>()

const topTabs = computed(() => props.tabs.filter((t) => t.position !== 'bottom'))
const bottomTabs = computed(() => props.tabs.filter((t) => t.position === 'bottom'))
</script>

<template>
  <div class="fx-rail-shell">
    <nav class="fx-rail" aria-label="Вкладки приложения">
      <div class="fx-rail__group">
        <FxTooltip v-for="tab in topTabs" :key="tab.id" placement="right" trigger="hover">
          <template #trigger>
            <FxButton
              text
              class="fx-rail__tab"
              :class="{ '--active': tab.id === activeTabId }"
              :aria-current="tab.id === activeTabId ? 'page' : undefined"
              @click="emit('selectTab', tab)"
            >
              <span class="fx-rail__tab-icon">
                <FxIcon :name="tab.icon" :size="20" />
                <FxCounterBadge
                  v-if="(tab.badge_count ?? 0) > 0"
                  :count="tab.badge_count"
                  :tone="tab.badge_tone ?? 'primary'"
                  class="fx-rail__badge"
                />
              </span>
              <span class="fx-rail__tab-label">{{ tab.title }}</span>
            </FxButton>
          </template>
          {{ tab.title }}
        </FxTooltip>
      </div>

      <div v-if="bottomTabs.length" class="fx-rail__group --bottom">
        <FxTooltip v-for="tab in bottomTabs" :key="tab.id" placement="right" trigger="hover">
          <template #trigger>
            <FxButton
              text
              class="fx-rail__tab"
              :class="{ '--active': tab.id === activeTabId }"
              :aria-current="tab.id === activeTabId ? 'page' : undefined"
              @click="emit('selectTab', tab)"
            >
              <span class="fx-rail__tab-icon">
                <FxIcon :name="tab.icon" :size="20" />
              </span>
              <span class="fx-rail__tab-label">{{ tab.title }}</span>
            </FxButton>
          </template>
          {{ tab.title }}
        </FxTooltip>
      </div>
    </nav>

    <div v-if="showSecondaryList && $slots.list" class="fx-rail-shell__list">
      <slot name="list" />
    </div>

    <div class="fx-rail-shell__content">
      <slot />
    </div>
  </div>
</template>

<style scoped lang="scss">
.fx-rail-shell {
  display: flex;
  height: 100%;
  min-height: 0;
  border-radius: var(--radius-lg);
  overflow: hidden;
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  box-shadow: var(--shadow-sm);

  &__list {
    width: 300px;
    border-right: 1px solid var(--color-border);
    background: var(--color-bg-elevated);
    display: flex;
    flex-direction: column;
    min-height: 0;
    flex-shrink: 0;

    @include fx-respond-below($bp-tablet) {
      width: 248px;
    }

    @include fx-respond-below($bp-mobile) {
      display: none;
    }
  }

  &__content {
    flex: 1;
    min-width: 0;
    min-height: 0;
    display: flex;
    flex-direction: column;
    background: var(--color-bg-elevated);
  }
}

.fx-rail {
  width: var(--layout-rail-width);
  background: var(--color-shell-rail-bg);
  border-right: 1px solid var(--color-border);
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  padding: 10px 6px;
  flex-shrink: 0;

  @include fx-respond-below($bp-mobile) {
    width: 54px;
    padding: 8px 4px;
  }

  &__group {
    display: flex;
    flex-direction: column;
    gap: 6px;
  }

  &__tab {
    @include fx-focus-ring;
    @include fx-interactive-item;
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 4px;
    width: 100%;
    padding: 8px 2px;
    border: 0;
    border-radius: var(--radius-md);
    background: transparent;
    color: var(--color-text-muted);
    cursor: pointer;

    &:hover {
      background: var(--color-shell-sidebar-hover);
      color: var(--color-text);
    }

    &.--active {
      background: var(--color-shell-rail-active);
      color: var(--color-action-primary);
    }
  }

  &__tab-icon {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: center;
  }

  &__badge {
    position: absolute;
    top: -6px;
    right: -11px;
    transform: scale(0.84);
  }

  &__tab-label {
    font-size: 10px;
    font-weight: 500;
    line-height: 1.1;
    max-width: 100%;
    @include fx-truncate;
  }
}
</style>
