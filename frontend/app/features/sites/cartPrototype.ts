export const PROTOTYPE_CART_BANNER = 'Макет · демо-данные / без реальной оплаты'

export const ZERO_DECIMAL_CURRENCIES: ReadonlySet<string> = new Set([
  'BIF',
  'CLP',
  'DJF',
  'GNF',
  'ISK',
  'JPY',
  'KMF',
  'KRW',
  'PYG',
  'RWF',
  'UGX',
  'VND',
  'VUV',
  'XAF',
  'XOF',
  'XPF',
])

export type CartDeliveryOption = 'courier' | 'pickup'
export type CartPayerType = 'individual' | 'company'
export type CartPaymentMethod = 'demo_card' | 'demo_invoice'
export type CartCheckoutStep = 'cart' | 'contacts' | 'delivery' | 'payment'

export interface CartLineItem {
  productCode: string
  title: string
  qty: number
  unitPriceMinor: number | string
  availableQty: number
  variantCode?: string
  variantTitle?: string
  available?: boolean
  isDigital?: boolean
  sku?: string
}

export interface CartCouponDefinition {
  code: string
  label: string
  kind: 'percent' | 'fixed_minor'
  percent?: number
  amountMinor?: string
  expired: boolean
  description: string
}

export interface CartPickupPoint {
  ref: string
  title: string
  address: string
  hours: string
}

export interface CartPaymentOptionMeta {
  code: string
  label: string
  description: string
  enabled: boolean
  companyOnly?: boolean
  disabledReason?: string
}

export interface CartTotalsBreakdown {
  currency: string
  totalQty: number
  itemsSubtotalMinor: string
  discountMinor: string
  deliveryMinor: string
  totalMinor: string
  hasUnavailableLines: boolean
  hasStockIssues: boolean
  hasInvalidPrices: boolean
  hasPhysicalItems: boolean
  freeDeliveryApplied: boolean
}

export interface CartContactForm {
  payerType: CartPayerType
  fullName: string
  phone: string
  email: string
  companyName: string
  companyInn: string
}

export interface CartDeliveryForm {
  option: CartDeliveryOption
  address: string
  pickupPointRef: string
  comment: string
}

export interface CartValidationErrors {
  cart?: string
  fullName?: string
  phone?: string
  email?: string
  companyName?: string
  companyInn?: string
  address?: string
  pickupPointRef?: string
  paymentMethod?: string
  consent?: string
}

export interface CartMockReceipt {
  orderNumber: string
  operationId: string
  createdAtIso: string
  currency: string
  itemsSubtotalMinor: string
  discountMinor: string
  deliveryMinor: string
  totalMinor: string
  deliveryOption: CartDeliveryOption
  destinationRef: string
  destinationLabel: string
  paymentMethod: CartPaymentMethod
  payerType: CartPayerType
  recipientName: string
  recipientPhone: string
  recipientEmail: string
  lineCount: number
  totalQty: number
}

export const DEMO_FREE_DELIVERY_THRESHOLD_MINOR = 1000000n // 10 000,00
export const DEMO_COURIER_FEE_MINOR = 49000n // 490,00

export const DEMO_COUPONS: Readonly<Record<string, CartCouponDefinition>> = {
  DEMO10: {
    code: 'DEMO10',
    label: 'Скидка 10% (демо)',
    kind: 'percent',
    percent: 10,
    expired: false,
    description: 'Демо-скидка 10% на сумму товаров',
  },
  SAVE500: {
    code: 'SAVE500',
    label: 'Скидка 500 ₽ (демо)',
    kind: 'fixed_minor',
    amountMinor: '50000',
    expired: false,
    description: 'Фиксированная демо-скидка 500,00',
  },
  EXPIRED2025: {
    code: 'EXPIRED2025',
    label: 'Старая акция (истекла)',
    kind: 'percent',
    percent: 15,
    expired: true,
    description: 'Срок действия купона завершился 31.12.2025',
  },
}

