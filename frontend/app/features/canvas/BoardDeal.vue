<script setup lang="ts">
import { onMounted, ref } from 'vue'
import FxButton from '~/components/ui/FxButton.vue'
import type { CanvasRequest } from './scene'

const props = defineProps<{ id: string; request: CanvasRequest }>()
defineEmits<{ close: [] }>()
const deal = ref<{ title: string; status?: string; amount_minor?: number; currency?: string }>()
const error = ref(false)

onMounted(async () => {
  try {
    const response = await props.request('/api/v1/crm/deals/' + encodeURIComponent(props.id))
    if (!response.ok) throw new Error()
    const { data } = await response.json()
    if (data?.id !== props.id || typeof data.title !== 'string') throw new Error()
    deal.value = data
  } catch {
    error.value = true
  }
})
</script>

<template>
  <aside class="boards-link-panel" data-testid="boards-deal-card" aria-label="Карточка сделки">
    <h2>Сделка</h2>
    <p v-if="error" role="alert">Не удалось открыть сделку. Проверьте права доступа.</p>
    <template v-else-if="deal">
      <h3>{{ deal.title }}</h3>
      <p v-if="deal.status">Статус — {{ deal.status }}</p>
      <p v-if="deal.amount_minor != null">{{ (deal.amount_minor / 100).toLocaleString('ru-RU') }} {{ deal.currency }}</p>
      <p>{{ id }}</p>
    </template>
    <p v-else>Загрузка…</p>
    <FxButton data-testid="boards-deal-return" @click="$emit('close')">Вернуться к узлу</FxButton>
  </aside>
</template>
