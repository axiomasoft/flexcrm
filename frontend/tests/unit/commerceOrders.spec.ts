import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import {
  PaymentTimeline,
  StoreOrders,
  clampReturnableQty,
  formatOrderStatusLabel,
  isUncertainStatus,
  resolveSafeDealHref,
  subtractMinorClamped,
  type StoreOrderRow,
} from '~/features/commerce'
import { clearServerQueryCache, setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'

const ORDER_1 = '0193f1a0-0000-7000-8000-000000001001'
const ORDER_2 = '0193f1a0-0000-7000-8000-000000001002'
const STORE_1 = '0193f1a0-0000-7000-8000-000000002001'
const ATTEMPT_1 = '0193f1a0-0000-7000-8000-000000003001'
const OP_PAY_1 = '0193f1a0-0000-7000-8000-000000004001'
const LINE_1 = '0193f1a0-0000-7000-8000-000000005001'
const RETURN_1 = '0193f1a0-0000-7000-8000-000000006001'
const REF_1 = '0193f1a0-0000-7000-8000-000000007001'
const DEAL_1 = '0193f1a0-0000-7000-8000-000000008001'
const PAY_ID_1 = '0193f1a0-0000-7000-8000-000000009001'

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
    id: 'user-orders-1',
    email: 'orders@example.test',
    name: 'Менеджер заказов',
    roles: ['commerce_manager'],
  } as any
  session.activeAccountId = opts?.accountId ?? 'acc-1'
  session.activeCompanyId = opts?.companyId ?? 'comp-1'
  session.activeRoleId = opts?.roleId ?? 'role-manager'
  return session
}

function sampleOrders(): StoreOrderRow[] {
  return [
    {
      orderId: ORDER_1,
      orderNumber: 'ORD-1001',
      recipientName: 'Иван Петров',
      status: 'confirmed',
      goodsStatus: 'partially_shipped',
      moneyStatus: 'partially_paid',
      stockStatus: 'reserved',
      awaitingServerConfirmation: false,
      totalMinor: 150000,
      paidMinor: 100000,
      refundedMinor: 0,
      currency: 'RUB',
      storeId: STORE_1,
      paymentId: PAY_ID_1,
      dealId: DEAL_1,
      canViewDeal: true,
      createdAt: '2026-12-20T10:15:00Z',
      timeline: [
        {
          operationId: OP_PAY_1,
          attemptId: ATTEMPT_1,
          kind: 'payment',
          status: 'captured',
          amountMinor: 100000,
          currency: 'RUB',
          occurredAt: '2026-12-20T10:20:00Z',
        },
      ],
      returnableLines: [
        {
          orderLineId: LINE_1,
          title: 'Терминал оплаты',
          sku: 'TERM-1',
          shippedQuantity: 3,
          remainingReturnableQuantity: 2,
        },
      ],
    },
    {
      orderId: ORDER_2,
      orderNumber: 'ORD-1002',
      recipientName: 'ООО Вектор',
      status: 'confirmed',
      goodsStatus: 'awaiting_fulfillment',
      moneyStatus: 'uncertain',
      stockStatus: 'reserved',
      awaitingServerConfirmation: true,
      totalMinor: '900719925474099305',
      currency: 'RUB',
      storeId: STORE_1,
      dealId: DEAL_1,
      canViewDeal: false,
      createdAt: '2026-12-21T12:00:00Z',
      timeline: [
        {
          operationId: '0193f1a0-0000-7000-8000-000000004099',
          attemptId: ATTEMPT_1,
          kind: 'payment',
          status: 'uncertain',
          amountMinor: '900719925474099305',
          currency: 'RUB',
          occurredAt: '2026-12-21T12:05:00Z',
        },
      ],
    },
  ]
}

