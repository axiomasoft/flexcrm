import { ApiError } from '~/core/contracts/problem.contracts'
import type {
  BillingCycle,
  StorefrontCart,
  StorefrontCatalog,
  StorefrontOrder,
  StorefrontQuote,
} from '~/core/contracts/storefront.contracts'

export const BILLING_PERIODS: Readonly<Record<BillingCycle, string>> = {
  monthly: 'Месяц',
  quarterly: 'Квартал',
  annual: 'Год',
}

export const ORDER_STATUSES: Readonly<Record<StorefrontOrder['status'], string>> = {
  quoted: 'Сохранён',
  expired: 'Расчёт истёк',
  payment_pending: 'Ожидает оплаты',
}

export const MAX_CART_LINES = 100

const rubFormatter = new Intl.NumberFormat('ru-RU', {
  style: 'currency',
  currency: 'RUB',
  minimumFractionDigits: 0,
})

export function createDefaultCart(): StorefrontCart {
  return {
    billing_cycle: 'monthly',
    lines: [{ seats: 1 }],
  }
}

export function formatMoney(minor: number): string {
  return rubFormatter.format(minor / 100)
}

export function formatDateTime(value: string): string {
  const parsed = new Date(value)
  if (Number.isNaN(parsed.getTime())) return value
  return parsed.toLocaleString('ru-RU', { dateStyle: 'short', timeStyle: 'short' })
}

export function totalSeats(cart: Pick<StorefrontCart, 'lines'>): number {
  return cart.lines.reduce(
    (sum, line) => sum + (Number.isFinite(line.seats) && line.seats > 0 ? line.seats : 0),
    0,
  )
}

export interface StorefrontScopeInput {
  readonly identity: { readonly id: string } | null
  readonly activeAccountId: string | null
  readonly activeCompanyId: string | null
  readonly activeRoleId: string | null
  readonly sessionEpoch: number
  readonly contextEpoch: number
}

export function createScopeKey(session: StorefrontScopeInput): string {
  return JSON.stringify([
    session.identity?.id ?? null,
    session.activeAccountId ?? null,
    session.activeCompanyId ?? null,
    session.activeRoleId ?? null,
    session.sessionEpoch,
    session.contextEpoch,
  ])
}

export function validateCart(
  cart: StorefrontCart,
  catalog: StorefrontCatalog | undefined,
): string | null {
  if (!Array.isArray(cart.lines) || cart.lines.length < 1) {
    return 'Добавьте хотя бы одну CRM.'
  }
  if (cart.lines.length > MAX_CART_LINES) {
    return `Можно добавить не более ${MAX_CART_LINES} CRM в одном заказе.`
  }
  const minQty = catalog?.min_qty ?? 1
  const maxQty = catalog?.max_qty ?? null
  const step = catalog?.unit_step ?? 1

  for (let i = 0; i < cart.lines.length; i++) {
    const seats = cart.lines[i]?.seats
    if (typeof seats !== 'number' || !Number.isSafeInteger(seats)) {
      return `Укажите целое число мест для CRM ${i + 1}.`
    }
    if (seats < minQty) {
      return `Минимум ${minQty} мест для CRM ${i + 1}.`
    }
    if (maxQty !== null && seats > maxQty) {
      return `Максимум ${maxQty} мест для CRM ${i + 1}.`
    }
    if (step > 1 && (seats - minQty) % step !== 0) {
      return `Количество мест для CRM ${i + 1} должно идти с шагом ${step}.`
    }
  }
  return null
}

export function quoteMatchesCart(
  quote: StorefrontQuote | undefined,
  cart: StorefrontCart,
  catalog: StorefrontCatalog | undefined,
): boolean {
  if (!quote || !catalog) return false
  if (quote.billing_cycle !== cart.billing_cycle) return false
  if (quote.manifest_sha256 !== catalog.manifest_sha256) return false
  if (quote.lines.length !== cart.lines.length) return false
  return quote.lines.every((line, index) => line.seats === cart.lines[index]?.seats)
}

export function isOrderExpired(order: StorefrontOrder, nowMs = Date.now()): boolean {
  if (order.status === 'expired') return true
  if (order.status !== 'quoted') return false
  const expiresAt = Date.parse(order.expires_at)
  return Number.isFinite(expiresAt) && expiresAt <= nowMs
}

export type OrderStatusTagType = 'info' | 'warning' | 'success' | 'error'

