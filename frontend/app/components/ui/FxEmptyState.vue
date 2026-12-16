<script setup lang="ts">
import { NEmpty, NText } from 'naive-ui'
import FxIcon from './FxIcon.vue'

withDefaults(
  defineProps<{
    icon?: string
    title: string
    description?: string
  }>(),
  {
    icon: 'folder',
    description: '',
  },
)
</script>

<template>
  <NEmpty class="fx-empty-state" :description="title">
    <template #icon><FxIcon :name="icon" :size="30" /></template>
    <template #extra>
      <NText v-if="description" depth="3">{{ description }}</NText>
      <div v-if="$slots.actions" class="fx-empty-state__actions"><slot name="actions" /></div>
    </template>
  </NEmpty>
</template>
<style scoped lang="scss">
.fx-empty-state {
  padding: var(--spacing-xl) var(--spacing-lg);
  border: 1px dashed var(--color-border-strong);
  border-radius: var(--radius-lg);
  background: var(--color-bg-subtle);
}
.fx-empty-state :deep(.n-empty__extra) {
  max-width: 440px;
  text-align: center;
}
.fx-empty-state__actions {
  margin-top: var(--spacing-md);
}
</style>