describe('UI-58: commerce order helpers', () => {
  it('computes exact BigInt balances beyond MAX_SAFE_INTEGER and clamps negatives', () => {
    expect(subtractMinorClamped('900719925474099305', '900719925474099300')).toBe('5')
    expect(subtractMinorClamped('1000', '700', '500')).toBe('0')
    expect(clampReturnableQty(-3)).toBe(0)
    expect(clampReturnableQty(2.9)).toBe(2)
    expect(clampReturnableQty(Number.NaN)).toBe(0)
  })

  it('recognizes uncertain statuses and renders safe Russian labels', () => {
    expect(isUncertainStatus('uncertain')).toBe(true)
    expect(isUncertainStatus('TIMEOUT')).toBe(true)
    expect(isUncertainStatus('pending_reconciliation')).toBe(true)
    expect(isUncertainStatus('captured')).toBe(false)
    expect(formatOrderStatusLabel('entry_status', 'uncertain')).toContain('Неизвестный исход')
    expect(formatOrderStatusLabel('money', 'partially_paid')).toBe('Оплачен частично')
  })

  it('gates deal links on canViewDeal and avoids legacy /crm/deals path', () => {
    expect(resolveSafeDealHref(DEAL_1, false, ORDER_1)).toBeNull()
    expect(resolveSafeDealHref('', true, ORDER_1)).toBeNull()
    const href = resolveSafeDealHref(DEAL_1, true, ORDER_1)
    expect(href).toBe(`/sales?deal=${DEAL_1}&order=${ORDER_1}`)
    expect(href).not.toContain('/crm/deals/')
  })
})

