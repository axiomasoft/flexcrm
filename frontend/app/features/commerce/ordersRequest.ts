import { getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'
import {
  buildSitesContextHeaders,
  combineSitesSignals,
  isSitesApiConfigured,
  isValidUuid,
} from '~/composables/requests/sitesRequest'
import { normalizeCurrencyCode } from './catalogMoney'

export interface OrderHttpError extends Error {
  status: number
  errorCode?: string
  problem?: Record<string, unknown>
  unavailable?: boolean
}

export interface StartOrderPaymentPayload {
  storeId: string
  amountMinor: number
  currency: string
  method: string
  deliveryMethod?: string
}

export interface StartOrderPaymentResponse {
  operationId: string
  orderId: string
  storeId: string
  paymentId: string
  attemptId: string
  paymentReference?: string | null
  externalPaymentId?: string | null
  method: string
  paymentStatus: string
  actionUrl?: string | null
  expiresAt?: string | null
  awaitingServerConfirmation: boolean
}

export interface ReconcileOrderPaymentResponse {
  operationId: string
  orderId: string
  attemptId: string
  paymentReference?: string | null
  externalPaymentId?: string | null
  actionUrl?: string | null
  expiresAt?: string | null
  amountMinor: number
  currency: string
  paymentStatus: string
  goodsStatus?: string
  stockStatus?: string
  awaitingServerConfirmation: boolean
}

export interface ReturnOrderLineRequest {
  orderLineId: string
  quantity: number
  reason: string
}

export interface RequestOrderReturnPayload {
  returnRequestRef: string
  lines: ReturnOrderLineRequest[]
  refundAmountMinor?: number
  currency?: string
  paymentId?: string
}

export interface RequestOrderReturnResponse {
  return: {
    operationId?: string
    returnId: string | null
    replayed?: boolean
    status?: string
  }
  refund: {
    operationId: string
    refundId: string | null
    refundReference?: string | null
    externalRefundId?: string | null
    amountMinor: number
    currency: string
    refundStatus: string
  } | null
  goodsStatus?: string
  moneyStatus?: string
  stockStatus?: string
}

export interface ReceiveOrderReturnLinePayload {
  orderLineId: string
  quantity: number
  restock: boolean
  reason?: string
}

export interface ReceiveOrderReturnResponse {
  operationId?: string
  returnId?: string
  placement?: string
  goodsStatus?: string
  stockStatus?: string
}

export interface OrderReturnSummary {
  returnId: string
  orderId: string
  returnRequestRef?: string
  status: string
  reason?: string
  disposition?: string | null
  lines?: Array<{ orderLineId: string; quantity: number; reason?: string }>
}

export interface ListOrderReturnsResponse {
  orderId: string
  returns: OrderReturnSummary[]
  remainingReturnableByLine?: Record<string, number>
  openRefundAmountMinor?: number
}

export const GOODS_STATUS_LABELS: Record<string, string> = {
  draft: 'Черновик',
  pending: 'Ожидает подтверждения',
  confirmed: 'Подтверждён',
  awaiting_fulfillment: 'Ожидает сборки',
  processing: 'В обработке',
  partially_shipped: 'Частично отгружен',
  shipped: 'Отгружен',
  delivered: 'Доставлен',
  return_requested: 'Запрошен возврат',
  returned: 'Возвращён',
  cancelled: 'Отменён',
  uncertain: 'Неизвестный исход',
  unknown: 'Неизвестный исход',
}

export const MONEY_STATUS_LABELS: Record<string, string> = {
  pending: 'Ожидает оплаты',
  requires_action: 'Ожидает действия',
  awaiting_confirmation: 'Ожидает подтверждения сервера',
  processing: 'Обрабатывается',
  partially_paid: 'Оплачен частично',
  paid: 'Оплачен',
  captured: 'Оплачен',
  refund_pending: 'Возврат в обработке',
  partially_refunded: 'Частично возвращён',
  refunded: 'Возвращён',
  failed: 'Ошибка оплаты',
  cancelled: 'Отменён',
  unchanged: 'Без изменений',
  uncertain: 'Неизвестный исход',
  unknown: 'Неизвестный исход',
  pending_reconciliation: 'Требуется сверка',
}

export const STOCK_STATUS_LABELS: Record<string, string> = {
  pending: 'Ожидает резерва',
  reserved: 'Зарезервирован',
  partially_released: 'Частично снят резерв',
  released: 'Резерв снят',
  awaiting_receipt: 'Ожидает приёмки',
  in_inspection: 'На проверке',
  restocked: 'Возвращён на склад',
  shipped: 'Списан (отгружен)',
  conflict: 'Конфликт остатка',
  uncertain: 'Неизвестный исход',
  unknown: 'Неизвестный исход',
}

export const ENTRY_KIND_LABELS: Record<string, string> = {
  payment: 'Оплата',
  refund: 'Возврат средств',
  return: 'Возврат товара',
}

export const ENTRY_STATUS_LABELS: Record<string, string> = {
  pending: 'В ожидании',
  requires_action: 'Требуется действие',
  awaiting_confirmation: 'Ожидает подтверждения',
  processing: 'Выполняется',
  captured: 'Подтверждена',
  paid: 'Оплачено',
  succeeded: 'Выполнена',
  completed: 'Завершена',
  requested: 'Запрошен',
  received: 'Принят',
  restocked: 'На складе',
  in_inspection: 'На проверке',
  failed: 'Ошибка',
  cancelled: 'Отменена',
  uncertain: 'Неизвестный исход — нужна сверка',
  unknown: 'Неизвестный исход — нужна сверка',
  timeout: 'Потерян ответ — нужна сверка',
  indeterminate: 'Неизвестный исход — нужна сверка',
  pending_reconciliation: 'Требуется сверка',
}

export const ORDER_PAYMENT_METHOD_LABELS: Record<string, string> = {
  card: 'Тестовая карта',
  test_card: 'Тестовая карта',
  bank_transfer: 'Безналичный расчёт',
}

export const ORDER_PAYMENT_METHODS: ReadonlyArray<{ code: string; label: string }> = [
  { code: 'card', label: 'Тестовая карта (имитатор)' },
  { code: 'bank_transfer', label: 'Безналичный расчёт по счёту' },
]

export function toOrderMinorBigInt(value: string | number | null | undefined): bigint | null {
  if (value === null || value === undefined || value === '') return null
  if (typeof value === 'number') {
    if (!Number.isSafeInteger(value)) return null
    return BigInt(value)
  }
  const trimmed = value.trim()
  if (!/^-?\d+$/.test(trimmed)) return null
  return BigInt(trimmed)
}

export function subtractMinorClamped(
  total: string | number | null | undefined,
  ...parts: Array<string | number | null | undefined>
): string {
  const base = toOrderMinorBigInt(total) ?? 0n
  let deducted = 0n
  for (const part of parts) {
    const parsed = toOrderMinorBigInt(part)
    if (parsed !== null && parsed > 0n) {
      deducted += parsed
    }
  }
  const result = base - deducted
  return (result > 0n ? result : 0n).toString()
}

export function clampReturnableQty(qty: number): number {
  if (!Number.isFinite(qty) || qty <= 0) return 0
  return Math.floor(qty)
}

export function toSafeMinorInt(value: bigint): number | null {
  if (value <= 0n || value > BigInt(Number.MAX_SAFE_INTEGER)) return null
  return Number(value)
}

export function createOrderOperationKey(prefix: 'pay' | 'refund' | 'receive' | 'ref' = 'pay'): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return prefix === 'ref' ? crypto.randomUUID().toLowerCase() : `${prefix}-${crypto.randomUUID().toLowerCase()}`
  }
  const random = Math.random().toString(16).slice(2, 14).padEnd(12, '0')
  const tail = Date.now().toString(16).slice(-12).padStart(12, '0')
  if (prefix === 'ref') {
    return `0193f1a0-0000-7000-8000-${random}`
  }
  return `${prefix}-${tail}-${random}`
}

