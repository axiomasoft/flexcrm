<script setup lang="ts">
import FxAlert from './FxAlert.vue'
import { FxSpin } from './controls'

withDefaults(
  defineProps<{
    state?: 'pending' | 'empty' | 'error' | 'ready'
    label?: string
    errorMessage?: string
    retryLabel?: string
    retrying?: boolean
    refreshing?: boolean
    pendingLabel?: string
  }>(),
  {
    state: 'ready',
    label: undefined,
    errorMessage: 'Не удалось загрузить данные',
    retryLabel: 'Повторить',
    retrying: false,
    refreshing: false,
    pendingLabel: 'Загрузка…',
  },
)

const emit = defineEmits<{ retry: [] }>()
const retry = () => emit('retry')
</script>

<template>
  <section
    class="fx-surface"
    :class="{ 'is-refreshing': state === 'ready' && refreshing }"
    :data-state="state"
    :data-refreshing="state === 'ready' && refreshing ? 'true' : undefined"
    :aria-label="label"
    :aria-busy="state === 'pending' || refreshing ? 'true' : undefined"
  >
    <div v-if="$slots.toolbar" class="fx-surface__toolbar">
      <slot name="toolbar" />
    </div>
    <div v-if="state === 'ready' && refreshing" class="fx-surface__progress" role="status" aria-live="polite">
      <FxSpin size="small" aria-hidden="true" />
      <span>Обновление…</span>
    </div>
    <slot v-if="state === 'ready'" />
    <div v-else-if="state === 'error'" class="fx-surface__state">
      <slot name="error" :retry="retry">
        <FxAlert
          type="error"
          :retry-label="retryLabel"
          :retrying="retrying"
          @retry="retry"
        >
          {{ errorMessage }}
        </FxAlert>
      </slot>
    </div>
    <div v-else class="fx-surface__state" role="status">
      <template v-if="state === 'pending'">
        <slot name="pending">
          <FxSpin size="small" aria-hidden="true" />
          <p>{{ pendingLabel }}</p>
        </slot>
      </template>
      <slot v-else name="empty"><p>Здесь пока ничего нет</p></slot>
    </div>
    <div v-if="$slots.footer" class="fx-surface__footer">
      <slot name="footer" />
    </div>
  </section>
</template>

<style scoped>
.fx-surface {
  position: relative;
  min-width: 0;
  overflow-wrap: anywhere;
}
.fx-surface__toolbar {
  padding: var(--spacing-sm);
  border-bottom: 1px solid var(--color-border);
  min-width: 0;
}
.fx-surface__footer {
  padding: var(--spacing-sm);
  border-top: 1px solid var(--color-border);
  min-width: 0;
}
.fx-surface__progress {
  position: absolute;
  inset-block-start: var(--spacing-xs);
  inset-inline-end: var(--spacing-sm);
  z-index: 1;
  display: inline-flex;
  align-items: center;
  gap: var(--spacing-2xs);
  padding: 2px var(--spacing-xs);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
  border: 1px solid var(--color-border);
  color: var(--color-text-muted);
  font-size: var(--text-xs);
  pointer-events: none;
}
</style>
