<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import {
  CART_PAYMENT_OPTIONS,
  DEMO_PICKUP_POINTS,
  PROTOTYPE_CART_BANNER,
  buildDemoOrderNumber,
  computeCartTotals,
  computeLineSubtotalMinor,
  computeQuoteFingerprint,
  createDemoCartLines,
  formatCartMinor,
  hasLineStockIssue,
  isLineAvailable,
  lookupCoupon,
  normalizeCartCurrency,
  parsePositiveIntQty,
  resolveDestination,
  toCartMinorBigInt,
  validateCheckoutForm,
  type CartCheckoutStep,
  type CartContactForm,
  type CartCouponDefinition,
  type CartDeliveryForm,
  type CartDeliveryOption,
  type CartLineItem,
  type CartMockReceipt,
  type CartPaymentMethod,
  type CartTotalsBreakdown,
  type CartValidationErrors,
} from './cartPrototype'

export type { CartLineItem } from './cartPrototype'

const props = withDefaults(defineProps<{
  lines?: CartLineItem[]
  currency?: string
  quoteRef?: string
  quoteVersion?: number
  destinationRef?: string
  demoMode?: boolean
}>(), {
  lines: undefined,
  currency: 'RUB',
  quoteRef: '',
  quoteVersion: 1,
  destinationRef: '',
  demoMode: true,
})

const emit = defineEmits<{
  (e: 'quote', payload: {
    coupon: string
    deliveryOption: CartDeliveryOption
    destinationRef: string
    totals: CartTotalsBreakdown
  }): void
  (e: 'checkout', payload: {
    quoteRef: string
    quoteVersion: number
    destinationRef: string
    consentAccepted: boolean
    operationId: string
    acceptedAmountMinor: string
    currency: string
    paymentMethod: CartPaymentMethod
    payerType: CartContactForm['payerType']
  }): void
  (e: 'update:lines', lines: CartLineItem[]): void
}>()

function cloneLines(source: readonly CartLineItem[]): CartLineItem[] {
  return source.map((line) => ({ ...line }))
}

const initialSeed = props.lines !== undefined ? cloneLines(props.lines) : createDemoCartLines()

const localLines = ref<CartLineItem[]>(initialSeed)
const qtyDrafts = ref<Record<string, string>>({})
const activeStep = ref<CartCheckoutStep>('cart')
const completedSteps = ref<Set<CartCheckoutStep>>(new Set())

const couponInput = ref('')
const appliedCoupon = ref<CartCouponDefinition | null>(null)
const couponStatus = ref<'idle' | 'valid' | 'expired' | 'invalid'>('idle')
const couponMessage = ref('')

const contact = ref<CartContactForm>({
  payerType: 'individual',
  fullName: '',
  phone: '',
  email: '',
  companyName: '',
  companyInn: '',
})

const delivery = ref<CartDeliveryForm>({
  option: props.destinationRef.startsWith('pickup:') ? 'pickup' : 'courier',
  address: props.destinationRef.startsWith('addr:') ? props.destinationRef.slice(5) : '',
  pickupPointRef: props.destinationRef.startsWith('pickup:')
    ? props.destinationRef
    : (DEMO_PICKUP_POINTS[0]?.ref ?? ''),
  comment: '',
})

const paymentMethod = ref<CartPaymentMethod>('demo_card')
const consentAccepted = ref(false)
const validationErrors = ref<CartValidationErrors>({})
const submitAttempted = ref(false)

const localQuoteVersion = ref(props.quoteVersion)
const priceChangeNotice = ref<{ previousTotalMinor: string; newTotalMinor: string; reason: string } | null>(null)
const priceChangeConfirmed = ref(true)
const quoteStatusMessage = ref('')

const isSubmitting = ref(false)
const checkoutSeq = ref(1)
const receipt = ref<CartMockReceipt | null>(null)
let lastSubmitFingerprint: string | null = null

const normalizedCurrency = computed(() => normalizeCartCurrency(props.currency))

const totals = computed<CartTotalsBreakdown>(() =>
  computeCartTotals(localLines.value, {
    currency: normalizedCurrency.value,
    deliveryOption: delivery.value.option,
    appliedCoupon: appliedCoupon.value,
  }),
)

const destinationInfo = computed(() =>
  resolveDestination(delivery.value, props.destinationRef, totals.value.hasPhysicalItems),
)

const effectiveQuoteRef = computed(() => {
  if (props.quoteRef.trim()) return props.quoteRef.trim()
  if (props.demoMode) return `demo-quote-v${localQuoteVersion.value}`
  return ''
})

const currentFingerprint = computed(() =>
  computeQuoteFingerprint({
    lines: localLines.value,
    totals: totals.value,
    deliveryOption: delivery.value.option,
    destinationRef: destinationInfo.value.destinationRef,
    appliedCouponCode: appliedCoupon.value?.code ?? '',
  }),
)

const lastConfirmedTotalMinor = ref<string>(totals.value.totalMinor)

const isInvoiceIncompatible = computed(
  () => paymentMethod.value === 'demo_invoice' && contact.value.payerType !== 'company',
)

const requiresPriceConfirmation = computed(
  () => priceChangeNotice.value !== null && !priceChangeConfirmed.value,
)

const canSubmitCheckout = computed(() => {
  if (isSubmitting.value) return false
  if (!consentAccepted.value) return false
  if (!effectiveQuoteRef.value) return false
  if (localLines.value.length === 0) return false
  if (totals.value.hasUnavailableLines || totals.value.hasStockIssues || totals.value.hasInvalidPrices) return false
  if (requiresPriceConfirmation.value) return false
  if (isInvoiceIncompatible.value) return false
  return true
})

const STEP_LIST: readonly { key: CartCheckoutStep; index: number; label: string }[] = [
  { key: 'cart', index: 1, label: 'Корзина' },
  { key: 'contacts', index: 2, label: 'Контакты' },
  { key: 'delivery', index: 3, label: 'Получение' },
  { key: 'payment', index: 4, label: 'Оплата и итог' },
]

function lineKey(line: CartLineItem): string {
  return line.variantCode ? `${line.productCode}::${line.variantCode}` : line.productCode
}

function syncQtyDrafts() {
  const next: Record<string, string> = {}
  for (const line of localLines.value) {
    next[lineKey(line)] = String(line.qty)
  }
  qtyDrafts.value = next
}

syncQtyDrafts()

watch(
  () => props.lines,
  (nextLines) => {
    if (nextLines === undefined) return
    const prevTotal = totals.value.totalMinor
    const prevPriceSig = localLines.value.map((l) => `${lineKey(l)}:${String(l.unitPriceMinor)}`).join('|')
    localLines.value = cloneLines(nextLines)
    syncQtyDrafts()
    const nextPriceSig = localLines.value.map((l) => `${lineKey(l)}:${String(l.unitPriceMinor)}`).join('|')
    if (nextPriceSig !== prevPriceSig && prevTotal !== totals.value.totalMinor) {
      triggerPriceChangeGate(prevTotal, totals.value.totalMinor, 'Стоимость позиций изменилась при обновлении корзины.')
    } else {
      lastConfirmedTotalMinor.value = totals.value.totalMinor
    }
  },
  { deep: true },
)

