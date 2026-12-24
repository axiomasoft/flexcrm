<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useSessionStore } from '~/stores/session.store'
import { isAbortError } from '~/composables/requests/sitesRequest'
import { formatCatalogMinor, normalizeCurrencyCode } from './catalogMoney'
import {
  fetchOrdersList,
  formatOrderStatusLabel,
  isOrdersApiConfigured,
  isOrdersApiUnavailableError,
  isUncertainStatus,
  resolveSafeDealHref,
  type OrderReturnSummary,
} from './ordersRequest'
import PaymentTimeline, {
  type PaymentTimelineEntry,
  type ReturnableLineBalance,
} from './PaymentTimeline.vue'

export interface StoreOrderRow {
  orderId: string
  orderNumber?: string
  recipientName?: string
  status: string
  goodsStatus?: string
  moneyStatus?: string
  stockStatus?: string
  awaitingServerConfirmation?: boolean
  totalMinor: number | string
  paidMinor?: number | string
  refundedMinor?: number | string
  openRefundMinor?: number | string
  currency: string
  sourceSiteId?: string
  storeId?: string
  paymentId?: string
  deliveryMethod?: string
  releaseId?: string
  dealId?: string | null
  canViewDeal?: boolean
  createdAt: string
  timeline?: PaymentTimelineEntry[]
  returnableLines?: ReturnableLineBalance[]
  returns?: OrderReturnSummary[]
}

const props = withDefaults(defineProps<{
  orders?: StoreOrderRow[]
  initialOrderId?: string | null
  autoLoad?: boolean
  forbidden?: boolean
  canManagePayments?: boolean
  canManageReturns?: boolean
}>(), {
  orders: () => [],
  initialOrderId: null,
  autoLoad: false,
  forbidden: false,
  canManagePayments: true,
  canManageReturns: true,
})

const emit = defineEmits<{
  forbidden: []
  'select-order': [orderId: string | null]
}>()

const session = useSessionStore()

const selectedOrderId = ref<string | null>(props.initialOrderId ?? null)
const searchQuery = ref('')
const statusFilter = ref('')
const loadedOrders = ref<StoreOrderRow[] | null>(null)
const orderOverrides = ref<Record<string, Partial<StoreOrderRow>>>({})
const loading = ref(false)
const localForbidden = ref(false)
const errorMessage = ref('')
const errorStatus = ref<number | null>(null)
const triggerButtons = new Map<string, HTMLButtonElement>()

let scopeGeneration = 0
let activeAbort: AbortController | null = null
const scopeKey = computed(() => JSON.stringify(session.queryScope))
const isForbidden = computed(() => props.forbidden || localForbidden.value)
const apiConfigured = computed(() => isOrdersApiConfigured())

const baseOrders = computed<StoreOrderRow[]>(() => {
  if (isForbidden.value) return []
  const source = loadedOrders.value ?? props.orders
  return source.map((row) => {
    const override = orderOverrides.value[row.orderId]
    return override ? { ...row, ...override } : row
  })
})

const filteredOrders = computed<StoreOrderRow[]>(() => {
  const q = searchQuery.value.trim().toLowerCase()
  const filter = statusFilter.value.trim().toLowerCase()
  return baseOrders.value.filter((order) => {
    if (filter) {
      if (filter === 'uncertain') {
        const hasUncertain =
          isUncertainStatus(order.goodsStatus ?? order.status) ||
          isUncertainStatus(order.moneyStatus) ||
          isUncertainStatus(order.stockStatus) ||
          (order.timeline ?? []).some((e) => isUncertainStatus(e.status))
        if (!hasUncertain) return false
      } else {
        const goods = (order.goodsStatus ?? order.status).toLowerCase()
        const money = (order.moneyStatus ?? 'pending').toLowerCase()
        const stock = (order.stockStatus ?? 'reserved').toLowerCase()
        if (goods !== filter && money !== filter && stock !== filter && order.status.toLowerCase() !== filter) {
          return false
        }
      }
    }
    if (!q) return true
    const haystack = [
      order.orderId,
      order.orderNumber ?? '',
      order.recipientName ?? '',
      order.dealId ?? '',
    ].join(' ').toLowerCase()
    return haystack.includes(q)
  })
})

