import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import {
  ReservationSheet,
  StockCount,
  type OrderReservationRow,
  type StockCountLine,
  type WarehouseStockRow,
} from '~/features/inventory'
import { clearServerQueryCache } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function getHeader(init: RequestInit | undefined, name: string): string | undefined {
  if (!init?.headers) return undefined
  if (init.headers instanceof Headers) {
    return init.headers.get(name) ?? undefined
  }
  if (Array.isArray(init.headers)) {
    const found = init.headers.find(([k]) => k.toLowerCase() === name.toLowerCase())
    return found?.[1]
  }
  const record = init.headers as Record<string, string>
  const key = Object.keys(record).find((k) => k.toLowerCase() === name.toLowerCase())
  return key ? record[key] : undefined
}

function seedSession(opts?: { companyId?: string; roleId?: string; accountId?: string }) {
  const session = useSessionStore()
  session.identity = {
    id: 'user-1',
    email: 'wh@example.test',
    name: 'Кладовщик',
    roles: ['warehouse'],
  } as any
  session.activeAccountId = opts?.accountId ?? 'acc-1'
  session.activeCompanyId = opts?.companyId ?? 'comp-1'
  session.activeRoleId = opts?.roleId ?? 'role-wh'
  return session
}

function sampleStock(): WarehouseStockRow[] {
  return [
    {
      itemId: 'sku-bolt',
      orderLineRef: 'line-bolt',
      warehouseId: 'wh-a',
      onHand: 10,
      available: 5,
      reserved: 5,
      incoming: 2,
      orderReserved: 5,
      ordered: 5,
      fulfilled: 0,
      plannedFulfillmentAt: '2026-12-25',
    },
    {
      itemId: 'sku-service',
      orderLineRef: 'line-service',
      warehouseId: 'wh-a',
      onHand: 0,
      available: 0,
      reserved: 0,
      incoming: 0,
      orderReserved: 0,
      isService: true,
    },
  ]
}

function sampleReservations(): OrderReservationRow[] {
  return [
    {
      id: 'res-active-ttl',
      itemId: 'sku-bolt',
      quantity: 3,
      status: 'active',
      reference: 'order:ord-1',
      expiresAt: '2099-01-01T00:00:00Z',
      hasAutomaticTtl: true,
    },
    {
      id: 'res-expired-ttl',
      itemId: 'sku-bolt',
      quantity: 2,
      status: 'active',
      reference: 'order:ord-1',
      expiresAt: '2020-01-01T00:00:00Z',
      hasAutomaticTtl: true,
    },
    {
      id: 'res-checkout',
      itemId: 'sku-bolt',
      quantity: 2,
      status: 'reserved',
      reference: 'checkout:chk-1',
      expiresAt: null,
      hasAutomaticTtl: false,
    },
  ]
}

function sampleCountLines(): StockCountLine[] {
  return [
    { lineNo: 1, variantId: 'var-a', unit: 'шт', expectedOnHand: 10, counted: '' },
    { lineNo: 2, variantId: 'var-b', unit: 'шт', expectedOnHand: 4, counted: '0' },
    { lineNo: 3, variantId: 'var-svc', unit: 'усл', expectedOnHand: 0, counted: '', isService: true },
  ]
}

