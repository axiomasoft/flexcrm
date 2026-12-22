<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useSessionStore } from '~/stores/session.store'
import {
  formatCatalogMinor,
  normalizeCurrencyCode,
  sanitizeCatalogImageUrl,
} from '~/features/commerce/catalogMoney'
import {
  extractHttpStatus,
  isAbortError,
} from '~/features/sites/sitesRequest'

export interface PublicCatalogVariant {
  code: string
  title: string
  priceMinor: number | string
  inStock?: boolean
  availableQty: number
}

export interface PublicCatalogProduct {
  code: string
  title: string
  category: string
  description?: string
  imageUrl?: string | null
  currency: string
  priceMinor: number | string
  inStock: boolean
  availableQty: number
  isDigital?: boolean
  visible?: boolean
  attributes?: Record<string, string | number | boolean>
  variants?: PublicCatalogVariant[]
}

export type CatalogSortOrder = 'title_asc' | 'price_asc' | 'price_desc'

const props = withDefaults(defineProps<{
  products?: PublicCatalogProduct[]
  categories?: string[]
  currency?: string
  showOutOfStock?: boolean
  directProductCode?: string
  autoLoad?: boolean
  siteId?: string
}>(), {
  products: () => [],
  categories: () => [],
  currency: 'RUB',
  showOutOfStock: true,
  directProductCode: '',
  autoLoad: false,
  siteId: '',
})

const emit = defineEmits<{
  (e: 'add-to-cart', productCode: string): void
  (e: 'select-product', productCode: string): void
  (e: 'forbidden'): void
}>()

const session = useSessionStore()

const selectedCategory = ref('')
const searchQuery = ref('')
const onlyInStock = ref(false)
const sortOrder = ref<CatalogSortOrder>('title_asc')
const filtersOpen = ref(false)
const selectedVariantByProduct = ref<Record<string, string>>({})
const activeProductCode = ref(props.directProductCode || '')

const loadedProducts = ref<PublicCatalogProduct[] | null>(null)
const loadedCategories = ref<string[] | null>(null)
const loading = ref(false)
const forbidden = ref(false)
const errorMessage = ref('')
const notFoundMessage = ref('')

let scopeGeneration = 0
let activeAbort: AbortController | null = null

const scopeKey = computed(() => JSON.stringify(session.queryScope))

function clampQty(qty: number): number {
  if (!Number.isFinite(qty) || qty <= 0) return 0
  return Math.floor(qty)
}

function toBigIntMinor(value: number | string): bigint {
  if (typeof value === 'number') {
    if (!Number.isSafeInteger(value)) return 0n
    return BigInt(value)
  }
  const trimmed = value.trim()
  return /^-?\d+$/.test(trimmed) ? BigInt(trimmed) : 0n
}

function resolveProductCurrency(product: PublicCatalogProduct): string {
  return normalizeCurrencyCode(product.currency, props.currency)
}

function isProductAvailable(product: PublicCatalogProduct): boolean {
  if (product.isDigital) return true
  const qty = clampQty(product.availableQty)
  return product.inStock && qty > 0
}

function isVariantAvailable(product: PublicCatalogProduct, variant: PublicCatalogVariant): boolean {
  if (product.isDigital) return true
  const qty = clampQty(variant.availableQty)
  return (variant.inStock ?? true) && qty > 0
}

function isProductPubliclyVisible(product: PublicCatalogProduct): boolean {
  if (product.visible === false) return false
  if (!props.showOutOfStock && !isProductAvailable(product)) {
    const hasInStockVariant = (product.variants ?? []).some((v) => isVariantAvailable(product, v))
    if (!hasInStockVariant) return false
  }
  return true
}

const rawProducts = computed<PublicCatalogProduct[]>(() =>
  loadedProducts.value ?? props.products,
)

const publiclyVisibleProducts = computed<PublicCatalogProduct[]>(() =>
  rawProducts.value.filter(isProductPubliclyVisible),
)

