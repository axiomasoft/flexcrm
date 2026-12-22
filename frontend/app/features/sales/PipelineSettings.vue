<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxCheckbox, FxFlex, FxInput, FxSelect, FxSwitch, FxTag, FxText } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'
import {
  extractSalesValidationDetails,
  getSalesErrorMessage,
  isSalesAbortError,
  isSalesConflict,
  isSalesForbidden,
  isSalesNetworkError,
  isSalesUnprocessable,
  newSalesIdempotencyKey,
  type SalesApi,
  type SalesForecastCategory,
  type SalesLostReasonOption,
  type SalesLostReasonScope,
  type SalesSavedViewVisibility,
  type SalesStageSemantics,
  type SavedViewItem,
} from './ClientPicker.vue'
import type { DealStageSummary } from './DealPanel.vue'

type SettingsTab = 'stages' | 'lost-reasons' | 'views' | 'preview'

interface StageDraft {
  name: string
  sortOrder: string
  requiredFields: string[]
}

interface LostReasonDraft {
  name: string
  entityScope: SalesLostReasonScope
  isActive: boolean
}

interface FieldOption {
  key: string
  label: string
}

const DEFAULT_REQUIRED_FIELD_OPTIONS: FieldOption[] = [
  { key: 'title', label: 'Название сделки' },
  { key: 'amount_minor', label: 'Сумма' },
  { key: 'currency', label: 'Валюта' },
  { key: 'owner_id', label: 'Ответственный' },
  { key: 'contact_id', label: 'Контакт' },
  { key: 'crm_company_id', label: 'Компания' },
]

const DEFAULT_VIEW_COLUMNS: FieldOption[] = [
  { key: 'title', label: 'Название' },
  { key: 'stage_id', label: 'Стадия' },
  { key: 'amount_minor', label: 'Сумма' },
  { key: 'currency', label: 'Валюта' },
  { key: 'status', label: 'Статус' },
  { key: 'owner_id', label: 'Ответственный' },
  { key: 'updated_at', label: 'Обновлено' },
]

const SEMANTICS_OPTIONS: { value: SalesStageSemantics; label: string }[] = [
  { value: 'open', label: 'В работе' },
  { value: 'won', label: 'Успех (выиграна)' },
  { value: 'lost', label: 'Проигрыш' },
]

const FORECAST_OPTIONS: { value: Exclude<SalesForecastCategory, 'closed_won'>; label: string }[] = [
  { value: 'pipeline', label: 'Воронка' },
  { value: 'best_case', label: 'Оптимистичный' },
  { value: 'commit', label: 'Подтверждённый' },
  { value: 'omitted', label: 'Исключён' },
]

const LOST_REASON_SCOPE_OPTIONS: { value: SalesLostReasonScope; label: string }[] = [
  { value: 'deal', label: 'Сделки' },
  { value: 'lead', label: 'Лиды' },
  { value: 'request', label: 'Обращения' },
  { value: 'all', label: 'Все' },
]

const props = withDefaults(
  defineProps<{
    stages: DealStageSummary[]
    lostReasons?: SalesLostReasonOption[]
    savedViews?: SavedViewItem[]
    pipelineId?: string
    entityType?: string
    activeViewId?: string | null
    canManagePipeline: boolean
    canManageSharedViews?: boolean
    availableFields?: FieldOption[]
    api?: SalesApi
    busy?: boolean
    error?: string | null
    validationDetails?: string[]
    forbidden?: boolean
  }>(),
  {
    lostReasons: () => [],
    savedViews: () => [],
    pipelineId: undefined,
    entityType: 'sales.deal',
    activeViewId: null,
    canManageSharedViews: false,
    availableFields: () => [],
    api: undefined,
    busy: false,
    error: null,
    validationDetails: () => [],
    forbidden: false,
  },
)

const emit = defineEmits<{
  close: []
  refresh: []
  updateStage: [
    payload: {
      stageId: string
      name: string
      sortOrder: number
      requiredFields: string[]
      ifMatch?: string
      idempotencyKey: string
    },
  ]
  createStage: [
    payload: {
      pipelineId: string
      name: string
      code: string
      semantics: SalesStageSemantics
      winProbability: number
      defaultForecastCategory: Exclude<SalesForecastCategory, 'closed_won'>
      sortOrder: number
      requiredFields: string[]
      idempotencyKey: string
    },
  ]
  deleteStage: [
    payload: {
      stageId: string
      targetStageId?: string
      dealCount: number
      idempotencyKey: string
    },
  ]
  reorderStages: [
    payload: {
      stageId: string
      direction: 'up' | 'down'
      updates: Array<{ stageId: string; sortOrder: number; idempotencyKey: string }>
    },
  ]
  createLostReason: [
    payload: {
      name: string
      code: string
      entityScope: SalesLostReasonScope
      sortOrder: number
      idempotencyKey: string
    },
  ]
  updateLostReason: [
    payload: {
      reasonId: string
      name: string
      entityScope: SalesLostReasonScope
      isActive: boolean
      idempotencyKey: string
    },
  ]
  deleteLostReason: [
    payload: {
      reasonId: string
      idempotencyKey: string
    },
  ]
  createSavedView: [
    payload: {
      title: string
      entityType: string
      visibility: SalesSavedViewVisibility
      displayFields: string[]
      idempotencyKey: string
    },
  ]
  selectSavedView: [viewId: string | null]
  deleteSavedView: [
    payload: {
      viewId: string
      idempotencyKey: string
    },
  ]
}>()

const session = useSessionStore()
let scopeController = new AbortController()

const activeTab = ref<SettingsTab>(props.canManagePipeline && !props.forbidden ? 'stages' : 'views')

// Permission & error state (fail-closed)
const pipelineForbidden = ref(false)
const viewsForbidden = ref(false)
const localError = ref<string | null>(null)
const localErrorStatus = ref<number | null>(null)
const localValidationDetails = ref<string[]>([])
const localSuccess = ref<string | null>(null)
const retryAction = ref<(() => void) | null>(null)

// In-flight double-click guards
const savingStageId = ref<string | null>(null)
const reorderingStageId = ref<string | null>(null)
const creatingStage = ref(false)
const deletingStageId = ref<string | null>(null)
const savingReasonId = ref<string | null>(null)
const creatingReason = ref(false)
const deletingReasonId = ref<string | null>(null)
const creatingView = ref(false)
const deletingViewId = ref<string | null>(null)

// Drafts (preserved on 409 / 422 / network errors, wiped on queryScope change or 403)
const stageDrafts = ref<Record<string, StageDraft>>({})
const newStageName = ref('')
const newStageCode = ref('')
const newStageSemantics = ref<SalesStageSemantics>('open')
const newStageProbability = ref('50')
const newStageForecast = ref<Exclude<SalesForecastCategory, 'closed_won'>>('pipeline')
const newStageRequiredFields = ref<string[]>([])
const newStageError = ref<string | null>(null)

