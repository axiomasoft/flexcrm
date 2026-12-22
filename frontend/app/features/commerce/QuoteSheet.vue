<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { FxFlex, FxInput, FxSelect, FxSpin, FxTag, FxText } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'
import {
  computePriceDeltaMinor,
  computeQuoteLineMoney,
  computeQuoteTotals,
  formatCatalogMinor,
  formatCatalogMinorForInput,
  hasQuotePriceDrift,
  normalizeCurrencyCode,
  parseCatalogMajorToMinor,
  parsePositiveIntegerQty,
  toQuoteMinorBigInt,
} from './quoteMoney'

export type QuoteLineKind = 'physical' | 'service' | 'digital'

export interface QuoteLineDraft {
  line_id: string
  variant_id: string
  name: string
  kind?: QuoteLineKind
  quantity: number
  unit: string
  unit_price_minor?: string | number | null
  discount_minor?: string | number | null
  catalog_unit_price_minor?: string | number | null
}

export interface DealQuoteState {
  id?: string
  number?: string | null
  version?: number
  kind?: 'quote_request' | 'staged_quote' | 'negotiated_quote'
  status?: string
  currency: string
  subtotal_minor?: string | number | null
  discount_minor?: string | number | null
  total_minor?: string | number | null
  valid_until?: string | null
  revision_token?: string | null
  converted_order_ref?: string | null
  customer_name?: string | null
  requisites?: string | null
  price_list_name?: string | null
  locked_at?: string | null
  approved_at?: string | null
  lines?: QuoteLineDraft[]
}

export interface QuoteVersionSummary {
  id: string
  number?: string | null
  version: number
  kind: 'quote_request' | 'staged_quote' | 'negotiated_quote'
  status?: string
  currency: string
  subtotal_minor?: string | number | null
  discount_minor?: string | number | null
  total_minor?: string | number | null
  valid_until?: string | null
  revision_token?: string | null
  locked_at?: string | null
  converted_order_ref?: string | null
  customer_name?: string | null
  requisites?: string | null
  lines?: QuoteLineDraft[]
}

interface EditableLineRow {
  line_id: string
  variant_id: string
  name: string
  kind: QuoteLineKind
  quantityInput: string
  unit: string
  priceInput: string
  discountInput: string
  originalUnitPriceMinor: string | number | null | undefined
  originalDiscountMinor: string | number | null | undefined
  catalogUnitPriceMinor: string | number | null | undefined
  priceEdited: boolean
  discountEdited: boolean
}

const props = withDefaults(defineProps<{
  show: boolean
  dealId: string
  dealVersion: number
  quote: DealQuoteState | null
  lines: QuoteLineDraft[]
  currency?: string
  canEdit?: boolean
  canApprove?: boolean
  canConvert?: boolean
  canViewPrice?: boolean
  canViewDiscount?: boolean
  catalogPrices?: Record<string, string | number | null | undefined>
  history?: QuoteVersionSummary[]
  customerName?: string | null
  requisites?: string | null
  storeId?: string | null
  channelId?: string | null
  loading?: boolean
  busy?: boolean
  error?: string | null
  errorStatus?: number | null
  fieldErrors?: Record<string, readonly string[]>
}>(), {
  currency: 'RUB',
  canEdit: true,
  canApprove: false,
  canConvert: false,
  canViewPrice: true,
  canViewDiscount: undefined,
  catalogPrices: () => ({}),
  history: () => [],
  customerName: null,
  requisites: null,
  storeId: null,
  channelId: null,
  loading: false,
  busy: false,
  error: null,
  errorStatus: null,
  fieldErrors: () => ({}),
})

const emit = defineEmits<{
  close: []
  createQuote: [payload: { dealId: string; dealVersion: number; lines: QuoteLineDraft[]; currency?: string }]
  updateQuote: [payload: { quoteId: string; dealId: string; dealVersion: number; lines: QuoteLineDraft[]; revisionToken?: string }]
  stageQuote: [payload: { quoteId: string; validUntil?: string; revisionToken?: string }]
  approveQuote: [payload: { quoteId: string; revisionToken?: string }]
  convertQuote: [payload: { quoteId: string; revisionToken?: string }]
  renegotiateQuote: [payload: { quoteId: string; comment: string; revisionToken?: string }]
  recalculateQuote: [payload: { quoteId?: string; dealId: string; dealVersion: number; lines: QuoteLineDraft[] }]
  selectHistoryVersion: [payload: { quoteId: string; version?: number }]
  retry: []
  scopeChange: [scopeKey: string]
}>()

const LINE_KIND_OPTIONS = [
  { value: 'physical', label: 'Товар' },
  { value: 'service', label: 'Услуга' },
  { value: 'digital', label: 'Цифровой' },
]

const KIND_LABELS: Record<QuoteLineKind, string> = {
  physical: 'Товар',
  service: 'Услуга',
  digital: 'Цифровой',
}

const session = useSessionStore()
const scopeKey = computed(() => JSON.stringify(session.queryScope))

const validUntil = ref('')
const renegotiateComment = ref('')
const localError = ref<string | null>(null)
const localFieldErrors = ref<Record<string, string>>({})
const forbiddenLocked = ref(false)
const isDirty = ref(false)
const selectedHistoryId = ref<string | null>(null)
const expandedLineIds = ref<Record<string, boolean>>({})
const draftLines = ref<EditableLineRow[]>([])
const newLineOpen = ref(false)
let lineSeq = 0

const newLine = reactive({
  name: '',
  kind: 'physical' as QuoteLineKind,
  variantId: '',
  quantityInput: '1',
  unit: 'шт',
  priceInput: '',
  discountInput: '',
})

const showPrice = computed(() => props.canViewPrice)
const showDiscount = computed(() => props.canViewPrice && (props.canViewDiscount ?? true))

const isForbidden = computed(() => forbiddenLocked.value || props.errorStatus === 403)

const activeCurrency = computed(() =>
  normalizeCurrencyCode(inspectedHistoryVersion.value?.currency ?? props.quote?.currency ?? props.currency, 'RUB'),
)

const isExpired = computed(() => {
  const until = inspectedHistoryVersion.value?.valid_until ?? props.quote?.valid_until
  if (!until) return false
  const ts = new Date(until).getTime()
  return Number.isFinite(ts) && ts <= Date.now()
})

const isQuoteLocked = computed(() => {
  if (!props.quote?.id) return false
  if (props.quote.converted_order_ref) return true
  return props.quote.kind === 'staged_quote' || props.quote.kind === 'negotiated_quote'
})

const inspectedHistoryVersion = computed<QuoteVersionSummary | null>(() => {
  if (!selectedHistoryId.value) return null
  return props.history.find((item) => item.id === selectedHistoryId.value) ?? null
})

const isViewingHistory = computed(() => inspectedHistoryVersion.value !== null)

const canModifyLines = computed(
  () =>
    !isForbidden.value &&
    !isViewingHistory.value &&
    !isQuoteLocked.value &&
    props.canEdit &&
    !props.busy,
)

const effectiveCustomerName = computed(
  () => inspectedHistoryVersion.value?.customer_name ?? props.quote?.customer_name ?? props.customerName ?? null,
)

const effectiveRequisites = computed(
  () => inspectedHistoryVersion.value?.requisites ?? props.quote?.requisites ?? props.requisites ?? null,
)