const visibleCategories = computed<string[]>(() => {
  const fromProducts = new Set(publiclyVisibleProducts.value.map((p) => p.category).filter(Boolean))
  const source = loadedCategories.value ?? props.categories
  if (source.length > 0) {
    const allowed = source.filter((cat) => fromProducts.has(cat))
    if (allowed.length > 0) return allowed
  }
  return Array.from(fromProducts).sort((a, b) => a.localeCompare(b, 'ru'))
})

const filteredProducts = computed<PublicCatalogProduct[]>(() => {
  const q = searchQuery.value.trim().toLowerCase()
  const cat = selectedCategory.value.trim().toLowerCase()
  const list = publiclyVisibleProducts.value.filter((item) => {
    if (cat && item.category.toLowerCase() !== cat) return false
    if (onlyInStock.value && !effectiveAvailability(item).inStock) return false
    if (q && !item.title.toLowerCase().includes(q) && !item.code.toLowerCase().includes(q)) {
      return false
    }
    return true
  })
  return [...list].sort((a, b) => {
    if (sortOrder.value === 'price_asc' || sortOrder.value === 'price_desc') {
      const pa = toBigIntMinor(effectiveAvailability(a).priceMinor)
      const pb = toBigIntMinor(effectiveAvailability(b).priceMinor)
      if (pa === pb) return a.title.localeCompare(b.title, 'ru')
      return sortOrder.value === 'price_asc' ? (pa < pb ? -1 : 1) : (pa > pb ? -1 : 1)
    }
    return a.title.localeCompare(b.title, 'ru')
  })
})

const activeProduct = computed<PublicCatalogProduct | null>(() => {
  const code = activeProductCode.value.trim()
  if (!code) return null
  return publiclyVisibleProducts.value.find((p) => p.code === code) ?? null
})

const directLinkNotFound = computed(() =>
  activeProductCode.value.trim().length > 0 && activeProduct.value === null && !loading.value,
)

function getSelectedVariant(product: PublicCatalogProduct): PublicCatalogVariant | null {
  const variants = product.variants ?? []
  if (variants.length === 0) return null
  const chosenCode = selectedVariantByProduct.value[product.code]
  return variants.find((v) => v.code === chosenCode) ?? variants[0] ?? null
}

function selectVariant(productCode: string, variantCode: string) {
  selectedVariantByProduct.value = {
    ...selectedVariantByProduct.value,
    [productCode]: variantCode,
  }
}

function effectiveAvailability(product: PublicCatalogProduct): {
  code: string
  priceMinor: number | string
  availableQty: number
  inStock: boolean
  currency: string
} {
  const variant = getSelectedVariant(product)
  const currency = resolveProductCurrency(product)
  if (variant) {
    const qty = clampQty(variant.availableQty)
    const inStock = isVariantAvailable(product, variant)
    return {
      code: variant.code,
      priceMinor: variant.priceMinor,
      availableQty: qty,
      inStock,
      currency,
    }
  }
  const qty = clampQty(product.availableQty)
  return {
    code: product.code,
    priceMinor: product.priceMinor,
    availableQty: qty,
    inStock: isProductAvailable(product),
    currency,
  }
}

function formatPrice(value: number | string, currency: string): string {
  return formatCatalogMinor(value, currency, props.currency)
}

function safeImage(url?: string | null): string | null {
  return sanitizeCatalogImageUrl(url)
}

function addToCart(product: PublicCatalogProduct) {
  const eff = effectiveAvailability(product)
  if (!eff.inStock) return
  emit('add-to-cart', eff.code)
}

function openProduct(code: string) {
  activeProductCode.value = code
  notFoundMessage.value = ''
  emit('select-product', code)
}

function resetFilters() {
  selectedCategory.value = ''
  searchQuery.value = ''
  onlyInStock.value = false
  sortOrder.value = 'title_asc'
}

