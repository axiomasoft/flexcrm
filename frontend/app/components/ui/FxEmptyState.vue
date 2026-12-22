<script setup lang="ts">
import { computed } from 'vue'
import { NEmpty, NText } from 'naive-ui'
import FxButton from './FxButton.vue'
import FxIcon from './FxIcon.vue'

const props = withDefaults(
  defineProps<{
    icon?: string
    title: string
    description?: string
    variant?: 'default' | 'search' | 'forbidden'
    actionLabel?: string
    resetLabel?: string
  }>(),
  {
    icon: undefined,
    description: '',
    variant: 'default',
    actionLabel: '',
    resetLabel: '',
  },
)

const emit = defineEmits<{
  action: []
  reset: []
}>()

const resolvedIcon = computed(() => {
  if (props.icon) return props.icon
  if (props.variant === 'search') return 'search'
  if (props.variant === 'forbidden') return 'shield'
  return 'folder'
})
</script>

<template>
  <NEmpty
    class="fx-empty-state"
    :data-variant="variant"
    role="status"
    :description="title"
  >
    <template #icon><FxIcon :name="resolvedIcon" :size="30" /></template>
    <template #extra>
      <NText v-if="description" class="fx-empty-state__description" depth="3">{{ description }}</NText>
      <div v-if="$slots.actions || actionLabel || resetLabel" class="fx-empty-state__actions">
        <slot name="actions">
          <FxButton
            v-if="variant !== 'search' && actionLabel"
            type="primary"
            secondary
            @click="emit('action')"
          >
            {{ actionLabel }}
          </FxButton>
          <FxButton v-if="resetLabel" secondary @click="emit('reset')">
            {{ resetLabel }}
          </FxButton>
          <FxButton
            v-if="variant === 'search' && actionLabel"
            type="primary"
            secondary
            @click="emit('action')"
          >
            {{ actionLabel }}
          </FxButton>
        </slot>
      </div>
    </template>
  </NEmpty>
</template>

<style scoped lang="scss">
.fx-empty-state {
  min-width: 0;
  padding: var(--spacing-xl) var(--spacing-lg);
  border: 1px dashed var(--color-border-strong);
  border-radius: var(--radius-lg);
  background: var(--color-bg-subtle);
  overflow-wrap: anywhere;
}
.fx-empty-state :deep(.n-empty__description),
.fx-empty-state__description {
  overflow-wrap: anywhere;
}
.fx-empty-state :deep(.n-empty__extra) {
  max-width: 440px;
  text-align: center;
}
.fx-empty-state__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: var(--spacing-xs);
  margin-top: var(--spacing-md);
}
@media (max-width: 767px), (pointer: coarse) {
  .fx-empty-state {
    padding: var(--spacing-lg) var(--spacing-md);
  }
  .fx-empty-state__actions :deep(button) {
    min-height: var(--layout-touch-target);
  }
}
</style>
