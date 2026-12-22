import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import {
  CartView,
  PROTOTYPE_CART_BANNER,
  computeCartTotals,
  computeCouponDiscountMinor,
  computeLineSubtotalMinor,
  formatCartMinor,
  lookupCoupon,
  toCartMinorBigInt,
  validateCheckoutForm,
  type CartLineItem,
} from '~/features/sites'

function makeLines(overrides?: Partial<CartLineItem>[]): CartLineItem[] {
  const base: CartLineItem[] = [
    {
      productCode: 'SKU-A',
      title: 'Терминал FlexPos',
      variantCode: 'std',
      variantTitle: 'Базовый комплект',
      qty: 1,
      unitPriceMinor: '500000',
      availableQty: 5,
      available: true,
    },
    {
      productCode: 'SKU-B',
      title: 'Кабель питания',
      qty: 2,
      unitPriceMinor: '150050',
      availableQty: 4,
      available: true,
    },
  ]
  if (!overrides) return base
  return base.map((item, idx) => ({ ...item, ...overrides[idx] }))
}

function fillValidBuyer(wrapper: ReturnType<typeof mount>) {
  return Promise.all([
    wrapper.find('[data-testid="cart-full-name"]').setValue('Анна Смирнова'),
    wrapper.find('[data-testid="cart-phone"]').setValue('+7 999 555-11-22'),
    wrapper.find('[data-testid="cart-email"]').setValue('anna@example.test'),
    wrapper.find('[data-testid="cart-address"]').setValue('Москва, ул. Пушкина, д. 10'),
    wrapper.find('[data-testid="cart-consent-checkbox"]').setValue(true),
  ])
}

describe('UI-57 cartPrototype pure BigInt money & validation', () => {
  it('performs exact BigInt minor-unit arithmetic above Number.MAX_SAFE_INTEGER without float drift', () => {
    const hugeUnit = '900719925474099305'
    const line: CartLineItem = {
      productCode: 'SKU-HUGE',
      title: 'Промышленная линия',
      qty: 3,
      unitPriceMinor: hugeUnit,
      availableQty: 5,
      available: true,
    }
    expect(computeLineSubtotalMinor(line)).toBe(2702159776422297915n)

    const coupon = lookupCoupon('DEMO10').coupon
    expect(coupon).not.toBeNull()
    const totals = computeCartTotals([line], {
      currency: 'RUB',
      deliveryOption: 'pickup',
      appliedCoupon: coupon,
    })
    expect(totals.itemsSubtotalMinor).toBe('2702159776422297915')
    expect(totals.discountMinor).toBe('270215977642229791')
    expect(totals.deliveryMinor).toBe('0')
    expect(totals.totalMinor).toBe('2431943798780068124')

    const formatted = formatCartMinor(totals.totalMinor, 'RUB')
    expect(formatted).toContain('24')
    expect(formatted).toContain(',24')
  })

  it('handles zero-decimal currencies (JPY) and rejects malformed/float minor inputs', () => {
    expect(toCartMinorBigInt(12.34)).toBeNull()
    expect(toCartMinorBigInt('12.34')).toBeNull()
    expect(toCartMinorBigInt(Number.MAX_SAFE_INTEGER + 1)).toBeNull()
    expect(toCartMinorBigInt('900719925474099305')).toBe(900719925474099305n)

    const totals = computeCartTotals(
      [{ productCode: 'JP-1', title: 'Адаптер', qty: 2, unitPriceMinor: '1500', availableQty: 5 }],
      { currency: 'JPY', deliveryOption: 'courier' },
    )
    expect(totals.itemsSubtotalMinor).toBe('3000')
    expect(totals.deliveryMinor).toBe('490')
    expect(totals.totalMinor).toBe('3490')
    expect(formatCartMinor(totals.totalMinor, 'JPY')).not.toMatch(/[,.]\d{2}/)
  })

  it('handles valid, expired, and unknown coupons and clamps discount to subtotal', () => {
    expect(lookupCoupon('EXPIRED2025').status).toBe('expired')
    expect(lookupCoupon('UNKNOWN').status).toBe('invalid')

    const save500 = lookupCoupon('SAVE500').coupon
    expect(computeCouponDiscountMinor(30000n, save500, 'RUB')).toBe(30000n)
    expect(computeCouponDiscountMinor(100000n, save500, 'RUB')).toBe(50000n)
  })

  it('validates contact fields, company INN, delivery address, incompatible invoice payment and consent', () => {
    const lines = makeLines()
    const totals = computeCartTotals(lines, { currency: 'RUB', deliveryOption: 'courier' })
    const errors = validateCheckoutForm({
      lines,
      totals,
      contact: {
        payerType: 'individual',
        fullName: 'А',
        phone: '123',
        email: 'bad-email',
        companyName: '',
        companyInn: '',
      },
      delivery: { option: 'courier', address: 'дом', pickupPointRef: '', comment: '' },
      paymentMethod: 'demo_invoice',
      consentAccepted: false,
    })

    expect(errors.fullName).toBeTruthy()
    expect(errors.phone).toBeTruthy()
    expect(errors.email).toBeTruthy()
    expect(errors.address).toBeTruthy()
    expect(errors.paymentMethod).toBeTruthy()
    expect(errors.consent).toBeTruthy()

    const companyErrors = validateCheckoutForm({
      lines,
      totals,
      contact: {
        payerType: 'company',
        fullName: 'Иван Петров',
        phone: '+79991234567',
        email: 'corp@example.test',
        companyName: '',
        companyInn: '12345',
      },
      delivery: { option: 'pickup', address: '', pickupPointRef: '', comment: '' },
      paymentMethod: 'demo_invoice',
      consentAccepted: true,
    })
    expect(companyErrors.companyName).toBeTruthy()
    expect(companyErrors.companyInn).toBeTruthy()
    expect(companyErrors.pickupPointRef).toBeTruthy()
    expect(companyErrors.paymentMethod).toBeUndefined()
  })
})