function hasOrderUncertainOperation(order: StoreOrderRow): boolean {
  return (
    isUncertainStatus(order.goodsStatus ?? order.status) ||
    isUncertainStatus(order.moneyStatus) ||
    isUncertainStatus(order.stockStatus) ||
    (order.timeline ?? []).some((entry) => isUncertainStatus(entry.status))
  )
}

function formatOrderTotal(order: StoreOrderRow): string {
  const cur = normalizeCurrencyCode(order.currency, 'RUB')
  return formatCatalogMinor(order.totalMinor, cur, cur)
}

function dealHref(order: StoreOrderRow): string | null {
  return resolveSafeDealHref(order.dealId, order.canViewDeal, order.orderId)
}

function setTriggerRef(orderId: string, el: unknown): void {
  if (el instanceof HTMLButtonElement) {
    triggerButtons.set(orderId, el)
  } else {
    triggerButtons.delete(orderId)
  }
}

function openTimeline(orderId: string): void {
  if (isForbidden.value) return
  selectedOrderId.value = orderId
  emit('select-order', orderId)
}

async function closeTimeline(): Promise<void> {
  const previousId = selectedOrderId.value
  selectedOrderId.value = null
  emit('select-order', null)
  if (previousId) {
    await nextTick()
    triggerButtons.get(previousId)?.focus()
  }
}

function selectedOrder(): StoreOrderRow | undefined {
  if (isForbidden.value || !selectedOrderId.value) return undefined
  return baseOrders.value.find((o) => o.orderId === selectedOrderId.value)
}

function applyForbiddenFailClosed(message?: string): void {
  activeAbort?.abort()
  localForbidden.value = true
  loadedOrders.value = []
  orderOverrides.value = {}
  selectedOrderId.value = null
  errorStatus.value = 403
  errorMessage.value = message || 'Доступ к реестру заказов закрыт для текущей роли (403).'
  emit('forbidden')
}

function mapApiOrder(raw: Record<string, unknown>): StoreOrderRow {
  const totalMinor = (raw.totalGrossMinor ?? raw.totalMinor ?? 0) as number | string
  const status = typeof raw.status === 'string' && raw.status.trim() ? raw.status : 'pending'
  return {
    orderId: String(raw.orderId ?? raw.id ?? ''),
    orderNumber: typeof raw.orderNumber === 'string' ? raw.orderNumber : undefined,
    recipientName: typeof raw.recipientName === 'string' ? raw.recipientName : undefined,
    status,
    goodsStatus: typeof raw.goodsStatus === 'string' ? raw.goodsStatus : status,
    moneyStatus: typeof raw.moneyStatus === 'string' ? raw.moneyStatus : 'pending',
    stockStatus: typeof raw.stockStatus === 'string' ? raw.stockStatus : 'reserved',
    awaitingServerConfirmation: Boolean(raw.awaitingServerConfirmation),
    totalMinor,
    paidMinor: typeof raw.paidMinor === 'number' || typeof raw.paidMinor === 'string' ? raw.paidMinor : undefined,
    refundedMinor: typeof raw.refundedMinor === 'number' || typeof raw.refundedMinor === 'string' ? raw.refundedMinor : undefined,
    currency: typeof raw.currency === 'string' ? raw.currency : 'RUB',
    storeId: typeof raw.storeId === 'string' ? raw.storeId : undefined,
    dealId: typeof raw.dealId === 'string' ? raw.dealId : null,
    canViewDeal: Boolean(raw.canViewDeal),
    createdAt: typeof raw.createdAt === 'string'
      ? raw.createdAt
      : typeof raw.shipmentTaxDate === 'string'
        ? raw.shipmentTaxDate
        : '',
  }
}

