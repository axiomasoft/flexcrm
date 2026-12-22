<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import FxSearchInput from '~/components/ui/FxSearchInput.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxFlex, FxInput, FxSelect, FxSpin, FxTag, FxText } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'
import {
  formatCatalogMinor,
  formatCatalogMinorForInput,
  isPositiveIntegerString,
  isValidCatalogHandle,
  normalizeCurrencyCode,
  parseCatalogMajorToMinor,
  parseCategoryPathInput,
  sanitizeCatalogImageUrl,
} from './catalogMoney'

export type CatalogProductKind = 'physical' | 'digital' | 'service'

export interface CatalogVariant {
  id: string
  sku: string
  name?: string | null
  status: string
  unit: string
  price_minor?: string | number | null
  currency?: string | null
  available_qty?: number | null
  stock_tracked?: boolean
  version?: number
}

export interface CatalogProduct {
  id: string
  handle: string
  name: string
  description?: string | null
  status?: string
  product_kind?: CatalogProductKind
  category_path?: string[]
  image_url?: string | null
  accounting_mode?: string | null
  version?: number
  variants: CatalogVariant[]
}

export interface PriceListOption {
  id: string
  code: string
  name: string
  currency: string
}

export interface CatalogVariantDraft {
  id?: string
  sku: string
  name?: string
  unit: string
  price_minor?: string
  currency?: string
  status?: string
}

export interface CatalogProductPayload {
  handle: string
  name: string
  description?: string | null
  product_kind: CatalogProductKind
  category_path?: string[]
  sku?: string
  unit?: string
  price_minor?: string
  currency?: string
  variants?: CatalogVariantDraft[]
}

export interface CatalogProductUpdatePayload {
  id: string
  version?: number
  handle: string
  name: string
  description?: string | null
  product_kind: CatalogProductKind
  category_path?: string[]
  variants?: CatalogVariantDraft[]
}

interface VariantFormRow {
  localKey: string
  id?: string
  sku: string
  name: string
  unit: string
  priceInput: string
  currency: string
  status: string
}

interface CategoryNode {
  key: string
  label: string
  path: string[]
  count: number
  children: CategoryNode[]
}

const props = withDefaults(defineProps<{
  products?: CatalogProduct[] | null
  priceLists?: PriceListOption[]
  selectedPriceListId?: string
  canManageCatalog?: boolean
  canViewPrice?: boolean
  canViewStock?: boolean
  canViewAccountingMode?: boolean
  sourceConnected?: boolean
  loading?: boolean
  busy?: boolean
  error?: string | null
  errorStatus?: number | null
  saveError?: string | null
  saveErrorStatus?: number | null
  saveFieldErrors?: Record<string, readonly string[]>
  activeCurrency?: string
}>(), {
  products: undefined,
  priceLists: () => [],
  selectedPriceListId: '',
  canManageCatalog: false,
  canViewPrice: true,
  canViewStock: true,
  canViewAccountingMode: false,
  sourceConnected: undefined,
  loading: false,
  busy: false,
  error: null,
  errorStatus: null,
  saveError: null,
  saveErrorStatus: null,
  saveFieldErrors: () => ({}),
  activeCurrency: 'RUB',
})

const emit = defineEmits<{
  selectPriceList: [priceListId: string]
  selectVariant: [payload: { product: CatalogProduct; variant: CatalogVariant; quantity: number }]
  createProduct: [payload: CatalogProductPayload]
  updateProduct: [payload: CatalogProductUpdatePayload]
  retry: []
  scopeChange: [scopeKey: string]
}>()

const KIND_LABELS: Record<CatalogProductKind, string> = {
  physical: 'Товар',
  service: 'Услуга',
  digital: 'Цифровой',
}

const KIND_OPTIONS = [
  { value: 'all', label: 'Все типы' },
  { value: 'physical', label: 'Товары' },
  { value: 'service', label: 'Услуги' },
  { value: 'digital', label: 'Цифровые' },
]

const PRODUCT_KIND_OPTIONS = [
  { value: 'physical', label: 'Товар' },
  { value: 'service', label: 'Услуга' },
  { value: 'digital', label: 'Цифровой' },
]

const session = useSessionStore()
const scopeKey = computed(() => JSON.stringify(session.queryScope))

const search = ref('')
const kindFilter = ref<'all' | CatalogProductKind>('all')
const selectedCategoryKey = ref('')
const categorySheetOpen = ref(false)
const detailProductId = ref<string | null>(null)
const expandedProductIds = ref<Record<string, boolean>>({})
const quantityInput = ref<Record<string, string>>({})
const quantityError = ref<string | null>(null)
const copiedSku = ref<string | null>(null)
const copyError = ref<string | null>(null)

const forbiddenLocked = ref(false)
const localFormError = ref<string | null>(null)
const localFieldErrors = ref<Record<string, string>>({})
const formMode = ref<'closed' | 'create' | 'edit'>('closed')
const editingProductId = ref<string | null>(null)
const editingProductVersion = ref<number | undefined>(undefined)
const pendingSaveMode = ref<'create' | 'edit' | null>(null)
let lastSavedVariantSeq = 0

const draft = reactive({
  handle: '',
  name: '',
  description: '',
  kind: 'physical' as CatalogProductKind,
  categoryPath: '',
  variants: [] as VariantFormRow[],
})

function nextLocalKey(): string {
  lastSavedVariantSeq += 1
  return `v-${lastSavedVariantSeq}`
}

const defaultCurrency = computed(() => {
  const selectedPl = props.priceLists.find((pl) => pl.id === props.selectedPriceListId)
  return normalizeCurrencyCode(selectedPl?.currency ?? props.activeCurrency, 'RUB')
})

function defaultUnitForKind(kind: CatalogProductKind): string {
  return kind === 'service' ? 'усл' : 'шт'
}

function createEmptyVariantRow(kind: CatalogProductKind = draft.kind): VariantFormRow {
  return {
    localKey: nextLocalKey(),
    sku: '',
    name: '',
    unit: defaultUnitForKind(kind),
    priceInput: '',
    currency: defaultCurrency.value,
    status: 'active',
  }
}

