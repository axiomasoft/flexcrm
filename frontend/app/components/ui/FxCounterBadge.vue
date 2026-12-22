<script setup vapor lang="ts">
import { computed } from 'vue'
import type { BadgeTone } from '~/core/contracts/shell.contracts'

const props = withDefaults(
  defineProps<{
    count?: number
    tone?: BadgeTone
    max?: number
    dot?: boolean
  }>(),
  {
    count: 0,
    tone: 'primary',
    max: 99,
    dot: false,
  },
)

const visible = computed(() => props.count > 0)
const displayText = computed(() => (props.count > props.max ? `${props.max}+` : String(props.count)))
const ariaLabel = computed(() => `${props.count} непрочитанных`)
</script>

<template>
  <span
    v-if="visible"
    class="fx-counter fx-tabular"
    :class="[`--${tone}`, { '--dot': dot }]"
    :aria-label="ariaLabel"
  >
    <template v-if="!dot">{{ displayText }}</template>
  </span>
</template>

<style scoped lang="scss">
.fx-counter {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 18px;
  height: 18px;
  padding: 0 5px;
  border-radius: var(--radius-full);
  font-size: 11px;
  font-weight: 600;
  line-height: 1;
  color: var(--color-on-primary);
  background-color: var(--color-shell-counter-primary);
  flex-shrink: 0;
  user-select: none;

  &.--alert {
    background-color: var(--color-shell-counter-alert);
    color: var(--color-shell-foreground);
  }

  &.--muted {
    background-color: var(--color-border-strong);
    color: var(--color-text);
  }

  &.--dot {
    min-width: 8px;
    width: 8px;
    height: 8px;
    padding: 0;
  }
}
</style>
