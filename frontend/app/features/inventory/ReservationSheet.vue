<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useSessionStore } from '~/stores/session.store'
import {
  createIdempotencyKey,
  extractHttpStatus,
  inventoryApiFetch,
  isAbortError,
  parseNonNegativeInt,
} from './inventoryRequest'

export interface WarehouseStockRow {
  itemId: string
  orderLineRef?: string
  warehouseId: string
  onHand: number
  available: number
  reserved: number
  incoming: number
  orderReserved: number
  ordered?: number
  fulfilled?: number
  isService?: boolean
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
  expired?: boolean
}

type StockAction = 'reconcile' | 'reserve' | 'fulfill' | 'release_remaining'

const props = withDefaults(defineProps<{
  storeId?: string
  channelId?: string
  orderId: string
  quoteId?: string
  warehouseId: string
  expectedVersion?: number
  stock?: WarehouseStockRow[]
  reservations?: OrderReservationRow[]
}>(), {
  storeId: '',
  channelId: '',
  quoteId: '',
  expectedVersion: 1,
  stock: () => [],
  reservations: () => [],
})

const emit = defineEmits<{ close: []; reconciled: [payload: Record<string, unknown>] }>()

const session = useSessionStore()
const scopeKey = computed(() => JSON.stringify(session.queryScope))

const currentStock = ref<WarehouseStockRow[]>(props.stock.map((row) => ({ ...row })))
const currentReservations = ref<OrderReservationRow[]>(props.reservations.map((r) => ({ ...r })))
const currentVersion = ref<number>(props.expectedVersion)
const lineQuantities = reactive<Record<string, string>>({})
const reserveExpiresAt = ref('')

const busy = ref(false)
const error = ref('')
const errorStatus = ref<number | null>(null)
const notice = ref('')
const uncertain = ref(false)
const forbiddenLocked = ref(false)
const conflictRequiresRecheck = ref(false)
const dialogRef = ref<HTMLElement | null>(null)

const pendingKeys = new Map<string, string>()
let activeController: AbortController | null = null
let requestSeq = 0

function initLineQuantities(rows: WarehouseStockRow[], preserveExisting: boolean): void {
  const validIds = new Set(rows.map((r) => r.itemId))
  for (const existingKey of Object.keys(lineQuantities)) {
    if (!validIds.has(existingKey)) {
      Reflect.deleteProperty(lineQuantities, existingKey)
    }
  }
  for (const row of rows) {
    if (!preserveExisting || !(row.itemId in lineQuantities)) {
      lineQuantities[row.itemId] = ''
    }
  }
}

initLineQuantities(props.stock, false)

function abortActiveRequest(): void {
  activeController?.abort()
  activeController = null
}

function resetScopedState(reseedFromProps: boolean): void {
  abortActiveRequest()
  requestSeq += 1
  busy.value = false
  error.value = ''
  errorStatus.value = null
  notice.value = ''
  uncertain.value = false
  forbiddenLocked.value = false
  conflictRequiresRecheck.value = false
  pendingKeys.clear()
  reserveExpiresAt.value = ''
  if (reseedFromProps) {
    currentStock.value = props.stock.map((row) => ({ ...row }))
    currentReservations.value = props.reservations.map((r) => ({ ...r }))
    currentVersion.value = props.expectedVersion
    initLineQuantities(currentStock.value, false)
  } else {
    currentStock.value = []
    currentReservations.value = []
    initLineQuantities([], false)
  }
}

function lockForbidden(): void {
  abortActiveRequest()
  requestSeq += 1
  busy.value = false
  forbiddenLocked.value = true
  uncertain.value = false
  notice.value = ''
  conflictRequiresRecheck.value = false
  currentStock.value = []
  currentReservations.value = []
  initLineQuantities([], false)
  pendingKeys.clear()
  errorStatus.value = 403
  error.value = 'Недостаточно прав для просмотра или изменения резервов по заказу.'
}

function isSameContext(
  capturedScope: string,
  capturedEpoch: number,
  capturedOrderId: string,
  capturedWarehouseId: string,
  capturedStoreId: string,
  capturedChannelId: string,
): boolean {
  return (
    scopeKey.value === capturedScope &&
    session.contextEpoch === capturedEpoch &&
    props.orderId === capturedOrderId &&
    props.warehouseId === capturedWarehouseId &&
    props.storeId === capturedStoreId &&
    props.channelId === capturedChannelId
  )
}