const pendingDeleteStage = ref<DealStageSummary | null>(null)
const deleteTargetStageId = ref<string | null>(null)
const deleteStageError = ref<string | null>(null)

const reasonDrafts = ref<Record<string, LostReasonDraft>>({})
const newReasonName = ref('')
const newReasonCode = ref('')
const newReasonScope = ref<SalesLostReasonScope>('deal')
const newReasonSortOrder = ref('10')
const newReasonError = ref<string | null>(null)
const pendingDeleteReasonId = ref<string | null>(null)

const newViewTitle = ref('')
const newViewVisibility = ref<SalesSavedViewVisibility>('private')
const selectedViewColumns = ref<string[]>(['title', 'stage_id', 'amount_minor', 'currency', 'status'])
const newViewError = ref<string | null>(null)
const pendingDeleteViewId = ref<string | null>(null)

const effectiveCanManagePipeline = computed(
  () => props.canManagePipeline && !props.forbidden && !pipelineForbidden.value,
)

const effectiveCanShareViews = computed(
  () =>
    (props.canManageSharedViews === true || props.canManagePipeline) &&
    !props.forbidden &&
    !viewsForbidden.value,
)

const fieldOptions = computed<FieldOption[]>(() =>
  props.availableFields.length > 0 ? props.availableFields : DEFAULT_REQUIRED_FIELD_OPTIONS,
)

const sortedStages = computed<DealStageSummary[]>(() =>
  [...props.stages].sort((a, b) => a.sort_order - b.sort_order || a.name.localeCompare(b.name)),
)

const deleteTargetOptions = computed<{ value: string; label: string }[]>(() => {
  const target = pendingDeleteStage.value
  if (!target) return []
  return sortedStages.value
    .filter((s) => s.id !== target.id)
    .map((s) => ({ value: s.id, label: `${s.name} (${s.deal_count} сделок)` }))
})

const visibilityOptions = computed<{ value: SalesSavedViewVisibility; label: string }[]>(() => {
  const options: { value: SalesSavedViewVisibility; label: string }[] = [
    { value: 'private', label: 'Личное (только для меня)' },
  ]
  if (effectiveCanShareViews.value) {
    options.push({ value: 'shared', label: 'Общее (для команды)' })
  }
  return options
})

const resolvedPipelineId = computed<string>(
  () => props.pipelineId || sortedStages.value[0]?.pipeline_id || '',
)

const displayError = computed<string | null>(() => localError.value ?? props.error ?? null)

const displayValidationDetails = computed<string[]>(() =>
  localValidationDetails.value.length > 0 ? localValidationDetails.value : props.validationDetails,
)

const isAnyBusy = computed<boolean>(
  () =>
    props.busy ||
    creatingStage.value ||
    Boolean(savingStageId.value) ||
    Boolean(reorderingStageId.value) ||
    Boolean(deletingStageId.value) ||
    creatingReason.value ||
    Boolean(savingReasonId.value) ||
    Boolean(deletingReasonId.value) ||
    creatingView.value ||
    Boolean(deletingViewId.value),
)

function clearFeedback(): void {
  localError.value = null
  localErrorStatus.value = null
  localValidationDetails.value = []
  localSuccess.value = null
  retryAction.value = null
}

function resetScopeState(): void {
  scopeController.abort()
  scopeController = new AbortController()
  pipelineForbidden.value = false
  viewsForbidden.value = false
  clearFeedback()
  stageDrafts.value = {}
  reasonDrafts.value = {}
  newStageName.value = ''
  newStageCode.value = ''
  newStageSemantics.value = 'open'
  newStageProbability.value = '50'
  newStageForecast.value = 'pipeline'
  newStageRequiredFields.value = []
  newStageError.value = null
  pendingDeleteStage.value = null
  deleteTargetStageId.value = null
  deleteStageError.value = null
  newReasonName.value = ''
  newReasonCode.value = ''
  newReasonScope.value = 'deal'
  newReasonSortOrder.value = '10'
  newReasonError.value = null
  pendingDeleteReasonId.value = null
  newViewTitle.value = ''
  newViewVisibility.value = 'private'
  selectedViewColumns.value = ['title', 'stage_id', 'amount_minor', 'currency', 'status']
  newViewError.value = null
  pendingDeleteViewId.value = null
  savingStageId.value = null
  reorderingStageId.value = null
  creatingStage.value = false
  deletingStageId.value = null
  savingReasonId.value = null
  creatingReason.value = false
  deletingReasonId.value = null
  creatingView.value = false
  deletingViewId.value = null
}

function draftFor(stage: DealStageSummary): StageDraft {
  if (!stageDrafts.value[stage.id]) {
    stageDrafts.value[stage.id] = {
      name: stage.name,
      sortOrder: String(stage.sort_order),
      requiredFields: [...(stage.required_fields ?? [])],
    }
  }
  return stageDrafts.value[stage.id]!
}

function reasonDraftFor(reason: SalesLostReasonOption): LostReasonDraft {
  if (!reasonDrafts.value[reason.id]) {
    const scope =
      reason.entity_scope === 'all' ||
      reason.entity_scope === 'request' ||
      reason.entity_scope === 'lead' ||
      reason.entity_scope === 'deal'
        ? reason.entity_scope
        : 'deal'
    reasonDrafts.value[reason.id] = {
      name: reason.name,
      entityScope: scope,
      isActive: reason.is_active !== false,
    }
  }
  return reasonDrafts.value[reason.id]!
}

function toggleRequiredField(list: string[], key: string, checked: boolean): void {
  const idx = list.indexOf(key)
  if (checked && idx === -1) list.push(key)
  else if (!checked && idx !== -1) list.splice(idx, 1)
}

function toggleViewColumn(key: string, checked: boolean): void {
  if (checked) {
    if (!selectedViewColumns.value.includes(key)) {
      selectedViewColumns.value = [...selectedViewColumns.value, key]
    }
  } else {
    selectedViewColumns.value = selectedViewColumns.value.filter((k) => k !== key)
  }
}