function resetForScopeChange() {
  scopeGeneration += 1
  activeAbort?.abort()
  activeAbort = null
  selectedCategory.value = ''
  searchQuery.value = ''
  onlyInStock.value = false
  sortOrder.value = 'title_asc'
  filtersOpen.value = false
  selectedVariantByProduct.value = {}
  activeProductCode.value = props.directProductCode || ''
  loadedProducts.value = null
  loadedCategories.value = null
  loading.value = false
  forbidden.value = false
  errorMessage.value = ''
  notFoundMessage.value = ''
}

async function loadCatalog() {
  activeAbort?.abort()
  activeAbort = new AbortController()
  const signal = activeAbort.signal
  const gen = scopeGeneration

  loading.value = true
  errorMessage.value = ''
  notFoundMessage.value = ''

  const params = new URLSearchParams()
  if (props.siteId.trim()) params.set('siteId', props.siteId.trim())
  if (selectedCategory.value.trim()) params.set('category', selectedCategory.value.trim())
  if (searchQuery.value.trim()) params.set('q', searchQuery.value.trim())
  const qs = params.toString()
  const url = `/api/v1/public/store/catalog${qs ? `?${qs}` : ''}`

  try {
    const res = await fetch(url, {
      method: 'GET',
      headers: { Accept: 'application/json' },
      cache: 'no-store',
      signal,
    })
    if (gen !== scopeGeneration) return
    if (res.status === 403) {
      forbidden.value = true
      loadedProducts.value = []
      loadedCategories.value = []
      errorMessage.value = 'Доступ к витрине закрыт (403).'
      emit('forbidden')
      return
    }
    if (res.status === 404) {
      loadedProducts.value = []
      loadedCategories.value = []
      notFoundMessage.value = 'Активная витрина для этого адреса не найдена.'
      return
    }
    if (!res.ok) {
      errorMessage.value = res.status === 409
        ? 'Витрина обновилась (409). Повторите загрузку — выбранные фильтры сохранены.'
        : res.status === 422
          ? 'Некорректные параметры фильтра (422). Проверьте запрос и повторите.'
          : 'Не удалось загрузить каталог товаров. Выбранные фильтры сохранены.'
      return
    }
    const data = (await res.json()) as {
      items?: PublicCatalogProduct[]
      categories?: string[]
    }
    if (gen !== scopeGeneration) return
    loadedProducts.value = Array.isArray(data.items) ? data.items : []
    loadedCategories.value = Array.isArray(data.categories) ? data.categories : []
  } catch (err) {
    if (gen !== scopeGeneration || isAbortError(err, signal)) return
    const status = extractHttpStatus(err)
    if (status === 403) {
      forbidden.value = true
      loadedProducts.value = []
      errorMessage.value = 'Доступ к витрине закрыт (403).'
      emit('forbidden')
      return
    }
    errorMessage.value = 'Ошибка сети при загрузке витрины. Выбранные фильтры сохранены.'
  } finally {
    if (gen === scopeGeneration) loading.value = false
  }
}

watch(() => props.directProductCode, (next) => {
  activeProductCode.value = next || ''
})

watch(scopeKey, () => {
  resetForScopeChange()
})

if (props.autoLoad) {
  void loadCatalog()
}

onBeforeUnmount(() => {
  activeAbort?.abort()
})
</script>

