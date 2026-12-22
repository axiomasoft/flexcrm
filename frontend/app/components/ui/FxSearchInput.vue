<script setup lang="ts">
import { NInput } from 'naive-ui'
import FxIcon from './FxIcon.vue'

const value = defineModel<string>({ required: true })

withDefaults(
  defineProps<{
    placeholder: string
    label?: string
    loading?: boolean
    disabled?: boolean
    maxlength?: number
    inputId?: string
  }>(),
  {
    label: undefined,
    loading: false,
    disabled: false,
    maxlength: 200,
    inputId: undefined,
  },
)

const emit = defineEmits<{ clear: [] }>()
</script>

<template>
  <NInput
    v-model:value="value"
    class="fx-search-input"
    :placeholder="placeholder"
    :maxlength="maxlength"
    :loading="loading"
    :disabled="disabled"
    clearable
    :input-props="{
      id: inputId,
      'aria-label': label || placeholder,
      enterkeyhint: 'search',
    }"
    @clear="emit('clear')"
  >
    <template #prefix><FxIcon name="search" :size="16" /></template>
  </NInput>
</template>

<style scoped>
.fx-search-input {
  width: 100%;
  min-width: 0;
}
.bar .fx-search-input {
  width: min(268px, 100%);
  margin-inline-start: auto;
}
@media (max-width: 767px), (pointer: coarse) {
  .fx-search-input {
    --layout-control-medium: var(--layout-touch-target);
  }
  .bar .fx-search-input {
    width: 100%;
    margin-inline-start: 0;
  }
}
</style>
