<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useSessionStore } from '~/stores/session.store'
import { isAbortError, isValidUuid } from '~/composables/requests/sitesRequest'
import {
  formatCatalogMinor,
  formatCatalogMinorForInput,
  normalizeCurrencyCode,
  parseCatalogMajorToMinor,
} from './catalogMoney'
import {
  ORDER_PAYMENT_METHODS,
  clampReturnableQty,
  createOrderOperationKey,
  formatOrderStatusLabel,
  isAwaitingPaymentStatus,
  isOrdersApiConfigured,
  isOrdersApiUnavailableError,
  isTerminalPaymentStatus,
  isUncertainStatus,
  receiveOrderReturn,
  reconcileOrderPayment,
  requestOrderReturn,
  startOrderPayment,
  subtractMinorClamped,
  toOrderMinorBigInt,
  toSafeMinorInt,
  type OrderReturnSummary,
} from './ordersRequest'

export interface PaymentTimelineEntry {
  operationId: string
  attemptId?: string
  returnId?: string
  returnRequestRef?: string
  kind: 'payment' | 'refund' | 'return'
  status: string
  amountMinor?: number | string
  currency?: string
  method?: string
  reference?: string
  occurredAt: string
  note?: string
  idempotencyKey?: string
}

export interface ReturnableLineBalance {
  orderLineId: string
  title: string
  sku?: string
  unitPriceMinor?: number | string
  shippedQuantity: number
  remainingReturnableQuantity: number
}

const props = withDefaults(defineProps<{
  orderId: string
  orderNumber?: string
  goodsStatus: string
  moneyStatus: string
  stockStatus: string
  awaitingServerConfirmation?: boolean
  entries?: PaymentTimelineEntry[]
  returnableLines?: ReturnableLineBalance[]
  returns?: OrderReturnSummary[]
  totalMinor?: number | string
  paidMinor?: number | string
  refundedMinor?: number | string
  openRefundMinor?: number | string
  currency?: string
  storeId?: string
  paymentId?: string
  deliveryMethod?: string
  canManagePayments?: boolean
  canManageReturns?: boolean
  forbidden?: boolean
}>(), {
  orderNumber: '',
  awaitingServerConfirmation: false,
  entries: () => [],
  returnableLines: () => [],
  returns: () => [],
  currency: 'RUB',
  storeId: '',
  paymentId: '',
  deliveryMethod: '',
  canManagePayments: true,
  canManageReturns: true,
  forbidden: false,
})

const emit = defineEmits<{
  close: []
  forbidden: []
  'payment-updated': [payload: { orderId: string; entry: PaymentTimelineEntry; moneyStatus?: string; awaitingServerConfirmation: boolean }]
  'return-requested': [payload: { orderId: string; entry: PaymentTimelineEntry; returnId?: string | null; goodsStatus?: string; moneyStatus?: string; stockStatus?: string }]
  'return-received': [payload: { orderId: string; returnId: string; placement: string; goodsStatus?: string; stockStatus?: string }]
}>()

const session = useSessionStore()

const activeTab = ref<'operations' | 'lines'>('operations')
const localEntries = ref<PaymentTimelineEntry[] | null>(null)
const localReturnableLines = ref<ReturnableLineBalance[] | null>(null)
const localReturns = ref<OrderReturnSummary[] | null>(null)
const localGoodsStatus = ref<string | null>(null)
const localMoneyStatus = ref<string | null>(null)
const localStockStatus = ref<string | null>(null)
const localAwaitingConfirmation = ref<boolean | null>(null)
const localForbidden = ref(false)
const actionError = ref('')
const actionErrorStatus = ref<number | null>(null)
const actionNotice = ref('')
const busyOperation = ref(false)
const reconcilingOperationId = ref<string | null>(null)

// Payment draft & stable idempotency key (retained on retry until terminal success)
const paymentAmountInput = ref('')
const paymentMethod = ref('card')
const paymentIdempotencyKey = ref('')
const lastPaymentKeyUsed = ref('')
const paymentError = ref('')

// Refund draft & two-step inline confirmation (no window.confirm)
const refundQuantities = ref<Record<string, string>>({})
const refundReason = ref('')
const refundAmountInput = ref('')
const refundCurrency = ref(normalizeCurrencyCode(props.currency, 'RUB'))
const refundRequestRef = ref('')
const refundIdempotencyKey = ref('')
const refundConfirmOpen = ref(false)
const refundError = ref('')

// Receive return inline confirmation (no window.confirm)
const receiveTargetReturnId = ref<string | null>(null)
const receivePlacement = ref<'inspection' | 'restock'>('inspection')
const receiveIdempotencyKey = ref('')
const receiveError = ref('')

let scopeGeneration = 0
let activeAbort: AbortController | null = null
const scopeKey = computed(() => JSON.stringify(session.queryScope))

const isForbidden = computed(() => props.forbidden || localForbidden.value)
const effectiveCurrency = computed(() => normalizeCurrencyCode(props.currency, 'RUB'))
const effectiveGoodsStatus = computed(() => localGoodsStatus.value ?? props.goodsStatus)
const effectiveMoneyStatus = computed(() => localMoneyStatus.value ?? props.moneyStatus)
const effectiveStockStatus = computed(() => localStockStatus.value ?? props.stockStatus)

const effectiveEntries = computed<PaymentTimelineEntry[]>(() => {
  if (isForbidden.value) return []
  return localEntries.value ?? props.entries
})

const effectiveReturnableLines = computed<ReturnableLineBalance[]>(() => {
  if (isForbidden.value) return []
  return (localReturnableLines.value ?? props.returnableLines).map((line) => ({
    ...line,
    shippedQuantity: clampReturnableQty(line.shippedQuantity),
    remainingReturnableQuantity: clampReturnableQty(line.remainingReturnableQuantity),
  }))
})

const effectiveReturns = computed<OrderReturnSummary[]>(() => {
  if (isForbidden.value) return []
  return localReturns.value ?? props.returns
})

const uncertainPaymentEntries = computed(() =>
  effectiveEntries.value.filter(
    (entry) => entry.kind === 'payment' && isUncertainStatus(entry.status),
  ),
)

const uncertainRefundEntries = computed(() =>
  effectiveEntries.value.filter(
    (entry) => entry.kind === 'refund' && isUncertainStatus(entry.status),
  ),
)

const hasUncertainPayment = computed(() => uncertainPaymentEntries.value.length > 0)
const hasUncertainRefund = computed(() => uncertainRefundEntries.value.length > 0)
const hasUncertainOperation = computed(() => hasUncertainPayment.value || hasUncertainRefund.value)

const awaitingConfirmation = computed(() => {
  if (isForbidden.value) return false
  if (localAwaitingConfirmation.value !== null) return localAwaitingConfirmation.value
  return (
    Boolean(props.awaitingServerConfirmation) ||
    hasUncertainPayment.value ||
    effectiveEntries.value.some((e) => e.kind === 'payment' && isAwaitingPaymentStatus(e.status))
  )
})

