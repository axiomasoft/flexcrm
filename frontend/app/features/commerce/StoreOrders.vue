<script setup lang="ts">
export interface StoreOrderRow {
  orderId: string
  status: string
  totalMinor: number
  currency: string
  sourceSiteId?: string
  releaseId?: string
  dealId?: string | null
  canViewDeal?: boolean
  createdAt: string
}

withDefaults(defineProps<{
  orders?: StoreOrderRow[]
}>(), {
  orders: () => [],
})
</script>

<template>
  <section class="store-orders" data-testid="store-orders">
    <h3>Заказы витрины</h3>
    <p v-if="orders.length === 0">Заказов пока нет.</p>
    <ul v-else>
      <li v-for="order in orders" :key="order.orderId">
        <strong>{{ order.orderId }}</strong>
        <span>{{ order.status }}</span>
        <span>{{ (order.totalMinor / 100).toFixed(2) }} {{ order.currency }}</span>
        <a v-if="order.dealId && order.canViewDeal" :href="`/crm/deals/${order.dealId}`">Открыть сделку в Sales</a>
      </li>
    </ul>
  </section>
</template>