describe('UI-57 CartView prototype component', () => {
  let fetchSpy: ReturnType<typeof vi.fn>

  beforeEach(() => {
    fetchSpy = vi.fn(() => {
      throw new Error('Network fetch must never be called in CartView prototype!')
    })
    vi.stubGlobal('fetch', fetchSpy)
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
  })

  it('renders explicit prototype banner, deferred branch notice, endpoint contract markers and makes 0 fetch calls', () => {
    const wrapper = mount(CartView)

    expect(wrapper.find('[data-testid="cart-prototype-banner"]').text()).toContain(PROTOTYPE_CART_BANNER)
    expect(wrapper.attributes('data-prototype')).toBe('true')
    expect(wrapper.attributes('data-quote-endpoint')).toBe('/api/v1/public/store/cart/quote')
    expect(wrapper.attributes('data-checkout-endpoint')).toBe('/api/v1/public/store/checkout')
    expect(wrapper.find('[data-testid="cart-deferred-branch"]').text()).toContain('Отложенные ветви')
    expect(wrapper.find('[data-testid="cart-deferred-branch"]').text()).toContain('Личный кабинет')
    expect(wrapper.find('[data-payment-option="online_card"] input').attributes('disabled')).toBeDefined()
    expect(wrapper.find('[data-payment-option="sbp"] input').attributes('disabled')).toBeDefined()
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('supports quantity stepper, direct numeric input, line removal, empty state and restoring demo lines with 0 fetch calls', async () => {
    const wrapper = mount(CartView, {
      props: { lines: makeLines() },
    })

    // Initial: 5000,00 + 2 * 1500,50 = 8001,00 + 490,00 courier = 8491,00
    expect(wrapper.find('[data-testid="cart-summary-subtotal"]').text()).toContain('8')
    expect(wrapper.find('[data-testid="cart-summary-subtotal"]').text()).toContain('001,00')
    expect(wrapper.find('[data-testid="cart-summary-total"]').text()).toContain('8')
    expect(wrapper.find('[data-testid="cart-summary-total"]').text()).toContain('491,00')

    // Increment SKU-A qty to 2 -> subtotal 13001,00 -> free courier delivery (>= 10000,00)!
    await wrapper.find('[data-testid="cart-qty-inc-SKU-A"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="cart-summary-delivery"]').text()).toBe('Бесплатно')
    expect(wrapper.find('[data-testid="cart-summary-total"]').text()).toContain('13')
    expect(wrapper.find('[data-testid="cart-summary-total"]').text()).toContain('001,00')

    // Direct numeric input on SKU-B
    const inputB = wrapper.find('[data-testid="cart-qty-input-SKU-B"]')
    expect(inputB.attributes('inputmode')).toBe('numeric')
    await inputB.setValue('3')
    await nextTick()
    expect(wrapper.find('[data-testid="cart-line-total-SKU-B"]').text()).toContain('4')
    expect(wrapper.find('[data-testid="cart-line-total-SKU-B"]').text()).toContain('501,50')

    // Remove both items -> empty state
    await wrapper.find('[data-testid="cart-remove-SKU-A"]').trigger('click')
    await wrapper.find('[data-testid="cart-remove-SKU-B"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="cart-empty-state"]').exists()).toBe(true)
    expect((wrapper.find('[data-testid="cart-checkout-btn"]').element as HTMLButtonElement).disabled).toBe(true)

    // Restore demo items
    await wrapper.find('[data-testid="cart-load-demo-btn"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="cart-empty-state"]').exists()).toBe(false)
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('handles coupons (valid and expired) and blocks checkout on unavailable/over-stock items', async () => {
    const wrapper = mount(CartView, {
      props: {
        lines: makeLines([
          { qty: 4, availableQty: 2 },
          { availableQty: 0, available: false },
        ]),
      },
    })

    // Over-stock clamp button works for SKU-A
    await wrapper.find('[data-testid="cart-clamp-SKU-A"]').trigger('click')
    await nextTick()
    expect((wrapper.find('[data-testid="cart-qty-input-SKU-A"]').element as HTMLInputElement).value).toBe('2')

    // Unavailable SKU-B still blocks checkout
    await fillValidBuyer(wrapper)
    expect((wrapper.find('[data-testid="cart-checkout-btn"]').element as HTMLButtonElement).disabled).toBe(true)

    // Remove unavailable SKU-B
    await wrapper.find('[data-testid="cart-remove-SKU-B"]').trigger('click')
    await nextTick()

    // Expired coupon shows honest error and does not apply discount
    await wrapper.find('[data-testid="cart-coupon-input"]').setValue('EXPIRED2025')
    await wrapper.find('[data-testid="cart-coupon-apply-btn"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="cart-coupon-message"]').text()).toContain('истёк')
    expect(wrapper.find('[data-testid="cart-summary-discount"]').exists()).toBe(false)

    // Valid coupon applies exact BigInt discount
    await wrapper.find('[data-testid="cart-coupon-input"]').setValue('DEMO10')
    await wrapper.find('[data-testid="cart-coupon-apply-btn"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="cart-summary-discount"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="cart-summary-discount"]').text()).toContain('1')
    expect(wrapper.find('[data-testid="cart-summary-discount"]').text()).toContain('000,00')
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('requires explicit buyer confirmation after price change before allowing checkout', async () => {
    const wrapper = mount(CartView, {
      props: { lines: makeLines() },
    })

    await fillValidBuyer(wrapper)
    expect((wrapper.find('[data-testid="cart-checkout-btn"]').element as HTMLButtonElement).disabled).toBe(false)

    // Simulate price increase
    await wrapper.find('[data-testid="sim-price-change-btn"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="price-change-banner"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="price-change-banner"]').text()).toContain('8')
    expect(wrapper.find('[data-testid="price-change-banner"]').text()).toContain('9')
    expect((wrapper.find('[data-testid="cart-checkout-btn"]').element as HTMLButtonElement).disabled).toBe(true)

    // Confirm new total
    await wrapper.find('[data-testid="confirm-price-change-btn"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="price-change-banner"]').exists()).toBe(false)
    expect((wrapper.find('[data-testid="cart-checkout-btn"]').element as HTMLButtonElement).disabled).toBe(false)

    // Also test external prop price drift
    await wrapper.setProps({
      lines: makeLines([{ unitPriceMinor: '700000' }, {}]),
    })
    await nextTick()
    expect(wrapper.find('[data-testid="price-change-banner"]').exists()).toBe(true)
    expect((wrapper.find('[data-testid="cart-checkout-btn"]').element as HTMLButtonElement).disabled).toBe(true)
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('validates checkout form, exposes mobile keyboard hints, supports editable completed steps and prevents double-tap submit', async () => {
    const wrapper = mount(CartView, {
      props: {
        lines: makeLines(),
        currency: 'RUB',
        destinationRef: 'pickup:msk-tverskaya-12',
      },
    })

    // Mobile input semantics
    expect(wrapper.find('[data-testid="cart-phone"]').attributes('type')).toBe('tel')
    expect(wrapper.find('[data-testid="cart-phone"]').attributes('inputmode')).toBe('tel')
    expect(wrapper.find('[data-testid="cart-email"]').attributes('type')).toBe('email')
    expect(wrapper.find('[data-testid="cart-email"]').attributes('inputmode')).toBe('email')

    // Step navigation marks completed step and remains editable
    await wrapper.find('[data-testid="cart-step-contacts"]').trigger('click')
    await wrapper.find('[data-testid="cart-step-delivery"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="cart-step-cart"]').classes()).toContain('is-completed')
    await wrapper.find('[data-testid="cart-step-cart"]').trigger('click')
    expect(wrapper.find('[data-testid="cart-step-cart"]').attributes('aria-current')).toBe('step')

    // Consent accepted with invalid contact -> shows validation errors and does NOT emit checkout
    await wrapper.find('[data-testid="cart-consent-checkbox"]').setValue(true)
    await wrapper.find('[data-testid="cart-checkout-btn"]').trigger('click')
    await nextTick()
    expect(wrapper.emitted('checkout')).toBeUndefined()
    expect(wrapper.find('#cart-full-name').attributes('aria-invalid')).toBe('true')
    expect(wrapper.find('#cart-phone').attributes('aria-invalid')).toBe('true')
    expect(wrapper.find('#cart-email').attributes('aria-invalid')).toBe('true')

    // Incompatible payment method warning
    await wrapper.find('[data-payment-option="demo_invoice"] input').setValue(true)
    await nextTick()
    expect(wrapper.find('[data-testid="payment-incompatible-warning"]').exists()).toBe(true)
    expect((wrapper.find('[data-testid="cart-checkout-btn"]').element as HTMLButtonElement).disabled).toBe(true)

    // Switch payer to company and fill INN/company name
    await wrapper.find('[data-testid="payer-company"]').setValue(true)
    await wrapper.find('[data-testid="cart-company-name"]').setValue('ООО «Тест»')
    await wrapper.find('[data-testid="cart-company-inn"]').setValue('7707083893')
    await wrapper.find('[data-testid="cart-full-name"]').setValue('Олег Иванов')
    await wrapper.find('[data-testid="cart-phone"]').setValue('+7 999 000-11-22')
    await wrapper.find('[data-testid="cart-email"]').setValue('oleg@example.test')
    await nextTick()

    // Double-tap submit -> only one checkout emit & single mock receipt
    const btn = wrapper.find('[data-testid="cart-checkout-btn"]')
    await btn.trigger('click')
    await btn.trigger('click')
    await nextTick()

    const emitted = wrapper.emitted('checkout')
    expect(emitted).toHaveLength(1)
    expect(emitted?.[0]?.[0]).toMatchObject({
      destinationRef: 'pickup:msk-tverskaya-12',
      consentAccepted: true,
      currency: 'RUB',
      paymentMethod: 'demo_invoice',
      payerType: 'company',
      acceptedAmountMinor: '800100',
    })
    const receipt = wrapper.find('[data-testid="cart-mock-receipt"]')
    expect(receipt.exists()).toBe(true)
    expect(receipt.text()).toContain('DEMO-')
    expect(receipt.text()).toContain('оплата не выполнялась')

    // Recalculate also emits locally with zero network calls
    await wrapper.find('[data-testid="cart-reset-after-receipt-btn"]').trigger('click')
    await wrapper.find('[data-testid="cart-recalculate-btn"]').trigger('click')
    expect(wrapper.emitted('quote')).toHaveLength(1)

    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })
})