watch(
  () => props.quoteVersion,
  (v) => {
    localQuoteVersion.value = v
  },
)

watch(
  () => props.destinationRef,
  (nextRef) => {
    if (!nextRef) return
    if (nextRef.startsWith('pickup:')) {
      delivery.value.option = 'pickup'
      delivery.value.pickupPointRef = nextRef
    } else if (nextRef.startsWith('addr:')) {
      delivery.value.option = 'courier'
      delivery.value.address = nextRef.slice(5)
    }
  },
)

function triggerPriceChangeGate(previousMinor: string, nextMinor: string, reason: string) {
  priceChangeNotice.value = {
    previousTotalMinor: previousMinor,
    newTotalMinor: nextMinor,
    reason,
  }
  priceChangeConfirmed.value = false
  localQuoteVersion.value += 1
}

function confirmPriceChange() {
  priceChangeConfirmed.value = true
  lastConfirmedTotalMinor.value = totals.value.totalMinor
  priceChangeNotice.value = null
  quoteStatusMessage.value = `Новая сумма ${formatCartMinor(totals.value.totalMinor, normalizedCurrency.value)} подтверждена.`
}

function acknowledgeUserCartMutation() {
  if (priceChangeNotice.value === null) {
    lastConfirmedTotalMinor.value = totals.value.totalMinor
  }
  emit('update:lines', cloneLines(localLines.value))
}

function formatLinePrice(line: CartLineItem): string {
  return formatCartMinor(line.unitPriceMinor, normalizedCurrency.value)
}

function formatLineTotal(line: CartLineItem): string {
  const subtotal = computeLineSubtotalMinor(line)
  return subtotal === null ? '—' : formatCartMinor(subtotal, normalizedCurrency.value)
}

function setLineQty(line: CartLineItem, nextQty: number) {
  if (!isLineAvailable(line)) return
  const clamped = Math.max(1, Math.min(nextQty, line.availableQty > 0 ? line.availableQty : nextQty))
  line.qty = clamped
  qtyDrafts.value[lineKey(line)] = String(clamped)
  acknowledgeUserCartMutation()
  refreshErrorsIfSubmitted()
}

function onQtyInput(line: CartLineItem, raw: string) {
  const key = lineKey(line)
  qtyDrafts.value[key] = raw
  const parsed = parsePositiveIntQty(raw)
  if (parsed === null) return
  line.qty = parsed
  acknowledgeUserCartMutation()
  refreshErrorsIfSubmitted()
}

function onQtyBlur(line: CartLineItem) {
  const key = lineKey(line)
  const parsed = parsePositiveIntQty(qtyDrafts.value[key] ?? '')
  if (parsed === null) {
    qtyDrafts.value[key] = String(line.qty)
    return
  }
  line.qty = parsed
  qtyDrafts.value[key] = String(parsed)
  acknowledgeUserCartMutation()
  refreshErrorsIfSubmitted()
}

function clampToAvailable(line: CartLineItem) {
  if (!isLineAvailable(line)) return
  line.qty = line.availableQty
  qtyDrafts.value[lineKey(line)] = String(line.qty)
  acknowledgeUserCartMutation()
  refreshErrorsIfSubmitted()
}

function removeLine(line: CartLineItem) {
  const key = lineKey(line)
  localLines.value = localLines.value.filter((item) => lineKey(item) !== key)
  delete qtyDrafts.value[key]
  acknowledgeUserCartMutation()
  refreshErrorsIfSubmitted()
}

function loadDemoLines() {
  localLines.value = createDemoCartLines()
  syncQtyDrafts()
  priceChangeNotice.value = null
  priceChangeConfirmed.value = true
  appliedCoupon.value = null
  couponInput.value = ''
  couponStatus.value = 'idle'
  couponMessage.value = ''
  quoteStatusMessage.value = 'Загружены демо-позиции (без реальных товаров и оплаты).'
  lastConfirmedTotalMinor.value = totals.value.totalMinor
  emit('update:lines', cloneLines(localLines.value))
}

function applyCoupon() {
  const result = lookupCoupon(couponInput.value)
  couponStatus.value = result.status === 'empty' ? 'idle' : result.status
  couponMessage.value = result.message
  if (result.status === 'valid' && result.coupon) {
    appliedCoupon.value = result.coupon
    lastConfirmedTotalMinor.value = totals.value.totalMinor
  } else if (result.status === 'expired' || result.status === 'invalid') {
    appliedCoupon.value = null
  }
  refreshErrorsIfSubmitted()
}

function clearCoupon() {
  couponInput.value = ''
  appliedCoupon.value = null
  couponStatus.value = 'idle'
  couponMessage.value = ''
  lastConfirmedTotalMinor.value = totals.value.totalMinor
}

function recalculateQuote() {
  const prev = lastConfirmedTotalMinor.value
  localQuoteVersion.value += 1
  if (prev !== totals.value.totalMinor && priceChangeNotice.value !== null) {
    priceChangeConfirmed.value = false
  } else if (prev !== totals.value.totalMinor) {
    triggerPriceChangeGate(prev, totals.value.totalMinor, 'Итоговая сумма изменилась после пересчёта. Подтвердите новую сумму перед оформлением.')
  } else {
    quoteStatusMessage.value = `Расчёт обновлён локально (версия ${localQuoteVersion.value}). Сетевые запросы не выполнялись.`
  }
  emit('quote', {
    coupon: couponInput.value.trim().toUpperCase(),
    deliveryOption: delivery.value.option,
    destinationRef: destinationInfo.value.destinationRef,
    totals: totals.value,
  })
}

function simulatePriceIncrease() {
  const target = localLines.value[0]
  if (!target) return
  const prevTotal = totals.value.totalMinor
  const currentUnit = toCartMinorBigInt(target.unitPriceMinor) ?? 0n
  const delta = normalizedCurrency.value === 'JPY' ? 500n : 120000n
  target.unitPriceMinor = (currentUnit + delta).toString()
  triggerPriceChangeGate(
    prevTotal,
    totals.value.totalMinor,
    `Цена позиции «${target.title}» изменилась. Подтвердите новую итоговую сумму.`,
  )
  emit('update:lines', cloneLines(localLines.value))
}

function selectPaymentOption(opt: { code: string; enabled: boolean }) {
  if (!opt.enabled) return
  paymentMethod.value = opt.code as CartPaymentMethod
  refreshErrorsIfSubmitted()
}

