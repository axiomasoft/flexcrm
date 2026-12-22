import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { nextTick } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import {
  QuoteSheet,
  computePriceDeltaMinor,
  computeQuoteLineMoney,
  computeQuoteTotals,
  hasQuotePriceDrift,
  isExactPositiveIntegerQty,
  parsePositiveIntegerQty,
  toQuoteMinorBigInt,
  type DealQuoteState,
  type QuoteLineDraft,
  type QuoteVersionSummary,
} from '~/features/commerce'
import { useSessionStore } from '~/stores/session.store'

vi.mock('~/components/ui/controls', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  const FxSelect = def({
    name: 'FxSelect',
    inheritAttrs: true,
    props: {
      value: { type: [String, Number], default: null },
      options: { type: Array, default: () => [] },
      placeholder: { type: String, default: '' },
      disabled: Boolean,
    },
    emits: ['update:value'],
    setup(props, { emit, attrs }) {
      return () =>
        create(
          'select',
          {
            ...attrs,
            value: props.value ?? '',
            disabled: props.disabled,
            onChange: (event: Event) => {
              const raw = (event.target as HTMLSelectElement).value
              emit('update:value', raw || null)
            },
          },
          (props.options as Array<{ label: string; value: string | number }>).map((opt) =>
            create('option', { key: String(opt.value), value: String(opt.value) }, opt.label),
          ),
        )
    },
  })
  const FxInput = def({
    name: 'FxInput',
    inheritAttrs: true,
    props: {
      value: { type: String, default: '' },
      placeholder: { type: String, default: '' },
      disabled: Boolean,
      status: { type: String, default: undefined },
    },
    emits: ['update:value'],
    setup(props, { emit, attrs }) {
      return () =>
        create('input', {
          ...attrs,
          type: 'text',
          value: props.value,
          placeholder: props.placeholder,
          disabled: props.disabled,
          'aria-invalid': props.status === 'error' ? 'true' : undefined,
          onInput: (event: Event) => emit('update:value', (event.target as HTMLInputElement).value),
        })
    },
  })
  const FxFlex = def({
    name: 'FxFlex',
    props: { justify: String, align: String, size: [Number, String], wrap: Boolean },
    setup(_, { slots, attrs }) {
      return () => create('div', { ...attrs, class: ['fx-flex-stub', attrs.class] }, slots.default?.())
    },
  })
  const FxTag = def({
    name: 'FxTag',
    props: { type: String, size: String },
    setup(props, { slots, attrs }) {
      return () =>
        create('span', { ...attrs, class: 'fx-tag-stub', 'data-type': props.type }, slots.default?.())
    },
  })
  const FxText = def({
    name: 'FxText',
    props: { strong: Boolean, depth: [String, Number] },
    setup(_, { slots, attrs }) {
      return () => create('span', { ...attrs, class: 'fx-text-stub' }, slots.default?.())
    },
  })
  const FxSpin = def({
    name: 'FxSpin',
    props: { size: String },
    setup() {
      return () => create('span', { class: 'fx-spin-stub' })
    },
  })
  return { FxSelect, FxInput, FxFlex, FxTag, FxText, FxSpin }
})

vi.mock('~/components/ui/FxSheet.vue', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  return {
    default: def({
      name: 'FxSheet',
      props: {
        show: Boolean,
        title: String,
        width: Number,
        busy: Boolean,
        mode: String,
        dirty: Boolean,
      },
      emits: ['close'],
      setup(props, { slots, emit }) {
        return () =>
          props.show
            ? create(
                'div',
                {
                  class: 'fx-sheet-stub',
                  'data-mode': props.mode,
                  'data-dirty': props.dirty ? 'true' : 'false',
                  onKeydown: (e: KeyboardEvent) => {
                    if (e.key === 'Escape' && !props.busy) emit('close')
                  },
                },
                [
                  create('div', { class: 'fx-sheet-stub__title' }, props.title),
                  create('div', { class: 'fx-sheet-stub__body' }, slots.default?.()),
                  slots.footer
                    ? create('div', { class: 'fx-sheet-stub__footer' }, slots.footer())
                    : null,
                ],
              )
            : null
      },
    }),
  }
})