export function isUncertainStatus(status?: string | null): boolean {
  const norm = (status ?? '').trim().toLowerCase()
  return (
    norm === 'uncertain' ||
    norm === 'unknown' ||
    norm === 'timeout' ||
    norm === 'indeterminate' ||
    norm === 'pending_reconciliation'
  )
}

export function isAwaitingPaymentStatus(status?: string | null): boolean {
  const norm = (status ?? '').trim().toLowerCase()
  return (
    norm === 'requires_action' ||
    norm === 'awaiting_confirmation' ||
    norm === 'pending' ||
    norm === 'processing'
  )
}

export function isTerminalPaymentStatus(status?: string | null): boolean {
  const norm = (status ?? '').trim().toLowerCase()
  return (
    norm === 'captured' ||
    norm === 'paid' ||
    norm === 'succeeded' ||
    norm === 'completed' ||
    norm === 'failed' ||
    norm === 'cancelled'
  )
}

export function formatOrderStatusLabel(
  kind: 'goods' | 'money' | 'stock' | 'entry_kind' | 'entry_status',
  status?: string | null,
): string {
  const raw = (status ?? '').trim()
  if (!raw) return '—'
  const norm = raw.toLowerCase()
  if (kind === 'goods') return GOODS_STATUS_LABELS[norm] ?? raw
  if (kind === 'money') return MONEY_STATUS_LABELS[norm] ?? raw
  if (kind === 'stock') return STOCK_STATUS_LABELS[norm] ?? raw
  if (kind === 'entry_kind') return ENTRY_KIND_LABELS[norm] ?? raw
  return ENTRY_STATUS_LABELS[norm] ?? raw
}

