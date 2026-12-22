<script setup lang="ts">
import FxButton from '~/components/ui/FxButton.vue'
import { computed, ref } from 'vue'
import { useElementSize } from '@vueuse/core'
import { FxDropdown, type DropdownOption } from '~/components/ui/controls'
import type { TopNavItem } from '~/core/contracts/shell.contracts'
import { splitOverflowItems } from '~/core/navigation/navTree'
import FxCounterBadge from '~/components/ui/FxCounterBadge.vue'
import FxIcon from '~/components/ui/FxIcon.vue'

const RARE_PRIORITY_THRESHOLD = 50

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
const moreOpen = ref(false)
const openChildMenuId = ref<string | null>(null)

const effectiveWidth = computed(() => containerWidth.value || 900)

const maxVisibleCount = computed(() => {
  const w = effectiveWidth.value
  if (w < 236) return 1
  if (w < 360) return 2
  if (w < 520) return 3
  if (w < 680) return 4
  if (w < 840) return 5
  return 7
})

const split = computed(() => {
  const regularAndActiveCount = props.items.filter(
    (item) => (item.priority ?? 50) >= RARE_PRIORITY_THRESHOLD || item.id === props.activeItemId,
  ).length
  const limit = Math.min(maxVisibleCount.value, Math.max(regularAndActiveCount, 1))
  return splitOverflowItems(props.items, limit, props.activeItemId)
})

const overflowUnreadTotal = computed(() =>
  split.value.overflow.reduce((sum, item) => sum + (item.badge_count ?? 0), 0),
)

const overflowHasActive = computed(() =>
  Boolean(props.activeItemId && split.value.overflow.some((item) => item.id === props.activeItemId)),
)

const overflowOptions = computed<DropdownOption[]>(() =>
  split.value.overflow.map((item) => ({
    label: (item.badge_count ?? 0) > 0 ? `${item.title} (${item.badge_count})` : item.title,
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
  moreOpen.value = false
  openChildMenuId.value = null
  if (typeof key === 'string') {
    emit('navigate', key)
  }
}

function setChildMenuOpen(itemId: string, show: boolean): void {
  if (show) {
    openChildMenuId.value = itemId
  } else if (openChildMenuId.value === itemId) {
    openChildMenuId.value = null
  }
}
</script>

<template>
  <nav ref="barRef" class="fx-subnav" aria-label="Навигация раздела">
    <div class="fx-subnav__track">
      <template v-for="item in split.visible" :key="item.id">
        <div
          v-if="item.children?.length"
          class="fx-subnav__split"
          :class="{ '--active': item.id === activeItemId }"
        >
          <FxButton
            text
            class="fx-subnav__item --split-main"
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

          <FxDropdown
            :show="openChildMenuId === item.id"
            trigger="click"
            placement="bottom-start"
            :options="buildChildOptions(item)"
            @update:show="setChildMenuOpen(item.id, $event)"
            @select="handleDropdownSelect"
          >
            <FxButton
              text
              class="fx-subnav__item --split-toggle"
              :class="{ '--active': item.id === activeItemId }"
              :aria-label="`Подменю: ${item.title}`"
              aria-haspopup="menu"
              :aria-expanded="openChildMenuId === item.id"
            >
              <FxIcon name="chevron-down" :size="13" class="fx-subnav__arrow" />
            </FxButton>
          </FxDropdown>
        </div>

        <FxButton
          v-else
          text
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
        v-model:show="moreOpen"
        trigger="click"
        placement="bottom-end"
        :options="overflowOptions"
        @select="handleDropdownSelect"
      >
        <FxButton
          text
          class="fx-subnav__item --more"
          :class="{ '--active': overflowHasActive }"
          :aria-label="overflowUnreadTotal > 0 ? `Ещё разделы (${overflowUnreadTotal})` : 'Ещё разделы'"
          aria-haspopup="menu"
          :aria-expanded="moreOpen"
        >
          <span v-if="effectiveWidth >= 196" class="fx-subnav__text">Ещё</span>
          <FxIcon v-else name="more" :size="16" />
          <FxCounterBadge v-if="overflowUnreadTotal > 0" :count="overflowUnreadTotal" tone="primary" />
          <FxIcon
            v-if="effectiveWidth >= 196"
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
    width: 100%;
    min-width: 0;
    overflow-x: auto;
    scrollbar-width: none;

    &::-webkit-scrollbar {
      display: none;
    }
  }

  &__split {
    display: inline-flex;
    align-items: center;
    flex: 0 1 auto;
    min-width: 0;
    border-radius: var(--radius-md);

    &.--active {
      background: var(--color-shell-sidebar-active);
    }
  }

  &__item {
    @include fx-focus-ring;
    @include fx-interactive-item;
    position: relative;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    flex: 0 1 auto;
    min-width: 0;
    height: 32px;
    padding: 0 10px;
    border: 0;
    border-radius: var(--radius-md);
    background: transparent;
    color: var(--color-text-muted);
    font-size: var(--text-sm);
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

    &.--split-main {
      border-start-end-radius: 0;
      border-end-end-radius: 0;
      padding-inline-end: 6px;
    }

    &.--split-main.--active {
      background: transparent;
    }

    &.--split-toggle {
      flex: 0 0 auto;
      padding: 0 6px;
      border-start-start-radius: 0;
      border-end-start-radius: 0;
    }

    &.--split-toggle.--active {
      background: transparent;
    }

    &.--more {
      flex-shrink: 0;
      color: var(--color-text-muted);
    }

    @include fx-respond-below($bp-mobile) {
      height: 34px;
      padding: 0 9px;
    }
  }

  &__text {
    line-height: 1.15;
    min-width: 0;
    @include fx-truncate;
  }

  &__arrow {
    opacity: 0.78;
    flex-shrink: 0;
  }
}
</style>