export const DEMO_PICKUP_POINTS: readonly CartPickupPoint[] = [
  {
    ref: 'pickup:msk-tverskaya-12',
    title: 'ПВЗ «Центр · Тверская»',
    address: 'Москва, ул. Тверская, д. 12, стр. 1',
    hours: 'Ежедневно 10:00–21:00',
  },
  {
    ref: 'pickup:spb-nevsky-44',
    title: 'ПВЗ «Невский»',
    address: 'Санкт-Петербург, Невский пр., д. 44',
    hours: 'Пн–Сб 10:00–20:00',
  },
  {
    ref: 'pickup:ala-abay-15',
    title: 'ПВЗ «Абай»',
    address: 'Алматы, пр. Абая, д. 15',
    hours: 'Пн–Пт 09:30–19:30',
  },
]

export const CART_PAYMENT_OPTIONS: readonly CartPaymentOptionMeta[] = [
  {
    code: 'demo_card',
    label: 'Тестовая карта (имитация)',
    description: 'Имитация оплаты без списания и без перехода в банк',
    enabled: true,
  },
  {
    code: 'demo_invoice',
    label: 'Счёт для компании (имитация)',
    description: 'Доступно только при выборе плательщика «Компания»',
    enabled: true,
    companyOnly: true,
  },
  {
    code: 'online_card',
    label: 'Банковская карта онлайн',
    description: 'Платёжный шлюз не подключён',
    enabled: false,
    disabledReason: 'Отключено в макете: внешняя оплата запрещена',
  },
  {
    code: 'sbp',
    label: 'СБП',
    description: 'Перевод по СБП не подключён',
    enabled: false,
    disabledReason: 'Отключено в макете: внешняя оплата запрещена',
  },
]

export function createDemoCartLines(): CartLineItem[] {
  return [
    {
      productCode: 'SKU-LAPTOP-16',
      sku: 'FLEX-LT-16',
      title: 'Рабочий ноутбук FlexBook 14',
      variantCode: '16gb-512gb',
      variantTitle: '16 ГБ / 512 ГБ · Серебро',
      qty: 1,
      unitPriceMinor: '8999000',
      availableQty: 4,
      available: true,
    },
    {
      productCode: 'SKU-DOCK-USB',
      sku: 'FLEX-DK-01',
      title: 'Док-станция USB-C 8-в-1',
      variantCode: 'space-gray',
      variantTitle: 'Тёмно-серый',
      qty: 2,
      unitPriceMinor: '459050',
      availableQty: 6,
      available: true,
    },
  ]
}

export function normalizeCartCurrency(currency?: string | null, fallback = 'RUB'): string {
  const code = (currency ?? '').trim().toUpperCase()
  if (/^[A-Z]{3}$/.test(code)) return code
  const fb = fallback.trim().toUpperCase()
  return /^[A-Z]{3}$/.test(fb) ? fb : 'RUB'
}

export function resolveCartCurrencyScale(currency?: string | null): number {
  const code = normalizeCartCurrency(currency)
  return ZERO_DECIMAL_CURRENCIES.has(code) ? 0 : 2
}

/**
 * Strictly parses an integer minor-unit value into BigInt.
 * Rejects floating-point numbers, unsafe integers, and malformed strings.
 */
export function toCartMinorBigInt(value: string | number | bigint | null | undefined): bigint | null {
  if (value === null || value === undefined || value === '') return null
  if (typeof value === 'bigint') return value
  if (typeof value === 'number') {
    if (!Number.isSafeInteger(value)) return null
    return BigInt(value)
  }
  const trimmed = value.trim()
  if (!/^-?\d+$/.test(trimmed)) return null
  return BigInt(trimmed)
}

/**
 * Formats an exact minor-unit integer using BigInt only (never divides by 100 in float).
 */