async function loadOrders(): Promise<void> {
  if (!apiConfigured.value) {
    errorMessage.value = ''
    errorStatus.value = null
    return
  }
  activeAbort?.abort()
  const controller = new AbortController()
  activeAbort = controller
  const gen = scopeGeneration
  loading.value = true
  errorMessage.value = ''
  errorStatus.value = null

  try {
    const res = await fetchOrdersList(session, {
      status: statusFilter.value && statusFilter.value !== 'uncertain' ? statusFilter.value : undefined,
      signal: controller.signal,
    })
    if (gen !== scopeGeneration) return
    loadedOrders.value = (res.orders ?? []).map(mapApiOrder).filter((row) => Boolean(row.orderId))
  } catch (err) {
    if (isAbortError(err, controller.signal) || gen !== scopeGeneration) return
    const status = err && typeof err === 'object' && 'status' in err ? Number((err as { status: unknown }).status) : null
    if (status === 403) {
      applyForbiddenFailClosed(err instanceof Error ? err.message : undefined)
      return
    }
    errorStatus.value = status
    errorMessage.value = isOrdersApiUnavailableError(err)
      ? 'Сервис заказов временно недоступен. Повторите загрузку позже.'
      : err instanceof Error
        ? err.message
        : 'Не удалось загрузить заказы.'
  } finally {
    if (gen === scopeGeneration) {
      loading.value = false
    }
  }
}

function handlePaymentUpdated(payload: {
  orderId: string
  entry: PaymentTimelineEntry
  moneyStatus?: string
  awaitingServerConfirmation: boolean
}): void {
  const current = baseOrders.value.find((o) => o.orderId === payload.orderId)
  if (!current) return
  const nextTimeline = [...(current.timeline ?? [])]
  const idx = nextTimeline.findIndex((item) => item.operationId === payload.entry.operationId)
  if (idx >= 0) {
    nextTimeline[idx] = { ...nextTimeline[idx], ...payload.entry }
  } else {
    nextTimeline.unshift(payload.entry)
  }
  orderOverrides.value = {
    ...orderOverrides.value,
    [payload.orderId]: {
      ...orderOverrides.value[payload.orderId],
      timeline: nextTimeline,
      moneyStatus: payload.moneyStatus ?? current.moneyStatus,
      awaitingServerConfirmation: payload.awaitingServerConfirmation,
    },
  }
}

function handleReturnRequested(payload: {
  orderId: string
  entry: PaymentTimelineEntry
  goodsStatus?: string
  moneyStatus?: string
  stockStatus?: string
}): void {
  const current = baseOrders.value.find((o) => o.orderId === payload.orderId)
  if (!current) return
  const nextTimeline = [payload.entry, ...(current.timeline ?? []).filter((i) => i.operationId !== payload.entry.operationId)]
  orderOverrides.value = {
    ...orderOverrides.value,
    [payload.orderId]: {
      ...orderOverrides.value[payload.orderId],
      timeline: nextTimeline,
      goodsStatus: payload.goodsStatus ?? current.goodsStatus,
      moneyStatus: payload.moneyStatus && payload.moneyStatus !== 'unchanged' ? payload.moneyStatus : current.moneyStatus,
      stockStatus: payload.stockStatus ?? current.stockStatus,
    },
  }
}

function handleReturnReceived(payload: {
  orderId: string
  returnId: string
  placement: string
  goodsStatus?: string
  stockStatus?: string
}): void {
  const current = baseOrders.value.find((o) => o.orderId === payload.orderId)
  if (!current) return
  orderOverrides.value = {
    ...orderOverrides.value,
    [payload.orderId]: {
      ...orderOverrides.value[payload.orderId],
      goodsStatus: payload.goodsStatus ?? current.goodsStatus,
      stockStatus: payload.stockStatus ?? current.stockStatus,
    },
  }
}

watch(scopeKey, () => {
  activeAbort?.abort()
  activeAbort = null
  scopeGeneration += 1
  selectedOrderId.value = null
  searchQuery.value = ''
  statusFilter.value = ''
  loadedOrders.value = null
  orderOverrides.value = {}
  localForbidden.value = false
  errorMessage.value = ''
  errorStatus.value = null
  loading.value = false
  if (props.autoLoad && apiConfigured.value && !props.forbidden) {
    void loadOrders()
  }
})

watch(() => props.initialOrderId, (next) => {
  if (next && !isForbidden.value) {
    selectedOrderId.value = next
  }
})