describe('UI-58: StoreOrders', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    clearServerQueryCache()
    setApiMode('mock')
    vi.restoreAllMocks()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('renders order list with recipient, exact BigInt totals, 3 separate statuses, uncertain badge, and safe deal links', () => {
    seedSession()
    const wrapper = mount(StoreOrders, {
      props: { orders: sampleOrders() },
    })

    const row1 = wrapper.get(`[data-testid="order-row-${ORDER_1}"]`)
    expect(row1.text()).toContain('ORD-1001')
    expect(row1.text()).toContain('Иван Петров')
    expect(row1.get('[data-testid="order-goods-status"]').attributes('data-status')).toBe('partially_shipped')
    expect(row1.get('[data-testid="order-money-status"]').attributes('data-status')).toBe('partially_paid')
    expect(row1.get('[data-testid="order-stock-status"]').attributes('data-status')).toBe('reserved')
    expect(row1.find('[data-testid="order-uncertain-badge"]').exists()).toBe(false)

    const dealLink = row1.get(`[data-testid="open-deal-${ORDER_1}"]`)
    expect(dealLink.attributes('href')).toBe(`/sales?deal=${DEAL_1}&order=${ORDER_1}`)
    expect(dealLink.attributes('href')).not.toContain('/crm/deals/')

    const row2 = wrapper.get(`[data-testid="order-row-${ORDER_2}"]`)
    expect(row2.text()).toContain('ООО Вектор')
    expect(row2.find('[data-testid="order-uncertain-badge"]').exists()).toBe(true)
    // canViewDeal=false must hide Sales link
    expect(row2.find(`[data-testid="open-deal-${ORDER_2}"]`).exists()).toBe(false)
    // BigInt precision preserved (.05 at the end)
    expect(row2.get('[data-testid="order-total"]').text()).toMatch(/05/)
  })

  it('filters orders by search query and uncertain status', async () => {
    seedSession()
    const wrapper = mount(StoreOrders, {
      props: { orders: sampleOrders() },
    })

    await wrapper.get('[data-testid="orders-status-filter"]').setValue('uncertain')
    expect(wrapper.find(`[data-testid="order-row-${ORDER_1}"]`).exists()).toBe(false)
    expect(wrapper.find(`[data-testid="order-row-${ORDER_2}"]`).exists()).toBe(true)

    await wrapper.get('[data-testid="orders-status-filter"]').setValue('')
    await wrapper.get('[data-testid="orders-search-input"]').setValue('Петров')
    expect(wrapper.find(`[data-testid="order-row-${ORDER_1}"]`).exists()).toBe(true)
    expect(wrapper.find(`[data-testid="order-row-${ORDER_2}"]`).exists()).toBe(false)
  })

  it('opens PaymentTimeline, closes on Escape, and restores focus to trigger button', async () => {
    seedSession()
    const wrapper = mount(StoreOrders, {
      attachTo: document.body,
      props: { orders: sampleOrders() },
    })

    const trigger = wrapper.get(`[data-testid="open-timeline-${ORDER_1}"]`)
    await trigger.trigger('click')
    expect(wrapper.find('[data-testid="payment-timeline"]').exists()).toBe(true)

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await nextTick()
    expect(wrapper.find('[data-testid="payment-timeline"]').exists()).toBe(false)
    expect(document.activeElement).toBe(trigger.element)
    wrapper.unmount()
  })

  it('shows honest disconnected notice in mock mode without calling fetch', async () => {
    seedSession()
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(StoreOrders, {
      props: { autoLoad: true },
    })
    await flushPromises()

    expect(fetchMock).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="store-orders-disconnected"]').exists()).toBe(true)
  })

  it('enforces 403 fail-closed and clears orders on forbidden response', async () => {
    setApiMode('live')
    seedSession()
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(jsonResponse({ detail: 'secret' }, 403)))

    const wrapper = mount(StoreOrders, {
      props: { autoLoad: true },
    })
    await flushPromises()

    expect(wrapper.find('[data-testid="store-orders-forbidden"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="store-orders-list"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('secret')
    expect(wrapper.emitted('forbidden')).toBeTruthy()
  })

  it('isolates state and aborts in-flight fetch on queryScope change', async () => {
    setApiMode('live')
    const session = seedSession({ companyId: 'comp-1' })

    const signals: AbortSignal[] = []
    let resolveFirst!: (res: Response) => void
    const fetchMock = vi.fn().mockImplementation((_url: string, init?: RequestInit) => {
      if (init?.signal) signals.push(init.signal)
      if (signals.length === 1) {
        return new Promise<Response>((resolve) => {
          resolveFirst = resolve
        })
      }
      return Promise.resolve(jsonResponse({
        orders: [
          {
            orderId: ORDER_2,
            orderNumber: 'ORD-COMP-2',
            status: 'confirmed',
            totalGrossMinor: 50000,
            currency: 'RUB',
            createdAt: '2026-12-22T09:00:00Z',
          },
        ],
      }))
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(StoreOrders, {
      props: { autoLoad: true },
    })
    await nextTick()
    await wrapper.get('[data-testid="orders-search-input"]').setValue('old-filter')

    expect(signals.length).toBe(1)
    expect(getHeader(fetchMock.mock.calls[0]?.[1], 'FlexCrm-Company-Id')).toBe('comp-1')

    session.activeCompanyId = 'comp-2'
    await flushPromises()

    expect(signals[0]?.aborted).toBe(true)
    expect((wrapper.get('[data-testid="orders-search-input"]').element as HTMLInputElement).value).toBe('')
    expect(wrapper.find(`[data-testid="order-row-${ORDER_2}"]`).exists()).toBe(true)

    // Stale first response must be ignored
    resolveFirst(jsonResponse({
      orders: [
        {
          orderId: ORDER_1,
          orderNumber: 'ORD-STALE-1',
          status: 'confirmed',
          totalGrossMinor: 10000,
          currency: 'RUB',
          createdAt: '2026-12-20T09:00:00Z',
        },
      ],
    }))
    await flushPromises()

    expect(wrapper.text()).not.toContain('ORD-STALE-1')
    expect(wrapper.text()).toContain('ORD-COMP-2')
  })
})

describe('UI-58: PaymentTimeline', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    clearServerQueryCache()
    setApiMode('live')
    vi.restoreAllMocks()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('retries payment with the exact same Idempotency-Key after network loss and preserves input', async () => {
    seedSession()
    const fetchMock = vi.fn()
      .mockRejectedValueOnce(new TypeError('Failed to fetch'))
      .mockResolvedValueOnce(jsonResponse({
        operationId: '0193f1a0-0000-7000-8000-000000004055',
        orderId: ORDER_1,
        storeId: STORE_1,
        paymentId: PAY_ID_1,
        attemptId: ATTEMPT_1,
        method: 'card',
        paymentStatus: 'requires_action',
        awaitingServerConfirmation: true,
      }, 201))
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(PaymentTimeline, {
      props: {
        orderId: ORDER_1,
        orderNumber: 'ORD-1001',
        goodsStatus: 'confirmed',
        moneyStatus: 'partially_paid',
        stockStatus: 'reserved',
        totalMinor: 150000,
        paidMinor: 100000,
        currency: 'RUB',
        storeId: STORE_1,
      },
    })

    const amountInput = wrapper.get('[data-testid="payment-amount-input"]')
    expect((amountInput.element as HTMLInputElement).value).toBe('500.00')

    await wrapper.get('[data-testid="payment-form"]').trigger('submit')
    await flushPromises()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const firstKey = getHeader(fetchMock.mock.calls[0]?.[1], 'Idempotency-Key')
    expect(firstKey).toBeTruthy()
    expect(wrapper.find('[data-testid="payment-error"]').exists()).toBe(true)
    expect((amountInput.element as HTMLInputElement).value).toBe('500.00')
    expect(wrapper.get('[data-testid="payment-idempotency-key"]').text()).toContain(firstKey!)

    // Retry must send identical Idempotency-Key and integer minor amount
    await wrapper.get('[data-testid="payment-form"]').trigger('submit')
    await flushPromises()

    expect(fetchMock).toHaveBeenCalledTimes(2)
    const secondKey = getHeader(fetchMock.mock.calls[1]?.[1], 'Idempotency-Key')
    expect(secondKey).toBe(firstKey)
    const body = JSON.parse(String(fetchMock.mock.calls[1]?.[1]?.body))
    expect(body.amountMinor).toBe(50000)
    expect(wrapper.find('[data-testid="awaiting-confirmation"]').exists()).toBe(true)
  })

  it('blocks duplicate payment on uncertain outcome and reconciles in-place without duplicating', async () => {
    seedSession()
    const fetchMock = vi.fn().mockResolvedValue(jsonResponse({
      operationId: OP_PAY_1,
      orderId: ORDER_1,
      attemptId: ATTEMPT_1,
      amountMinor: 50000,
      currency: 'RUB',
      paymentStatus: 'captured',
      goodsStatus: 'awaiting_fulfillment',
      stockStatus: 'reserved',
      awaitingServerConfirmation: false,
    }))
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(PaymentTimeline, {
      props: {
        orderId: ORDER_1,
        goodsStatus: 'awaiting_fulfillment',
        moneyStatus: 'uncertain',
        stockStatus: 'reserved',
        totalMinor: 50000,
        currency: 'RUB',
        storeId: STORE_1,
        entries: [
          {
            operationId: OP_PAY_1,
            attemptId: ATTEMPT_1,
            kind: 'payment',
            status: 'uncertain',
            amountMinor: 50000,
            currency: 'RUB',
            occurredAt: '2026-12-21T12:00:00Z',
          },
        ],
      },
    })

    expect(wrapper.find('[data-testid="uncertain-banner"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="entry-uncertain-badge"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="payment-blocked-uncertain"]').exists()).toBe(true)
    expect((wrapper.get('[data-testid="payment-submit-btn"]').element as HTMLButtonElement).disabled).toBe(true)

    // Reconcile twice -> both calls are read-only GET, only 1 timeline entry remains
    await wrapper.get(`[data-testid="reconcile-entry-${OP_PAY_1}"]`).trigger('click')
    await flushPromises()
    await wrapper.get(`[data-testid="reconcile-entry-${OP_PAY_1}"]`).trigger('click')
    await flushPromises()

    expect(fetchMock).toHaveBeenCalledTimes(2)
    expect(fetchMock.mock.calls[0]?.[0]).toContain(`/api/v1/commerce/orders/${ORDER_1}/payments/${ATTEMPT_1}`)
    expect(fetchMock.mock.calls[0]?.[1]?.method).toBe('GET')
    expect(wrapper.findAll('[data-testid^="timeline-entry-"]')).toHaveLength(1)
    expect(wrapper.find('[data-testid="uncertain-banner"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="awaiting-confirmation"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="money-status"]').attributes('data-status')).toBe('paid')
  })

  it('performs partial refund with inline confirmation (no window.confirm), preserves input on 409/422, and retries with same key & returnRequestRef', async () => {
    seedSession()
    const originalConfirmDescriptor = Object.getOwnPropertyDescriptor(window, 'confirm')
    const confirmSpy = vi.fn(() => {
      throw new Error('window.confirm must never be called')
    })
    Object.defineProperty(window, 'confirm', {
      value: confirmSpy,
      configurable: true,
      writable: true,
    })
    try {

    const fetchMock = vi.fn()
      .mockResolvedValueOnce(jsonResponse({ detail: 'Лимит возврата изменился' }, 409))
      .mockResolvedValueOnce(jsonResponse({
        return: {
          operationId: '0193f1a0-0000-7000-8000-000000004111',
          returnId: RETURN_1,
          status: 'requested',
        },
        refund: {
          operationId: '0193f1a0-0000-7000-8000-000000004112',
          refundId: '0193f1a0-0000-7000-8000-000000004113',
          amountMinor: 25000,
          currency: 'RUB',
          refundStatus: 'pending',
        },
        goodsStatus: 'return_requested',
        moneyStatus: 'refund_pending',
        stockStatus: 'awaiting_receipt',
      }, 201))
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(PaymentTimeline, {
      props: {
        orderId: ORDER_1,
        goodsStatus: 'shipped',
        moneyStatus: 'paid',
        stockStatus: 'shipped',
        totalMinor: 100000,
        paidMinor: 100000,
        refundedMinor: 10000,
        currency: 'RUB',
        paymentId: PAY_ID_1,
        returnableLines: [
          {
            orderLineId: LINE_1,
            title: 'Терминал оплаты',
            shippedQuantity: 3,
            remainingReturnableQuantity: 2,
          },
        ],
      },
    })

    // Excess quantity blocked before request
    await wrapper.get(`[data-testid="refund-qty-${LINE_1}"]`).setValue('5')
    await wrapper.get('[data-testid="refund-reason-input"]').setValue('Брак корпуса')
    await wrapper.get('[data-testid="refund-form"]').trigger('submit')
    expect(wrapper.get('[data-testid="refund-error"]').text()).toContain('превышает доступный остаток')
    expect(fetchMock).not.toHaveBeenCalled()

    // Excess amount blocked before request (remaining refundable is 900.00 RUB)
    await wrapper.get(`[data-testid="refund-qty-${LINE_1}"]`).setValue('1')
    await wrapper.get('[data-testid="refund-amount-input"]').setValue('950.00')
    await wrapper.get('[data-testid="refund-form"]').trigger('submit')
    expect(wrapper.get('[data-testid="refund-error"]').text()).toContain('превышает доступный остаток')
    expect(fetchMock).not.toHaveBeenCalled()

    // Valid partial refund opens inline confirmation panel (without window.confirm)
    await wrapper.get('[data-testid="refund-amount-input"]').setValue('250.00')
    await wrapper.get('[data-testid="refund-form"]').trigger('submit')
    expect(confirmSpy).not.toHaveBeenCalled()

    const confirmPanel = wrapper.get('[data-testid="refund-confirm-panel"]')
    expect(confirmPanel.text()).toContain('RUB')
    expect(confirmPanel.text()).toContain('250,00')
    const reqRef = wrapper.get('[data-testid="refund-request-ref"]').text().trim()
    expect(reqRef).toMatch(/^[0-9a-f-]{36}$/)

    // First submit returns 409 -> input, ref and idempotency key preserved
    await wrapper.get('[data-testid="refund-confirm-btn"]').trigger('click')
    await flushPromises()
    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(wrapper.get('[data-testid="refund-error"]').text()).toContain('Лимит возврата изменился')
    expect((wrapper.get('[data-testid="refund-amount-input"]').element as HTMLInputElement).value).toBe('250.00')
    expect((wrapper.get('[data-testid="refund-reason-input"]').element as HTMLInputElement).value).toBe('Брак корпуса')
    expect(wrapper.get('[data-testid="refund-request-ref"]').text().trim()).toBe(reqRef)

    const firstKey = getHeader(fetchMock.mock.calls[0]?.[1], 'Idempotency-Key')
    expect(firstKey).toBeTruthy()

    // Retry reuses exact same Idempotency-Key and returnRequestRef
    await wrapper.get('[data-testid="refund-confirm-btn"]').trigger('click')
    await flushPromises()
    expect(fetchMock).toHaveBeenCalledTimes(2)
    expect(getHeader(fetchMock.mock.calls[1]?.[1], 'Idempotency-Key')).toBe(firstKey)
    const secondBody = JSON.parse(String(fetchMock.mock.calls[1]?.[1]?.body))
    expect(secondBody.returnRequestRef).toBe(reqRef)
    expect(secondBody.refundAmountMinor).toBe(25000)
    expect(confirmSpy).not.toHaveBeenCalled()

    // Remaining returnable quantity decremented from 2 -> 1
    expect(wrapper.get(`[data-testid="returnable-line-${LINE_1}"]`).text()).toContain('Доступно к возврату: 1')
    expect(wrapper.get('[data-testid="goods-status"]').attributes('data-status')).toBe('return_requested')
    } finally {
      if (originalConfirmDescriptor) {
        Object.defineProperty(window, 'confirm', originalConfirmDescriptor)
      } else {
        delete (window as unknown as Record<string, unknown>).confirm
      }
    }
  })

  it('supports receiving an open return into restock without window.confirm', async () => {
    seedSession()
    const fetchMock = vi.fn().mockResolvedValue(jsonResponse({
      returnId: RETURN_1,
      placement: 'restock',
      goodsStatus: 'returned',
      stockStatus: 'restocked',
    }))
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(PaymentTimeline, {
      props: {
        orderId: ORDER_1,
        goodsStatus: 'return_requested',
        moneyStatus: 'paid',
        stockStatus: 'awaiting_receipt',
        currency: 'RUB',
        returns: [
          {
            returnId: RETURN_1,
            orderId: ORDER_1,
            returnRequestRef: REF_1,
            status: 'requested',
            reason: 'Отказ клиента',
            lines: [{ orderLineId: LINE_1, quantity: 1, reason: 'Отказ клиента' }],
          },
        ],
      },
    })

    await wrapper.get(`[data-testid="receive-open-${RETURN_1}"]`).trigger('click')
    await wrapper.get('[data-testid="receive-placement-select"]').setValue('restock')
    await wrapper.get(`[data-testid="receive-confirm-${RETURN_1}"]`).trigger('click')
    await flushPromises()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(fetchMock.mock.calls[0]?.[0]).toContain(`/returns/${RETURN_1}/receive`)
    expect(getHeader(fetchMock.mock.calls[0]?.[1], 'Idempotency-Key')).toBeTruthy()
    expect(wrapper.get('[data-testid="stock-status"]').attributes('data-status')).toBe('restocked')
  })

  it('fails closed on 403 and wipes sensitive entries and forms', async () => {
    seedSession()
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(jsonResponse({ detail: 'hidden-reason' }, 403)))

    const wrapper = mount(PaymentTimeline, {
      props: {
        orderId: ORDER_1,
        goodsStatus: 'confirmed',
        moneyStatus: 'pending',
        stockStatus: 'reserved',
        totalMinor: 50000,
        currency: 'RUB',
        storeId: STORE_1,
        entries: [
          {
            operationId: OP_PAY_1,
            attemptId: ATTEMPT_1,
            kind: 'payment',
            status: 'uncertain',
            amountMinor: 50000,
            currency: 'RUB',
            occurredAt: '2026-12-21T12:00:00Z',
          },
        ],
      },
    })

    await wrapper.get(`[data-testid="reconcile-entry-${OP_PAY_1}"]`).trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="payment-timeline-forbidden"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="timeline-entries"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="payment-form"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('hidden-reason')
    expect(wrapper.emitted('forbidden')).toBeTruthy()
  })

  it('resets drafts, errors, and forbidden state when queryScope changes', async () => {
    const session = seedSession({ companyId: 'comp-1' })
    const wrapper = mount(PaymentTimeline, {
      props: {
        orderId: ORDER_1,
        goodsStatus: 'confirmed',
        moneyStatus: 'paid',
        stockStatus: 'shipped',
        paidMinor: 50000,
        currency: 'RUB',
        returnableLines: [
          { orderLineId: LINE_1, title: 'Позиция', shippedQuantity: 2, remainingReturnableQuantity: 2 },
        ],
      },
    })

    await wrapper.get(`[data-testid="refund-qty-${LINE_1}"]`).setValue('1')
    await wrapper.get('[data-testid="refund-reason-input"]').setValue('Черновик компании 1')
    await wrapper.get('[data-testid="refund-form"]').trigger('submit')
    expect(wrapper.find('[data-testid="refund-confirm-panel"]').exists()).toBe(true)

    session.activeCompanyId = 'comp-2'
    await nextTick()

    expect(wrapper.find('[data-testid="refund-confirm-panel"]').exists()).toBe(false)
    expect((wrapper.get('[data-testid="refund-reason-input"]').element as HTMLInputElement).value).toBe('')
    expect((wrapper.get(`[data-testid="refund-qty-${LINE_1}"]`).element as HTMLInputElement).value).toBe('')
  })
})
