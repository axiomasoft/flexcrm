import { afterEach, describe, expect, it, vi } from 'vitest'
import * as v from 'valibot'
import { createHttpTransport } from '~/core/api/httpClient'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import type { StorefrontCart } from '~/core/contracts/storefront.contracts'

const storefront = createHttpTransport({ config: DEFAULT_RUNTIME_CONFIG }).storefront!
const cart: StorefrontCart = { billing_cycle: 'monthly', lines: [{ seats: 10 }, { seats: 3 }] }
const monthly = { months_multiplier: 1, discount_bps: 0 }
const common = {
  catalog_version_id: null,
  version_number: 2,
  manifest_sha256: 'a'.repeat(64),
  published: false,
  payment_enabled: false,
  currency: 'RUB',
  vat_bps: 2200,
}
const quote = {
  ...common,
  billing_cycle: cart.billing_cycle,
  pricing_terms: { cycle_discount: monthly },
  lines: [
    { seats: 10, edition: 'standard', net_minor: 1490000, vat_minor: 327800, gross_minor: 1817800 },
    { seats: 3, edition: 'standard', net_minor: 447000, vat_minor: 98340, gross_minor: 545340 },
  ],
  net_minor: 1937000,
  vat_minor: 426140,
  gross_minor: 2363140,
}
const order = {
  order_id: '01932164-74ea-75cf-90d8-df0fbebc3620',
  operation_id: null,
  status: 'quoted',
  quote_hash: 'b'.repeat(64),
  expires_at: '2026-12-16T00:02:21+00:00',
  quote: { ...quote, published: true, catalog_version_id: '01932164-74ea-75cf-90d8-df0fbebc3621' },
}

afterEach(() => {
  vi.unstubAllGlobals()
  document.cookie = 'XSRF-TOKEN=; Max-Age=0; Path=/'
})

describe('Storefront HTTP', () => {
  it('uses the guest catalog and requests separate CRM quotes with no client prices', async () => {
    const fetch = vi.fn<typeof globalThis.fetch>()
      .mockResolvedValueOnce(Response.json({
        ...common,
        title_ru: 'Базовая платформа FlexCRM',
        edition: 'standard',
        min_qty: 1,
        max_qty: null,
        unit_step: 1,
        cycle_discounts: {
          monthly,
          quarterly: { months_multiplier: 3, discount_bps: 1000 },
          annual: { months_multiplier: 12, discount_bps: 2000 },
        },
      }))
      .mockResolvedValueOnce(Response.json(quote))
    vi.stubGlobal('fetch', fetch)
    expect((await storefront.catalog()).cycle_discounts.quarterly.discount_bps).toBe(1000)
    expect(await storefront.preview(cart)).toEqual(quote)
    expect(fetch).toHaveBeenNthCalledWith(1, '/api/v1/storefront/catalog', expect.objectContaining({ method: 'GET' }))
    expect(fetch).toHaveBeenNthCalledWith(2, '/api/v1/storefront/preview', expect.objectContaining({
      method: 'POST', body: JSON.stringify(cart),
    }))
  })

  it('sends the same key on retry, validates the receipt and reads the owner history', async () => {
    document.cookie = 'XSRF-TOKEN=test; Path=/'
    const fetch = vi.fn<typeof globalThis.fetch>()
      .mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValueOnce(Response.json(order))
      .mockResolvedValueOnce(Response.json({ orders: [order] }))
    vi.stubGlobal('fetch', fetch)
    await expect(storefront.place(cart, 'saved-key')).rejects.toThrow('offline')
    expect(await storefront.place(cart, 'saved-key')).toEqual(order)
    for (const [url, init] of fetch.mock.calls) {
      expect(url).toBe('/api/v1/storefront/orders')
      expect(init).toMatchObject({ method: 'POST', credentials: 'include', body: JSON.stringify(cart) })
      const headers = new Headers(init?.headers)
      expect(headers.get('Idempotency-Key')).toBe('saved-key')
      expect(headers.get('X-XSRF-TOKEN')).toBe('test')
    }
    expect(await storefront.history()).toEqual({ orders: [order] })
    expect(fetch).toHaveBeenLastCalledWith('/api/v1/storefront/orders', expect.objectContaining({ method: 'GET' }))
  })

  it('rejects inconsistent line totals, empty quotes and unpublished or oversized order history', async () => {
    const fetch = vi.fn<typeof globalThis.fetch>()
      .mockResolvedValueOnce(Response.json({ ...quote, lines: [quote.lines[0]] }))
      .mockResolvedValueOnce(new Response(null, { status: 204 }))
      .mockResolvedValueOnce(Response.json({ orders: [{ ...order, quote }] }))
      .mockResolvedValueOnce(Response.json({ orders: Array(51).fill(order) }))
    vi.stubGlobal('fetch', fetch)
    await expect(storefront.preview(cart)).rejects.toBeInstanceOf(v.ValiError)
    await expect(storefront.preview(cart)).rejects.toBeInstanceOf(v.ValiError)
    await expect(storefront.history()).rejects.toBeInstanceOf(v.ValiError)
    await expect(storefront.history()).rejects.toBeInstanceOf(v.ValiError)
  })
})