function handleMutationError(err: unknown, scope: 'pipeline' | 'views', fallback: string, onRetry?: () => void): void {
  if (isSalesAbortError(err)) return
  if (isSalesForbidden(err)) {
    if (scope === 'pipeline') {
      pipelineForbidden.value = true
      stageDrafts.value = {}
      reasonDrafts.value = {}
      pendingDeleteStage.value = null
      pendingDeleteReasonId.value = null
      localError.value = 'Недостаточно прав для настройки воронки (403, требуется crm.pipeline.manage).'
    } else {
      viewsForbidden.value = true
      localError.value = 'Недостаточно прав для изменения сохранённого представления (403).'
    }
    localErrorStatus.value = 403
    localValidationDetails.value = []
    retryAction.value = null
    return
  }
  if (isSalesConflict(err)) {
    localErrorStatus.value = 409
    localError.value = 'Конфликт версии (409). Введённые данные сохранены — обновите список и повторите.'
    localValidationDetails.value = []
    retryAction.value = onRetry ?? (() => emit('refresh'))
    return
  }
  if (isSalesUnprocessable(err)) {
    localErrorStatus.value = 422
    localValidationDetails.value = extractSalesValidationDetails(err)
    localError.value = getSalesErrorMessage(err, fallback)
    retryAction.value = null
    return
  }
  if (isSalesNetworkError(err)) {
    localErrorStatus.value = 0
    localError.value = 'Нет соединения с сервером. Введённые данные сохранены.'
    localValidationDetails.value = []
    retryAction.value = onRetry ?? null
    return
  }
  localErrorStatus.value = null
  localError.value = getSalesErrorMessage(err, fallback)
  retryAction.value = onRetry ?? null
}

function parseStrictInt(raw: string): number | null {
  const trimmed = raw.trim()
  if (!/^-?\d+$/.test(trimmed)) return null
  const num = Number.parseInt(trimmed, 10)
  return Number.isSafeInteger(num) ? num : null
}

async function saveStage(stage: DealStageSummary): Promise<void> {
  if (!effectiveCanManagePipeline.value || props.busy || savingStageId.value === stage.id) return
  clearFeedback()
  const draft = draftFor(stage)
  const name = draft.name.trim()
  if (!name) {
    localError.value = 'Название стадии не может быть пустым.'
    return
  }
  if (name.length > 160) {
    localError.value = 'Название стадии не должно превышать 160 символов.'
    return
  }
  const parsedOrder = parseStrictInt(draft.sortOrder)
  if (parsedOrder === null) {
    localError.value = 'Порядок стадии должен быть целым числом.'
    return
  }
  const idempotencyKey = newSalesIdempotencyKey('stage-patch')
  const payload = {
    stageId: stage.id,
    name,
    sortOrder: parsedOrder,
    requiredFields: [...draft.requiredFields],
    idempotencyKey,
  }
  if (!props.api) {
    emit('updateStage', payload)
    return
  }
  const signal = scopeController.signal
  savingStageId.value = stage.id
  try {
    await props.api.updateStage(
      stage.id,
      {
        name: payload.name,
        sort_order: payload.sortOrder,
        required_fields: payload.requiredFields,
      },
      idempotencyKey,
      undefined,
      signal,
    )
    if (signal.aborted) return
    localSuccess.value = `Стадия «${name}» сохранена.`
    emit('refresh')
  } catch (err) {
    if (signal.aborted) return
    handleMutationError(err, 'pipeline', 'Не удалось сохранить стадию.', () => {
      void saveStage(stage)
    })
  } finally {
    if (!signal.aborted) savingStageId.value = null
  }
}

async function moveStage(stage: DealStageSummary, direction: 'up' | 'down'): Promise<void> {
  if (!effectiveCanManagePipeline.value || props.busy || reorderingStageId.value) return
  clearFeedback()
  const list = sortedStages.value
  const idx = list.findIndex((s) => s.id === stage.id)
  if (idx === -1) return
  const swapIdx = direction === 'up' ? idx - 1 : idx + 1
  if (swapIdx < 0 || swapIdx >= list.length) return
  const other = list[swapIdx]!

  let nextStageOrder = other.sort_order
  let nextOtherOrder = stage.sort_order
  if (nextStageOrder === nextOtherOrder) {
    nextStageOrder = direction === 'up' ? idx - 1 : idx + 1
    nextOtherOrder = idx
  }

  const firstKey = newSalesIdempotencyKey('stage-patch')
  const secondKey = newSalesIdempotencyKey('stage-patch')
  const updates = [
    { stageId: stage.id, sortOrder: nextStageOrder, idempotencyKey: firstKey },
    { stageId: other.id, sortOrder: nextOtherOrder, idempotencyKey: secondKey },
  ]

  // Keep inline drafts synced when reordering
  draftFor(stage).sortOrder = String(nextStageOrder)
  draftFor(other).sortOrder = String(nextOtherOrder)

  if (!props.api) {
    emit('reorderStages', { stageId: stage.id, direction, updates })
    return
  }
  const signal = scopeController.signal
  reorderingStageId.value = stage.id
  try {
    await Promise.all([
      props.api.updateStage(stage.id, { sort_order: nextStageOrder }, firstKey, undefined, signal),
      props.api.updateStage(other.id, { sort_order: nextOtherOrder }, secondKey, undefined, signal),
    ])
    if (signal.aborted) return
    localSuccess.value = `Порядок стадии «${stage.name}» обновлён.`
    emit('refresh')
  } catch (err) {
    if (signal.aborted) return
    // Restore previous sortOrder draft values on failure
    draftFor(stage).sortOrder = String(stage.sort_order)
    draftFor(other).sortOrder = String(other.sort_order)
    handleMutationError(err, 'pipeline', 'Не удалось изменить порядок стадий.', () => {
      void moveStage(stage, direction)
    })
  } finally {
    if (!signal.aborted) reorderingStageId.value = null
  }
}

async function submitCreateStage(): Promise<void> {
  if (!effectiveCanManagePipeline.value || props.busy || creatingStage.value) return
  clearFeedback()
  newStageError.value = null
  const name = newStageName.value.trim()
  const code = newStageCode.value.trim()
  if (!name) {
    newStageError.value = 'Укажите название новой стадии.'
    return
  }
  if (name.length > 160) {
    newStageError.value = 'Название стадии не должно превышать 160 символов.'
    return
  }
  if (!code || !/^[a-zA-Z0-9_-]{1,64}$/.test(code)) {
    newStageError.value = 'Код стадии обязателен (латиница, цифры, дефис или подчёркивание, до 64 символов).'
    return
  }
  const prob = parseStrictInt(newStageProbability.value)
  if (prob === null || prob < 0 || prob > 100) {
    newStageError.value = 'Вероятность победы должна быть целым числом от 0 до 100.'
    return
  }
  const nextOrder =
    sortedStages.value.length > 0
      ? Math.max(...sortedStages.value.map((s) => s.sort_order)) + 10
      : 10
  const pipelineId = resolvedPipelineId.value
  const idempotencyKey = newSalesIdempotencyKey('stage-create')
  const payload = {
    pipelineId,
    name,
    code,
    semantics: newStageSemantics.value,
    winProbability: prob,
    defaultForecastCategory: newStageForecast.value,
    sortOrder: nextOrder,
    requiredFields: [...newStageRequiredFields.value],
    idempotencyKey,
  }

  if (!props.api) {
    emit('createStage', payload)
    newStageName.value = ''
    newStageCode.value = ''
    newStageRequiredFields.value = []
    return
  }

  if (!pipelineId) {
    newStageError.value = 'Не выбрана воронка для создания стадии.'
    return
  }

  const signal = scopeController.signal
  creatingStage.value = true
  try {
    await props.api.createStage(
      {
        pipeline_id: pipelineId,
        name,
        code,
        semantics: newStageSemantics.value,
        win_probability: prob,
        default_forecast_category: newStageForecast.value,
        sort_order: nextOrder,
        required_fields: [...newStageRequiredFields.value],
      },
      idempotencyKey,
      signal,
    )
    if (signal.aborted) return
    newStageName.value = ''
    newStageCode.value = ''
    newStageRequiredFields.value = []
    newStageProbability.value = '50'
    localSuccess.value = `Стадия «${name}» создана.`
    emit('refresh')
  } catch (err) {
    if (signal.aborted) return
    handleMutationError(err, 'pipeline', 'Не удалось создать стадию.', () => {
      void submitCreateStage()
    })
  } finally {
    if (!signal.aborted) creatingStage.value = false
  }
}

