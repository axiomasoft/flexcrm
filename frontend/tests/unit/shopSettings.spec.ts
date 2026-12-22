import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { StoreSettings } from '~/features/commerce'
import { CatalogBlock, type PublicCatalogProduct } from '~/features/sites'
import { clearServerQueryCache, setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'

const SITE_1 = '0193f1a0-0000-7000-8000-000000000101'
const PAGE_1 = '0193f1a0-0000-7000-8000-000000000201'
const STORE_1 = '0193f1a0-0000-7000-8000-000000000301'
const CATALOG_1 = '0193f1a0-0000-7000-8000-000000000401'
const CHANNEL_1 = '0193f1a0-0000-7000-8000-000000000501'

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function getHeader(init: RequestInit | undefined, name: string): string | undefined {
  if (!init?.headers) return undefined
  if (init.headers instanceof Headers) return init.headers.get(name) ?? undefined
  if (Array.isArray(init.headers)) {
    const found = init.headers.find(([k]) => k.toLowerCase() === name.toLowerCase())
    return found?.[1]
  }
  const record = init.headers as Record<string, string>
  const key = Object.keys(record).find((k) => k.toLowerCase() === name.toLowerCase())
  return key ? record[key] : undefined
}

function setApiMode(apiMode: 'mock' | 'live', apiBaseUrl = ''): void {
  setApiRuntime({
    api: createMockTransport(),
    config: {
      ...DEFAULT_RUNTIME_CONFIG,
      apiMode,
      apiBaseUrl,
    },
  })
}

function seedSession(opts?: { companyId?: string; roleId?: string; accountId?: string }) {
  const session = useSessionStore()
  session.identity = {
    id: 'user-shop-1',
    email: 'shop@example.test',
    name: 'Администратор магазина',
    roles: ['commerce_admin'],
  } as any
  session.activeAccountId = opts?.accountId ?? 'acc-1'
  session.activeCompanyId = opts?.companyId ?? 'comp-1'
  session.activeRoleId = opts?.roleId ?? 'role-admin'
  return session
}

function sampleProducts(): PublicCatalogProduct[] {
  return [
    {
      code: 'SKU-LAPTOP',
      title: 'Ноутбук Pro',
      category: 'Техника',
      description: 'Лёгкий рабочий ноутбук',
      imageUrl: 'https://cdn.example.test/laptop.jpg',
      currency: 'RUB',
      priceMinor: 12999050,
      inStock: true,
      availableQty: 4,
      attributes: { Диагональ: '14"', Цвет: 'Серебро' },
      variants: [
        { code: 'SKU-LAPTOP-16', title: '16 ГБ / 512 ГБ', priceMinor: '12999050', availableQty: 4 },
        { code: 'SKU-LAPTOP-32', title: '32 ГБ / 1 ТБ', priceMinor: '16999000', availableQty: 0 },
      ],
    },
    {
      code: 'SKU-OOS',
      title: 'Чехол кожаный',
      category: 'Аксессуары',
      currency: 'RUB',
      priceMinor: 299900,
      inStock: false,
      availableQty: -5,
    },
    {
      code: 'SKU-HIDDEN',
      title: 'Черновой товар (скрыт)',
      category: 'Скрытая',
      currency: 'RUB',
      priceMinor: 10000,
      inStock: true,
      availableQty: 10,
      visible: false,
    },
    {
      code: 'SKU-BIG',
      title: 'Промышленный комплекс',
      category: 'Оборудование',
      currency: 'RUB',
      priceMinor: '900719925474099305',
      inStock: true,
      availableQty: 1,
      imageUrl: 'javascript:alert(1)',
    },
    {
      code: 'SKU-JPY',
      title: 'Кабель японский',
      category: 'Аксессуары',
      currency: 'JPY',
      priceMinor: 1500,
      inStock: true,
      availableQty: 9,
    },
  ]
}

describe('UI-56 StoreSettings', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    clearServerQueryCache()
    setApiMode('live')
    seedSession()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it('saves store binding draft with name, currency, site, catalog, price channel, fulfillment and delivery/payment restrictions', async () => {
    const wrapper = mount(StoreSettings, {
      props: {
        stores: [{ id: STORE_1, name: 'Основной магазин', currency: 'KZT', catalogId: CATALOG_1 }],
        sites: [{ id: SITE_1, name: 'promo.example.test' }],
        catalogs: [{ id: CATALOG_1, name: 'Главный каталог' }],
        priceChannels: [{ id: CHANNEL_1, name: 'Розница KZT' }],
      },
    })

    await wrapper.find('#store-id').setValue(STORE_1)
    await wrapper.find('#store-site-id').setValue(SITE_1)
    await wrapper.find('#price-channel-id').setValue(CHANNEL_1)
    await wrapper.find('#fulfillment-ref').setValue('wh-ala-1')
    await wrapper.find('#regions').setValue('KZ-ALA, KZ-AST, KZ-ALA')
    await wrapper.find('[data-payment-method="bank_transfer"] input[type="checkbox"]').setValue(true)
    await wrapper.find('[data-testid="store-save-draft-btn"]').trigger('click')
    await nextTick()

    const emitted = wrapper.emitted('update:binding')?.[0]?.[0] as Record<string, any>
    expect(emitted).toMatchObject({
      storeId: STORE_1,
      storeName: 'Основной магазин',
      currency: 'KZT',
      siteId: SITE_1,
      catalogId: CATALOG_1,
      priceChannelId: CHANNEL_1,
      fulfillmentRef: 'wh-ala-1',
      deliveryMethods: ['courier', 'pickup'],
      payerTypes: ['individual', 'company'],
      regions: ['KZ-ALA', 'KZ-AST'],
      showOutOfStock: true,
      paymentRestrictions: {
        testPaymentEnabled: true,
        allowedMethods: ['test_card', 'bank_transfer'],
      },
    })
    expect(wrapper.find('[data-testid="store-settings-status"]').exists()).toBe(true)
  })

  it('honestly marks disconnected delivery/payment methods disabled and explains incompatible combinations', async () => {
    const wrapper = mount(StoreSettings, {
      props: {
        initial: {
          storeId: STORE_1,
          priceChannelId: CHANNEL_1,
          fulfillmentRef: 'wh-mow-1',
        },
      },
    })

    // Disabled delivery method: post
    const postItem = wrapper.find('[data-delivery-method="post"]')
    expect(postItem.text()).toContain('Отключено')
    expect((postItem.find('input').element as HTMLInputElement).disabled).toBe(true)

    // Disabled payment methods: online_card, sbp, cash_on_delivery
    for (const code of ['online_card', 'sbp', 'cash_on_delivery']) {
      const item = wrapper.find(`[data-payment-method="${code}"]`)
      expect(item.text()).toContain('Отключено')
      expect((item.find('input').element as HTMLInputElement).disabled).toBe(true)
    }

    // Incompatible combination: bank_transfer without company payer
    await wrapper.find('[data-payment-method="bank_transfer"] input').setValue(true)
    await wrapper.find('[data-testid="payer-company"]').setValue(false)
    await nextTick()

    const warnings = wrapper.find('[data-testid="store-compatibility-warnings"]')
    expect(warnings.exists()).toBe(true)
    expect(warnings.text()).toContain('юридических лиц')
    expect((wrapper.find('[data-testid="store-save-draft-btn"]').element as HTMLButtonElement).disabled).toBe(true)

    // Turning off test payment disables test_card and warns when no payment method remains
    await wrapper.find('[data-payment-method="bank_transfer"] input').setValue(false)
    await wrapper.find('[data-testid="test-payment-toggle"]').setValue(false)
    await nextTick()
    expect(wrapper.find('[data-testid="store-compatibility-warnings"]').text()).toContain(
      'Не выбран ни один активный способ оплаты',
    )
  })

  it('enforces readOnly mode for active release', () => {
    const wrapper = mount(StoreSettings, {
      props: {
        readOnly: true,
        initial: {
          storeId: STORE_1,
          priceChannelId: CHANNEL_1,
          fulfillmentRef: 'wh-mow-1',
        },
      },
    })

    expect(wrapper.find('[data-testid="store-settings-readonly"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="store-save-draft-btn"]').exists()).toBe(false)
    expect((wrapper.find('#store-id').element as HTMLInputElement).disabled).toBe(true)
    expect((wrapper.find('#price-channel-id').element as HTMLInputElement).disabled).toBe(true)
    expect((wrapper.find('#fulfillment-ref').element as HTMLInputElement).disabled).toBe(true)
  })

  it('verifies binding against /releases/preview with tenant context headers and handles 409/422/network preserving input', async () => {
    let call = 0
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => {
      call += 1
      if (call === 1) return jsonResponse({ currentVersion: 7 }, 409)
      if (call === 2) return jsonResponse({ detail: 'Invalid fulfillment warehouse' }, 422)
      if (call === 3) throw new TypeError('network down')
      return jsonResponse({
        releaseDiff: {
          baseVersion: 7,
          manifestDigest: 'sha256:store123',
          pageCount: 1,
        },
      })
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(StoreSettings, {
      props: {
        siteId: SITE_1,
        siteVersion: 5,
        pages: [{ path: '/', pageId: PAGE_1, revisionNo: 5 }],
        initial: {
          storeId: STORE_1,
          storeName: 'Мой магазин',
          priceChannelId: CHANNEL_1,
          fulfillmentRef: 'wh-keep-me',
        },
      },
    })

    // 409 conflict
    await wrapper.find('[data-testid="store-verify-btn"]').trigger('click')
    await flushPromises()
    expect(getHeader(fetchMock.mock.calls[0]?.[1] as RequestInit, 'FlexCrm-Company-Id')).toBe('comp-1')
    expect(getHeader(fetchMock.mock.calls[0]?.[1] as RequestInit, 'FlexCrm-Active-Role')).toBe('role-admin')
    expect((wrapper.find('#fulfillment-ref').element as HTMLInputElement).value).toBe('wh-keep-me')
    expect(wrapper.find('[data-testid="store-settings-error"]').text()).toContain('7')

    // 422 validation
    await wrapper.find('[data-testid="store-verify-btn"]').trigger('click')
    await flushPromises()
    expect((wrapper.find('#store-name').element as HTMLInputElement).value).toBe('Мой магазин')
    expect(wrapper.find('[data-testid="store-settings-error"]').text()).toContain('Invalid fulfillment warehouse')

    // Network error + retry
    await wrapper.find('[data-testid="store-verify-btn"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="store-settings-retry"]').exists()).toBe(true)
    expect((wrapper.find('#fulfillment-ref').element as HTMLInputElement).value).toBe('wh-keep-me')

    await wrapper.find('[data-testid="store-settings-retry"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="store-verification-digest"]').text()).toContain('sha256:store123')
    expect(wrapper.emitted('verified')?.[0]?.[0]).toEqual({
      manifestDigest: 'sha256:store123',
      pageCount: 1,
      baseVersion: 7,
    })
  })

  it('shows honest disconnected state in mock mode without calling fetch', async () => {
    setApiMode('mock')
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(StoreSettings, {
      props: {
        siteId: SITE_1,
        pages: [{ path: '/', pageId: PAGE_1, revisionNo: 1 }],
        initial: {
          storeId: STORE_1,
          priceChannelId: CHANNEL_1,
          fulfillmentRef: 'wh-1',
        },
      },
    })

    await wrapper.find('[data-testid="store-verify-btn"]').trigger('click')
    await flushPromises()

    expect(fetchMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="store-settings-disconnected"]').exists()).toBe(true)
  })

  it('fails closed on 403 and isolates state + aborts request on queryScope change', async () => {
    const session = useSessionStore()
    let resolveLate!: (res: Response) => void
    const fetchMock = vi.fn()
      .mockImplementationOnce(() => jsonResponse({ detail: 'Forbidden' }, 403))
      .mockImplementationOnce(() => new Promise<Response>((resolve) => {
        resolveLate = resolve
      }))
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(StoreSettings, {
      props: {
        siteId: SITE_1,
        pages: [{ path: '/', pageId: PAGE_1, revisionNo: 1 }],
        initial: {
          storeId: STORE_1,
          priceChannelId: CHANNEL_1,
          fulfillmentRef: 'wh-comp-1',
        },
      },
    })

    await wrapper.find('[data-testid="store-verify-btn"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="store-settings-forbidden"]').exists()).toBe(true)
    expect(wrapper.find('#store-id').exists()).toBe(false)
    expect(wrapper.emitted('forbidden')).toHaveLength(1)

    // Switch queryScope -> resets forbidden state and inputs
    session.activeCompanyId = 'comp-2'
    await flushPromises()
    expect(wrapper.find('[data-testid="store-settings-forbidden"]').exists()).toBe(false)
    expect((wrapper.find('#fulfillment-ref').element as HTMLInputElement).value).toBe('wh-comp-1')

    // Start in-flight request then switch role -> aborts and ignores late response
    await wrapper.find('#fulfillment-ref').setValue('wh-late')
    await wrapper.find('[data-testid="store-verify-btn"]').trigger('click')
    await nextTick()
    const signal = (fetchMock.mock.calls[1]?.[1] as RequestInit).signal
    session.activeRoleId = 'role-viewer'
    await flushPromises()
    expect(signal?.aborted).toBe(true)
    expect((wrapper.find('#fulfillment-ref').element as HTMLInputElement).value).toBe('wh-comp-1')

    resolveLate(jsonResponse({ releaseDiff: { baseVersion: 2, manifestDigest: 'sha256:stale', pageCount: 1 } }))
    await flushPromises()
    expect(wrapper.find('[data-testid="store-verification-digest"]').exists()).toBe(false)
  })
})