const paidTotalMinor = computed<bigint>(() => {
  if (props.paidMinor !== undefined && props.paidMinor !== null && props.paidMinor !== '') {
    return toOrderMinorBigInt(props.paidMinor) ?? 0n
  }
  let sum = 0n
  for (const entry of effectiveEntries.value) {
    if (entry.kind !== 'payment') continue
    const norm = entry.status.trim().toLowerCase()
    if (norm === 'captured' || norm === 'paid' || norm === 'succeeded' || norm === 'completed') {
      const minor = toOrderMinorBigInt(entry.amountMinor)
      if (minor !== null && minor > 0n) sum += minor
    }
  }
  return sum
})

const refundedTotalMinor = computed<bigint>(() => {
  if (props.refundedMinor !== undefined && props.refundedMinor !== null && props.refundedMinor !== '') {
    return toOrderMinorBigInt(props.refundedMinor) ?? 0n
  }
  let sum = 0n
  for (const entry of effectiveEntries.value) {
    if (entry.kind !== 'refund') continue
    const norm = entry.status.trim().toLowerCase()
    if (norm === 'captured' || norm === 'succeeded' || norm === 'completed' || norm === 'paid') {
      const minor = toOrderMinorBigInt(entry.amountMinor)
      if (minor !== null && minor > 0n) sum += minor
    }
  }
  return sum
})

const openRefundTotalMinor = computed<bigint>(() => {
  if (props.openRefundMinor !== undefined && props.openRefundMinor !== null && props.openRefundMinor !== '') {
    return toOrderMinorBigInt(props.openRefundMinor) ?? 0n
  }
  let sum = 0n
  for (const entry of effectiveEntries.value) {
    if (entry.kind !== 'refund') continue
    if (isUncertainStatus(entry.status) || isAwaitingPaymentStatus(entry.status)) {
      const minor = toOrderMinorBigInt(entry.amountMinor)
      if (minor !== null && minor > 0n) sum += minor
    }
  }
  return sum
})

const hasKnownOrderTotal = computed(() =>
  props.totalMinor !== undefined && props.totalMinor !== null && props.totalMinor !== '',
)

const remainingPayableMinor = computed<string | null>(() => {
  if (!hasKnownOrderTotal.value) return null
  return subtractMinorClamped(props.totalMinor, paidTotalMinor.value.toString())
})

const remainingRefundableMinor = computed<string>(() => {
  return subtractMinorClamped(
    paidTotalMinor.value.toString(),
    refundedTotalMinor.value.toString(),
    openRefundTotalMinor.value.toString(),
  )
})

const canStartPayment = computed(() => {
  if (isForbidden.value || !props.canManagePayments || busyOperation.value) return false
  if (hasUncertainPayment.value) return false
  if (remainingPayableMinor.value !== null && toOrderMinorBigInt(remainingPayableMinor.value) === 0n) {
    return false
  }
  return true
})

const canPrepareRefund = computed(() => {
  if (isForbidden.value || !props.canManageReturns || busyOperation.value) return false
  if (hasUncertainRefund.value) return false
  const hasReturnableLine = effectiveReturnableLines.value.some((l) => l.remainingReturnableQuantity > 0)
  const hasRefundBalance = (toOrderMinorBigInt(remainingRefundableMinor.value) ?? 0n) > 0n
  return hasReturnableLine || hasRefundBalance
})

const selectedRefundLines = computed(() => {
  const result: Array<{ orderLineId: string; title: string; quantity: number; maxQty: number }> = []
  for (const line of effectiveReturnableLines.value) {
    const raw = (refundQuantities.value[line.orderLineId] ?? '').trim()
    if (!raw || raw === '0') continue
    if (!/^[1-9]\d*$/.test(raw)) continue
    result.push({
      orderLineId: line.orderLineId,
      title: line.title,
      quantity: Number(raw),
      maxQty: line.remainingReturnableQuantity,
    })
  }
  return result
})

const parsedRefundAmountMinor = computed<string | null>(() => {
  const raw = refundAmountInput.value.trim()
  if (!raw) return null
  return parseCatalogMajorToMinor(raw, refundCurrency.value, effectiveCurrency.value)
})

const openReturnsForReceipt = computed(() =>
  effectiveReturns.value.filter((ret) => ret.status.trim().toLowerCase() === 'requested'),
)

const apiConfigured = computed(() => isOrdersApiConfigured())

function formatMoney(value: string | number | bigint | null | undefined, cur?: string): string {
  if (value === null || value === undefined || value === '') return '—'
  const str = typeof value === 'bigint' ? value.toString() : value
  return formatCatalogMinor(str, cur ?? effectiveCurrency.value, effectiveCurrency.value)
}

function getReconcileAttemptId(entry: PaymentTimelineEntry): string | null {
  if (entry.attemptId && isValidUuid(entry.attemptId)) return entry.attemptId.toLowerCase()
  if (isValidUuid(entry.operationId)) return entry.operationId.toLowerCase()
  return null
}

function canReconcileEntry(entry: PaymentTimelineEntry): boolean {
  if (isForbidden.value || busyOperation.value) return false
  if (entry.kind !== 'payment') return false
  return getReconcileAttemptId(entry) !== null
}

function nextAbortSignal(): AbortSignal {
  activeAbort?.abort()
  activeAbort = new AbortController()
  return activeAbort.signal
}

function resetLocalState(): void {
  activeAbort?.abort()
  activeAbort = null
  scopeGeneration += 1
  localEntries.value = null
  localReturnableLines.value = null
  localReturns.value = null
  localGoodsStatus.value = null
  localMoneyStatus.value = null
  localStockStatus.value = null
  localAwaitingConfirmation.value = null
  localForbidden.value = false
  actionError.value = ''
  actionErrorStatus.value = null
  actionNotice.value = ''
  busyOperation.value = false
  reconcilingOperationId.value = null
  paymentAmountInput.value = ''
  paymentMethod.value = 'card'
  paymentIdempotencyKey.value = ''
  lastPaymentKeyUsed.value = ''
  paymentError.value = ''
  refundQuantities.value = {}
  refundReason.value = ''
  refundAmountInput.value = ''
  refundCurrency.value = normalizeCurrencyCode(props.currency, 'RUB')
  refundRequestRef.value = ''
  refundIdempotencyKey.value = ''
  refundConfirmOpen.value = false
  refundError.value = ''
  receiveTargetReturnId.value = null
  receivePlacement.value = 'inspection'
  receiveIdempotencyKey.value = ''
  receiveError.value = ''
}

