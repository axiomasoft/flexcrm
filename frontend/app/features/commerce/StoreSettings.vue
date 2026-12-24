<script lang="ts">
export type DeliveryMethodCode = 'courier' | 'pickup' | 'post'
export type PaymentMethodCode = 'test_card' | 'bank_transfer' | 'online_card' | 'sbp' | 'cash_on_delivery'

export interface StoreOption {
  id: string
  name: string
  currency?: string
  catalogId?: string
}

export interface NamedOption {
  id: string
  name: string
}

export interface DeliveryMethodOption {
  code: DeliveryMethodCode
  label: string
  description: string
  available: boolean
  disabledReason?: string
}

export interface PaymentMethodOption {
  code: PaymentMethodCode
  label: string
  description: string
  available: boolean
  disabledReason?: string
  requiresCompanyPayer?: boolean
  blockedDeliveryMethods?: DeliveryMethodCode[]
}

export interface StoreBindingDraft {
  storeId: string
  storeName?: string
  currency?: string
  siteId?: string
  catalogId?: string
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

export interface ReleasePageBindingRef {
  path: string
  pageId: string
  revisionNo: number
}

export const DELIVERY_METHOD_OPTIONS: readonly DeliveryMethodOption[] = [
  {
    code: 'courier',
    label: 'Курьерская доставка',
    description: 'Доставка по адресу покупателя в выбранных регионах.',
    available: true,
  },
  {
    code: 'pickup',
    label: 'Самовывоз со склада',
    description: 'Получение заказа в пункте выдачи привязанного склада.',
    available: true,
  },
  {
    code: 'post',
    label: 'Почта и внешние ТК',
    description: 'Внешние службы доставки.',
    available: false,
    disabledReason: 'Интеграция внешних служб доставки пока не подключена.',
  },
]

export const PAYMENT_METHOD_OPTIONS: readonly PaymentMethodOption[] = [
  {
    code: 'test_card',
    label: 'Тестовая карта (демо)',
    description: 'Имитация оплаты без реального списания средств.',
    available: true,
  },
  {
    code: 'bank_transfer',
    label: 'Безналичный расчёт по счёту',
    description: 'Доступно только для юридических лиц.',
    available: true,
    requiresCompanyPayer: true,
  },
  {
    code: 'online_card',
    label: 'Онлайн-оплата картой',
    description: 'Приём банковских карт.',
    available: false,
    disabledReason: 'Внешний эквайринг не подключён.',
  },
  {
    code: 'sbp',
    label: 'СБП',
    description: 'Система быстрых платежей.',
    available: false,
    disabledReason: 'Интеграция СБП не подключена.',
  },
  {
    code: 'cash_on_delivery',
    label: 'Оплата при получении',
    description: 'Наличные или терминал курьера.',
    available: false,
    disabledReason: 'Кассовый модуль и эквайринг при получении не подключены.',
    blockedDeliveryMethods: ['post'],
  },
]

export const SUPPORTED_STORE_CURRENCIES: readonly string[] = ['RUB', 'USD', 'EUR', 'KZT', 'BYN', 'JPY']
</script>

<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useSessionStore } from '~/stores/session.store'
import {
  extractHttpStatus,
  isAbortError,
  isSitesApiConfigured,
  isSitesApiUnavailableError,
  isValidUuid,
  sitesApiFetch,
  type SiteHttpError,
} from '~/composables/requests/sitesRequest'
import { normalizeCurrencyCode } from './catalogMoney'

const ALLOWED_DELIVERY_CODES = new Set<string>(
  DELIVERY_METHOD_OPTIONS.filter((m) => m.available).map((m) => m.code),
)
const ALLOWED_PAYMENT_CODES = new Set<string>(
  PAYMENT_METHOD_OPTIONS.filter((m) => m.available).map((m) => m.code),
)

const props = withDefaults(defineProps<{
  initial?: Partial<StoreBindingDraft>
  readOnly?: boolean
  forbidden?: boolean
  siteId?: string
  siteVersion?: number
  pages?: ReleasePageBindingRef[]
  stores?: StoreOption[]
  priceChannels?: NamedOption[]
  catalogs?: NamedOption[]
  sites?: NamedOption[]
}>(), {
  readOnly: false,
  forbidden: false,
  siteId: '',
  siteVersion: 1,
  pages: () => [],
  stores: () => [],
  priceChannels: () => [],
  catalogs: () => [],
  sites: () => [],
})

const emit = defineEmits<{
  (e: 'update:binding', payload: StoreBindingDraft): void
  (e: 'verified', payload: { manifestDigest: string; pageCount: number; baseVersion: number }): void
  (e: 'forbidden'): void
}>()

const session = useSessionStore()