function resetDraft(kind: CatalogProductKind = 'physical'): void {
  draft.handle = ''
  draft.name = ''
  draft.description = ''
  draft.kind = kind
  draft.categoryPath = ''
  draft.variants = [createEmptyVariantRow(kind)]
  editingProductId.value = null
  editingProductVersion.value = undefined
  localFormError.value = null
  localFieldErrors.value = {}
  pendingSaveMode.value = null
}

function clearAllTransientState(): void {
  search.value = ''
  kindFilter.value = 'all'
  selectedCategoryKey.value = ''
  categorySheetOpen.value = false
  detailProductId.value = null
  expandedProductIds.value = {}
  quantityInput.value = {}
  quantityError.value = null
  copiedSku.value = null
  copyError.value = null
  formMode.value = 'closed'
  forbiddenLocked.value = false
  resetDraft('physical')
}

function closeFormsForForbidden(): void {
  forbiddenLocked.value = true
  formMode.value = 'closed'
  detailProductId.value = null
  categorySheetOpen.value = false
  quantityInput.value = {}
  quantityError.value = null
  resetDraft('physical')
}

const isForbidden = computed(
  () => forbiddenLocked.value || props.errorStatus === 403 || props.saveErrorStatus === 403,
)

const isConnected = computed(() => {
  if (props.sourceConnected === false) return false
  if (props.sourceConnected === true) return true
  return props.products !== undefined && props.products !== null
})

const safeProducts = computed<CatalogProduct[]>(() => {
  if (isForbidden.value || !isConnected.value || !Array.isArray(props.products)) return []
  return props.products
})

watch(
  () => [props.errorStatus, props.saveErrorStatus] as const,
  ([errStatus, saveStatus]) => {
    if (errStatus === 403 || saveStatus === 403) {
      closeFormsForForbidden()
    }
  },
  { immediate: true },
)

watch(scopeKey, (nextScope, prevScope) => {
  if (prevScope === undefined || nextScope === prevScope) return
  clearAllTransientState()
  emit('scopeChange', nextScope)
})

watch(
  () => props.busy,
  (isBusy, wasBusy) => {
    if (wasBusy && !isBusy && pendingSaveMode.value) {
      if (isForbidden.value || !isConnected.value) {
        pendingSaveMode.value = null
        return
      }
      const hasError = Boolean(
        props.saveError || props.saveErrorStatus || props.error || props.errorStatus,
      )
      if (hasError) {
        // Preserve all form inputs on 409 / 422 / network / 5xx errors
        pendingSaveMode.value = null
        return
      }
      formMode.value = 'closed'
      resetDraft('physical')
    }
  },
)

const viewState = computed<
  'forbidden' | 'not_connected' | 'loading' | 'load_error' | 'empty_catalog' | 'no_matches' | 'ready'
>(() => {
  if (isForbidden.value) return 'forbidden'
  if (!isConnected.value) return 'not_connected'
  if (props.loading && safeProducts.value.length === 0) return 'loading'
  if (props.error && safeProducts.value.length === 0) return 'load_error'
  if (safeProducts.value.length === 0) return 'empty_catalog'
  if (filteredProducts.value.length === 0) return 'no_matches'
  return 'ready'
})

const categoryTree = computed<CategoryNode[]>(() => {
  interface MutableNode extends CategoryNode {
    childMap: Map<string, MutableNode>
  }
  const roots = new Map<string, MutableNode>()
  for (const product of safeProducts.value) {
    const path = Array.isArray(product.category_path)
      ? product.category_path.map((part) => part.trim()).filter(Boolean)
      : []
    if (path.length === 0) continue
    let map = roots
    const currentPath: string[] = []
    for (const label of path) {
      currentPath.push(label)
      const key = currentPath.join(' / ')
      let node = map.get(key)
      if (!node) {
        node = { key, label, path: [...currentPath], count: 0, children: [], childMap: new Map() }
        map.set(key, node)
      }
      node.count += 1
      map = node.childMap
    }
  }
  const finalize = (map: Map<string, MutableNode>): CategoryNode[] =>
    Array.from(map.values())
      .sort((a, b) => a.label.localeCompare(b.label, 'ru'))
      .map((node) => ({
        key: node.key,
        label: node.label,
        path: node.path,
        count: node.count,
        children: finalize(node.childMap),
      }))
  return finalize(roots)
})

const flatCategories = computed<Array<{ key: string; label: string; depth: number; count: number }>>(
  () => {
    const out: Array<{ key: string; label: string; depth: number; count: number }> = []
    const walk = (nodes: CategoryNode[], depth: number) => {
      for (const node of [...nodes].sort((a, b) => a.label.localeCompare(b.label, 'ru'))) {
        out.push({ key: node.key, label: node.label, depth, count: node.count })
        walk(node.children, depth + 1)
      }
    }
    walk(categoryTree.value, 0)
    return out
  },
)

const hasActiveFilters = computed(
  () =>
    search.value.trim().length > 0 ||
    kindFilter.value !== 'all' ||
    selectedCategoryKey.value !== '',
)

const filteredProducts = computed(() => {
  const q = search.value.trim().toLowerCase()
  const categoryKey = selectedCategoryKey.value
  return safeProducts.value.filter((product) => {
    const kind = product.product_kind ?? 'physical'
    if (kindFilter.value !== 'all' && kind !== kindFilter.value) return false
    if (categoryKey) {
      const pKey = (product.category_path ?? []).map((s) => s.trim()).filter(Boolean).join(' / ')
      if (pKey !== categoryKey && !pKey.startsWith(`${categoryKey} / `)) return false
    }
    if (!q) return true
    const inCategory = (product.category_path ?? []).some((part) => part.toLowerCase().includes(q))
    return (
      product.name.toLowerCase().includes(q) ||
      product.handle.toLowerCase().includes(q) ||
      (product.description ?? '').toLowerCase().includes(q) ||
      inCategory ||
      product.variants.some(
        (v) => v.sku.toLowerCase().includes(q) || (v.name ?? '').toLowerCase().includes(q),
      )
    )
  })
})

