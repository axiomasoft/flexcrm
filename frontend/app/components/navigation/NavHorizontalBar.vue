<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import { computed, ref } from 'vue'
import { useElementSize } from '@vueuse/core'
import { FxDropdown, type DropdownOption } from '~/components/ui/controls'
import type { TopNavItem } from '~/core/contracts/shell.contracts'
import { splitOverflowItems } from '~/core/navigation/navTree'
import FxCounterBadge from '~/components/ui/FxCounterBadge.vue'
import FxIcon from '~/components/ui/FxIcon.vue'

const props = withDefaults(
  defineProps<{
    items: readonly TopNavItem[]
    activeItemId?: string | null
  }>(),
  {
    activeItemId: null,
  },
)

const emit = defineEmits<{
  navigate: [route: string]
}>()

const barRef = ref<HTMLElement | null>(null)
const { width: containerWidth } = useElementSize(barRef)

const maxVisibleCount = computed(() => {
  const w = containerWidth.value || 900
  if (w < 236) return 1
  if (w < 360) return 2
  if (w < 520) return 3
  if (w < 680) return 4
  if (w < 840) return 5
  return 7
})

const split = computed(() =>
  splitOverflowItems(props.items, maxVisibleCount.value, props.activeItemId),
)

const overflowOptions = computed<DropdownOption[]>(() =>
  split.value.overflow.map((item) => ({
    label: item.title,
    key: item.route,
  })),
)

function buildChildOptions(item: TopNavItem): DropdownOption[] {
  return (item.children ?? []).map((child) => ({
    label: child.title,
    key: child.route,
  }))
}

function handleDropdownSelect(key: string | number): void {
  if (typeof key === 'string') {
    emit('navigate', key)
  }
}
</script>

<template>
  <nav ref="barRef" class="fx-subnav" aria-label="Навигация раздела">
    <div class="fx-subnav__track">
      <template v-for="item in split.visible" :key="item.id">
        <FxDropdown
          v-if="item.children?.length"
          trigger="hover"
          :options="buildChildOptions(item)"
          @select="handleDropdownSelect"
        >
          <FxButton
            text
            class="fx-subnav__item --has-menu"
            :class="{ '--active': item.id === activeItemId }"
            @click="emit('navigate', item.route)"
          >
            <span class="fx-subnav__text">{{ item.title }}</span>
            <FxCounterBadge
              v-if="(item.badge_count ?? 0) > 0"
              :count="item.badge_count"
              :tone="item.badge_tone ?? 'primary'"
            />
            <FxIcon name="chevron-down" :size="13" class="fx-subnav__arrow" />
          </FxButton>
        </FxDropdown>

        <FxButton
          text
          v-else
          class="fx-subnav__item"
          :class="{ '--active': item.id === activeItemId }"
          :aria-current="item.id === activeItemId ? 'page' : undefined"
          @click="emit('navigate', item.route)"
        >
          <span class="fx-subnav__text">{{ item.title }}</span>
          <FxCounterBadge
            v-if="(item.badge_count ?? 0) > 0"
            :count="item.badge_count"
            :tone="item.badge_tone ?? 'primary'"
          />
        </FxButton>
      </template>

      <FxDropdown
        v-if="split.overflow.length > 0"
        trigger="click"
        :options="overflowOptions"
        @select="handleDropdownSelect"
      >
        <FxButton text class="fx-subnav__item --more" aria-label="Ещё разделы">
          <span v-if="containerWidth >= 196" class="fx-subnav__text">Ещё</span
          ><FxIcon v-else name="more" :size="16" />
          <FxIcon
            v-if="containerWidth >= 196"
            name="chevron-down"
            :size="13"
            class="fx-subnav__arrow"
          />
        </FxButton>
      </FxDropdown>
    </div>
  </nav>
</template>

<style scoped lang="scss">
.fx-subnav {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  height: 100%;

  &__track {
    display: flex;
    align-items: center;
    gap: 4px;
    min-width: 0;
    overflow-x: auto;
    scrollbar-width: none;

    &::-webkit-scrollbar {
      display: none;
    }
  }

  &__item {
    @include fx-focus-ring;
    @include fx-interactive-item;
    position: relative;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 36px;
    padding: 0 11px;
    border: 0;
    border-radius: var(--radius-md);
    background: transparent;
    color: var(--color-text-muted);
    font-size: var(--text-base);
    font-weight: 500;
    white-space: nowrap;
    cursor: pointer;

    &:hover {
      background: var(--color-shell-sidebar-hover);
      color: var(--color-text);
    }

    &.--active {
      color: var(--color-action-primary);
      background: var(--color-shell-sidebar-active);
      font-weight: 600;
    }

    &.--more {
      color: var(--color-text-muted);
    }
  }

  &__text {
    line-height: 1;
  }

  &__arrow {
    opacity: 0.72;
  }
}
</style>