function initialDeliverySelection(): string[] {
  const source = props.initial?.deliveryMethods ?? ['courier', 'pickup']
  return source.filter((code) => ALLOWED_DELIVERY_CODES.has(code))
}

function initialPaymentSelection(): string[] {
  const testEnabled = props.initial?.paymentRestrictions?.testPaymentEnabled ?? true
  const raw = props.initial?.paymentRestrictions?.allowedMethods
  if (raw && raw.length > 0) {
    return raw.filter((code) => ALLOWED_PAYMENT_CODES.has(code) && (code !== 'test_card' || testEnabled))
  }
  return testEnabled ? ['test_card'] : []
}

const storeId = ref(props.initial?.storeId ?? '')
const storeName = ref(props.initial?.storeName ?? '')
const currency = ref(normalizeCurrencyCode(props.initial?.currency, 'RUB'))
const selectedSiteId = ref(props.initial?.siteId ?? props.siteId ?? '')
const catalogId = ref(props.initial?.catalogId ?? '')
const priceChannelId = ref(props.initial?.priceChannelId ?? '')
const fulfillmentRef = ref(props.initial?.fulfillmentRef ?? '')
const selectedDeliveryMethods = ref<string[]>(initialDeliverySelection())
const payerTypes = ref<string[]>(props.initial?.payerTypes ? [...props.initial.payerTypes] : ['individual', 'company'])
const regionsText = ref((props.initial?.regions ?? ['RU-MOW']).join(', '))
const showOutOfStock = ref(props.initial?.showOutOfStock ?? true)
const testPaymentEnabled = ref(props.initial?.paymentRestrictions?.testPaymentEnabled ?? true)
const selectedPaymentMethods = ref<string[]>(initialPaymentSelection())

const verifying = ref(false)
const localForbidden = ref(false)
const disconnected = ref(false)
const errorMessage = ref('')
const errorStatus = ref<number | null>(null)
const statusMessage = ref('')
const verificationDigest = ref('')
const failedVerify = ref(false)
const submittedOnce = ref(false)

let scopeGeneration = 0
let activeAbort: AbortController | null = null

const scopeKey = computed(() => JSON.stringify(session.queryScope))
const isForbidden = computed(() => props.forbidden || localForbidden.value)
const controlsDisabled = computed(() => props.readOnly || isForbidden.value || verifying.value)

const parsedRegions = computed(() =>
  Array.from(new Set(regionsText.value.split(',').map((s) => s.trim()).filter(Boolean))),
)

const effectiveAllowedPayments = computed(() => {
  const result = new Set<string>()
  for (const code of selectedPaymentMethods.value) {
    if (!ALLOWED_PAYMENT_CODES.has(code)) continue
    if (code === 'test_card' && !testPaymentEnabled.value) continue
    result.add(code)
  }
  if (testPaymentEnabled.value && result.size === 0 && selectedPaymentMethods.value.includes('test_card')) {
    result.add('test_card')
  }
  return Array.from(result)
})

const compatibilityWarnings = computed<string[]>(() => {
  const warnings: string[] = []
  if (selectedDeliveryMethods.value.length === 0) {
    warnings.push('Выберите хотя бы один доступный способ доставки.')
  }
  if (payerTypes.value.length === 0) {
    warnings.push('Выберите хотя бы один тип плательщика.')
  }
  if (
    selectedPaymentMethods.value.includes('bank_transfer') &&
    !payerTypes.value.includes('company')
  ) {
    warnings.push(
      'Недоступное сочетание: «Безналичный расчёт по счёту» доступен только для юридических лиц (включите тип плательщика «Юрлицо»).',
    )
  }
  if (
    selectedPaymentMethods.value.includes('test_card') &&
    !testPaymentEnabled.value
  ) {
    warnings.push(
      'Тестовая карта отключена переключателем тестового режима оплаты и не будет доступна покупателям.',
    )
  }
  if (effectiveAllowedPayments.value.length === 0) {
    warnings.push(
      'Не выбран ни один активный способ оплаты: оформление заказа на витрине будет недоступно.',
    )
  }
  return warnings
})