export function formatCartMinor(
  value: string | number | bigint | null | undefined,
  currency?: string | null,
  fallbackCurrency = 'RUB',
): string {
  const parsed = toCartMinorBigInt(value)
  if (parsed === null) return '—'

  const cur = normalizeCartCurrency(currency, fallbackCurrency)
  const scale = resolveCartCurrencyScale(cur)
  const isNegative = parsed < 0n
  const absVal = isNegative ? -parsed : parsed

  const formatter = new Intl.NumberFormat('ru-RU', {
    style: 'currency',
    currency: cur,
    minimumFractionDigits: scale,
    maximumFractionDigits: scale,
  })

  if (scale === 0) {
    const signed = isNegative && absVal > 0n ? -absVal : absVal
    return formatter.format(signed)
  }

  const digits = absVal.toString().padStart(scale + 1, '0')
  const wholePart = digits.slice(0, -scale)
  const fracPart = digits.slice(-scale)
  const wholeBig = BigInt(wholePart)
  const isNonZero = wholeBig > 0n || /[1-9]/.test(fracPart)

  if (isNegative && isNonZero && wholeBig === 0n) {
    const rendered = formatter
      .formatToParts(0n)
      .map((part) => (part.type === 'fraction' ? fracPart : part.value))
      .join('')
    return `−${rendered}`
  }

  const signedWhole = isNegative && wholeBig > 0n ? -wholeBig : wholeBig
  return formatter
    .formatToParts(signedWhole)
    .map((part) => (part.type === 'fraction' ? fracPart : part.value))
    .join('')
}

export function isLineAvailable(line: CartLineItem): boolean {
  if (line.available === false) return false
  if (!Number.isSafeInteger(line.availableQty) || line.availableQty <= 0) return false
  return true
}

export function hasLineStockIssue(line: CartLineItem): boolean {
  if (!isLineAvailable(line)) return true
  if (!Number.isSafeInteger(line.qty) || line.qty < 1) return true
  return line.qty > line.availableQty
}

export function parsePositiveIntQty(raw: string | number): number | null {
  if (typeof raw === 'number') {
    if (!Number.isSafeInteger(raw) || raw < 1) return null
    return raw
  }
  const trimmed = raw.trim()
  if (!/^[1-9]\d*$/.test(trimmed)) return null
  const num = Number(trimmed)
  if (!Number.isSafeInteger(num) || num < 1) return null
  return num
}

export function computeLineSubtotalMinor(line: CartLineItem): bigint | null {
  const unit = toCartMinorBigInt(line.unitPriceMinor)
  if (unit === null || unit < 0n) return null
  if (!Number.isSafeInteger(line.qty) || line.qty < 1) return null
  return unit * BigInt(line.qty)
}

export function lookupCoupon(rawCode: string): {
  status: 'empty' | 'valid' | 'expired' | 'invalid'
  coupon: CartCouponDefinition | null
  message: string
} {
  const code = rawCode.trim().toUpperCase()
  if (!code) {
    return { status: 'empty', coupon: null, message: '' }
  }
  const found = DEMO_COUPONS[code]
  if (!found) {
    return {
      status: 'invalid',
      coupon: null,
      message: `Купон «${code}» не найден. Доступны демо-коды: DEMO10, SAVE500.`,
    }
  }
  if (found.expired) {
    return {
      status: 'expired',
      coupon: found,
      message: `Купон «${found.code}» истёк (${found.description}). Скидка не применена.`,
    }
  }
  return {
    status: 'valid',
    coupon: found,
    message: `Применён купон «${found.code}»: ${found.label}.`,
  }
}

export function computeCouponDiscountMinor(
  itemsSubtotalMinor: bigint,
  coupon: CartCouponDefinition | null,
  currency: string,
): bigint {
  if (!coupon || coupon.expired || itemsSubtotalMinor <= 0n) return 0n
  if (coupon.kind === 'percent') {
    const pct = BigInt(Math.max(0, Math.min(100, Math.trunc(coupon.percent ?? 0))))
    const raw = (itemsSubtotalMinor * pct) / 100n
    return raw > itemsSubtotalMinor ? itemsSubtotalMinor : raw
  }
  const scale = resolveCartCurrencyScale(currency)
  const rawFixed = toCartMinorBigInt(coupon.amountMinor ?? '0') ?? 0n
  // For zero-decimal currencies in demo data, treat coupon amount as whole units (divide by 100 only for fixed demo seed)
  const fixed = scale === 0 ? rawFixed / 100n : rawFixed
  if (fixed <= 0n) return 0n
  return fixed > itemsSubtotalMinor ? itemsSubtotalMinor : fixed
}

