<script setup lang="ts">
import { computed, ref } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxFlex, FxInput, FxSelect, FxTag, FxText } from '~/components/ui/controls'

export interface CatalogVariant {
  id: string
  sku: string
  status: string
  unit: string
  price_minor?: string | number
  currency?: string
}

export interface CatalogProduct {
  id: string
  handle: string
  name: string
  description?: string | null
  status?: string
  product_kind?: 'physical' | 'digital' | 'service'
  category_path?: string[]
  variants: CatalogVariant[]
}

export interface PriceListOption {
  id: string
  code: string
  name: string
  currency: string
}

const props = withDefaults(defineProps<{
  products: CatalogProduct[]
  priceLists?: PriceListOption[]
  selectedPriceListId?: string
  canManageCatalog?: boolean
  canViewPrice?: boolean
  busy?: boolean
  error?: string | null
}>(), {
  priceLists: () => [],
  selectedPriceListId: '',
  canManageCatalog: false,
  canViewPrice: true,
  busy: false,
  error: null,
})

const emit = defineEmits<{
  selectPriceList: [priceListId: string]
  selectVariant: [payload: { product: CatalogProduct; variant: CatalogVariant; quantity: number }]
  createProduct: [payload: { handle: string; name: string; product_kind: 'physical' | 'digital' | 'service'; sku?: string }]
}>()

const search = ref('')
const kindFilter = ref<'all' | 'physical' | 'digital' | 'service'>('all')
const showCreateForm = ref(false)
const newHandle = ref('')
const newName = ref('')
const newKind = ref<'physical' | 'digital' | 'service'>('physical')
const newSku = ref('')
const quantityInput = ref<Record<string, string>>({})
const quantityError = ref<string | null>(null)

const filteredProducts = computed(() => {
  const q = search.value.trim().toLowerCase()
  return props.products.filter((p) => {
    if (kindFilter.value !== 'all' && (p.product_kind ?? 'physical') !== kindFilter.value) {
      return false
    }
    if (!q) return true
    return p.name.toLowerCase().includes(q)
      || p.handle.toLowerCase().includes(q)
      || p.variants.some((v) => v.sku.toLowerCase().includes(q))
  })
})

function addVariant(product: CatalogProduct, variant: CatalogVariant): void {
  const raw = (quantityInput.value[variant.id] ?? '1').trim()
  if (!/^[1-9]\d*$/.test(raw)) {
    quantityError.value = 'Количество должно быть целым положительным числом'
    return
  }
  quantityError.value = null
  emit('selectVariant', { product, variant, quantity: Number.parseInt(raw, 10) })
}

function submitProduct(): void {
  const handle = newHandle.value.trim().toLowerCase()
  const name = newName.value.trim()
  if (!handle || !name) return
  emit('createProduct', {
    handle,
    name,
    product_kind: newKind.value,
    sku: newSku.value.trim() || undefined,
  })
  newHandle.value = ''
  newName.value = ''
  newSku.value = ''
  showCreateForm.value = false
}
</script>

<template>
  <FxSurface class="commerce-catalog" data-testid="commerce-catalog-screen">
    <FxFlex justify="space-between" align="center" gap="12px" class="commerce-catalog__header">
      <FxText as="h2" weight="semibold">Каталог товаров и услуг</FxText>
      <FxFlex gap="8px" align="center">
        <FxInput v-model="search" placeholder="Поиск по названию или SKU" data-testid="catalog-search" />
        <FxSelect
          v-model="kindFilter"
          :options="[
            { value: 'all', label: 'Все типы' },
            { value: 'physical', label: 'Товары' },
            { value: 'service', label: 'Услуги' },
            { value: 'digital', label: 'Цифровые' },
          ]"
        />
        <FxSelect
          v-if="priceLists.length > 0"
          :model-value="selectedPriceListId"
          :options="priceLists.map((pl) => ({ value: pl.id, label: `${pl.name} (${pl.currency})` }))"
          @update:model-value="(val: string) => emit('selectPriceList', val)"
        />
        <FxButton v-if="canManageCatalog" size="sm" @click="showCreateForm = !showCreateForm">
          {{ showCreateForm ? 'Скрыть форму' : 'Новый товар / услуга' }}
        </FxButton>
      </FxFlex>
    </FxFlex>

    <FxAlert v-if="error" tone="danger">{{ error }}</FxAlert>
    <FxAlert v-if="quantityError" tone="warning" data-testid="catalog-quantity-error">{{ quantityError }}</FxAlert>

    <form v-if="showCreateForm && canManageCatalog" class="commerce-catalog__create" @submit.prevent="submitProduct">
      <FxFlex gap="8px" align="center">
        <FxInput v-model="newHandle" placeholder="handle (a-z0-9-)" required />
        <FxInput v-model="newName" placeholder="Название" required />
        <FxSelect
          v-model="newKind"
          :options="[
            { value: 'physical', label: 'Товар' },
            { value: 'service', label: 'Услуга' },
            { value: 'digital', label: 'Цифровой' },
          ]"
        />
        <FxInput v-model="newSku" placeholder="SKU (опционально)" />
        <FxButton type="submit" size="sm" :disabled="busy">Создать</FxButton>
      </FxFlex>
    </form>

    <div v-if="filteredProducts.length === 0" class="commerce-catalog__empty">
      <FxText muted>Позиции каталога не найдены.</FxText>
    </div>

    <ul v-else class="commerce-catalog__list">
      <li v-for="product in filteredProducts" :key="product.id" class="commerce-catalog__item">
        <FxFlex justify="space-between" align="center">
          <div>
            <FxText weight="semibold">{{ product.name }}</FxText>
            <FxTag size="sm">{{ product.product_kind ?? 'physical' }}</FxTag>
          </div>
          <FxText muted size="sm">{{ product.handle }}</FxText>
        </FxFlex>
        <div v-for="variant in product.variants" :key="variant.id" class="commerce-catalog__variant">
          <FxFlex justify="space-between" align="center" gap="8px">
            <FxText size="sm">SKU: {{ variant.sku }} · {{ variant.unit }}</FxText>
            <FxText v-if="canViewPrice && variant.price_minor !== undefined" size="sm" weight="medium">
              {{ variant.price_minor }} {{ variant.currency ?? '' }}
            </FxText>
            <FxFlex gap="6px" align="center">
              <FxInput
                :model-value="quantityInput[variant.id] ?? '1'"
                type="text"
                inputmode="numeric"
                style="width: 72px"
                @update:model-value="(val: string) => { quantityInput[variant.id] = val }"
              />
              <FxButton size="sm" :disabled="busy" @click="addVariant(product, variant)">
                В предложение
              </FxButton>
            </FxFlex>
          </FxFlex>
        </div>
      </li>
    </ul>
  </FxSurface>
</template>