const fieldErrors = computed<Record<string, string>>(() => {
  const errors: Record<string, string> = {}
  const trimmedStoreId = storeId.value.trim()
  const trimmedChannelId = priceChannelId.value.trim()
  const trimmedFulfillment = fulfillmentRef.value.trim()
  const trimmedStoreName = storeName.value.trim()
  const trimmedSiteId = selectedSiteId.value.trim()
  const trimmedCatalogId = catalogId.value.trim()

  if (!trimmedStoreId) {
    errors.storeId = 'Укажите UUID магазина (storeId).'
  } else if (!isValidUuid(trimmedStoreId)) {
    errors.storeId = 'storeId должен быть валидным UUID.'
  }

  if (trimmedStoreName.length > 120) {
    errors.storeName = 'Название магазина не должно превышать 120 символов.'
  }

  if (!/^[A-Z]{3}$/.test(normalizeCurrencyCode(currency.value, ''))) {
    errors.currency = 'Укажите корректный 3-буквенный код валюты (ISO 4217).'
  }

  if (trimmedSiteId && !isValidUuid(trimmedSiteId)) {
    errors.siteId = 'ID сайта должен быть валидным UUID.'
  }

  if (trimmedCatalogId && !isValidUuid(trimmedCatalogId)) {
    errors.catalogId = 'ID каталога должен быть валидным UUID.'
  }

  if (!trimmedChannelId) {
    errors.priceChannelId = 'Укажите UUID канала цен (priceChannelId).'
  } else if (!isValidUuid(trimmedChannelId)) {
    errors.priceChannelId = 'priceChannelId должен быть валидным UUID.'
  }

  if (!trimmedFulfillment) {
    errors.fulfillmentRef = 'Укажите склад отгрузки (fulfillmentRef).'
  } else if (trimmedFulfillment.length > 128) {
    errors.fulfillmentRef = 'Код склада не должен превышать 128 символов.'
  }

  if (selectedDeliveryMethods.value.length === 0) {
    errors.deliveryMethods = 'Выберите хотя бы один доступный способ доставки.'
  }

  if (payerTypes.value.length === 0) {
    errors.payerTypes = 'Выберите хотя бы один тип плательщика.'
  }

  return errors
})

const hasBlockingCompatibilityError = computed(() =>
  selectedPaymentMethods.value.includes('bank_transfer') && !payerTypes.value.includes('company'),
)

const isValid = computed(() =>
  Object.keys(fieldErrors.value).length === 0 && !hasBlockingCompatibilityError.value,
)

const canVerifyRemote = computed(() =>
  !controlsDisabled.value &&
  isValid.value &&
  (selectedSiteId.value.trim() || props.siteId.trim()).length > 0 &&
  props.pages.length > 0,
)

function buildDraftPayload(): StoreBindingDraft {
  const payload: StoreBindingDraft = {
    storeId: storeId.value.trim().toLowerCase(),
    priceChannelId: priceChannelId.value.trim().toLowerCase(),
    fulfillmentRef: fulfillmentRef.value.trim(),
    deliveryMethods: selectedDeliveryMethods.value.filter((code) => ALLOWED_DELIVERY_CODES.has(code)),
    payerTypes: [...payerTypes.value],
    regions: parsedRegions.value,
    showOutOfStock: showOutOfStock.value,
    paymentRestrictions: {
      testPaymentEnabled: testPaymentEnabled.value,
      allowedMethods: effectiveAllowedPayments.value,
    },
  }
  const trimmedName = storeName.value.trim()
  if (trimmedName) payload.storeName = trimmedName
  payload.currency = normalizeCurrencyCode(currency.value, 'RUB')
  const trimmedSiteId = selectedSiteId.value.trim()
  if (trimmedSiteId) payload.siteId = trimmedSiteId.toLowerCase()
  const trimmedCatalogId = catalogId.value.trim()
  if (trimmedCatalogId) payload.catalogId = trimmedCatalogId.toLowerCase()
  return payload
}

function toggleDeliveryMethod(code: DeliveryMethodCode) {
  if (controlsDisabled.value || !ALLOWED_DELIVERY_CODES.has(code)) return
  if (selectedDeliveryMethods.value.includes(code)) {
    selectedDeliveryMethods.value = selectedDeliveryMethods.value.filter((m) => m !== code)
  } else {
    selectedDeliveryMethods.value = [...selectedDeliveryMethods.value, code]
  }
}

function togglePaymentMethod(code: PaymentMethodCode) {
  if (controlsDisabled.value || !ALLOWED_PAYMENT_CODES.has(code)) return
  if (code === 'test_card' && !testPaymentEnabled.value) return
  if (selectedPaymentMethods.value.includes(code)) {
    selectedPaymentMethods.value = selectedPaymentMethods.value.filter((m) => m !== code)
  } else {
    selectedPaymentMethods.value = [...selectedPaymentMethods.value, code]
  }
}

function togglePayerType(type: 'individual' | 'company') {
  if (controlsDisabled.value) return
  if (payerTypes.value.includes(type)) {
    payerTypes.value = payerTypes.value.filter((t) => t !== type)
  } else {
    payerTypes.value = [...payerTypes.value, type]
  }
}

