<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import { computed } from 'vue'
import { FxTooltip } from '~/components/ui/controls'
import type { SidebarEntry } from '~/core/contracts/shell.contracts'
import FxCounterBadge from '~/components/ui/FxCounterBadge.vue'
import FxIcon from '~/components/ui/FxIcon.vue'

const props = withDefaults(
  defineProps<{
    entry: SidebarEntry
    active?: boolean
    collapsed?: boolean
    nested?: boolean
  }>(),
  {
    active: false,
    collapsed: false,
    nested: false,
  },
)

const emit = defineEmits<{
  select: [entry: SidebarEntry]
  quickCreate: [entry: SidebarEntry]
}>()

const hasBadge = computed(() => (props.entry.badge_count ?? 0) > 0)
</script>

<template>
  <FxTooltip :disabled="!collapsed" placement="right" trigger="hover">
    <template #trigger>
      <div
        class="fx-nav-item"
        :class="{
          '--active': active,
          '--collapsed': collapsed,
          '--nested': nested,
        }"
      >
        <FxButton
          text
          class="fx-nav-item__link"
          :data-sidebar-item="entry.id"
          :aria-label="
            collapsed
              ? hasBadge
                ? `${entry.title}, ${entry.badge_count}`
                : entry.title
              : undefined
          "
          :aria-current="active ? 'page' : undefined"
          @click="emit('select', entry)"
        >
          <span class="fx-nav-item__icon">
            <FxIcon :name="entry.icon" :size="18" />
          </span>

          <span v-if="!collapsed" class="fx-nav-item__label">
            {{ entry.title }}
          </span>

          <span v-if="hasBadge && !collapsed" class="fx-nav-item__counter">
            <FxCounterBadge :count="entry.badge_count" :tone="entry.badge_tone ?? 'primary'" />
          </span>

          <span v-if="hasBadge && collapsed" class="fx-nav-item__dot">
            <FxCounterBadge :count="entry.badge_count" :tone="entry.badge_tone ?? 'primary'" dot />
          </span>
        </FxButton>

        <FxButton
          text
          v-if="entry.quick_create && !collapsed"
          class="fx-nav-item__plus"
          :title="entry.quick_create.title"
          :aria-label="entry.quick_create.title"
          @click.stop="emit('quickCreate', entry)"
        >
          <FxIcon name="plus" :size="14" />
        </FxButton>
      </div>
    </template>
    <span>{{ entry.title }}</span>
  </FxTooltip>
</template>

<style scoped lang="scss">
.fx-nav-item {
  position: relative;
  display: flex;
  align-items: center;
  border-radius: var(--radius-md);
  @include fx-interactive-item;

  &__link {
    @include fx-focus-ring;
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
    @include fx-interactive-item;

    &:hover {
      background: var(--color-shell-sidebar-hover);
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

  &__label {
    @include fx-truncate;
    flex: 1;
  }

  &__counter {
    margin-left: auto;
    display: inline-flex;
    align-items: center;
  }

  &__dot {
    position: absolute;
    top: 6px;
    right: 8px;
  }

  &__plus {
    @include fx-focus-ring;
    position: absolute;
    right: 6px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 22px;
    height: 22px;
    border: 0;
    border-radius: var(--radius-sm);
    background: var(--color-bg-elevated);
    color: var(--color-text-muted);
    box-shadow: var(--shadow-sm);
    opacity: 0;
    cursor: pointer;
    transition: opacity var(--duration-fast) var(--ease-standard);

    &:hover {
      color: var(--color-action-primary);
    }
  }

  &:hover &__plus,
  &:focus-within &__plus {
    opacity: 1;
  }

  &:hover:has(&__plus) &__counter {
    opacity: 0;
  }

  &.--nested &__link {
    padding-left: 16px;
    min-height: 34px;
    font-size: var(--text-sm);
  }

  &.--active &__link {
    background: var(--color-shell-sidebar-active);
    color: var(--color-action-primary);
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

  &.--active &__icon {
    color: var(--color-action-primary);
  }

  &.--collapsed &__link {
    justify-content: center;
    padding: 8px;
  }
}
</style>
