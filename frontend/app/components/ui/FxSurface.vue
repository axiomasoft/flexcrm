<script setup lang="ts">
import FxButton from './FxButton.vue'
import { FxSpin } from './controls'

defineProps<{
  state: 'pending' | 'empty' | 'error' | 'ready'
  label?: string
}>()

const emit = defineEmits<{ retry: [] }>()
const retry = () => emit('retry')
</script>

<template>
  <section class="fx-surface" :aria-label="label">
    <slot v-if="state === 'ready'" />
    <div v-else-if="state === 'error'" class="fx-surface__state">
      <slot name="error" :retry="retry">
        <p role="alert">Не удалось загрузить данные</p>
        <FxButton secondary type="primary" @click="retry">Повторить</FxButton>
      </slot>
    </div>
    <div v-else class="fx-surface__state" role="status">
      <template v-if="state === 'pending'">
        <slot name="pending">
          <FxSpin size="small" aria-hidden="true" />
          <p>Загрузка…</p>
        </slot>
      </template>
      <slot v-else name="empty"><p>Здесь пока ничего нет</p></slot>
    </div>
  </section>
</template>
