<script setup lang="ts">
import { computed } from 'vue'
import { NCheckbox } from 'naive-ui'
import FxButton from './FxButton.vue'

const props = withDefaults(
  defineProps<{ shared: boolean; conflict: boolean; failed: boolean; dirty?: boolean }>(),
  { dirty: false },
)
defineEmits<{ toggle: [enabled: boolean]; reconcile: [useOther: boolean] }>()

const state = computed(() => {
  if (props.failed) return 'failed'
  if (props.conflict) return 'conflict'
  if (props.dirty) return 'dirty'
  if (props.shared) return 'shared'
  return 'idle'
})
</script>
<template>
  <div
    class="draft-options"
    :class="{
      'draft-options--failed': failed,
      'draft-options--conflict': !failed && conflict,
    }"
    :data-draft-state="state"
  >
    <span v-if="failed" class="draft-options__message" role="alert"
      >Не удалось сохранить черновик. Скопируйте текст перед выходом.</span
    >
    <template v-else-if="conflict">
      <span class="draft-options__message" role="alert">Черновик изменён в другой вкладке.</span>
      <div class="draft-options__actions">
        <FxButton size="small" @click="$emit('reconcile', false)">Оставить мой</FxButton>
        <FxButton size="small" @click="$emit('reconcile', true)">Загрузить другой</FxButton>
      </div>
    </template>
    <template v-else>
      <NCheckbox :checked="shared" @update:checked="$emit('toggle', $event)">
        Хранить черновик на устройстве до 24 ч и синхронизировать вкладки
      </NCheckbox>
      <span v-if="dirty" class="draft-options__hint" role="status">Есть несохранённые изменения</span>
    </template>
  </div>
</template>
<style scoped>
.draft-options {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs, 8px);
  padding: var(--spacing-2xs, 4px) var(--spacing-sm, 12px);
  border-radius: var(--radius-md, 10px);
  font-size: var(--text-sm, 13px);
  color: var(--color-text-muted);
  overflow-wrap: anywhere;
}
.draft-options--failed {
  color: var(--color-text);
  border: 1px solid color-mix(in srgb, var(--color-status-error) 40%, transparent);
  background: color-mix(in srgb, var(--color-status-error) 10%, var(--color-bg-elevated));
}
.draft-options--conflict {
  color: var(--color-text);
  border: 1px solid color-mix(in srgb, var(--color-status-warning) 50%, transparent);
  background: color-mix(in srgb, var(--color-status-warning) 12%, var(--color-bg-elevated));
}
.draft-options__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs, 8px);
}
.draft-options__hint {
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
}
@media (max-width: 767px), (pointer: coarse) {
  .draft-options__actions button {
    min-height: var(--layout-touch-target);
  }
}
</style>