const detailProduct = computed(
  () => safeProducts.value.find((p) => p.id === detailProductId.value) ?? null,
)

const saveBannerMessage = computed(() => {
  if (localFormError.value) return localFormError.value
  if (!props.saveError) return null
  if (props.saveErrorStatus === 409) {
    return `${props.saveError} Введённые данные сохранены — проверьте конфликт и повторите.`
  }
  if (props.saveErrorStatus === 422) {
    return `${props.saveError} Исправьте отмеченные поля и сохраните снова.`
  }
  return `${props.saveError} Введённые данные сохранены.`
})

const mergedFieldErrors = computed<Record<string, string>>(() => {
  const merged: Record<string, string> = {}
  for (const [key, messages] of Object.entries(props.saveFieldErrors ?? {})) {
    if (Array.isArray(messages) && messages[0]) merged[key] = messages[0]
  }
  for (const [key, message] of Object.entries(localFieldErrors.value)) {
    if (message) merged[key] = message
  }
  return merged
})

function resetFilters(): void {
  search.value = ''
  kindFilter.value = 'all'
  selectedCategoryKey.value = ''
}

function selectCategory(key: string): void {
  selectedCategoryKey.value = key
  categorySheetOpen.value = false
}

function isProductExpanded(productId: string): boolean {
  return expandedProductIds.value[productId] ?? true
}

function toggleProductExpanded(productId: string): void {
  expandedProductIds.value = {
    ...expandedProductIds.value,
    [productId]: !isProductExpanded(productId),
  }
}

function kindLabel(kind?: CatalogProductKind): string {
  return KIND_LABELS[kind ?? 'physical'] ?? 'Товар'
}

function kindTagType(kind?: CatalogProductKind): 'default' | 'info' | 'success' {
  if (kind === 'service') return 'info'
  if (kind === 'digital') return 'success'
  return 'default'
}

function formatVariantPrice(variant: CatalogVariant): string {
  if (!props.canViewPrice) return 'Скрыто'
  return formatCatalogMinor(variant.price_minor, variant.currency, defaultCurrency.value)
}

function variantStockInfo(
  product: CatalogProduct,
  variant: CatalogVariant,
): { label: string; testId: string; tone: 'default' | 'info' | 'success' | 'warning' } {
  const kind = product.product_kind ?? 'physical'
  if (kind === 'service') {
    return { label: 'Не требует остатка', testId: 'variant-stock-service', tone: 'info' }
  }
  if (!props.canViewStock) {
    return { label: 'Остаток скрыт', testId: 'variant-stock-hidden', tone: 'default' }
  }
  if (kind === 'digital' && (variant.available_qty === null || variant.available_qty === undefined)) {
    return { label: 'Цифровой товар', testId: 'variant-stock-digital', tone: 'info' }
  }
  if (variant.stock_tracked === false) {
    return { label: 'Без складского учёта', testId: 'variant-stock-untracked', tone: 'default' }
  }
  if (variant.available_qty === null || variant.available_qty === undefined) {
    return { label: 'Нет данных склада', testId: 'variant-stock-unknown', tone: 'warning' }
  }
  if (variant.available_qty <= 0) {
    return { label: 'Нет в наличии', testId: 'variant-stock-out', tone: 'warning' }
  }
  return {
    label: `В наличии: ${variant.available_qty} ${variant.unit}`,
    testId: 'variant-stock-available',
    tone: 'success',
  }
}

function addVariant(product: CatalogProduct, variant: CatalogVariant): void {
  if (isForbidden.value || !isConnected.value) return
  const raw = (quantityInput.value[variant.id] ?? '1').trim()
  if (!isPositiveIntegerString(raw)) {
    quantityError.value = 'Количество должно быть целым положительным числом'
    return
  }
  quantityError.value = null
  emit('selectVariant', { product, variant, quantity: Number.parseInt(raw, 10) })
}

async function copySku(sku: string): Promise<void> {
  copyError.value = null
  try {
    if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(sku)
    } else {
      throw new Error('clipboard_unavailable')
    }
    copiedSku.value = sku
  } catch {
    copyError.value = `Не удалось скопировать артикул ${sku}`
  }
}

function openCreateForm(): void {
  if (!props.canManageCatalog || isForbidden.value || !isConnected.value) return
  if (formMode.value === 'create') {
    formMode.value = 'closed'
    resetDraft('physical')
    return
  }
  resetDraft('physical')
  formMode.value = 'create'
}

function openEditForm(product: CatalogProduct): void {
  if (!props.canManageCatalog || isForbidden.value || !isConnected.value) return
  localFormError.value = null
  localFieldErrors.value = {}
  pendingSaveMode.value = null
  editingProductId.value = product.id
  editingProductVersion.value = product.version
  draft.handle = product.handle
  draft.name = product.name
  draft.description = product.description ?? ''
  draft.kind = product.product_kind ?? 'physical'
  draft.categoryPath = (product.category_path ?? []).join(' / ')
  draft.variants =
    product.variants.length > 0
      ? product.variants.map((v) => ({
          localKey: nextLocalKey(),
          id: v.id,
          sku: v.sku,
          name: v.name ?? '',
          unit: v.unit,
          priceInput: props.canViewPrice
            ? formatCatalogMinorForInput(v.price_minor, v.currency, defaultCurrency.value)
            : '',
          currency: normalizeCurrencyCode(v.currency, defaultCurrency.value),
          status: v.status,
        }))
      : [createEmptyVariantRow(product.product_kind ?? 'physical')]
  detailProductId.value = null
  formMode.value = 'edit'
}

function cancelForm(): void {
  formMode.value = 'closed'
  resetDraft('physical')
}

function addVariantRow(): void {
  draft.variants.push(createEmptyVariantRow(draft.kind))
}

