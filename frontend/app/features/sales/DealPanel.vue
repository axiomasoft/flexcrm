<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxFlex, FxInput, FxSelect, FxTag, FxText } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'
import ActivityTimeline, { type DealTimelineEntry } from './ActivityTimeline.vue'
import ClientPicker, { emptyClientPickerValue, formatMinorAmount, newSalesIdempotencyKey, type SalesApi } from './ClientPicker.vue'
import NextActivity from './NextActivity.vue'

export interface DealClosePreview {
  dealId: string
  targetStageId: string
  currentVersion: number
  canClose: boolean
  partial: boolean
  blockers: Array<{ kind: string; [key: string]: unknown }>
  openTasks: Array<{ id: string; title: string; status: string; version: number }>
  activeQuotes: Array<{ id: string; quote_id: string; kind: string; status: string; number?: string | null; version?: number }>
  openActivities: Array<{ id: string; subject: string; status: string; activity_type?: string; starts_at?: string | null; ends_at?: string | null }>
}

export interface DealStageSummary {
  id: string
  pipeline_id: string
  code: string
  name: string
  semantics: 'open' | 'won' | 'lost'
  sort_order: number
  color_hex: string | null
  win_probability: number
  default_forecast_category: string
  required_fields: string[]
  deal_count: number
  dealCountConfirmed?: boolean
  total_amount_minor?: number | string
}

export interface DealStageHistoryEntry {
  id: string
  from_stage_id: string | null
  to_stage_id: string
  transition_kind: string
  visit_seq: number
  entered_at: string
  exited_at: string | null
}

export interface DealRecord {
  id: string
  pipeline_id: string
  stage_id: string
  status: 'open' | 'won' | 'lost'
  title: string
  amount_minor?: number | string | null
  currency?: string
  version: number
  lost_reason_id?: string | null
  owner_id?: string | null
  client_name?: string | null
  company_name?: string | null
  requester_company_name?: string | null
  contact_id?: string | null
  crm_company_id?: string | null
  next_activity_title?: string | null
  next_activity_at?: string | null
  stage_history?: DealStageHistoryEntry[]
  sourceRef?: { type: string; id: string } | null
}

export interface LostReasonOption {
  id: string
  name: string
  code: string
  entity_scope: string
  is_active?: boolean
}

const props = withDefaults(
  defineProps<{
    api?: SalesApi
    overlayOpen?: boolean
    deal: DealRecord | null
    stages: DealStageSummary[]
    lostReasons: LostReasonOption[]
    canMoveStage: boolean
    canEditDeal: boolean
    amountRedacted?: boolean
    forbidden?: boolean
    timeline?: DealTimelineEntry[]
    timelineHasMore?: boolean
    timelineLoading?: boolean
    timelineError?: string | null
    timelineForbidden?: boolean
    canCompleteActivity?: boolean
    completingActivityId?: string | null
    canAddTimelineNote?: boolean
    noteBusy?: boolean
    noteError?: string | null
    noteSuccessSeq?: number
    closePreview?: DealClosePreview | null
    closePreviewError?: string | null
    closePreviewForbidden?: boolean
    showNextActivityPrompt?: boolean
    nextActivityBusy?: boolean
    nextActivityError?: string | null
    nextActivityForbidden?: boolean
    nextActivityValidationDetails?: string[]
    nextActivityInitialType?: 'call' | 'meeting' | 'email'
    nextActivitySuccessSeq?: number
    busy?: boolean
    error?: string | null
    errorStatus?: number | null
    validationDetails?: string[]
  }>(),
  {
    amountRedacted: false,
    forbidden: false,
    timeline: undefined,
    timelineHasMore: false,
    timelineLoading: false,
    timelineError: null,
    timelineForbidden: false,
    canCompleteActivity: false,
    completingActivityId: null,
    canAddTimelineNote: false,
    noteBusy: false,
    noteError: null,
    noteSuccessSeq: 0,
    closePreview: null,
    closePreviewError: null,
    closePreviewForbidden: false,
    showNextActivityPrompt: false,
    nextActivityBusy: false,
    nextActivityError: null,
    nextActivityForbidden: false,
    nextActivityValidationDetails: () => [],
    nextActivityInitialType: 'call',
    nextActivitySuccessSeq: 0,
    busy: false,
    error: null,
    errorStatus: null,
    validationDetails: () => [],
  },
)