function onStoreSelectChange(id: string) {
  storeId.value = id
  const found = props.stores.find((s) => s.id === id)
  if (!found) return
  if (!storeName.value.trim()) storeName.value = found.name
  if (found.currency) currency.value = normalizeCurrencyCode(found.currency, currency.value)
  if (found.catalogId && !catalogId.value) catalogId.value = found.catalogId
}

function saveDraft() {
  submittedOnce.value = true
  errorMessage.value = ''
  errorStatus.value = null
  if (controlsDisabled.value) return
  if (!isValid.value) {
    errorMessage.value = hasBlockingCompatibilityError.value
      ? 'Исправьте несовместимое сочетание оплаты и типа плательщика.'
      : 'Проверьте обязательные поля привязки магазина.'
    return
  }
  const payload = buildDraftPayload()
  statusMessage.value = 'Привязка магазина сохранена в локальный черновик кандидата выпуска.'
  emit('update:binding', payload)
}

function nextAbortSignal(): AbortSignal {
  activeAbort?.abort()
  activeAbort = new AbortController()
  return activeAbort.signal
}

function applyForbiddenFailClosed(message: string) {
  activeAbort?.abort()
  activeAbort = null
  localForbidden.value = true
  storeId.value = ''
  storeName.value = ''
  catalogId.value = ''
  priceChannelId.value = ''
  fulfillmentRef.value = ''
  selectedDeliveryMethods.value = []
  selectedPaymentMethods.value = []
  verificationDigest.value = ''
  statusMessage.value = ''
  failedVerify.value = false
  errorStatus.value = 403
  errorMessage.value = message || 'Доступ к настройкам магазина закрыт для текущей роли (403).'
  emit('forbidden')
}

function resetForScopeChange() {
  scopeGeneration += 1
  activeAbort?.abort()
  activeAbort = null
  storeId.value = props.initial?.storeId ?? ''
  storeName.value = props.initial?.storeName ?? ''
  currency.value = normalizeCurrencyCode(props.initial?.currency, 'RUB')
  selectedSiteId.value = props.initial?.siteId ?? props.siteId ?? ''
  catalogId.value = props.initial?.catalogId ?? ''
  priceChannelId.value = props.initial?.priceChannelId ?? ''
  fulfillmentRef.value = props.initial?.fulfillmentRef ?? ''
  selectedDeliveryMethods.value = initialDeliverySelection()
  payerTypes.value = props.initial?.payerTypes ? [...props.initial.payerTypes] : ['individual', 'company']
  regionsText.value = (props.initial?.regions ?? ['RU-MOW']).join(', ')
  showOutOfStock.value = props.initial?.showOutOfStock ?? true
  testPaymentEnabled.value = props.initial?.paymentRestrictions?.testPaymentEnabled ?? true
  selectedPaymentMethods.value = initialPaymentSelection()
  verifying.value = false
  localForbidden.value = false
  disconnected.value = false
  errorMessage.value = ''
  errorStatus.value = null
  statusMessage.value = ''
  verificationDigest.value = ''
  failedVerify.value = false
  submittedOnce.value = false
}