onMounted(() => {
  if (props.autoLoad && apiConfigured.value && !props.forbidden) {
    void loadOrders()
  }
})

onBeforeUnmount(() => {
  activeAbort?.abort()
})
</script>

<template>
  <section class="store-orders" data-testid="store-orders">
    <header class="store-orders__header">
      <div>
        <h3>Заказы витрины</h3>
        <p class="store-orders__subtitle">
          Раздельный контроль оплаты, резерва и исполнения заказа.
        </p>
      </div>
      <div class="store-orders__controls">
        <input
          v-model="searchQuery"
          type="search"
          placeholder="Поиск по номеру, ID или получателю"
          :disabled="isForbidden"
          data-testid="orders-search-input"
        >
        <select
          v-model="statusFilter"
          :disabled="isForbidden"
          data-testid="orders-status-filter"
        >
          <option value="">Все статусы</option>
          <option value="uncertain">Требуется сверка (uncertain)</option>
          <option value="awaiting_confirmation">Ожидают подтверждения</option>
          <option value="partially_paid">Оплачены частично</option>
          <option value="paid">Оплачены</option>
          <option value="reserved">В резерве</option>
          <option value="return_requested">Запрошен возврат</option>
        </select>
        <button
          v-if="props.autoLoad && apiConfigured && !isForbidden"
          type="button"
          :disabled="loading"
          data-testid="orders-refresh-btn"
          @click="loadOrders"
        >
          {{ loading ? 'Загрузка...' : 'Обновить' }}
        </button>
      </div>
    </header>

    <div
      v-if="isForbidden"
      role="alert"
      class="store-orders__banner store-orders__banner--error"
      data-testid="store-orders-forbidden"
    >
      <strong>Доступ к заказам запрещён (403)</strong>
      <p>{{ errorMessage || 'У вашей роли нет прав на просмотр заказов.' }}</p>
    </div>

    <template v-else>
      <p
        v-if="props.autoLoad && !apiConfigured && baseOrders.length === 0"
        class="store-orders__banner store-orders__banner--info"
        data-testid="store-orders-disconnected"
      >
        Сервис заказов не подключён: в автономном режиме реальные заказы не отображаются.
      </p>

      <p
        v-if="errorMessage"
        role="alert"
        class="store-orders__banner store-orders__banner--error"
        data-testid="store-orders-error"
        :data-status="errorStatus ?? undefined"
      >
        {{ errorMessage }}
      </p>

      <p v-if="loading && baseOrders.length === 0" data-testid="store-orders-loading">
        Загрузка заказов...
      </p>
      <p v-else-if="filteredOrders.length === 0" data-testid="store-orders-empty">
        {{ baseOrders.length === 0 ? 'Заказов пока нет.' : 'По заданному фильтру заказы не найдены.' }}
      </p>
      <ul v-else class="store-orders__list" data-testid="store-orders-list">
        <li
          v-for="order in filteredOrders"
          :key="order.orderId"
          class="store-orders__row"
          :class="{ 'is-uncertain': hasOrderUncertainOperation(order) }"
          :data-order-id="order.orderId"
          :data-testid="`order-row-${order.orderId}`"
        >
          <div class="store-orders__main">
            <strong>{{ order.orderNumber || order.orderId }}</strong>
            <span v-if="order.recipientName" data-testid="order-recipient">{{ order.recipientName }}</span>
            <span class="store-orders__total" data-testid="order-total">{{ formatOrderTotal(order) }}</span>
            <time v-if="order.createdAt" :datetime="order.createdAt">{{ order.createdAt }}</time>
          </div>

          <div class="store-orders__statuses">
            <span data-testid="order-goods-status" :data-status="order.goodsStatus ?? order.status">
              Товар: {{ formatOrderStatusLabel('goods', order.goodsStatus ?? order.status) }}
            </span>
            <span data-testid="order-money-status" :data-status="order.moneyStatus ?? 'pending'">
              Деньги: {{ formatOrderStatusLabel('money', order.moneyStatus ?? 'pending') }}
            </span>
            <span data-testid="order-stock-status" :data-status="order.stockStatus ?? 'reserved'">
              Склад: {{ formatOrderStatusLabel('stock', order.stockStatus ?? 'reserved') }}
            </span>
            <span v-if="hasOrderUncertainOperation(order)" class="store-orders__uncertain-pill" data-testid="order-uncertain-badge">
              Требуется сверка
            </span>
          </div>

          <div class="store-orders__actions">
            <button
              type="button"
              :ref="(el) => setTriggerRef(order.orderId, el)"
              :data-testid="`open-timeline-${order.orderId}`"
              @click="openTimeline(order.orderId)"
            >
              Оплата и возвраты
            </button>
            <a
              v-if="dealHref(order)"
              :href="dealHref(order)!"
              :data-testid="`open-deal-${order.orderId}`"
            >
              Открыть сделку в Sales
            </a>
          </div>
        </li>
      </ul>

      <PaymentTimeline
        v-if="selectedOrder()"
        :order-id="selectedOrder()!.orderId"
        :order-number="selectedOrder()!.orderNumber"
        :goods-status="selectedOrder()!.goodsStatus ?? selectedOrder()!.status"
        :money-status="selectedOrder()!.moneyStatus ?? 'pending'"
        :stock-status="selectedOrder()!.stockStatus ?? 'reserved'"
        :awaiting-server-confirmation="selectedOrder()!.awaitingServerConfirmation ?? false"
        :entries="selectedOrder()!.timeline ?? []"
        :returnable-lines="selectedOrder()!.returnableLines ?? []"
        :returns="selectedOrder()!.returns ?? []"
        :total-minor="selectedOrder()!.totalMinor"
        :paid-minor="selectedOrder()!.paidMinor"
        :refunded-minor="selectedOrder()!.refundedMinor"
        :open-refund-minor="selectedOrder()!.openRefundMinor"
        :currency="selectedOrder()!.currency"
        :store-id="selectedOrder()!.storeId"
        :payment-id="selectedOrder()!.paymentId"
        :delivery-method="selectedOrder()!.deliveryMethod"
        :can-manage-payments="props.canManagePayments"
        :can-manage-returns="props.canManageReturns"
        @close="closeTimeline"
        @forbidden="applyForbiddenFailClosed()"
        @payment-updated="handlePaymentUpdated"
        @return-requested="handleReturnRequested"
        @return-received="handleReturnReceived"
      />
    </template>
  </section>
