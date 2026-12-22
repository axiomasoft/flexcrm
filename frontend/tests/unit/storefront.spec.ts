import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as v from 'valibot'
import { computed, defineComponent, h, reactive, ref, type Ref } from 'vue'
import { createHttpTransport } from '~/core/api/httpClient'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { ApiError } from '~/core/contracts/problem.contracts'
import type {
  BillingCycle,
  StorefrontCart,
  StorefrontCatalog,
  StorefrontOrder,
  StorefrontQuote,
} from '~/core/contracts/storefront.contracts'
import {
  createScopeKey,
  describeStorefrontError,
  formatMoney,
  getOrderPaymentState,
  getOrderStatusMeta,
  isOrderExpired,
  quoteMatchesCart,
  totalSeats,
  validateCart,
} from '~/features/storefront/storefrontHelpers'

const { mockState, sessionMock, shellMock, idempotencyCounter } = vi.hoisted(() => {
  const stateMap = new Map<string, Ref<unknown>>()
  return {
    mockState: {
      stateMap,
      storefrontApi: undefined as
        | {
            catalog: ReturnType<typeof vi.fn>
            preview: ReturnType<typeof vi.fn>
            place: ReturnType<typeof vi.fn>
            history: ReturnType<typeof vi.fn>
          }
        | undefined,
    },
    sessionMock: {
      identity: null as { id: string; email?: string } | null,
      accounts: [] as { account_id: string; display_name: string }[],
      activeAccountId: null as string | null,
      activeCompanyId: null as string | null,
      activeRoleId: null as string | null,
      sessionEpoch: 0,
      contextEpoch: 0,
      isAuthenticated: false,
      activeAccount: null as { account_id: string; display_name: string } | null,
      logout: vi.fn(),
    },
    shellMock: {
      resetShell: vi.fn(),
    },
    idempotencyCounter: { value: 0 },
  }
})

vi.mock('#imports', () => ({
  useState: <T>(key: string, init: () => T) => {
    if (!mockState.stateMap.has(key)) {
      mockState.stateMap.set(key, ref(init()))
    }
    return mockState.stateMap.get(key) as Ref<T>
  },
}))

vi.mock('~/core/api/clientSingleton', () => ({
  getApiClient: () => ({
    storefront: mockState.storefrontApi,
  }),
}))

vi.mock('~/core/api/httpClient', async (importOriginal) => {
  const actual = await importOriginal<typeof import('~/core/api/httpClient')>()
  return {
    ...actual,
    newIdempotencyKey: () => `idem-key-${++idempotencyCounter.value}`,
  }
})

let reactiveSession: ReturnType<typeof createReactiveSession>
function createReactiveSession() {
  const state = reactive({
    identity: sessionMock.identity,
    accounts: sessionMock.accounts,
    activeAccountId: sessionMock.activeAccountId,
    activeCompanyId: sessionMock.activeCompanyId,
    activeRoleId: sessionMock.activeRoleId,
    sessionEpoch: sessionMock.sessionEpoch,
    contextEpoch: sessionMock.contextEpoch,
    get isAuthenticated() {
      return state.identity !== null
    },
    get activeAccount() {
      return (
        state.accounts.find((a) => a.account_id === state.activeAccountId) ??
        state.accounts[0] ??
        null
      )
    },
    async logout() {
      const flight = sessionMock.logout()
      state.identity = null
      state.accounts = []
      state.activeAccountId = null
      state.activeCompanyId = null
      state.activeRoleId = null
      state.sessionEpoch = 0
      state.contextEpoch++
      await flight
    },
  })
  return state
}

vi.mock('~/stores/session.store', () => ({
  useSessionStore: () => reactiveSession,
}))

vi.mock('~/stores/shell.store', () => ({
  useShellStore: () => shellMock,
}))

import StorefrontScreen from '~/features/storefront/StorefrontScreen.vue'