async function verifyBindingInRelease() {
  submittedOnce.value = true
  if (controlsDisabled.value) return
  if (!isValid.value) {
    errorMessage.value = hasBlockingCompatibilityError.value
      ? 'Исправьте несовместимое сочетание оплаты и типа плательщика перед проверкой.'
      : 'Исправьте ошибки в полях привязки магазина перед проверкой.'
    return
  }
  const targetSiteId = (selectedSiteId.value.trim() || props.siteId.trim())
  if (!targetSiteId || props.pages.length === 0) {
    errorMessage.value = 'Для серверной проверки привязки выберите сайт и хотя бы одну страницу выпуска.'
    return
  }
  if (!isSitesApiConfigured()) {
    disconnected.value = true
    errorMessage.value = 'Сервис сайтов не подключён: серверная проверка привязки недоступна. Введённые поля сохранены.'
    return
  }

  const payload = buildDraftPayload()
  disconnected.value = false
  verifying.value = true
  failedVerify.value = false
  errorMessage.value = ''
  errorStatus.value = null
  statusMessage.value = ''

  const gen = scopeGeneration
  const signal = nextAbortSignal()

  try {
    const data = await sitesApiFetch<{
      releaseDiff?: {
        baseVersion: number
        manifestDigest: string
        pageCount: number
      }
    }>(
      session,
      `/api/v1/sites/${encodeURIComponent(targetSiteId)}/releases/preview`,
      {
        method: 'POST',
        signal,
        body: {
          baseVersion: props.siteVersion,
          pageRevisions: props.pages,
          storeBinding: payload,
        },
        fallbackError: 'Не удалось проверить привязку магазина. Введённые поля сохранены.',
      },
    )
    if (gen !== scopeGeneration) return
    if (data.releaseDiff) {
      verificationDigest.value = data.releaseDiff.manifestDigest
      statusMessage.value = `Привязка проверена для выпуска v${data.releaseDiff.baseVersion} (${data.releaseDiff.pageCount} стр.).`
      emit('verified', {
        manifestDigest: data.releaseDiff.manifestDigest,
        pageCount: data.releaseDiff.pageCount,
        baseVersion: data.releaseDiff.baseVersion,
      })
    }
    emit('update:binding', payload)
  } catch (err) {
    if (gen !== scopeGeneration || isAbortError(err, signal)) return
    const statusCode = extractHttpStatus(err)
    errorStatus.value = statusCode
    if (statusCode === 403) {
      applyForbiddenFailClosed(
        err instanceof Error ? err.message : 'Доступ к настройкам магазина закрыт для текущей роли (403).',
      )
      return
    }
    if (statusCode === 409) {
      const siteErr = err as SiteHttpError
      errorMessage.value = siteErr.currentVersion !== undefined
        ? `Конфликт версии сайта (текущая: ${siteErr.currentVersion}). Введённые настройки магазина сохранены — обновите версию и повторите.`
        : 'Конфликт версии сайта. Введённые настройки магазина сохранены — обновите версию и повторите.'
      return
    }
    if (statusCode === 422) {
      errorMessage.value = err instanceof Error && err.message
        ? `${err.message} Введённые настройки сохранены.`
        : 'Параметры привязки магазина не прошли проверку (422). Ввод сохранён.'
      return
    }
    if (isSitesApiUnavailableError(err) && !isSitesApiConfigured()) {
      disconnected.value = true
    }
    failedVerify.value = true
    errorMessage.value = err instanceof Error && err.message
      ? err.message
      : 'Ошибка сети при проверке привязки магазина. Ввод сохранён.'
  } finally {
    if (gen === scopeGeneration) verifying.value = false
  }
}

watch(testPaymentEnabled, (enabled) => {
  if (!enabled) {
    selectedPaymentMethods.value = selectedPaymentMethods.value.filter((m) => m !== 'test_card')
  } else if (!selectedPaymentMethods.value.includes('test_card')) {
    selectedPaymentMethods.value = [...selectedPaymentMethods.value, 'test_card']
  }
})

watch(() => props.siteId, (next) => {
  if (next && !props.initial?.siteId) {
    selectedSiteId.value = next
  }
})

watch(() => props.forbidden, (next) => {
  if (next) {
    applyForbiddenFailClosed('Доступ к настройкам магазина закрыт для текущей роли (403).')
  }
})

watch(scopeKey, () => {
  resetForScopeChange()
})

onBeforeUnmount(() => {
  activeAbort?.abort()
})
</script>