const emit = defineEmits<{
  close: []
  moveStage: [payload: { dealId: string; stageId: string; version: number; lostReasonId?: string; idempotencyKey: string }]
  previewClose: [payload: { dealId: string; targetStageId: string; expectedVersion: number }]
  dismissClosePreview: []
  createNextActivity: [payload: { dealId: string; activityType: 'call' | 'meeting' | 'email'; subject: string; startsAt: string; endsAt: string; idempotencyKey: string }]
  dismissNextActivity: []
  requestNextActivity: [kind: 'call' | 'meeting' | 'email']
  timelineFilterChange: [payload: { actionable: boolean | null; source: string | null }]
  timelineLoadMore: []
  timelineRetry: []
  completeActivity: [payload: { activityId: string; idempotencyKey: string }]
  createNote: [payload: { body: string; idempotencyKey: string }]
  createTask: []
  openTask: [id: string]
  openClient: [client: { entityType: 'contact' | 'company'; id: string }]
  linkClient: [client: { entityType: 'contact' | 'company'; id: string }]
  openTimelineEntry: [entry: DealTimelineEntry]
  saveFields: [payload: { dealId: string; version: number; fields: Record<string, unknown>; idempotencyKey: string }]
  refresh: [dealId: string]
  openQuote: [payload: { dealId: string; dealVersion: number }]
}>()

const session = useSessionStore()

const heading = ref<HTMLElement | null>(null)
const pickingClient = ref(false)
const picked = ref(emptyClientPickerValue())
const pendingLostStageId = ref<string | null>(null)
const selectedLostReasonId = ref<string>('')
const pendingRequiredStage = ref<DealStageSummary | null>(null)
const missingFieldNames = ref<string[]>([])
const editTitle = ref<string>('')
const editAmount = ref<string>('')
const fieldsDirty = ref(false)
const localFieldError = ref<string | null>(null)
const lostReasonError = ref<string | null>(null)
const mobileTab = ref<'data' | 'history' | 'items'>('data')

const patchIdempotencyKey = ref<string | null>(null)
const stageIdempotencyKey = ref<string | null>(null)
const stageIdempotencyTarget = ref<string | null>(null)
const lostIdempotencyKey = ref<string | null>(null)
const closeIdempotencyKey = ref<string | null>(null)

function syncFieldsFromDeal(deal: DealRecord | null) {
  editTitle.value = deal?.title ?? ''
  editAmount.value =
    deal?.amount_minor !== undefined && deal?.amount_minor !== null ? String(deal.amount_minor) : ''
  fieldsDirty.value = false
  localFieldError.value = null
  patchIdempotencyKey.value = null
}

function resetAllLocalState(deal: DealRecord | null) {
  pickingClient.value = false
  picked.value = emptyClientPickerValue()
  pendingLostStageId.value = null
  selectedLostReasonId.value = ''
  pendingRequiredStage.value = null
  missingFieldNames.value = []
  lostReasonError.value = null
  stageIdempotencyKey.value = null
  stageIdempotencyTarget.value = null
  lostIdempotencyKey.value = null
  closeIdempotencyKey.value = null
  mobileTab.value = 'data'
  syncFieldsFromDeal(deal)
}

watch(
  () => props.deal,
  (next, prev) => {
    if (!next || next.id !== prev?.id) {
      resetAllLocalState(next ?? null)
      return
    }
    // Same deal refreshed (e.g. after 409 conflict): preserve user edits/drafts when dirty or errored.
    if (!fieldsDirty.value && !props.error) {
      syncFieldsFromDeal(next)
    }
    // Version changed: rotate pending close/stage keys so retry targets fresh state cleanly.
    if (next.version !== prev?.version) {
      if (pendingRequiredStage.value && !findMissingFields(next, pendingRequiredStage.value).length) {
        pendingRequiredStage.value = null
        missingFieldNames.value = []
      }
      stageIdempotencyKey.value = null
      stageIdempotencyTarget.value = null
      lostIdempotencyKey.value = null
      closeIdempotencyKey.value = null
      patchIdempotencyKey.value = null
    }
  },
  { immediate: true },
)

