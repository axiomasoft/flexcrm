<script setup lang="ts">
import { ref, onMounted } from 'vue'
import StockCount from './StockCount.vue'
import ReservationSheet from './ReservationSheet.vue'

const props = withDefaults(defineProps<{ storeId?: string; channelId?: string }>(), { storeId: '', channelId: '' })
const documents = ref<any[]>([])
const loading = ref(false)
const error = ref('')
const activeCount = ref<any | null>(null)
const activeReservationOrder = ref<{ orderId: string; warehouseId: string; expectedVersion: number } | null>(null)

async function load() {
  loading.value = true
  error.value = ''
  try {
    const r = await $fetch<{ items: any[] }>('/api/v1/commerce/stock-documents', {
      query: { store_id: props.storeId, channel_id: props.channelId, limit: 25 },
    })
    documents.value = r.items ?? []
  } catch {
    error.value = 'Не удалось загрузить документы'
  } finally {
    loading.value = false
  }
}

async function cancel(document: any) {
  await $fetch(`/api/v1/commerce/stock-documents/${document.id}/cancel`, {
    method: 'POST',
    query: { store_id: props.storeId, channel_id: props.channelId },
    body: { expectedVersion: document.version },
  })
  await load()
}

async function post(document: any) {
  await $fetch(`/api/v1/commerce/stock-documents/${document.id}/post`, {
    method: 'POST',
    query: { store_id: props.storeId, channel_id: props.channelId },
    headers: { 'Idempotency-Key': crypto.randomUUID() },
    body: { expectedVersion: document.version },
  })
  await load()
}

async function reverseDocument(document: any) {
  await $fetch(`/api/v1/commerce/stock-documents/${document.id}/reverse`, {
    method: 'POST',
    query: { store_id: props.storeId, channel_id: props.channelId },
    headers: { 'Idempotency-Key': crypto.randomUUID() },
    body: { expectedVersion: document.version, reason: 'Корректировка проведения' },
  })
  await load()
}

onMounted(load)
</script>
<template>
  <section aria-label="Склад">
    <header>
      <h1>Склад</h1>
      <button type="button" :disabled="loading" @click="load">Обновить</button>
    </header>
    <p v-if="error" role="alert">{{ error }}</p>
    <StockCount
      v-if="activeCount"
      :store-id="props.storeId"
      :channel-id="props.channelId"
      :document-id="activeCount.id"
      :version="activeCount.version"
      :lines="(activeCount.lines ?? []).map((l: any) => ({ lineNo: l.line_no, variantId: l.item_id, unit: l.unit, expectedOnHand: Number(l.expected_on_hand ?? 0), counted: String(l.quantity_units ?? '') }))"
      @posted="activeCount = null; load()"
      @close="activeCount = null"
    />
    <ReservationSheet
      v-if="activeReservationOrder"
      :store-id="props.storeId"
      :channel-id="props.channelId"
      :order-id="activeReservationOrder.orderId"
      :warehouse-id="activeReservationOrder.warehouseId"
      :expected-version="activeReservationOrder.expectedVersion"
      @reconciled="activeReservationOrder = null; load()"
      @close="activeReservationOrder = null"
    />
    <p v-if="loading">Загрузка…</p>
    <ul v-else>
      <li v-for="document in documents" :key="document.id">
        <NuxtLink :to="`/sales/inventory?document=${document.id}`">{{ document.number }} · {{ document.kind }} · {{ document.state }}</NuxtLink>
        <button v-if="document.state === 'draft' && document.kind === 'count'" type="button" @click="activeCount = document">Сверить</button>
        <button v-if="document.state === 'draft'" type="button" @click="post(document)">Провести</button>
        <button v-if="document.state === 'draft'" type="button" @click="cancel(document)">Отменить</button>
        <button v-if="document.state === 'posted'" type="button" @click="reverseDocument(document)">Сторнировать</button>
      </li>
      <li v-if="!documents.length">Документов нет</li>
    </ul>
  </section>
</template>
