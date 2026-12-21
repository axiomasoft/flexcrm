<script setup lang="ts">
import { computed, ref } from 'vue'

export interface StoreBindingDraft {
  storeId: string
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

const props = withDefaults(defineProps<{
  initial?: Partial<StoreBindingDraft>
  readOnly?: boolean
}>(), {
  readOnly: false,
})

const emit = defineEmits<{
  (e: 'update:binding', payload: StoreBindingDraft): void
}>()

const storeId = ref(props.initial?.storeId ?? '')
const priceChannelId = ref(props.initial?.priceChannelId ?? '')
const fulfillmentRef = ref(props.initial?.fulfillmentRef ?? '')
const deliveryMethodsText = ref((props.initial?.deliveryMethods ?? ['courier', 'pickup']).join(', '))
const payerTypesText = ref((props.initial?.payerTypes ?? ['individual', 'company']).join(', '))
const regionsText = ref((props.initial?.regions ?? ['RU-MOW']).join(', '))
const showOutOfStock = ref(props.initial?.showOutOfStock ?? true)
const testPaymentEnabled = ref(props.initial?.paymentRestrictions?.testPaymentEnabled ?? true)

const isValid = computed(() =>
  storeId.value.trim().length > 0
  && priceChannelId.value.trim().length > 0
  && fulfillmentRef.value.trim().length > 0,
)

function saveDraft() {
  if (props.readOnly || !isValid.value) return
  emit('update:binding', {
    storeId: storeId.value.trim(),
    priceChannelId: priceChannelId.value.trim(),
    fulfillmentRef: fulfillmentRef.value.trim(),
    deliveryMethods: deliveryMethodsText.value.split(',').map((s) => s.trim()).filter(Boolean),
    payerTypes: payerTypesText.value.split(',').map((s) => s.trim()).filter(Boolean),
    regions: regionsText.value.split(',').map((s) => s.trim()).filter(Boolean),
    showOutOfStock: showOutOfStock.value,
    paymentRestrictions: {
      testPaymentEnabled: testPaymentEnabled.value,
      allowedMethods: testPaymentEnabled.value ? ['test_card'] : [],
    },
  })
}
</script>

<template>
  <section class="store-settings" data-testid="store-settings">
    <header>
      <h3>Привязка магазина к кандидату выпуска</h3>
      <p v-if="readOnly">Активный выпуск доступен только для чтения; для смены магазина подготовьте новый выпуск.</p>
    </header>
    <div class="field">
      <label for="store-id">Магазин (storeId)</label>
      <input id="store-id" v-model="storeId" :disabled="readOnly" type="text">
    </div>
    <div class="field">
      <label for="price-channel-id">Канал цен (priceChannelId)</label>
      <input id="price-channel-id" v-model="priceChannelId" :disabled="readOnly" type="text">
    </div>
    <div class="field">
      <label for="fulfillment-ref">Склад (fulfillmentRef)</label>
      <input id="fulfillment-ref" v-model="fulfillmentRef" :disabled="readOnly" type="text">
    </div>
    <div class="field">
      <label for="delivery-methods">Способы доставки</label>
      <input id="delivery-methods" v-model="deliveryMethodsText" :disabled="readOnly" type="text">
    </div>
    <div class="field">
      <label for="payer-types">Типы плательщика</label>
      <input id="payer-types" v-model="payerTypesText" :disabled="readOnly" type="text">
    </div>
    <div class="field">
      <label for="regions">Регионы</label>
      <input id="regions" v-model="regionsText" :disabled="readOnly" type="text">
    </div>
    <label class="checkbox">
      <input v-model="showOutOfStock" :disabled="readOnly" type="checkbox">
      Показывать отсутствующие товары
    </label>
    <label class="checkbox">
      <input v-model="testPaymentEnabled" :disabled="readOnly" type="checkbox">
      Разрешить тестовый способ оплаты
    </label>
    <button v-if="!readOnly" type="button" :disabled="!isValid" @click="saveDraft">
      Сохранить привязку в кандидат выпуска
    </button>
  </section>
</template>