function simulateStockDrop() {
  const target = localLines.value[0]
  if (!target) return
  target.availableQty = 0
  target.available = false
  quoteStatusMessage.value = `Имитация: вариант «${target.title}» стал недоступен для заказа (остаток: 0).`
  emit('update:lines', cloneLines(localLines.value))
  refreshErrorsIfSubmitted()
}

function simulateExpiredCoupon() {
  couponInput.value = 'EXPIRED2025'
  applyCoupon()
}

function resetDemoScenario() {
  loadDemoLines()
  receipt.value = null
  lastSubmitFingerprint = null
  isSubmitting.value = false
  validationErrors.value = {}
  submitAttempted.value = false
  consentAccepted.value = false
  activeStep.value = 'cart'
  completedSteps.value = new Set()
  localQuoteVersion.value = props.quoteVersion
}

function selectPayerType(next: CartContactForm['payerType']) {
  contact.value.payerType = next
  if (next === 'individual' && paymentMethod.value === 'demo_invoice') {
    refreshErrorsIfSubmitted()
  } else {
    refreshErrorsIfSubmitted()
  }
}

function goToStep(step: CartCheckoutStep) {
  const currentIdx = STEP_LIST.findIndex((s) => s.key === activeStep.value)
  const targetIdx = STEP_LIST.findIndex((s) => s.key === step)
  if (targetIdx > currentIdx) {
    completedSteps.value.add(activeStep.value)
  }
  activeStep.value = step
}

function isStepCompleted(step: CartCheckoutStep): boolean {
  return completedSteps.value.has(step)
}

function runValidation(): CartValidationErrors {
  return validateCheckoutForm({
    lines: localLines.value,
    totals: totals.value,
    contact: contact.value,
    delivery: delivery.value,
    paymentMethod: paymentMethod.value,
    consentAccepted: consentAccepted.value,
  })
}

function refreshErrorsIfSubmitted() {
  if (!submitAttempted.value) return
  validationErrors.value = runValidation()
}

function focusFirstErrorStep(errors: CartValidationErrors) {
  if (errors.cart) {
    activeStep.value = 'cart'
  } else if (errors.fullName || errors.phone || errors.email || errors.companyName || errors.companyInn) {
    activeStep.value = 'contacts'
  } else if (errors.address || errors.pickupPointRef) {
    activeStep.value = 'delivery'
  } else {
    activeStep.value = 'payment'
  }
}

function submitCheckout() {
  // Synchronous double-tap / duplicate submit fence
  if (isSubmitting.value) return
  if (receipt.value !== null && lastSubmitFingerprint === currentFingerprint.value) return

  submitAttempted.value = true
  const errors = runValidation()
  validationErrors.value = errors

  if (Object.keys(errors).length > 0) {
    focusFirstErrorStep(errors)
    return
  }
  if (!effectiveQuoteRef.value || requiresPriceConfirmation.value) {
    activeStep.value = 'payment'
    return
  }

  isSubmitting.value = true
  const fingerprint = currentFingerprint.value
  const operationId = `demo-op-${localQuoteVersion.value}-${checkoutSeq.value}`
  const orderNumber = buildDemoOrderNumber(localQuoteVersion.value, checkoutSeq.value)
  checkoutSeq.value += 1
  lastSubmitFingerprint = fingerprint

  const payload = {
    quoteRef: effectiveQuoteRef.value,
    quoteVersion: localQuoteVersion.value,
    destinationRef: destinationInfo.value.destinationRef,
    consentAccepted: consentAccepted.value,
    operationId,
    acceptedAmountMinor: totals.value.totalMinor,
    currency: normalizedCurrency.value,
    paymentMethod: paymentMethod.value,
    payerType: contact.value.payerType,
  }

  receipt.value = {
    orderNumber,
    operationId,
    createdAtIso: new Date().toISOString(),
    currency: normalizedCurrency.value,
    itemsSubtotalMinor: totals.value.itemsSubtotalMinor,
    discountMinor: totals.value.discountMinor,
    deliveryMinor: totals.value.deliveryMinor,
    totalMinor: totals.value.totalMinor,
    deliveryOption: delivery.value.option,
    destinationRef: destinationInfo.value.destinationRef,
    destinationLabel: destinationInfo.value.destinationLabel,
    paymentMethod: paymentMethod.value,
    payerType: contact.value.payerType,
    recipientName: contact.value.fullName.trim(),
    recipientPhone: contact.value.phone.trim(),
    recipientEmail: contact.value.email.trim(),
    lineCount: localLines.value.length,
    totalQty: totals.value.totalQty,
  }

  emit('checkout', payload)
  completedSteps.value = new Set(STEP_LIST.map((s) => s.key))
  isSubmitting.value = false
}

function returnToCartFromReceipt() {
  receipt.value = null
  lastSubmitFingerprint = null
  activeStep.value = 'cart'
}
</script>

