<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import { computed, ref } from 'vue'
import { FxPopover, FxCollapseTransition } from '~/components/ui/controls'
import type { SidebarEntry } from '~/core/contracts/shell.contracts'
import { getGroupUnreadTotal } from '~/core/navigation/navTree'
import FxCounterBadge from '~/components/ui/FxCounterBadge.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import NavItem from './NavItem.vue'

defineOptions({ name: 'NavGroup' })

const props = withDefaults(
  defineProps<{
    entry: SidebarEntry
    activeSectionId: string | null
    expanded?: boolean
    collapsed?: boolean
    isGroupExpandedFn?: (id: string) => boolean
  }>(),
  {
    expanded: false,
    collapsed: false,
    isGroupExpandedFn: undefined,
  },
)

const emit = defineEmits<{
  toggle: [groupId: string]
  select: [entry: SidebarEntry]
  quickCreate: [entry: SidebarEntry]
}>()

const flyoutOpen = ref(false)

const unreadTotal = computed(() => getGroupUnreadTotal(props.entry))

const hasActiveChild = computed(() => {
  function check(items: readonly SidebarEntry[] | undefined): boolean {
    if (!items) return false
    for (const item of items) {
      if (item.id === props.activeSectionId) return true
      if (item.children && check(item.children)) return true
    }
    return false
  }
  return check(props.entry.children)
})

function handleSelectChild(item: SidebarEntry): void {
  flyoutOpen.value = false
  emit('select', item)
}
</script>

<template>
  <div
    class="fx-nav-group"
    :class="{
      '--expanded': expanded && !collapsed,
      '--collapsed': collapsed,
      '--has-active-child': hasActiveChild,
    }"
  >
    <FxPopover
      v-if="collapsed"
      v-model:show="flyoutOpen"
      trigger="click"
      placement="right-start"
      :show-arrow="false"
      :raw="false"
    >
      <template #trigger>
        <FxButton
          text
          class="fx-nav-group__trigger --collapsed"
          :class="{ '--has-active-child': hasActiveChild }"
          :aria-label="unreadTotal > 0 ? `${entry.title}, ${unreadTotal}` : entry.title"
          aria-haspopup="true"
          :aria-expanded="flyoutOpen"
        >
          <span class="fx-nav-group__icon">
            <FxIcon :name="entry.icon ?? 'layers'" :size="18" />
          </span>
          <span v-if="unreadTotal > 0" class="fx-nav-group__dot">
            <FxCounterBadge :count="unreadTotal" dot />
          </span>
        </FxButton>
      </template>

      <div class="fx-nav-group__flyout">
        <div class="fx-nav-group__flyout-title">{{ entry.title }}</div>
        <div class="fx-nav-group__flyout-list">
          <template v-for="child in entry.children ?? []" :key="child.id">
            <NavGroup
              v-if="child.type === 'group'"
              :entry="child"
              :active-section-id="activeSectionId"
              :expanded="true"
              :collapsed="false"
              :is-group-expanded-fn="isGroupExpandedFn"
              @toggle="emit('toggle', $event)"
              @select="handleSelectChild"
              @quick-create="emit('quickCreate', $event)"
            />
            <NavItem
              v-else
              :entry="child"
              :active="child.id === activeSectionId"
              @select="handleSelectChild"
              @quick-create="emit('quickCreate', $event)"
            />
          </template>
        </div>
      </div>
    </FxPopover>

    <template v-else>
      <FxButton
        text
        class="fx-nav-group__trigger"
        :class="{ '--has-active-child': hasActiveChild }"
        :aria-expanded="expanded"
        @click="emit('toggle', entry.id)"
      >
        <span class="fx-nav-group__icon">
          <FxIcon :name="entry.icon ?? 'layers'" :size="18" />
        </span>
        <span class="fx-nav-group__title">{{ entry.title }}</span>
        <FxCounterBadge v-if="!expanded && unreadTotal > 0" :count="unreadTotal" tone="primary" />
        <span class="fx-nav-group__chevron" :class="{ '--rotated': expanded }">
          <FxIcon name="chevron-down" :size="15" />
        </span>
      </FxButton>

      <FxCollapseTransition :show="expanded">
        <ul class="fx-nav-group__children">
          <li v-for="child in entry.children ?? []" :key="child.id">
            <NavGroup
              v-if="child.type === 'group'"
              :entry="child"
              :active-section-id="activeSectionId"
              :expanded="isGroupExpandedFn ? isGroupExpandedFn(child.id) : false"
              :collapsed="false"
              :is-group-expanded-fn="isGroupExpandedFn"
              @toggle="emit('toggle', $event)"
              @select="emit('select', $event)"
              @quick-create="emit('quickCreate', $event)"
            />
            <NavItem
              v-else
              :entry="child"
              :active="child.id === activeSectionId"
              nested
              @select="emit('select', $event)"
              @quick-create="emit('quickCreate', $event)"
            />
          </li>
        </ul>
      </FxCollapseTransition>
    </template>
  </div>
</template>

<style scoped lang="scss">
.fx-nav-group {
  display: flex;
  flex-direction: column;
  gap: 2px;

  &__trigger {
    @include fx-focus-ring;
    @include fx-interactive-item;
    position: relative;
    display: flex;
    align-items: center;
    gap: 10px;
    width: 100%;
    min-height: 36px;
    padding: 6px 10px;
    border: 0;
    border-radius: var(--radius-md);
    background: transparent;
    color: var(--color-text);
    font-size: var(--text-base);
    font-weight: 500;
    text-align: left;
    cursor: pointer;

    &:hover {
      background: var(--color-shell-sidebar-hover);
    }

    &.--has-active-child {
      color: var(--color-action-primary);
      background: color-mix(in srgb, var(--color-shell-sidebar-active) 72%, transparent);
      font-weight: 600;

      &::before {
        content: '';
        position: absolute;
        left: 0;
        top: 7px;
        bottom: 7px;
        width: 3px;
        border-radius: var(--radius-full);
        background: var(--color-action-primary);
      }
    }

    &.--collapsed {
      justify-content: center;
      padding: 8px;
    }
  }

  &__icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 20px;
    height: 20px;
    color: var(--color-text-muted);
    flex-shrink: 0;
  }

  &__trigger.--has-active-child &__icon {
    color: var(--color-action-primary);
  }

  &__title {
    @include fx-truncate;
    flex: 1;
  }

  &__dot {
    position: absolute;
    top: 6px;
    right: 8px;
  }

  &__chevron {
    display: inline-flex;
    align-items: center;
    color: var(--color-text-muted);
    transition: transform var(--duration-fast) var(--ease-standard);

    &.--rotated {
      transform: rotate(180deg);
    }
  }

  &__children {
    list-style: none;
    margin: 2px 0 4px 10px;
    padding: 0 0 0 8px;
    border-left: 1px solid var(--color-border);
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  &__flyout {
    min-width: 210px;
  }

  &__flyout-title {
    padding: 4px 8px 8px;
    font-size: var(--text-xs);
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--color-text-muted);
    border-bottom: 1px solid var(--color-border);
    margin-bottom: 6px;
  }

  &__flyout-list {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }
}
</style>