export function computeDeliveryFeeMinor(
  option: CartDeliveryOption,
  afterDiscountMinor: bigint,
  hasPhysicalItems: boolean,
  currency: string,
): { feeMinor: bigint; freeApplied: boolean } {
  if (!hasPhysicalItems || option === 'pickup') {
    return { feeMinor: 0n, freeApplied: false }
  }
  const scale = resolveCartCurrencyScale(currency)
  const threshold = scale === 0 ? DEMO_FREE_DELIVERY_THRESHOLD_MINOR / 100n : DEMO_FREE_DELIVERY_THRESHOLD_MINOR
  const fee = scale === 0 ? DEMO_COURIER_FEE_MINOR / 100n : DEMO_COURIER_FEE_MINOR
  if (afterDiscountMinor >= threshold) {
    return { feeMinor: 0n, freeApplied: true }
  }
  return { feeMinor: fee, freeApplied: false }
}

export function computeCartTotals(
  lines: readonly CartLineItem[],
  options: {
    currency?: string
    deliveryOption: CartDeliveryOption
    appliedCoupon?: CartCouponDefinition | null
  },
): CartTotalsBreakdown {
  const currency = normalizeCartCurrency(options.currency)
  let subtotal = 0n
  let totalQty = 0
  let hasUnavailableLines = false
  let hasStockIssues = false
  let hasInvalidPrices = false
  let hasPhysicalItems = false

  for (const line of lines) {
    if (!line.isDigital) hasPhysicalItems = true
    if (!isLineAvailable(line)) {
      hasUnavailableLines = true
      hasStockIssues = true
    } else if (hasLineStockIssue(line)) {
      hasStockIssues = true
    }
    if (Number.isSafeInteger(line.qty) && line.qty > 0) {
      totalQty += line.qty
    }
    const lineSubtotal = computeLineSubtotalMinor(line)
    if (lineSubtotal === null) {
      hasInvalidPrices = true
      continue
    }
    subtotal += lineSubtotal
  }

  const discount = computeCouponDiscountMinor(subtotal, options.appliedCoupon ?? null, currency)
  const afterDiscount = subtotal >= discount ? subtotal - discount : 0n
  const delivery = computeDeliveryFeeMinor(
    options.deliveryOption,
    afterDiscount,
    hasPhysicalItems,
    currency,
  )
  const total = afterDiscount + delivery.feeMinor

  return {
    currency,
    totalQty,
    itemsSubtotalMinor: subtotal.toString(),
    discountMinor: discount.toString(),
    deliveryMinor: delivery.feeMinor.toString(),
    totalMinor: total.toString(),
    hasUnavailableLines,
    hasStockIssues,
    hasInvalidPrices,
    hasPhysicalItems,
    freeDeliveryApplied: delivery.freeApplied,
  }
}

export function computeQuoteFingerprint(params: {
  lines: readonly CartLineItem[]
  totals: CartTotalsBreakdown
  deliveryOption: CartDeliveryOption
  destinationRef: string
  appliedCouponCode: string
}): string {
  const linePart = params.lines
    .map((line) => `${line.productCode}:${line.variantCode ?? ''}:${line.qty}:${String(line.unitPriceMinor)}:${line.available === false ? '0' : '1'}:${line.availableQty}`)
    .join('|')
  return [
    params.totals.currency,
    params.totals.totalMinor,
    params.totals.discountMinor,
    params.totals.deliveryMinor,
    params.deliveryOption,
    params.destinationRef.trim(),
    params.appliedCouponCode.trim().toUpperCase(),
    linePart,
  ].join('::')
}