function applyForbiddenFailClosed(message?: string): void {
  activeAbort?.abort()
  localForbidden.value = true
  localEntries.value = []
  localReturnableLines.value = []
  localReturns.value = []
  localAwaitingConfirmation.value = false
  paymentAmountInput.value = ''
  paymentIdempotencyKey.value = ''
  refundQuantities.value = {}
  refundReason.value = ''
  refundAmountInput.value = ''
  refundRequestRef.value = ''
  refundIdempotencyKey.value = ''
  refundConfirmOpen.value = false
  receiveTargetReturnId.value = null
  receiveIdempotencyKey.value = ''
  actionErrorStatus.value = 403
  actionError.value = message || 'Доступ к оплатам и возвратам заказа закрыт для текущей роли (403).'
  actionNotice.value = ''
  emit('forbidden')
}

function seedDefaultPaymentAmount(): void {
  if (paymentAmountInput.value.trim()) return
  const candidate = remainingPayableMinor.value
  if (candidate && (toOrderMinorBigInt(candidate) ?? 0n) > 0n) {
    paymentAmountInput.value = formatCatalogMinorForInput(candidate, effectiveCurrency.value, effectiveCurrency.value)
  }
}

function ensurePaymentEntriesCopy(): PaymentTimelineEntry[] {
  return [...(localEntries.value ?? props.entries)]
}

function upsertTimelineEntry(entry: PaymentTimelineEntry): void {
  const list = ensurePaymentEntriesCopy()
  const idx = list.findIndex((item) => item.operationId === entry.operationId)
  if (idx >= 0) {
    list[idx] = { ...list[idx], ...entry }
  } else {
    list.unshift(entry)
  }
  localEntries.value = list
}

function syncAwaitingFlag(entries: PaymentTimelineEntry[]): void {
  const stillWaiting = entries.some(
    (entry) =>
      entry.kind === 'payment' &&
      (isUncertainStatus(entry.status) || isAwaitingPaymentStatus(entry.status)),
  )
  localAwaitingConfirmation.value = stillWaiting
}

async function handleStartPayment(): Promise<void> {
  paymentError.value = ''
  actionError.value = ''
  actionErrorStatus.value = null
  actionNotice.value = ''

  if (isForbidden.value || !props.canManagePayments || busyOperation.value) return
  if (hasUncertainPayment.value) {
    paymentError.value = 'Есть платёж с неизвестным исходом. Сначала выполните сверку операции, чтобы исключить двойное списание.'
    return
  }

  const parsedMinor = parseCatalogMajorToMinor(
    paymentAmountInput.value,
    effectiveCurrency.value,
    effectiveCurrency.value,
  )
  if (!parsedMinor) {
    paymentError.value = 'Введите корректную сумму оплаты (положительное число, не более 2 знаков после запятой).'
    return
  }
  const amountBig = toOrderMinorBigInt(parsedMinor) ?? 0n
  if (amountBig <= 0n) {
    paymentError.value = 'Сумма оплаты должна быть больше нуля.'
    return
  }
  if (remainingPayableMinor.value !== null) {
    const remainingBig = toOrderMinorBigInt(remainingPayableMinor.value) ?? 0n
    if (amountBig > remainingBig) {
      paymentError.value = `Сумма оплаты превышает остаток к оплате (${formatMoney(remainingBig)}).`
      return
    }
  }
  const safeMinorInt = toSafeMinorInt(amountBig)
  if (safeMinorInt === null) {
    paymentError.value = 'Сумма превышает допустимый целый диапазон API.'
    return
  }

  if (!isValidUuid(props.orderId)) {
    paymentError.value = 'Идентификатор заказа должен быть валидным UUID.'
    return
  }
  if (!props.storeId || !isValidUuid(props.storeId)) {
    paymentError.value = 'Не указан корректный UUID магазина (storeId) для запуска оплаты.'
    return
  }

  // Generate Idempotency-Key once and keep it stable across retries of this attempt.
  if (!paymentIdempotencyKey.value) {
    paymentIdempotencyKey.value = createOrderOperationKey('pay')
  }
  const idemKey = paymentIdempotencyKey.value
  lastPaymentKeyUsed.value = idemKey

  if (!isOrdersApiConfigured()) {
    paymentError.value = 'Сервис оплат не подключён (режим макета). Запрос не отправлен; ключ идемпотентности сохранён.'
    return
  }

  const gen = scopeGeneration
  const currentOrderId = props.orderId
  const signal = nextAbortSignal()
  busyOperation.value = true

  try {
    const result = await startOrderPayment(
      session,
      currentOrderId,
      {
        storeId: props.storeId,
        amountMinor: safeMinorInt,
        currency: effectiveCurrency.value,
        method: paymentMethod.value,
        ...(props.deliveryMethod ? { deliveryMethod: props.deliveryMethod } : {}),
      },
      idemKey,
      signal,
    )
    if (gen !== scopeGeneration || currentOrderId !== props.orderId) return

    const newEntry: PaymentTimelineEntry = {
      operationId: result.operationId,
      attemptId: result.attemptId,
      kind: 'payment',
      status: result.paymentStatus || 'requires_action',
      amountMinor: safeMinorInt,
      currency: effectiveCurrency.value,
      method: result.method || paymentMethod.value,
      reference: result.paymentReference ?? result.externalPaymentId ?? undefined,
      occurredAt: new Date().toISOString(),
      idempotencyKey: idemKey,
      note: result.awaitingServerConfirmation
        ? 'Ожидается серверное подтверждение платежа.'
        : undefined,
    }
    upsertTimelineEntry(newEntry)
    syncAwaitingFlag(localEntries.value ?? [])
    localMoneyStatus.value = result.awaitingServerConfirmation
      ? 'awaiting_confirmation'
      : (result.paymentStatus || effectiveMoneyStatus.value)

    paymentIdempotencyKey.value = ''
    paymentAmountInput.value = ''
    actionNotice.value = `Попытка оплаты создана (операция ${result.operationId}). Повтор использует тот же Idempotency-Key.`
    emit('payment-updated', {
      orderId: currentOrderId,
      entry: newEntry,
      moneyStatus: localMoneyStatus.value ?? undefined,
      awaitingServerConfirmation: Boolean(result.awaitingServerConfirmation),
    })
  } catch (err) {
    if (isAbortError(err, signal) || gen !== scopeGeneration || currentOrderId !== props.orderId) return
    const status = err && typeof err === 'object' && 'status' in err ? Number((err as { status: unknown }).status) : null
    if (status === 403) {
      applyForbiddenFailClosed(err instanceof Error ? err.message : undefined)
      return
    }
    actionErrorStatus.value = status
    if (isOrdersApiUnavailableError(err)) {
      paymentError.value =
        'Не удалось получить ответ от сервиса оплат (потеря связи). Ввод и Idempotency-Key сохранены — сначала повторите запрос с тем же ключом или выполните сверку.'
    } else if (status === 409) {
      paymentError.value =
        err instanceof Error
          ? err.message
          : 'Конфликт оплаты (409). Ввод и Idempotency-Key сохранены.'
    } else if (status === 422) {
      paymentError.value =
        err instanceof Error
          ? err.message
          : 'Параметры оплаты не прошли проверку (422). Ввод сохранён.'
    } else {
      paymentError.value =
        err instanceof Error
          ? err.message
          : 'Ошибка при запуске оплаты. Ввод и Idempotency-Key сохранены.'
    }
  } finally {
    if (gen === scopeGeneration) {
      busyOperation.value = false
    }
  }
}