</template>

<style scoped>
.store-orders {
  display: grid;
  gap: 0.75rem;
}

.store-orders__header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-end;
  gap: 0.75rem;
}

.store-orders__header h3 {
  margin: 0;
}

.store-orders__subtitle {
  margin: 0.2rem 0 0;
  color: var(--fx-text-muted, #5f6b7a);
  font-size: 0.85rem;
}

.store-orders__controls {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.store-orders__list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 0.5rem;
}

.store-orders__row {
  display: grid;
  gap: 0.45rem;
  padding: 0.75rem;
  border: 1px solid var(--fx-border, #d8dee4);
  border-radius: 0.65rem;
  background: var(--fx-surface, #fff);
}

.store-orders__row.is-uncertain {
  border-color: #e6a82e;
  background: #fffaf0;
}

.store-orders__main,
.store-orders__statuses,
.store-orders__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.6rem;
}

.store-orders__total {
  font-weight: 600;
}

.store-orders__statuses span {
  padding: 0.2rem 0.5rem;
  border-radius: 0.4rem;
  background: var(--fx-surface-muted, #f3f5f8);
  font-size: 0.82rem;
}

.store-orders__uncertain-pill {
  background: #fff4d6 !important;
  color: #6b4500;
  font-weight: 600;
}

.store-orders__banner {
  margin: 0;
  padding: 0.65rem 0.75rem;
  border-radius: 0.5rem;
  font-size: 0.85rem;
}

.store-orders__banner p {
  margin: 0.25rem 0 0;
}

.store-orders__banner--error {
  background: #fdecec;
  color: #8a1f1f;
  border: 1px solid #f1b7b7;
}

.store-orders__banner--info {
  background: #eef6ff;
  color: #164e8c;
  border: 1px solid #b8d7ff;
}
</style>