export function resolveSafeDealHref(
  dealId: string | null | undefined,
  canViewDeal?: boolean,
  orderId?: string | null,
): string | null {
  if (!canViewDeal) return null
  const trimmedDeal = (dealId ?? '').trim()
  if (!trimmedDeal) return null
  const params = new URLSearchParams()
  params.set('deal', trimmedDeal)
  const trimmedOrder = (orderId ?? '').trim()
  if (trimmedOrder) {
    params.set('order', trimmedOrder)
  }
  return `/sales?${params.toString()}`
}

export function isOrdersApiConfigured(): boolean {
  return isSitesApiConfigured()
}

export function createOrderHttpError(
  status: number,
  message: string,
  opts?: { errorCode?: string; problem?: Record<string, unknown>; unavailable?: boolean },
): OrderHttpError {
  return Object.assign(new Error(message), {
    status,
    errorCode: opts?.errorCode,
    problem: opts?.problem,
    unavailable: opts?.unavailable ?? false,
  })
}

export function isOrdersApiUnavailableError(err: unknown): boolean {
  if (!err || typeof err !== 'object') return false
  if ('unavailable' in err && (err as { unavailable?: unknown }).unavailable === true) return true
  const status = 'status' in err && typeof (err as { status?: unknown }).status === 'number'
    ? (err as { status: number }).status
    : null
  if (status === 501 || status === 502 || status === 503) return true
  return err instanceof TypeError
}

function buildOrderUrl(path: string, query?: Record<string, string | number | undefined>): string {
  const baseUrl = getRuntimeConfigSnapshot().apiBaseUrl.replace(/\/$/, '')
  const params = new URLSearchParams()
  if (query) {
    for (const [k, v] of Object.entries(query)) {
      if (v !== undefined && v !== '') params.set(k, String(v))
    }
  }
  const qs = params.toString()
  return `${baseUrl}${path}${qs ? `?${qs}` : ''}`
}