function removeVariantRow(index: number): void {
  if (draft.variants.length <= 1) return
  draft.variants.splice(index, 1)
}

function handleKindChange(val: string | null): void {
  if (val !== 'physical' && val !== 'digital' && val !== 'service') return
  const prevDefault = defaultUnitForKind(draft.kind)
  draft.kind = val
  const nextDefault = defaultUnitForKind(val)
  for (const row of draft.variants) {
    if (!row.id && row.unit === prevDefault) {
      row.unit = nextDefault
    }
  }
}

function validateAndBuildVariants(): CatalogVariantDraft[] | null {
  const seenSkus = new Set<string>()
  const result: CatalogVariantDraft[] = []
  const errors: Record<string, string> = {}

  for (let i = 0; i < draft.variants.length; i += 1) {
    const row = draft.variants[i]!
    const sku = row.sku.trim()
    const name = row.name.trim()
    const unit = row.unit.trim()
    const priceInput = row.priceInput.trim()
    const hasAnyValue = Boolean(sku || name || priceInput)

    // For a service, allow leaving a single completely empty variant row out.
    if (draft.kind === 'service' && !row.id && !sku && !name && !priceInput) {
      continue
    }

    if (!sku) {
      errors[`variants.${i}.sku`] = hasAnyValue || draft.variants.length > 1 || draft.kind !== 'service'
        ? 'Укажите артикул (SKU)'
        : 'Укажите артикул (SKU)'
      continue
    }
    if (sku.length > 100) {
      errors[`variants.${i}.sku`] = 'Артикул не должен превышать 100 символов'
      continue
    }
    const skuKey = sku.toLowerCase()
    if (seenSkus.has(skuKey)) {
      errors[`variants.${i}.sku`] = `Дублирующийся артикул: ${sku}`
      continue
    }
    seenSkus.add(skuKey)

    if (!unit) {
      errors[`variants.${i}.unit`] = 'Укажите единицу измерения'
      continue
    }

    let priceMinor: string | undefined
    if (props.canViewPrice && priceInput) {
      const parsed = parseCatalogMajorToMinor(priceInput, row.currency, defaultCurrency.value)
      if (parsed === null) {
        errors[`variants.${i}.price`] = 'Некорректная цена (например, 1250.50)'
        continue
      }
      priceMinor = parsed
    }

    const built: CatalogVariantDraft = {
      ...(row.id ? { id: row.id } : {}),
      sku,
      ...(name ? { name } : {}),
      unit,
      status: row.status || 'active',
    }
    // FLS: never emit price fields when price visibility is denied
    if (props.canViewPrice && priceMinor !== undefined) {
      built.price_minor = priceMinor
      built.currency = normalizeCurrencyCode(row.currency, defaultCurrency.value)
    }
    result.push(built)
  }

  if (Object.keys(errors).length > 0) {
    localFieldErrors.value = { ...localFieldErrors.value, ...errors }
    return null
  }
  return result
}

function submitForm(): void {
  if (!props.canManageCatalog || isForbidden.value) return
  if (!isConnected.value) {
    localFormError.value = 'Источник каталога не подключён. Запись недоступна.'
    return
  }

  localFormError.value = null
  localFieldErrors.value = {}

  const handle = draft.handle.trim().toLowerCase()
  const name = draft.name.trim()
  const description = draft.description.trim()
  const categoryPath = parseCategoryPathInput(draft.categoryPath)

  if (!handle) {
    localFieldErrors.value.handle = 'Укажите handle (например, smart-sensor)'
  } else if (!isValidCatalogHandle(handle)) {
    localFieldErrors.value.handle = 'Handle: только строчные латинские буквы, цифры и дефис'
  }

  if (!name) {
    localFieldErrors.value.name = 'Укажите название позиции'
  } else if (name.length > 200) {
    localFieldErrors.value.name = 'Название не должно превышать 200 символов'
  }

  const variants = validateAndBuildVariants()
  if (Object.keys(localFieldErrors.value).length > 0 || variants === null) {
    localFormError.value = 'Проверьте заполнение полей формы.'
    return
  }

  if (formMode.value === 'edit' && editingProductId.value) {
    pendingSaveMode.value = 'edit'
    emit('updateProduct', {
      id: editingProductId.value,
      ...(editingProductVersion.value !== undefined ? { version: editingProductVersion.value } : {}),
      handle,
      name,
      description: description || null,
      product_kind: draft.kind,
      ...(categoryPath.length > 0 ? { category_path: categoryPath } : { category_path: [] }),
      variants,
    })
    return
  }

  const firstVariant = variants[0]
  pendingSaveMode.value = 'create'
  emit('createProduct', {
    handle,
    name,
    description: description || null,
    product_kind: draft.kind,
    ...(categoryPath.length > 0 ? { category_path: categoryPath } : {}),
    ...(firstVariant?.sku ? { sku: firstVariant.sku } : {}),
    ...(firstVariant?.unit ? { unit: firstVariant.unit } : {}),
    ...(props.canViewPrice && firstVariant?.price_minor !== undefined
      ? { price_minor: firstVariant.price_minor, currency: firstVariant.currency }
      : {}),
    ...(variants.length > 0 ? { variants } : {}),
  })
}

defineExpose({
  closeForm: cancelForm,
  resetFilters,
})
</script>