async function handleReconcileEntry(entry: PaymentTimelineEntry): Promise<void> {
  actionError.value = ''
  actionErrorStatus.value = null
  actionNotice.value = ''
  paymentError.value = ''

  if (isForbidden.value || busyOperation.value) return
  const attemptId = getReconcileAttemptId(entry)
  if (!attemptId || !isValidUuid(props.orderId)) {
    actionError.value = 'Для сверки нужен корректный UUID заказа и попытки оплаты (attemptId).'
    return
  }

  if (!isOrdersApiConfigured()) {
    actionError.value = 'Сервис сверки не подключён (режим макета). Статус операции не изменён.'
    return
  }

  const gen = scopeGeneration
  const currentOrderId = props.orderId
  const signal = nextAbortSignal()
  busyOperation.value = true
  reconcilingOperationId.value = entry.operationId

  try {
    const result = await reconcileOrderPayment(session, currentOrderId, attemptId, signal)
    if (gen !== scopeGeneration || currentOrderId !== props.orderId) return

    const updatedEntry: PaymentTimelineEntry = {
      ...entry,
      operationId: result.operationId || entry.operationId,
      attemptId: result.attemptId || attemptId,
      status: result.paymentStatus,
      amountMinor: result.amountMinor ?? entry.amountMinor,
      currency: result.currency || entry.currency,
      reference: result.paymentReference ?? result.externalPaymentId ?? entry.reference,
      note: result.awaitingServerConfirmation
        ? 'Ожидается серверное подтверждение платежа.'
        : isTerminalPaymentStatus(result.paymentStatus)
          ? 'Статус подтверждён сервером при сверке.'
          : entry.note,
    }
    upsertTimelineEntry(updatedEntry)
    syncAwaitingFlag(localEntries.value ?? [])

    if (result.goodsStatus) localGoodsStatus.value = result.goodsStatus
    if (result.stockStatus) localStockStatus.value = result.stockStatus
    if (isTerminalPaymentStatus(result.paymentStatus)) {
      localMoneyStatus.value = result.paymentStatus === 'captured' ? 'paid' : result.paymentStatus
    } else if (result.awaitingServerConfirmation) {
      localMoneyStatus.value = 'awaiting_confirmation'
    }

    actionNotice.value = `Сверка операции ${updatedEntry.operationId} выполнена: статус «${formatOrderStatusLabel('entry_status', updatedEntry.status)}».`
    emit('payment-updated', {
      orderId: currentOrderId,
      entry: updatedEntry,
      moneyStatus: localMoneyStatus.value ?? undefined,
      awaitingServerConfirmation: Boolean(result.awaitingServerConfirmation),
    })
  } catch (err) {
    if (isAbortError(err, signal) || gen !== scopeGeneration || currentOrderId !== props.orderId) return
    const status = err && typeof err === 'object' && 'status' in err ? Number((err as { status: unknown }).status) : null
    if (status === 403) {
      applyForbiddenFailClosed(err instanceof Error ? err.message : undefined)
      return
    }
    actionErrorStatus.value = status
    actionError.value = isOrdersApiUnavailableError(err)
      ? 'Не удалось связаться с сервисом сверки. Операция остаётся в прежнем статусе — повторите сверку позже.'
      : err instanceof Error
        ? err.message
        : 'Не удалось выполнить сверку операции.'
  } finally {
    if (gen === scopeGeneration) {
      busyOperation.value = false
      reconcilingOperationId.value = null
    }
  }
}

function validateRefundDraft(): {
  lines: Array<{ orderLineId: string; quantity: number; reason: string }>
  refundAmountMinorInt?: number
  currency?: string
} | null {
  refundError.value = ''

  if (hasUncertainRefund.value) {
    refundError.value = 'Есть возврат с неизвестным исходом. Новая выплата заблокирована до сверки.'
    return null
  }

  const lines: Array<{ orderLineId: string; quantity: number; reason: string }> = []
  for (const line of effectiveReturnableLines.value) {
    const raw = (refundQuantities.value[line.orderLineId] ?? '').trim()
    if (!raw || raw === '0') continue
    if (!/^[1-9]\d*$/.test(raw)) {
      refundError.value = `Количество для «${line.title}» должно быть целым положительным числом.`
      return null
    }
    const qty = Number(raw)
    if (qty > line.remainingReturnableQuantity) {
      refundError.value = `Количество к возврату для «${line.title}» (${qty}) превышает доступный остаток (${line.remainingReturnableQuantity}).`
      return null
    }
    lines.push({
      orderLineId: line.orderLineId,
      quantity: qty,
      reason: refundReason.value.trim(),
    })
  }

  if (lines.length === 0) {
    refundError.value = 'Укажите хотя бы одну позицию с количеством к возврату.'
    return null
  }

  const cur = normalizeCurrencyCode(refundCurrency.value, effectiveCurrency.value)
  if (!/^[A-Z]{3}$/.test(cur)) {
    refundError.value = 'Укажите корректный 3-буквенный код валюты (ISO 4217).'
    return null
  }

  const rawAmount = refundAmountInput.value.trim()
  let refundAmountMinorInt: number | undefined
  if (rawAmount) {
    const parsedMinor = parseCatalogMajorToMinor(rawAmount, cur, effectiveCurrency.value)
    if (!parsedMinor) {
      refundError.value = 'Сумма возврата указана некорректно (используйте положительное число без лишних знаков).'
      return null
    }
    const amountBig = toOrderMinorBigInt(parsedMinor) ?? 0n
    if (amountBig <= 0n) {
      refundError.value = 'Сумма возврата должна быть больше нуля.'
      return null
    }
    const maxRefundBig = toOrderMinorBigInt(remainingRefundableMinor.value) ?? 0n
    if (amountBig > maxRefundBig) {
      refundError.value = `Сумма возврата (${formatMoney(amountBig, cur)}) превышает доступный остаток (${formatMoney(maxRefundBig, cur)}).`
      return null
    }
    const safeInt = toSafeMinorInt(amountBig)
    if (safeInt === null) {
      refundError.value = 'Сумма возврата превышает допустимый целый диапазон API.'
      return null
    }
    refundAmountMinorInt = safeInt
  }

  if (!refundReason.value.trim()) {
    refundError.value = 'Укажите причину возврата.'
    return null
  }

  return {
    lines,
    refundAmountMinorInt,
    currency: refundAmountMinorInt !== undefined ? cur : undefined,
  }
}