async function parseOrderProblem(
  res: Response,
  fallback: string,
): Promise<{ message: string; errorCode?: string; problem?: Record<string, unknown>; unavailable: boolean }> {
  let problem: Record<string, unknown> | undefined
  let errorCode: string | undefined
  try {
    const body = (await res.json()) as unknown
    if (body && typeof body === 'object' && !Array.isArray(body)) {
      problem = body as Record<string, unknown>
      if (typeof problem.error_code === 'string' && problem.error_code.trim()) {
        errorCode = problem.error_code.trim()
      }
      if (res.status !== 403) {
        if (typeof problem.detail === 'string' && problem.detail.trim()) {
          return {
            message: problem.detail.trim(),
            errorCode,
            problem,
            unavailable: res.status === 501 || res.status === 502 || res.status === 503,
          }
        }
        if (typeof problem.message === 'string' && problem.message.trim()) {
          return {
            message: problem.message.trim(),
            errorCode,
            problem,
            unavailable: res.status === 501 || res.status === 502 || res.status === 503,
          }
        }
      }
    }
  } catch {
    // Non-JSON error body
  }

  if (res.status === 401) {
    return { message: 'Сессия истекла. Выполните вход снова.', errorCode, problem, unavailable: false }
  }
  if (res.status === 403) {
    return {
      message: 'Доступ к заказам, оплатам и возвратам закрыт для текущей роли (403).',
      errorCode,
      problem,
      unavailable: false,
    }
  }
  if (res.status === 404) {
    return {
      message: 'Заказ или операция не найдены.',
      errorCode,
      problem,
      unavailable: false,
    }
  }
  if (res.status === 409) {
    return {
      message: 'Конфликт операции (409): состояние заказа изменилось или лимит возврата/оплаты превышен. Введённые данные сохранены.',
      errorCode,
      problem,
      unavailable: false,
    }
  }
  if (res.status === 422) {
    return {
      message: 'Проверьте корректность полей операции (422). Введённые данные сохранены.',
      errorCode,
      problem,
      unavailable: false,
    }
  }
  if (res.status === 501 || res.status === 502 || res.status === 503) {
    return {
      message: 'Сервис заказов и платежей временно недоступен. Введённые данные сохранены.',
      errorCode,
      problem,
      unavailable: true,
    }
  }
  return { message: fallback, errorCode, problem, unavailable: false }
}

export interface OrderApiFetchOptions {
  method?: 'GET' | 'POST'
  query?: Record<string, string | number | undefined>
  body?: unknown
  idempotencyKey?: string
  signal?: AbortSignal
  fallbackError: string
}

export async function ordersApiFetch<T>(
  session: ReturnType<typeof useSessionStore>,
  path: string,
  options: OrderApiFetchOptions,
): Promise<T> {
  if (!isOrdersApiConfigured()) {
    throw createOrderHttpError(
      503,
      'Сервис заказов не подключён: операции доступны только в режиме live API.',
      { errorCode: 'commerce_orders_api_disconnected', unavailable: true },
    )
  }

  const method = options.method ?? 'GET'
  const extraHeaders: Record<string, string> = {}
  if (options.body !== undefined) {
    extraHeaders['Content-Type'] = 'application/json'
  }
  if (options.idempotencyKey) {
    extraHeaders['Idempotency-Key'] = options.idempotencyKey
  }

  const res = await fetch(buildOrderUrl(path, options.query), {
    method,
    credentials: 'include',
    headers: buildSitesContextHeaders(session, extraHeaders),
    body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
    signal: combineSitesSignals(session, options.signal),
  })

  if (!res.ok) {
    const parsed = await parseOrderProblem(res, options.fallbackError)
    throw createOrderHttpError(res.status, parsed.message, {
      errorCode: parsed.errorCode,
      problem: parsed.problem,
      unavailable: parsed.unavailable,
    })
  }

  if (res.status === 204) return {} as T
  return (await res.json()) as T
}

export async function fetchOrdersList(
  session: ReturnType<typeof useSessionStore>,
  opts?: { status?: string; dealId?: string; limit?: number; signal?: AbortSignal },
): Promise<{ orders: Array<Record<string, unknown>>; nextCursor?: string | null }> {
  return ordersApiFetch(session, '/api/v1/commerce/orders', {
    method: 'GET',
    query: {
      status: opts?.status,
      dealId: opts?.dealId,
      limit: opts?.limit ?? 50,
    },
    signal: opts?.signal,
    fallbackError: 'Не удалось загрузить список заказов.',
  })
}

export async function startOrderPayment(
  session: ReturnType<typeof useSessionStore>,
  orderId: string,
  payload: StartOrderPaymentPayload,
  idempotencyKey: string,
  signal?: AbortSignal,
): Promise<StartOrderPaymentResponse> {
  if (!isValidUuid(orderId)) {
    throw createOrderHttpError(422, 'Некорректный идентификатор заказа (ожидается UUID).')
  }
  if (!isValidUuid(payload.storeId)) {
    throw createOrderHttpError(422, 'Некорректный идентификатор магазина (ожидается UUID).')
  }
  const currency = normalizeCurrencyCode(payload.currency, '')
  if (!/^[A-Z]{3}$/.test(currency)) {
    throw createOrderHttpError(422, 'Некорректный код валюты (ISO 4217).')
  }
  return ordersApiFetch<StartOrderPaymentResponse>(
    session,
    `/api/v1/commerce/orders/${encodeURIComponent(orderId.toLowerCase())}/payments`,
    {
      method: 'POST',
      body: {
        ...payload,
        storeId: payload.storeId.toLowerCase(),
        currency,
      },
      idempotencyKey,
      signal,
      fallbackError: 'Не удалось инициировать оплату заказа.',
    },
  )
}