const effectiveRevisionToken = computed(
  () => props.quote?.revision_token ?? props.quote?.id ?? undefined,
)

function toEditableRow(line: QuoteLineDraft, currency: string): EditableLineRow {
  const hasPrice =
    line.unit_price_minor !== null &&
    line.unit_price_minor !== undefined &&
    line.unit_price_minor !== ''
  const hasDiscount =
    line.discount_minor !== null &&
    line.discount_minor !== undefined &&
    line.discount_minor !== ''
  const catalogPrice = props.catalogPrices[line.variant_id] ?? line.catalog_unit_price_minor ?? null

  return {
    line_id: line.line_id,
    variant_id: line.variant_id,
    name: line.name,
    kind: line.kind ?? 'physical',
    quantityInput: String(line.quantity),
    unit: line.unit || (line.kind === 'service' ? 'усл' : 'шт'),
    priceInput: hasPrice ? formatCatalogMinorForInput(line.unit_price_minor, currency) : '',
    discountInput: hasDiscount ? formatCatalogMinorForInput(line.discount_minor, currency) : '',
    originalUnitPriceMinor: line.unit_price_minor,
    originalDiscountMinor: line.discount_minor,
    catalogUnitPriceMinor: catalogPrice,
    priceEdited: false,
    discountEdited: false,
  }
}

function syncDraftLinesFromProps(): void {
  const cur = normalizeCurrencyCode(props.quote?.currency ?? props.currency, 'RUB')
  const sourceLines = props.quote?.lines && props.quote.lines.length > 0 ? props.quote.lines : props.lines
  draftLines.value = sourceLines.map((line) => toEditableRow(line, cur))
  isDirty.value = false
  localError.value = null
  localFieldErrors.value = {}
}

function resetNewLine(): void {
  newLine.name = ''
  newLine.kind = 'physical'
  newLine.variantId = ''
  newLine.quantityInput = '1'
  newLine.unit = 'шт'
  newLine.priceInput = ''
  newLine.discountInput = ''
}

function clearAllTransientState(): void {
  validUntil.value = ''
  renegotiateComment.value = ''
  localError.value = null
  localFieldErrors.value = {}
  forbiddenLocked.value = false
  isDirty.value = false
  selectedHistoryId.value = null
  expandedLineIds.value = {}
  draftLines.value = []
  newLineOpen.value = false
  resetNewLine()
}

function lockForForbidden(): void {
  forbiddenLocked.value = true
  selectedHistoryId.value = null
  expandedLineIds.value = {}
  draftLines.value = []
  newLineOpen.value = false
  validUntil.value = ''
  renegotiateComment.value = ''
  localError.value = null
  localFieldErrors.value = {}
  isDirty.value = false
  resetNewLine()
}

