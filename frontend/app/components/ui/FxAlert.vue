<script setup lang="ts">
import { NAlert } from 'naive-ui'
import { computed, useTemplateRef, watchPostEffect } from 'vue'
import FxButton from './FxButton.vue'

const props = withDefaults(
  defineProps<{
    type: 'info' | 'success' | 'warning' | 'error'
    bordered?: boolean
    title?: string
    retryLabel?: string
    retrying?: boolean
    closable?: boolean
  }>(),
  {
    bordered: true,
    title: undefined,
    retryLabel: '',
    retrying: false,
    closable: false,
  },
)

const emit = defineEmits<{
  retry: []
  close: []
}>()

const role = computed(() => (props.type === 'error' ? 'alert' : 'status'))
const alertRef = useTemplateRef<{ $el?: unknown }>('alertRef')

// Naive UI's NAlert merges its own hardcoded role="alert" after $attrs;
// sync the rendered element so info/success/warning stay polite status regions.
watchPostEffect(() => {
  const el = alertRef.value?.$el
  if (el instanceof HTMLElement) {
    el.setAttribute('role', role.value)
  }
})
</script>

<template>
  <NAlert
    ref="alertRef"
    class="fx-alert"
    :type="type"
    :title="title"
    :bordered="bordered"
    :closable="closable"
    :role="role"
    @close="emit('close')"
  >
    <div class="fx-alert__body">
      <div class="fx-alert__content">
        <slot />
      </div>
      <div v-if="$slots.actions || retryLabel" class="fx-alert__actions">
        <slot name="actions">
          <FxButton
            v-if="retryLabel"
            size="small"
            secondary
            :type="type === 'error' ? 'error' : 'default'"
            :loading="retrying"
            :disabled="retrying"
            @click="!retrying && emit('retry')"
          >
            {{ retryLabel }}
          </FxButton>
        </slot>
      </div>
    </div>
  </NAlert>
</template>

<style scoped>
.fx-alert {
  min-width: 0;
  overflow-wrap: anywhere;
}
.fx-alert__body {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs) var(--spacing-sm);
  min-width: 0;
}
.fx-alert__content {
  flex: 1 1 12rem;
  min-width: 0;
}
.fx-alert__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
}
@media (max-width: 767px), (pointer: coarse) {
  .fx-alert__actions :deep(button) {
    min-height: var(--layout-touch-target);
  }
}
</style>
