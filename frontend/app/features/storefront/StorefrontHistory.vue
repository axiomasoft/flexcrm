<script setup lang="ts">
import { FxTag } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import type { StorefrontOrder } from '~/core/contracts/storefront.contracts'
import {
  BILLING_PERIODS,
  formatDateTime,
  formatMoney,
  getOrderPaymentState,
  getOrderStatusMeta,
  totalSeats,
} from './storefrontHelpers'

withDefaults(
  defineProps<{
    orders: readonly StorefrontOrder[]
    loading: boolean
    error: string
    needsAuth?: boolean
    hasActiveAccount: boolean
    activeScopeLabel?: string
    nowMs?: number
  }>(),
  {
    needsAuth: false,
    activeScopeLabel: '',
    nowMs: undefined,
  },
)

const emit = defineEmits<{
  retry: []
}>()
</script>

<template>
  <section class="sf-history" aria-label="Заказы компании">
    <div class="sf-history__header">
      <div>
        <h2>Заказы компании</h2>
        <small v-if="activeScopeLabel" class="sf-history__scope">{{ activeScopeLabel }}</small>
      </div>
      <NuxtLink v-if="hasActiveAccount" to="/admin/billing" class="sf-history__billing-link">
        Текущий план
      </NuxtLink>
    </div>

    <details class="sf-history__disclosure" data-test="order-history">
      <summary>История заказов ({{ orders.length }})</summary>

      <div class="sf-history__body">
        <small v-if="loading" role="status">Загружаем заказы…</small>

        <FxAlert
          v-else-if="error"
          type="error"
          data-test="history-error"
        >
          {{ error }}
          <template #actions>
            <NuxtLink v-if="needsAuth" to="/login?redirect=/storefront">Войти снова</NuxtLink>
            <FxButton
              size="small"
              secondary
              type="error"
              :disabled="loading"
              @click="emit('retry')"
            >
              Повторить
            </FxButton>
          </template>
        </FxAlert>

        <small v-else-if="!orders.length" class="sf-history__empty">У вас пока нет заказов.</small>

        <ul v-else class="sf-history__list">
          <li
            v-for="order in orders"
            :key="order.order_id"
            class="sf-history__item"
            data-test="history-order"
          >
            <div class="sf-history__row">
              <span class="sf-history__title">№ {{ order.order_id.slice(-8) }}</span>
              <strong class="sf-history__amount">{{ formatMoney(order.quote.gross_minor) }}</strong>
            </div>

            <div class="sf-history__badges">
              <FxTag :type="getOrderStatusMeta(order, nowMs).type" size="small">
                {{ getOrderStatusMeta(order, nowMs).label }}
              </FxTag>
              <span class="sf-history__payment">
                {{ getOrderPaymentState(order, nowMs).label }}
              </span>
            </div>

            <small class="sf-history__meta">
              {{ BILLING_PERIODS[order.quote.billing_cycle] }}
              · CRM {{ order.quote.lines.length }}
              · мест {{ totalSeats(order.quote) }}
              · {{ getOrderStatusMeta(order, nowMs).expired ? 'истёк' : 'до' }}
              {{ formatDateTime(order.expires_at) }}
            </small>
          </li>
        </ul>
      </div>
    </details>
  </section>
</template>

<style scoped>
.sf-history {
  display: grid;
  gap: 10px;
  padding-top: 14px;
  border-top: 1px solid var(--color-border);
}

.sf-history__header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

h2 {
  margin: 0;
  font-size: var(--text-md, 16px);
  color: var(--color-text);
}

.sf-history__scope {
  display: block;
  color: var(--color-text-muted);
  font-size: var(--text-xs);
}

.sf-history__billing-link {
  font-size: var(--text-xs);
  color: var(--color-primary);
  text-decoration: none;
  white-space: nowrap;
}

.sf-history__billing-link:hover {
  text-decoration: underline;
}

.sf-history__disclosure {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
}

summary {
  cursor: pointer;
  padding: 10px 12px;
  font-weight: 500;
  user-select: none;
}

.sf-history__body {
  display: grid;
  gap: 8px;
  padding: 0 12px 12px;
  max-height: 36dvh;
  overflow-y: auto;
}

.sf-history__list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
}

.sf-history__item {
  display: grid;
  gap: 6px;
  padding: 10px 0;
  border-top: 1px solid var(--color-border);
}

.sf-history__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

.sf-history__title {
  font-weight: 500;
}

.sf-history__amount {
  font-variant-numeric: tabular-nums;
}

.sf-history__badges {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.sf-history__payment,
.sf-history__meta,
.sf-history__empty {
  color: var(--color-text-muted);
  font-size: var(--text-xs);
}
</style>