function requestDeleteStage(stage: DealStageSummary): void {
  if (!effectiveCanManagePipeline.value || props.busy || deletingStageId.value) return
  deleteStageError.value = null
  pendingDeleteStage.value = stage
  const fallbackTarget = sortedStages.value.find((s) => s.id !== stage.id)
  deleteTargetStageId.value = stage.deal_count > 0 ? (fallbackTarget?.id ?? null) : null
}

function cancelDeleteStage(): void {
  if (deletingStageId.value) return
  pendingDeleteStage.value = null
  deleteTargetStageId.value = null
  deleteStageError.value = null
}

async function confirmDeleteStage(): Promise<void> {
  const target = pendingDeleteStage.value
  if (!target || !effectiveCanManagePipeline.value || props.busy || deletingStageId.value) return
  deleteStageError.value = null
  clearFeedback()

  if (target.deal_count > 0 && !deleteTargetStageId.value) {
    deleteStageError.value =
      'Нельзя удалить непустую стадию без выбора целевой стадии для переноса сделок.'
    return
  }

  const idempotencyKey = newSalesIdempotencyKey('stage-delete')
  const payload = {
    stageId: target.id,
    ...(deleteTargetStageId.value ? { targetStageId: deleteTargetStageId.value } : {}),
    dealCount: target.deal_count,
    idempotencyKey,
  }

  if (!props.api) {
    emit('deleteStage', payload)
    pendingDeleteStage.value = null
    deleteTargetStageId.value = null
    return
  }

  const signal = scopeController.signal
  deletingStageId.value = target.id
  try {
    await props.api.deleteStage(target.id, idempotencyKey, signal)
    if (signal.aborted) return
    pendingDeleteStage.value = null
    deleteTargetStageId.value = null
    localSuccess.value = `Стадия «${target.name}» удалена.`
    emit('refresh')
  } catch (err) {
    if (signal.aborted) return
    handleMutationError(err, 'pipeline', 'Не удалось удалить стадию.', () => {
      void confirmDeleteStage()
    })
  } finally {
    if (!signal.aborted) deletingStageId.value = null
  }
}

async function saveLostReason(reason: SalesLostReasonOption): Promise<void> {
  if (!effectiveCanManagePipeline.value || props.busy || savingReasonId.value === reason.id) return
  clearFeedback()
  const draft = reasonDraftFor(reason)
  const name = draft.name.trim()
  if (!name) {
    localError.value = 'Название причины проигрыша не может быть пустым.'
    return
  }
  const idempotencyKey = newSalesIdempotencyKey('lost-reason-patch')
  const payload = {
    reasonId: reason.id,
    name,
    entityScope: draft.entityScope,
    isActive: draft.isActive,
    idempotencyKey,
  }
  if (!props.api) {
    emit('updateLostReason', payload)
    return
  }
  const signal = scopeController.signal
  savingReasonId.value = reason.id
  try {
    await props.api.updateLostReason(
      reason.id,
      {
        name,
        entity_scope: draft.entityScope,
        is_active: draft.isActive,
      },
      idempotencyKey,
      signal,
    )
    if (signal.aborted) return
    localSuccess.value = `Причина «${name}» сохранена.`
    emit('refresh')
  } catch (err) {
    if (signal.aborted) return
    handleMutationError(err, 'pipeline', 'Не удалось сохранить причину проигрыша.', () => {
      void saveLostReason(reason)
    })
  } finally {
    if (!signal.aborted) savingReasonId.value = null
  }
}

async function submitCreateLostReason(): Promise<void> {
  if (!effectiveCanManagePipeline.value || props.busy || creatingReason.value) return
  clearFeedback()
  newReasonError.value = null
  const name = newReasonName.value.trim()
  const code = newReasonCode.value.trim()
  if (!name) {
    newReasonError.value = 'Укажите название причины проигрыша.'
    return
  }
  if (!code || !/^[a-zA-Z0-9_-]{1,64}$/.test(code)) {
    newReasonError.value = 'Код причины обязателен (латиница, цифры, дефис или подчёркивание, до 64 символов).'
    return
  }
  const parsedSort = parseStrictInt(newReasonSortOrder.value)
  if (parsedSort === null) {
    newReasonError.value = 'Порядок сортировки должен быть целым числом.'
    return
  }
  const idempotencyKey = newSalesIdempotencyKey('lost-reason-create')
  const payload = {
    name,
    code,
    entityScope: newReasonScope.value,
    sortOrder: parsedSort,
    idempotencyKey,
  }
  if (!props.api) {
    emit('createLostReason', payload)
    newReasonName.value = ''
    newReasonCode.value = ''
    return
  }
  const signal = scopeController.signal
  creatingReason.value = true
  try {
    await props.api.createLostReason(
      {
        name,
        code,
        entity_scope: newReasonScope.value,
        is_active: true,
        sort_order: parsedSort,
      },
      idempotencyKey,
      signal,
    )
    if (signal.aborted) return
    newReasonName.value = ''
    newReasonCode.value = ''
    localSuccess.value = `Причина проигрыша «${name}» добавлена.`
    emit('refresh')
  } catch (err) {
    if (signal.aborted) return
    handleMutationError(err, 'pipeline', 'Не удалось добавить причину проигрыша.', () => {
      void submitCreateLostReason()
    })
  } finally {
    if (!signal.aborted) creatingReason.value = false
  }
}