function handlePrepareRefund(): void {
  actionError.value = ''
  actionNotice.value = ''
  if (isForbidden.value || !props.canManageReturns || busyOperation.value) return
  const validated = validateRefundDraft()
  if (!validated) return

  if (!refundRequestRef.value) {
    refundRequestRef.value = createOrderOperationKey('ref')
  }
  if (!refundIdempotencyKey.value) {
    refundIdempotencyKey.value = createOrderOperationKey('refund')
  }
  refundConfirmOpen.value = true
}

function cancelRefundConfirm(): void {
  refundConfirmOpen.value = false
  // Keep user inputs and draft ref intact so they can adjust or re-confirm safely.
}

async function handleConfirmRefund(): Promise<void> {
  actionError.value = ''
  actionErrorStatus.value = null
  actionNotice.value = ''
  if (isForbidden.value || !props.canManageReturns || busyOperation.value) return

  const validated = validateRefundDraft()
  if (!validated) {
    refundConfirmOpen.value = false
    return
  }

  if (!isValidUuid(props.orderId)) {
    refundError.value = 'Идентификатор заказа должен быть валидным UUID.'
    return
  }

  if (!refundRequestRef.value) {
    refundRequestRef.value = createOrderOperationKey('ref')
  }
  if (!refundIdempotencyKey.value) {
    refundIdempotencyKey.value = createOrderOperationKey('refund')
  }

  if (!isOrdersApiConfigured()) {
    refundError.value = 'Сервис возвратов не подключён (режим макета). Введённые данные сохранены.'
    return
  }

  const gen = scopeGeneration
  const currentOrderId = props.orderId
  const reqRef = refundRequestRef.value
  const idemKey = refundIdempotencyKey.value
  const signal = nextAbortSignal()
  busyOperation.value = true

  try {
    const result = await requestOrderReturn(
      session,
      currentOrderId,
      {
        returnRequestRef: reqRef,
        lines: validated.lines,
        ...(validated.refundAmountMinorInt !== undefined
          ? {
              refundAmountMinor: validated.refundAmountMinorInt,
              currency: validated.currency,
            }
          : {}),
        ...(props.paymentId && isValidUuid(props.paymentId) ? { paymentId: props.paymentId } : {}),
      },
      idemKey,
      signal,
    )
    if (gen !== scopeGeneration || currentOrderId !== props.orderId) return

    const newEntry: PaymentTimelineEntry = {
      operationId: result.refund?.operationId ?? result.return?.operationId ?? idemKey,
      returnId: result.return?.returnId ?? undefined,
      returnRequestRef: reqRef,
      kind: result.refund ? 'refund' : 'return',
      status: result.refund?.refundStatus ?? result.return?.status ?? 'requested',
      amountMinor: result.refund?.amountMinor ?? validated.refundAmountMinorInt,
      currency: result.refund?.currency ?? validated.currency,
      reference: result.refund?.refundReference ?? result.refund?.externalRefundId ?? undefined,
      occurredAt: new Date().toISOString(),
      idempotencyKey: idemKey,
      note: refundReason.value.trim(),
    }
    upsertTimelineEntry(newEntry)

    // Reduce remaining returnable quantities locally to reflect the accepted request
    const baseLines = localReturnableLines.value ?? props.returnableLines
    localReturnableLines.value = baseLines.map((line) => {
      const requested = validated.lines.find((l) => l.orderLineId === line.orderLineId)
      if (!requested) return { ...line }
      return {
        ...line,
        remainingReturnableQuantity: clampReturnableQty(line.remainingReturnableQuantity - requested.quantity),
      }
    })

    if (result.return?.returnId) {
      const nextReturns = [...(localReturns.value ?? props.returns)]
      if (!nextReturns.some((r) => r.returnId === result.return.returnId)) {
        nextReturns.unshift({
          returnId: result.return.returnId,
          orderId: currentOrderId,
          returnRequestRef: reqRef,
          status: result.return.status ?? 'requested',
          reason: refundReason.value.trim(),
          lines: validated.lines,
        })
        localReturns.value = nextReturns
      }
    }

    if (result.goodsStatus) localGoodsStatus.value = result.goodsStatus
    if (result.moneyStatus && result.moneyStatus !== 'unchanged') localMoneyStatus.value = result.moneyStatus
    if (result.stockStatus) localStockStatus.value = result.stockStatus

    // Reset draft and keys only after accepted response so the next distinct return gets fresh IDs.
    refundConfirmOpen.value = false
    refundQuantities.value = {}
    refundReason.value = ''
    refundAmountInput.value = ''
    refundRequestRef.value = ''
    refundIdempotencyKey.value = ''
    refundError.value = ''

    actionNotice.value = result.return?.replayed
      ? 'Возврат уже был зарегистрирован ранее (повторный запрос идемпотентен).'
      : `Запрос на возврат оформлен (${newEntry.operationId}).`
    emit('return-requested', {
      orderId: currentOrderId,
      entry: newEntry,
      returnId: result.return?.returnId,
      goodsStatus: result.goodsStatus,
      moneyStatus: result.moneyStatus,
      stockStatus: result.stockStatus,
    })
  } catch (err) {
    if (isAbortError(err, signal) || gen !== scopeGeneration || currentOrderId !== props.orderId) return
    const status = err && typeof err === 'object' && 'status' in err ? Number((err as { status: unknown }).status) : null
    if (status === 403) {
      applyForbiddenFailClosed(err instanceof Error ? err.message : undefined)
      return
    }
    actionErrorStatus.value = status
    // Keep confirmation open / input and idempotency keys preserved so user can fix or retry safely.
    refundError.value = isOrdersApiUnavailableError(err)
      ? 'Сервис возвратов недоступен или потерян ответ. Ввод, returnRequestRef и Idempotency-Key сохранены для безопасного повтора.'
      : err instanceof Error
        ? err.message
        : 'Не удалось оформить возврат. Введённые данные сохранены.'
  } finally {
    if (gen === scopeGeneration) {
      busyOperation.value = false
    }
  }
}

function openReceiveReturn(returnId: string): void {
  receiveError.value = ''
  receiveTargetReturnId.value = returnId
  receivePlacement.value = 'inspection'
  if (!receiveIdempotencyKey.value) {
    receiveIdempotencyKey.value = createOrderOperationKey('receive')
  }
}

function cancelReceiveReturn(): void {
  receiveTargetReturnId.value = null
  receiveError.value = ''
}