<template>
  <section
    class="cart-view"
    data-testid="cart-view"
    data-prototype="true"
    data-quote-endpoint="/api/v1/public/store/cart/quote"
    data-checkout-endpoint="/api/v1/public/store/checkout"
    aria-label="Макет корзины и оформления заказа"
  >
    <div
      class="cart-prototype-banner"
      data-testid="cart-prototype-banner"
      role="status"
      aria-live="polite"
    >
      <strong class="cart-prototype-badge">{{ PROTOTYPE_CART_BANNER }}</strong>
      <p class="cart-prototype-note">
        Локальная имитация покупательского пути: расчёты выполняются в браузере в minor units (BigInt),
        сетевые запросы и реальные списания отключены.
      </p>
    </div>

    <header class="cart-header">
      <div>
        <h2>Корзина и оформление заказа</h2>
        <p class="cart-subtitle">
          Расчёт № {{ localQuoteVersion }} · Валюта: {{ normalizedCurrency }}
        </p>
      </div>
      <nav class="cart-steps" aria-label="Шаги оформления заказа">
        <button
          v-for="step in STEP_LIST"
          :key="step.key"
          type="button"
          class="cart-step-btn"
          :class="{
            'is-active': activeStep === step.key,
            'is-completed': isStepCompleted(step.key),
          }"
          :aria-current="activeStep === step.key ? 'step' : undefined"
          :data-testid="`cart-step-${step.key}`"
          @click="goToStep(step.key)"
        >
          <span class="cart-step-index">{{ step.index }}</span>
          <span class="cart-step-label">{{ step.label }}</span>
        </button>
      </nav>
    </header>

    <div
      v-if="receipt"
      class="cart-receipt"
      data-testid="cart-mock-receipt"
      role="status"
      aria-live="polite"
    >
      <div class="cart-receipt-head">
        <span class="cart-prototype-pill">Макет · оплата не выполнялась</span>
        <h3>Заказ смоделирован: {{ receipt.orderNumber }}</h3>
        <p class="cart-muted">
          Идентификатор операции: <code>{{ receipt.operationId }}</code> · Статус: <strong>Не оплачено (макет)</strong>
        </p>
      </div>
      <dl class="cart-receipt-grid">
        <dt>Получатель</dt>
        <dd>{{ receipt.recipientName }} · {{ receipt.recipientPhone }} · {{ receipt.recipientEmail }}</dd>
        <dt>Получение</dt>
        <dd>
          {{ receipt.deliveryOption === 'pickup' ? 'Самовывоз' : 'Курьер' }} —
          {{ receipt.destinationLabel }}
          <span class="cart-muted">({{ receipt.destinationRef }})</span>
        </dd>
        <dt>Способ оплаты</dt>
        <dd>
          {{ receipt.paymentMethod === 'demo_invoice' ? 'Счёт для компании (имитация)' : 'Тестовая карта (имитация)' }}
        </dd>
        <dt>Итоговая сумма</dt>
        <dd><strong>{{ formatCartMinor(receipt.totalMinor, receipt.currency) }}</strong></dd>
      </dl>
      <div class="cart-receipt-actions">
        <button type="button" class="cart-btn" @click="returnToCartFromReceipt">
          Вернуться к корзине
        </button>
        <button
          type="button"
          class="cart-btn cart-btn-primary"
          data-testid="cart-reset-after-receipt-btn"
          @click="resetDemoScenario"
        >
          Новый расчёт (сбросить макет)
        </button>
      </div>
    </div>

    <div v-else class="cart-layout">
      <div class="cart-main">
        <!-- Step 1: Cart -->
        <section
          class="cart-card"
          :class="{ 'is-step-active': activeStep === 'cart' }"
          data-testid="cart-section-items"
          aria-labelledby="cart-items-heading"
        >
          <div class="cart-card-head">
            <h3 id="cart-items-heading">1. Состав корзины</h3>
            <span class="cart-muted">{{ totals.totalQty }} шт.</span>
          </div>

          <div v-if="validationErrors.cart" class="cart-alert cart-alert-error" role="alert" data-testid="cart-error-banner">
            {{ validationErrors.cart }}
          </div>

          <div v-if="localLines.length === 0" class="cart-empty" data-testid="cart-empty-state">
            <p>Корзина пуста.</p>
            <button
              type="button"
              class="cart-btn cart-btn-primary"
              data-testid="cart-load-demo-btn"
              @click="loadDemoLines"
            >
              Загрузить демо-позиции
            </button>
          </div>

          <ul v-else class="cart-lines">
            <li
              v-for="line in localLines"
              :key="lineKey(line)"
              class="cart-line"
              :class="{
                'is-unavailable': !isLineAvailable(line),
                'is-over-stock': isLineAvailable(line) && hasLineStockIssue(line),
              }"
              :data-testid="`cart-line-${line.productCode}`"
            >
              <div class="cart-line-info">
                <div class="cart-line-title">{{ line.title }}</div>
                <div v-if="line.variantTitle" class="cart-line-variant">{{ line.variantTitle }}</div>
                <div class="cart-line-unit cart-muted">
                  {{ formatLinePrice(line) }} за шт.
                  <span v-if="line.isDigital" class="cart-tag">Цифровой товар</span>
                </div>

                <div v-if="!isLineAvailable(line)" class="cart-line-warning" role="alert">
                  Вариант недоступен (остаток: 0). Удалите позицию, чтобы продолжить.
                </div>
                <div v-else-if="hasLineStockIssue(line)" class="cart-line-warning" role="alert">
                  Доступно: {{ line.availableQty }} шт.
                  <button
                    type="button"
                    class="cart-link-btn"
                    :data-testid="`cart-clamp-${line.productCode}`"
                    @click="clampToAvailable(line)"
                  >
                    Установить {{ line.availableQty }}
                  </button>
                </div>
              </div>

              <div class="cart-line-controls">
                <div class="cart-qty-stepper" role="group" :aria-label="`Количество: ${line.title}`">
                  <button
                    type="button"
                    class="cart-qty-btn"
                    :disabled="!isLineAvailable(line) || line.qty <= 1"
                    :aria-label="`Уменьшить количество ${line.title}`"
                    :data-testid="`cart-qty-dec-${line.productCode}`"
                    @click="setLineQty(line, line.qty - 1)"
                  >
                    −
                  </button>
                  <input
                    :value="qtyDrafts[lineKey(line)]"
                    type="text"
                    inputmode="numeric"
                    pattern="[0-9]*"
                    class="cart-qty-input"
                    :disabled="!isLineAvailable(line)"
                    :aria-label="`Количество ${line.title}`"
                    :data-testid="`cart-qty-input-${line.productCode}`"
                    @input="onQtyInput(line, ($event.target as HTMLInputElement).value)"
                    @blur="onQtyBlur(line)"
                  >
                  <button
                    type="button"
                    class="cart-qty-btn"
                    :disabled="!isLineAvailable(line) || (line.availableQty > 0 && line.qty >= line.availableQty)"
                    :aria-label="`Увеличить количество ${line.title}`"
                    :data-testid="`cart-qty-inc-${line.productCode}`"
                    @click="setLineQty(line, line.qty + 1)"
                  >
                    +
                  </button>
                </div>

                <div class="cart-line-total" :data-testid="`cart-line-total-${line.productCode}`">
                  {{ formatLineTotal(line) }}
                </div>

                <button
                  type="button"
                  class="cart-remove-btn"
                  :aria-label="`Удалить ${line.title}`"
                  :data-testid="`cart-remove-${line.productCode}`"
                  @click="removeLine(line)"
                >
                  Удалить
                </button>
              </div>
            </li>
          </ul>

          <!-- Coupon -->
          <div class="cart-coupon-box">
            <label for="cart-coupon-input" class="cart-field-label">Промокод (демо)</label>
            <div class="cart-coupon-row">
              <input
                id="cart-coupon-input"
                v-model="couponInput"
                type="text"
                autocomplete="off"
                placeholder="Купон (DEMO10, SAVE500, EXPIRED2025)"
                class="cart-input"
                data-testid="cart-coupon-input"
                @keyup.enter="applyCoupon"
              >
              <button
                type="button"
                class="cart-btn"
                data-testid="cart-coupon-apply-btn"
                @click="applyCoupon"
              >
                Применить
              </button>
              <button
                v-if="appliedCoupon || couponInput"
                type="button"
                class="cart-btn"
                data-testid="cart-coupon-clear-btn"
                @click="clearCoupon"
              >
                Сбросить
              </button>
            </div>
            <p
              v-if="couponMessage"
              class="cart-coupon-msg"
              :class="{
                'is-ok': couponStatus === 'valid',
                'is-error': couponStatus === 'expired' || couponStatus === 'invalid',
              }"
              :role="couponStatus === 'valid' ? 'status' : 'alert'"
              data-testid="cart-coupon-message"
            >
              {{ couponMessage }}
            </p>
          </div>

          <div class="cart-step-actions">
            <button
              type="button"
              class="cart-btn"
              data-testid="cart-recalculate-btn"
              @click="recalculateQuote"
            >
              Пересчитать
            </button>
            <button
              type="button"
              class="cart-btn cart-btn-primary cart-mobile-next"
              @click="goToStep('contacts')"
            >
              Далее: контакты
            </button>
          </div>

          <p v-if="quoteStatusMessage" class="cart-status-hint" role="status" data-testid="cart-quote-status">
            {{ quoteStatusMessage }}
          </p>

          <!-- Prototype QA controls -->
          <div class="cart-demo-toolbar" data-testid="cart-demo-toolbar">
            <span class="cart-demo-toolbar-title">Сценарии проверки макета:</span>
            <div class="cart-demo-toolbar-buttons">
              <button
                type="button"
                class="cart-btn cart-btn-sm"
                data-testid="sim-price-change-btn"
                :disabled="localLines.length === 0"
                @click="simulatePriceIncrease"
              >
                Изменить цену
              </button>
              <button
                type="button"
                class="cart-btn cart-btn-sm"
                data-testid="sim-stock-drop-btn"
                :disabled="localLines.length === 0"
                @click="simulateStockDrop"
              >
                Снизить остаток до 0
              </button>
              <button
                type="button"
                class="cart-btn cart-btn-sm"
                data-testid="sim-expired-coupon-btn"
                @click="simulateExpiredCoupon"
              >
                Истёкший купон
              </button>
              <button
                type="button"
                class="cart-btn cart-btn-sm"
                data-testid="sim-reset-btn"
                @click="resetDemoScenario"
              >
                Сбросить макет
              </button>
            </div>
          </div>
        </section>

        <!-- Step 2: Contacts -->
        <section
          class="cart-card"
          :class="{ 'is-step-active': activeStep === 'contacts' }"
          data-testid="cart-section-contacts"
          aria-labelledby="cart-contacts-heading"
        >
          <div class="cart-card-head">
            <h3 id="cart-contacts-heading">2. Контакты и плательщик</h3>
          </div>

          <fieldset class="cart-radio-row">
            <legend class="cart-field-label">Тип плательщика</legend>
            <label class="cart-choice-pill" :class="{ 'is-selected': contact.payerType === 'individual' }">
              <input
                type="radio"
                name="cart-payer-type"
                value="individual"
                :checked="contact.payerType === 'individual'"
                data-testid="payer-individual"
                @change="selectPayerType('individual')"
              >
              Физлицо
            </label>
            <label class="cart-choice-pill" :class="{ 'is-selected': contact.payerType === 'company' }">
              <input
                type="radio"
                name="cart-payer-type"
                value="company"
                :checked="contact.payerType === 'company'"
                data-testid="payer-company"
                @change="selectPayerType('company')"
              >
              Компания
            </label>
          </fieldset>

          <div class="cart-fields-grid">
            <div class="cart-field">
              <label for="cart-full-name" class="cart-field-label">Имя и фамилия</label>
              <input
                id="cart-full-name"
                v-model="contact.fullName"
                type="text"
                autocomplete="name"
                placeholder="Иван Петров"
                class="cart-input"
                :aria-invalid="Boolean(validationErrors.fullName)"
                data-testid="cart-full-name"
                @input="refreshErrorsIfSubmitted"
              >
              <span v-if="validationErrors.fullName" class="cart-field-error" role="alert">
                {{ validationErrors.fullName }}
              </span>
            </div>

            <div class="cart-field">
              <label for="cart-phone" class="cart-field-label">Телефон</label>
              <input
                id="cart-phone"
                v-model="contact.phone"
                type="tel"
                inputmode="tel"
                autocomplete="tel"
                placeholder="+7 999 123-45-67"
                class="cart-input"
                :aria-invalid="Boolean(validationErrors.phone)"
                data-testid="cart-phone"
                @input="refreshErrorsIfSubmitted"
              >
              <span v-if="validationErrors.phone" class="cart-field-error" role="alert">
                {{ validationErrors.phone }}
              </span>
            </div>

            <div class="cart-field cart-field-full">
              <label for="cart-email" class="cart-field-label">E-mail для чека и статуса</label>
              <input
                id="cart-email"
                v-model="contact.email"
                type="email"
                inputmode="email"
                autocomplete="email"
                placeholder="buyer@example.test"
                class="cart-input"
                :aria-invalid="Boolean(validationErrors.email)"
                data-testid="cart-email"
                @input="refreshErrorsIfSubmitted"
              >
              <span v-if="validationErrors.email" class="cart-field-error" role="alert">
                {{ validationErrors.email }}
              </span>
            </div>

            <template v-if="contact.payerType === 'company'">
              <div class="cart-field">
                <label for="cart-company-name" class="cart-field-label">Наименование компании</label>
                <input
                  id="cart-company-name"
                  v-model="contact.companyName"
                  type="text"
                  autocomplete="organization"
                  placeholder="ООО «Пример»"
                  class="cart-input"
                  :aria-invalid="Boolean(validationErrors.companyName)"
                  data-testid="cart-company-name"
                  @input="refreshErrorsIfSubmitted"
                >
                <span v-if="validationErrors.companyName" class="cart-field-error" role="alert">
                  {{ validationErrors.companyName }}
                </span>
              </div>

              <div class="cart-field">
                <label for="cart-company-inn" class="cart-field-label">ИНН</label>
                <input
                  id="cart-company-inn"
                  v-model="contact.companyInn"
                  type="text"
                  inputmode="numeric"
                  placeholder="7707083893"
                  class="cart-input"
                  :aria-invalid="Boolean(validationErrors.companyInn)"
                  data-testid="cart-company-inn"
                  @input="refreshErrorsIfSubmitted"
                >
                <span v-if="validationErrors.companyInn" class="cart-field-error" role="alert">
                  {{ validationErrors.companyInn }}
                </span>
              </div>
            </template>
          </div>

          <div class="cart-step-actions">
            <button type="button" class="cart-btn cart-mobile-next" @click="goToStep('cart')">
              Назад
            </button>
            <button type="button" class="cart-btn cart-btn-primary cart-mobile-next" @click="goToStep('delivery')">
              Далее: получение
            </button>
          </div>
        </section>

        <!-- Step 3: Delivery -->
        <section
          class="cart-card"
          :class="{ 'is-step-active': activeStep === 'delivery' }"
          data-testid="cart-section-delivery"
          aria-labelledby="cart-delivery-heading"
        >
          <div class="cart-card-head">
            <h3 id="cart-delivery-heading">3. Способ получения</h3>
          </div>

          <p v-if="!totals.hasPhysicalItems" class="cart-muted">
            В корзине только цифровые позиции — физическая доставка не требуется.
          </p>

          <template v-else>
            <div class="cart-field">
              <label for="cart-delivery-select" class="cart-field-label">Вариант получения</label>
              <select
                id="cart-delivery-select"
                v-model="delivery.option"
                class="cart-input"
                data-testid="cart-delivery-select"
                @change="refreshErrorsIfSubmitted"
              >
                <option value="courier">Курьер</option>
                <option value="pickup">Самовывоз (бесплатно)</option>
              </select>
            </div>

            <div v-if="delivery.option === 'courier'" class="cart-field">
              <label for="cart-address" class="cart-field-label">Адрес доставки</label>
              <input
                id="cart-address"
                v-model="delivery.address"
                type="text"
                autocomplete="street-address"
                placeholder="Город, улица, дом, квартира/офис"
                class="cart-input"
                :aria-invalid="Boolean(validationErrors.address)"
                data-testid="cart-address"
                @input="refreshErrorsIfSubmitted"
              >
              <span v-if="validationErrors.address" class="cart-field-error" role="alert">
                {{ validationErrors.address }}
              </span>
            </div>

            <div v-else class="cart-field">
              <label for="cart-pickup-select" class="cart-field-label">Пункт самовывоза</label>
              <select
                id="cart-pickup-select"
                v-model="delivery.pickupPointRef"
                class="cart-input"
                :aria-invalid="Boolean(validationErrors.pickupPointRef)"
                data-testid="cart-pickup-select"
                @change="refreshErrorsIfSubmitted"
              >
                <option
                  v-for="point in DEMO_PICKUP_POINTS"
                  :key="point.ref"
                  :value="point.ref"
                >
                  {{ point.title }} — {{ point.address }} ({{ point.hours }})
                </option>
              </select>
              <span v-if="validationErrors.pickupPointRef" class="cart-field-error" role="alert">
                {{ validationErrors.pickupPointRef }}
              </span>
            </div>

            <div class="cart-field">
              <label for="cart-delivery-comment" class="cart-field-label">Комментарий курьеру (необязательно)</label>
              <input
                id="cart-delivery-comment"
                v-model="delivery.comment"
                type="text"
                placeholder="Код домофона, удобное время"
                class="cart-input"
                data-testid="cart-delivery-comment"
              >
            </div>
          </template>

          <div class="cart-step-actions">
            <button type="button" class="cart-btn cart-mobile-next" @click="goToStep('contacts')">
              Назад
            </button>
            <button type="button" class="cart-btn cart-btn-primary cart-mobile-next" @click="goToStep('payment')">
              Далее: оплата
            </button>
          </div>
        </section>

        <!-- Step 4: Payment & Confirmation -->
        <section
          class="cart-card"
          :class="{ 'is-step-active': activeStep === 'payment' }"
          data-testid="cart-section-payment"
          aria-labelledby="cart-payment-heading"
        >
          <div class="cart-card-head">
            <h3 id="cart-payment-heading">4. Оплата (имитация) и подтверждение</h3>
          </div>

          <fieldset class="cart-payment-list">
            <legend class="cart-field-label">Выберите способ</legend>
            <label
              v-for="opt in CART_PAYMENT_OPTIONS"
              :key="opt.code"
              class="cart-payment-option"
              :class="{
                'is-selected': opt.enabled && paymentMethod === opt.code,
                'is-disabled': !opt.enabled || (opt.companyOnly && contact.payerType !== 'company'),
              }"
              :data-payment-option="opt.code"
            >
              <input
                type="radio"
                name="cart-payment-method"
                :value="opt.code"
                :disabled="!opt.enabled"
                :checked="opt.enabled && paymentMethod === opt.code"
                @change="selectPaymentOption(opt)"
              >
              <div class="cart-payment-meta">
                <span class="cart-payment-title">
                  {{ opt.label }}
                  <span v-if="!opt.enabled" class="cart-tag cart-tag-muted">Отключено в макете</span>
                </span>
                <span class="cart-muted">
                  {{ opt.disabledReason ?? opt.description }}
                </span>
              </div>
            </label>
          </fieldset>

          <p v-if="isInvoiceIncompatible" class="cart-alert cart-alert-error" role="alert" data-testid="payment-incompatible-warning">
            Оплата по счёту недоступна для физлица. Выберите «Компания» в контактах или «Тестовая карта (имитация)».
          </p>
          <p v-else-if="validationErrors.paymentMethod" class="cart-field-error" role="alert">
            {{ validationErrors.paymentMethod }}
          </p>

          <!-- Price change re-confirmation gate -->
          <div
            v-if="requiresPriceConfirmation && priceChangeNotice"
            class="cart-alert cart-alert-warn"
            role="alert"
            data-testid="price-change-banner"
          >
            <div>
              <strong>Сумма заказа изменилась</strong>
              <p>
                {{ priceChangeNotice.reason }}
                Было: <strong>{{ formatCartMinor(priceChangeNotice.previousTotalMinor, normalizedCurrency) }}</strong>
                → Стало: <strong>{{ formatCartMinor(priceChangeNotice.newTotalMinor, normalizedCurrency) }}</strong>.
              </p>
            </div>
            <button
              type="button"
              class="cart-btn cart-btn-primary"
              data-testid="confirm-price-change-btn"
              @click="confirmPriceChange"
            >
              Подтверждаю новую сумму
            </button>
          </div>

          <label class="cart-consent">
            <input
              v-model="consentAccepted"
              type="checkbox"
              data-testid="cart-consent-checkbox"
              @change="refreshErrorsIfSubmitted"
            >
            <span>Подтверждаю условия заказа и обработку данных</span>
          </label>
          <p v-if="validationErrors.consent" class="cart-field-error" role="alert">
            {{ validationErrors.consent }}
          </p>

          <div class="cart-checkout-bar">
            <div class="cart-checkout-total">
              <span class="cart-muted">К подтверждению (макет)</span>
              <strong data-testid="cart-footer-total">{{ formatCartMinor(totals.totalMinor, normalizedCurrency) }}</strong>
            </div>
            <button
              type="button"
              class="cart-btn cart-btn-primary cart-submit-btn"
              data-testid="cart-checkout-btn"
              :disabled="!canSubmitCheckout"
              @click="submitCheckout"
            >
              {{ isSubmitting ? 'Обработка…' : 'Оформить заказ (макет)' }}
            </button>
          </div>
          <p class="cart-muted cart-fineprint">
            Кнопка создаёт только локальный демо-результат. Внешняя оплата и отправка в API не выполняются.
          </p>
        </section>
      </div>

      <!-- Sticky summary aside -->
      <aside class="cart-summary-aside" aria-label="Итоговая сумма заказа">
        <div class="cart-summary-card">
          <h3>Итог заказа</h3>
          <dl class="cart-summary-rows">
            <div>
              <dt>Товары ({{ totals.totalQty }} шт.)</dt>
              <dd data-testid="cart-summary-subtotal">{{ formatCartMinor(totals.itemsSubtotalMinor, normalizedCurrency) }}</dd>
            </div>
            <div v-if="totals.discountMinor !== '0'">
              <dt>Скидка <span v-if="appliedCoupon">({{ appliedCoupon.code }})</span></dt>
              <dd class="cart-discount" data-testid="cart-summary-discount">−{{ formatCartMinor(totals.discountMinor, normalizedCurrency) }}</dd>
            </div>
            <div>
              <dt>
                Доставка
                <span class="cart-muted">({{ delivery.option === 'pickup' ? 'самовывоз' : 'курьер' }})</span>
              </dt>
              <dd data-testid="cart-summary-delivery">
                {{ totals.deliveryMinor === '0' ? 'Бесплатно' : formatCartMinor(totals.deliveryMinor, normalizedCurrency) }}
              </dd>
            </div>
            <div class="cart-summary-grand">
              <dt>Итого</dt>
              <dd data-testid="cart-summary-total">{{ formatCartMinor(totals.totalMinor, normalizedCurrency) }}</dd>
            </div>
          </dl>

          <p class="cart-summary-dest">
            <span class="cart-muted">Назначение:</span>
            <code data-testid="cart-destination-ref">{{ destinationInfo.destinationRef || 'не задано' }}</code>
          </p>

          <div class="cart-deferred-note" data-testid="cart-deferred-branch">
            <strong>Отложенные ветви (commerce 92)</strong>
            <p>Личный кабинет покупателя, история заказов и повтор покупки не входят в этот макет.</p>
          </div>
        </div>
      </aside>
    </div>
  </section>