async function confirmDeleteLostReason(reasonId: string): Promise<void> {
  if (!effectiveCanManagePipeline.value || props.busy || deletingReasonId.value) return
  clearFeedback()
  const idempotencyKey = newSalesIdempotencyKey('lost-reason-delete')
  if (!props.api) {
    emit('deleteLostReason', { reasonId, idempotencyKey })
    pendingDeleteReasonId.value = null
    return
  }
  const signal = scopeController.signal
  deletingReasonId.value = reasonId
  try {
    await props.api.deleteLostReason(reasonId, idempotencyKey, signal)
    if (signal.aborted) return
    pendingDeleteReasonId.value = null
    localSuccess.value = 'Причина проигрыша удалена.'
    emit('refresh')
  } catch (err) {
    if (signal.aborted) return
    handleMutationError(err, 'pipeline', 'Не удалось удалить причину проигрыша.', () => {
      void confirmDeleteLostReason(reasonId)
    })
  } finally {
    if (!signal.aborted) deletingReasonId.value = null
  }
}

async function submitCreateSavedView(): Promise<void> {
  if (props.busy || creatingView.value) return
  clearFeedback()
  newViewError.value = null
  const title = newViewTitle.value.trim()
  if (!title) {
    newViewError.value = 'Введите название представления.'
    return
  }
  if (title.length > 200) {
    newViewError.value = 'Название представления не должно превышать 200 символов.'
    return
  }
  if (selectedViewColumns.value.length === 0) {
    newViewError.value = 'Выберите хотя бы одну видимую колонку.'
    return
  }
  // Fail-closed: never allow shared visibility without explicit right
  const visibility: SalesSavedViewVisibility =
    newViewVisibility.value === 'shared' && effectiveCanShareViews.value ? 'shared' : 'private'
  const idempotencyKey = newSalesIdempotencyKey('saved-view-create')
  const payload = {
    title,
    entityType: props.entityType,
    visibility,
    displayFields: [...selectedViewColumns.value],
    idempotencyKey,
  }
  if (!props.api) {
    emit('createSavedView', payload)
    newViewTitle.value = ''
    newViewVisibility.value = 'private'
    return
  }
  const signal = scopeController.signal
  creatingView.value = true
  try {
    const created = await props.api.createSavedView(
      {
        title,
        entityType: props.entityType,
        viewType: 'list',
        visibility,
        filterAstJson: JSON.stringify({ op: 'and', conditions: [] }),
        sortSpecJson: JSON.stringify([]),
        displayFields: [...selectedViewColumns.value],
        creatorTimezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
      },
      idempotencyKey,
      signal,
    )
    if (signal.aborted) return
    newViewTitle.value = ''
    newViewVisibility.value = 'private'
    localSuccess.value =
      visibility === 'shared'
        ? `Общее представление «${created.title}» создано.`
        : `Личное представление «${created.title}» создано.`
    emit('selectSavedView', created.id)
    emit('refresh')
  } catch (err) {
    if (signal.aborted) return
    handleMutationError(err, 'views', 'Не удалось сохранить представление.', () => {
      void submitCreateSavedView()
    })
  } finally {
    if (!signal.aborted) creatingView.value = false
  }
}

async function confirmDeleteSavedView(viewId: string): Promise<void> {
  if (props.busy || deletingViewId.value) return
  clearFeedback()
  const idempotencyKey = newSalesIdempotencyKey('saved-view-delete')
  if (!props.api) {
    emit('deleteSavedView', { viewId, idempotencyKey })
    pendingDeleteViewId.value = null
    return
  }
  const signal = scopeController.signal
  deletingViewId.value = viewId
  try {
    await props.api.deleteSavedView(viewId, idempotencyKey, signal)
    if (signal.aborted) return
    pendingDeleteViewId.value = null
    if (props.activeViewId === viewId) {
      emit('selectSavedView', null)
    }
    localSuccess.value = 'Представление удалено.'
    emit('refresh')
  } catch (err) {
    if (signal.aborted) return
    handleMutationError(err, 'views', 'Не удалось удалить представление.', () => {
      void confirmDeleteSavedView(viewId)
    })
  } finally {
    if (!signal.aborted) deletingViewId.value = null
  }
}

function handleKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape' && !isAnyBusy.value) {
    if (pendingDeleteStage.value) {
      cancelDeleteStage()
      return
    }
    emit('close')
  }
}

watch(
  () => JSON.stringify(session.queryScope),
  () => {
    resetScopeState()
  },
)

watch(
  () => props.canManagePipeline,
  (allowed) => {
    if (!allowed) {
      stageDrafts.value = {}
      reasonDrafts.value = {}
      pendingDeleteStage.value = null
      pendingDeleteReasonId.value = null
      if (newViewVisibility.value === 'shared' && !props.canManageSharedViews) {
        newViewVisibility.value = 'private'
      }
    }
  },
)

onMounted(() => {
  if (typeof window !== 'undefined') {
    window.addEventListener('keydown', handleKeydown)
  }
})

onBeforeUnmount(() => {
  scopeController.abort()
  if (typeof window !== 'undefined') {
    window.removeEventListener('keydown', handleKeydown)
  }
})
</script>