watch(
  () => JSON.stringify(session.queryScope),
  () => {
    resetAllLocalState(null)
  },
)

const orderedStages = computed(() =>
  props.stages.filter(stage => !props.deal || stage.pipeline_id === props.deal.pipeline_id).sort((a, b) => a.sort_order - b.sort_order || a.id.localeCompare(b.id)),
)

const lostReasonOptions = computed(() =>
  props.lostReasons
    .filter((r) => r.is_active !== false && (r.entity_scope === 'deal' || r.entity_scope === 'all'))
    .map((r) => ({ value: r.id, label: r.name })),
)

const stageNameById = computed(() => {
  const map = new Map<string, string>()
  for (const s of props.stages) map.set(s.id, s.name)
  return map
})

const isConflictError = computed(() => props.errorStatus === 409)

const FIELD_LABELS: Record<string, string> = {
  title: 'Название сделки',
  amount_minor: 'Сумма сделки',
}

function fieldLabel(field: string): string {
  return FIELD_LABELS[field] ?? field
}

function findMissingFields(deal: DealRecord, stage: DealStageSummary): string[] {
  const missing: string[] = []
  for (const field of stage.required_fields ?? []) {
    if (field === 'title') {
      if (!deal.title.trim()) missing.push(field)
    } else if (field === 'amount_minor') {
      if (props.amountRedacted) continue
      const val = deal.amount_minor
      if (val === null || val === undefined || String(val).trim() === '') missing.push(field)
    } else if (field !== 'lost_reason_id' || stage.semantics !== 'lost') {
      const value = deal[field as keyof DealRecord]
      if (value == null || String(value).trim() === '') missing.push(field)
    }
  }
  return missing
}

function onTitleInput(value: string) {
  if (value !== editTitle.value) {
    patchIdempotencyKey.value = null
    fieldsDirty.value = true
  }
  editTitle.value = value
  localFieldError.value = null
}

function onAmountInput(value: string) {
  if (value !== editAmount.value) {
    patchIdempotencyKey.value = null
    fieldsDirty.value = true
  }
  editAmount.value = value
  localFieldError.value = null
}

function onLostReasonChange(value: string | null) {
  const next = value ?? ''
  if (next !== selectedLostReasonId.value) {
    lostIdempotencyKey.value = null
  }
  selectedLostReasonId.value = next
  lostReasonError.value = null
}

const previewStage = computed(() => props.stages.find(s => s.id === props.closePreview?.targetStageId))
const canConfirmClose = computed(() => {
  const preview = props.closePreview
  return Boolean(preview && props.deal && props.canMoveStage && !props.closePreviewForbidden &&
    preview.dealId === props.deal.id && preview.currentVersion === props.deal.version &&
    preview.canClose && !preview.partial && !preview.blockers.length && previewStage.value &&
    !(props.amountRedacted && previewStage.value.required_fields.includes('amount_minor')) &&
    !findMissingFields(props.deal, previewStage.value).length)
})

function cancelPreview() {
  pendingLostStageId.value = null
  emit('dismissClosePreview')
}