<template>
  <FxSurface class="commerce-catalog" data-testid="commerce-catalog-screen">
    <FxPageHeader
      title="Каталог товаров и услуг"
      description="Позиции, варианты, цены и связь со складом"
    >
      <template #actions>
        <FxButton
          v-if="flatCategories.length > 0 && !isForbidden && isConnected"
          size="small"
          secondary
          class="commerce-catalog__categories-trigger"
          data-testid="catalog-categories-trigger"
          @click="categorySheetOpen = true"
        >
          Разделы
        </FxButton>
        <FxButton
          v-if="canManageCatalog && !isForbidden && isConnected"
          type="primary"
          size="small"
          data-testid="catalog-new-product-btn"
          @click="openCreateForm"
        >
          {{ formMode === 'create' ? 'Скрыть форму' : 'Новый товар / услуга' }}
        </FxButton>
      </template>
    </FxPageHeader>

    <div
      v-if="!isForbidden && isConnected"
      class="commerce-catalog__toolbar"
    >
      <FxSearchInput
        v-model="search"
        placeholder="Поиск по названию, handle, SKU или разделу"
        data-testid="catalog-search"
      />
      <FxSelect
        :value="kindFilter"
        :options="KIND_OPTIONS"
        class="commerce-catalog__filter"
        data-testid="catalog-kind-filter"
        @update:value="(val: string | null) => { if (val === 'all' || val === 'physical' || val === 'digital' || val === 'service') kindFilter = val }"
      />
      <FxSelect
        v-if="priceLists.length > 0"
        :value="selectedPriceListId"
        :options="priceLists.map((pl) => ({ value: pl.id, label: `${pl.name} (${pl.currency})` }))"
        class="commerce-catalog__filter"
        data-testid="catalog-price-list"
        @update:value="(val: string | null) => emit('selectPriceList', val ?? '')"
      />
      <FxButton
        v-if="hasActiveFilters"
        size="small"
        secondary
        data-testid="catalog-reset-filters"
        @click="resetFilters"
      >
        Сбросить
      </FxButton>
    </div>

    <FxAlert
      v-if="error && viewState !== 'forbidden' && viewState !== 'load_error'"
      type="error"
      retry-label="Повторить"
      :retrying="loading"
      data-testid="catalog-error-banner"
      @retry="emit('retry')"
    >
      {{ error }}
    </FxAlert>
    <FxAlert
      v-if="quantityError"
      type="warning"
      closable
      data-testid="catalog-quantity-error"
      @close="quantityError = null"
    >
      {{ quantityError }}
    </FxAlert>
    <FxAlert
      v-if="copyError"
      type="warning"
      closable
      data-testid="catalog-copy-error"
      @close="copyError = null"
    >
      {{ copyError }}
    </FxAlert>

    <form
      v-if="formMode !== 'closed' && canManageCatalog && !isForbidden && isConnected"
      class="commerce-catalog__form"
      data-testid="catalog-product-form"
      novalidate
      @submit.prevent="submitForm"
    >
      <FxFlex justify="space-between" align="center" gap="8px">
        <FxText strong>
          {{ formMode === 'edit' ? 'Редактирование позиции' : 'Новый товар или услуга' }}
        </FxText>
        <FxButton size="small" secondary :disabled="busy" @click="cancelForm">Отмена</FxButton>
      </FxFlex>

      <FxAlert
        v-if="saveBannerMessage"
        type="error"
        data-testid="catalog-save-error"
      >
        {{ saveBannerMessage }}
      </FxAlert>

      <div class="commerce-catalog__form-grid">
        <label class="commerce-catalog__field">
          <span>Handle *</span>
          <FxInput
            :value="draft.handle"
            placeholder="smart-sensor"
            :status="mergedFieldErrors.handle ? 'error' : undefined"
            :disabled="busy"
            data-testid="catalog-form-handle"
            @update:value="(val: string) => { draft.handle = val }"
          />
          <span v-if="mergedFieldErrors.handle" class="commerce-catalog__field-error" role="alert">
            {{ mergedFieldErrors.handle }}
          </span>
        </label>

        <label class="commerce-catalog__field">
          <span>Название *</span>
          <FxInput
            :value="draft.name"
            placeholder="Название товара или услуги"
            :status="mergedFieldErrors.name ? 'error' : undefined"
            :disabled="busy"
            data-testid="catalog-form-name"
            @update:value="(val: string) => { draft.name = val }"
          />
          <span v-if="mergedFieldErrors.name" class="commerce-catalog__field-error" role="alert">
            {{ mergedFieldErrors.name }}
          </span>
        </label>

        <label class="commerce-catalog__field">
          <span>Тип</span>
          <FxSelect
            :value="draft.kind"
            :options="PRODUCT_KIND_OPTIONS"
            :disabled="busy"
            data-testid="catalog-form-kind"
            @update:value="handleKindChange"
          />
        </label>

        <label class="commerce-catalog__field">
          <span>Раздел</span>
          <FxInput
            :value="draft.categoryPath"
            placeholder="Оборудование / Датчики"
            :disabled="busy"
            data-testid="catalog-form-category"
            @update:value="(val: string) => { draft.categoryPath = val }"
          />
        </label>
      </div>

      <label class="commerce-catalog__field">
        <span>Описание</span>
        <FxInput
          :value="draft.description"
          type="textarea"
          placeholder="Краткое описание позиции"
          :disabled="busy"
          data-testid="catalog-form-description"
          @update:value="(val: string) => { draft.description = val }"
        />
      </label>

      <div class="commerce-catalog__variants-editor">
        <FxFlex justify="space-between" align="center" gap="8px">
          <FxText strong>Варианты</FxText>
          <FxButton
            size="small"
            secondary
            :disabled="busy"
            data-testid="catalog-add-variant-row"
            @click="addVariantRow"
          >
            Добавить вариант
          </FxButton>
        </FxFlex>
        <FxText v-if="draft.kind === 'service'" depth="3">
          Услуга не требует складского остатка.
        </FxText>

        <div
          v-for="(row, index) in draft.variants"
          :key="row.localKey"
          class="commerce-catalog__variant-row"
          :data-testid="`catalog-variant-row-${index}`"
        >
          <label class="commerce-catalog__field">
            <span>SKU</span>
            <FxInput
              :value="row.sku"
              placeholder="SKU-001"
              :status="mergedFieldErrors[`variants.${index}.sku`] || (index === 0 && mergedFieldErrors.sku) ? 'error' : undefined"
              :disabled="busy"
              :data-testid="`catalog-variant-sku-${index}`"
              @update:value="(val: string) => { row.sku = val }"
            />
            <span
              v-if="mergedFieldErrors[`variants.${index}.sku`] || (index === 0 && mergedFieldErrors.sku)"
              class="commerce-catalog__field-error"
              role="alert"
            >
              {{ mergedFieldErrors[`variants.${index}.sku`] || mergedFieldErrors.sku }}
            </span>
          </label>

          <label class="commerce-catalog__field">
            <span>Вариант</span>
            <FxInput
              :value="row.name"
              placeholder="Например, Белый / L"
              :disabled="busy"
              :data-testid="`catalog-variant-name-${index}`"
              @update:value="(val: string) => { row.name = val }"
            />
          </label>

          <label class="commerce-catalog__field">
            <span>Единица</span>
            <FxInput
              :value="row.unit"
              placeholder="шт"
              :status="mergedFieldErrors[`variants.${index}.unit`] ? 'error' : undefined"
              :disabled="busy"
              :data-testid="`catalog-variant-unit-${index}`"
              @update:value="(val: string) => { row.unit = val }"
            />
            <span v-if="mergedFieldErrors[`variants.${index}.unit`]" class="commerce-catalog__field-error" role="alert">
              {{ mergedFieldErrors[`variants.${index}.unit`] }}
            </span>
          </label>

          <label v-if="canViewPrice" class="commerce-catalog__field">
            <span>Цена ({{ row.currency }})</span>
            <FxInput
              :value="row.priceInput"
              placeholder="0.00"
              :status="mergedFieldErrors[`variants.${index}.price`] ? 'error' : undefined"
              :disabled="busy"
              :data-testid="`catalog-variant-price-${index}`"
              @update:value="(val: string) => { row.priceInput = val }"
            />
            <span v-if="mergedFieldErrors[`variants.${index}.price`]" class="commerce-catalog__field-error" role="alert">
              {{ mergedFieldErrors[`variants.${index}.price`] }}
            </span>
          </label>

          <FxButton
            v-if="draft.variants.length > 1"
            size="small"
            secondary
            :disabled="busy"
            :data-testid="`catalog-variant-remove-${index}`"
            @click="removeVariantRow(index)"
          >
            Удалить
          </FxButton>
        </div>
      </div>

      <FxFlex justify="flex-end" gap="8px">
        <FxButton size="small" secondary :disabled="busy" @click="cancelForm">Отмена</FxButton>
        <FxButton
          attr-type="submit"
          type="primary"
          size="small"
          :loading="busy"
          :disabled="busy"
          data-testid="catalog-form-submit"
        >
          {{ formMode === 'edit' ? 'Сохранить' : 'Создать' }}
        </FxButton>
      </FxFlex>
    </form>

    <FxEmptyState
      v-if="viewState === 'forbidden'"
      variant="forbidden"
      title="Доступ к каталогу запрещён"
      :description="error || saveError || 'Недостаточно прав для просмотра или изменения каталога.'"
      data-testid="catalog-state-forbidden"
    />

    <FxEmptyState
      v-else-if="viewState === 'not_connected'"
      icon="plug"
      title="Источник каталога не подключён"
      description="Складские остатки и запись изменений недоступны, пока не подключён сервис каталога."
      data-testid="catalog-state-disconnected"
    />

    <div
      v-else-if="viewState === 'loading'"
      class="commerce-catalog__loading"
      role="status"
      data-testid="catalog-state-loading"
    >
      <FxSpin size="small" />
      <FxText depth="3">Загрузка каталога…</FxText>
    </div>

    <FxAlert
      v-else-if="viewState === 'load_error'"
      type="error"
      title="Не удалось загрузить каталог"
      retry-label="Повторить"
      :retrying="loading"
      data-testid="catalog-state-error"
      @retry="emit('retry')"
    >
      {{ error }}
    </FxAlert>

    <FxEmptyState
      v-else-if="viewState === 'empty_catalog'"
      title="В каталоге пока нет позиций"
      description="Создайте первый товар с вариантами или добавьте услугу."
      :action-label="canManageCatalog ? 'Новый товар / услуга' : ''"
      data-testid="catalog-state-empty"
      @action="openCreateForm"
    />

    <FxEmptyState
      v-else-if="viewState === 'no_matches'"
      variant="search"
      title="Совпадений не найдено"
      description="Измените поисковый запрос, тип или выбранный раздел."
      reset-label="Сбросить фильтры"
      data-testid="catalog-state-no-matches"
      @reset="resetFilters"
    />

    <div v-else class="commerce-catalog__layout">
      <aside
        v-if="flatCategories.length > 0"
        class="commerce-catalog__sidebar"
        aria-label="Разделы каталога"
        data-testid="catalog-category-tree"
      >
        <button
          type="button"
          class="commerce-catalog__category"
          :class="{ 'commerce-catalog__category--active': selectedCategoryKey === '' }"
          :aria-pressed="selectedCategoryKey === ''"
          data-testid="catalog-category-all"
          @click="selectCategory('')"
        >
          <span>Все разделы</span>
          <span>{{ safeProducts.length }}</span>
        </button>
        <button
          v-for="cat in flatCategories"
          :key="cat.key"
          type="button"
          class="commerce-catalog__category"
          :class="{ 'commerce-catalog__category--active': selectedCategoryKey === cat.key }"
          :style="{ paddingInlineStart: `${12 + cat.depth * 14}px` }"
          :aria-pressed="selectedCategoryKey === cat.key"
          :data-testid="`catalog-category-${cat.key}`"
          @click="selectCategory(cat.key)"
        >
          <span>{{ cat.label }}</span>
          <span>{{ cat.count }}</span>
        </button>
      </aside>

      <ul class="commerce-catalog__list" data-testid="catalog-product-list">
        <li
          v-for="product in filteredProducts"
          :key="product.id"
          class="commerce-catalog__item"
          :data-testid="`catalog-product-${product.id}`"
        >
          <div class="commerce-catalog__item-head">
            <div class="commerce-catalog__item-main">
              <div class="commerce-catalog__thumb" aria-hidden="true">
                <img
                  v-if="sanitizeCatalogImageUrl(product.image_url)"
                  :src="sanitizeCatalogImageUrl(product.image_url)!"
                  :alt="product.name"
                >
                <FxIcon
                  v-else
                  :name="product.product_kind === 'service' ? 'briefcase' : product.product_kind === 'digital' ? 'file' : 'package'"
                  :size="20"
                />
              </div>
              <div class="commerce-catalog__item-copy">
                <FxFlex align="center" gap="8px" wrap>
                  <button
                    type="button"
                    class="commerce-catalog__title-btn"
                    :data-testid="`catalog-open-detail-${product.id}`"
                    @click="detailProductId = product.id"
                  >
                    {{ product.name }}
                  </button>
                  <FxTag size="small" :type="kindTagType(product.product_kind)">
                    {{ kindLabel(product.product_kind) }}
                  </FxTag>
                  <FxTag
                    v-if="canViewAccountingMode && product.accounting_mode"
                    size="small"
                    type="default"
                    data-testid="catalog-accounting-mode"
                  >
                    Учёт: {{ product.accounting_mode }}
                  </FxTag>
                </FxFlex>
                <FxFlex align="center" gap="8px" wrap>
                  <FxText depth="3">{{ product.handle }}</FxText>
                  <FxText v-if="product.category_path?.length" depth="3">
                    · {{ product.category_path.join(' / ') }}
                  </FxText>
                </FxFlex>
              </div>
            </div>

            <FxFlex align="center" gap="6px">
              <FxButton
                v-if="canManageCatalog"
                size="small"
                secondary
                :disabled="busy"
                :data-testid="`catalog-edit-${product.id}`"
                @click="openEditForm(product)"
              >
                Изменить
              </FxButton>
              <FxButton
                v-if="product.variants.length > 0"
                size="small"
                quaternary
                :aria-expanded="isProductExpanded(product.id)"
                :data-testid="`catalog-toggle-variants-${product.id}`"
                @click="toggleProductExpanded(product.id)"
              >
                {{ isProductExpanded(product.id) ? 'Скрыть варианты' : `Варианты (${product.variants.length})` }}
              </FxButton>
            </FxFlex>
          </div>

          <div
            v-if="isProductExpanded(product.id)"
            class="commerce-catalog__variants"
          >
            <div
              v-for="variant in product.variants"
              :key="variant.id"
              class="commerce-catalog__variant"
              :data-testid="`catalog-variant-${variant.id}`"
            >
              <div class="commerce-catalog__variant-sku">
                <FxText strong class="commerce-catalog__sku-text">{{ variant.sku }}</FxText>
                <button
                  type="button"
                  class="commerce-catalog__copy-btn"
                  :aria-label="`Скопировать артикул ${variant.sku}`"
                  :data-testid="`catalog-copy-sku-${variant.id}`"
                  @click="copySku(variant.sku)"
                >
                  {{ copiedSku === variant.sku ? 'Скопировано' : 'Копировать' }}
                </button>
                <FxText v-if="variant.name" depth="3">· {{ variant.name }}</FxText>
                <FxText depth="3">· {{ variant.unit }}</FxText>
              </div>

              <div class="commerce-catalog__variant-meta">
                <FxText
                  v-if="canViewPrice"
                  strong
                  data-testid="catalog-variant-price"
                >
                  {{ formatVariantPrice(variant) }}
                </FxText>
                <FxText
                  v-else
                  depth="3"
                  data-testid="price-redacted"
                >
                  Скрыто
                </FxText>
                <FxTag
                  size="small"
                  :type="variantStockInfo(product, variant).tone"
                  :data-testid="variantStockInfo(product, variant).testId"
                >
                  {{ variantStockInfo(product, variant).label }}
                </FxTag>
              </div>

              <FxFlex gap="6px" align="center" class="commerce-catalog__variant-actions">
                <FxInput
                  :value="quantityInput[variant.id] ?? '1'"
                  inputmode="numeric"
                  class="commerce-catalog__qty"
                  :aria-label="`Количество для ${variant.sku}`"
                  :data-testid="`catalog-qty-${variant.id}`"
                  @update:value="(val: string) => { quantityInput[variant.id] = val }"
                />
                <FxButton
                  size="small"
                  :disabled="busy"
                  :data-testid="`catalog-add-to-quote-${variant.id}`"
                  @click="addVariant(product, variant)"
                >
                  В предложение
                </FxButton>
              </FxFlex>
            </div>
          </div>
        </li>
      </ul>
    </div>

    <FxSheet
      :show="categorySheetOpen && !isForbidden && isConnected"
      title="Разделы каталога"
      :width="360"
      @close="categorySheetOpen = false"
    >
      <div class="commerce-catalog__sheet-cats">
        <button
          type="button"
          class="commerce-catalog__category"
          :class="{ 'commerce-catalog__category--active': selectedCategoryKey === '' }"
          :aria-pressed="selectedCategoryKey === ''"
          @click="selectCategory('')"
        >
          <span>Все разделы</span>
          <span>{{ safeProducts.length }}</span>
        </button>
        <button
          v-for="cat in flatCategories"
          :key="cat.key"
          type="button"
          class="commerce-catalog__category"
          :class="{ 'commerce-catalog__category--active': selectedCategoryKey === cat.key }"
          :style="{ paddingInlineStart: `${12 + cat.depth * 14}px` }"
          :aria-pressed="selectedCategoryKey === cat.key"
          @click="selectCategory(cat.key)"
        >
          <span>{{ cat.label }}</span>
          <span>{{ cat.count }}</span>
        </button>
      </div>
    </FxSheet>

    <FxSheet
      :show="Boolean(detailProduct) && !isForbidden && isConnected"
      variant="panel"
      :title="detailProduct?.name ?? 'Карточка позиции'"
      :width="520"
      @close="detailProductId = null"
    >
      <template v-if="detailProduct">
        <FxFlex align="center" gap="8px" wrap>
          <FxTag size="small" :type="kindTagType(detailProduct.product_kind)">
            {{ kindLabel(detailProduct.product_kind) }}
          </FxTag>
          <FxText depth="3">{{ detailProduct.handle }}</FxText>
          <FxTag
            v-if="canViewAccountingMode && detailProduct.accounting_mode"
            size="small"
            type="default"
          >
            Учёт: {{ detailProduct.accounting_mode }}
          </FxTag>
        </FxFlex>
        <FxText v-if="detailProduct.category_path?.length" depth="3">
          Раздел: {{ detailProduct.category_path.join(' / ') }}
        </FxText>
        <FxText v-if="detailProduct.description">{{ detailProduct.description }}</FxText>
        <div class="commerce-catalog__detail-variants">
          <FxText strong>Варианты ({{ detailProduct.variants.length }})</FxText>
          <div
            v-for="variant in detailProduct.variants"
            :key="variant.id"
            class="commerce-catalog__detail-variant"
          >
            <FxFlex justify="space-between" align="center" gap="8px" wrap>
              <FxText strong>{{ variant.sku }} · {{ variant.unit }}</FxText>
              <FxText v-if="canViewPrice" strong>{{ formatVariantPrice(variant) }}</FxText>
              <FxText v-else depth="3">Скрыто</FxText>
            </FxFlex>
            <FxTag size="small" :type="variantStockInfo(detailProduct, variant).tone">
              {{ variantStockInfo(detailProduct, variant).label }}
            </FxTag>
          </div>
        </div>
        <FxFlex v-if="canManageCatalog" justify="flex-end">
          <FxButton type="primary" size="small" @click="openEditForm(detailProduct)">
            Редактировать позицию
          </FxButton>
        </FxFlex>
      </template>
    </FxSheet>
  </FxSurface>
