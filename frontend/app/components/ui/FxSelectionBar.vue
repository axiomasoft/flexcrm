<script setup lang="ts">
import { useId } from 'vue'
import FxButton from './FxButton.vue'

defineOptions({ inheritAttrs: false })

withDefaults(
  defineProps<{
    count: number
    label: string
    actions: readonly { id: string; label: string; disabled?: boolean; reason?: string }[]
    clearLabel?: string
    busy?: boolean
    reserveHeight?: boolean
  }>(),
  {
    clearLabel: 'Снять выделение',
    busy: false,
    reserveHeight: false,
  },
)

const emit = defineEmits<{
  action: [id: string]
  clear: []
}>()
const id = useId()
</script>

<template>
  <span class="fx-selection-bar__announcement" role="status" aria-atomic="true">
    {{ count > 0 ? `${label}: ${count}` : '' }}
  </span>
  <div v-if="count > 0" v-bind="$attrs" class="fx-selection-bar" role="group" :aria-label="label">
    <strong class="fx-selection-bar__count" aria-hidden="true">{{ label }}: {{ count }}</strong>
    <div v-for="(action, index) in actions" :key="action.id" class="fx-selection-bar__action">
      <FxButton
        :disabled="busy || action.disabled"
        :aria-describedby="action.disabled && action.reason ? `${id}-${index}` : undefined"
        @click="!busy && !action.disabled && emit('action', action.id)"
      >
        {{ action.label }}
      </FxButton>
      <small v-if="action.disabled && action.reason" :id="`${id}-${index}`" :title="action.reason">
        {{ action.reason }}
      </small>
    </div>
    <slot name="extra" />
    <FxButton class="fx-selection-bar__clear" secondary :disabled="busy" @click="!busy && emit('clear')">
      {{ clearLabel }}
    </FxButton>
  </div>
  <div
    v-else-if="$slots.idle"
    v-bind="$attrs"
    class="fx-selection-bar__idle"
    role="group"
  >
    <slot name="idle" />
  </div>
  <div
    v-else-if="reserveHeight"
    v-bind="$attrs"
    class="fx-selection-bar__idle fx-selection-bar__idle--empty"
    aria-hidden="true"
  />
</template>

<style scoped>
.fx-selection-bar,
.fx-selection-bar__idle {
  display: flex;
  align-items: center;
  flex-wrap: nowrap;
  flex-shrink: 0;
  white-space: nowrap;
  overflow-x: auto;
  overflow-y: hidden;
  gap: var(--spacing-xs);
  height: calc(var(--layout-control-medium) + var(--spacing-xs) * 2 + 2px);
  padding: var(--spacing-xs) var(--spacing-sm);
  border: 1px solid transparent;
  border-radius: var(--radius-md);
  box-sizing: border-box;
  min-width: 0;
}
.fx-selection-bar {
  border-color: var(--color-border-strong);
  background: color-mix(in srgb, var(--color-action-primary) 8%, var(--color-bg-elevated));
  color: var(--color-text);
}
.fx-selection-bar__idle--empty {
  pointer-events: none;
  visibility: hidden;
}
.fx-selection-bar > *,
.fx-selection-bar__idle > * {
  flex-shrink: 0;
}
.fx-selection-bar__action {
  display: flex;
  align-items: center;
  flex-wrap: nowrap;
  gap: var(--spacing-xs);
}
.fx-selection-bar__action small {
  max-width: 24ch;
  overflow: hidden;
  text-overflow: ellipsis;
}
.fx-selection-bar__clear {
  margin-inline-start: auto;
}
@media (max-width: 767px), (pointer: coarse) {
  .fx-selection-bar,
  .fx-selection-bar__idle {
    height: calc(var(--layout-touch-target) + var(--spacing-xs) * 2 + 2px);
  }
  .fx-selection-bar__clear {
    margin-inline-start: 0;
  }
}
</style>