export async function reconcileOrderPayment(
  session: ReturnType<typeof useSessionStore>,
  orderId: string,
  attemptId: string,
  signal?: AbortSignal,
): Promise<ReconcileOrderPaymentResponse> {
  if (!isValidUuid(orderId) || !isValidUuid(attemptId)) {
    throw createOrderHttpError(422, 'Некорректный идентификатор заказа или попытки оплаты (ожидается UUID).')
  }
  return ordersApiFetch<ReconcileOrderPaymentResponse>(
    session,
    `/api/v1/commerce/orders/${encodeURIComponent(orderId.toLowerCase())}/payments/${encodeURIComponent(attemptId.toLowerCase())}`,
    {
      method: 'GET',
      signal,
      fallbackError: 'Не удалось сверить статус платежа.',
    },
  )
}

export async function fetchOrderReturns(
  session: ReturnType<typeof useSessionStore>,
  orderId: string,
  signal?: AbortSignal,
): Promise<ListOrderReturnsResponse> {
  if (!isValidUuid(orderId)) {
    throw createOrderHttpError(422, 'Некорректный идентификатор заказа (ожидается UUID).')
  }
  return ordersApiFetch<ListOrderReturnsResponse>(
    session,
    `/api/v1/commerce/orders/${encodeURIComponent(orderId.toLowerCase())}/returns`,
    {
      method: 'GET',
      signal,
      fallbackError: 'Не удалось загрузить данные о возвратах заказа.',
    },
  )
}

export async function requestOrderReturn(
  session: ReturnType<typeof useSessionStore>,
  orderId: string,
  payload: RequestOrderReturnPayload,
  idempotencyKey: string,
  signal?: AbortSignal,
): Promise<RequestOrderReturnResponse> {
  if (!isValidUuid(orderId)) {
    throw createOrderHttpError(422, 'Некорректный идентификатор заказа (ожидается UUID).')
  }
  if (!isValidUuid(payload.returnRequestRef)) {
    throw createOrderHttpError(422, 'Некорректный идентификатор запроса возврата (returnRequestRef).')
  }
  return ordersApiFetch<RequestOrderReturnResponse>(
    session,
    `/api/v1/commerce/orders/${encodeURIComponent(orderId.toLowerCase())}/returns`,
    {
      method: 'POST',
      body: {
        ...payload,
        returnRequestRef: payload.returnRequestRef.toLowerCase(),
        currency: payload.currency ? normalizeCurrencyCode(payload.currency, '') : undefined,
        paymentId: payload.paymentId ? payload.paymentId.toLowerCase() : undefined,
      },
      idempotencyKey,
      signal,
      fallbackError: 'Не удалось оформить возврат заказа.',
    },
  )
}

export async function receiveOrderReturn(
  session: ReturnType<typeof useSessionStore>,
  orderId: string,
  returnId: string,
  payload: { returnRequestRef: string; lines: ReceiveOrderReturnLinePayload[] },
  idempotencyKey: string,
  signal?: AbortSignal,
): Promise<ReceiveOrderReturnResponse> {
  if (!isValidUuid(orderId) || !isValidUuid(returnId)) {
    throw createOrderHttpError(422, 'Некорректный идентификатор заказа или возврата (ожидается UUID).')
  }
  return ordersApiFetch<ReceiveOrderReturnResponse>(
    session,
    `/api/v1/commerce/orders/${encodeURIComponent(orderId.toLowerCase())}/returns/${encodeURIComponent(returnId.toLowerCase())}/receive`,
    {
      method: 'POST',
      body: payload,
      idempotencyKey,
      signal,
      fallbackError: 'Не удалось подтвердить приём возврата.',
    },
  )
}