<template>
  <section
    class="catalog-block"
    data-testid="catalog-block"
    data-endpoint="/api/v1/public/store/catalog"
    aria-label="Витрина товаров"
  >
    <div
      v-if="forbidden"
      class="catalog-alert catalog-alert--forbidden"
      role="alert"
      data-testid="catalog-forbidden"
    >
      <strong>Витрина недоступна (403)</strong>
      <p>{{ errorMessage || 'Доступ к каталогу ограничен.' }}</p>
    </div>

    <template v-else>
      <div class="catalog-toolbar">
        <button
          type="button"
          class="catalog-filters-toggle"
          :aria-expanded="filtersOpen ? 'true' : 'false'"
          data-testid="catalog-filters-toggle"
          @click="filtersOpen = !filtersOpen"
        >
          {{ filtersOpen ? 'Скрыть фильтры' : 'Фильтры' }}
        </button>

        <div class="catalog-filters" :class="{ 'is-open': filtersOpen }" data-testid="catalog-filters">
          <input
            v-model="searchQuery"
            type="search"
            class="catalog-search"
            aria-label="Поиск по товарам"
            placeholder="Поиск по названию или коду"
            data-testid="catalog-search"
          >
          <select
            v-model="sortOrder"
            aria-label="Сортировка товаров"
            class="catalog-sort"
            data-testid="catalog-sort"
          >
            <option value="title_asc">По названию</option>
            <option value="price_asc">Сначала дешевле</option>
            <option value="price_desc">Сначала дороже</option>
          </select>
          <label class="catalog-instock-toggle">
            <input v-model="onlyInStock" type="checkbox" data-testid="catalog-only-instock">
            Только в наличии
          </label>
          <button
            v-if="selectedCategory || searchQuery || onlyInStock || sortOrder !== 'title_asc'"
            type="button"
            class="catalog-reset-btn"
            data-testid="catalog-reset-filters"
            @click="resetFilters"
          >
            Сбросить
          </button>
        </div>
      </div>

      <div v-if="visibleCategories.length > 0" class="catalog-categories" role="group" aria-label="Категории товаров">
        <button
          type="button"
          :class="{ 'is-active': selectedCategory === '' }"
          @click="selectedCategory = ''"
        >
          Все
        </button>
        <button
          v-for="cat in visibleCategories"
          :key="cat"
          type="button"
          :class="{ 'is-active': selectedCategory === cat }"
          @click="selectedCategory = cat"
        >
          {{ cat }}
        </button>
      </div>

      <div v-if="errorMessage" class="catalog-alert" role="alert" data-testid="catalog-error">
        <span>{{ errorMessage }}</span>
        <button type="button" class="catalog-retry-btn" data-testid="catalog-retry" @click="loadCatalog">
          Повторить
        </button>
      </div>

      <p v-if="loading" class="catalog-status" role="status">Загрузка товаров…</p>

      <div
        v-if="directLinkNotFound || notFoundMessage"
        class="catalog-empty"
        role="status"
        data-testid="catalog-not-found"
      >
        {{ notFoundMessage || 'Товар не найден или скрыт в активной витрине.' }}
        <button v-if="activeProductCode" type="button" @click="activeProductCode = ''">
          Вернуться к каталогу
        </button>
      </div>

      <article
        v-else-if="activeProduct"
        class="catalog-detail"
        data-testid="catalog-detail"
      >
        <button type="button" class="catalog-back-btn" @click="activeProductCode = ''">
          ← К списку товаров
        </button>
        <div class="catalog-detail-layout">
          <img
            v-if="safeImage(activeProduct.imageUrl)"
            :src="safeImage(activeProduct.imageUrl)!"
            :alt="activeProduct.title"
            class="catalog-detail-image"
          >
          <div class="catalog-detail-body">
            <p class="catalog-category-label">{{ activeProduct.category }}</p>
            <h3>{{ activeProduct.title }}</h3>
            <p v-if="activeProduct.description">{{ activeProduct.description }}</p>

            <div class="catalog-price-row">
              <strong class="catalog-price" data-testid="catalog-detail-price">
                {{ formatPrice(effectiveAvailability(activeProduct).priceMinor, effectiveAvailability(activeProduct).currency) }}
              </strong>
              <select
                v-if="activeProduct.variants && activeProduct.variants.length > 0"
                :value="getSelectedVariant(activeProduct)?.code"
                aria-label="Вариант товара"
                class="catalog-variant-select"
                data-testid="catalog-detail-variant"
                @change="selectVariant(activeProduct.code, ($event.target as HTMLSelectElement).value)"
              >
                <option
                  v-for="variant in activeProduct.variants"
                  :key="variant.code"
                  :value="variant.code"
                >
                  {{ variant.title }}
                </option>
              </select>
            </div>

            <p class="catalog-stock" data-testid="catalog-detail-stock">
              <template v-if="activeProduct.isDigital">Цифровой товар — в наличии</template>
              <template v-else-if="effectiveAvailability(activeProduct).inStock">
                В наличии: {{ effectiveAvailability(activeProduct).availableQty }} шт.
              </template>
              <template v-else>Нет в наличии</template>
            </p>

            <dl v-if="activeProduct.attributes && Object.keys(activeProduct.attributes).length > 0" class="catalog-attrs">
              <template v-for="(val, key) in activeProduct.attributes" :key="key">
                <dt>{{ key }}</dt>
                <dd>{{ val }}</dd>
              </template>
            </dl>

            <button
              type="button"
              class="catalog-cart-btn"
              :disabled="!effectiveAvailability(activeProduct).inStock"
              data-testid="catalog-detail-add-btn"
              @click="addToCart(activeProduct)"
            >
              В корзину
            </button>
          </div>
        </div>
      </article>

      <div v-else-if="!loading && filteredProducts.length === 0" class="catalog-empty" data-testid="catalog-empty">
        Товары по выбранным условиям не найдены.
      </div>

      <div v-else class="catalog-grid">
        <article
          v-for="item in filteredProducts"
          :key="item.code"
          class="catalog-card"
          :data-product-code="item.code"
        >
          <img
            v-if="safeImage(item.imageUrl)"
            :src="safeImage(item.imageUrl)!"
            :alt="item.title"
            class="catalog-card-image"
          >
          <div class="catalog-card-body">
            <h4>
              <button type="button" class="catalog-title-link" @click="openProduct(item.code)">
                {{ item.title }}
              </button>
            </h4>
            <p class="catalog-price" :data-testid="`catalog-price-${item.code}`">
              {{ formatPrice(effectiveAvailability(item).priceMinor, effectiveAvailability(item).currency) }}
            </p>
            <select
              v-if="item.variants && item.variants.length > 0"
              :value="getSelectedVariant(item)?.code"
              :aria-label="`Вариант товара ${item.title}`"
              class="catalog-variant-select"
              :data-testid="`catalog-variant-${item.code}`"
              @change="selectVariant(item.code, ($event.target as HTMLSelectElement).value)"
            >
              <option v-for="variant in item.variants" :key="variant.code" :value="variant.code">
                {{ variant.title }}
              </option>
            </select>
            <p class="catalog-stock" :data-testid="`catalog-stock-${item.code}`">
              <template v-if="item.isDigital">Цифровой товар</template>
              <template v-else-if="effectiveAvailability(item).inStock">
                В наличии: {{ effectiveAvailability(item).availableQty }} шт.
              </template>
              <template v-else>Нет в наличии</template>
            </p>
          </div>
          <button
            type="button"
            class="catalog-cart-btn"
            :disabled="!effectiveAvailability(item).inStock"
            :data-testid="`catalog-add-${item.code}`"
            @click="addToCart(item)"
          >
            В корзину
          </button>
        </article>
      </div>
    </template>
  </section>