async function handleConfirmReceive(ret: OrderReturnSummary): Promise<void> {
  receiveError.value = ''
  if (isForbidden.value || !props.canManageReturns || busyOperation.value) return
  if (!ret.returnRequestRef) {
    receiveError.value = 'Отсутствует returnRequestRef для безопасной приёмки возврата.'
    return
  }
  if (!ret.lines || ret.lines.length === 0) {
    receiveError.value = 'В возврате отсутствуют позиции для приёмки.'
    return
  }
  if (!isOrdersApiConfigured()) {
    receiveError.value = 'Сервис приёмки возвратов не подключён (режим макета).'
    return
  }

  const gen = scopeGeneration
  const currentOrderId = props.orderId
  const idemKey = receiveIdempotencyKey.value || createOrderOperationKey('receive')
  receiveIdempotencyKey.value = idemKey
  const signal = nextAbortSignal()
  busyOperation.value = true

  try {
    const result = await receiveOrderReturn(
      session,
      currentOrderId,
      ret.returnId,
      {
        returnRequestRef: ret.returnRequestRef,
        lines: ret.lines.map((l) => ({
          orderLineId: l.orderLineId,
          quantity: l.quantity,
          restock: receivePlacement.value === 'restock',
          reason: l.reason,
        })),
      },
      idemKey,
      signal,
    )
    if (gen !== scopeGeneration || currentOrderId !== props.orderId) return

    const placement = result.placement ?? receivePlacement.value
    const nextReturns = (localReturns.value ?? props.returns).map((item) =>
      item.returnId === ret.returnId ? { ...item, status: 'received', disposition: placement } : item,
    )
    localReturns.value = nextReturns
    if (result.goodsStatus) localGoodsStatus.value = result.goodsStatus
    if (result.stockStatus) localStockStatus.value = result.stockStatus
    receiveTargetReturnId.value = null
    receiveIdempotencyKey.value = ''
    actionNotice.value = `Возврат ${ret.returnId} принят (${placement === 'restock' ? 'на склад' : 'на проверку'}).`
    emit('return-received', {
      orderId: currentOrderId,
      returnId: ret.returnId,
      placement,
      goodsStatus: result.goodsStatus,
      stockStatus: result.stockStatus,
    })
  } catch (err) {
    if (isAbortError(err, signal) || gen !== scopeGeneration || currentOrderId !== props.orderId) return
    const status = err && typeof err === 'object' && 'status' in err ? Number((err as { status: unknown }).status) : null
    if (status === 403) {
      applyForbiddenFailClosed(err instanceof Error ? err.message : undefined)
      return
    }
    receiveError.value = err instanceof Error ? err.message : 'Не удалось принять возврат.'
  } finally {
    if (gen === scopeGeneration) {
      busyOperation.value = false
    }
  }
}

watch(scopeKey, () => {
  resetLocalState()
})

watch(() => props.orderId, () => {
  resetLocalState()
  seedDefaultPaymentAmount()
})

watch(() => props.currency, (next) => {
  if (!refundAmountInput.value.trim()) {
    refundCurrency.value = normalizeCurrencyCode(next, 'RUB')
  }
})

function onKeyDown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    emit('close')
  }
}

seedDefaultPaymentAmount()

onMounted(() => {
  seedDefaultPaymentAmount()
  window.addEventListener('keydown', onKeyDown)
})

