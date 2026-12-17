<script setup lang="ts">
import { useId } from 'vue'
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
  <div class="fx-view-bar" role="radiogroup" :aria-label="label">
    <label v-for="option in options" :key="option.id" class="fx-view-bar__option">
      <input
        type="radio"
        :name="name"
        :value="option.id"
        :checked="option.id === modelValue"
        :disabled="option.disabled"
        @change="!option.disabled && emit('update:modelValue', option.id)"
      />
      <span class="fx-view-bar__label">
        <FxIcon v-if="option.icon" :name="option.icon" :size="16" />
        {{ option.label }}
      </span>
    </label>
  </div>
</template>
