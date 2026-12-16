<script setup lang="ts">
import { NInput } from 'naive-ui'
import FxIcon from './FxIcon.vue'
const value = defineModel<string>({ required: true })
defineProps<{ placeholder: string; label?: string }>()
</script>
<template>
  <NInput
    v-model:value="value"
    class="fx-search-input"
    :placeholder="placeholder"
    :maxlength="200"
    clearable
    :input-props="{ 'aria-label': label || placeholder }"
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
@media (max-width: 767px) {
  .bar .fx-search-input {
    width: 100%;
  }
}
</style>
