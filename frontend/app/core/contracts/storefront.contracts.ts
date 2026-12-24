import * as v from 'valibot'

const minor = v.pipe(v.number(), v.safeInteger(), v.minValue(0))
const quantity = v.pipe(v.number(), v.safeInteger(), v.minValue(1))
const basisPoints = v.pipe(minor, v.maxValue(10000))
const uuid = v.pipe(v.string(), v.uuid())
const digest = v.pipe(v.string(), v.regex(/^[0-9a-f]{64}$/))
const cycle = v.picklist(['monthly', 'quarterly', 'annual'])
const discount = v.object({ months_multiplier: quantity, discount_bps: basisPoints })
const common = {
  catalog_version_id: v.nullable(uuid),
  version_number: quantity,
  manifest_sha256: digest,
  published: v.boolean(),
  payment_enabled: v.boolean(),
  currency: v.literal('RUB'),
  vat_bps: basisPoints,
}

export const StorefrontCatalogSchema = v.object({
  ...common,
  title_ru: v.pipe(v.string(), v.nonEmpty()),
  edition: v.literal('standard'),
  min_qty: quantity,
  max_qty: v.nullable(quantity),
  unit_step: quantity,
  cycle_discounts: v.object({ monthly: discount, quarterly: discount, annual: discount }),
})

const amounts = { net_minor: minor, vat_minor: minor, gross_minor: minor }
const quoteLine = v.pipe(
  v.object({ seats: quantity, edition: v.literal('standard'), ...amounts }),
  v.check(line => line.net_minor + line.vat_minor === line.gross_minor),
)

export const StorefrontQuoteSchema = v.pipe(
  v.object({
    ...common,
    ...amounts,
    billing_cycle: cycle,
    pricing_terms: v.object({ cycle_discount: discount }),
    lines: v.pipe(v.array(quoteLine), v.minLength(1), v.maxLength(100)),
  }),
  v.check(quote =>
    quote.net_minor + quote.vat_minor === quote.gross_minor &&
    quote.net_minor === quote.lines.reduce((sum, line) => sum + line.net_minor, 0) &&
    quote.vat_minor === quote.lines.reduce((sum, line) => sum + line.vat_minor, 0),
  ),
)

export const StorefrontOrderSchema = v.object({
  order_id: uuid,
  operation_id: v.nullable(uuid),
  status: v.picklist(['quoted', 'expired', 'payment_pending']),
  quote_hash: digest,
  expires_at: v.pipe(v.string(), v.isoTimestamp()),
  quote: v.pipe(StorefrontQuoteSchema, v.check(q => q.published && q.catalog_version_id !== null)),
})

export const StorefrontHistorySchema = v.object({
  orders: v.pipe(v.array(StorefrontOrderSchema), v.maxLength(50)),
})

export type StorefrontCatalog = v.InferOutput<typeof StorefrontCatalogSchema>
export type StorefrontOrder = v.InferOutput<typeof StorefrontOrderSchema>
export type StorefrontQuote = v.InferOutput<typeof StorefrontQuoteSchema>
export type BillingCycle = v.InferOutput<typeof cycle>
export interface StorefrontCart {
  billing_cycle: BillingCycle
  lines: { seats: number }[]
}

export interface StoreBindingDraft {
  storeId: string
  storeName?: string
  currency?: string
  siteId?: string
  catalogId?: string
  priceChannelId: string
  fulfillmentRef: string
  deliveryMethods: string[]
  payerTypes: string[]
  regions: string[]
  showOutOfStock: boolean
  paymentRestrictions: {
    testPaymentEnabled: boolean
    allowedMethods: string[]
  }
}