export function validateContactEmail(email: string): boolean {
  const trimmed = email.trim()
  if (!trimmed || trimmed.length > 254) return false
  return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(trimmed)
}

export function validateContactPhone(phone: string): boolean {
  const digits = phone.replace(/\D/g, '')
  return digits.length >= 10 && digits.length <= 15
}

export function validateCompanyInn(inn: string): boolean {
  const digits = inn.replace(/\D/g, '')
  return digits.length === 10 || digits.length === 12
}

export function validateCheckoutForm(params: {
  lines: readonly CartLineItem[]
  totals: CartTotalsBreakdown
  contact: CartContactForm
  delivery: CartDeliveryForm
  paymentMethod: CartPaymentMethod
  consentAccepted: boolean
}): CartValidationErrors {
  const errors: CartValidationErrors = {}

  if (params.lines.length === 0) {
    errors.cart = 'Корзина пуста. Добавьте хотя бы одну позицию.'
  } else if (params.totals.hasUnavailableLines) {
    errors.cart = 'В корзине есть недоступный вариант товара. Удалите его перед оформлением.'
  } else if (params.totals.hasStockIssues) {
    errors.cart = 'Количество превышает доступный остаток. Уменьшите количество до доступного.'
  } else if (params.totals.hasInvalidPrices) {
    errors.cart = 'Некорректная цена позиции. Пересчитайте корзину.'
  }

  if (params.contact.fullName.trim().length < 2) {
    errors.fullName = 'Укажите имя и фамилию получателя (минимум 2 символа).'
  }
  if (!validateContactPhone(params.contact.phone)) {
    errors.phone = 'Укажите корректный номер телефона (10–15 цифр).'
  }
  if (!validateContactEmail(params.contact.email)) {
    errors.email = 'Укажите корректный e-mail для чека и уведомлений.'
  }

  if (params.contact.payerType === 'company') {
    if (params.contact.companyName.trim().length < 2) {
      errors.companyName = 'Укажите наименование компании.'
    }
    if (!validateCompanyInn(params.contact.companyInn)) {
      errors.companyInn = 'ИНН должен содержать 10 или 12 цифр.'
    }
  }

  if (params.totals.hasPhysicalItems) {
    if (params.delivery.option === 'courier') {
      if (params.delivery.address.trim().length < 6) {
        errors.address = 'Укажите адрес доставки (город, улица, дом).'
      }
    } else if (!params.delivery.pickupPointRef.trim()) {
      errors.pickupPointRef = 'Выберите пункт самовывоза.'
    }
  }

  if (params.paymentMethod === 'demo_invoice' && params.contact.payerType !== 'company') {
    errors.paymentMethod = 'Оплата по счёту доступна только для плательщика «Компания».'
  }

  if (!params.consentAccepted) {
    errors.consent = 'Подтвердите условия заказа и согласие на обработку персональных данных.'
  }

  return errors
}

export function resolveDestination(
  delivery: CartDeliveryForm,
  fallbackDestinationRef = '',
  hasPhysicalItems = true,
): { destinationRef: string; destinationLabel: string } {
  if (!hasPhysicalItems) {
    return { destinationRef: fallbackDestinationRef.trim() || 'digital:delivery', destinationLabel: 'Электронная доставка' }
  }
  if (delivery.option === 'pickup') {
    const point = DEMO_PICKUP_POINTS.find((item) => item.ref === delivery.pickupPointRef)
    return {
      destinationRef: delivery.pickupPointRef.trim() || fallbackDestinationRef.trim(),
      destinationLabel: point ? `${point.title} (${point.address})` : 'Пункт самовывоза не выбран',
    }
  }
  const addr = delivery.address.trim()
  return {
    destinationRef: addr ? `addr:${addr.slice(0, 80)}` : fallbackDestinationRef.trim(),
    destinationLabel: addr || 'Адрес не указан',
  }
}

export function buildDemoOrderNumber(version: number, seq: number): string {
  return `DEMO-${String(version).padStart(2, '0')}${String(seq).padStart(4, '0')}`
}