watch(
  scopeKey,
  () => {
    resetScopedState(false)
  },
  { flush: 'sync' },
)

watch(
  () => [props.orderId, props.warehouseId, props.storeId, props.channelId],
  () => {
    resetScopedState(true)
  },
  { flush: 'sync' },
)

watch(
  () => props.stock,
  (next) => {
    if (forbiddenLocked.value) return
    currentStock.value = next.map((row) => ({ ...row }))
    initLineQuantities(currentStock.value, true)
  },
  { deep: true },
)

watch(
  () => props.reservations,
  (next) => {
    if (forbiddenLocked.value) return
    currentReservations.value = next.map((r) => ({ ...r }))
  },
  { deep: true },
)

watch(
  () => props.expectedVersion,
  (next) => {
    currentVersion.value = next
  },
)

function remainingToFulfill(row: WarehouseStockRow): number | null {
  if (row.isService) return null
  if (typeof row.ordered === 'number') {
    return Math.max(0, row.ordered - (row.fulfilled ?? 0))
  }
  return row.orderReserved > 0 ? row.orderReserved : row.available
}

function maxFulfillable(row: WarehouseStockRow): number {
  const physicalLimit = Math.max(0, Math.min(row.onHand, row.available + row.orderReserved))
  const remaining = typeof row.ordered === 'number'
    ? Math.max(0, row.ordered - (row.fulfilled ?? 0))
    : physicalLimit
  return Math.max(0, Math.min(physicalLimit, remaining))
}

function maxReservable(row: WarehouseStockRow): number {
  return Math.max(0, Math.min(row.onHand, row.available + row.orderReserved))
}

function isReservationExpired(r: OrderReservationRow): boolean {
  if (r.expired === true || r.status === 'expired') return true
  if (r.hasAutomaticTtl && r.expiresAt) {
    const parsed = Date.parse(r.expiresAt)
    if (!Number.isNaN(parsed) && parsed <= Date.now()) {
      return true
    }
  }
  return false
}

const isForbidden = computed(() => forbiddenLocked.value || errorStatus.value === 403)
const hasActiveReserved = computed(() => currentStock.value.some((row) => !row.isService && row.orderReserved > 0))

function getOrCreateIdempotencyKey(fingerprint: string): string {
  const existing = pendingKeys.get(fingerprint)
  if (existing) return existing
  const created = createIdempotencyKey('resv')
  pendingKeys.set(fingerprint, created)
  return created
}

function applyServerSnapshot(res: Record<string, unknown>): void {
  if (Array.isArray(res.stock)) {
    const byItem = new Map(currentStock.value.map((row) => [row.itemId, row]))
    currentStock.value = (res.stock as Array<Record<string, unknown>>).map((incoming) => {
      const itemId = String(incoming.itemId ?? '')
      const prev = byItem.get(itemId)
      return {
        itemId,
        orderLineRef: typeof incoming.orderLineRef === 'string' ? incoming.orderLineRef : prev?.orderLineRef,
        warehouseId: String(incoming.warehouseId ?? prev?.warehouseId ?? props.warehouseId),
        onHand: Number(incoming.onHand ?? prev?.onHand ?? 0),
        available: Number(incoming.available ?? prev?.available ?? 0),
        reserved: Number(incoming.reserved ?? prev?.reserved ?? 0),
        incoming: Number(incoming.incoming ?? prev?.incoming ?? 0),
        orderReserved: Number(incoming.orderReserved ?? prev?.orderReserved ?? 0),
        ordered: prev?.ordered,
        fulfilled: prev?.fulfilled,
        isService: typeof incoming.isService === 'boolean' ? incoming.isService : prev?.isService,
        plannedFulfillmentAt:
          incoming.plannedFulfillmentAt !== undefined
            ? (incoming.plannedFulfillmentAt as string | null)
            : prev?.plannedFulfillmentAt,
      }
    })
  }
  if (typeof res.orderVersion === 'number' && Number.isInteger(res.orderVersion) && res.orderVersion > 0) {
    currentVersion.value = res.orderVersion
  }
  if (res.reservation && typeof res.reservation === 'object' && !Array.isArray(res.reservation)) {
    const r = res.reservation as Record<string, unknown>
    const rawLines = Array.isArray(r.lines) ? (r.lines as Array<Record<string, unknown>>) : []
    const expiresAt = typeof r.expiresAt === 'string' ? r.expiresAt : null
    const hasAutomaticTtl = Boolean(r.hasAutomaticTtl ?? expiresAt)
    const status = String(r.state ?? 'active')
    currentReservations.value = rawLines.map((line, idx) => ({
      id: `${String(r.id ?? 'resv')}-${idx}`,
      itemId: String(line.itemId ?? ''),
      quantity: Number(line.quantity ?? 0),
      status,
      reference: String(r.demand ?? `order:${props.orderId}`),
      expiresAt,
      hasAutomaticTtl,
    }))
  } else if (res.reservation === null) {
    currentReservations.value = []
  }
}