function onStageClick(stage: DealStageSummary) {
  if (!props.deal || props.forbidden || !props.canMoveStage || props.busy) return
  if (stage.id === props.deal.stage_id || stage.pipeline_id !== props.deal.pipeline_id) return
  pendingRequiredStage.value = null
  missingFieldNames.value = []
  lostReasonError.value = null

  cancelPreview()
  if (props.amountRedacted && stage.required_fields?.includes('amount_minor')) {
    localFieldError.value = 'Для перехода нужна сумма, скрытая политикой доступа.'
    return
  }
  localFieldError.value = null
  const missing = findMissingFields(props.deal, stage)
  if (missing.length > 0) {
    pendingLostStageId.value = null
    if (missing.some(field => !['title', 'amount_minor'].includes(field))) {
      localFieldError.value = 'Для перехода нужны недоступные в карточке поля: ' + missing.map(fieldLabel).join(', ')
      return
    }
    pendingRequiredStage.value = stage
    missingFieldNames.value = missing
    return
  }

  if (stage.semantics !== 'open') {
    pendingLostStageId.value = stage.semantics === 'lost' ? stage.id : null
    selectedLostReasonId.value = ''
    lostIdempotencyKey.value = null
    closeIdempotencyKey.value = null
    emit('previewClose', {
      dealId: props.deal.id,
      targetStageId: stage.id,
      expectedVersion: props.deal.version,
    })
    return
  }
  if (stageIdempotencyTarget.value !== stage.id || !stageIdempotencyKey.value) {
    stageIdempotencyTarget.value = stage.id
    stageIdempotencyKey.value = newSalesIdempotencyKey('deal-stage')
  }
  emit('moveStage', {
    dealId: props.deal.id,
    stageId: stage.id,
    version: props.deal.version,
    idempotencyKey: stageIdempotencyKey.value,
  })
}

defineExpose({ onStageClick })

function confirmLostMove() {
  if (!props.deal || props.forbidden || !pendingLostStageId.value || props.busy) return
  if (!canConfirmClose.value || previewStage.value?.id !== pendingLostStageId.value) return
  if (!lostReasonOptions.value.some(opt => opt.value === selectedLostReasonId.value)) {
    lostReasonError.value = 'Выберите причину проигрыша.'
    return
  }
  lostReasonError.value = null
  if (!lostIdempotencyKey.value) {
    lostIdempotencyKey.value = newSalesIdempotencyKey('deal-lost')
  }
  emit('moveStage', {
    dealId: props.deal.id,
    stageId: pendingLostStageId.value,
    version: props.deal.version,
    lostReasonId: selectedLostReasonId.value,
    idempotencyKey: lostIdempotencyKey.value,
  })
  pendingLostStageId.value = null
}

function confirmCloseWon() {
  if (!props.deal || props.forbidden || !props.closePreview || !canConfirmClose.value || previewStage.value?.semantics !== 'won' || props.busy) return
  if (!closeIdempotencyKey.value) {
    closeIdempotencyKey.value = newSalesIdempotencyKey('deal-close')
  }
  emit('moveStage', {
    dealId: props.deal.id,
    stageId: props.closePreview.targetStageId,
    version: props.closePreview.currentVersion,
    idempotencyKey: closeIdempotencyKey.value,
  })
}

function saveDealFields() {
  if (!props.deal || props.forbidden || !props.canEditDeal || props.busy) return
  localFieldError.value = null
  const fields: Record<string, unknown> = {}
  const trimmedTitle = editTitle.value.trim()
  if (!trimmedTitle) {
    localFieldError.value = 'Название сделки не может быть пустым.'
    return
  }
  if (trimmedTitle !== props.deal.title) {
    fields.title = trimmedTitle
  }
  if (!props.amountRedacted) {
    const trimmedAmount = editAmount.value.trim()
    if (trimmedAmount !== '') {
      if (!/^\d+$/.test(trimmedAmount)) {
        localFieldError.value = 'Сумма должна содержать только целые цифры (minor units).'
        return
      }
      if (String(props.deal.amount_minor ?? '') !== trimmedAmount) {
        fields.amount_minor = trimmedAmount
      }
    }
  }
  if (Object.keys(fields).length === 0) return
  if (!patchIdempotencyKey.value) {
    patchIdempotencyKey.value = newSalesIdempotencyKey('deal-patch')
  }
  emit('saveFields', {
    dealId: props.deal.id,
    version: props.deal.version,
    fields,
    idempotencyKey: patchIdempotencyKey.value,
  })
}

function saveRequiredFieldsAndRetry() {
  saveDealFields()
}

function resetFieldDrafts() {
  syncFieldsFromDeal(props.deal)
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape' && !props.overlayOpen && !event.defaultPrevented) {
    emit('close')
  }
}

onMounted(() => {
  window.addEventListener('keydown', onKeydown)
  heading.value?.focus()
})
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown))
</script>