describe('UI-56 CatalogBlock', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    clearServerQueryCache()
    setApiMode('live')
    seedSession()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it('formats exact minor units via BigInt without float loss, clamps negative stock to 0, hides hidden products and sanitizes image URLs', () => {
    const wrapper = mount(CatalogBlock, {
      props: {
        products: sampleProducts(),
      },
    })

    // Hidden product excluded from list and category chips
    expect(wrapper.text()).not.toContain('Черновой товар')
    expect(wrapper.find('.catalog-categories').text()).not.toContain('Скрытая')

    // Exact BigInt price beyond Number.MAX_SAFE_INTEGER
    const bigPrice = wrapper.find('[data-testid="catalog-price-SKU-BIG"]').text().replace(/\s+/g, ' ')
    expect(bigPrice).toContain('9 007 199 254 740 993,05')

    // Zero-decimal JPY currency without dividing by 100
    const jpyPrice = wrapper.find('[data-testid="catalog-price-SKU-JPY"]').text().replace(/\s+/g, ' ')
    expect(jpyPrice).toContain('1 500')
    expect(jpyPrice).not.toContain(',00')

    // Negative stock never shown; button disabled
    expect(wrapper.find('[data-testid="catalog-stock-SKU-OOS"]').text()).toBe('Нет в наличии')
    expect((wrapper.find('[data-testid="catalog-add-SKU-OOS"]').element as HTMLButtonElement).disabled).toBe(true)

    // Unsafe javascript: image URL stripped
    const imgs = wrapper.findAll('img')
    expect(imgs).toHaveLength(1)
    expect(imgs[0]?.attributes('src')).toBe('https://cdn.example.test/laptop.jpg')
  })

  it('hides hidden product and out-of-stock product (when showOutOfStock=false) on direct link', () => {
    const hiddenWrapper = mount(CatalogBlock, {
      props: {
        products: sampleProducts(),
        directProductCode: 'SKU-HIDDEN',
      },
    })
    expect(hiddenWrapper.find('[data-testid="catalog-not-found"]').exists()).toBe(true)
    expect(hiddenWrapper.text()).not.toContain('Черновой товар')

    const oosWrapper = mount(CatalogBlock, {
      props: {
        products: sampleProducts(),
        showOutOfStock: false,
        directProductCode: 'SKU-OOS',
      },
    })
    expect(oosWrapper.find('[data-testid="catalog-not-found"]').exists()).toBe(true)
    expect(oosWrapper.text()).not.toContain('Чехол кожаный')
  })

  it('updates price, stock and cart SKU when selecting a product variant', async () => {
    const wrapper = mount(CatalogBlock, {
      props: {
        products: sampleProducts(),
      },
    })

    expect(wrapper.find('[data-testid="catalog-price-SKU-LAPTOP"]').text()).toContain('129')
    expect((wrapper.find('[data-testid="catalog-add-SKU-LAPTOP"]').element as HTMLButtonElement).disabled).toBe(false)

    // Add initial variant to cart
    await wrapper.find('[data-testid="catalog-add-SKU-LAPTOP"]').trigger('click')
    expect(wrapper.emitted('add-to-cart')?.[0]).toEqual(['SKU-LAPTOP-16'])

    // Select out-of-stock variant -> price updates and button disables
    await wrapper.find('[data-testid="catalog-variant-SKU-LAPTOP"]').setValue('SKU-LAPTOP-32')
    await nextTick()
    expect(wrapper.find('[data-testid="catalog-price-SKU-LAPTOP"]').text()).toContain('169')
    expect(wrapper.find('[data-testid="catalog-stock-SKU-LAPTOP"]').text()).toBe('Нет в наличии')
    expect((wrapper.find('[data-testid="catalog-add-SKU-LAPTOP"]').element as HTMLButtonElement).disabled).toBe(true)
  })

  it('filters by category, search, in-stock toggle, BigInt price sort and toggles mobile filters', async () => {
    const wrapper = mount(CatalogBlock, {
      props: {
        products: sampleProducts(),
      },
    })

    // Mobile filter drawer toggle
    const toggle = wrapper.find('[data-testid="catalog-filters-toggle"]')
    expect(toggle.attributes('aria-expanded')).toBe('false')
    await toggle.trigger('click')
    expect(toggle.attributes('aria-expanded')).toBe('true')
    expect(wrapper.find('[data-testid="catalog-filters"]').classes()).toContain('is-open')

    // In-stock filter hides SKU-OOS
    await wrapper.find('[data-testid="catalog-only-instock"]').setValue(true)
    await nextTick()
    expect(wrapper.find('[data-product-code="SKU-OOS"]').exists()).toBe(false)

    // Search filter
    await wrapper.find('[data-testid="catalog-search"]').setValue('японский')
    await nextTick()
    expect(wrapper.findAll('.catalog-card')).toHaveLength(1)
    expect(wrapper.find('[data-product-code="SKU-JPY"]').exists()).toBe(true)

    // Reset + sort desc by BigInt price
    await wrapper.find('[data-testid="catalog-reset-filters"]').trigger('click')
    await wrapper.find('[data-testid="catalog-sort"]').setValue('price_desc')
    await nextTick()
    const firstCard = wrapper.findAll('.catalog-card')[0]
    expect(firstCard?.attributes('data-product-code')).toBe('SKU-BIG')
  })

  it('loads from /api/v1/public/store/catalog, fails closed on 403, preserves filters on error and isolates queryScope', async () => {
    const session = useSessionStore()
    let call = 0
    const fetchMock = vi.fn(async () => {
      call += 1
      if (call === 1) return jsonResponse({ detail: 'error' }, 500)
      if (call === 2) return jsonResponse({ detail: 'Forbidden' }, 403)
      return jsonResponse({ items: sampleProducts().slice(0, 1), categories: ['Техника'] })
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(CatalogBlock, {
      props: {
        siteId: SITE_1,
        autoLoad: true,
      },
    })
    await flushPromises()

    // Error shows retry and preserves search query
    await wrapper.find('[data-testid="catalog-search"]').setValue('ноутбук')
    expect(wrapper.find('[data-testid="catalog-error"]').exists()).toBe(true)
    expect((wrapper.find('[data-testid="catalog-search"]').element as HTMLInputElement).value).toBe('ноутбук')

    // Retry returns 403 -> fail closed
    await wrapper.find('[data-testid="catalog-retry"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="catalog-forbidden"]').exists()).toBe(true)
    expect(wrapper.find('.catalog-grid').exists()).toBe(false)
    expect(wrapper.emitted('forbidden')).toHaveLength(1)

    // Scope change resets forbidden state and filters
    session.activeCompanyId = 'comp-2'
    await flushPromises()
    expect(wrapper.find('[data-testid="catalog-forbidden"]').exists()).toBe(false)
    expect((wrapper.find('[data-testid="catalog-search"]').element as HTMLInputElement).value).toBe('')
  })
})