function buildPayloadLines(action: StockAction): { lines: Array<Record<string, unknown>>; validationError: string } {
  if (action === 'reconcile') {
    return {
      validationError: '',
      lines: currentStock.value.map((row) => ({
        orderLineRef: row.orderLineRef ?? row.itemId,
        itemId: row.itemId,
        quantity: row.orderReserved,
        ...(row.isService ? { isService: true } : {}),
      })),
    }
  }

  if (action === 'release_remaining') {
    const lines = currentStock.value
      .filter((row) => !row.isService && row.orderReserved > 0)
      .map((row) => ({
        orderLineRef: row.orderLineRef ?? row.itemId,
        itemId: row.itemId,
        quantity: row.orderReserved,
      }))
    if (!lines.length) {
      return { lines: [], validationError: 'Нет активного резерва для снятия.' }
    }
    return { lines, validationError: '' }
  }

  const lines: Array<Record<string, unknown>> = []
  for (const row of currentStock.value) {
    const raw = (lineQuantities[row.itemId] ?? '').trim()
    if (raw === '') continue
    const qty = parseNonNegativeInt(raw)
    if (qty === null) {
      return {
        lines: [],
        validationError: `Укажите целое неотрицательное количество по позиции ${row.itemId}.`,
      }
    }
    if (qty === 0) continue

    if (!row.isService) {
      if (action === 'reserve') {
        const limit = maxReservable(row)
        if (qty > limit) {
          return {
            lines: [],
            validationError: `Недостаточно доступного остатка для резерва по позиции ${row.itemId} (доступно к резерву: ${limit}, запрошено: ${qty}).`,
          }
        }
      } else if (action === 'fulfill') {
        const limit = maxFulfillable(row)
        const remaining = remainingToFulfill(row)
        if (qty > Math.min(row.onHand, row.available + row.orderReserved)) {
          return {
            lines: [],
            validationError: `Недостаточно остатка для отгрузки по позиции ${row.itemId} (доступно: ${Math.max(0, Math.min(row.onHand, row.available + row.orderReserved))}, запрошено: ${qty}).`,
          }
        }
        if (remaining !== null && qty > remaining) {
          return {
            lines: [],
            validationError: `Количество к отгрузке превышает остаток заказа по позиции ${row.itemId} (осталось к отгрузке: ${remaining}, запрошено: ${qty}).`,
          }
        }
        if (qty > limit) {
          return {
            lines: [],
            validationError: `Недостаточно остатка для отгрузки по позиции ${row.itemId} (доступно к отгрузке: ${limit}, запрошено: ${qty}).`,
          }
        }
      }
    }

    lines.push({
      orderLineRef: row.orderLineRef ?? row.itemId,
      itemId: row.itemId,
      quantity: qty,
      ...(row.isService ? { isService: true } : {}),
      ...(action === 'reserve' && reserveExpiresAt.value.trim()
        ? { expiresAt: reserveExpiresAt.value.trim() }
        : {}),
    })
  }

  if (!lines.length) {
    return {
      lines: [],
      validationError:
        action === 'reserve'
          ? 'Укажите положительное количество для резервирования хотя бы по одной позиции.'
          : 'Укажите положительное количество для отгрузки хотя бы по одной позиции.',
    }
  }

  return { lines, validationError: '' }
}