<template>
  <FxSurface v-if="forbidden" class="deal-panel" data-testid="deal-panel">
    <FxFlex justify="space-between" align="center" gap="sm">
      <FxText as="h2" size="lg" weight="semibold">Карточка сделки</FxText>
      <FxButton size="small" quaternary data-testid="deal-panel-close" @click="emit('close')">Закрыть</FxButton>
    </FxFlex>
    <FxAlert
      type="error"
      title="Доступ к карточке сделки запрещён (403)."
      data-testid="deal-panel-forbidden"
    >
      Поля, стадии, закрытие и хронология скрыты политикой доступа.
    </FxAlert>
  </FxSurface>

  <FxSurface v-else-if="deal" class="deal-panel" data-testid="deal-panel">
    <FxFlex justify="space-between" align="center" gap="sm" wrap>
      <div ref="heading" tabindex="-1">
        <FxText as="h2" size="lg" weight="semibold">{{ deal.title }}</FxText>
        <FxFlex gap="xs" align="center" wrap>
          <FxTag :type="deal.status === 'won' ? 'success' : deal.status === 'lost' ? 'error' : 'info'" size="small">
            {{ deal.status }}
          </FxTag>
          <FxText size="xs" muted>v{{ deal.version }}</FxText>
          <FxText v-if="amountRedacted" size="xs" muted data-testid="deal-amount-redacted">
            Сумма скрыта (FLS)
          </FxText>
          <FxText v-else-if="deal.amount_minor !== undefined && deal.amount_minor !== null" size="sm" weight="medium">
            {{ formatMinorAmount(deal.amount_minor, deal.currency ?? 'RUB') }}
          </FxText>
        </FxFlex>
      </div>
      <FxFlex gap="xs">
        <FxButton size="small" quaternary :disabled="busy" data-testid="deal-panel-refresh" @click="emit('refresh', deal.id)">
          Обновить
        </FxButton>
        <FxButton size="small" quaternary data-testid="deal-panel-close" @click="emit('close')">Закрыть</FxButton>
      </FxFlex>
    </FxFlex>

    <FxAlert
      v-if="error"
      :type="isConflictError ? 'warning' : 'error'"
      :title="error"
      :retry-label="isConflictError ? 'Обновить сделку' : ''"
      data-testid="deal-panel-error"
      @retry="emit('refresh', deal.id)"
    >
      <ul v-if="validationDetails.length > 0" class="deal-panel__details">
        <li v-for="(detail, idx) in validationDetails" :key="idx">{{ detail }}</li>
      </ul>
    </FxAlert>

    <div class="stage-strip" role="list" aria-label="Стадии сделки" data-testid="deal-stage-strip">
      <button
        v-for="stage in orderedStages"
        :key="stage.id"
        type="button"
        role="listitem"
        class="stage-pill"
        :class="{ active: stage.id === deal.stage_id }"
        :disabled="!canMoveStage || busy"
        :data-stage-id="stage.id"
        @click="onStageClick(stage)"
      >
        {{ stage.name }}
      </button>
    </div>

    <div class="deal-mobile-tabs" role="tablist" aria-label="Разделы карточки сделки" data-testid="deal-mobile-tabs">
      <button
        type="button"
        role="tab"
        class="deal-mobile-tab"
        :aria-selected="mobileTab === 'data'"
        :class="{ active: mobileTab === 'data' }"
        data-testid="deal-tab-data"
        @click="mobileTab = 'data'"
      >
        Данные
      </button>
      <button
        type="button"
        role="tab"
        class="deal-mobile-tab"
        :aria-selected="mobileTab === 'history'"
        :class="{ active: mobileTab === 'history' }"
        data-testid="deal-tab-history"
        @click="mobileTab = 'history'"
      >
        История
      </button>
      <button
        type="button"
        role="tab"
        class="deal-mobile-tab"
        :aria-selected="mobileTab === 'items'"
        :class="{ active: mobileTab === 'items' }"
        data-testid="deal-tab-items"
        @click="mobileTab = 'items'"
      >
        Товары
      </button>
    </div>

    <FxSurface v-if="pendingRequiredStage" data-testid="deal-required-fields-box" class="deal-inline-box">
      <FxFlex direction="column" gap="xs">
        <FxText size="sm" weight="semibold">
          Для перехода на «{{ pendingRequiredStage.name }}» заполните обязательные поля:
          {{ missingFieldNames.map(fieldLabel).join(', ') }}
        </FxText>
        <FxFlex gap="xs" wrap>
          <FxButton size="small" type="primary" :disabled="busy || !canEditDeal" @click="saveRequiredFieldsAndRetry">
            Сохранить поля
          </FxButton>
          <FxButton size="small" quaternary @click="pendingRequiredStage = null">Отмена</FxButton>
        </FxFlex>
      </FxFlex>
    </FxSurface>

    <FxSurface v-if="pendingLostStageId" data-testid="deal-lost-reason-box" class="deal-inline-box">
      <FxFlex direction="column" gap="xs">
        <FxText size="sm" weight="medium">Выберите причину проигрыша</FxText>
        <FxAlert v-if="!lostReasonOptions.length" type="warning">Нет доступных причин проигрыша.</FxAlert>
        <FxSelect
          :value="selectedLostReasonId"
          :options="lostReasonOptions"
          placeholder="Причина потери"
          data-testid="deal-lost-reason-select"
          @update:value="onLostReasonChange"
        />
        <FxAlert v-if="lostReasonError" type="warning" :title="lostReasonError" />
        <FxFlex gap="xs">
          <FxButton
            size="small"
            type="primary"
            :disabled="!selectedLostReasonId || busy || !canConfirmClose"
            data-testid="deal-lost-confirm"
            @click="confirmLostMove"
          >
            Подтвердить
          </FxButton>
          <FxButton size="small" quaternary data-testid="deal-lost-cancel" @click="cancelPreview">
            Отмена
          </FxButton>
        </FxFlex>
      </FxFlex>
    </FxSurface>

    <FxAlert
      v-if="closePreviewForbidden"
      type="error"
      title="Предпросмотр закрытия сделки запрещён (403)."
      data-testid="deal-close-preview-forbidden"
    />
    <FxAlert
      v-else-if="closePreviewError"
      type="error"
      :title="closePreviewError"
      data-testid="deal-close-preview-error"
    />
    <FxSurface v-if="closePreview && !closePreviewForbidden" data-testid="deal-close-preview" class="deal-inline-box">
      <FxFlex direction="column" gap="xs">
        <FxText size="sm" weight="semibold">Предпросмотр закрытия сделки</FxText>
        <FxAlert v-if="closePreview.partial" type="warning" title="Часть источников недоступна: показан неполный предпросмотр." />
        <FxText v-if="closePreview.blockers.length > 0" size="xs" muted>
          Причины запрета: {{ closePreview.blockers.length }} (задач: {{ closePreview.openTasks.length }}, предложений: {{ closePreview.activeQuotes.length }}, дел: {{ closePreview.openActivities.length }})
        </FxText>
        <ul v-if="closePreview.openTasks.length > 0" class="deal-blocker-list" data-testid="deal-close-open-tasks">
          <li v-for="task in closePreview.openTasks" :key="task.id">
            <FxButton secondary size="small" @click="emit('openTask', task.id)">
              Задача: {{ task.title }} ({{ task.status }})
            </FxButton>
          </li>
        </ul>
        <ul v-if="closePreview.activeQuotes.length > 0" class="deal-blocker-list" data-testid="deal-close-active-quotes">
          <li v-for="quote in closePreview.activeQuotes" :key="quote.id">
            Предложение: {{ quote.number || quote.quote_id }} ({{ quote.status }})
          </li>
        </ul>
        <ul v-if="closePreview.openActivities.length > 0" class="deal-blocker-list" data-testid="deal-close-open-activities">
          <li v-for="act in closePreview.openActivities" :key="act.id">
            Дело: {{ act.subject }} ({{ act.status }})
          </li>
        </ul>
        <FxFlex gap="xs">
          <FxButton
            size="small"
            type="primary"
            v-if="previewStage?.semantics === 'won'"
            :disabled="!canConfirmClose || busy"
            data-testid="deal-close-confirm"
            @click="confirmCloseWon"
          >
            Закрыть сделку
          </FxButton>
          <FxButton size="small" quaternary data-testid="deal-close-cancel" @click="cancelPreview">
            Отмена
          </FxButton>
        </FxFlex>
      </FxFlex>
    </FxSurface>

    <div class="deal-panel__grid">
      <div class="deal-panel__col" :class="{ 'mobile-hidden': mobileTab !== 'data' && mobileTab !== 'items' }">
        <div v-if="mobileTab === 'data'" class="deal-fields" data-deal-client>
          <FxText>Клиент · {{ deal.client_name || deal.company_name || deal.requester_company_name || '—' }}</FxText>
          <FxText>Следующее дело · {{ deal.next_activity_title || deal.next_activity_at || '—' }}</FxText>
          <FxButton v-if="deal.contact_id" secondary @click="emit('openClient', { entityType: 'contact', id: deal.contact_id })">Контакт</FxButton>
          <FxButton v-if="deal.crm_company_id" secondary @click="emit('openClient', { entityType: 'company', id: deal.crm_company_id })">Компания</FxButton>
          <FxButton v-if="api && canEditDeal" secondary data-pick-client @click="pickingClient = !pickingClient">
            {{ pickingClient ? 'Свернуть' : 'Выбрать клиента' }}
          </FxButton>
        </div>
        <template v-if="api && pickingClient && canEditDeal">
          <ClientPicker v-model="picked" :api="api" :disabled="busy" @open-client="emit('openClient', $event)" />
          <FxButton
            v-if="picked.contactMode === 'existing' && picked.contactId && picked.contactId !== deal.contact_id"
            :disabled="busy"
            data-link-contact
            @click="emit('linkClient', { entityType: 'contact', id: picked.contactId })"
          >Связать контакт</FxButton>
          <FxButton
            v-if="picked.companyMode === 'existing' && picked.companyId && picked.companyId !== deal.crm_company_id"
            :disabled="busy"
            data-link-company
            @click="emit('linkClient', { entityType: 'company', id: picked.companyId })"
          >Связать компанию</FxButton>
        </template>
        <div v-if="canEditDeal && mobileTab !== 'items'" class="deal-fields" data-testid="deal-fields-form">
          <FxInput
            :value="editTitle"
            placeholder="Название сделки"
            :disabled="busy"
            data-testid="deal-edit-title"
            @update:value="onTitleInput"
          />
          <FxInput
            v-if="!amountRedacted"
            :value="editAmount"
            placeholder="Сумма (minor units)"
            :disabled="busy"
            data-testid="deal-edit-amount"
            @update:value="onAmountInput"
          />
          <FxButton size="small" type="primary" :disabled="busy" data-testid="deal-save-fields" @click="saveDealFields">
            Сохранить поля
          </FxButton>
          <FxButton v-if="fieldsDirty" size="small" quaternary :disabled="busy" data-testid="deal-reset-fields" @click="resetFieldDrafts">
            Сбросить
          </FxButton>
        </div>
        <FxAlert v-if="localFieldError" type="warning" :title="localFieldError" data-testid="deal-field-validation-error" />

        <div v-if="deal.sourceRef && mobileTab !== 'items'" class="deal-chatom-link" data-testid="deal-chatom-link">
          <FxText size="xs" muted>Связанный чат Chatom: {{ deal.sourceRef.id }}</FxText>
        </div>

        <div class="deal-items-entry" :class="{ 'mobile-hidden': mobileTab !== 'items' }" data-testid="deal-items-section">
          <FxFlex justify="space-between" align="center" gap="xs">
            <FxText as="h3" size="sm" weight="semibold">Позиции и предложения</FxText>
            <FxButton
              size="small"
              secondary
              :disabled="busy"
              data-testid="deal-open-quote"
              @click="emit('openQuote', { dealId: deal.id, dealVersion: deal.version })"
            >
              Открыть предложения
            </FxButton>
          </FxFlex>
        </div>

        <div class="deal-history" :class="{ 'mobile-hidden': mobileTab !== 'data' }" data-testid="deal-stage-history">
          <FxText as="h3" size="sm" weight="semibold">Хронология стадий</FxText>
          <ul v-if="deal.stage_history && deal.stage_history.length > 0">
            <li v-for="entry in deal.stage_history" :key="entry.id">
              <span>#{{ entry.visit_seq }} · {{ entry.transition_kind }} · </span>
              <span>{{ stageNameById.get(entry.to_stage_id) ?? entry.to_stage_id }}</span>
            </li>
          </ul>
          <FxText v-else size="xs" muted>История переходов пуста.</FxText>
        </div>
      </div>

      <div class="deal-panel__col" :class="{ 'mobile-hidden': mobileTab !== 'history' }">
        <NextActivity
          v-if="showNextActivityPrompt"
          :deal-id="deal.id"
          :stage-name="stageNameById.get(deal.stage_id)"
          :busy="nextActivityBusy || busy"
          :error="nextActivityError"
          :forbidden="nextActivityForbidden"
          :validation-details="nextActivityValidationDetails"
          :initial-type="nextActivityInitialType"
          :success-seq="nextActivitySuccessSeq"
          @create="emit('createNextActivity', $event)"
          @cancel="emit('dismissNextActivity')"
        />

        <ActivityTimeline
          :key="deal.id"
          @create-task="emit('createTask')"          v-if="timeline !== undefined || timelineForbidden || timelineError || timelineLoading"
          :entries="timeline ?? []"
          :has-more="timelineHasMore"
          :busy="busy"
          :loading="timelineLoading"
          :error="timelineError"
          :forbidden="timelineForbidden"
          :can-complete="canCompleteActivity"
          :completing-id="completingActivityId"
          :can-add-note="canAddTimelineNote"
          :note-busy="noteBusy"
          :note-error="noteError"
          :note-success-seq="noteSuccessSeq"
          @filter-change="emit('timelineFilterChange', $event)"
          @load-more="emit('timelineLoadMore')"
          @retry="emit('timelineRetry')"
          @complete-activity="emit('completeActivity', $event)"
          @create-note="emit('createNote', $event)"
          @open-entry="emit('openTimelineEntry', $event)"
          @quick-action="emit('requestNextActivity', $event)"
        />
      </div>
    </div>
  </FxSurface>