const storefront = createHttpTransport({ config: DEFAULT_RUNTIME_CONFIG }).storefront!
const cart: StorefrontCart = { billing_cycle: 'monthly', lines: [{ seats: 10 }, { seats: 3 }] }
const monthly = { months_multiplier: 1, discount_bps: 0 }
const quarterly = { months_multiplier: 3, discount_bps: 1000 }
const annual = { months_multiplier: 12, discount_bps: 2000 }
const common = {
  catalog_version_id: null,
  version_number: 2,
  manifest_sha256: 'a'.repeat(64),
  published: false,
  payment_enabled: false,
  currency: 'RUB' as const,
  vat_bps: 2200,
}
const catalogFixture: StorefrontCatalog = {
  ...common,
  title_ru: 'Базовая платформа FlexCRM',
  edition: 'standard',
  min_qty: 1,
  max_qty: 500,
  unit_step: 1,
  cycle_discounts: { monthly, quarterly, annual },
}
const quote: StorefrontQuote = {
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
const futureExpiry = '2099-12-16T00:02:21+00:00'
const pastExpiry = '2020-01-01T00:00:00+00:00'
const order: StorefrontOrder = {
  order_id: '01932164-74ea-75cf-90d8-df0fbebc3620',
  operation_id: null,
  status: 'quoted',
  quote_hash: 'b'.repeat(64),
  expires_at: futureExpiry,
  quote: { ...quote, published: true, catalog_version_id: '01932164-74ea-75cf-90d8-df0fbebc3621' },
}

function buildQuoteForCart(input: StorefrontCart, overrides: Partial<StorefrontQuote> = {}): StorefrontQuote {
  const cycleDiscount = catalogFixture.cycle_discounts[input.billing_cycle]
  const multiplier = cycleDiscount.months_multiplier
  const factor = (10000 - cycleDiscount.discount_bps) / 10000
  const lines = input.lines.map((line) => {
    const net_minor = Math.round(line.seats * 149000 * multiplier * factor)
    const vat_minor = Math.round(net_minor * 0.22)
    return {
      seats: line.seats,
      edition: 'standard' as const,
      net_minor,
      vat_minor,
      gross_minor: net_minor + vat_minor,
    }
  })
  const net_minor = lines.reduce((sum, l) => sum + l.net_minor, 0)
  const vat_minor = lines.reduce((sum, l) => sum + l.vat_minor, 0)
  return {
    ...common,
    billing_cycle: input.billing_cycle,
    pricing_terms: { cycle_discount: cycleDiscount },
    lines,
    net_minor,
    vat_minor,
    gross_minor: net_minor + vat_minor,
    ...overrides,
  }
}

function createOrderForCart(input: StorefrontCart, overrides: Partial<StorefrontOrder> = {}): StorefrontOrder {
  const q = buildQuoteForCart(input, {
    published: true,
    catalog_version_id: '01932164-74ea-75cf-90d8-df0fbebc3621',
  })
  return {
    order_id: '01932164-74ea-75cf-90d8-df0fbebc3699',
    operation_id: null,
    status: 'quoted',
    quote_hash: 'c'.repeat(64),
    expires_at: futureExpiry,
    quote: q,
    ...overrides,
  }
}

function deferred<T>() {
  let resolve!: (value: T) => void
  let reject!: (reason?: unknown) => void
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

const NuxtLinkStub = defineComponent({
  name: 'NuxtLink',
  props: { to: { type: String, required: true } },
  setup(props, { slots }) {
    return () => h('a', { href: props.to }, slots.default?.())
  },
})

const FxSelectStub = defineComponent({
  name: 'FxSelect',
  props: {
    value: { type: String, required: true },
    options: { type: Array, default: () => [] },
    disabled: { type: Boolean, default: false },
  },
  emits: ['update:value'],
  setup(props, { emit }) {
    return () =>
      h(
        'select',
        {
          'data-test': 'billing-cycle',
          value: props.value,
          disabled: props.disabled,
          onChange: (event: Event) => emit('update:value', (event.target as HTMLSelectElement).value),
        },
        (props.options as { value: string; label: string }[]).map((option) =>
          h('option', { value: option.value }, option.label),
        ),
      )
  },
})

const FxInputNumberStub = defineComponent({
  name: 'FxInputNumber',
  props: {
    value: { type: Number, default: 1 },
    disabled: { type: Boolean, default: false },
    inputProps: { type: Object, default: () => ({}) },
  },
  emits: ['update:value'],
  setup(props, { emit }) {
    return () =>
      h('input', {
        ...props.inputProps,
        type: 'number',
        value: props.value,
        disabled: props.disabled,
        onInput: (event: Event) => {
          const raw = (event.target as HTMLInputElement).value
          emit('update:value', raw === '' ? null : Number(raw))
        },
      })
  },
})

const FxTagStub = defineComponent({
  name: 'FxTag',
  props: { type: { type: String, default: 'default' } },
  setup(props, { slots }) {
    return () => h('span', { class: `fx-tag-${props.type}` }, slots.default?.())
  },
})

const FxAlertStub = defineComponent({
  name: 'FxAlert',
  props: {
    type: { type: String, required: true },
    title: { type: String, default: '' },
  },
  setup(props, { slots }) {
    return () =>
      h(
        'div',
        { role: props.type === 'error' ? 'alert' : 'status', class: `fx-alert-${props.type}` },
        [slots.default?.(), slots.actions?.()],
      )
  },
})

const FxButtonStub = defineComponent({
  name: 'FxButton',
  props: {
    disabled: { type: Boolean, default: false },
    loading: { type: Boolean, default: false },
    type: { type: String, default: 'default' },
  },
  emits: ['click'],
  setup(props, { slots, emit, attrs }) {
    const isDisabled = computed(() => props.disabled || props.loading)
    return () =>
      h(
        'button',
        {
          ...attrs,
          type: 'button',
          disabled: isDisabled.value,
          onClick: () => {
            if (!isDisabled.value) emit('click')
          },
        },
        slots.default?.(),
      )
  },
})

function mountStorefront() {
  return mount(StorefrontScreen, {
    global: {
      stubs: {
        NuxtLink: NuxtLinkStub,
        FxSelect: FxSelectStub,
        InputNumber: FxInputNumberStub,
        Tag: FxTagStub,
        FxAlert: FxAlertStub,
        FxButton: FxButtonStub,
      },
    },
  })
}

async function settleDebounce(ms = 300) {
  await vi.advanceTimersByTimeAsync(ms)
  await flushPromises()
}

beforeEach(() => {
  vi.useFakeTimers()
  mockState.stateMap.clear()
  idempotencyCounter.value = 0
  sessionMock.logout.mockReset().mockResolvedValue(undefined)
  shellMock.resetShell.mockReset()
  sessionMock.identity = null
  sessionMock.accounts = []
  sessionMock.activeAccountId = null
  sessionMock.activeCompanyId = null
  sessionMock.activeRoleId = null
  sessionMock.sessionEpoch = 0
  sessionMock.contextEpoch = 0
  reactiveSession = createReactiveSession()
  mockState.storefrontApi = {
    catalog: vi.fn().mockResolvedValue(catalogFixture),
    preview: vi.fn().mockImplementation((c: StorefrontCart) => Promise.resolve(buildQuoteForCart(c))),
    place: vi.fn().mockImplementation((c: StorefrontCart) => Promise.resolve(createOrderForCart(c))),
    history: vi.fn().mockResolvedValue({ orders: [] }),
  }
})

afterEach(() => {
  vi.useRealTimers()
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
        cycle_discounts: { monthly, quarterly, annual },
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

describe('storefrontHelpers', () => {
  it('validates cart line count, min/max bounds, integers and step', () => {
    expect(validateCart({ billing_cycle: 'monthly', lines: [] }, catalogFixture)).toContain('хотя бы одну CRM')
    expect(
      validateCart({ billing_cycle: 'monthly', lines: Array(101).fill({ seats: 1 }) }, catalogFixture),
    ).toContain('100 CRM')
    expect(validateCart({ billing_cycle: 'monthly', lines: [{ seats: 0 }] }, catalogFixture)).toContain('Минимум 1')
    expect(validateCart({ billing_cycle: 'monthly', lines: [{ seats: 501 }] }, catalogFixture)).toContain('Максимум 500')
    expect(validateCart({ billing_cycle: 'monthly', lines: [{ seats: 1.5 }] }, catalogFixture)).toContain('целое число')
    expect(
      validateCart(
        { billing_cycle: 'monthly', lines: [{ seats: 3 }] },
        { ...catalogFixture, min_qty: 2, unit_step: 5 },
      ),
    ).toContain('шагом 5')
    expect(validateCart({ billing_cycle: 'annual', lines: [{ seats: 10 }, { seats: 2 }] }, catalogFixture)).toBeNull()
  })

  it('matches quotes strictly against cycle, manifest hash and per-line seats', () => {
    const q = buildQuoteForCart(cart)
    expect(quoteMatchesCart(q, cart, catalogFixture)).toBe(true)
    expect(quoteMatchesCart(q, { ...cart, billing_cycle: 'annual' }, catalogFixture)).toBe(false)
    expect(quoteMatchesCart(q, cart, { ...catalogFixture, manifest_sha256: 'f'.repeat(64) })).toBe(false)
    expect(quoteMatchesCart(q, { ...cart, lines: [{ seats: 10 }] }, catalogFixture)).toBe(false)
    expect(quoteMatchesCart(q, { ...cart, lines: [{ seats: 9 }, { seats: 3 }] }, catalogFixture)).toBe(false)
  })

  it('detects expired orders and formats payment states', () => {
    const now = Date.parse('2026-12-22T12:00:00Z')
    const expiredByStatus = { ...order, status: 'expired' as const }
    const expiredByTime = { ...order, status: 'quoted' as const, expires_at: pastExpiry }
    const paymentPending = { ...order, status: 'payment_pending' as const, expires_at: pastExpiry }
    const payable = { ...order, quote: { ...order.quote, payment_enabled: true } }

    expect(isOrderExpired(expiredByStatus, now)).toBe(true)
    expect(isOrderExpired(expiredByTime, now)).toBe(true)
    expect(isOrderExpired(paymentPending, now)).toBe(false)
    expect(getOrderStatusMeta(expiredByTime, now)).toMatchObject({ label: 'Расчёт истёк', expired: true })
    expect(getOrderPaymentState(order, now).label).toContain('Онлайн-оплата недоступна')
    expect(getOrderPaymentState(expiredByTime, now).label).toContain('Расчёт истёк')
    expect(getOrderPaymentState(paymentPending, now).label).toContain('Ожидает подтверждения оплаты')
    expect(getOrderPaymentState(payable, now).label).toBe('Готов к оплате')
    expect(totalSeats(cart)).toBe(13)
    expect(formatMoney(100000)).toContain('1')
  })

  it('maps HTTP errors (401/403/409/422/429/501/503) and network failures accurately', () => {
    expect(describeStorefrontError(new ApiError({ status: 401 }), 'fallback', 'order')).toMatchObject({
      status: 401,
      needsAuth: true,
      canRetrySameKey: false,
    })
    expect(
      describeStorefrontError(
        new ApiError({ status: 403, error_code: 'billing.verified_owner_required' }),
        'fallback',
        'history',
      ).message,
    ).toContain('Подтвердите адрес почты')
    expect(
      describeStorefrontError(new ApiError({ status: 403, error_code: 'rbac.denied' }), 'fallback', 'history').message,
    ).toContain('Недостаточно прав')
    expect(describeStorefrontError(new ApiError({ status: 409 }), 'fallback', 'order')).toMatchObject({
      status: 409,
      canRetrySameKey: true,
      suggestRefreshQuote: true,
    })
    expect(describeStorefrontError(new ApiError({ status: 422 }), 'fallback', 'quote').message).toContain('Проверьте')
    expect(describeStorefrontError(new ApiError({ status: 429 }), 'fallback', 'order').canRetrySameKey).toBe(true)
    expect(describeStorefrontError(new ApiError({ status: 501 }), 'fallback', 'payment').message).toContain('Онлайн-оплата')
    expect(describeStorefrontError(new ApiError({ status: 503 }), 'fallback', 'order').canRetrySameKey).toBe(true)
    expect(describeStorefrontError(new TypeError('Failed to fetch'), 'fallback', 'order')).toMatchObject({
      status: null,
      canRetrySameKey: true,
    })
  })

  it('creates distinct scope keys across identity, account, company, role and epochs', () => {
    const base = {
      identity: { id: 'u-1' },
      activeAccountId: 'a-1',
      activeCompanyId: 'c-1',
      activeRoleId: 'r-1',
      sessionEpoch: 1,
      contextEpoch: 0,
    }
    expect(createScopeKey(base)).not.toBe(createScopeKey({ ...base, activeCompanyId: 'c-2' }))
    expect(createScopeKey(base)).not.toBe(createScopeKey({ ...base, activeAccountId: 'a-2' }))
    expect(createScopeKey(base)).not.toBe(createScopeKey({ ...base, identity: { id: 'u-2' } }))
    expect(createScopeKey(base)).not.toBe(createScopeKey({ ...base, activeRoleId: 'r-2' }))
    expect(createScopeKey(base)).not.toBe(createScopeKey({ ...base, contextEpoch: 1 }))
  })
})

describe('StorefrontScreen (UI-41)', () => {
  it('shows offline notice when storefront API is absent', () => {
    mockState.storefrontApi = undefined
    const wrapper = mountStorefront()
    expect(wrapper.find('[data-test="offline-alert"]').exists()).toBe(true)
  })

  it('handles guest catalog, billing cycle switch, add/remove CRM lines and payment notice', async () => {
    const api = mockState.storefrontApi!
    const wrapper = mountStorefront()
    await settleDebounce(0)

    expect(api.history).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="tariff-composition"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="payment-disabled"]').text()).toContain('Онлайн-оплата пока недоступна')
    expect(wrapper.find('a[href="/login?redirect=/storefront"]').exists()).toBe(true)
    expect(wrapper.find('a[href="/register"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="order-history"]').exists()).toBe(false)

    // Switch billing cycle to quarterly then annual
    await wrapper.find('[data-test="billing-cycle"]').setValue('quarterly' as BillingCycle)
    await settleDebounce()
    expect(api.preview).toHaveBeenLastCalledWith({ billing_cycle: 'quarterly', lines: [{ seats: 1 }] })
    expect(wrapper.find('[data-test="quote-summary"]').text()).toContain('Итого за квартал')

    await wrapper.find('[data-test="billing-cycle"]').setValue('annual' as BillingCycle)
    await settleDebounce()
    expect(api.preview).toHaveBeenLastCalledWith({ billing_cycle: 'annual', lines: [{ seats: 1 }] })
    expect(wrapper.find('[data-test="quote-summary"]').text()).toContain('Итого за год')

    // Add a second CRM line and remove it
    await wrapper.find('[data-test="add-crm"]').trigger('click')
    await settleDebounce()
    expect(wrapper.findAll('[data-test="cart-line"]')).toHaveLength(2)
    expect(api.preview).toHaveBeenLastCalledWith({ billing_cycle: 'annual', lines: [{ seats: 1 }, { seats: 1 }] })

    await wrapper.find('button[aria-label="Удалить CRM 2"]').trigger('click')
    await settleDebounce()
    expect(wrapper.findAll('[data-test="cart-line"]')).toHaveLength(1)
  })

  it('prevents confirming a stale quote after seat change and blocks invalid quantities', async () => {
    reactiveSession.identity = { id: 'u-1' }
    reactiveSession.activeAccountId = 'acc-1'
    reactiveSession.activeCompanyId = 'cmp-1'
    reactiveSession.accounts = [{ account_id: 'acc-1', display_name: 'Север' }]
    const api = mockState.storefrontApi!
    const delayed = deferred<StorefrontQuote>()
    const wrapper = mountStorefront()
    await settleDebounce(0)

    const saveBtn = () => wrapper.find('[data-test="save-order"]')
    expect(saveBtn().attributes('disabled')).toBeUndefined()

    // Change seats to 5 and hold preview response
    api.preview.mockReturnValueOnce(delayed.promise)
    await wrapper.find('#crm-0').setValue('5')
    // Immediately after change, stale quote is cleared and submit is disabled
    expect(wrapper.find('[data-test="quote-summary"]').exists()).toBe(false)
    expect(saveBtn().attributes('disabled')).toBeDefined()

    await vi.advanceTimersByTimeAsync(250)
    await flushPromises()
    expect(saveBtn().attributes('disabled')).toBeDefined()

    // Resolve fresh quote for 5 seats
    delayed.resolve(buildQuoteForCart({ billing_cycle: 'monthly', lines: [{ seats: 5 }] }))
    await flushPromises()
    expect(wrapper.find('[data-test="quote-summary"]').text()).toContain('CRM 1 · 5 мест')
    expect(saveBtn().attributes('disabled')).toBeUndefined()

    // Invalid quantity (0) shows warning, does not call preview and keeps submit disabled
    const previewCallsBefore = api.preview.mock.calls.length
    await wrapper.find('#crm-0').setValue('0')
    await settleDebounce()
    expect(wrapper.find('[data-test="validation-error"]').exists()).toBe(true)
    expect(api.preview.mock.calls.length).toBe(previewCallsBefore)
    expect(saveBtn().attributes('disabled')).toBeDefined()
  })

  it('rejects mismatched preview response and supports local retry', async () => {
    const api = mockState.storefrontApi!
    api.preview
      .mockResolvedValueOnce(buildQuoteForCart({ billing_cycle: 'annual', lines: [{ seats: 1 }] }))
      .mockResolvedValueOnce(buildQuoteForCart({ billing_cycle: 'monthly', lines: [{ seats: 1 }] }))
    const wrapper = mountStorefront()
    await settleDebounce(0)

    expect(wrapper.find('[data-test="quote-error"]').text()).toContain('Условия расчёта изменились')
    await wrapper.find('[data-test="quote-error"] button').trigger('click')
    await settleDebounce(0)
    expect(wrapper.find('[data-test="quote-summary"]').exists()).toBe(true)
  })

  it.each([
    { activeCompanyId: 'company-b' },
    { activeAccountId: 'account-b' },
    { identity: { id: 'user-b' } },
    { activeRoleId: 'role-b' },
    { contextEpoch: 2 },
    { sessionEpoch: 2 },
  ])('binds a guest cart to the first signed-in scope and resets it on %j', async (change) => {
    const guest = mountStorefront()
    await settleDebounce()
    await guest.get('#crm-0').setValue('7')
    guest.unmount()

    reactiveSession.identity = { id: 'user-a' }
    reactiveSession.activeCompanyId = 'company-a'
    const owner = mountStorefront()
    await settleDebounce()
    expect((owner.get('#crm-0').element as HTMLInputElement).value).toBe('7')
    owner.unmount()

    Object.assign(reactiveSession, change)
    const next = mountStorefront()
    await settleDebounce()
    expect((next.get('#crm-0').element as HTMLInputElement).value).toBe('1')
    expect(mockState.storefrontApi!.preview).toHaveBeenLastCalledWith({
      billing_cycle: 'monthly', lines: [{ seats: 1 }],
    })
    next.unmount()
  })

  it('resets the mounted cart on a role change and an epoch change alone', async () => {
    reactiveSession.identity = { id: 'user-a' }
    const wrapper = mountStorefront()
    await settleDebounce()
    for (const change of [{ activeRoleId: 'new-role' }, { contextEpoch: 1 }]) {
      await wrapper.get('#crm-0').setValue('7')
      Object.assign(reactiveSession, change)
      await flushPromises()
      expect((wrapper.get('#crm-0').element as HTMLInputElement).value).toBe('1')
    }
    wrapper.unmount()
  })

  it.each(['new-quote', 'add-crm'])('uses receipt prices, expires orders and refreshes the catalog on %s', async action => {
    reactiveSession.identity = { id: 'user-a' }
    const input = { billing_cycle: 'monthly' as const, lines: [{ seats: 1 }] }
    const receipt = createOrderForCart(input, { expires_at: new Date(Date.now() + 2000).toISOString() })
    receipt.quote = {
      ...receipt.quote, manifest_sha256: 'd'.repeat(64),
      net_minor: 100000, vat_minor: 22000, gross_minor: 122000,
      lines: [{ ...receipt.quote.lines[0]!, net_minor: 100000, vat_minor: 22000, gross_minor: 122000 }],
    }
    const earlier = { ...order, expires_at: new Date(Date.now() + 1000).toISOString() }
    mockState.storefrontApi!.history.mockResolvedValue({ orders: [earlier] })
    mockState.storefrontApi!.place.mockResolvedValue(receipt)
    const wrapper = mountStorefront()
    await settleDebounce(0)
    const total = () => wrapper.get('.summary-total').text()
    expect(total()).toContain(formatMoney(buildQuoteForCart(input).gross_minor))
    await wrapper.get('[data-test="save-order"]').trigger('click')
    await flushPromises()
    expect(total()).toContain(formatMoney(receipt.quote.gross_minor))
    expect(wrapper.get('[data-test="saved-order"]').text()).toContain('Тариф изменился')
    await settleDebounce(1000)
    expect(wrapper.get('[data-test="saved-order"]').text()).toContain('действителен до')
    expect(wrapper.findAll('[data-test="history-order"]')[1]!.text()).toContain('Расчёт истёк')
    await settleDebounce(1000)
    expect(wrapper.get('[data-test="saved-order"]').text()).toContain('Расчёт истёк')
    expect(wrapper.get('[data-test="history-order"]').text()).toContain('Расчёт истёк')
    const catalog = { ...catalogFixture, manifest_sha256: receipt.quote.manifest_sha256 }
    mockState.storefrontApi!.catalog.mockResolvedValue(catalog)
    mockState.storefrontApi!.preview.mockImplementation((cart: StorefrontCart) =>
      buildQuoteForCart(cart, { manifest_sha256: catalog.manifest_sha256 }),
    )
    await wrapper.get(`[data-test="${action}"]`).trigger('click')
    await settleDebounce()
    expect(mockState.storefrontApi!.catalog).toHaveBeenCalledTimes(2)
    expect(wrapper.findAll('.summary-line')).toHaveLength(action === 'add-crm' ? 2 : 1)
    expect(wrapper.find('[data-test="saved-order"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('isolates orders and cart on company/account switch and ignores stale in-flight responses', async () => {
    reactiveSession.identity = { id: 'u-1' }
    reactiveSession.activeAccountId = 'acc-1'
    reactiveSession.activeCompanyId = 'cmp-1'
    reactiveSession.accounts = [
      { account_id: 'acc-1', display_name: 'Компания А' },
      { account_id: 'acc-2', display_name: 'Компания Б' },
    ]

    const api = mockState.storefrontApi!
    const companyAOrder = createOrderForCart(
      { billing_cycle: 'monthly', lines: [{ seats: 4 }] },
      { order_id: '01932164-74ea-75cf-90d8-aaaaaaaaaaaa' },
    )
    const companyBOrder = createOrderForCart(
      { billing_cycle: 'monthly', lines: [{ seats: 2 }] },
      { order_id: '01932164-74ea-75cf-90d8-bbbbbbbbbbbb' },
    )
    const companyAPlace = deferred<StorefrontOrder>()
    api.history
      .mockResolvedValueOnce({ orders: [companyAOrder] })
      .mockResolvedValueOnce({ orders: [companyBOrder] })
    api.place.mockReturnValueOnce(companyAPlace.promise)

    const wrapper = mountStorefront()
    await settleDebounce(0)

    expect(wrapper.find('[data-test="order-history"]').text()).toContain('История заказов (1)')
    expect(wrapper.find('a[href="/admin/billing"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Компания А')

    // Start order placement for company A
    await wrapper.find('#crm-0').setValue('3')
    await settleDebounce()
    await wrapper.find('[data-test="save-order"]').trigger('click')

    // Switch company (same identity, same accountId, new companyId)
    reactiveSession.activeCompanyId = 'cmp-2'
    reactiveSession.contextEpoch++
    await flushPromises()
    await settleDebounce()

    // Company A orders must not remain visible; cart resets to 1 seat
    expect((wrapper.find('#crm-0').element as HTMLInputElement).value).toBe('1')
    expect(wrapper.find('[data-test="order-history"]').text()).toContain('bbbbbbbb')
    expect(wrapper.find('[data-test="order-history"]').text()).not.toContain('aaaaaaaa')

    // Resolve stale company A place response — must be ignored!
    companyAPlace.resolve(companyAOrder)
    await flushPromises()
    expect(wrapper.find('[data-test="saved-order"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="order-history"]').text()).not.toContain('aaaaaaaa')
    expect(wrapper.find('[data-test="order-history"]').text()).toContain('bbbbbbbb')

    // Switch workspace/account while a slow history response from cmp-2 is in flight
    const slowHistory = deferred<{ orders: StorefrontOrder[] }>()
    api.history.mockReturnValueOnce(slowHistory.promise).mockResolvedValueOnce({ orders: [] })
    reactiveSession.activeCompanyId = 'cmp-3'
    reactiveSession.contextEpoch++
    await flushPromises()
    expect(wrapper.find('[data-test="order-history"]').text()).toContain('История заказов (0)')

    reactiveSession.activeAccountId = 'acc-2'
    reactiveSession.activeCompanyId = 'cmp-9'
    reactiveSession.contextEpoch++
    await flushPromises()
    await settleDebounce()

    // Late response from previous company must not pollute the new account
    slowHistory.resolve({ orders: [companyAOrder] })
    await flushPromises()

    expect(wrapper.find('[data-test="order-history"]').text()).toContain('История заказов (0)')
    expect(wrapper.find('[data-test="order-history"]').text()).not.toContain('aaaaaaaa')
    expect(wrapper.find('[data-test="order-history"]').text()).not.toContain('bbbbbbbb')
    expect(wrapper.text()).toContain('Компания Б')
  })

  it('clears all company data immediately on logout even when logout fails, and guards double-click', async () => {
    reactiveSession.identity = { id: 'u-1' }
    reactiveSession.activeAccountId = 'acc-1'
    reactiveSession.activeCompanyId = 'cmp-1'
    reactiveSession.accounts = [{ account_id: 'acc-1', display_name: 'Север' }]
    const api = mockState.storefrontApi!
    api.history.mockResolvedValueOnce({ orders: [order] })

    const logoutFlight = deferred<void>()
    sessionMock.logout.mockReturnValueOnce(logoutFlight.promise)

    const wrapper = mountStorefront()
    await settleDebounce(0)
    expect(wrapper.find('[data-test="order-history"]').text()).toContain('История заказов (1)')

    const logoutBtn = wrapper.find('[data-test="logout-button"]')
    await logoutBtn.trigger('click')
    await logoutBtn.trigger('click')
    expect(sessionMock.logout).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-test="order-history"]').exists()).toBe(false)

    logoutFlight.reject(new Error('network'))
    await flushPromises()
    expect(wrapper.find('[data-test="logout-error"]').exists()).toBe(true)
    expect(shellMock.resetShell).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-test="order-history"]').exists()).toBe(false)
  })

  it('handles 401/403/409/422/network errors with local retry, idempotency key reuse and double-click guard', async () => {
    reactiveSession.identity = { id: 'u-1' }
    reactiveSession.activeAccountId = 'acc-1'
    reactiveSession.activeCompanyId = 'cmp-1'
    const api = mockState.storefrontApi!

    // 403 unverified email on history, then 403 member without permissions, then 401
    api.history
      .mockRejectedValueOnce(new ApiError({ status: 403, error_code: 'billing.verified_owner_required' }))
      .mockRejectedValueOnce(new ApiError({ status: 403, error_code: 'rbac.denied' }))
      .mockRejectedValueOnce(new ApiError({ status: 401 }))
      .mockResolvedValueOnce({ orders: [] })

    const wrapper = mountStorefront()
    await settleDebounce(0)

    expect(wrapper.find('[data-test="history-error"]').text()).toContain('Подтвердите адрес почты')
    await wrapper.find('[data-test="history-error"] button').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="history-error"]').text()).toContain('Недостаточно прав')

    await wrapper.find('[data-test="history-error"] button').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="history-error"]').text()).toContain('Сессия истекла')
    expect(wrapper.find('[data-test="history-error"] a[href="/login?redirect=/storefront"]').exists()).toBe(true)

    await wrapper.find('[data-test="history-error"] button').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="history-error"]').exists()).toBe(false)

    // Network error -> retry uses SAME Idempotency-Key; 409 -> can refresh quote with NEW key
    const placeFlight = deferred<StorefrontOrder>()
    api.place
      .mockRejectedValueOnce(new TypeError('Failed to fetch'))
      .mockRejectedValueOnce(new ApiError({ status: 409 }))
      .mockReturnValueOnce(placeFlight.promise)

    await wrapper.find('[data-test="save-order"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="save-error"]').text()).toContain('Нет соединения')
    const firstKey = api.place.mock.calls[0]?.[1]

    // Retry same key
    await wrapper.find('[data-test="save-error"] button').trigger('click')
    await flushPromises()
    expect(api.place.mock.calls[1]?.[1]).toBe(firstKey)
    expect(wrapper.find('[data-test="save-error"]').text()).toContain('уже обрабатывается')

    // Click "Обновить расчёт" to reset key and fetch new quote
    const refreshBtn = wrapper
      .findAll('[data-test="save-error"] button')
      .find((b) => b.text().includes('Обновить расчёт'))!
    await refreshBtn.trigger('click')
    await settleDebounce()

    // Double-click guard while saving
    await wrapper.find('[data-test="save-order"]').trigger('click')
    await wrapper.find('[data-test="save-order"]').trigger('click')
    expect(api.place).toHaveBeenCalledTimes(3)
    const refreshedKey = api.place.mock.calls[2]?.[1]
    expect(refreshedKey).not.toBe(firstKey)

    // Resolve with expired order to verify warning state and "Новый расчёт" button
    placeFlight.resolve(createOrderForCart({ billing_cycle: 'monthly', lines: [{ seats: 1 }] }, { status: 'expired' }))
    await flushPromises()
    expect(wrapper.find('[data-test="saved-order"]').classes()).toContain('fx-alert-warning')
    expect(wrapper.find('[data-test="saved-order"]').text()).toContain('Расчёт истёк')
    expect(wrapper.find('[data-test="new-quote"]').exists()).toBe(true)
  })
})