async function runAction(action: StockAction): Promise<void> {
  if (isForbidden.value || busy.value) return
  error.value = ''
  errorStatus.value = null
  notice.value = ''

  const { lines, validationError } = buildPayloadLines(action)
  if (validationError) {
    error.value = validationError
    return
  }

  const body = {
    warehouseId: props.warehouseId,
    action,
    expectedVersion: currentVersion.value,
    lines,
  }
  const capturedScope = scopeKey.value
  const capturedEpoch = session.contextEpoch
  const capturedOrderId = props.orderId
  const capturedWarehouseId = props.warehouseId
  const capturedStoreId = props.storeId
  const capturedChannelId = props.channelId
  const fingerprint = JSON.stringify({
    scope: capturedScope,
    orderId: capturedOrderId,
    storeId: capturedStoreId,
    channelId: capturedChannelId,
    body,
  })
  const idempotencyKey = getOrCreateIdempotencyKey(fingerprint)

  abortActiveRequest()
  const controller = new AbortController()
  activeController = controller
  const seq = ++requestSeq
  busy.value = true

  try {
    const res = await inventoryApiFetch<Record<string, unknown>>(
      session,
      `/api/v1/commerce/orders/${props.orderId}/reconcile-stock`,
      {
        method: 'POST',
        query: { store_id: props.storeId, channel_id: props.channelId },
        idempotencyKey,
        signal: controller.signal,
        body,
        fallbackError: 'Не удалось выполнить операцию с резервом по заказу.',
      },
    )

    if (
      seq !== requestSeq ||
      !isSameContext(capturedScope, capturedEpoch, capturedOrderId, capturedWarehouseId, capturedStoreId, capturedChannelId)
    ) {
      return
    }

    if (res && res.state === 'uncertain') {
      uncertain.value = true
      error.value = 'Исход операции не подтверждён. Выполните повторную сверку перед повтором.'
      return
    }

    pendingKeys.delete(fingerprint)
    uncertain.value = false
    conflictRequiresRecheck.value = false
    applyServerSnapshot(res ?? {})

    if (action === 'fulfill' || action === 'reserve') {
      for (const line of lines) {
        lineQuantities[String(line.itemId)] = ''
      }
    }

    if (action === 'reconcile') notice.value = 'Остатки и резервы сверены.'
    if (action === 'reserve') notice.value = 'Резерв по заказу обновлён.'
    if (action === 'fulfill') notice.value = 'Отгрузка выполнена.'
    if (action === 'release_remaining') notice.value = 'Остаток резерва снят.'

    emit('reconciled', res ?? {})
  } catch (err) {
    if (
      isAbortError(err, controller.signal) ||
      seq !== requestSeq ||
      !isSameContext(capturedScope, capturedEpoch, capturedOrderId, capturedWarehouseId, capturedStoreId, capturedChannelId)
    ) {
      return
    }

    const status = extractHttpStatus(err)
    if (status === 403) {
      lockForbidden()
      return
    }

    errorStatus.value = status
    if (status === 409) {
      conflictRequiresRecheck.value = true
      error.value =
        err instanceof Error && err.message
          ? err.message
          : 'Конфликт версии или остатков. Выполните повторную сверку.'
    } else if (status === 422) {
      error.value =
        err instanceof Error && err.message
          ? err.message
          : 'Проверьте корректность данных резерва или отгрузки.'
    } else if (status === null) {
      error.value = 'Сетевая ошибка. Введённые данные и ключ операции сохранены — повторите попытку.'
    } else {
      error.value = err instanceof Error && err.message ? err.message : 'Не удалось сверить резерв по заказу.'
    }
  } finally {
    if (activeController === controller) activeController = null
    if (seq === requestSeq) busy.value = false
  }
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    event.preventDefault()
    emit('close')
  }
}

onMounted(() => {
  window.addEventListener('keydown', onKeydown)
  dialogRef.value?.focus()
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown)
  abortActiveRequest()
})

defineExpose({
  runAction,
  reconcile: runAction,
  currentStock,
  currentReservations,
  lineQuantities,
  forbiddenLocked,
})
</script>