<template>
  <FxSurface class="pipeline-settings" data-testid="pipeline-settings" label="Настройка воронки и представлений">
    <FxFlex justify="space-between" align="center" wrap>
      <FxText tag="h2" strong>Настройка воронки и представлений</FxText>
      <FxButton size="small" quaternary :disabled="isAnyBusy" data-testid="pipeline-settings-close" @click="emit('close')">
        Закрыть
      </FxButton>
    </FxFlex>

    <div class="pipeline-settings__tabs" role="tablist" aria-label="Разделы настроек воронки">
      <button
        type="button"
        role="tab"
        class="pipeline-settings__tab"
        :class="{ 'is-active': activeTab === 'stages' }"
        :aria-selected="activeTab === 'stages'"
        data-settings-tab="stages"
        @click="activeTab = 'stages'"
      >
        Стадии воронки
      </button>
      <button
        type="button"
        role="tab"
        class="pipeline-settings__tab"
        :class="{ 'is-active': activeTab === 'lost-reasons' }"
        :aria-selected="activeTab === 'lost-reasons'"
        data-settings-tab="lost-reasons"
        @click="activeTab = 'lost-reasons'"
      >
        Причины проигрыша
      </button>
      <button
        type="button"
        role="tab"
        class="pipeline-settings__tab"
        :class="{ 'is-active': activeTab === 'views' }"
        :aria-selected="activeTab === 'views'"
        data-settings-tab="views"
        @click="activeTab = 'views'"
      >
        Представления и колонки
      </button>
      <button
        type="button"
        role="tab"
        class="pipeline-settings__tab"
        :class="{ 'is-active': activeTab === 'preview' }"
        :aria-selected="activeTab === 'preview'"
        data-settings-tab="preview"
        @click="activeTab = 'preview'"
      >
        Предпросмотр
      </button>
    </div>

    <FxAlert
      v-if="localSuccess"
      type="success"
      closable
      data-testid="pipeline-settings-success"
      @close="localSuccess = null"
    >
      {{ localSuccess }}
    </FxAlert>

    <FxAlert
      v-if="displayError"
      type="error"
      :retry-label="retryAction ? 'Повторить' : ''"
      :retrying="isAnyBusy"
      :data-error-status="localErrorStatus ?? undefined"
      data-testid="pipeline-settings-error"
      @retry="retryAction && retryAction()"
    >
      <div>{{ displayError }}</div>
      <ul v-if="displayValidationDetails.length > 0" class="pipeline-settings__validation-list" data-testid="pipeline-settings-validation">
        <li v-for="(item, idx) in displayValidationDetails" :key="idx">{{ item }}</li>
      </ul>
    </FxAlert>

    <!-- STAGES TAB -->
    <section v-if="activeTab === 'stages'" class="pipeline-settings__section" data-section="stages">
      <FxAlert
        v-if="!effectiveCanManagePipeline"
        type="warning"
        title="Недостаточно прав для настройки воронки (требуется crm.pipeline.manage)."
        data-testid="pipeline-settings-forbidden"
      >
        Вы можете настраивать личные представления и видимые колонки во вкладке «Представления и колонки».
      </FxAlert>

      <template v-else>
        <FxAlert type="info" data-testid="pipeline-impact-notice">
          Общие правила продаж: изменение стадий и обязательных полей затронет всю команду.
          Автоматизация и роботы стадий отложены и не запускаются.
        </FxAlert>

        <div class="stage-rows" data-testid="stage-rows">
          <div
            v-for="(stage, idx) in sortedStages"
            :key="stage.id"
            class="stage-card"
            :data-stage-edit="stage.id"
          >
            <div class="stage-row">
              <FxInput
                v-model:value="draftFor(stage).name"
                placeholder="Название стадии"
                :maxlength="160"
                :disabled="isAnyBusy"
                :data-stage-name-input="stage.id"
              />
              <FxInput
                v-model:value="draftFor(stage).sortOrder"
                placeholder="Порядок"
                class="stage-order-input"
                :disabled="isAnyBusy"
                :data-stage-order-input="stage.id"
              />
              <FxTag size="small" :type="stage.semantics === 'won' ? 'success' : stage.semantics === 'lost' ? 'error' : 'info'">
                {{ stage.semantics }}
              </FxTag>
              <FxTag size="small" :bordered="false" :data-stage-deal-count="stage.id">
                Сделок: {{ stage.deal_count }}
              </FxTag>
            </div>

            <div class="stage-required-fields">
              <FxText depth="3">Обязательные поля:</FxText>
              <FxFlex :size="10" wrap>
                <FxCheckbox
                  v-for="field in fieldOptions"
                  :key="field.key"
                  :checked="draftFor(stage).requiredFields.includes(field.key)"
                  :disabled="isAnyBusy"
                  :data-stage-required-field="`${stage.id}:${field.key}`"
                  @update:checked="(checked: boolean) => toggleRequiredField(draftFor(stage).requiredFields, field.key, checked)"
                >
                  {{ field.label }}
                </FxCheckbox>
              </FxFlex>
            </div>

            <FxFlex justify="space-between" align="center" wrap :size="8">
              <FxFlex :size="6" align="center">
                <FxButton
                  size="small"
                  secondary
                  :disabled="isAnyBusy || idx === 0"
                  :data-stage-move-up="stage.id"
                  @click="moveStage(stage, 'up')"
                >
                  Вверх
                </FxButton>
                <FxButton
                  size="small"
                  secondary
                  :disabled="isAnyBusy || idx === sortedStages.length - 1"
                  :data-stage-move-down="stage.id"
                  @click="moveStage(stage, 'down')"
                >
                  Вниз
                </FxButton>
              </FxFlex>
              <FxFlex :size="6" align="center">
                <FxButton
                  size="small"
                  type="primary"
                  :loading="savingStageId === stage.id"
                  :disabled="isAnyBusy"
                  :data-stage-save="stage.id"
                  @click="saveStage(stage)"
                >
                  Сохранить
                </FxButton>
                <FxButton
                  size="small"
                  type="error"
                  secondary
                  :disabled="isAnyBusy"
                  :data-stage-delete="stage.id"
                  @click="requestDeleteStage(stage)"
                >
                  Удалить
                </FxButton>
              </FxFlex>
            </FxFlex>
          </div>
        </div>

        <div
          v-if="pendingDeleteStage"
          class="delete-confirm"
          data-testid="stage-delete-confirm"
        >
          <FxText strong>Удаление стадии «{{ pendingDeleteStage.name }}»</FxText>
          <FxText depth="3">
            В этой стадии сделок: <strong>{{ pendingDeleteStage.deal_count }}</strong>.
          </FxText>
          <template v-if="pendingDeleteStage.deal_count > 0">
            <label class="field-group">
              <span>Целевая стадия для переноса сделок (обязательно)</span>
              <FxSelect
                :value="deleteTargetStageId"
                :options="deleteTargetOptions"
                placeholder="Выберите стадию назначения…"
                data-stage-delete-target
                @update:value="(val: string | null) => { deleteTargetStageId = val }"
              />
            </label>
          </template>
          <FxAlert v-if="deleteStageError" type="warning" data-stage-delete-error>
            {{ deleteStageError }}
          </FxAlert>
          <FxFlex :size="8" justify="end">
            <FxButton size="small" secondary :disabled="Boolean(deletingStageId)" @click="cancelDeleteStage">
              Отмена
            </FxButton>
            <FxButton
              size="small"
              type="error"
              :loading="Boolean(deletingStageId)"
              :disabled="Boolean(deletingStageId) || (pendingDeleteStage.deal_count > 0 && !deleteTargetStageId)"
              data-stage-delete-confirm-btn
              @click="confirmDeleteStage"
            >
              Подтвердить удаление
            </FxButton>
          </FxFlex>
        </div>

        <form class="create-form" data-testid="stage-create-form" @submit.prevent="submitCreateStage">
          <FxText strong>Новая стадия</FxText>
          <div class="create-grid">
            <label class="field-group">
              <span>Название</span>
              <FxInput
                v-model:value="newStageName"
                placeholder="Например: Согласование договора"
                :maxlength="160"
                :disabled="isAnyBusy"
                data-new-stage-name
              />
            </label>
            <label class="field-group">
              <span>Код</span>
              <FxInput
                v-model:value="newStageCode"
                placeholder="contract_review"
                :maxlength="64"
                :disabled="isAnyBusy"
                data-new-stage-code
              />
            </label>
            <label class="field-group">
              <span>Тип стадии</span>
              <FxSelect
                :value="newStageSemantics"
                :options="SEMANTICS_OPTIONS"
                :disabled="isAnyBusy"
                data-new-stage-semantics
                @update:value="(val: SalesStageSemantics | null) => { if (val) newStageSemantics = val }"
              />
            </label>
            <label class="field-group">
              <span>Вероятность (%)</span>
              <FxInput
                v-model:value="newStageProbability"
                placeholder="50"
                :disabled="isAnyBusy"
                data-new-stage-probability
              />
            </label>
            <label class="field-group">
              <span>Категория прогноза</span>
              <FxSelect
                :value="newStageForecast"
                :options="FORECAST_OPTIONS"
                :disabled="isAnyBusy"
                data-new-stage-forecast
                @update:value="(val: Exclude<SalesForecastCategory, 'closed_won'> | null) => { if (val) newStageForecast = val }"
              />
            </label>
          </div>
          <div class="stage-required-fields">
            <FxText depth="3">Обязательные поля для входа в стадию:</FxText>
            <FxFlex :size="10" wrap>
              <FxCheckbox
                v-for="field in fieldOptions"
                :key="field.key"
                :checked="newStageRequiredFields.includes(field.key)"
                :disabled="isAnyBusy"
                :data-new-stage-required="field.key"
                @update:checked="(checked: boolean) => toggleRequiredField(newStageRequiredFields, field.key, checked)"
              >
                {{ field.label }}
              </FxCheckbox>
            </FxFlex>
          </div>
          <FxAlert v-if="newStageError" type="warning" data-new-stage-error>
            {{ newStageError }}
          </FxAlert>
          <FxFlex justify="end">
            <FxButton
              size="small"
              type="primary"
              attr-type="submit"
              :loading="creatingStage"
              :disabled="isAnyBusy"
              data-new-stage-submit
            >
              Добавить стадию
            </FxButton>
          </FxFlex>
        </form>
      </template>
    </section>

    <!-- LOST REASONS TAB -->
    <section v-else-if="activeTab === 'lost-reasons'" class="pipeline-settings__section" data-section="lost-reasons">
      <FxAlert
        v-if="!effectiveCanManagePipeline"
        type="warning"
        title="Недостаточно прав для настройки причин проигрыша (требуется crm.pipeline.manage)."
        data-testid="lost-reasons-forbidden"
      />
      <template v-else>
        <div class="reason-rows" data-testid="lost-reason-rows">
          <FxText v-if="lostReasons.length === 0" depth="3">
            Причины проигрыша пока не настроены.
          </FxText>
          <div
            v-for="reason in lostReasons"
            :key="reason.id"
            class="stage-card"
            :data-lost-reason-edit="reason.id"
          >
            <div class="stage-row">
              <FxInput
                v-model:value="reasonDraftFor(reason).name"
                placeholder="Название причины"
                :maxlength="160"
                :disabled="isAnyBusy"
                :data-lost-reason-name="reason.id"
              />
              <FxSelect
                :value="reasonDraftFor(reason).entityScope"
                :options="LOST_REASON_SCOPE_OPTIONS"
                class="scope-select"
                :disabled="isAnyBusy"
                :data-lost-reason-scope="reason.id"
                @update:value="(val: SalesLostReasonScope | null) => { if (val) reasonDraftFor(reason).entityScope = val }"
              />
              <FxFlex :size="6" align="center">
                <FxSwitch
                  v-model:value="reasonDraftFor(reason).isActive"
                  :disabled="isAnyBusy"
                  :data-lost-reason-active="reason.id"
                />
                <FxText depth="3">{{ reasonDraftFor(reason).isActive ? 'Активна' : 'Откл.' }}</FxText>
              </FxFlex>
              <FxButton
                size="small"
                type="primary"
                :loading="savingReasonId === reason.id"
                :disabled="isAnyBusy"
                :data-lost-reason-save="reason.id"
                @click="saveLostReason(reason)"
              >
                Сохранить
              </FxButton>
              <FxButton
                v-if="pendingDeleteReasonId !== reason.id"
                size="small"
                type="error"
                secondary
                :disabled="isAnyBusy"
                :data-lost-reason-delete="reason.id"
                @click="pendingDeleteReasonId = reason.id"
              >
                Удалить
              </FxButton>
              <FxFlex v-else :size="4" align="center">
                <FxButton
                  size="small"
                  type="error"
                  :loading="deletingReasonId === reason.id"
                  :disabled="isAnyBusy"
                  :data-lost-reason-delete-confirm="reason.id"
                  @click="confirmDeleteLostReason(reason.id)"
                >
                  Точно удалить
                </FxButton>
                <FxButton size="small" secondary :disabled="isAnyBusy" @click="pendingDeleteReasonId = null">
                  Отмена
                </FxButton>
              </FxFlex>
            </div>
          </div>
        </div>

        <form class="create-form" data-testid="lost-reason-create-form" @submit.prevent="submitCreateLostReason">
          <FxText strong>Новая причина проигрыша</FxText>
          <div class="create-grid">
            <label class="field-group">
              <span>Название</span>
              <FxInput
                v-model:value="newReasonName"
                placeholder="Например: Дорого"
                :maxlength="160"
                :disabled="isAnyBusy"
                data-new-reason-name
              />
            </label>
            <label class="field-group">
              <span>Код</span>
              <FxInput
                v-model:value="newReasonCode"
                placeholder="too_expensive"
                :maxlength="64"
                :disabled="isAnyBusy"
                data-new-reason-code
              />
            </label>
            <label class="field-group">
              <span>Область</span>
              <FxSelect
                :value="newReasonScope"
                :options="LOST_REASON_SCOPE_OPTIONS"
                :disabled="isAnyBusy"
                data-new-reason-scope
                @update:value="(val: SalesLostReasonScope | null) => { if (val) newReasonScope = val }"
              />
            </label>
            <label class="field-group">
              <span>Порядок</span>
              <FxInput
                v-model:value="newReasonSortOrder"
                placeholder="10"
                :disabled="isAnyBusy"
                data-new-reason-order
              />
            </label>
          </div>
          <FxAlert v-if="newReasonError" type="warning" data-new-reason-error>
            {{ newReasonError }}
          </FxAlert>
          <FxFlex justify="end">
            <FxButton
              size="small"
              type="primary"
              attr-type="submit"
              :loading="creatingReason"
              :disabled="isAnyBusy"
              data-new-reason-submit
            >
              Добавить причину
            </FxButton>
          </FxFlex>
        </form>
      </template>
    </section>

    <!-- SAVED VIEWS TAB -->
    <section v-else-if="activeTab === 'views'" class="pipeline-settings__section" data-section="views">
      <FxAlert type="info" data-testid="views-isolation-notice">
        Личные представления и выбранные колонки не меняют выдачу других участников команды.
      </FxAlert>

      <FxAlert v-if="viewsForbidden" type="warning" data-testid="views-forbidden">
        Нет прав на изменение сохранённых представлений (403).
      </FxAlert>

      <div class="view-rows" data-testid="saved-view-rows">
        <FxText v-if="savedViews.length === 0" depth="3">
          Сохранённых представлений пока нет.
        </FxText>
        <div
          v-for="view in savedViews"
          :key="view.id"
          class="stage-card"
          :class="{ 'is-selected': activeViewId === view.id }"
          :data-view-row="view.id"
        >
          <FxFlex justify="space-between" align="center" wrap :size="8">
            <FxFlex :size="8" align="center" wrap>
              <FxText strong>{{ view.title }}</FxText>
              <FxTag
                size="small"
                :type="view.visibility === 'shared' ? 'warning' : 'info'"
                :data-view-visibility="view.id"
              >
                {{ view.visibility === 'shared' ? 'Общее' : 'Личное' }}
              </FxTag>
              <FxTag v-if="activeViewId === view.id" size="small" type="success">
                Активно
              </FxTag>
            </FxFlex>
            <FxFlex :size="6" align="center">
              <FxButton
                size="small"
                secondary
                :disabled="isAnyBusy || activeViewId === view.id"
                :data-view-apply="view.id"
                @click="emit('selectSavedView', view.id)"
              >
                Применить
              </FxButton>
              <FxButton
                v-if="pendingDeleteViewId !== view.id"
                size="small"
                type="error"
                secondary
                :disabled="isAnyBusy || viewsForbidden"
                :data-view-delete="view.id"
                @click="pendingDeleteViewId = view.id"
              >
                Удалить
              </FxButton>
              <FxFlex v-else :size="4" align="center">
                <FxButton
                  size="small"
                  type="error"
                  :loading="deletingViewId === view.id"
                  :disabled="isAnyBusy"
                  :data-view-delete-confirm="view.id"
                  @click="confirmDeleteSavedView(view.id)"
                >
                  Точно удалить
                </FxButton>
                <FxButton size="small" secondary :disabled="isAnyBusy" @click="pendingDeleteViewId = null">
                  Отмена
                </FxButton>
              </FxFlex>
            </FxFlex>
          </FxFlex>
        </div>
      </div>

      <form
        v-if="!viewsForbidden"
        class="create-form"
        data-testid="saved-view-create-form"
        @submit.prevent="submitCreateSavedView"
      >
        <FxText strong>Создать представление</FxText>
        <div class="create-grid">
          <label class="field-group">
            <span>Название представления</span>
            <FxInput
              v-model:value="newViewTitle"
              placeholder="Например: Мои горячие сделки"
              :maxlength="200"
              :disabled="isAnyBusy"
              data-new-view-title
            />
          </label>
          <label class="field-group">
            <span>Видимость</span>
            <FxSelect
              :value="newViewVisibility"
              :options="visibilityOptions"
              :disabled="isAnyBusy || !effectiveCanShareViews"
              data-new-view-visibility
              @update:value="(val: SalesSavedViewVisibility | null) => {
                if (val === 'shared' && effectiveCanShareViews) newViewVisibility = 'shared'
                else newViewVisibility = 'private'
              }"
            />
          </label>
        </div>
        <div class="stage-required-fields">
          <FxText depth="3">Видимые колонки:</FxText>
          <FxFlex :size="10" wrap>
            <FxCheckbox
              v-for="col in DEFAULT_VIEW_COLUMNS"
              :key="col.key"
              :checked="selectedViewColumns.includes(col.key)"
              :disabled="isAnyBusy"
              :data-view-column="col.key"
              @update:checked="(checked: boolean) => toggleViewColumn(col.key, checked)"
            >
              {{ col.label }}
            </FxCheckbox>
          </FxFlex>
        </div>
        <FxAlert v-if="newViewError" type="warning" data-new-view-error>
          {{ newViewError }}
        </FxAlert>
        <FxFlex justify="end">
          <FxButton
            size="small"
            type="primary"
            attr-type="submit"
            :loading="creatingView"
            :disabled="isAnyBusy"
            data-new-view-submit
          >
            Сохранить представление
          </FxButton>
        </FxFlex>
      </form>
    </section>

    <!-- PREVIEW TAB -->
    <section v-else class="pipeline-settings__section" data-section="preview">
      <FxText depth="3">
        Предпросмотр порядка стадий и видимых колонок карточки.
      </FxText>
      <div class="preview-strip" data-testid="pipeline-preview-strip">
        <div
          v-for="stage in sortedStages"
          :key="stage.id"
          class="preview-stage"
          :data-preview-stage="stage.id"
        >
          <FxText strong>{{ stageDrafts[stage.id]?.name || stage.name }}</FxText>
          <FxText depth="3">Порядок: {{ stageDrafts[stage.id]?.sortOrder || stage.sort_order }}</FxText>
          <FxTag size="small" :bordered="false">Сделок: {{ stage.deal_count }}</FxTag>
        </div>
      </div>
      <div class="preview-columns" data-testid="pipeline-preview-columns">
        <FxText depth="3">Выбранные колонки представления:</FxText>
        <FxFlex :size="6" wrap>
          <FxTag v-for="col in selectedViewColumns" :key="col" size="small">
            {{ DEFAULT_VIEW_COLUMNS.find((c) => c.key === col)?.label || col }}
          </FxTag>
        </FxFlex>
      </div>
    </section>
  </FxSurface>
