<script setup lang="ts">
import { onMounted, onUnmounted } from 'vue'

export interface PaymentTimelineEntry {
  operationId: string
  kind: 'payment' | 'refund' | 'return'
  status: string
  amountMinor?: number
  currency?: string
  occurredAt: string
  note?: string
}

export interface ReturnableLineBalance {
  orderLineId: string
  title: string
  shippedQuantity: number
  remainingReturnableQuantity: number
}

const props = withDefaults(defineProps<{
  orderId: string
  goodsStatus: string
  moneyStatus: string
  stockStatus: string
  awaitingServerConfirmation?: boolean
  entries?: PaymentTimelineEntry[]
  returnableLines?: ReturnableLineBalance[]
}>(), {
  awaitingServerConfirmation: false,
  entries: () => [],
  returnableLines: () => [],
})

const emit = defineEmits<{
  close: []
}>()

function onKeyDown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    emit('close')
  }
}

onMounted(() => {
  window.addEventListener('keydown', onKeyDown)
})

onUnmounted(() => {
  window.removeEventListener('keydown', onKeyDown)
})
</script>

<template>
  <aside
    class="payment-timeline"
    role="dialog"
    aria-label="Сверка оплаты и возвратов"
    :data-order-id="props.orderId"
    data-testid="payment-timeline"
  >
    <header>
      <h4>Оплата и возвраты заказа {{ props.orderId }}</h4>
      <button type="button" data-testid="payment-timeline-close" @click="emit('close')">
        Закрыть
      </button>
    </header>

    <div class="status-grid" data-testid="separate-statuses">
      <span data-testid="goods-status">Товар: {{ props.goodsStatus }}</span>
      <span data-testid="money-status">Деньги: {{ props.moneyStatus }}</span>
      <span data-testid="stock-status">Склад: {{ props.stockStatus }}</span>
    </div>

    <p v-if="props.awaitingServerConfirmation" data-testid="awaiting-confirmation">
      Ожидается серверное подтверждение платежа.
    </p>

    <section v-if="props.returnableLines.length > 0" data-testid="returnable-lines">
      <h5>Доступный остаток к возврату</h5>
      <ul>
        <li v-for="line in props.returnableLines" :key="line.orderLineId">
          <span>{{ line.title }}</span>
          <span>Отгружено: {{ line.shippedQuantity }}</span>
          <span>Доступно к возврату: {{ line.remainingReturnableQuantity }}</span>
        </li>
      </ul>
    </section>

    <section data-testid="timeline-entries">
      <h5>История операций</h5>
      <p v-if="props.entries.length === 0">Операций пока нет.</p>
      <ul v-else>
        <li v-for="entry in props.entries" :key="entry.operationId">
          <strong>{{ entry.kind }}</strong>
          <span>{{ entry.status }}</span>
          <span v-if="entry.amountMinor !== undefined && entry.currency">
            {{ (entry.amountMinor / 100).toFixed(2) }} {{ entry.currency }}
          </span>
          <time>{{ entry.occurredAt }}</time>
        </li>
      </ul>
    </section>
  </aside>
</template>
