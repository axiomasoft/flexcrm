<script setup lang="ts">
import { ref } from 'vue'

export interface StockCountLine {
  lineNo: number
  variantId: string
  unit: string
  expectedOnHand: number
  counted: string
}

const props = withDefaults(defineProps<{
  storeId?: string
  channelId?: string
  documentId?: string
  version?: number
  lines?: StockCountLine[]
}>(), {
  storeId: '',
  channelId: '',
  documentId: '',
  version: 1,
  lines: () => [],
})

const emit = defineEmits<{
  (e: 'posted'): void
  (e: 'close'): void
}>()

const draftLines = ref<StockCountLine[]>(props.lines.map((line) => ({ ...line })))
const preview = ref<{ inventoryRevision: string; discrepancies: Array<Record<string, any>> } | null>(null)
const loading = ref(false)
const error = ref('')

function isValidCounted(raw: string): boolean {
  return raw.trim() !== '' && /^[0-9]+$/.test(raw.trim())
}

async function previewVariance() {
  error.value = ''
  if (draftLines.value.some((line) => !isValidCounted(line.counted))) {
    error.value = 'Укажите фактическое целое количество (0 отличается от пустого поля)'
    return
  }
  loading.value = true
  try {
    preview.value = await $fetch(`/api/v1/commerce/stock-documents/${props.documentId}/preview-variance`, {
      method: 'POST',
      query: { store_id: props.storeId, channel_id: props.channelId },
      body: { expectedVersion: props.version },
    })
  } catch {
    error.value = 'Не удалось рассчитать расхождения'
  } finally {
    loading.value = false
  }
}

async function confirmPost() {
  if (!preview.value) return
  loading.value = true
  error.value = ''
  try {
    await $fetch(`/api/v1/commerce/stock-documents/${props.documentId}/post`, {
      method: 'POST',
      query: { store_id: props.storeId, channel_id: props.channelId },
      headers: { 'Idempotency-Key': crypto.randomUUID() },
      body: {
        expectedVersion: props.version,
        inventoryRevision: preview.value.inventoryRevision,
        confirmVariance: true,
      },
    })
    emit('posted')
  } catch {
    error.value = 'Конфликт остатков: обновите сверку перед проведением'
  } finally {
    loading.value = false
  }
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    emit('close')
  }
}
</script>

<template>
  <section aria-label="Сверка остатков" tabindex="-1" @keydown="onKeydown">
    <header>
      <h2>Инвентаризация</h2>
      <button type="button" @click="emit('close')">Закрыть</button>
    </header>
    <p v-if="error" role="alert">{{ error }}</p>
    <table>
      <thead>
        <tr>
          <th>Позиция</th>
          <th>Ед.</th>
          <th>Учётный остаток</th>
          <th>Факт</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="line in draftLines" :key="line.lineNo">
          <td>{{ line.variantId }}</td>
          <td>{{ line.unit }}</td>
          <td>{{ line.expectedOnHand }}</td>
          <td>
            <input
              v-model="line.counted"
              type="text"
              inputmode="numeric"
              :aria-label="`Факт по строке ${line.lineNo}`"
              placeholder="Не заполнено"
            >
          </td>
        </tr>
      </tbody>
    </table>
    <div>
      <button type="button" :disabled="loading" @click="previewVariance">Рассчитать расхождение</button>
      <button v-if="preview" type="button" :disabled="loading" @click="confirmPost">Подтвердить и провести</button>
    </div>
    <ul v-if="preview">
      <li v-for="item in preview.discrepancies" :key="item.lineNo">
        {{ item.variantId }}: учёт {{ item.expectedOnHand }}, факт {{ item.counted }}, дельта {{ item.delta }}
        <span v-if="item.affectedReserved > 0"> (затронуто резервов: {{ item.affectedReserved }})</span>
      </li>
    </ul>
  </section>
</template>