<template>
  <section class="store-settings" data-testid="store-settings" aria-label="Настройка магазина">
    <header class="store-settings-header">
      <div>
        <h3>Привязка магазина к кандидату выпуска</h3>
        <p class="store-settings-subtitle">
          Административный контур: выбирает каталог, валюту, склад, доставку и оплату для нового выпуска.
          Покупательская витрина работает отдельно и не показывает элементы CRM.
        </p>
      </div>
      <span v-if="readOnly" class="store-badge store-badge--readonly">Только чтение</span>
    </header>

    <div
      v-if="isForbidden"
      class="store-alert store-alert--forbidden"
      role="alert"
      data-testid="store-settings-forbidden"
    >
      <strong>Доступ к настройкам магазина запрещён (403)</strong>
      <p>{{ errorMessage || 'Недостаточно прав для просмотра или изменения привязки магазина.' }}</p>
    </div>

    <div
      v-if="readOnly && !isForbidden"
      class="store-banner"
      role="status"
      data-testid="store-settings-readonly"
    >
      Активный выпуск доступен только для чтения; для смены магазина подготовьте новый выпуск.
    </div>

    <div
      v-if="disconnected && !isForbidden"
      class="store-banner"
      role="status"
      data-testid="store-settings-disconnected"
    >
      {{ errorMessage || 'Сервис сайтов не подключён: серверная проверка недоступна.' }}
    </div>

    <template v-if="!isForbidden">
      <div class="store-grid">
        <div class="field">
          <label for="store-name">Название магазина</label>
          <input
            id="store-name"
            v-model="storeName"
            :disabled="controlsDisabled"
            :aria-invalid="Boolean(submittedOnce && fieldErrors.storeName) ? 'true' : undefined"
            type="text"
            placeholder="Например, Основной интернет-магазин"
          >
          <p v-if="submittedOnce && fieldErrors.storeName" class="field-error">{{ fieldErrors.storeName }}</p>
        </div>

        <div class="field">
          <label for="store-currency">Валюта витрины</label>
          <select id="store-currency" v-model="currency" :disabled="controlsDisabled">
            <option v-for="code in SUPPORTED_STORE_CURRENCIES" :key="code" :value="code">{{ code }}</option>
          </select>
          <p v-if="submittedOnce && fieldErrors.currency" class="field-error">{{ fieldErrors.currency }}</p>
        </div>

        <div class="field">
          <label for="store-id">Магазин (storeId)</label>
          <select
            v-if="stores.length > 0"
            id="store-id"
            :value="storeId"
            :disabled="controlsDisabled"
            :aria-invalid="Boolean(submittedOnce && fieldErrors.storeId) ? 'true' : undefined"
            @change="onStoreSelectChange(($event.target as HTMLSelectElement).value)"
          >
            <option value="">Выберите магазин</option>
            <option v-for="opt in stores" :key="opt.id" :value="opt.id">{{ opt.name }}</option>
          </select>
          <input
            v-else
            id="store-id"
            v-model="storeId"
            :disabled="controlsDisabled"
            :aria-invalid="Boolean(submittedOnce && fieldErrors.storeId) ? 'true' : undefined"
            type="text"
            placeholder="UUID магазина"
          >
          <p v-if="submittedOnce && fieldErrors.storeId" class="field-error" data-testid="error-store-id">
            {{ fieldErrors.storeId }}
          </p>
        </div>

        <div class="field">
          <label for="store-site-id">Привязка к сайту</label>
          <select
            v-if="sites.length > 0"
            id="store-site-id"
            v-model="selectedSiteId"
            :disabled="controlsDisabled"
          >
            <option value="">Не выбран</option>
            <option v-for="opt in sites" :key="opt.id" :value="opt.id">{{ opt.name }}</option>
          </select>
          <input
            v-else
            id="store-site-id"
            v-model="selectedSiteId"
            :disabled="controlsDisabled"
            :aria-invalid="Boolean(submittedOnce && fieldErrors.siteId) ? 'true' : undefined"
            type="text"
            placeholder="UUID сайта"
          >
          <p v-if="submittedOnce && fieldErrors.siteId" class="field-error">{{ fieldErrors.siteId }}</p>
        </div>

        <div class="field">
          <label for="store-catalog-id">Каталог товаров</label>
          <select
            v-if="catalogs.length > 0"
            id="store-catalog-id"
            v-model="catalogId"
            :disabled="controlsDisabled"
          >
            <option value="">Не выбран</option>
            <option v-for="opt in catalogs" :key="opt.id" :value="opt.id">{{ opt.name }}</option>
          </select>
          <input
            v-else
            id="store-catalog-id"
            v-model="catalogId"
            :disabled="controlsDisabled"
            :aria-invalid="Boolean(submittedOnce && fieldErrors.catalogId) ? 'true' : undefined"
            type="text"
            placeholder="UUID каталога"
          >
          <p v-if="submittedOnce && fieldErrors.catalogId" class="field-error">{{ fieldErrors.catalogId }}</p>
        </div>

        <div class="field">
          <label for="price-channel-id">Канал цен (priceChannelId)</label>
          <select
            v-if="priceChannels.length > 0"
            id="price-channel-id"
            v-model="priceChannelId"
            :disabled="controlsDisabled"
            :aria-invalid="Boolean(submittedOnce && fieldErrors.priceChannelId) ? 'true' : undefined"
          >
            <option value="">Выберите канал цен</option>
            <option v-for="opt in priceChannels" :key="opt.id" :value="opt.id">{{ opt.name }}</option>
          </select>
          <input
            v-else
            id="price-channel-id"
            v-model="priceChannelId"
            :disabled="controlsDisabled"
            :aria-invalid="Boolean(submittedOnce && fieldErrors.priceChannelId) ? 'true' : undefined"
            type="text"
            placeholder="UUID канала цен"
          >
          <p v-if="submittedOnce && fieldErrors.priceChannelId" class="field-error" data-testid="error-price-channel-id">
            {{ fieldErrors.priceChannelId }}
          </p>
        </div>

        <div class="field">
          <label for="fulfillment-ref">Склад (fulfillmentRef)</label>
          <input
            id="fulfillment-ref"
            v-model="fulfillmentRef"
            :disabled="controlsDisabled"
            :aria-invalid="Boolean(submittedOnce && fieldErrors.fulfillmentRef) ? 'true' : undefined"
            type="text"
            placeholder="wh-mow-1"
          >
          <p v-if="submittedOnce && fieldErrors.fulfillmentRef" class="field-error" data-testid="error-fulfillment-ref">
            {{ fieldErrors.fulfillmentRef }}
          </p>
        </div>

        <div class="field">
          <label for="regions">Регионы (через запятую)</label>
          <input
            id="regions"
            v-model="regionsText"
            :disabled="controlsDisabled"
            type="text"
            placeholder="RU-MOW, RU-SPE"
          >
        </div>
      </div>

      <fieldset class="store-group">
        <legend>Типы плательщика</legend>
        <div class="store-options-row">
          <label class="checkbox">
            <input
              type="checkbox"
              :checked="payerTypes.includes('individual')"
              :disabled="controlsDisabled"
              data-testid="payer-individual"
              @change="togglePayerType('individual')"
            >
            Физлицо
          </label>
          <label class="checkbox">
            <input
              type="checkbox"
              :checked="payerTypes.includes('company')"
              :disabled="controlsDisabled"
              data-testid="payer-company"
              @change="togglePayerType('company')"
            >
            Юрлицо
          </label>
        </div>
        <p v-if="submittedOnce && fieldErrors.payerTypes" class="field-error">{{ fieldErrors.payerTypes }}</p>
      </fieldset>

      <fieldset class="store-group" data-testid="delivery-methods-group">
        <legend>Способы доставки</legend>
        <div class="store-method-list">
          <label
            v-for="method in DELIVERY_METHOD_OPTIONS"
            :key="method.code"
            class="store-method-item"
            :class="{ 'is-disabled': !method.available }"
            :data-delivery-method="method.code"
          >
            <input
              type="checkbox"
              :checked="method.available && selectedDeliveryMethods.includes(method.code)"
              :disabled="controlsDisabled || !method.available"
              @change="toggleDeliveryMethod(method.code)"
            >
            <span class="store-method-body">
              <span class="store-method-title">
                {{ method.label }}
                <span v-if="!method.available" class="store-badge store-badge--disabled">Отключено</span>
              </span>
              <small>{{ method.available ? method.description : method.disabledReason }}</small>
            </span>
          </label>
        </div>
        <p v-if="submittedOnce && fieldErrors.deliveryMethods" class="field-error">{{ fieldErrors.deliveryMethods }}</p>
      </fieldset>

      <fieldset class="store-group" data-testid="payment-methods-group">
        <legend>Способы оплаты</legend>
        <label class="checkbox store-test-toggle">
          <input
            v-model="testPaymentEnabled"
            :disabled="controlsDisabled"
            type="checkbox"
            data-testid="test-payment-toggle"
          >
          Разрешить тестовый способ оплаты (без реального списания)
        </label>
        <div class="store-method-list">
          <label
            v-for="method in PAYMENT_METHOD_OPTIONS"
            :key="method.code"
            class="store-method-item"
            :class="{
              'is-disabled': !method.available || (method.code === 'test_card' && !testPaymentEnabled),
            }"
            :data-payment-method="method.code"
          >
            <input
              type="checkbox"
              :checked="method.available && selectedPaymentMethods.includes(method.code)"
              :disabled="controlsDisabled || !method.available || (method.code === 'test_card' && !testPaymentEnabled)"
              @change="togglePaymentMethod(method.code)"
            >
            <span class="store-method-body">
              <span class="store-method-title">
                {{ method.label }}
                <span v-if="!method.available" class="store-badge store-badge--disabled">Отключено</span>
                <span v-else-if="method.requiresCompanyPayer" class="store-badge">Только юрлица</span>
              </span>
              <small>
                {{
                  !method.available
                    ? method.disabledReason
                    : method.code === 'test_card' && !testPaymentEnabled
                      ? 'Включите тестовый режим оплаты выше, чтобы разрешить тестовую карту.'
                      : method.description
                }}
              </small>
            </span>
          </label>
        </div>
      </fieldset>

      <label class="checkbox">
        <input v-model="showOutOfStock" :disabled="controlsDisabled" type="checkbox" data-testid="show-out-of-stock">
        Показывать отсутствующие товары на витрине (кнопка «В корзину» остаётся недоступной)
      </label>

      <ul
        v-if="compatibilityWarnings.length > 0"
        class="store-warnings"
        role="status"
        data-testid="store-compatibility-warnings"
      >
        <li v-for="(warning, idx) in compatibilityWarnings" :key="idx">{{ warning }}</li>
      </ul>

      <div v-if="!readOnly" class="store-actions">
        <button
          type="button"
          class="store-btn store-btn--primary"
          :disabled="controlsDisabled || !isValid"
          data-testid="store-save-draft-btn"
          @click="saveDraft"
        >
          Сохранить привязку в кандидат выпуска
        </button>
        <button
          type="button"
          class="store-btn"
          :disabled="!canVerifyRemote"
          data-testid="store-verify-btn"
          @click="verifyBindingInRelease"
        >
          {{ verifying ? 'Проверка…' : 'Проверить привязку в выпуске' }}
        </button>
        <button
          v-if="failedVerify"
          type="button"
          class="store-btn"
          :disabled="controlsDisabled"
          data-testid="store-settings-retry"
          @click="verifyBindingInRelease"
        >
          Повторить проверку
        </button>
      </div>

      <p v-if="verificationDigest" class="store-meta" data-testid="store-verification-digest">
        Digest манифеста проверки: <code>{{ verificationDigest }}</code>
      </p>
      <p v-if="statusMessage" role="status" class="store-status" data-testid="store-settings-status">
        {{ statusMessage }}
      </p>
      <p v-if="errorMessage && !disconnected" role="alert" class="store-alert" data-testid="store-settings-error">
        {{ errorMessage }}
      </p>
    </template>
  </section>