onUnmounted(() => {
  activeAbort?.abort()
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
    <header class="payment-timeline__header">
      <div class="payment-timeline__title">
        <h4>Оплата и возвраты заказа {{ props.orderNumber || props.orderId }}</h4>
        <span v-if="hasKnownOrderTotal" class="payment-timeline__total" data-testid="timeline-order-total">
          Итого: {{ formatMoney(props.totalMinor) }}
        </span>
      </div>
      <button type="button" data-testid="payment-timeline-close" @click="emit('close')">
        Закрыть
      </button>
    </header>

    <div
      v-if="isForbidden"
      role="alert"
      class="payment-timeline__banner payment-timeline__banner--error"
      data-testid="payment-timeline-forbidden"
    >
      <strong>Доступ запрещён (403)</strong>
      <p>{{ actionError || 'У вашей роли нет прав на просмотр или изменение оплат и возвратов этого заказа.' }}</p>
    </div>

    <template v-else>
      <div class="status-grid" data-testid="separate-statuses">
        <span data-testid="goods-status" :data-status="effectiveGoodsStatus">
          Товар: {{ formatOrderStatusLabel('goods', effectiveGoodsStatus) }} ({{ effectiveGoodsStatus }})
        </span>
        <span data-testid="money-status" :data-status="effectiveMoneyStatus">
          Деньги: {{ formatOrderStatusLabel('money', effectiveMoneyStatus) }} ({{ effectiveMoneyStatus }})
        </span>
        <span data-testid="stock-status" :data-status="effectiveStockStatus">
          Склад: {{ formatOrderStatusLabel('stock', effectiveStockStatus) }} ({{ effectiveStockStatus }})
        </span>
      </div>

      <div class="payment-timeline__balances" data-testid="payment-balances">
        <span>Оплачено: <strong>{{ formatMoney(paidTotalMinor) }}</strong></span>
        <span v-if="remainingPayableMinor !== null">
          К оплате: <strong>{{ formatMoney(remainingPayableMinor) }}</strong>
        </span>
        <span>Возвращено: <strong>{{ formatMoney(refundedTotalMinor) }}</strong></span>
        <span>
          Доступно к возврату: <strong data-testid="remaining-refundable-minor">{{ formatMoney(remainingRefundableMinor) }}</strong>
        </span>
      </div>

      <p
        v-if="awaitingConfirmation"
        class="payment-timeline__banner payment-timeline__banner--warning"
        data-testid="awaiting-confirmation"
      >
        Ожидается серверное подтверждение платежа. Не создавайте повторную оплату до завершения сверки.
      </p>

      <div
        v-if="hasUncertainOperation"
        role="alert"
        class="payment-timeline__banner payment-timeline__banner--uncertain"
        data-testid="uncertain-banner"
      >
        <strong>Неизвестный исход операции</strong>
        <p>
          Ответ от платёжного сервиса не подтверждён. Новые попытки оплаты или выплаты заблокированы —
          сверьте существующую операцию по её идентификатору.
        </p>
      </div>

      <p v-if="actionNotice" role="status" class="payment-timeline__banner payment-timeline__banner--info" data-testid="timeline-notice">
        {{ actionNotice }}
      </p>
      <p v-if="actionError" role="alert" class="payment-timeline__banner payment-timeline__banner--error" data-testid="timeline-error" :data-status="actionErrorStatus ?? undefined">
        {{ actionError }}
      </p>

      <div class="payment-timeline__tabs" role="tablist" aria-label="Разделы заказа">
        <button
          type="button"
          role="tab"
          :aria-selected="activeTab === 'operations'"
          data-testid="tab-operations"
          @click="activeTab = 'operations'"
        >
          Операции ({{ effectiveEntries.length }})
        </button>
        <button
          type="button"
          role="tab"
          :aria-selected="activeTab === 'lines'"
          data-testid="tab-lines"
          @click="activeTab = 'lines'"
        >
          Состав и возврат ({{ effectiveReturnableLines.length }})
        </button>
      </div>

      <section
        v-show="activeTab === 'lines' || effectiveReturnableLines.length > 0"
        class="payment-timeline__section"
        :class="{ 'is-mobile-hidden': activeTab !== 'lines' }"
        data-testid="returnable-lines"
      >
        <h5>Доступный остаток к возврату</h5>
        <p v-if="effectiveReturnableLines.length === 0" class="payment-timeline__muted">
          Нет отгруженных позиций для возврата.
        </p>
        <ul v-else class="payment-timeline__list">
          <li
            v-for="line in effectiveReturnableLines"
            :key="line.orderLineId"
            :data-testid="`returnable-line-${line.orderLineId}`"
          >
            <div class="payment-timeline__line-info">
              <strong>{{ line.title }}</strong>
              <span v-if="line.sku" class="payment-timeline__muted">{{ line.sku }}</span>
            </div>
            <div class="payment-timeline__line-meta">
              <span>Отгружено: {{ line.shippedQuantity }}</span>
              <span>Доступно к возврату: {{ line.remainingReturnableQuantity }}</span>
            </div>
            <label v-if="props.canManageReturns && line.remainingReturnableQuantity > 0" class="payment-timeline__inline-field">
              <span>К возврату</span>
              <input
                v-model="refundQuantities[line.orderLineId]"
                type="text"
                inputmode="numeric"
                :maxlength="8"
                placeholder="0"
                :disabled="busyOperation || hasUncertainRefund"
                :data-testid="`refund-qty-${line.orderLineId}`"
                @input="refundConfirmOpen = false"
              >
            </label>
          </li>
        </ul>

        <form
          v-if="props.canManageReturns && canPrepareRefund"
          class="payment-timeline__form"
          data-testid="refund-form"
          @submit.prevent="handlePrepareRefund"
        >
          <h6>Оформление возврата</h6>
          <div class="payment-timeline__form-row">
            <label>
              <span>Сумма возврата ({{ refundCurrency }})</span>
              <input
                v-model="refundAmountInput"
                type="text"
                inputmode="decimal"
                placeholder="0.00"
                :disabled="busyOperation"
                data-testid="refund-amount-input"
                @input="refundConfirmOpen = false"
              >
            </label>
            <label>
              <span>Валюта</span>
              <input
                v-model="refundCurrency"
                type="text"
                maxlength="3"
                :disabled="busyOperation"
                data-testid="refund-currency-input"
                @input="refundConfirmOpen = false"
              >
            </label>
          </div>
          <label>
            <span>Причина возврата</span>
            <input
              v-model="refundReason"
              type="text"
              maxlength="240"
              placeholder="Например, повреждение упаковки или отказ покупателя"
              :disabled="busyOperation"
              data-testid="refund-reason-input"
              @input="refundConfirmOpen = false"
            >
          </label>
          <p v-if="!apiConfigured" class="payment-timeline__muted">
            Режим макета: серверный возврат отключён.
          </p>
          <p v-if="refundError" role="alert" class="payment-timeline__field-error" data-testid="refund-error">
            {{ refundError }}
          </p>
          <div v-if="!refundConfirmOpen" class="payment-timeline__actions">
            <button type="submit" :disabled="busyOperation" data-testid="refund-prepare-btn">
              Подготовить возврат
            </button>
          </div>

          <div
            v-else
            class="payment-timeline__confirm"
            role="region"
            aria-label="Подтверждение возврата"
            data-testid="refund-confirm-panel"
          >
            <strong>Подтвердите возврат</strong>
            <ul>
              <li v-for="item in selectedRefundLines" :key="item.orderLineId">
                {{ item.title }} — {{ item.quantity }} шт.
              </li>
            </ul>
            <p v-if="parsedRefundAmountMinor">
              Сумма к возврату: <strong>{{ formatMoney(parsedRefundAmountMinor, refundCurrency) }}</strong> ({{ normalizeCurrencyCode(refundCurrency, effectiveCurrency) }})
            </p>
            <p v-else>Только товарный возврат без денежной выплаты.</p>
            <p>Причина: {{ refundReason.trim() }}</p>
            <p class="payment-timeline__muted">
              Код запроса: <code data-testid="refund-request-ref">{{ refundRequestRef }}</code>
            </p>
            <div class="payment-timeline__actions">
              <button
                type="button"
                :disabled="busyOperation"
                data-testid="refund-confirm-btn"
                @click="handleConfirmRefund"
              >
                {{ busyOperation ? 'Отправка...' : 'Подтвердить возврат' }}
              </button>
              <button
                type="button"
                :disabled="busyOperation"
                data-testid="refund-cancel-btn"
                @click="cancelRefundConfirm"
              >
                Изменить
              </button>
            </div>
          </div>
        </form>

        <div v-if="openReturnsForReceipt.length > 0 && props.canManageReturns" class="payment-timeline__section" data-testid="open-returns-list">
          <h6>Открытые возвраты к приёмке</h6>
          <ul class="payment-timeline__list">
            <li v-for="ret in openReturnsForReceipt" :key="ret.returnId">
              <span>{{ ret.returnId }} — {{ ret.reason || 'Без причины' }}</span>
              <button
                v-if="receiveTargetReturnId !== ret.returnId"
                type="button"
                :disabled="busyOperation"
                :data-testid="`receive-open-${ret.returnId}`"
                @click="openReceiveReturn(ret.returnId)"
              >
                Принять возврат
              </button>
              <div v-else class="payment-timeline__confirm" data-testid="receive-confirm-panel">
                <label>
                  <span>Размещение</span>
                  <select v-model="receivePlacement" data-testid="receive-placement-select">
                    <option value="inspection">На проверку</option>
                    <option value="restock">Вернуть на склад</option>
                  </select>
                </label>
                <p v-if="receiveError" role="alert" class="payment-timeline__field-error">{{ receiveError }}</p>
                <div class="payment-timeline__actions">
                  <button
                    type="button"
                    :disabled="busyOperation"
                    :data-testid="`receive-confirm-${ret.returnId}`"
                    @click="handleConfirmReceive(ret)"
                  >
                    Подтвердить приёмку
                  </button>
                  <button type="button" :disabled="busyOperation" @click="cancelReceiveReturn">
                    Отмена
                  </button>
                </div>
              </div>
            </li>
          </ul>
        </div>
      </section>

      <section
        class="payment-timeline__section"
        :class="{ 'is-mobile-hidden': activeTab !== 'operations' }"
        data-testid="timeline-entries"
      >
        <h5>История операций</h5>
        <p v-if="effectiveEntries.length === 0" class="payment-timeline__muted">Операций пока нет.</p>
        <ul v-else class="payment-timeline__list">
          <li
            v-for="entry in effectiveEntries"
            :key="entry.operationId"
            :data-testid="`timeline-entry-${entry.operationId}`"
            :class="{ 'is-uncertain': isUncertainStatus(entry.status) }"
          >
            <div class="payment-timeline__entry-head">
              <strong>{{ formatOrderStatusLabel('entry_kind', entry.kind) }}</strong>
              <span
                class="payment-timeline__status-pill"
                :data-status="entry.status"
                :data-testid="isUncertainStatus(entry.status) ? 'entry-uncertain-badge' : undefined"
              >
                {{ formatOrderStatusLabel('entry_status', entry.status) }}
              </span>
              <span v-if="entry.amountMinor !== undefined && entry.currency" class="payment-timeline__amount">
                {{ formatMoney(entry.amountMinor, entry.currency) }}
              </span>
            </div>
            <div class="payment-timeline__entry-meta">
              <span class="payment-timeline__muted">Операция: <code>{{ entry.operationId }}</code></span>
              <span v-if="entry.reference" class="payment-timeline__muted">Ссылка: {{ entry.reference }}</span>
              <time :datetime="entry.occurredAt">{{ entry.occurredAt }}</time>
            </div>
            <p v-if="entry.note" class="payment-timeline__note">{{ entry.note }}</p>
            <div v-if="canReconcileEntry(entry)" class="payment-timeline__actions">
              <button
                type="button"
                :disabled="busyOperation"
                :data-testid="`reconcile-entry-${entry.operationId}`"
                @click="handleReconcileEntry(entry)"
              >
                {{ reconcilingOperationId === entry.operationId ? 'Сверка...' : 'Сверить статус' }}
              </button>
            </div>
          </li>
        </ul>

        <form
          v-if="props.canManagePayments"
          class="payment-timeline__form"
          data-testid="payment-form"
          @submit.prevent="handleStartPayment"
        >
          <h6>Оплата заказа</h6>
          <p v-if="hasUncertainPayment" class="payment-timeline__field-error" data-testid="payment-blocked-uncertain">
            Повторная оплата заблокирована: дождитесь или выполните сверку операции с неизвестным исходом.
          </p>
          <div class="payment-timeline__form-row">
            <label>
              <span>Сумма ({{ effectiveCurrency }})</span>
              <input
                v-model="paymentAmountInput"
                type="text"
                inputmode="decimal"
                placeholder="0.00"
                :disabled="busyOperation || hasUncertainPayment"
                data-testid="payment-amount-input"
              >
            </label>
            <label>
              <span>Способ оплаты</span>
              <select
                v-model="paymentMethod"
                :disabled="busyOperation || hasUncertainPayment"
                data-testid="payment-method-select"
              >
                <option v-for="m in ORDER_PAYMENT_METHODS" :key="m.code" :value="m.code">
                  {{ m.label }}
                </option>
              </select>
            </label>
          </div>
          <p v-if="paymentIdempotencyKey" class="payment-timeline__muted" data-testid="payment-idempotency-key">
            Ключ повтора (Idempotency-Key): <code>{{ paymentIdempotencyKey }}</code>
          </p>
          <p v-else-if="lastPaymentKeyUsed" class="payment-timeline__muted">
            Последний ключ: <code>{{ lastPaymentKeyUsed }}</code>
          </p>
          <p v-if="paymentError" role="alert" class="payment-timeline__field-error" data-testid="payment-error">
            {{ paymentError }}
          </p>
          <div class="payment-timeline__actions">
            <button
              type="submit"
              :disabled="!canStartPayment"
              data-testid="payment-submit-btn"
            >
              {{ paymentIdempotencyKey ? 'Повторить оплату (без дубля)' : 'Инициировать оплату' }}
            </button>
          </div>
        </form>
      </section>
    </template>
  </aside>
</template>

<style scoped>
.payment-timeline {
  display: grid;
  gap: 0.75rem;
  padding: 1rem;
  border: 1px solid var(--fx-border, #d8dee4);
  border-radius: 0.75rem;
  background: var(--fx-surface, #fff);
  color: var(--fx-text, #1f2328);
}

.payment-timeline__header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 0.75rem;
}

.payment-timeline__title h4 {
  margin: 0;
  font-size: 1rem;
}

.payment-timeline__total {
  font-weight: 600;
  font-size: 0.9rem;
}

.status-grid {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.status-grid span {
  padding: 0.25rem 0.6rem;
  border-radius: 0.4rem;
  background: var(--fx-surface-muted, #f3f5f8);
  font-size: 0.85rem;
}

.payment-timeline__balances {
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
  font-size: 0.85rem;
}

.payment-timeline__banner {
  margin: 0;
  padding: 0.6rem 0.75rem;
  border-radius: 0.5rem;
  font-size: 0.85rem;
}

.payment-timeline__banner p {
  margin: 0.25rem 0 0;
}

.payment-timeline__banner--warning,
.payment-timeline__banner--uncertain {
  background: #fff4d6;
  color: #6b4500;
  border: 1px solid #f0c36d;
}

.payment-timeline__banner--error {
  background: #fdecec;
  color: #8a1f1f;
  border: 1px solid #f1b7b7;
}

.payment-timeline__banner--info {
  background: #eef6ff;
  color: #164e8c;
  border: 1px solid #b8d7ff;
}

.payment-timeline__tabs {
  display: none;
  gap: 0.5rem;
}

.payment-timeline__section {
  display: grid;
  gap: 0.5rem;
}

.payment-timeline__section h5,
.payment-timeline__section h6 {
  margin: 0.25rem 0;
}

.payment-timeline__list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 0.5rem;
}

.payment-timeline__list li {
  display: grid;
  gap: 0.35rem;
  padding: 0.6rem 0.75rem;
  border: 1px solid var(--fx-border, #e5e9f0);
  border-radius: 0.5rem;
}

.payment-timeline__list li.is-uncertain {
  border-color: #e6a82e;
  background: #fffaf0;
}

.payment-timeline__entry-head,
.payment-timeline__entry-meta,
.payment-timeline__line-meta,
.payment-timeline__form-row,
.payment-timeline__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
}

.payment-timeline__status-pill {
  padding: 0.15rem 0.45rem;
  border-radius: 999px;
  background: #eef1f5;
  font-size: 0.8rem;
}

.payment-timeline__form {
  display: grid;
  gap: 0.5rem;
  padding: 0.75rem;
  border: 1px dashed var(--fx-border, #cbd2d9);
  border-radius: 0.5rem;
}

.payment-timeline__form label,
.payment-timeline__inline-field {
  display: grid;
  gap: 0.2rem;
  font-size: 0.85rem;
}

.payment-timeline__confirm {
  display: grid;
  gap: 0.4rem;
  padding: 0.65rem 0.75rem;
  border: 1px solid #8ab4f8;
  border-radius: 0.5rem;
  background: #f4f8ff;
}

.payment-timeline__field-error {
  margin: 0;
  color: #a61d24;
  font-size: 0.85rem;
}

.payment-timeline__muted {
  margin: 0;
  color: var(--fx-text-muted, #5f6b7a);
  font-size: 0.8rem;
}

@media (max-width: 720px) {
  .payment-timeline__tabs {
    display: flex;
  }

  .payment-timeline__section.is-mobile-hidden {
    display: none;
  }
}
</style>
