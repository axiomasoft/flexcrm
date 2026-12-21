<script setup lang="ts">
import { nextTick, ref } from 'vue'
import PaymentTimeline, {
  type PaymentTimelineEntry,
  type ReturnableLineBalance,
} from './PaymentTimeline.vue'

export interface StoreOrderRow {
  orderId: string
  status: string
  goodsStatus?: string
  moneyStatus?: string
  stockStatus?: string
  awaitingServerConfirmation?: boolean
  totalMinor: number
  currency: string
  sourceSiteId?: string
  releaseId?: string
  dealId?: string | null
  canViewDeal?: boolean
  createdAt: string
  timeline?: PaymentTimelineEntry[]
  returnableLines?: ReturnableLineBalance[]
}

const props = withDefaults(defineProps<{
  orders?: StoreOrderRow[]
}>(), {
  orders: () => [],
})

const selectedOrderId = ref<string | null>(null)
const triggerButtons = new Map<string, HTMLButtonElement>()

function setTriggerRef(orderId: string, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    triggerButtons.set(orderId, el)
  } else {
    triggerButtons.delete(orderId)
  }
}

function openTimeline(orderId: string): void {
  selectedOrderId.value = orderId
}

async function closeTimeline(): Promise<void> {
  const previousId = selectedOrderId.value
  selectedOrderId.value = null
  if (previousId) {
    await nextTick()
    triggerButtons.get(previousId)?.focus()
  }
}

function selectedOrder(): StoreOrderRow | undefined {
  return props.orders.find((o) => o.orderId === selectedOrderId.value)
}
</script>

<template>
  <section class="store-orders" data-testid="store-orders">
    <h3>Заказы витрины</h3>
    <p v-if="props.orders.length === 0">Заказов пока нет.</p>
    <ul v-else>
      <li v-for="order in props.orders" :key="order.orderId">
        <strong>{{ order.orderId }}</strong>
        <span>{{ order.status }}</span>
        <span data-testid="order-goods-status">{{ order.goodsStatus ?? order.status }}</span>
        <span data-testid="order-money-status">{{ order.moneyStatus ?? 'pending' }}</span>
        <span data-testid="order-stock-status">{{ order.stockStatus ?? 'reserved' }}</span>
        <span>{{ (order.totalMinor / 100).toFixed(2) }} {{ order.currency }}</span>
        <button
          type="button"
          :ref="(el) => setTriggerRef(order.orderId, el)"
          :data-testid="`open-timeline-${order.orderId}`"
          @click="openTimeline(order.orderId)"
        >
          Оплата и возвраты
        </button>
        <a v-if="order.dealId && order.canViewDeal" :href="`/crm/deals/${order.dealId}`">Открыть сделку в Sales</a>
      </li>
    </ul>

    <PaymentTimeline
      v-if="selectedOrder()"
      :order-id="selectedOrder()!.orderId"
      :goods-status="selectedOrder()!.goodsStatus ?? selectedOrder()!.status"
      :money-status="selectedOrder()!.moneyStatus ?? 'pending'"
      :stock-status="selectedOrder()!.stockStatus ?? 'reserved'"
      :awaiting-server-confirmation="selectedOrder()!.awaitingServerConfirmation ?? false"
      :entries="selectedOrder()!.timeline ?? []"
      :returnable-lines="selectedOrder()!.returnableLines ?? []"
      @close="closeTimeline"
    />
  </section>
</template>