vi.mock('~/components/ui/FxAlert.vue', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  return {
    default: def({
      name: 'FxAlert',
      inheritAttrs: true,
      props: {
        type: String,
        retryLabel: String,
        retrying: Boolean,
      },
      emits: ['retry'],
      setup(props, { slots, emit, attrs }) {
        return () =>
          create(
            'div',
            {
              ...attrs,
              class: 'fx-alert-stub',
              'data-type': props.type,
              role: props.type === 'error' ? 'alert' : 'status',
            },
            [
              slots.default?.(),
              slots.actions?.(),
              props.retryLabel
                ? create(
                    'button',
                    {
                      type: 'button',
                      class: 'fx-alert-retry',
                      disabled: props.retrying,
                      onClick: () => emit('retry'),
                    },
                    props.retryLabel,
                  )
                : null,
            ],
          )
      },
    }),
  }
})

vi.mock('~/components/ui/FxButton.vue', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  return {
    default: def({
      name: 'FxButton',
      inheritAttrs: true,
      props: {
        type: String,
        size: String,
        disabled: Boolean,
        loading: Boolean,
        secondary: Boolean,
        quaternary: Boolean,
      },
      setup(props, { slots, attrs }) {
        return () =>
          create(
            'button',
            {
              ...attrs,
              type: 'button',
              disabled: props.disabled || props.loading,
              'data-size': props.size,
              'data-type': props.type,
            },
            slots.default?.(),
          )
      },
    }),
  }
})

vi.mock('~/components/ui/FxEmptyState.vue', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  return {
    default: def({
      name: 'FxEmptyState',
      props: { title: String, description: String },
      setup(props) {
        return () => create('div', { class: 'fx-empty-stub' }, `${props.title}: ${props.description}`)
      },
    }),
  }
})

function makeLines(): QuoteLineDraft[] {
  return [
    {
      line_id: 'line-1',
      variant_id: 'var-1',
      name: 'Лицензия CRM',
      kind: 'service',
      quantity: 2,
      unit: 'усл',
      unit_price_minor: '150050',
      discount_minor: '5000',
    },
    {
      line_id: 'line-2',
      variant_id: 'var-2',
      name: 'Терминал оплаты',
      kind: 'physical',
      quantity: 3,
      unit: 'шт',
      unit_price_minor: '10000',
    },
  ]
}

describe('quoteMoney (exact BigInt minor units)', () => {
  it('parses exact minor integers and rejects floats/unsafe numbers', () => {
    expect(toQuoteMinorBigInt('900719925474099305')).toBe(900719925474099305n)
    expect(toQuoteMinorBigInt(12500)).toBe(12500n)
    expect(toQuoteMinorBigInt(12.5)).toBeNull()
    expect(toQuoteMinorBigInt(Number.MAX_SAFE_INTEGER + 10)).toBeNull()
    expect(toQuoteMinorBigInt('12.34')).toBeNull()
    expect(toQuoteMinorBigInt('')).toBeNull()
  })

  it('allows only positive whole-integer quantities', () => {
    expect(isExactPositiveIntegerQty(1)).toBe(true)
    expect(isExactPositiveIntegerQty('42')).toBe(true)
    expect(isExactPositiveIntegerQty(0)).toBe(false)
    expect(isExactPositiveIntegerQty(-2)).toBe(false)
    expect(isExactPositiveIntegerQty(1.5)).toBe(false)
    expect(isExactPositiveIntegerQty('1.5')).toBe(false)
    expect(isExactPositiveIntegerQty('1,5')).toBe(false)
    expect(parsePositiveIntegerQty('999999999999999999')).toBe(999999999999999999n)
  })

  it('computes totals accurately beyond Number.MAX_SAFE_INTEGER with zero float drift', () => {
    const line = computeQuoteLineMoney({
      quantity: 3,
      unit_price_minor: '900719925474099305',
      discount_minor: '100',
    })
    expect(line.subtotalMinor).toBe(2702159776422297915n)
    expect(line.totalMinor).toBe(2702159776422297815n)

    const totals = computeQuoteTotals([
      { quantity: 1, unit_price_minor: '10' },
      { quantity: 1, unit_price_minor: '20' },
    ])
    expect(totals.totalMinor).toBe('30')
    expect(totals.hasInvalidValues).toBe(false)
  })

  it('flags discounts exceeding subtotal and computes exact price drift', () => {
    const invalid = computeQuoteLineMoney({
      quantity: 1,
      unit_price_minor: '1000',
      discount_minor: '1001',
    })
    expect(invalid.discountExceedsSubtotal).toBe(true)
    expect(invalid.totalMinor).toBeNull()

    expect(hasQuotePriceDrift('10000', '10001')).toBe(true)
    expect(hasQuotePriceDrift('10000', '10000')).toBe(false)
    expect(computePriceDeltaMinor('900719925474099300', '900719925474099305')).toBe('5')
  })
})