watch(
  () => props.errorStatus,
  (status) => {
    if (status === 403) {
      lockForForbidden()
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
  () => props.dealId,
  (nextDealId, prevDealId) => {
    if (prevDealId !== undefined && nextDealId !== prevDealId) {
      clearAllTransientState()
      if (props.errorStatus === 403) {
        lockForForbidden()
        return
      }
      syncDraftLinesFromProps()
    }
  },
)

watch(
  () => [props.quote?.id, props.quote?.version, props.quote?.kind, props.quote?.converted_order_ref] as const,
  (next, prev) => {
    if (isForbidden.value) return
    const [nextId, nextVersion, nextKind, nextOrderRef] = next
    const [prevId, prevVersion, prevKind, prevOrderRef] = prev ?? []
    const becameLocked = nextKind === 'staged_quote' || nextKind === 'negotiated_quote' || Boolean(nextOrderRef)
    const identityChanged = nextId !== prevId || nextVersion !== prevVersion || nextKind !== prevKind || nextOrderRef !== prevOrderRef

    if (prev === undefined) {
      syncDraftLinesFromProps()
      if (props.quote?.valid_until) validUntil.value = props.quote.valid_until
      return
    }

    if (identityChanged && (becameLocked || !isDirty.value)) {
      syncDraftLinesFromProps()
      validUntil.value = props.quote?.valid_until ?? ''
      selectedHistoryId.value = null
    }
  },
  { immediate: true },
)

watch(
  () => props.lines,
  () => {
    if (isForbidden.value || isDirty.value || isQuoteLocked.value) return
    if (props.error || props.errorStatus) return
    syncDraftLinesFromProps()
  },
  { deep: true },
)

function resolveLineUnitPriceMinor(row: EditableLineRow): { value: string | null | undefined; invalid: boolean } {
  if (!showPrice.value || !row.priceEdited) {
    if (row.originalUnitPriceMinor === null || row.originalUnitPriceMinor === undefined || row.originalUnitPriceMinor === '') {
      return { value: row.originalUnitPriceMinor, invalid: false }
    }
    const parsed = toQuoteMinorBigInt(row.originalUnitPriceMinor)
    if (parsed === null || parsed < 0n) return { value: undefined, invalid: true }
    return { value: parsed.toString(), invalid: false }
  }
  const trimmed = row.priceInput.trim()
  if (!trimmed) return { value: null, invalid: false }
  const minor = parseCatalogMajorToMinor(trimmed, activeCurrency.value)
  if (minor === null) return { value: undefined, invalid: true }
  return { value: minor, invalid: false }
}

function resolveLineDiscountMinor(row: EditableLineRow): { value: string | null | undefined; invalid: boolean } {
  if (!showDiscount.value || !row.discountEdited) {
    if (row.originalDiscountMinor === null || row.originalDiscountMinor === undefined || row.originalDiscountMinor === '') {
      return { value: row.originalDiscountMinor, invalid: false }
    }
    const parsed = toQuoteMinorBigInt(row.originalDiscountMinor)
    if (parsed === null || parsed < 0n) return { value: undefined, invalid: true }
    return { value: parsed.toString(), invalid: false }
  }
  const trimmed = row.discountInput.trim()
  if (!trimmed) return { value: null, invalid: false }
  const minor = parseCatalogMajorToMinor(trimmed, activeCurrency.value)
  if (minor === null) return { value: undefined, invalid: true }
  return { value: minor, invalid: false }
}

function resolveCatalogPriceMinor(row: EditableLineRow): string | null {
  if (!showPrice.value) return null
  const candidate = props.catalogPrices[row.variant_id] ?? row.catalogUnitPriceMinor
  const parsed = toQuoteMinorBigInt(candidate)
  if (parsed === null || parsed < 0n) return null
  return parsed.toString()
}

interface ComputedRowView {
  row: EditableLineRow
  lineMoney: ReturnType<typeof computeQuoteLineMoney>
  unitPriceMinor: string | null | undefined
  discountMinor: string | null | undefined
  catalogPriceMinor: string | null
  priceDrift: boolean
  priceDeltaMinor: string | null
  hasInvalidPriceInput: boolean
  hasInvalidDiscountInput: boolean
}

const computedRows = computed<ComputedRowView[]>(() => {
  if (isForbidden.value) return []
  return draftLines.value.map((row) => {
    const unitRes = resolveLineUnitPriceMinor(row)
    const discountRes = resolveLineDiscountMinor(row)
    const lineMoney = computeQuoteLineMoney({
      quantity: row.quantityInput,
      unit_price_minor: unitRes.invalid ? 'invalid' : unitRes.value,
      discount_minor: discountRes.invalid ? 'invalid' : discountRes.value,
    })
    const catalogPriceMinor = resolveCatalogPriceMinor(row)
    const priceDrift =
      showPrice.value && !unitRes.invalid && hasQuotePriceDrift(unitRes.value, catalogPriceMinor)
    const priceDeltaMinor = priceDrift ? computePriceDeltaMinor(unitRes.value, catalogPriceMinor) : null
    return {
      row,
      lineMoney,
      unitPriceMinor: unitRes.value,
      discountMinor: discountRes.value,
      catalogPriceMinor,
      priceDrift,
      priceDeltaMinor,
      hasInvalidPriceInput: unitRes.invalid,
      hasInvalidDiscountInput: discountRes.invalid,
    }
  })
})

const driftedRows = computed(() => computedRows.value.filter((item) => item.priceDrift))

const historyDisplayedLines = computed(() => {
  const version = inspectedHistoryVersion.value
  if (!version) return []
  return (version.lines ?? []).map((line) => ({
    line,
    money: computeQuoteLineMoney(line),
  }))
})

const activeTotals = computed(() => {
  if (isForbidden.value) {
    return {
      subtotalMinor: '0',
      discountMinor: '0',
      totalMinor: '0',
      hasAnyPrice: false,
      hasIncompletePrices: false,
      hasInvalidValues: false,
    }
  }
  if (isViewingHistory.value && inspectedHistoryVersion.value) {
    const version = inspectedHistoryVersion.value
    if (version.lines && version.lines.length > 0) {
      return computeQuoteTotals(version.lines)
    }
    const serverTotal = toQuoteMinorBigInt(version.total_minor)
    const serverSubtotal = toQuoteMinorBigInt(version.subtotal_minor) ?? serverTotal
    const serverDiscount = toQuoteMinorBigInt(version.discount_minor) ?? 0n
    if (serverTotal !== null && serverSubtotal !== null) {
      return {
        subtotalMinor: serverSubtotal.toString(),
        discountMinor: serverDiscount.toString(),
        totalMinor: serverTotal.toString(),
        hasAnyPrice: true,
        hasIncompletePrices: false,
        hasInvalidValues: false,
      }
    }
    return {
      subtotalMinor: '0',
      discountMinor: '0',
      totalMinor: '0',
      hasAnyPrice: false,
      hasIncompletePrices: true,
      hasInvalidValues: false,
    }
  }

  // Confirmed/locked quote keeps its immutable server total even if catalog price changes
  if (isQuoteLocked.value && props.quote?.total_minor !== undefined && props.quote?.total_minor !== null) {
    const serverTotal = toQuoteMinorBigInt(props.quote.total_minor)
    const serverSubtotal = toQuoteMinorBigInt(props.quote.subtotal_minor)
    const serverDiscount = toQuoteMinorBigInt(props.quote.discount_minor)
    if (serverTotal !== null) {
      const fromLines = computeQuoteTotals(
        computedRows.value.map((item) => ({
          quantity: item.row.quantityInput,
          unit_price_minor: item.hasInvalidPriceInput ? 'invalid' : item.unitPriceMinor,
          discount_minor: item.hasInvalidDiscountInput ? 'invalid' : item.discountMinor,
        })),
      )
      return {
        subtotalMinor: serverSubtotal !== null ? serverSubtotal.toString() : fromLines.subtotalMinor,
        discountMinor: serverDiscount !== null ? serverDiscount.toString() : fromLines.discountMinor,
        totalMinor: serverTotal.toString(),
        hasAnyPrice: true,
        hasIncompletePrices: false,
        hasInvalidValues: false,
      }
    }
  }

  return computeQuoteTotals(
    computedRows.value.map((item) => ({
      quantity: item.row.quantityInput,
      unit_price_minor: item.hasInvalidPriceInput ? 'invalid' : item.unitPriceMinor,
      discount_minor: item.hasInvalidDiscountInput ? 'invalid' : item.discountMinor,
    })),
  )
})

const statusLabel = computed(() => {
  const target = inspectedHistoryVersion.value ?? props.quote
  if (!target?.id) return 'Черновик'
  if (target.converted_order_ref) return 'Заказ создан'
  if (target.kind === 'negotiated_quote') return isExpired.value ? 'Истекло' : 'Согласовано'
  if (target.kind === 'staged_quote') return 'На согласовании'
  return 'Запрошено'
})

const statusTagType = computed<'success' | 'error' | 'warning' | 'info' | 'default'>(() => {
  const target = inspectedHistoryVersion.value ?? props.quote
  if (!target?.id) return 'default'
  if (target.converted_order_ref) return 'success'
  if (target.kind === 'negotiated_quote') return isExpired.value ? 'error' : 'success'
  if (target.kind === 'staged_quote') return 'warning'
  return 'info'
})

const serverAlertType = computed<'error' | 'warning'>(() =>
  props.errorStatus === 409 ? 'warning' : 'error',
)

const serverAlertMessage = computed(() => {
  if (props.errorStatus === 403) {
    return props.error || 'Доступ к предложению запрещён (403). Обратитесь к администратору.'
  }
  if (props.errorStatus === 409) {
    return props.error || 'Версия предложения или цены изменились. Проверьте состав и повторите действие.'
  }
  if (props.errorStatus === 422) {
    return props.error || 'Некорректные данные предложения. Исправьте отмеченные поля.'
  }
  return props.error
})

const canRetryError = computed(
  () => Boolean(props.error) && !isForbidden.value && (props.errorStatus === 0 || props.errorStatus === 409 || props.errorStatus === null),
)

const mergedFieldError = (key: string): string | null => {
  if (localFieldErrors.value[key]) return localFieldErrors.value[key]
  const serverList = props.fieldErrors[key]
  return serverList && serverList.length > 0 ? (serverList[0] ?? null) : null
}

function formatMinor(value: string | number | bigint | null | undefined): string {
  if (value === null || value === undefined || value === '') return '—'
  if (typeof value === 'bigint') return formatCatalogMinor(value.toString(), activeCurrency.value)
  return formatCatalogMinor(value, activeCurrency.value)
}

function toggleLineExpand(lineId: string): void {
  expandedLineIds.value = {
    ...expandedLineIds.value,
    [lineId]: !expandedLineIds.value[lineId],
  }
}

function markLineEdited(row: EditableLineRow, field: 'name' | 'quantity' | 'unit' | 'kind' | 'price' | 'discount', value: string): void {
  if (!canModifyLines.value) return
  if (field === 'name') row.name = value
  else if (field === 'quantity') row.quantityInput = value
  else if (field === 'unit') row.unit = value
  else if (field === 'kind') row.kind = (value as QuoteLineKind) || 'physical'
  else if (field === 'price') {
    row.priceInput = value
    row.priceEdited = true
  } else if (field === 'discount') {
    row.discountInput = value
    row.discountEdited = true
  }
  isDirty.value = true
  localError.value = null
}

function removeLine(lineId: string): void {
  if (!canModifyLines.value) return
  draftLines.value = draftLines.value.filter((row) => row.line_id !== lineId)
  isDirty.value = true
  localError.value = null
}

function handleNewLineKindChange(kind: string | null): void {
  const nextKind = (kind as QuoteLineKind) || 'physical'
  newLine.kind = nextKind
  if (!newLine.unit.trim() || newLine.unit === 'шт' || newLine.unit === 'усл') {
    newLine.unit = nextKind === 'service' ? 'усл' : 'шт'
  }
}

function addDraftLine(): void {
  if (!canModifyLines.value) return
  const errs: Record<string, string> = {}
  const trimmedName = newLine.name.trim()
  if (!trimmedName) {
    errs['new.name'] = 'Укажите название позиции'
  }
  const qty = parsePositiveIntegerQty(newLine.quantityInput)
  if (qty === null) {
    errs['new.quantity'] = 'Количество должно быть целым положительным числом (без дроби)'
  }

  let unitPriceMinor: string | null = null
  if (showPrice.value && newLine.priceInput.trim()) {
    const parsedPrice = parseCatalogMajorToMinor(newLine.priceInput, activeCurrency.value)
    if (parsedPrice === null) {
      errs['new.price'] = 'Некорректный формат цены'
    } else {
      unitPriceMinor = parsedPrice
    }
  }

  let discountMinor: string | null = null
  if (showDiscount.value && newLine.discountInput.trim()) {
    const parsedDiscount = parseCatalogMajorToMinor(newLine.discountInput, activeCurrency.value)
    if (parsedDiscount === null) {
      errs['new.discount'] = 'Некорректный формат скидки'
    } else {
      discountMinor = parsedDiscount
    }
  }

  if (qty !== null && unitPriceMinor !== null && discountMinor !== null) {
    if (BigInt(discountMinor) > BigInt(unitPriceMinor) * qty) {
      errs['new.discount'] = 'Скидка не может превышать стоимость строки'
    }
  }

  if (Object.keys(errs).length > 0) {
    localFieldErrors.value = { ...localFieldErrors.value, ...errs }
    localError.value = 'Исправьте ошибки в новой позиции перед добавлением.'
    return
  }

  lineSeq += 1
  const lineId = `draft-line-${lineSeq}`
  const variantId = newLine.variantId.trim() || `var-${lineSeq}`
  const row: EditableLineRow = {
    line_id: lineId,
    variant_id: variantId,
    name: trimmedName,
    kind: newLine.kind,
    quantityInput: qty!.toString(),
    unit: newLine.unit.trim() || (newLine.kind === 'service' ? 'усл' : 'шт'),
    priceInput: unitPriceMinor !== null ? formatCatalogMinorForInput(unitPriceMinor, activeCurrency.value) : '',
    discountInput: discountMinor !== null ? formatCatalogMinorForInput(discountMinor, activeCurrency.value) : '',
    originalUnitPriceMinor: unitPriceMinor,
    originalDiscountMinor: discountMinor,
    catalogUnitPriceMinor: props.catalogPrices[variantId] ?? null,
    priceEdited: unitPriceMinor !== null,
    discountEdited: discountMinor !== null,
  }
  draftLines.value = [...draftLines.value, row]
  isDirty.value = true
  localError.value = null
  localFieldErrors.value = {}
  resetNewLine()
  newLineOpen.value = false
}

function buildValidatedLines(): QuoteLineDraft[] | null {
  const errs: Record<string, string> = {}
  const result: QuoteLineDraft[] = []

  if (draftLines.value.length === 0) {
    localFieldErrors.value = {}
    localError.value = 'Добавьте хотя бы одну позицию товара или услуги.'
    return null
  }

  computedRows.value.forEach((item, index) => {
    const prefix = `lines.${index}`
    const name = item.row.name.trim()
    if (!name) {
      errs[`${prefix}.name`] = 'Укажите название позиции'
    }
    const qtyBig = parsePositiveIntegerQty(item.row.quantityInput)
    if (qtyBig === null) {
      errs[`${prefix}.quantity`] = 'Количество должно быть целым числом >= 1 (дроби не поддерживаются)'
    } else if (qtyBig > BigInt(Number.MAX_SAFE_INTEGER)) {
      errs[`${prefix}.quantity`] = 'Количество превышает допустимый предел'
    }
    if (showPrice.value && item.hasInvalidPriceInput) {
      errs[`${prefix}.unit_price_minor`] = 'Некорректная цена'
    }
    if (showDiscount.value && item.hasInvalidDiscountInput) {
      errs[`${prefix}.discount_minor`] = 'Некорректная скидка'
    }
    if (showDiscount.value && item.lineMoney.discountExceedsSubtotal) {
      errs[`${prefix}.discount_minor`] = 'Скидка превышает стоимость позиции'
    }

    const line: QuoteLineDraft = {
      line_id: item.row.line_id,
      variant_id: item.row.variant_id,
      name,
      kind: item.row.kind,
      quantity: qtyBig !== null && qtyBig <= BigInt(Number.MAX_SAFE_INTEGER) ? Number(qtyBig) : 0,
      unit: item.row.unit.trim() || (item.row.kind === 'service' ? 'усл' : 'шт'),
    }

    if (item.unitPriceMinor !== undefined && !item.hasInvalidPriceInput) {
      line.unit_price_minor = item.unitPriceMinor
    }
    if (item.discountMinor !== undefined && !item.hasInvalidDiscountInput) {
      line.discount_minor = item.discountMinor
    }
    if (showPrice.value && item.catalogPriceMinor !== null) {
      line.catalog_unit_price_minor = item.catalogPriceMinor
    }
    result.push(line)
  })

  if (Object.keys(errs).length > 0) {
    localFieldErrors.value = errs
    localError.value = 'Исправьте ошибки в позициях перед сохранением.'
    return null
  }

  localFieldErrors.value = {}
  localError.value = null
  return result
}

function handleCreateQuote(): void {
  if (!canModifyLines.value) return
  const lines = buildValidatedLines()
  if (!lines) return
  emit('createQuote', {
    dealId: props.dealId,
    dealVersion: props.dealVersion,
    lines,
    currency: activeCurrency.value,
  })
}

function handleUpdateQuote(): void {
  if (!canModifyLines.value || !props.quote?.id) return
  const lines = buildValidatedLines()
  if (!lines) return
  emit('updateQuote', {
    quoteId: props.quote.id,
    dealId: props.dealId,
    dealVersion: props.dealVersion,
    lines,
    revisionToken: effectiveRevisionToken.value,
  })
}

function handleApplyCatalogPricesAndRecalculate(): void {
  if (!canModifyLines.value || !showPrice.value) return
  draftLines.value = draftLines.value.map((row) => {
    const candidate = props.catalogPrices[row.variant_id] ?? row.catalogUnitPriceMinor
    const parsed = toQuoteMinorBigInt(candidate)
    if (parsed === null || parsed < 0n) return row
    const minorStr = parsed.toString()
    return {
      ...row,
      priceInput: formatCatalogMinorForInput(minorStr, activeCurrency.value),
      originalUnitPriceMinor: minorStr,
      catalogUnitPriceMinor: minorStr,
      priceEdited: true,
    }
  })
  isDirty.value = true
  const lines = buildValidatedLines()
  if (lines) {
    emit('recalculateQuote', {
      quoteId: props.quote?.id,
      dealId: props.dealId,
      dealVersion: props.dealVersion,
      lines,
    })
  }
}

function handleStageQuote(): void {
  if (!props.quote?.id || isForbidden.value || props.busy) return
  if (driftedRows.value.length > 0 && showPrice.value) {
    localError.value = 'Обнаружено расхождение с ценами каталога. Пересчитайте предложение перед подготовкой версии.'
    return
  }
  const trimmedUntil = validUntil.value.trim()
  if (trimmedUntil && Number.isNaN(new Date(trimmedUntil).getTime())) {
    localFieldErrors.value = { valid_until: 'Укажите дату в корректном формате ISO-8601' }
    localError.value = 'Некорректный срок действия предложения.'
    return
  }
  localFieldErrors.value = {}
  localError.value = null
  emit('stageQuote', {
    quoteId: props.quote.id,
    validUntil: trimmedUntil || undefined,
    revisionToken: effectiveRevisionToken.value,
  })
}

function handleApproveQuote(): void {
  if (!props.quote?.id || !props.canApprove || isForbidden.value || props.busy) return
  emit('approveQuote', {
    quoteId: props.quote.id,
    revisionToken: effectiveRevisionToken.value,
  })
}

function handleConvertQuote(): void {
  if (!props.quote?.id || !props.canConvert || isExpired.value || isForbidden.value || props.busy) return
  emit('convertQuote', {
    quoteId: props.quote.id,
    revisionToken: effectiveRevisionToken.value,
  })
}

function handleRenegotiateQuote(): void {
  if (!props.quote?.id || isForbidden.value || props.busy) return
  const comment = renegotiateComment.value.trim()
  if (!comment) {
    localFieldErrors.value = { comment: 'Укажите причину перевыпуска' }
    return
  }
  localFieldErrors.value = {}
  emit('renegotiateQuote', {
    quoteId: props.quote.id,
    comment,
    revisionToken: effectiveRevisionToken.value,
  })
}

function selectHistory(version: QuoteVersionSummary): void {
  if (isForbidden.value) return
  selectedHistoryId.value = version.id
  emit('selectHistoryVersion', { quoteId: version.id, version: version.version })
}

function returnToCurrentVersion(): void {
  selectedHistoryId.value = null
}

function historyStatusLabel(item: QuoteVersionSummary): string {
  if (item.converted_order_ref) return 'Заказ создан'
  if (item.kind === 'negotiated_quote') return 'Согласовано'
  if (item.kind === 'staged_quote') return 'На согласовании'
  return 'Запрошено'
}
</script>

<template>
  <FxSheet
    :show="show"
    title="Предложение и заказ по сделке"
    :width="760"
    :busy="busy"
    :mode="canModifyLines ? 'edit' : 'view'"
    :dirty="isDirty && !isForbidden"
    @close="emit('close')"
  >
    <div class="commerce-quote-sheet" data-testid="commerce-quote-sheet">
      <FxAlert
        v-if="isForbidden"
        type="error"
        data-testid="quote-forbidden-alert"
      >
        {{ serverAlertMessage }}
      </FxAlert>

      <template v-else>
        <div v-if="loading" class="commerce-quote-sheet__loading" data-testid="quote-loading">
          <FxSpin size="small" />
          <FxText depth="3">Загрузка предложения…</FxText>
        </div>

        <template v-else>
          <FxFlex justify="space-between" align="center" :size="8" wrap>
            <FxFlex align="center" :size="8" wrap>
              <FxText strong data-testid="quote-deal-label">
                Сделка #{{ dealId.slice(0, 8) }} (v{{ dealVersion }})
              </FxText>
              <FxText v-if="inspectedHistoryVersion" depth="3" data-testid="quote-version-label">
                Версия v{{ inspectedHistoryVersion.version }}
                <template v-if="inspectedHistoryVersion.number"> · № {{ inspectedHistoryVersion.number }}</template>
              </FxText>
              <FxText v-else-if="quote?.version" depth="3" data-testid="quote-version-label">
                Версия v{{ quote.version }}
                <template v-if="quote?.number"> · № {{ quote.number }}</template>
              </FxText>
            </FxFlex>
            <FxTag :type="statusTagType" data-testid="quote-status-tag">
              {{ statusLabel }}
            </FxTag>
          </FxFlex>

          <FxAlert
            v-if="error"
            :type="serverAlertType"
            :retry-label="canRetryError ? 'Повторить' : ''"
            :retrying="busy"
            data-testid="quote-server-error"
            @retry="emit('retry')"
          >
            {{ serverAlertMessage }}
          </FxAlert>

          <FxAlert
            v-if="localError"
            type="error"
            data-testid="quote-local-error"
          >
            {{ localError }}
          </FxAlert>

          <FxAlert
            v-if="!showPrice"
            type="info"
            data-testid="quote-price-hidden-notice"
          >
            Цены и итоги скрыты политикой доступа. Вы можете проверять состав и количество.
          </FxAlert>

          <FxAlert
            v-if="isExpired && !isViewingHistory && quote?.kind === 'negotiated_quote'"
            type="warning"
            data-testid="quote-expired-alert"
          >
            Срок действия согласованного предложения истёк. Перевыпустите предложение перед созданием заказа.
          </FxAlert>

          <FxAlert
            v-if="isViewingHistory && inspectedHistoryVersion"
            type="info"
            data-testid="quote-history-banner"
          >
            Просмотр подтверждённой версии v{{ inspectedHistoryVersion.version }} из истории (только чтение).
            <template #actions>
              <FxButton size="small" secondary data-testid="quote-history-back" @click="returnToCurrentVersion">
                К текущей версии
              </FxButton>
            </template>
          </FxAlert>

          <FxAlert
            v-else-if="isQuoteLocked && quote?.id"
            type="info"
            data-testid="quote-locked-notice"
          >
            Версия зафиксирована (токен редакции: {{ effectiveRevisionToken }}).
            Изменение прайса в каталоге не меняет согласованную сумму.
          </FxAlert>

          <FxAlert
            v-if="showPrice && driftedRows.length > 0 && !isViewingHistory"
            type="warning"
            data-testid="quote-price-drift-alert"
          >
            Обнаружено расхождение с текущими ценами каталога ({{ driftedRows.length }} поз.).
            <template v-if="canModifyLines">
              Пересчитайте предложение перед подтверждением.
            </template>
            <template v-else>
              Согласованная версия остаётся неизменной; для новых цен перевыпустите предложение.
            </template>
            <template v-if="canModifyLines" #actions>
              <FxButton
                size="small"
                secondary
                :disabled="busy"
                data-testid="quote-recalculate-btn"
                @click="handleApplyCatalogPricesAndRecalculate"
              >
                Пересчитать по каталогу
              </FxButton>
            </template>
          </FxAlert>

          <div
            v-if="effectiveCustomerName || effectiveRequisites || quote?.price_list_name || quote?.converted_order_ref"
            class="commerce-quote-sheet__meta"
            data-testid="quote-meta"
          >
            <div v-if="effectiveCustomerName" class="commerce-quote-sheet__meta-item">
              <FxText depth="3">Клиент:</FxText>
              <FxText strong>{{ effectiveCustomerName }}</FxText>
            </div>
            <div v-if="effectiveRequisites" class="commerce-quote-sheet__meta-item">
              <FxText depth="3">Реквизиты:</FxText>
              <FxText>{{ effectiveRequisites }}</FxText>
            </div>
            <div v-if="quote?.price_list_name" class="commerce-quote-sheet__meta-item">
              <FxText depth="3">Прайс-лист:</FxText>
              <FxText>{{ quote.price_list_name }}</FxText>
            </div>
            <div v-if="(inspectedHistoryVersion?.converted_order_ref ?? quote?.converted_order_ref)" class="commerce-quote-sheet__meta-item">
              <FxText depth="3">Заказ:</FxText>
              <FxTag type="success" data-testid="quote-order-ref">
                {{ inspectedHistoryVersion?.converted_order_ref ?? quote?.converted_order_ref }}
              </FxTag>
            </div>
          </div>

          <section v-if="history.length > 0" class="commerce-quote-sheet__history" data-testid="quote-history">
            <FxText strong>История версий</FxText>
            <div class="commerce-quote-sheet__history-list">
              <button
                v-for="item in history"
                :key="item.id"
                type="button"
                class="commerce-quote-sheet__history-item"
                :class="{ 'is-active': selectedHistoryId === item.id }"
                :data-testid="`quote-history-item-${item.id}`"
                @click="selectHistory(item)"
              >
                <span class="commerce-quote-sheet__history-title">
                  v{{ item.version }}
                  <template v-if="item.number"> · № {{ item.number }}</template>
                </span>
                <FxTag type="default">{{ historyStatusLabel(item) }}</FxTag>
                <span
                  v-if="showPrice && item.total_minor !== undefined && item.total_minor !== null"
                  class="commerce-quote-sheet__history-total"
                >
                  {{ formatCatalogMinor(item.total_minor, item.currency) }}
                </span>
              </button>
            </div>
          </section>

          <section v-if="isViewingHistory" class="commerce-quote-sheet__lines" data-testid="quote-history-lines">
            <FxEmptyState
              v-if="historyDisplayedLines.length === 0"
              title="Состав версии не передан"
              description="Подтверждённая сумма зафиксирована в заголовке версии."
            />
            <div
              v-for="entry in historyDisplayedLines"
              :key="entry.line.line_id"
              class="commerce-quote-sheet__line"
              :data-testid="`quote-history-line-${entry.line.line_id}`"
            >
              <FxFlex justify="space-between" align="center" :size="8" wrap>
                <FxFlex align="center" :size="8" wrap>
                  <FxTag type="default">{{ KIND_LABELS[entry.line.kind ?? 'physical'] }}</FxTag>
                  <FxText strong>{{ entry.line.name }}</FxText>
                  <FxText depth="3">× {{ entry.line.quantity }} {{ entry.line.unit }}</FxText>
                </FxFlex>
                <FxFlex v-if="showPrice" align="center" :size="8">
                  <FxText v-if="entry.line.unit_price_minor !== undefined" depth="3">
                    {{ formatMinor(entry.line.unit_price_minor) }} / {{ entry.line.unit }}
                  </FxText>
                  <FxText v-if="entry.money.totalMinor !== null" strong>
                    {{ formatMinor(entry.money.totalMinor) }}
                  </FxText>
                </FxFlex>
              </FxFlex>
            </div>
          </section>

          <section v-else class="commerce-quote-sheet__lines-section">
            <FxFlex justify="space-between" align="center" :size="8" wrap>
              <FxText strong>Позиции ({{ draftLines.length }})</FxText>
              <FxButton
                v-if="canModifyLines"
                size="small"
                secondary
                data-testid="quote-toggle-add-line"
                @click="newLineOpen = !newLineOpen"
              >
                {{ newLineOpen ? 'Скрыть добавление' : 'Добавить позицию' }}
              </FxButton>
            </FxFlex>

            <div v-if="canModifyLines && newLineOpen" class="commerce-quote-sheet__add-form" data-testid="quote-add-line-form">
              <div class="commerce-quote-sheet__add-grid">
                <label class="commerce-quote-sheet__field">
                  <FxText depth="3">Тип</FxText>
                  <FxSelect
                    :value="newLine.kind"
                    :options="LINE_KIND_OPTIONS"
                    aria-label="Тип новой позиции"
                    data-testid="quote-new-line-kind"
                    @update:value="handleNewLineKindChange"
                  />
                </label>
                <label class="commerce-quote-sheet__field commerce-quote-sheet__field--wide">
                  <FxText depth="3">Название</FxText>
                  <FxInput
                    :value="newLine.name"
                    placeholder="Товар или услуга"
                    aria-label="Название новой позиции"
                    :status="mergedFieldError('new.name') ? 'error' : undefined"
                    data-testid="quote-new-line-name"
                    @update:value="(v) => (newLine.name = v)"
                  />
                  <span v-if="mergedFieldError('new.name')" class="commerce-quote-sheet__field-error">
                    {{ mergedFieldError('new.name') }}
                  </span>
                </label>
                <label class="commerce-quote-sheet__field">
                  <FxText depth="3">Кол-во</FxText>
                  <FxInput
                    :value="newLine.quantityInput"
                    placeholder="1"
                    aria-label="Количество новой позиции"
                    :status="mergedFieldError('new.quantity') ? 'error' : undefined"
                    data-testid="quote-new-line-qty"
                    @update:value="(v) => (newLine.quantityInput = v)"
                  />
                  <span v-if="mergedFieldError('new.quantity')" class="commerce-quote-sheet__field-error">
                    {{ mergedFieldError('new.quantity') }}
                  </span>
                </label>
                <label class="commerce-quote-sheet__field">
                  <FxText depth="3">Ед.</FxText>
                  <FxInput
                    :value="newLine.unit"
                    placeholder="шт"
                    aria-label="Единица измерения новой позиции"
                    data-testid="quote-new-line-unit"
                    @update:value="(v) => (newLine.unit = v)"
                  />
                </label>
                <label v-if="showPrice" class="commerce-quote-sheet__field">
                  <FxText depth="3">Цена ({{ activeCurrency }})</FxText>
                  <FxInput
                    :value="newLine.priceInput"
                    placeholder="0.00"
                    aria-label="Цена новой позиции"
                    :status="mergedFieldError('new.price') ? 'error' : undefined"
                    data-testid="quote-new-line-price"
                    @update:value="(v) => (newLine.priceInput = v)"
                  />
                  <span v-if="mergedFieldError('new.price')" class="commerce-quote-sheet__field-error">
                    {{ mergedFieldError('new.price') }}
                  </span>
                </label>
                <label v-if="showDiscount" class="commerce-quote-sheet__field">
                  <FxText depth="3">Скидка ({{ activeCurrency }})</FxText>
                  <FxInput
                    :value="newLine.discountInput"
                    placeholder="0.00"
                    aria-label="Скидка новой позиции"
                    :status="mergedFieldError('new.discount') ? 'error' : undefined"
                    data-testid="quote-new-line-discount"
                    @update:value="(v) => (newLine.discountInput = v)"
                  />
                  <span v-if="mergedFieldError('new.discount')" class="commerce-quote-sheet__field-error">
                    {{ mergedFieldError('new.discount') }}
                  </span>
                </label>
              </div>
              <FxFlex justify="flex-end" :size="8">
                <FxButton size="small" secondary @click="newLineOpen = false">Отмена</FxButton>
                <FxButton size="small" type="primary" data-testid="quote-add-line-submit" @click="addDraftLine">
                  Добавить в предложение
                </FxButton>
              </FxFlex>
            </div>

            <FxEmptyState
              v-if="computedRows.length === 0"
              title="Позиций пока нет"
              description="Добавьте товары или услуги, чтобы сформировать коммерческое предложение."
            />

            <div v-else class="commerce-quote-sheet__lines" data-testid="quote-lines">
              <div
                v-for="(item, index) in computedRows"
                :key="item.row.line_id"
                class="commerce-quote-sheet__line"
                :class="{ 'has-drift': item.priceDrift }"
                :data-testid="`quote-line-${item.row.line_id}`"
              >
                <div class="commerce-quote-sheet__line-summary">
                  <div class="commerce-quote-sheet__line-main">
                    <FxTag type="default">{{ KIND_LABELS[item.row.kind] }}</FxTag>
                    <FxText strong>{{ item.row.name || 'Без названия' }}</FxText>
                    <FxText depth="3">× {{ item.row.quantityInput }} {{ item.row.unit }}</FxText>
                  </div>

                  <div class="commerce-quote-sheet__line-right">
                    <template v-if="showPrice">
                      <span
                        v-if="item.priceDrift && item.catalogPriceMinor !== null"
                        class="commerce-quote-sheet__drift"
                        :data-testid="`quote-price-drift-${item.row.line_id}`"
                      >
                        <FxText depth="3">Было: {{ formatMinor(item.unitPriceMinor) }}</FxText>
                        <FxTag type="warning">Стало: {{ formatMinor(item.catalogPriceMinor) }}</FxTag>
                        <FxText v-if="item.priceDeltaMinor !== null" depth="3">
                          ({{ BigInt(item.priceDeltaMinor) > 0n ? '+' : '' }}{{ formatMinor(item.priceDeltaMinor) }})
                        </FxText>
                      </span>
                      <FxText
                        v-if="item.lineMoney.totalMinor !== null"
                        strong
                        :data-testid="`quote-line-total-${item.row.line_id}`"
                      >
                        {{ formatMinor(item.lineMoney.totalMinor) }}
                      </FxText>
                      <FxText
                        v-else-if="item.unitPriceMinor !== undefined && item.unitPriceMinor !== null && !item.hasInvalidPriceInput"
                        strong
                      >
                        {{ formatMinor(item.unitPriceMinor) }}
                      </FxText>
                    </template>

                    <FxButton
                      v-if="canModifyLines"
                      size="small"
                      quaternary
                      :aria-expanded="Boolean(expandedLineIds[item.row.line_id])"
                      :data-testid="`quote-line-toggle-${item.row.line_id}`"
                      @click="toggleLineExpand(item.row.line_id)"
                    >
                      {{ expandedLineIds[item.row.line_id] ? 'Свернуть' : 'Изменить' }}
                    </FxButton>
                    <FxButton
                      v-if="canModifyLines"
                      size="small"
                      quaternary
                      type="error"
                      :aria-label="`Удалить ${item.row.name}`"
                      :data-testid="`quote-line-remove-${item.row.line_id}`"
                      @click="removeLine(item.row.line_id)"
                    >
                      Удалить
                    </FxButton>
                  </div>
                </div>

                <div
                  v-if="canModifyLines && expandedLineIds[item.row.line_id]"
                  class="commerce-quote-sheet__line-editor"
                  :data-testid="`quote-line-editor-${item.row.line_id}`"
                >
                  <label class="commerce-quote-sheet__field">
                    <FxText depth="3">Тип</FxText>
                    <FxSelect
                      :value="item.row.kind"
                      :options="LINE_KIND_OPTIONS"
                      :aria-label="`Тип позиции ${index + 1}`"
                      :data-testid="`quote-line-kind-${item.row.line_id}`"
                      @update:value="(v) => markLineEdited(item.row, 'kind', v ?? 'physical')"
                    />
                  </label>
                  <label class="commerce-quote-sheet__field commerce-quote-sheet__field--wide">
                    <FxText depth="3">Название</FxText>
                    <FxInput
                      :value="item.row.name"
                      :aria-label="`Название позиции ${index + 1}`"
                      :status="mergedFieldError(`lines.${index}.name`) ? 'error' : undefined"
                      :data-testid="`quote-line-name-${item.row.line_id}`"
                      @update:value="(v) => markLineEdited(item.row, 'name', v)"
                    />
                    <span v-if="mergedFieldError(`lines.${index}.name`)" class="commerce-quote-sheet__field-error">
                      {{ mergedFieldError(`lines.${index}.name`) }}
                    </span>
                  </label>
                  <label class="commerce-quote-sheet__field">
                    <FxText depth="3">Количество</FxText>
                    <FxInput
                      :value="item.row.quantityInput"
                      :aria-label="`Количество позиции ${index + 1}`"
                      :status="item.lineMoney.invalidQuantity || mergedFieldError(`lines.${index}.quantity`) ? 'error' : undefined"
                      :data-testid="`quote-line-qty-${item.row.line_id}`"
                      @update:value="(v) => markLineEdited(item.row, 'quantity', v)"
                    />
                    <span v-if="mergedFieldError(`lines.${index}.quantity`)" class="commerce-quote-sheet__field-error">
                      {{ mergedFieldError(`lines.${index}.quantity`) }}
                    </span>
                  </label>
                  <label class="commerce-quote-sheet__field">
                    <FxText depth="3">Ед.</FxText>
                    <FxInput
                      :value="item.row.unit"
                      :aria-label="`Единица измерения позиции ${index + 1}`"
                      :data-testid="`quote-line-unit-${item.row.line_id}`"
                      @update:value="(v) => markLineEdited(item.row, 'unit', v)"
                    />
                  </label>
                  <label v-if="showPrice" class="commerce-quote-sheet__field">
                    <FxText depth="3">Цена ({{ activeCurrency }})</FxText>
                    <FxInput
                      :value="item.row.priceInput"
                      :aria-label="`Цена позиции ${index + 1}`"
                      :status="item.hasInvalidPriceInput || mergedFieldError(`lines.${index}.unit_price_minor`) ? 'error' : undefined"
                      :data-testid="`quote-line-price-${item.row.line_id}`"
                      @update:value="(v) => markLineEdited(item.row, 'price', v)"
                    />
                    <span v-if="mergedFieldError(`lines.${index}.unit_price_minor`)" class="commerce-quote-sheet__field-error">
                      {{ mergedFieldError(`lines.${index}.unit_price_minor`) }}
                    </span>
                  </label>
                  <label v-if="showDiscount" class="commerce-quote-sheet__field">
                    <FxText depth="3">Скидка ({{ activeCurrency }})</FxText>
                    <FxInput
                      :value="item.row.discountInput"
                      :aria-label="`Скидка позиции ${index + 1}`"
                      :status="item.hasInvalidDiscountInput || item.lineMoney.discountExceedsSubtotal || mergedFieldError(`lines.${index}.discount_minor`) ? 'error' : undefined"
                      :data-testid="`quote-line-discount-${item.row.line_id}`"
                      @update:value="(v) => markLineEdited(item.row, 'discount', v)"
                    />
                    <span v-if="mergedFieldError(`lines.${index}.discount_minor`)" class="commerce-quote-sheet__field-error">
                      {{ mergedFieldError(`lines.${index}.discount_minor`) }}
                    </span>
                  </label>
                </div>
              </div>
            </div>
          </section>

          <div
            v-if="showPrice && (activeTotals.hasAnyPrice || !activeTotals.hasIncompletePrices)"
            class="commerce-quote-sheet__totals"
            data-testid="quote-totals"
          >
            <FxFlex v-if="showDiscount && BigInt(activeTotals.discountMinor) > 0n" justify="space-between" align="center" :size="8">
              <FxText depth="3">Подытог</FxText>
              <FxText data-testid="quote-subtotal">{{ formatMinor(activeTotals.subtotalMinor) }}</FxText>
            </FxFlex>
            <FxFlex v-if="showDiscount && BigInt(activeTotals.discountMinor) > 0n" justify="space-between" align="center" :size="8">
              <FxText depth="3">Скидка</FxText>
              <FxText data-testid="quote-discount">−{{ formatMinor(activeTotals.discountMinor) }}</FxText>
            </FxFlex>
            <FxFlex justify="space-between" align="center" :size="8">
              <FxText strong>Итого</FxText>
              <FxText strong data-testid="quote-total">
                {{ activeTotals.hasInvalidValues ? '—' : formatMinor(activeTotals.totalMinor) }}
              </FxText>
            </FxFlex>
          </div>

          <template v-if="!isViewingHistory">
            <FxFlex v-if="quote?.kind === 'quote_request'" :size="8" align="center" wrap>
              <FxInput
                v-model:value="validUntil"
                placeholder="Действительно до (ISO-8601)"
                aria-label="Действительно до"
                :status="mergedFieldError('valid_until') ? 'error' : undefined"
                data-testid="quote-valid-until-input"
              />
              <FxButton
                size="small"
                :disabled="busy || driftedRows.length > 0"
                data-testid="quote-stage-btn"
                @click="handleStageQuote"
              >
                Подготовить версию
              </FxButton>
            </FxFlex>
            <span v-if="mergedFieldError('valid_until')" class="commerce-quote-sheet__field-error">
              {{ mergedFieldError('valid_until') }}
            </span>

            <FxFlex v-if="quote?.kind === 'negotiated_quote' && !quote.converted_order_ref" :size="8" align="center" wrap>
              <FxInput
                v-model:value="renegotiateComment"
                placeholder="Причина перевыпуска"
                aria-label="Причина перевыпуска"
                :status="mergedFieldError('comment') ? 'error' : undefined"
                data-testid="quote-renegotiate-input"
              />
              <FxButton
                size="small"
                secondary
                :disabled="busy || !renegotiateComment.trim()"
                data-testid="quote-renegotiate-btn"
                @click="handleRenegotiateQuote"
              >
                Перевыпустить
              </FxButton>
            </FxFlex>
            <span v-if="mergedFieldError('comment')" class="commerce-quote-sheet__field-error">
              {{ mergedFieldError('comment') }}
            </span>

            <FxFlex justify="flex-end" :size="8" wrap class="commerce-quote-sheet__actions">
              <FxButton
                v-if="!quote?.id && canModifyLines"
                type="primary"
                :disabled="busy || draftLines.length === 0"
                data-testid="quote-create-btn"
                @click="handleCreateQuote"
              >
                Сформировать предложение
              </FxButton>
              <FxButton
                v-if="quote?.id && quote.kind === 'quote_request' && canModifyLines && isDirty"
                secondary
                :disabled="busy || draftLines.length === 0"
                data-testid="quote-save-btn"
                @click="handleUpdateQuote"
              >
                Сохранить изменения
              </FxButton>
              <FxButton
                v-if="quote?.kind === 'staged_quote' && canApprove"
                type="primary"
                :disabled="busy"
                data-testid="quote-approve-btn"
                @click="handleApproveQuote"
              >
                Согласовать предложение
              </FxButton>
              <FxButton
                v-if="quote?.kind === 'negotiated_quote' && !quote.converted_order_ref && canConvert"
                type="primary"
                :disabled="busy || isExpired"
                data-testid="quote-convert-btn"
                @click="handleConvertQuote"
              >
                Создать заказ
              </FxButton>
            </FxFlex>
          </template>
        </template>
      </template>
    </div>

    <template v-if="!isForbidden && showPrice" #footer>
      <div class="commerce-quote-sheet__sticky-footer" data-testid="quote-sticky-footer">
        <FxText depth="3">Итого ({{ activeCurrency }})</FxText>
        <FxText strong data-testid="quote-sticky-total">
          {{ activeTotals.hasInvalidValues ? '—' : formatMinor(activeTotals.totalMinor) }}
        </FxText>
      </div>
    </template>
  </FxSheet>
</template>

<style scoped>
.commerce-quote-sheet {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm, 12px);
}

.commerce-quote-sheet__loading {
  display: flex;
  align-items: center;
  gap: var(--spacing-xs, 8px);
  padding: var(--spacing-md, 16px) 0;
}

.commerce-quote-sheet__meta {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs, 8px) var(--spacing-md, 16px);
  padding: var(--spacing-xs, 8px) var(--spacing-sm, 12px);
  border-radius: var(--radius-md, 8px);
  background: var(--color-bg-subtle);
  border: 1px solid var(--color-border);
}

