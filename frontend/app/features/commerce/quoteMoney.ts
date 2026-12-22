import {
  formatCatalogMinor,
  formatCatalogMinorForInput,
  normalizeCurrencyCode,
  parseCatalogMajorToMinor,
  resolveCurrencyScale,
} from './catalogMoney'

export interface QuoteLineMoneyInput {
  quantity: number | string
  unit_price_minor?: string | number | null
  discount_minor?: string | number | null
}

export interface QuoteLineComputation {
  subtotalMinor: bigint | null
  discountMinor: bigint | null
  totalMinor: bigint | null
  hasPrice: boolean
  invalidQuantity: boolean
  invalidPrice: boolean
  invalidDiscount: boolean
  discountExceedsSubtotal: boolean
}

export interface QuoteTotalsComputation {
  subtotalMinor: string
  discountMinor: string
  totalMinor: string
  hasAnyPrice: boolean
  hasIncompletePrices: boolean
  hasInvalidValues: boolean
}

/**
 * Parses an exact minor-unit integer value (string or safe integer) into BigInt.
 * Rejects floating-point numbers, unsafe integers, and malformed strings.
 */
export function toQuoteMinorBigInt(value: string | number | null | undefined): bigint | null {
  if (value === null || value === undefined || value === '') return null
  if (typeof value === 'number') {
    if (!Number.isSafeInteger(value)) return null
    return BigInt(value)
  }
  const trimmed = value.trim()
  if (!/^-?\d+$/.test(trimmed)) return null
  return BigInt(trimmed)
}

/**
 * Current Commerz integration accepts only positive whole-integer quantities (>= 1).
 * Fractional quantities (e.g. "1.5", "1,5") and zero/negative values are rejected.
 */
export function isExactPositiveIntegerQty(value: string | number): boolean {
  if (typeof value === 'number') {
    return Number.isSafeInteger(value) && value >= 1
  }
  return /^[1-9]\d*$/.test(value.trim())
}

export function parsePositiveIntegerQty(value: string | number): bigint | null {
  if (typeof value === 'number') {
    if (!Number.isSafeInteger(value) || value < 1) return null
    return BigInt(value)
  }
  const trimmed = value.trim()
  if (!/^[1-9]\d*$/.test(trimmed)) return null
  return BigInt(trimmed)
}

export function computeQuoteLineMoney(line: QuoteLineMoneyInput): QuoteLineComputation {
  const qty = parsePositiveIntegerQty(line.quantity)
  const invalidQuantity = qty === null

  const hasRawPrice =
    line.unit_price_minor !== null &&
    line.unit_price_minor !== undefined &&
    line.unit_price_minor !== ''
  const unitPrice = hasRawPrice ? toQuoteMinorBigInt(line.unit_price_minor) : null
  const invalidPrice = hasRawPrice && (unitPrice === null || unitPrice < 0n)

  const hasRawDiscount =
    line.discount_minor !== null &&
    line.discount_minor !== undefined &&
    line.discount_minor !== ''
  const parsedDiscount = hasRawDiscount ? toQuoteMinorBigInt(line.discount_minor) : 0n
  const invalidDiscount = hasRawDiscount && (parsedDiscount === null || parsedDiscount < 0n)

  if (invalidQuantity || !hasRawPrice || invalidPrice || unitPrice === null || qty === null) {
    return {
      subtotalMinor: null,
      discountMinor: parsedDiscount !== null && parsedDiscount >= 0n ? parsedDiscount : null,
      totalMinor: null,
      hasPrice: hasRawPrice && !invalidPrice,
      invalidQuantity,
      invalidPrice,
      invalidDiscount,
      discountExceedsSubtotal: false,
    }
  }

  const subtotalMinor = unitPrice * qty
  if (invalidDiscount || parsedDiscount === null) {
    return {
      subtotalMinor,
      discountMinor: null,
      totalMinor: null,
      hasPrice: true,
      invalidQuantity: false,
      invalidPrice: false,
      invalidDiscount: true,
      discountExceedsSubtotal: false,
    }
  }

  const discountExceedsSubtotal = parsedDiscount > subtotalMinor
  return {
    subtotalMinor,
    discountMinor: parsedDiscount,
    totalMinor: discountExceedsSubtotal ? null : subtotalMinor - parsedDiscount,
    hasPrice: true,
    invalidQuantity: false,
    invalidPrice: false,
    invalidDiscount: false,
    discountExceedsSubtotal,
  }
}

export function computeQuoteTotals(lines: readonly QuoteLineMoneyInput[]): QuoteTotalsComputation {
  let subtotal = 0n
  let discount = 0n
  let total = 0n
  let hasAnyPrice = false
  let hasIncompletePrices = false
  let hasInvalidValues = false

  for (const line of lines) {
    const calc = computeQuoteLineMoney(line)
    if (calc.invalidQuantity || calc.invalidPrice || calc.invalidDiscount || calc.discountExceedsSubtotal) {
      hasInvalidValues = true
    }
    if (calc.subtotalMinor === null) {
      hasIncompletePrices = true
      continue
    }
    hasAnyPrice = true
    subtotal += calc.subtotalMinor
    if (calc.discountMinor !== null) {
      discount += calc.discountMinor
    }
    if (calc.totalMinor !== null) {
      total += calc.totalMinor
    } else {
      hasInvalidValues = true
    }
  }

  return {
    subtotalMinor: subtotal.toString(),
    discountMinor: discount.toString(),
    totalMinor: total.toString(),
    hasAnyPrice,
    hasIncompletePrices,
    hasInvalidValues,
  }
}

export function hasQuotePriceDrift(
  linePriceMinor: string | number | null | undefined,
  catalogPriceMinor: string | number | null | undefined,
): boolean {
  const linePrice = toQuoteMinorBigInt(linePriceMinor)
  const catalogPrice = toQuoteMinorBigInt(catalogPriceMinor)
  if (linePrice === null || catalogPrice === null) return false
  return linePrice !== catalogPrice
}

export function computePriceDeltaMinor(
  linePriceMinor: string | number | null | undefined,
  catalogPriceMinor: string | number | null | undefined,
): string | null {
  const linePrice = toQuoteMinorBigInt(linePriceMinor)
  const catalogPrice = toQuoteMinorBigInt(catalogPriceMinor)
  if (linePrice === null || catalogPrice === null) return null
  return (catalogPrice - linePrice).toString()
}

export {
  formatCatalogMinor,
  formatCatalogMinorForInput,
  normalizeCurrencyCode,
  parseCatalogMajorToMinor,
  resolveCurrencyScale,
}