</template>

<style scoped>
.cart-view {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  color: var(--color-text, #1f2328);
  min-width: 0;
  overflow-wrap: anywhere;
}

.cart-prototype-banner {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  padding: 0.75rem 0.9rem;
  border: 1px solid #d4a72c;
  border-radius: var(--radius-md, 8px);
  background: #fff8c5;
  color: #4d2d00;
}

.cart-prototype-badge {
  font-size: 0.95rem;
}

.cart-prototype-note {
  margin: 0;
  font-size: var(--text-sm, 0.875rem);
}

.cart-prototype-pill {
  display: inline-block;
  padding: 0.2rem 0.55rem;
  border-radius: 999px;
  background: #fff8c5;
  border: 1px solid #d4a72c;
  color: #4d2d00;
  font-size: 0.8rem;
  font-weight: 600;
}

.cart-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-end;
  gap: 0.75rem;
}

.cart-header h2 {
  margin: 0;
  font-size: 1.35rem;
}

.cart-subtitle {
  margin: 0.2rem 0 0;
  font-size: var(--text-sm, 0.875rem);
  color: var(--color-text-muted, #57606a);
}

.cart-steps {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
}

.cart-step-btn {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  min-height: 36px;
  padding: 0.3rem 0.65rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: 999px;
  background: var(--color-surface, #ffffff);
  color: inherit;
  font: inherit;
  font-size: var(--text-sm, 0.875rem);
  cursor: pointer;
}

.cart-step-btn.is-active {
  border-color: var(--color-accent, #0969da);
  background: var(--color-accent, #0969da);
  color: #ffffff;
}

.cart-step-btn.is-completed:not(.is-active) {
  border-color: #2da44e;
  color: #1a7f37;
}

.cart-step-index {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 1.25rem;
  height: 1.25rem;
  border-radius: 50%;
  background: rgba(0, 0, 0, 0.08);
  font-size: 0.75rem;
  font-weight: 600;
}

.cart-step-btn.is-active .cart-step-index {
  background: rgba(255, 255, 255, 0.24);
}

.cart-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 320px;
  gap: 1rem;
  align-items: start;
}

.cart-main {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  min-width: 0;
}

.cart-card,
.cart-summary-card,
.cart-receipt {
  display: flex;
  flex-direction: column;
  gap: 0.8rem;
  padding: 1rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-md, 8px);
  background: var(--color-surface, #ffffff);
  min-width: 0;
}

.cart-summary-aside {
  position: sticky;
  top: 1rem;
}

.cart-card-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 0.5rem;
}

.cart-card h3,
.cart-summary-card h3,
.cart-receipt h3 {
  margin: 0;
  font-size: 1.05rem;
}

.cart-lines {
  display: flex;
  flex-direction: column;
  gap: 0.65rem;
  margin: 0;
  padding: 0;
  list-style: none;
}

.cart-line {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 0.75rem;
  padding: 0.75rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-surface, #ffffff);
}

.cart-line.is-unavailable {
  border-color: #ff8182;
  background: #ffebe9;
}

.cart-line.is-over-stock {
  border-color: #d4a72c;
  background: #fff8c5;
}

.cart-line-info {
  flex: 1 1 200px;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
}

.cart-line-title {
  font-weight: 600;
}

.cart-line-variant,
.cart-line-unit {
  font-size: var(--text-sm, 0.875rem);
}

.cart-line-warning {
  margin-top: 0.25rem;
  font-size: var(--text-sm, 0.875rem);
  color: #cf222e;
}

.cart-line-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.6rem;
}

.cart-qty-stepper {
  display: inline-flex;
  align-items: center;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  overflow: hidden;
  background: var(--color-surface, #ffffff);
}

.cart-qty-btn {
  min-width: 38px;
  min-height: 38px;
  border: none;
  background: var(--color-surface-muted, #f6f8fa);
  color: inherit;
  font-size: 1.05rem;
  cursor: pointer;
}

.cart-qty-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.cart-qty-input {
  width: 3rem;
  min-height: 38px;
  border: none;
  border-left: 1px solid var(--color-border, #d0d7de);
  border-right: 1px solid var(--color-border, #d0d7de);
  text-align: center;
  font: inherit;
  color: inherit;
  background: transparent;
}

.cart-line-total {
  min-width: 6.5rem;
  text-align: right;
  font-weight: 600;
}

.cart-remove-btn,
.cart-link-btn {
  min-height: 36px;
  padding: 0.25rem 0.55rem;
  border: none;
  background: transparent;
  color: #cf222e;
  font: inherit;
  font-size: var(--text-sm, 0.875rem);
  cursor: pointer;
  text-decoration: underline;
}

.cart-coupon-box {
  display: flex;
  flex-direction: column;
  gap: 0.4rem;
}

.cart-coupon-row {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.cart-coupon-row .cart-input {
  flex: 1 1 200px;
}

.cart-coupon-msg {
  margin: 0;
  font-size: var(--text-sm, 0.875rem);
}

.cart-coupon-msg.is-ok {
  color: #1a7f37;
}

.cart-coupon-msg.is-error {
  color: #cf222e;
}

.cart-fields-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.75rem;
}

.cart-field {
  display: flex;
  flex-direction: column;
  gap: 0.3rem;
  min-width: 0;
}

.cart-field-full {
  grid-column: 1 / -1;
}

.cart-field-label {
  font-size: var(--text-sm, 0.875rem);
  font-weight: 600;
}

.cart-input {
  width: 100%;
  box-sizing: border-box;
  min-height: 40px;
  padding: 0.45rem 0.65rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-surface, #ffffff);
  color: inherit;
  font: inherit;
}

.cart-input[aria-invalid='true'] {
  border-color: #cf222e;
}

.cart-field-error {
  margin: 0;
  font-size: var(--text-sm, 0.875rem);
  color: #cf222e;
}

.cart-radio-row {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
  margin: 0;
  padding: 0;
  border: none;
}

.cart-choice-pill {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  min-height: 40px;
  padding: 0.35rem 0.75rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  cursor: pointer;
}

.cart-choice-pill.is-selected {
  border-color: var(--color-accent, #0969da);
  background: #ddf4ff;
}

.cart-payment-list {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  margin: 0;
  padding: 0;
  border: none;
}

.cart-payment-option {
  display: flex;
  align-items: flex-start;
  gap: 0.6rem;
  padding: 0.65rem 0.75rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  cursor: pointer;
}

.cart-payment-option.is-selected {
  border-color: var(--color-accent, #0969da);
  background: #ddf4ff;
}

.cart-payment-option.is-disabled {
  background: var(--color-surface-muted, #f6f8fa);
  opacity: 0.78;
}

.cart-payment-meta {
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
  font-size: var(--text-sm, 0.875rem);
}

.cart-payment-title {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.4rem;
  font-weight: 600;
}

.cart-tag {
  display: inline-block;
  padding: 0.1rem 0.45rem;
  border-radius: 999px;
  font-size: 0.75rem;
  font-weight: 600;
  background: #ddf4ff;
  color: #0969da;
}

.cart-tag-muted {
  background: #eaeef2;
  color: #57606a;
}

.cart-consent {
  display: flex;
  align-items: flex-start;
  gap: 0.5rem;
  font-size: var(--text-sm, 0.875rem);
  cursor: pointer;
}

.cart-consent input[type='checkbox'] {
  width: 1.15rem;
  height: 1.15rem;
  flex-shrink: 0;
  margin-top: 0.1rem;
}

.cart-checkout-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  padding-top: 0.65rem;
  border-top: 1px solid var(--color-border, #d0d7de);
}

.cart-checkout-total {
  display: flex;
  flex-direction: column;
  gap: 0.1rem;
}

.cart-checkout-total strong {
  font-size: 1.2rem;
}

.cart-btn {
  min-height: 40px;
  padding: 0.45rem 0.9rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-surface, #ffffff);
  color: inherit;
  font: inherit;
  font-weight: 500;
  cursor: pointer;
}

.cart-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.cart-btn-primary {
  border-color: var(--color-accent, #0969da);
  background: var(--color-accent, #0969da);
  color: #ffffff;
  font-weight: 600;
}

.cart-btn-sm {
  min-height: 34px;
  padding: 0.25rem 0.6rem;
  font-size: 0.82rem;
}

.cart-submit-btn {
  min-height: 44px;
  padding: 0.55rem 1.2rem;
}

.cart-step-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.cart-mobile-next {
  display: none;
}

.cart-demo-toolbar {
  display: flex;
  flex-direction: column;
  gap: 0.45rem;
  padding: 0.65rem 0.75rem;
  border: 1px dashed var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-surface-muted, #f6f8fa);
}

.cart-demo-toolbar-title {
  font-size: 0.82rem;
  font-weight: 600;
  color: var(--color-text-muted, #57606a);
}

.cart-demo-toolbar-buttons {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
}

.cart-alert {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.6rem;
  padding: 0.65rem 0.75rem;
  border-radius: var(--radius-sm, 6px);
  font-size: var(--text-sm, 0.875rem);
}

.cart-alert p {
  margin: 0.2rem 0 0;
}

.cart-alert-error {
  border: 1px solid #ff8182;
  background: #ffebe9;
  color: #cf222e;
}

.cart-alert-warn {
  border: 1px solid #d4a72c;
  background: #fff8c5;
  color: #4d2d00;
}

.cart-summary-rows {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  margin: 0;
}

.cart-summary-rows > div {
  display: flex;
  justify-content: space-between;
  gap: 0.5rem;
  font-size: var(--text-sm, 0.875rem);
}

.cart-summary-rows dd {
  margin: 0;
  font-weight: 500;
}

.cart-summary-grand {
  padding-top: 0.55rem;
  border-top: 1px solid var(--color-border, #d0d7de);
  font-size: 1.05rem;
  font-weight: 700;
}

.cart-summary-grand dd {
  font-weight: 700;
}

.cart-discount {
  color: #1a7f37;
}

.cart-summary-dest {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  margin: 0;
  font-size: 0.8rem;
}

.cart-summary-dest code {
  word-break: break-all;
}

.cart-deferred-note {
  padding: 0.65rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-surface-muted, #f6f8fa);
  font-size: 0.8rem;
}

.cart-deferred-note p {
  margin: 0.25rem 0 0;
  color: var(--color-text-muted, #57606a);
}

.cart-empty {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.5rem;
  padding: 1rem;
  border: 1px dashed var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
}

.cart-empty p {
  margin: 0;
}

.cart-receipt-grid {
  display: grid;
  grid-template-columns: auto 1fr;
  gap: 0.4rem 0.9rem;
  margin: 0;
  font-size: var(--text-sm, 0.875rem);
}

.cart-receipt-grid dt {
  color: var(--color-text-muted, #57606a);
}

.cart-receipt-grid dd {
  margin: 0;
}

.cart-receipt-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.cart-muted {
  color: var(--color-text-muted, #57606a);
}

.cart-status-hint,
.cart-fineprint {
  margin: 0;
  font-size: 0.82rem;
}

/* Mobile 390px single-column layout */
@media (max-width: 640px) {
  .cart-layout {
    grid-template-columns: 1fr;
  }

  .cart-summary-aside {
    position: static;
  }

  .cart-fields-grid {
    grid-template-columns: 1fr;
  }

  .cart-card:not(.is-step-active) {
    display: none;
  }

  .cart-mobile-next {
    display: inline-flex;
    align-items: center;
    justify-content: center;
  }

  .cart-line {
    flex-direction: column;
    align-items: stretch;
  }

  .cart-line-controls {
    justify-content: space-between;
  }

  .cart-line-total {
    min-width: auto;
    text-align: left;
  }

  .cart-qty-btn,
  .cart-qty-input,
  .cart-btn,
  .cart-input,
  .cart-step-btn {
    min-height: 44px;
  }

  .cart-checkout-bar {
    flex-direction: column;
    align-items: stretch;
  }

  .cart-submit-btn {
    width: 100%;
  }

  .cart-receipt-grid {
    grid-template-columns: 1fr;
  }
}
</style>
