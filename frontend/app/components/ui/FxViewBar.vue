<script setup lang="ts">
import { useId } from 'vue'
import { NRadioButton, NRadioGroup } from 'naive-ui'
import FxIcon from './FxIcon.vue'

defineProps<{
  modelValue: string
  options: readonly { id: string; label: string; icon?: string; disabled?: boolean }[]
  label: string
}>()

const emit = defineEmits<{ 'update:modelValue': [id: string] }>()
const name = useId()
</script>

<template>
  <NRadioGroup class="fx-view-bar" role="radiogroup" :name="name" :value="modelValue" :aria-label="label"
    @update:value="emit('update:modelValue', String($event))">
    <NRadioButton v-for="option in options" :key="option.id" :value="option.id"
      :data-view-id="option.id" :disabled="option.disabled" :title="option.label" :aria-label="option.label">
      <span class="fx-view-bar__label">
        <FxIcon v-if="option.icon" :name="option.icon" :size="16" />
        {{ option.label }}
      </span>
    </NRadioButton>
  </NRadioGroup>
</template>

<style scoped>
.fx-view-bar.n-radio-group {
  display: inline-flex;
  flex-wrap: nowrap;
  max-width: 100%;
  height: auto;
  background: var(--color-bg-subtle);
  border-radius: var(--radius-md);
}
.fx-view-bar__label {
  display: flex;
  align-items: center;
  gap: var(--spacing-2xs);
  white-space: nowrap;
}
.fx-view-bar :deep(label:has(input:focus-visible)) {
  outline: 2px solid var(--color-focus-ring);
  outline-offset: 2px;
}
@media (max-width: 767px), (pointer: coarse) {
  .fx-view-bar { --layout-control-medium: var(--layout-touch-target); }
  .fx-view-bar.n-radio-group { flex-wrap: wrap; }
  .fx-view-bar :deep(.n-radio-button) {
    min-height: var(--layout-touch-target);
    min-width: var(--layout-touch-target);
  }
}
@media (forced-colors: active) {
  .fx-view-bar :deep(label:has(input:checked)) { outline: 2px solid Highlight; }
}
</style>