<template>
  <aside
    ref="dialogRef"
    role="dialog"
    aria-label="Резервы и исполнение заказа"
    tabindex="-1"
    class="reservation-sheet"
  >
    <header class="reservation-sheet__header">
      <div>
        <h2>Резервы и остатки по заказу {{ props.orderId }}</h2>
        <p v-if="props.quoteId" class="reservation-sheet__meta">По предложению {{ props.quoteId }}</p>
      </div>
      <button type="button" @click="emit('close')">Закрыть</button>
    </header>

    <p v-if="error" role="alert" class="reservation-sheet__alert">{{ error }}</p>
    <p v-if="notice && !isForbidden" role="status" class="reservation-sheet__notice">{{ notice }}</p>
    <p v-if="conflictRequiresRecheck && !isForbidden" role="status" class="reservation-sheet__warning">
      Зафиксировано расхождение версии или остатка: нажмите «Сверить остаток» перед повторным действием.
    </p>
    <p v-if="uncertain && !isForbidden" role="status" class="reservation-sheet__warning">
      Операция требует сверки (state: uncertain). Повтор с тем же ключом не создаст дубль.
    </p>

    <template v-if="!isForbidden">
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
              <th>К отгрузке</th>
              <th>Количество</th>
              <th>Плановая дата исполнения</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in currentStock" :key="row.itemId">
              <td>
                <span>{{ row.itemId }}</span>
                <span v-if="row.isService" class="reservation-sheet__badge">Услуга — без остатка</span>
              </td>
              <td>{{ row.isService ? '—' : row.onHand }}</td>
              <td>{{ row.isService ? '—' : row.available }}</td>
              <td>{{ row.isService ? '—' : row.reserved }}</td>
              <td>{{ row.isService ? '—' : row.incoming }}</td>
              <td>{{ row.isService ? '—' : (remainingToFulfill(row) ?? '—') }}</td>
              <td>
                <input
                  v-model="lineQuantities[row.itemId]"
                  type="text"
                  inputmode="numeric"
                  :disabled="busy"
                  :aria-label="`Количество по позиции ${row.itemId}`"
                  placeholder="0"
                >
              </td>
              <td>{{ row.plannedFulfillmentAt ?? '—' }}</td>
            </tr>
            <tr v-if="!currentStock.length">
              <td colspan="8">Позиций для отображения нет</td>
            </tr>
          </tbody>
        </table>
      </section>

      <section aria-label="Срок предварительного резерва" class="reservation-sheet__ttl">
        <label>
          Срок предварительного резерва (ISO-8601, необязательно)
          <input
            v-model="reserveExpiresAt"
            type="text"
            :disabled="busy"
            aria-label="Срок предварительного резерва"
            placeholder="2026-12-31T18:00:00Z"
          >
        </label>
      </section>

      <section aria-label="Резервы заказа">
        <h3>Резервы</h3>
        <ul>
          <li v-for="r in currentReservations" :key="r.id">
            <span>{{ r.reference }} · {{ r.quantity }} · {{ r.status }}</span>
            <span v-if="isReservationExpired(r)" class="reservation-sheet__badge reservation-sheet__badge--expired">
              · Истёк
            </span>
            <span v-else-if="r.hasAutomaticTtl && r.expiresAt"> · Предварительный до {{ r.expiresAt }}</span>
            <span v-else> · Резерв checkout (без авто-TTL)</span>
          </li>
          <li v-if="!currentReservations.length">Активных резервов нет</li>
        </ul>
      </section>

      <footer class="reservation-sheet__footer">
        <button type="button" :disabled="busy" @click="runAction('reconcile')">Сверить остаток</button>
        <button type="button" :disabled="busy" @click="runAction('reserve')">Зарезервировать</button>
        <button type="button" :disabled="busy" @click="runAction('fulfill')">Отгрузить</button>
        <button
          type="button"
          :disabled="busy || !hasActiveReserved"
          @click="runAction('release_remaining')"
        >
          Снять остаток резерва
        </button>
      </footer>
    </template>
  </aside>
</template>

<style scoped>
.reservation-sheet {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.reservation-sheet__header,
.reservation-sheet__footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.reservation-sheet__meta {
  margin: 2px 0 0;
  opacity: 0.75;
}

.reservation-sheet__alert {
  color: #b42318;
  margin: 0;
}

.reservation-sheet__warning {
  color: #b54708;
  margin: 0;
}

.reservation-sheet__notice {
  color: #067647;
  margin: 0;
}

.reservation-sheet__badge {
  margin-left: 6px;
  font-size: 0.85em;
  opacity: 0.85;
}

.reservation-sheet__badge--expired {
  color: #b42318;
  font-weight: 600;
}

.reservation-sheet__ttl label {
  display: flex;
  flex-direction: column;
  gap: 4px;
  max-width: 340px;
}
</style>