.commerce-quote-sheet__meta-item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.commerce-quote-sheet__history {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-2xs, 6px);
}

.commerce-quote-sheet__history-list {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs, 8px);
}

.commerce-quote-sheet__history-item {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 10px;
  border-radius: var(--radius-md, 8px);
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  cursor: pointer;
}

.commerce-quote-sheet__history-item.is-active {
  border-color: var(--color-action-primary);
  background: color-mix(in srgb, var(--color-action-primary) 10%, var(--color-bg-elevated));
}

.commerce-quote-sheet__history-total {
  font-variant-numeric: tabular-nums;
  font-weight: 600;
}

.commerce-quote-sheet__lines-section,
.commerce-quote-sheet__lines {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs, 8px);
}

.commerce-quote-sheet__add-form {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs, 8px);
  padding: var(--spacing-sm, 12px);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md, 8px);
  background: var(--color-bg-subtle);
}

.commerce-quote-sheet__add-grid,
.commerce-quote-sheet__line-editor {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
  gap: var(--spacing-xs, 8px);
}

.commerce-quote-sheet__field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.commerce-quote-sheet__field--wide {
  grid-column: span 2;
}

.commerce-quote-sheet__field-error {
  color: var(--color-status-danger, #c62828);
  font-size: var(--text-xs, 12px);
}

.commerce-quote-sheet__line {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs, 8px);
  padding: var(--spacing-xs, 8px) var(--spacing-sm, 12px);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md, 8px);
  background: var(--color-bg-elevated);
}

