<script setup lang="ts">
import { ref } from 'vue'

export interface CartLineItem {
  productCode: string
  title: string
  qty: number
  unitPriceMinor: number
  availableQty: number
}

const props = withDefaults(defineProps<{
  lines?: CartLineItem[]
  currency?: string
  quoteRef?: string
  quoteVersion?: number
  destinationRef?: string
}>(), {
  lines: () => [],
  currency: 'RUB',
  quoteRef: '',
  quoteVersion: 1,
  destinationRef: '',
})

const emit = defineEmits<{
  (e: 'quote', payload: { coupon: string; deliveryOption: string }): void
  (e: 'checkout', payload: { quoteRef: string; quoteVersion: number; destinationRef: string; consentAccepted: boolean }): void
}>()

const coupon = ref('')
const deliveryOption = ref('courier')
const consentAccepted = ref(false)
const receiptUrl = ref('')

async function submitCheckout() {
  if (!consentAccepted.value || !props.quoteRef) return
  emit('checkout', {
    quoteRef: props.quoteRef,
    quoteVersion: props.quoteVersion,
    destinationRef: props.destinationRef,
    consentAccepted: consentAccepted.value,
  })
}
</script>

<template>
  <section
    class="cart-view"
    data-testid="cart-view"
    data-quote-endpoint="/api/v1/public/store/cart/quote"
    data-checkout-endpoint="/api/v1/public/store/checkout"
  >
    <h3>Корзина</h3>
    <ul>
      <li v-for="line in lines" :key="line.productCode">
        <span>{{ line.title }} × {{ line.qty }}</span>
        <span v-if="line.qty > line.availableQty">Доступно: {{ line.availableQty }}</span>
      </li>
    </ul>
    <input v-model="coupon" type="text" placeholder="Купон">
    <select v-model="deliveryOption">
      <option value="courier">Курьер</option>
      <option value="pickup">Самовывоз</option>
    </select>
    <label>
      <input v-model="consentAccepted" type="checkbox">
      Подтверждаю условия заказа и обработку данных
    </label>
    <button type="button" @click="emit('quote', { coupon, deliveryOption })">Пересчитать</button>
    <button type="button" :disabled="!consentAccepted || !quoteRef" @click="submitCheckout">Оформить заказ</button>
    <a v-if="receiptUrl" :href="receiptUrl">Статус заказа</a>
  </section>
</template>
