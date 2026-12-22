<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import { computed, ref, watch } from 'vue'
import type { SidebarEntry } from '~/core/contracts/shell.contracts'
import FxIcon from '~/components/ui/FxIcon.vue'
import NavGroup from './NavGroup.vue'
import NavItem from './NavItem.vue'

const props = withDefaults(
  defineProps<{
    entries: readonly SidebarEntry[]
    activeSectionId: string | null
    expandedGroupIds: readonly string[]
    collapsed?: boolean
  }>(),
  {
    collapsed: false,
  },
)

const emit = defineEmits<{
  toggleGroup: [groupId: string]
  select: [entry: SidebarEntry]
  quickCreate: [entry: SidebarEntry]
}>()

const showMore = ref(false)

const primaryEntries = computed(() =>
  props.entries.filter((e) => (e.section_group ?? 'primary') === 'primary'),
)
const secondaryEntries = computed(() =>
  props.entries.filter((e) => e.section_group === 'secondary'),
)
const moreEntries = computed(() => props.entries.filter((e) => e.section_group === 'more'))

function containsActive(entries: readonly SidebarEntry[], activeId: string | null): boolean {
  if (!activeId) return false
  for (const entry of entries) {
    if (entry.id === activeId) return true
    if (entry.children?.length && containsActive(entry.children, activeId)) return true
  }
  return false
}

const hasActiveMore = computed(() => containsActive(moreEntries.value, props.activeSectionId))

watch(
  hasActiveMore,
  (active) => {
    if (active) showMore.value = true
  },
  { immediate: true },
)

function isGroupExpanded(id: string): boolean {
  return props.expandedGroupIds.includes(id)
}
</script>

<template>
  <div class="fx-nav-tree" :class="{ '--collapsed': collapsed }">
    <ul class="fx-nav-tree__list">
      <li v-for="entry in primaryEntries" :key="entry.id">
        <NavGroup
          v-if="entry.type === 'group'"
          :entry="entry"
          :active-section-id="activeSectionId"
          :expanded="isGroupExpanded(entry.id)"
          :collapsed="collapsed"
          :is-group-expanded-fn="isGroupExpanded"
          @toggle="emit('toggleGroup', $event)"
          @select="emit('select', $event)"
          @quick-create="emit('quickCreate', $event)"
        />
        <NavItem
          v-else
          :entry="entry"
          :active="entry.id === activeSectionId"
          :collapsed="collapsed"
          @select="emit('select', $event)"
          @quick-create="emit('quickCreate', $event)"
        />
      </li>
    </ul>

    <div v-if="secondaryEntries.length" class="fx-nav-tree__divider" />

    <ul v-if="secondaryEntries.length" class="fx-nav-tree__list">
      <li v-for="entry in secondaryEntries" :key="entry.id">
        <NavGroup
          v-if="entry.type === 'group'"
          :entry="entry"
          :active-section-id="activeSectionId"
          :expanded="isGroupExpanded(entry.id)"
          :collapsed="collapsed"
          :is-group-expanded-fn="isGroupExpanded"
          @toggle="emit('toggleGroup', $event)"
          @select="emit('select', $event)"
          @quick-create="emit('quickCreate', $event)"
        />
        <NavItem
          v-else
          :entry="entry"
          :active="entry.id === activeSectionId"
          :collapsed="collapsed"
          @select="emit('select', $event)"
          @quick-create="emit('quickCreate', $event)"
        />
      </li>
    </ul>

    <div v-if="moreEntries.length" class="fx-nav-tree__more">
      <FxButton
        text
        class="fx-nav-tree__more-btn"
        :class="{ '--collapsed': collapsed, '--has-active-child': hasActiveMore }"
        :aria-label="collapsed ? (showMore ? 'Свернуть дополнительные разделы' : 'Ещё разделы') : undefined"
        :aria-expanded="showMore"
        @click="showMore = !showMore"
      >
        <FxIcon name="more" :size="16" />
        <span v-if="!collapsed">{{ showMore ? 'Свернуть' : 'Ещё' }}</span>
      </FxButton>

      <ul v-if="showMore" class="fx-nav-tree__list --more">
        <li v-for="entry in moreEntries" :key="entry.id">
          <NavGroup
            v-if="entry.type === 'group'"
            :entry="entry"
            :active-section-id="activeSectionId"
            :expanded="isGroupExpanded(entry.id)"
            :collapsed="collapsed"
            :is-group-expanded-fn="isGroupExpanded"
            @toggle="emit('toggleGroup', $event)"
            @select="emit('select', $event)"
            @quick-create="emit('quickCreate', $event)"
          />
          <NavItem
            v-else
            :entry="entry"
            :active="entry.id === activeSectionId"
            :collapsed="collapsed"
            @select="emit('select', $event)"
            @quick-create="emit('quickCreate', $event)"
          />
        </li>
      </ul>
    </div>
  </div>
</template>

<style scoped lang="scss">
.fx-nav-tree {
  display: flex;
  flex-direction: column;
  gap: 8px;

  &__list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 2px;

    &.--more {
      margin-top: 4px;
    }
  }

  &__divider {
    height: 1px;
    margin: 4px 8px;
    background: var(--color-border);
  }

  &__more-btn {
    justify-content: flex-start;
    @include fx-focus-ring;
    @include fx-interactive-item;
    display: flex;
    align-items: center;
    gap: 10px;
    width: 100%;
    min-height: 32px;
    padding: 6px 10px;
    border: 0;
    border-radius: var(--radius-md);
    background: transparent;
    color: var(--color-text-muted);
    font-size: var(--text-sm);
    font-weight: 500;
    cursor: pointer;

    &:hover {
      background: var(--color-shell-sidebar-hover);
      color: var(--color-text);
    }

    &.--has-active-child {
      color: var(--color-action-primary);
      background: var(--color-shell-sidebar-active);
      font-weight: 600;
    }

    &.--collapsed {
      justify-content: center;
      padding: 6px;
    }
  }
}
</style>