</template>

<style scoped>
.store-settings {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-md, 8px);
  padding: 0.85rem;
  background: var(--color-surface, #ffffff);
  color: var(--color-text, #1f2328);
}

.store-settings-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-start;
  gap: 0.5rem;
}

.store-settings-header h3 {
  margin: 0;
  font-size: var(--text-base, 1rem);
}

.store-settings-subtitle {
  margin: 0.2rem 0 0;
  font-size: var(--text-sm, 0.875rem);
  color: var(--color-text-muted, #57606a);
}

.store-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: 0.65rem;
}

.field {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
}

.field label {
  font-size: var(--text-sm, 0.875rem);
  font-weight: 500;
}

.field input,
.field select {
  min-height: 36px;
  padding: 0.35rem 0.55rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-surface, #ffffff);
  color: inherit;
}

.store-group {
  margin: 0;
  padding: 0.6rem 0.75rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.store-group legend {
  font-size: var(--text-sm, 0.875rem);
  font-weight: 600;
  padding: 0 0.25rem;
}

.store-options-row {
  display: flex;
  flex-wrap: wrap;
  gap: 1rem;
}

.store-method-list {
  display: flex;
  flex-direction: column;
  gap: 0.45rem;
}

.store-method-item {
  display: flex;
  align-items: flex-start;
  gap: 0.5rem;
  padding: 0.4rem 0.5rem;
  border: 1px solid var(--color-border, #e1e4e8);
  border-radius: var(--radius-sm, 6px);
}

.store-method-item.is-disabled {
  background: var(--color-surface-muted, #f6f8fa);
  opacity: 0.8;
}

.store-method-body {
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
}

.store-method-title {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.4rem;
  font-size: var(--text-sm, 0.875rem);
  font-weight: 500;
}

.store-method-body small {
  color: var(--color-text-muted, #57606a);
}

.store-badge {
  display: inline-block;
  font-size: 0.75rem;
  padding: 0.1rem 0.4rem;
  border-radius: 999px;
  border: 1px solid var(--color-border, #d0d7de);
  background: var(--color-surface-muted, #f6f8fa);
}

.store-badge--disabled {
  color: #9a6700;
  border-color: #d4a72c;
  background: #fff8c5;
}

.store-badge--readonly {
  color: #0969da;
  border-color: #54aeff;
  background: #ddf4ff;
}

.checkbox {
  display: inline-flex;
  align-items: center;
  gap: 0.45rem;
  font-size: var(--text-sm, 0.875rem);
}

.store-warnings {
  margin: 0;
  padding: 0.55rem 0.75rem 0.55rem 1.5rem;
  border: 1px solid #d4a72c;
  border-radius: var(--radius-sm, 6px);
  background: #fff8c5;
  color: #5c4300;
  font-size: var(--text-sm, 0.875rem);
}

.store-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.store-btn {
  min-height: 36px;
  padding: 0.4rem 0.8rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-surface, #ffffff);
  color: inherit;
  cursor: pointer;
}

.store-btn--primary {
  background: var(--color-accent, #0969da);
  border-color: var(--color-accent, #0969da);
  color: #ffffff;
}

.store-btn:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.field-error,
.store-alert {
  margin: 0;
  color: #cf222e;
  font-size: var(--text-sm, 0.875rem);
}

.store-alert--forbidden {
  padding: 0.65rem 0.75rem;
  border: 1px solid #ff8182;
  border-radius: var(--radius-sm, 6px);
  background: #ffebe9;
}

.store-banner {
  padding: 0.55rem 0.75rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-surface-muted, #f6f8fa);
  font-size: var(--text-sm, 0.875rem);
}

.store-status {
  margin: 0;
  color: #1a7f37;
  font-size: var(--text-sm, 0.875rem);
}

.store-meta {
  margin: 0;
  font-size: var(--text-sm, 0.875rem);
  color: var(--color-text-muted, #57606a);
}
</style>