</template>

<style scoped lang="scss">
.commerce-catalog {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
  min-width: 0;
}

.commerce-catalog__toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
}

.commerce-catalog__toolbar :deep(.fx-search-input) {
  flex: 1 1 240px;
}

.commerce-catalog__filter {
  min-width: 160px;
  max-width: 240px;
}

.commerce-catalog__categories-trigger {
  display: none;
}

.commerce-catalog__loading {
  display: flex;
  align-items: center;
  gap: var(--spacing-xs);
  padding: var(--spacing-lg);
}

.commerce-catalog__form {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  padding: var(--spacing-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
}

.commerce-catalog__form-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  gap: var(--spacing-sm);
}

.commerce-catalog__field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
  font-size: var(--text-sm, 13px);
}

.commerce-catalog__field-error {
  color: var(--color-status-danger);
  font-size: var(--text-xs, 12px);
}

.commerce-catalog__variants-editor {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
}

.commerce-catalog__variant-row {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
  gap: var(--spacing-xs);
  align-items: end;
  padding: var(--spacing-xs);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  background: var(--color-bg-elevated);
}

.commerce-catalog__layout {
  display: grid;
  grid-template-columns: 220px minmax(0, 1fr);
  gap: var(--spacing-md);
  align-items: start;
}

.commerce-catalog__sidebar,
.commerce-catalog__sheet-cats {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.commerce-catalog__category {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: var(--spacing-xs);
  width: 100%;
  padding: var(--spacing-xs) var(--spacing-sm);
  border: 1px solid transparent;
  border-radius: var(--radius-sm);
  background: transparent;
  color: var(--color-text);
  text-align: left;
  cursor: pointer;
}

.commerce-catalog__category--active {
  background: var(--color-bg-subtle);
  border-color: var(--color-border-strong);
  font-weight: 600;
}

.commerce-catalog__list {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  margin: 0;
  padding: 0;
  list-style: none;
  min-width: 0;
}

.commerce-catalog__item {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  padding: var(--spacing-sm) var(--spacing-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
  min-width: 0;
}

.commerce-catalog__item-head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--spacing-xs);
}