</template>

<style scoped>
.deal-panel {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: var(--spacing-md, 16px);
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: var(--radius-md, 8px);
  background: var(--color-bg-elevated, transparent);
}
.deal-panel__details,
.deal-blocker-list {
  margin: 4px 0 0;
  padding-left: 18px;
  font-size: 12px;
}
.deal-inline-box {
  padding: var(--spacing-sm, 12px);
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: 6px;
}
.stage-strip {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.stage-pill {
  padding: 6px 10px;
  border-radius: 6px;
  border: 1px solid var(--fx-border, var(--color-border, #d0d7de));
  background: transparent;
  cursor: pointer;
}
.stage-pill.active {
  font-weight: 600;
  border-color: var(--fx-accent, var(--color-action-primary, #2563eb));
}
.stage-pill:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}
.deal-panel__grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  gap: 12px;
  align-items: start;
}
.deal-panel__col {
  display: flex;
  flex-direction: column;
  gap: 10px;
  min-width: 0;
}
.deal-fields {
  display: flex;
  gap: 8px;
  align-items: center;
  flex-wrap: wrap;
}
.deal-items-entry {
  padding: 8px 10px;
  border: 1px solid var(--color-border, #d0d7de);
  border-radius: 6px;
}
.deal-mobile-tabs {
  display: none;
  gap: 6px;
}
.deal-mobile-tab {
  flex: 1 1 0;
  padding: 6px 8px;
  border-radius: 6px;
  border: 1px solid var(--color-border, #d0d7de);
  background: transparent;
  cursor: pointer;
}
.deal-mobile-tab.active {
  font-weight: 600;
  border-color: var(--color-action-primary, #2563eb);
}
@media (max-width: 768px) {
  .deal-panel__grid {
    grid-template-columns: minmax(0, 1fr);
  }
  .deal-mobile-tabs {
    display: flex;
  }
  .mobile-hidden {
    display: none;
  }
}
</style>