.commerce-quote-sheet__line.has-drift {
  border-color: var(--color-status-warning, #ed6c02);
}

.commerce-quote-sheet__line-summary {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--spacing-xs, 8px);
}

.commerce-quote-sheet__line-main,
.commerce-quote-sheet__line-right,
.commerce-quote-sheet__drift {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.commerce-quote-sheet__line-editor {
  padding-top: var(--spacing-xs, 8px);
  border-top: 1px solid var(--color-border);
}

.commerce-quote-sheet__totals {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: var(--spacing-sm, 12px);
  border-radius: var(--radius-md, 8px);
  background: var(--color-bg-subtle);
  border: 1px solid var(--color-border);
  font-variant-numeric: tabular-nums;
}

.commerce-quote-sheet__sticky-footer {
  display: flex;
  width: 100%;
  justify-content: space-between;
  align-items: center;
  gap: var(--spacing-xs, 8px);
  font-variant-numeric: tabular-nums;
}

@media (max-width: 767px) {
  .commerce-quote-sheet__field--wide {
    grid-column: span 1;
  }

  .commerce-quote-sheet__line-summary {
    flex-direction: column;
    align-items: flex-start;
  }

  .commerce-quote-sheet__line-right {
    width: 100%;
    justify-content: space-between;
  }
}
</style>