describe('UI-50 ReservationSheet', () => {
  let fetchMock: ReturnType<typeof vi.fn>

  beforeEach(() => {
    setActivePinia(createPinia())
    clearServerQueryCache()
    document.cookie = 'XSRF-TOKEN=xsrf-test-token; path=/'
    fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
    document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/'
  })

  it('sends context headers, XSRF token, query params, AbortSignal and Idempotency-Key', async () => {
    const session = seedSession({ companyId: 'comp-42', roleId: 'role-ops' })
    fetchMock.mockResolvedValueOnce(
      jsonResponse({
        orderId: 'ord-1',
        warehouseId: 'wh-a',
        state: 'reconciled',
        stock: sampleStock(),
        reservation: null,
      }),
    )

    const wrapper = mount(ReservationSheet, {
      props: {
        storeId: 'store-1',
        channelId: 'ch-1',
        orderId: 'ord-1',
        quoteId: 'quote-77',
        warehouseId: 'wh-a',
        expectedVersion: 3,
        stock: sampleStock(),
        reservations: sampleReservations(),
      },
    })

    expect(wrapper.text()).toContain('По предложению quote-77')
    expect(wrapper.text()).toContain('Истёк')
    expect(wrapper.text()).toContain('Предварительный до 2099-01-01T00:00:00Z')
    expect(wrapper.text()).toContain('Резерв checkout (без авто-TTL)')

    const reconcileBtn = wrapper.findAll('button').find((b) => b.text() === 'Сверить остаток')!
    await reconcileBtn.trigger('click')
    await flushPromises()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(url).toContain('/api/v1/commerce/orders/ord-1/reconcile-stock')
    expect(url).toContain('store_id=store-1')
    expect(url).toContain('channel_id=ch-1')
    expect(init.method).toBe('POST')
    expect(init.credentials).toBe('include')
    expect(init.cache).toBe('no-store')
    expect(init.signal).toBeInstanceOf(AbortSignal)
    expect(getHeader(init, 'FlexCrm-Company-Id')).toBe(session.activeCompanyId)
    expect(getHeader(init, 'FlexCrm-Active-Role')).toBe(session.activeRoleId)
    expect(getHeader(init, 'X-XSRF-TOKEN')).toBe('xsrf-test-token')
    expect(getHeader(init, 'Idempotency-Key')).toBeTruthy()
    expect(wrapper.emitted('reconciled')).toHaveLength(1)
  })

  it('supports reserve by quote/order and partial shipment (fulfill)', async () => {
    seedSession()
    fetchMock
      .mockResolvedValueOnce(
        jsonResponse({
          state: 'succeeded',
          action: 'reserve',
          stock: [
            {
              itemId: 'sku-bolt',
              warehouseId: 'wh-a',
              onHand: 10,
              available: 3,
              reserved: 7,
              incoming: 2,
              orderReserved: 7,
            },
          ],
        }),
      )
      .mockResolvedValueOnce(
        jsonResponse({
          state: 'succeeded',
          action: 'fulfill',
          fulfillmentId: 'ful-1',
          stock: [
            {
              itemId: 'sku-bolt',
              warehouseId: 'wh-a',
              onHand: 8,
              available: 3,
              reserved: 5,
              incoming: 2,
              orderReserved: 5,
            },
          ],
        }),
      )

    const wrapper = mount(ReservationSheet, {
      props: {
        storeId: 'store-1',
        channelId: 'ch-1',
        orderId: 'ord-2',
        quoteId: 'quote-9',
        warehouseId: 'wh-a',
        expectedVersion: 1,
        stock: [
          {
            itemId: 'sku-bolt',
            orderLineRef: 'line-1',
            warehouseId: 'wh-a',
            onHand: 10,
            available: 5,
            reserved: 5,
            incoming: 2,
            orderReserved: 5,
            ordered: 7,
            fulfilled: 0,
          },
        ],
      },
    })

    const qtyInput = wrapper.find('input[aria-label="Количество по позиции sku-bolt"]')
    const ttlInput = wrapper.find('input[aria-label="Срок предварительного резерва"]')
    await qtyInput.setValue('7')
    await ttlInput.setValue('2026-12-30T12:00:00Z')
    await wrapper.findAll('button').find((b) => b.text() === 'Зарезервировать')!.trigger('click')
    await flushPromises()

    const reserveBody = JSON.parse(String(fetchMock.mock.calls[0][1].body))
    expect(reserveBody.action).toBe('reserve')
    expect(reserveBody.lines).toEqual([
      {
        orderLineRef: 'line-1',
        itemId: 'sku-bolt',
        quantity: 7,
        expiresAt: '2026-12-30T12:00:00Z',
      },
    ])
    expect(wrapper.text()).toContain('Резерв по заказу обновлён.')
    expect((qtyInput.element as HTMLInputElement).value).toBe('')

    // Partial shipment: 2 out of 7 ordered
    await qtyInput.setValue('2')
    await wrapper.findAll('button').find((b) => b.text() === 'Отгрузить')!.trigger('click')
    await flushPromises()

    const fulfillBody = JSON.parse(String(fetchMock.mock.calls[1][1].body))
    expect(fulfillBody.action).toBe('fulfill')
    expect(fulfillBody.lines).toEqual([
      { orderLineRef: 'line-1', itemId: 'sku-bolt', quantity: 2 },
    ])
    expect(wrapper.text()).toContain('Отгрузка выполнена.')
    const cells = wrapper.findAll('tbody tr td')
    expect(cells[1]!.text()).toBe('8') // onHand updated
    expect(cells[2]!.text()).toBe('3') // available updated
    expect(cells[3]!.text()).toBe('5') // reserved updated
    expect(wrapper.emitted('reconciled')).toHaveLength(2)
  })

  it('refuses insufficient stock and fractional quantities honestly without calling API', async () => {
    seedSession()
    const wrapper = mount(ReservationSheet, {
      props: {
        orderId: 'ord-3',
        warehouseId: 'wh-a',
        stock: [
          {
            itemId: 'sku-low',
            warehouseId: 'wh-a',
            onHand: 3,
            available: 2,
            reserved: 1,
            incoming: 0,
            orderReserved: 0,
            ordered: 5,
            fulfilled: 0,
          },
        ],
      },
    })

    const qtyInput = wrapper.find('input[aria-label="Количество по позиции sku-low"]')
    await qtyInput.setValue('4')
    await wrapper.findAll('button').find((b) => b.text() === 'Зарезервировать')!.trigger('click')
    expect(wrapper.find('[role="alert"]').text()).toContain('Недостаточно доступного остатка для резерва')
    expect(fetchMock).not.toHaveBeenCalled()

    await qtyInput.setValue('3')
    await wrapper.findAll('button').find((b) => b.text() === 'Отгрузить')!.trigger('click')
    expect(wrapper.find('[role="alert"]').text()).toContain('Недостаточно остатка для отгрузки')
    expect(fetchMock).not.toHaveBeenCalled()

    await qtyInput.setValue('1.5')
    await wrapper.findAll('button').find((b) => b.text() === 'Отгрузить')!.trigger('click')
    expect(wrapper.find('[role="alert"]').text()).toContain('целое неотрицательное количество')
    expect(fetchMock).not.toHaveBeenCalled()
  })

  it('allows fulfilling a service line without stock deduction', async () => {
    seedSession()
    fetchMock.mockResolvedValueOnce(jsonResponse({ state: 'succeeded', action: 'fulfill', stock: sampleStock() }))

    const wrapper = mount(ReservationSheet, {
      props: {
        orderId: 'ord-svc',
        warehouseId: 'wh-a',
        stock: sampleStock(),
      },
    })

    const svcInput = wrapper.find('input[aria-label="Количество по позиции sku-service"]')
    await svcInput.setValue('3')
    await wrapper.findAll('button').find((b) => b.text() === 'Отгрузить')!.trigger('click')
    await flushPromises()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const body = JSON.parse(String(fetchMock.mock.calls[0][1].body))
    expect(body.lines).toEqual([
      { orderLineRef: 'line-service', itemId: 'sku-service', quantity: 3, isService: true },
    ])
  })

  it('handles release_remaining uncertain state without declaring success', async () => {
    seedSession()
    fetchMock.mockResolvedValueOnce(
      jsonResponse({ state: 'uncertain', errorCode: 'operation.unconfirmed' }),
    )

    const wrapper = mount(ReservationSheet, {
      props: {
        orderId: 'ord-unc',
        warehouseId: 'wh-a',
        stock: sampleStock(),
      },
    })

    await wrapper.findAll('button').find((b) => b.text() === 'Снять остаток резерва')!.trigger('click')
    await flushPromises()

    expect(wrapper.find('[role="alert"]').text()).toContain('не подтверждён')
    expect(wrapper.text()).toContain('state: uncertain')
    expect(wrapper.emitted('reconciled')).toBeUndefined()
  })

  it('fails closed on 403 and hides stock/reservation data until queryScope changes', async () => {
    const session = seedSession()
    fetchMock.mockResolvedValueOnce(jsonResponse({ detail: 'Forbidden' }, 403))

    const wrapper = mount(ReservationSheet, {
      props: {
        orderId: 'ord-403',
        warehouseId: 'wh-a',
        stock: sampleStock(),
        reservations: sampleReservations(),
      },
    })

    await wrapper.findAll('button').find((b) => b.text() === 'Сверить остаток')!.trigger('click')
    await flushPromises()

    expect(wrapper.find('[role="alert"]').text()).toContain('Недостаточно прав')
    expect(wrapper.find('table').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('sku-bolt')
    expect(wrapper.text()).not.toContain('res-active-ttl')
    expect(wrapper.findAll('button').find((b) => b.text() === 'Отгрузить')).toBeUndefined()

    session.activeRoleId = 'role-admin'
    await nextTick()
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
  })

  it('preserves input and reuses Idempotency-Key across 409, 422 and network errors', async () => {
    seedSession()
    fetchMock
      .mockResolvedValueOnce(jsonResponse({ detail: 'Version conflict' }, 409))
      .mockResolvedValueOnce(jsonResponse({ detail: 'Invalid line' }, 422))
      .mockRejectedValueOnce(new TypeError('Failed to fetch'))
      .mockResolvedValueOnce(jsonResponse({ state: 'succeeded', stock: sampleStock() }))

    const wrapper = mount(ReservationSheet, {
      props: {
        orderId: 'ord-retry',
        warehouseId: 'wh-a',
        stock: sampleStock(),
      },
    })

    const qtyInput = wrapper.find('input[aria-label="Количество по позиции sku-bolt"]')
    const shipBtn = () => wrapper.findAll('button').find((b) => b.text() === 'Отгрузить')!

    await qtyInput.setValue('2')
    await shipBtn().trigger('click')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('Version conflict')
    expect(wrapper.text()).toContain('нажмите «Сверить остаток»')
    expect((qtyInput.element as HTMLInputElement).value).toBe('2')
    const key1 = getHeader(fetchMock.mock.calls[0][1], 'Idempotency-Key')

    await shipBtn().trigger('click')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('Invalid line')
    expect((qtyInput.element as HTMLInputElement).value).toBe('2')
    const key2 = getHeader(fetchMock.mock.calls[1][1], 'Idempotency-Key')

    await shipBtn().trigger('click')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('Сетевая ошибка')
    expect((qtyInput.element as HTMLInputElement).value).toBe('2')
    const key3 = getHeader(fetchMock.mock.calls[2][1], 'Idempotency-Key')

    await shipBtn().trigger('click')
    await flushPromises()
    const key4 = getHeader(fetchMock.mock.calls[3][1], 'Idempotency-Key')

    expect(key1).toBeTruthy()
    expect(key2).toBe(key1)
    expect(key3).toBe(key1)
    expect(key4).toBe(key1)
    expect((qtyInput.element as HTMLInputElement).value).toBe('')
  })

  it('aborts in-flight request and clears state on queryScope change', async () => {
    const session = seedSession({ companyId: 'comp-a' })
    let capturedSignal: AbortSignal | undefined
    let resolvePending!: (res: Response) => void
    fetchMock.mockImplementationOnce((_url: string, init: RequestInit) => {
      capturedSignal = init.signal as AbortSignal
      return new Promise<Response>((resolve) => {
        resolvePending = resolve
      })
    })

    const wrapper = mount(ReservationSheet, {
      props: {
        orderId: 'ord-scope',
        warehouseId: 'wh-a',
        stock: sampleStock(),
        reservations: sampleReservations(),
      },
    })

    await wrapper.findAll('button').find((b) => b.text() === 'Сверить остаток')!.trigger('click')
    expect(capturedSignal?.aborted).toBe(false)

    session.activeCompanyId = 'comp-b'
    session.invalidateContext()
    await nextTick()

    expect(capturedSignal?.aborted).toBe(true)
    expect(wrapper.text()).not.toContain('sku-bolt')
    expect(wrapper.text()).not.toContain('checkout:chk-1')

    resolvePending(jsonResponse({ state: 'reconciled', stock: sampleStock() }))
    await flushPromises()
    expect(wrapper.emitted('reconciled')).toBeUndefined()
    expect(wrapper.text()).not.toContain('sku-bolt')
  })
})

describe('UI-50 StockCount', () => {
  let fetchMock: ReturnType<typeof vi.fn>

  beforeEach(() => {
    setActivePinia(createPinia())
    clearServerQueryCache()
    document.cookie = 'XSRF-TOKEN=xsrf-count; path=/'
    fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
    document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/'
  })

  it('excludes services, distinguishes empty vs 0, and compares book vs actual stock', async () => {
    const session = seedSession({ companyId: 'comp-1', roleId: 'role-store' })
    fetchMock.mockResolvedValueOnce(
      jsonResponse({
        documentId: 'doc-1',
        version: 2,
        inventoryRevision: 'rev:abc123',
        discrepancies: [
          { lineNo: 1, variantId: 'var-a', expectedOnHand: 10, counted: 12, delta: 2, affectedReserved: 0 },
          { lineNo: 2, variantId: 'var-b', expectedOnHand: 4, counted: 0, delta: -4, affectedReserved: 2 },
        ],
      }),
    )

    const wrapper = mount(StockCount, {
      props: {
        storeId: 'store-1',
        channelId: 'ch-1',
        documentId: 'doc-1',
        version: 2,
        lines: sampleCountLines(),
      },
    })

    // Services excluded
    expect(wrapper.text()).toContain('Услуг')
    expect(wrapper.text()).toContain('Услуги исключены из пересчёта: 1')
    expect(wrapper.find('input[aria-label="Факт по строке 3"]').exists()).toBe(false)

    // Line 1 is empty ("Не заполнено"), line 2 is entered zero ("Ноль (0)", delta -4)
    expect(wrapper.text()).toContain('Не заполнено')
    expect(wrapper.text()).toContain('Ноль (0)')
    expect(wrapper.text()).toContain('-4')

    // Trying to preview with empty line 1 is refused
    await wrapper.findAll('button').find((b) => b.text() === 'Рассчитать расхождение')!.trigger('click')
    expect(wrapper.find('[role="alert"]').text()).toContain('0 отличается от пустого поля')
    expect(fetchMock).not.toHaveBeenCalled()

    // Enter fractional value -> refused
    const line1Input = wrapper.find('input[aria-label="Факт по строке 1"]')
    await line1Input.setValue('12.5')
    expect(wrapper.text()).toContain('Только целое ≥ 0')
    await wrapper.findAll('button').find((b) => b.text() === 'Рассчитать расхождение')!.trigger('click')
    expect(fetchMock).not.toHaveBeenCalled()

    // Valid integer -> sends preview with headers, AbortSignal, excluding services
    await line1Input.setValue('12')
    expect(wrapper.text()).toContain('+2')
    await wrapper.findAll('button').find((b) => b.text() === 'Рассчитать расхождение')!.trigger('click')
    await flushPromises()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit]
    expect(url).toContain('/api/v1/commerce/stock-documents/doc-1/preview-variance')
    expect(url).toContain('store_id=store-1')
    expect(url).toContain('channel_id=ch-1')
    expect(init.signal).toBeInstanceOf(AbortSignal)
    expect(getHeader(init, 'FlexCrm-Company-Id')).toBe(session.activeCompanyId)
    expect(getHeader(init, 'FlexCrm-Active-Role')).toBe(session.activeRoleId)
    expect(getHeader(init, 'X-XSRF-TOKEN')).toBe('xsrf-count')

    const body = JSON.parse(String(init.body))
    expect(body.expectedVersion).toBe(2)
    expect(body.lines).toEqual([
      { lineNo: 1, variantId: 'var-a', counted: 12 },
      { lineNo: 2, variantId: 'var-b', counted: 0 },
    ])

    const summary = wrapper.find('ul[aria-label="Сводка расхождений"]').text()
    expect(summary).toContain('var-a: учёт 10, факт 12, дельта +2')
    expect(summary).toContain('var-b: учёт 4, факт 0, дельта -4')
    expect(summary).toContain('затронуто резервов: 2')
  })

  it('supports sequential single-item counting mode skipping services', async () => {
    seedSession()
    const wrapper = mount(StockCount, {
      props: {
        documentId: 'doc-seq',
        lines: sampleCountLines(),
      },
    })

    await wrapper.findAll('button').find((b) => b.text() === 'По одной позиции')!.trigger('click')
    expect(wrapper.text()).toContain('Позиция 1 из 2')
    expect(wrapper.text()).toContain('var-a')
    expect(wrapper.text()).toContain('Не заполнено')

    await wrapper.find('input[aria-label="Факт по строке 1"]').setValue('10')
    await wrapper.findAll('button').find((b) => b.text() === 'Далее')!.trigger('click')

    expect(wrapper.text()).toContain('Позиция 2 из 2')
    expect(wrapper.text()).toContain('var-b')
    expect(wrapper.text()).toContain('Ноль (0)')
    expect(wrapper.text()).not.toContain('var-svc')

    await wrapper.findAll('button').find((b) => b.text() === 'Таблица')!.trigger('click')
    expect((wrapper.find('input[aria-label="Факт по строке 1"]').element as HTMLInputElement).value).toBe('10')
  })

  it('marks preview stale when counted values change after preview-variance', async () => {
    seedSession()
    fetchMock.mockResolvedValueOnce(
      jsonResponse({
        inventoryRevision: 'rev:1',
        discrepancies: [{ lineNo: 1, variantId: 'var-a', expectedOnHand: 10, counted: 10, delta: 0 }],
      }),
    )

    const wrapper = mount(StockCount, {
      props: {
        documentId: 'doc-stale',
        lines: [{ lineNo: 1, variantId: 'var-a', unit: 'шт', expectedOnHand: 10, counted: '10' }],
      },
    })

    await wrapper.findAll('button').find((b) => b.text() === 'Рассчитать расхождение')!.trigger('click')
    await flushPromises()

    const confirmBtn = () => wrapper.findAll('button').find((b) => b.text() === 'Подтвердить и провести')!
    expect(confirmBtn().attributes('disabled')).toBeUndefined()

    await wrapper.find('input[aria-label="Факт по строке 1"]').setValue('9')
    expect(wrapper.text()).toContain('Рассчитайте расхождение заново')
    expect(confirmBtn().attributes('disabled')).toBeDefined()
  })

  it('handles 409 concurrent movement, 422, network error preserving input and Idempotency-Key', async () => {
    seedSession()
    fetchMock
      .mockResolvedValueOnce(
        jsonResponse({
          inventoryRevision: 'rev:initial',
          discrepancies: [{ lineNo: 1, variantId: 'var-a', expectedOnHand: 10, counted: 8, delta: -2 }],
        }),
      )
      .mockRejectedValueOnce(new TypeError('Network down'))
      .mockResolvedValueOnce(jsonResponse({ detail: 'Validation failed' }, 422))
      .mockResolvedValueOnce(jsonResponse({ detail: 'Concurrent movement' }, 409))
      .mockResolvedValueOnce(
        jsonResponse({
          inventoryRevision: 'rev:updated',
          discrepancies: [{ lineNo: 1, variantId: 'var-a', expectedOnHand: 9, counted: 8, delta: -1 }],
        }),
      )
      .mockResolvedValueOnce(jsonResponse({ state: 'queued', operationId: 'op-1' }, 202))

    const wrapper = mount(StockCount, {
      props: {
        storeId: 'store-1',
        channelId: 'ch-1',
        documentId: 'doc-retry',
        version: 4,
        lines: [{ lineNo: 1, variantId: 'var-a', unit: 'шт', expectedOnHand: 10, counted: '8' }],
      },
    })

    const previewBtn = () => wrapper.findAll('button').find((b) => b.text() === 'Рассчитать расхождение')!
    const confirmBtn = () => wrapper.findAll('button').find((b) => b.text() === 'Подтвердить и провести')!
    const input = () => wrapper.find('input[aria-label="Факт по строке 1"]')

    await previewBtn().trigger('click')
    await flushPromises()

    // Network error
    await confirmBtn().trigger('click')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('Сетевая ошибка')
    expect((input().element as HTMLInputElement).value).toBe('8')
    const key1 = getHeader(fetchMock.mock.calls[1][1], 'Idempotency-Key')

    // 422
    await confirmBtn().trigger('click')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('Validation failed')
    expect((input().element as HTMLInputElement).value).toBe('8')
    const key2 = getHeader(fetchMock.mock.calls[2][1], 'Idempotency-Key')
    expect(key2).toBe(key1)

    // 409 concurrent movement -> requires re-preview
    await confirmBtn().trigger('click')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('параллельное движение')
    expect((input().element as HTMLInputElement).value).toBe('8')
    expect(confirmBtn().attributes('disabled')).toBeDefined()
    const key3 = getHeader(fetchMock.mock.calls[3][1], 'Idempotency-Key')
    expect(key3).toBe(key1)

    // Re-preview returns new inventoryRevision -> new Idempotency-Key, post succeeds
    await previewBtn().trigger('click')
    await flushPromises()
    expect(confirmBtn().attributes('disabled')).toBeUndefined()

    await confirmBtn().trigger('click')
    await flushPromises()
    const key4 = getHeader(fetchMock.mock.calls[5][1], 'Idempotency-Key')
    expect(key4).toBeTruthy()
    expect(key4).not.toBe(key1)
    expect(wrapper.emitted('posted')).toHaveLength(1)
  })

  it('fails closed on 403 and hides lines and variance summary until queryScope changes', async () => {
    const session = seedSession()
    fetchMock.mockResolvedValueOnce(jsonResponse({ detail: 'Forbidden' }, 403))

    const wrapper = mount(StockCount, {
      props: {
        documentId: 'doc-403',
        lines: sampleCountLines(),
      },
    })

    await wrapper.find('input[aria-label="Факт по строке 1"]').setValue('10')
    await wrapper.findAll('button').find((b) => b.text() === 'Рассчитать расхождение')!.trigger('click')
    await flushPromises()

    expect(wrapper.find('[role="alert"]').text()).toContain('Недостаточно прав')
    expect(wrapper.find('table').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('var-a')
    expect(wrapper.findAll('button').find((b) => b.text() === 'Рассчитать расхождение')).toBeUndefined()

    session.activeCompanyId = 'comp-other'
    await nextTick()
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
  })

  it('aborts in-flight preview and isolates state on queryScope change', async () => {
    const session = seedSession({ companyId: 'comp-1' })
    let capturedSignal: AbortSignal | undefined
    let resolvePending!: (res: Response) => void
    fetchMock.mockImplementationOnce((_url: string, init: RequestInit) => {
      capturedSignal = init.signal as AbortSignal
      return new Promise<Response>((resolve) => {
        resolvePending = resolve
      })
    })

    const wrapper = mount(StockCount, {
      props: {
        documentId: 'doc-iso',
        lines: [{ lineNo: 1, variantId: 'var-secret', unit: 'шт', expectedOnHand: 5, counted: '5' }],
      },
    })

    await wrapper.findAll('button').find((b) => b.text() === 'Рассчитать расхождение')!.trigger('click')
    expect(capturedSignal?.aborted).toBe(false)

    session.activeCompanyId = 'comp-2'
    session.invalidateContext()
    await nextTick()

    expect(capturedSignal?.aborted).toBe(true)
    expect(wrapper.text()).not.toContain('var-secret')

    resolvePending(
      jsonResponse({
        inventoryRevision: 'rev:stale',
        discrepancies: [{ lineNo: 1, variantId: 'var-secret', expectedOnHand: 5, counted: 5, delta: 0 }],
      }),
    )
    await flushPromises()
    expect(wrapper.find('ul[aria-label="Сводка расхождений"]').exists()).toBe(false)
  })

  it('handles uncertain post response without emitting posted', async () => {
    seedSession()
    fetchMock
      .mockResolvedValueOnce(
        jsonResponse({
          inventoryRevision: 'rev:u1',
          discrepancies: [{ lineNo: 1, variantId: 'var-a', expectedOnHand: 5, counted: 5, delta: 0 }],
        }),
      )
      .mockResolvedValueOnce(jsonResponse({ state: 'uncertain', operationId: 'op-u' }))

    const wrapper = mount(StockCount, {
      props: {
        documentId: 'doc-u',
        lines: [{ lineNo: 1, variantId: 'var-a', unit: 'шт', expectedOnHand: 5, counted: '5' }],
      },
    })

    await wrapper.findAll('button').find((b) => b.text() === 'Рассчитать расхождение')!.trigger('click')
    await flushPromises()
    await wrapper.findAll('button').find((b) => b.text() === 'Подтвердить и провести')!.trigger('click')
    await flushPromises()

    expect(wrapper.find('[role="alert"]').text()).toContain('не подтверждён')
    expect(wrapper.text()).toContain('state: uncertain')
    expect(wrapper.emitted('posted')).toBeUndefined()
  })
})