describe('QuoteSheet', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  function mountSheet(overrides: Record<string, unknown> = {}) {
    return mount(QuoteSheet, {
      props: {
        show: true,
        dealId: 'deal-12345678-abcd',
        dealVersion: 3,
        quote: null,
        lines: makeLines(),
        currency: 'RUB',
        ...overrides,
      },
    })
  }

  it('creates a quote with edited quantity/price and added service line using exact BigInt totals', async () => {
    const wrapper = mountSheet()

    // Initial total: (2 * 1500.50 - 50.00) + (3 * 100.00) = 2951.00 + 300.00 = 3251.00
    expect(wrapper.get('[data-testid="quote-total"]').text()).toContain('3')
    expect(wrapper.get('[data-testid="quote-total"]').text()).toContain('251,00')

    // Expand line-2 and change quantity to 4 and price to 250.25
    await wrapper.get('[data-testid="quote-line-toggle-line-2"]').trigger('click')
    await wrapper.get('[data-testid="quote-line-qty-line-2"]').setValue('4')
    await wrapper.get('[data-testid="quote-line-price-line-2"]').setValue('250,25')

    // New total: 2951.00 + 4 * 250.25 = 3952.00
    expect(wrapper.get('[data-testid="quote-total"]').text()).toContain('952,00')
    expect(wrapper.get('[data-testid="quote-sticky-total"]').text()).toContain('952,00')

    // Add a new service line
    await wrapper.get('[data-testid="quote-toggle-add-line"]').trigger('click')
    await wrapper.get('[data-testid="quote-new-line-kind"]').setValue('service')
    await wrapper.get('[data-testid="quote-new-line-name"]').setValue('Внедрение')
    await wrapper.get('[data-testid="quote-new-line-qty"]').setValue('1')
    await wrapper.get('[data-testid="quote-new-line-price"]').setValue('1000.00')
    await wrapper.get('[data-testid="quote-add-line-submit"]').trigger('click')

    // Total becomes 4952.00
    expect(wrapper.get('[data-testid="quote-total"]').text()).toContain('952,00')
    expect(wrapper.get('[data-testid="quote-total"]').text()).toContain('4')

    await wrapper.get('[data-testid="quote-create-btn"]').trigger('click')
    const emitted = wrapper.emitted('createQuote')
    expect(emitted).toHaveLength(1)
    const payload = emitted![0]![0] as { dealId: string; dealVersion: number; lines: QuoteLineDraft[]; currency?: string }
    expect(payload.dealId).toBe('deal-12345678-abcd')
    expect(payload.dealVersion).toBe(3)
    expect(payload.currency).toBe('RUB')
    expect(payload.lines).toHaveLength(3)
    expect(payload.lines[1]?.quantity).toBe(4)
    expect(payload.lines[1]?.unit_price_minor).toBe('25025')
    expect(payload.lines[2]?.kind).toBe('service')
    expect(payload.lines[2]?.unit_price_minor).toBe('100000')
  })

  it('rejects fractional quantity and keeps user input intact', async () => {
    const wrapper = mountSheet({
      quote: {
        id: 'quote-1',
        kind: 'quote_request',
        currency: 'RUB',
        version: 1,
      } satisfies DealQuoteState,
    })

    await wrapper.get('[data-testid="quote-line-toggle-line-1"]').trigger('click')
    await wrapper.get('[data-testid="quote-line-qty-line-1"]').setValue('1.5')
    await wrapper.get('[data-testid="quote-save-btn"]').trigger('click')

    expect(wrapper.emitted('updateQuote')).toBeUndefined()
    expect(wrapper.get('[data-testid="quote-local-error"]').exists()).toBe(true)
    expect((wrapper.get('[data-testid="quote-line-qty-line-1"]').element as HTMLInputElement).value).toBe('1.5')
  })

  it('detects catalog price drift, blocks staging until recalculated, and recalculates on BigInt', async () => {
    const wrapper = mountSheet({
      quote: {
        id: 'quote-1',
        kind: 'quote_request',
        currency: 'RUB',
        version: 1,
        revision_token: 'rev-1',
      } satisfies DealQuoteState,
      catalogPrices: {
        'var-2': '12500', // was 10000 (+25.00)
      },
    })

    expect(wrapper.get('[data-testid="quote-price-drift-alert"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="quote-price-drift-line-2"]').text()).toContain('100,00')
    expect(wrapper.get('[data-testid="quote-price-drift-line-2"]').text()).toContain('125,00')
    expect(wrapper.get('[data-testid="quote-stage-btn"]').attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="quote-recalculate-btn"]').trigger('click')

    const recalc = wrapper.emitted('recalculateQuote')
    expect(recalc).toHaveLength(1)
    const recalcPayload = recalc![0]![0] as { lines: QuoteLineDraft[] }
    expect(recalcPayload.lines[1]?.unit_price_minor).toBe('12500')
    // (2 * 1500.50 - 50) + (3 * 125.00) = 2951.00 + 375.00 = 3326.00
    expect(wrapper.get('[data-testid="quote-total"]').text()).toContain('326,00')
    expect(wrapper.find('[data-testid="quote-price-drift-alert"]').exists()).toBe(false)
  })

  it('keeps confirmed quote version immutable when catalog price changes and supports history inspection', async () => {
    const history: QuoteVersionSummary[] = [
      {
        id: 'quote-v1',
        version: 1,
        number: 'KP-001',
        kind: 'negotiated_quote',
        currency: 'RUB',
        total_minor: '250000',
        lines: [
          {
            line_id: 'old-1',
            variant_id: 'var-1',
            name: 'Старый пакет',
            kind: 'service',
            quantity: 1,
            unit: 'усл',
            unit_price_minor: '250000',
          },
        ],
      },
    ]

    const wrapper = mountSheet({
      quote: {
        id: 'quote-v2',
        version: 2,
        number: 'KP-002',
        kind: 'negotiated_quote',
        currency: 'RUB',
        total_minor: '325100',
        valid_until: '2099-01-01T00:00:00Z',
        revision_token: 'rev-locked-v2',
      } satisfies DealQuoteState,
      catalogPrices: {
        'var-2': '99999', // catalog changed after approval!
      },
      canConvert: true,
      history,
    })

    // Confirmed total MUST remain 3251.00 despite catalog drift
    expect(wrapper.get('[data-testid="quote-locked-notice"]').text()).toContain('rev-locked-v2')
    expect(wrapper.get('[data-testid="quote-total"]').text()).toContain('251,00')
    expect(wrapper.find('[data-testid="quote-line-toggle-line-1"]').exists()).toBe(false)

    // Convert uses immutable revision token
    await wrapper.get('[data-testid="quote-convert-btn"]').trigger('click')
    expect(wrapper.emitted('convertQuote')?.[0]?.[0]).toEqual({
      quoteId: 'quote-v2',
      revisionToken: 'rev-locked-v2',
    })

    // Inspect historical confirmed version v1
    await wrapper.get('[data-testid="quote-history-item-quote-v1"]').trigger('click')
    expect(wrapper.emitted('selectHistoryVersion')?.[0]?.[0]).toEqual({
      quoteId: 'quote-v1',
      version: 1,
    })
    expect(wrapper.get('[data-testid="quote-history-banner"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="quote-history-line-old-1"]').text()).toContain('Старый пакет')
    expect(wrapper.get('[data-testid="quote-total"]').text()).toContain('500,00')

    // Return to current version
    await wrapper.get('[data-testid="quote-history-back"]').trigger('click')
    expect(wrapper.find('[data-testid="quote-history-banner"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="quote-total"]').text()).toContain('251,00')
  })

  it('hides all prices, discounts, drift values, totals and sticky footer when !canViewPrice (FLS)', async () => {
    const wrapper = mountSheet({
      canViewPrice: false,
      catalogPrices: { 'var-2': '999999' },
      history: [
        {
          id: 'quote-v1',
          version: 1,
          kind: 'negotiated_quote',
          currency: 'RUB',
          total_minor: '777777',
        },
      ],
    })

    const text = wrapper.text()
    expect(wrapper.get('[data-testid="quote-price-hidden-notice"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="quote-totals"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="quote-sticky-footer"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="quote-price-drift-alert"]').exists()).toBe(false)
    expect(text).not.toContain('1 500')
    expect(text).not.toContain('1500')
    expect(text).not.toContain('3 251')
    expect(text).not.toContain('9 999')
    expect(text).not.toContain('7 777')

    // Editing quantity still works without exposing price input or overwriting hidden unit_price_minor
    await wrapper.get('[data-testid="quote-line-toggle-line-2"]').trigger('click')
    expect(wrapper.find('[data-testid="quote-line-price-line-2"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="quote-line-discount-line-2"]').exists()).toBe(false)
    await wrapper.get('[data-testid="quote-line-qty-line-2"]').setValue('5')
    await wrapper.get('[data-testid="quote-create-btn"]').trigger('click')

    const payload = wrapper.emitted('createQuote')?.[0]?.[0] as { lines: QuoteLineDraft[] }
    expect(payload.lines[1]?.quantity).toBe(5)
    expect(payload.lines[1]?.unit_price_minor).toBe('10000')
  })

  it('fails closed on 403 error and hides all quote data, lines, prices and actions', async () => {
    const wrapper = mountSheet({
      quote: {
        id: 'quote-secret',
        kind: 'negotiated_quote',
        currency: 'RUB',
        total_minor: '999900',
      } satisfies DealQuoteState,
      canApprove: true,
      canConvert: true,
      error: 'Нет доступа к предложению',
      errorStatus: 403,
    })

    const alert = wrapper.get('[data-testid="quote-forbidden-alert"]')
    expect(alert.attributes('role')).toBe('alert')
    expect(alert.text()).toContain('Нет доступа к предложению')
    expect(wrapper.find('[data-testid="quote-lines"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="quote-totals"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="quote-sticky-footer"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="quote-convert-btn"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Лицензия CRM')
    expect(wrapper.text()).not.toContain('9 999')
  })

  it('preserves user input on 409 conflict, 422 validation and network errors', async () => {
    const wrapper = mountSheet({
      quote: {
        id: 'quote-1',
        kind: 'quote_request',
        currency: 'RUB',
        version: 1,
      } satisfies DealQuoteState,
    })

    await wrapper.get('[data-testid="quote-line-toggle-line-1"]').trigger('click')
    await wrapper.get('[data-testid="quote-line-qty-line-1"]').setValue('7')
    await wrapper.get('[data-testid="quote-valid-until-input"]').setValue('2027-01-01T00:00:00Z')

    // 409 conflict
    await wrapper.setProps({ error: 'Версия устарела', errorStatus: 409 })
    expect(wrapper.get('[data-testid="quote-server-error"]').attributes('data-type')).toBe('warning')
    expect((wrapper.get('[data-testid="quote-line-qty-line-1"]').element as HTMLInputElement).value).toBe('7')
    expect((wrapper.get('[data-testid="quote-valid-until-input"]').element as HTMLInputElement).value).toBe('2027-01-01T00:00:00Z')

    // 422 field error
    await wrapper.setProps({
      error: 'Ошибка валидации',
      errorStatus: 422,
      fieldErrors: { valid_until: ['Дата должна быть в будущем'] },
    })
    expect(wrapper.get('[data-testid="quote-server-error"]').attributes('role')).toBe('alert')
    expect(wrapper.text()).toContain('Дата должна быть в будущем')
    expect((wrapper.get('[data-testid="quote-line-qty-line-1"]').element as HTMLInputElement).value).toBe('7')

    // Network error with retry
    await wrapper.setProps({ error: 'Сеть недоступна', errorStatus: 0, fieldErrors: {} })
    await wrapper.get('.fx-alert-retry').trigger('click')
    expect(wrapper.emitted('retry')).toHaveLength(1)
    expect((wrapper.get('[data-testid="quote-line-qty-line-1"]').element as HTMLInputElement).value).toBe('7')
  })

  it('clears all transient state and emits scopeChange when session queryScope changes', async () => {
    const session = useSessionStore()
    session.activeCompanyId = 'company-1'
    session.activeRoleId = 'role-sales'

    const wrapper = mountSheet({
      quote: {
        id: 'quote-1',
        kind: 'quote_request',
        currency: 'RUB',
        version: 1,
      } satisfies DealQuoteState,
    })

    await wrapper.get('[data-testid="quote-valid-until-input"]').setValue('2027-05-01T00:00:00Z')
    await wrapper.get('[data-testid="quote-line-toggle-line-1"]').trigger('click')
    await wrapper.get('[data-testid="quote-line-qty-line-1"]').setValue('9')
    expect(wrapper.get('.fx-sheet-stub').attributes('data-dirty')).toBe('true')

    // Switch company / context
    session.activeCompanyId = 'company-2'
    session.contextEpoch += 1
    await nextTick()

    expect(wrapper.emitted('scopeChange')).toHaveLength(1)
    expect((wrapper.get('[data-testid="quote-valid-until-input"]').element as HTMLInputElement).value).toBe('')
    expect(wrapper.get('.fx-sheet-stub').attributes('data-dirty')).toBe('false')
    expect(wrapper.find('[data-testid="quote-line-editor-line-1"]').exists()).toBe(false)
  })

  it('handles stage, approve, expired convert lock, renegotiate and huge BigInt totals in UI', async () => {
    const stageWrapper = mountSheet({
      quote: {
        id: 'q-stage',
        kind: 'quote_request',
        currency: 'RUB',
        revision_token: 'tok-1',
      } satisfies DealQuoteState,
      lines: [
        {
          line_id: 'big-1',
          variant_id: 'var-big',
          name: 'Крупный контракт',
          kind: 'service',
          quantity: 1,
          unit: 'усл',
          unit_price_minor: '900719925474099305',
        },
      ],
    })

    // Exact digits beyond MAX_SAFE_INTEGER rendered (no rounding to ...300)
    expect(stageWrapper.get('[data-testid="quote-total"]').text()).toContain('993,05')

    await stageWrapper.get('[data-testid="quote-valid-until-input"]').setValue('2099-12-31T23:59:59Z')
    await stageWrapper.get('[data-testid="quote-stage-btn"]').trigger('click')
    expect(stageWrapper.emitted('stageQuote')?.[0]?.[0]).toEqual({
      quoteId: 'q-stage',
      validUntil: '2099-12-31T23:59:59Z',
      revisionToken: 'tok-1',
    })

    const approveWrapper = mountSheet({
      quote: {
        id: 'q-approve',
        kind: 'staged_quote',
        currency: 'RUB',
        revision_token: 'tok-2',
      } satisfies DealQuoteState,
      canApprove: true,
    })
    await approveWrapper.get('[data-testid="quote-approve-btn"]').trigger('click')
    expect(approveWrapper.emitted('approveQuote')?.[0]?.[0]).toEqual({
      quoteId: 'q-approve',
      revisionToken: 'tok-2',
    })

    const expiredWrapper = mountSheet({
      quote: {
        id: 'q-exp',
        kind: 'negotiated_quote',
        currency: 'RUB',
        valid_until: '2020-01-01T00:00:00Z',
        revision_token: 'tok-3',
      } satisfies DealQuoteState,
      canConvert: true,
    })
    expect(expiredWrapper.get('[data-testid="quote-expired-alert"]').exists()).toBe(true)
    expect(expiredWrapper.get('[data-testid="quote-convert-btn"]').attributes('disabled')).toBeDefined()
    await expiredWrapper.get('[data-testid="quote-renegotiate-input"]').setValue('Продлить срок')
    await expiredWrapper.get('[data-testid="quote-renegotiate-btn"]').trigger('click')
    expect(expiredWrapper.emitted('renegotiateQuote')?.[0]?.[0]).toEqual({
      quoteId: 'q-exp',
      comment: 'Продлить срок',
      revisionToken: 'tok-3',
    })

    // Escape closes the sheet
    await expiredWrapper.get('.fx-sheet-stub').trigger('keydown', { key: 'Escape' })
    expect(expiredWrapper.emitted('close')).toHaveLength(1)
  })
})