</template>

<style scoped>
.pipeline-settings {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  padding: var(--spacing-md);
}

.pipeline-settings__tabs {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-2xs);
  border-bottom: 1px solid var(--color-border);
  padding-bottom: var(--spacing-xs);
}

.pipeline-settings__tab {
  padding: var(--spacing-xs) var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  font: inherit;
  cursor: pointer;
}

.pipeline-settings__tab.is-active {
  border-color: var(--color-action-primary);
  background: var(--color-action-primary);
  color: var(--color-on-primary);
}

.pipeline-settings__section {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.pipeline-settings__validation-list {
  margin: var(--spacing-2xs) 0 0;
  padding-left: 18px;
}

.stage-rows,
.reason-rows,
.view-rows {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
}

.stage-card {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  padding: var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
}

.stage-card.is-selected {
  border-color: var(--color-action-primary);
}

.stage-row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
  align-items: center;
}

.stage-order-input {
  max-width: 110px;
}

.scope-select {
  min-width: 150px;
}

.stage-required-fields {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-2xs);
}

.create-form,
.delete-confirm {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  padding: var(--spacing-sm);
  border: 1px solid var(--color-border-strong);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
}

.create-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: var(--spacing-xs);
}

.field-group {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 13px;
}

.preview-strip {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: var(--spacing-xs);
}

.preview-stage {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
}

.preview-columns {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-2xs);
}

@media (max-width: 640px) {
  .stage-order-input {
    max-width: none;
    flex: 1 1 100%;
  }

  .pipeline-settings__tab {
    flex: 1 1 auto;
    text-align: center;
  }
}
</style>