</template>

<style scoped>
.catalog-block {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  color: var(--color-text, #1f2328);
}

.catalog-toolbar {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.catalog-filters-toggle {
  display: none;
  min-height: 40px;
  padding: 0.4rem 0.75rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-surface, #ffffff);
  align-self: flex-start;
}

.catalog-filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
}

.catalog-search,
.catalog-sort,
.catalog-variant-select {
  min-height: 36px;
  padding: 0.35rem 0.55rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-surface, #ffffff);
  color: inherit;
}

.catalog-search {
  flex: 1 1 200px;
}

.catalog-instock-toggle {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  font-size: var(--text-sm, 0.875rem);
}

.catalog-reset-btn,
.catalog-back-btn,
.catalog-retry-btn {
  min-height: 36px;
  padding: 0.35rem 0.7rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-surface, #ffffff);
  color: inherit;
  cursor: pointer;
}

.catalog-categories {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
}

.catalog-categories button {
  min-height: 34px;
  padding: 0.3rem 0.65rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: 999px;
  background: var(--color-surface, #ffffff);
  color: inherit;
  cursor: pointer;
}

.catalog-categories button.is-active {
  background: var(--color-accent, #0969da);
  border-color: var(--color-accent, #0969da);
  color: #ffffff;
}

.catalog-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
  gap: 0.75rem;
}

.catalog-card {
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 0.5rem;
  padding: 0.75rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-md, 8px);
  background: var(--color-surface, #ffffff);
}

.catalog-card-image,
.catalog-detail-image {
  width: 100%;
  aspect-ratio: 4 / 3;
  object-fit: cover;
  border-radius: var(--radius-sm, 6px);
}

.catalog-card-body {
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
}

.catalog-card h4,
.catalog-detail h3,
.catalog-price,
.catalog-stock,
.catalog-category-label {
  margin: 0;
}

.catalog-title-link {
  padding: 0;
  border: none;
  background: none;
  color: inherit;
  font: inherit;
  font-weight: 600;
  text-align: left;
  cursor: pointer;
}

.catalog-price {
  font-size: 1.05rem;
  font-weight: 600;
}

.catalog-price-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.6rem;
}

.catalog-stock,
.catalog-category-label {
  font-size: var(--text-sm, 0.875rem);
  color: var(--color-text-muted, #57606a);
}

.catalog-cart-btn {
  min-height: 44px;
  padding: 0.5rem 0.9rem;
  border: 1px solid var(--color-accent, #0969da);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-accent, #0969da);
  color: #ffffff;
  font-weight: 600;
  cursor: pointer;
}

.catalog-cart-btn:disabled {
  background: var(--color-surface-muted, #e5e7eb);
  border-color: var(--color-border, #d0d7de);
  color: var(--color-text-muted, #57606a);
  cursor: not-allowed;
}

.catalog-detail-layout {
  display: grid;
  grid-template-columns: minmax(220px, 1fr) 1.4fr;
  gap: 1rem;
}

.catalog-detail-body {
  display: flex;
  flex-direction: column;
  gap: 0.55rem;
}

.catalog-attrs {
  display: grid;
  grid-template-columns: auto 1fr;
  gap: 0.25rem 0.75rem;
  margin: 0;
  font-size: var(--text-sm, 0.875rem);
}

.catalog-attrs dt {
  color: var(--color-text-muted, #57606a);
}

.catalog-attrs dd {
  margin: 0;
}

.catalog-alert {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  padding: 0.65rem 0.75rem;
  border: 1px solid #ff8182;
  border-radius: var(--radius-sm, 6px);
  background: #ffebe9;
  color: #cf222e;
}

.catalog-empty,
.catalog-status {
  padding: 0.75rem;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-surface-muted, #f6f8fa);
  font-size: var(--text-sm, 0.875rem);
}

@media (max-width: 640px) {
  .catalog-filters-toggle {
    display: inline-flex;
    align-items: center;
  }

  .catalog-filters {
    display: none;
    flex-direction: column;
    align-items: stretch;
  }

  .catalog-filters.is-open {
    display: flex;
  }

  .catalog-detail-layout {
    grid-template-columns: 1fr;
  }

  .catalog-cart-btn {
    width: 100%;
    position: sticky;
    bottom: 0.5rem;
  }
}
</style>
