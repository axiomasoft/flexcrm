<script setup lang="ts">
import { onMounted, onBeforeUnmount, ref } from 'vue'

export interface WarehouseStockRow {
  itemId: string
  warehouseId: string
  onHand: number
  available: number
  reserved: number
  incoming: number
  orderReserved: number
  plannedFulfillmentAt?: string | null
}

export interface OrderReservationRow {
  id: string
  itemId: string
  quantity: number
  status: string
  reference: string
  expiresAt?: string | null
  hasAutomaticTtl: boolean
}

const props = withDefaults(defineProps<{
  storeId?: string
  channelId?: string
  orderId: string
  warehouseId: string
  expectedVersion?: number
  stock?: WarehouseStockRow[]
  reservations?: OrderReservationRow[]
}>(), {
  storeId: '',
  channelId: '',
  expectedVersion: 1,
  stock: () => [],
  reservations: () => [],
})

const emit = defineEmits<{ close: []; reconciled: [payload: Record<string, unknown>] }>()

const busy = ref(false)
const error = ref('')
const dialogRef = ref<HTMLElement | null>(null)

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    event.preventDefault()
    emit('close')
  }
}

async function reconcile(action: 'reconcile' | 'release_remaining') {
  busy.value = true
  error.value = ''
  try {
    const res = await $fetch<Record<string, unknown>>(
      `/api/v1/commerce/orders/${props.orderId}/reconcile-stock`,
      {
        method: 'POST',
        query: { store_id: props.storeId, channel_id: props.channelId },
        headers: { 'Idempotency-Key': crypto.randomUUID() },
        body: {
          warehouseId: props.warehouseId,
          action,
          expectedVersion: props.expectedVersion,
          lines: props.stock.map((row) => ({
            orderLineRef: row.itemId,
            itemId: row.itemId,
            quantity: row.orderReserved,
          })),
        },
      },
    )
    emit('reconciled', res)
  } catch {
    error.value = 'Не удалось сверить резерв по заказу'
  } finally {
    busy.value = false
  }
}

onMounted(() => {
  window.addEventListener('keydown', onKeydown)
  dialogRef.value?.focus()
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown)
})
</script>

<template>
  <aside
    ref="dialogRef"
    role="dialog"
    aria-label="Резервы и исполнение заказа"
    tabindex="-1"
  >
    <header>
      <h2>Резервы и остатки по заказу {{ props.orderId }}</h2>
      <button type="button" @click="emit('close')">Закрыть</button>
    </header>

    <p v-if="error" role="alert">{{ error }}</p>

    <section aria-label="Остатки по складу">
      <h3>Остатки по складу</h3>
      <table>
        <thead>
          <tr>
            <th>Позиция</th>
            <th>Фактический</th>
            <th>Доступно</th>
            <th>Зарезервировано</th>
            <th>Ожидается</th>
            <th>Плановая дата исполнения</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in props.stock" :key="row.itemId">
            <td>{{ row.itemId }}</td>
            <td>{{ row.onHand }}</td>
            <td>{{ row.available }}</td>
            <td>{{ row.reserved }}</td>
            <td>{{ row.incoming }}</td>
            <td>{{ row.plannedFulfillmentAt ?? '—' }}</td>
          </tr>
        </tbody>
      </table>
    </section>

    <section aria-label="Резервы заказа">
      <h3>Резервы</h3>
      <ul>
        <li v-for="r in props.reservations" :key="r.id">
          <span>{{ r.reference }} · {{ r.quantity }} · {{ r.status }}</span>
          <span v-if="r.hasAutomaticTtl && r.expiresAt"> · Предварительный до {{ r.expiresAt }}</span>
          <span v-else> · Резерв checkout (без авто-TTL)</span>
        </li>
        <li v-if="!props.reservations.length">Активных резервов нет</li>
      </ul>
    </section>

    <footer>
      <button type="button" :disabled="busy" @click="reconcile('reconcile')">Сверить остаток</button>
      <button type="button" :disabled="busy" @click="reconcile('release_remaining')">Снять остаток резерва</button>
    </footer>
  </aside>
</template>
