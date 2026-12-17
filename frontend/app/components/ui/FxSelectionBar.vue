<script setup lang="ts">
import { useId } from 'vue'
import FxButton from './FxButton.vue'

defineProps<{
  count: number
  label: string
  actions: readonly { id: string; label: string; disabled?: boolean; reason?: string }[]
}>()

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
    <strong aria-hidden="true">{{ label }}: {{ count }}</strong>
    <div v-for="(action, index) in actions" :key="action.id" class="fx-selection-bar__action">
      <FxButton
        :disabled="action.disabled"
        :aria-describedby="action.disabled && action.reason ? `${id}-${index}` : undefined"
        @click="!action.disabled && emit('action', action.id)"
      >
        {{ action.label }}
      </FxButton>
      <small v-if="action.disabled && action.reason" :id="`${id}-${index}`">
        {{ action.reason }}
      </small>
    </div>
    <slot name="extra" />
    <FxButton secondary @click="emit('clear')">Снять выделение</FxButton>
  </div>
</template>