.commerce-catalog__item-main {
  display: flex;
  align-items: center;
  gap: var(--spacing-sm);
  min-width: 0;
  flex: 1 1 240px;
}

.commerce-catalog__thumb {
  display: grid;
  place-items: center;
  width: 40px;
  height: 40px;
  flex-shrink: 0;
  border-radius: var(--radius-sm);
  border: 1px solid var(--color-border);
  background: var(--color-bg-subtle);
  overflow: hidden;
}

.commerce-catalog__thumb img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.commerce-catalog__item-copy {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.commerce-catalog__title-btn {
  padding: 0;
  border: 0;
  background: transparent;
  color: var(--color-text);
  font: inherit;
  font-weight: 600;
  text-align: left;
  cursor: pointer;
}

.commerce-catalog__title-btn:hover {
  color: var(--color-link);
}

.commerce-catalog__variants {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  padding-top: var(--spacing-xs);
  border-top: 1px solid var(--color-border);
}

.commerce-catalog__variant {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--spacing-xs) var(--spacing-sm);
  min-width: 0;
}

.commerce-catalog__variant-sku {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-2xs, 4px);
  min-width: 0;
  flex: 1 1 220px;
}

.commerce-catalog__sku-text {
  overflow-wrap: anywhere;
}

.commerce-catalog__copy-btn {
  padding: 2px 6px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  background: var(--color-bg-subtle);
  color: var(--color-text-muted);
  font-size: var(--text-xs, 12px);
  cursor: pointer;
}

.commerce-catalog__variant-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
}

.commerce-catalog__qty {
  width: 72px;
}

.commerce-catalog__detail-variants {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
}

.commerce-catalog__detail-variant {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: var(--spacing-xs);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
}

@media (max-width: 767px) {
  .commerce-catalog__layout {
    grid-template-columns: 1fr;
  }

  .commerce-catalog__sidebar {
    display: none;
  }

  .commerce-catalog__categories-trigger {
    display: inline-flex;
  }

  .commerce-catalog__filter {
    max-width: none;
    flex: 1 1 140px;
  }

  .commerce-catalog__copy-btn {
    min-height: var(--layout-touch-target);
    padding-inline: var(--spacing-sm);
  }
}
</style>