export function getOrderStatusMeta(
  order: StorefrontOrder,
  nowMs = Date.now(),
): { label: string; type: OrderStatusTagType; expired: boolean } {
  if (isOrderExpired(order, nowMs)) {
    return { label: ORDER_STATUSES.expired, type: 'warning', expired: true }
  }
  if (order.status === 'payment_pending') {
    return { label: ORDER_STATUSES.payment_pending, type: 'info', expired: false }
  }
  return { label: ORDER_STATUSES.quoted, type: 'success', expired: false }
}

export function getOrderPaymentState(
  order: StorefrontOrder,
  nowMs = Date.now(),
): { label: string; type: OrderStatusTagType } {
  if (isOrderExpired(order, nowMs)) {
    return { label: 'Расчёт истёк — нужен новый расчёт', type: 'warning' }
  }
  if (order.status === 'payment_pending') {
    return { label: 'Ожидает подтверждения оплаты', type: 'info' }
  }
  if (!order.quote.payment_enabled) {
    return { label: 'Онлайн-оплата недоступна', type: 'info' }
  }
  return { label: 'Готов к оплате', type: 'success' }
}

export type StorefrontErrorContext = 'catalog' | 'quote' | 'order' | 'history' | 'payment'

export interface StorefrontErrorDescription {
  readonly message: string
  readonly status: number | null
  readonly needsAuth: boolean
  readonly canRetrySameKey: boolean
  readonly suggestRefreshQuote: boolean
}

function isNetworkFailure(error: unknown): boolean {
  if (error instanceof TypeError) return true
  if (error instanceof Error) {
    return /network|failed to fetch|offline|timeout|connection|load failed/i.test(error.message)
  }
  return false
}

export function describeStorefrontError(
  error: unknown,
  fallback: string,
  context: StorefrontErrorContext = 'quote',
): StorefrontErrorDescription {
  if (error instanceof ApiError) {
    if (error.status === 401) {
      return {
        message: 'Сессия истекла. Войдите снова, чтобы продолжить.',
        status: 401,
        needsAuth: true,
        canRetrySameKey: false,
        suggestRefreshQuote: false,
      }
    }
    if (error.status === 403) {
      const message =
        error.errorCode === 'billing.verified_owner_required'
          ? 'Подтвердите адрес почты для доступа к заказам.'
          : 'Недостаточно прав для работы с заказами компании.'
      return {
        message,
        status: 403,
        needsAuth: false,
        canRetrySameKey: context === 'order' || context === 'history',
        suggestRefreshQuote: false,
      }
    }
    if (error.status === 409) {
      return {
        message:
          context === 'order'
            ? 'Заказ с этим расчётом уже обрабатывается или условия изменились. Обновите расчёт и повторите.'
            : 'Условия расчёта изменились. Обновите расчёт и повторите.',
        status: 409,
        needsAuth: false,
        canRetrySameKey: context === 'order',
        suggestRefreshQuote: true,
      }
    }
    if (error.status === 422) {
      return {
        message: 'Проверьте количество мест и период оплаты.',
        status: 422,
        needsAuth: false,
        canRetrySameKey: false,
        suggestRefreshQuote: false,
      }
    }
    if (error.status === 429) {
      return {
        message: 'Слишком много запросов. Повторите через минуту.',
        status: 429,
        needsAuth: false,
        canRetrySameKey: true,
        suggestRefreshQuote: false,
      }
    }
    if (error.status === 501) {
      return {
        message: 'Онлайн-оплата пока недоступна. Заказ не изменён.',
        status: 501,
        needsAuth: false,
        canRetrySameKey: false,
        suggestRefreshQuote: false,
      }
    }
    if (error.status === 503) {
      return {
        message: 'Тариф временно недоступен. Повторите позже.',
        status: 503,
        needsAuth: false,
        canRetrySameKey: true,
        suggestRefreshQuote: false,
      }
    }
    return {
      message: fallback,
      status: error.status,
      needsAuth: false,
      canRetrySameKey: context === 'order',
      suggestRefreshQuote: false,
    }
  }

  if (isNetworkFailure(error)) {
    return {
      message: 'Нет соединения с сервером. Проверьте сеть и повторите попытку.',
      status: null,
      needsAuth: false,
      canRetrySameKey: true,
      suggestRefreshQuote: false,
    }
  }

  return {
    message: fallback,
    status: null,
    needsAuth: false,
    canRetrySameKey: context === 'order',
    suggestRefreshQuote: false,
  }
}
