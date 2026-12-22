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

export function resolveCurrencyScale(currency?: string | null): number {
  const code = (currency ?? '').trim().toUpperCase()
  if (code && ZERO_DECIMAL_CURRENCIES.has(code)) return 0
  return 2
}

export function normalizeCurrencyCode(currency?: string | null, fallback = 'RUB'): string {
  const code = (currency ?? '').trim().toUpperCase()
  if (/^[A-Z]{3}$/.test(code)) return code
  const fb = fallback.trim().toUpperCase()
  return /^[A-Z]{3}$/.test(fb) ? fb : 'RUB'
}

function toMinorDigitString(value: string | number | null | undefined): string | null {
  if (value === null || value === undefined || value === '') return null
  if (typeof value === 'number') {
    if (!Number.isSafeInteger(value)) return null
    return String(value)
  }
  const trimmed = value.trim()
  if (!/^-?\d+$/.test(trimmed)) return null
  return trimmed
}

/**
 * Formats an exact minor-unit integer (string or safe integer) using BigInt only.
 * Never divides by 100 or converts large values to floating-point numbers.
 */
export function formatCatalogMinor(
  value: string | number | null | undefined,
  currency?: string | null,
  fallbackCurrency = 'RUB',
): string {
  if (value === null || value === undefined || value === '') return '—'
  const raw = toMinorDigitString(value)
  if (raw === null) return '—'

  const cur = normalizeCurrencyCode(currency, fallbackCurrency)
  const scale = resolveCurrencyScale(cur)
  const isNegative = raw.startsWith('-')
  const absDigits = isNegative ? raw.slice(1) : raw
  const normalizedAbs = absDigits.replace(/^0+(?=\d)/, '') || '0'

  const formatter = new Intl.NumberFormat('ru-RU', {
    style: 'currency',
    currency: cur,
    minimumFractionDigits: scale,
    maximumFractionDigits: scale,
  })

  if (scale === 0) {
    const whole = BigInt(normalizedAbs)
    const signedWhole = isNegative && whole > 0n ? -whole : whole
    return formatter.format(signedWhole)
  }

  const padded = normalizedAbs.padStart(scale + 1, '0')
  const wholePart = padded.slice(0, -scale)
  const fracPart = padded.slice(-scale)
  const wholeBig = BigInt(wholePart)
  const isNonZero = wholeBig > 0n || /[1-9]/.test(fracPart)

  if (isNegative && isNonZero && wholeBig === 0n) {
    // Handle values between -0.99 and -0.01 without float math
    const positiveParts = formatter.formatToParts(0n)
    const rendered = positiveParts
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

/**
 * Parses a decimal major-unit user input string (e.g. "1 234,50") into an exact
 * non-negative minor-unit integer string (e.g. "123450") using BigInt only.
 * Returns null for invalid input, negative values, scientific notation, or excess decimals.
 */
export function parseCatalogMajorToMinor(
  raw: string,
  currency?: string | null,
  fallbackCurrency = 'RUB',
): string | null {
  const cleaned = raw.trim().replace(/[\s\u00a0\u202f]+/g, '').replace(',', '.')
  if (!cleaned) return null
  const scale = resolveCurrencyScale(normalizeCurrencyCode(currency, fallbackCurrency))
  const pattern =
    scale === 0 ? /^(\d+)$/ : new RegExp(`^(\\d+)(?:\\.(\\d{1,${scale}}))?$`)
  const match = pattern.exec(cleaned)
  if (!match) return null

  const wholeDigits = match[1]!
  const fracDigits = scale === 0 ? '' : (match[2] ?? '').padEnd(scale, '0')
  const multiplier = scale === 0 ? 1n : 10n ** BigInt(scale)
  const minor = BigInt(wholeDigits) * multiplier + (fracDigits ? BigInt(fracDigits) : 0n)
  return minor.toString()
}

/**
 * Converts an exact minor-unit value back to a plain major-unit string suitable for
 * editing inside a text input (e.g. "900719925474099305" -> "9007199254740993.05").
 */
export function formatCatalogMinorForInput(
  value: string | number | null | undefined,
  currency?: string | null,
  fallbackCurrency = 'RUB',
): string {
  const raw = toMinorDigitString(value)
  if (raw === null || raw.startsWith('-')) return ''
  const scale = resolveCurrencyScale(normalizeCurrencyCode(currency, fallbackCurrency))
  const normalized = raw.replace(/^0+(?=\d)/, '') || '0'
  if (scale === 0) return normalized
  const padded = normalized.padStart(scale + 1, '0')
  return `${padded.slice(0, -scale)}.${padded.slice(-scale)}`
}

export function isValidCatalogHandle(handle: string): boolean {
  return /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(handle) && handle.length <= 64
}

export function isPositiveIntegerString(raw: string): boolean {
  return /^[1-9]\d*$/.test(raw.trim())
}

export function sanitizeCatalogImageUrl(url: string | null | undefined): string | null {
  if (!url) return null
  const trimmed = url.trim()
  if (!trimmed) return null
  if (trimmed.startsWith('/') && !trimmed.startsWith('//')) return trimmed
  try {
    const parsed = new URL(trimmed)
    if (parsed.protocol === 'https:' || parsed.protocol === 'http:') return trimmed
    return null
  } catch {
    return null
  }
}

export function parseCategoryPathInput(raw: string): string[] {
  return raw
    .split(/[/›>]/)
    .map((part) => part.trim())
    .filter(Boolean)
}
