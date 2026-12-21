<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxFlex, FxInput, FxSelect, FxTag, FxText } from '~/components/ui/controls'
import ActivityTimeline, { type DealTimelineEntry } from './ActivityTimeline.vue'
import { formatMinorAmount, newSalesIdempotencyKey } from './ClientPicker.vue'
import NextActivity from './NextActivity.vue'

export interface DealClosePreview {
  dealId: string
  targetStageId: string
  currentVersion: number
  canClose: boolean
  partial: boolean
  blockers: Array<{ kind: string; [key: string]: unknown }>
  openTasks: Array<{ id: string; title: string; status: string; version: number }>
  activeQuotes: Array<{ id: string; quote_id: string; kind: string; status: string }>
  openActivities: Array<{ id: string; subject: string; status: string }>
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
  total_amount_minor?: number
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
  stage_history?: DealStageHistoryEntry[]
  sourceRef?: { type: string; id: string } | null
}

export interface LostReasonOption {
  id: string
  name: string
  code: string
  entity_scope: string
}

const props = defineProps<{
  deal: DealRecord | null
  stages: DealStageSummary[]
  lostReasons: LostReasonOption[]
  canMoveStage: boolean
  canEditDeal: boolean
  timeline?: DealTimelineEntry[]
  timelineHasMore?: boolean
  closePreview?: DealClosePreview | null
  showNextActivityPrompt?: boolean
  busy?: boolean
  error?: string | null
}>()

const emit = defineEmits<{
  close: []
  moveStage: [payload: { dealId: string; stageId: string; version: number; lostReasonId?: string; idempotencyKey: string }]
  previewClose: [payload: { dealId: string; targetStageId: string; expectedVersion: number }]
  createNextActivity: [payload: { dealId: string; activityType: 'call' | 'meeting' | 'email'; subject: string; startsAt: string; endsAt: string; idempotencyKey: string }]
  dismissNextActivity: []
  timelineFilterChange: [payload: { actionable: boolean | null; source: string | null }]
  timelineLoadMore: []
  saveFields: [payload: { dealId: string; version: number; fields: Record<string, unknown>; idempotencyKey: string }]
  refresh: [dealId: string]
  openQuote: [payload: { dealId: string; dealVersion: number }]
}>()

const pendingLostStageId = ref<string | null>(null)
const selectedLostReasonId = ref<string>('')
const editTitle = ref<string>('')
const editAmount = ref<string>('')

watch(
  () => props.deal,
  (next) => {
    pendingLostStageId.value = null
    selectedLostReasonId.value = ''
    editTitle.value = next?.title ?? ''
    editAmount.value = next?.amount_minor !== undefined && next?.amount_minor !== null ? String(next.amount_minor) : ''
  },
  { immediate: true },
)

const orderedStages = computed(() =>
  [...props.stages].sort((a, b) => a.sort_order - b.sort_order || a.id.localeCompare(b.id)),
)

const lostReasonOptions = computed(() =>
  props.lostReasons
    .filter((r) => r.entity_scope === 'deal' || r.entity_scope === 'all')
    .map((r) => ({ value: r.id, label: r.name })),
)

const stageNameById = computed(() => {
  const map = new Map<string, string>()
  for (const s of props.stages) map.set(s.id, s.name)
  return map
})

function onStageClick(stage: DealStageSummary) {
  if (!props.deal || !props.canMoveStage || props.busy) return
  if (stage.id === props.deal.stage_id) return
  if (stage.semantics === 'won') {
    emit('previewClose', {
      dealId: props.deal.id,
      targetStageId: stage.id,
      expectedVersion: props.deal.version,
    })
    return
  }
  if (stage.semantics === 'lost') {
    pendingLostStageId.value = stage.id
    return
  }
  emit('moveStage', {
    dealId: props.deal.id,
    stageId: stage.id,
    version: props.deal.version,
    idempotencyKey: newSalesIdempotencyKey('deal-stage'),
  })
}

function confirmLostMove() {
  if (!props.deal || !pendingLostStageId.value || !selectedLostReasonId.value) return
  emit('moveStage', {
    dealId: props.deal.id,
    stageId: pendingLostStageId.value,
    version: props.deal.version,
    lostReasonId: selectedLostReasonId.value,
    idempotencyKey: newSalesIdempotencyKey('deal-lost'),
  })
  pendingLostStageId.value = null
}

function saveDealFields() {
  if (!props.deal || !props.canEditDeal || props.busy) return
  const fields: Record<string, unknown> = {}
  if (editTitle.value.trim() && editTitle.value.trim() !== props.deal.title) {
    fields.title = editTitle.value.trim()
  }
  if (editAmount.value.trim() !== '' && /^\d+$/.test(editAmount.value.trim())) {
    if (String(props.deal.amount_minor ?? '') !== editAmount.value.trim()) {
      fields.amount_minor = editAmount.value.trim()
    }
  }
  if (Object.keys(fields).length === 0) return
  emit('saveFields', {
    dealId: props.deal.id,
    version: props.deal.version,
    fields,
    idempotencyKey: newSalesIdempotencyKey('deal-patch'),
  })
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    emit('close')
  }
}

onMounted(() => window.addEventListener('keydown', onKeydown))
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown))
</script>

<template>
  <FxSurface v-if="deal" class="deal-panel" data-testid="deal-panel" padding="lg">
    <FxFlex justify="space-between" align="center" gap="sm">
      <div>
        <FxText as="h2" size="lg" weight="semibold">{{ deal.title }}</FxText>
        <FxFlex gap="xs" align="center">
          <FxTag :type="deal.status === 'won' ? 'success' : deal.status === 'lost' ? 'error' : 'info'">
            {{ deal.status }}
          </FxTag>
          <FxText size="xs" muted>v{{ deal.version }}</FxText>
          <FxText v-if="deal.amount_minor !== undefined && deal.amount_minor !== null" size="sm" weight="medium">
            {{ formatMinorAmount(deal.amount_minor, deal.currency ?? 'RUB') }}
          </FxText>
        </FxFlex>
      </div>
      <FxFlex gap="xs">
        <FxButton size="sm" variant="ghost" @click="emit('refresh', deal.id)">Обновить</FxButton>
        <FxButton size="sm" variant="ghost" data-testid="deal-panel-close" @click="emit('close')">Закрыть</FxButton>
      </FxFlex>
    </FxFlex>

    <FxAlert v-if="error" type="error" :title="error" />

    <div class="stage-strip" role="list" aria-label="Стадии сделки" data-testid="deal-stage-strip">
      <button
        v-for="stage in orderedStages"
        :key="stage.id"
        type="button"
        class="stage-pill"
        :class="{ active: stage.id === deal.stage_id }"
        :disabled="!canMoveStage || busy"
        :data-stage-id="stage.id"
        @click="onStageClick(stage)"
      >
        {{ stage.name }}
      </button>
    </div>

    <FxSurface v-if="pendingLostStageId" padding="sm" data-testid="deal-lost-reason-box">
      <FxFlex direction="column" gap="xs">
        <FxText size="sm" weight="medium">Выберите причину проигрыша</FxText>
        <FxSelect v-model:value="selectedLostReasonId" :options="lostReasonOptions" placeholder="Причина потери" />
        <FxFlex gap="xs">
          <FxButton size="sm" :disabled="!selectedLostReasonId || busy" @click="confirmLostMove">Подтвердить</FxButton>
          <FxButton size="sm" variant="ghost" @click="pendingLostStageId = null">Отмена</FxButton>
        </FxFlex>
      </FxFlex>
    </FxSurface>

    <div v-if="canEditDeal" class="deal-fields" data-testid="deal-fields-form">
      <FxInput v-model:value="editTitle" placeholder="Название сделки" />
      <FxInput v-if="deal.amount_minor !== undefined" v-model:value="editAmount" placeholder="Сумма (minor units)" />
      <FxButton size="sm" :disabled="busy" @click="saveDealFields">Сохранить поля</FxButton>
    </div>

    <div v-if="deal.sourceRef" class="deal-chatom-link" data-testid="deal-chatom-link">
      <FxText size="xs" muted>Связанный чат Chatom: {{ deal.sourceRef.id }}</FxText>
    </div>

    <NextActivity
      v-if="showNextActivityPrompt"
      :deal-id="deal.id"
      :stage-name="stageNameById.get(deal.stage_id)"
      :busy="busy"
      @create="emit('createNextActivity', $event)"
      @cancel="emit('dismissNextActivity')"
    />

    <FxSurface v-if="closePreview" padding="sm" data-testid="deal-close-preview">
      <FxFlex direction="column" gap="xs">
        <FxText size="sm" weight="semibold">Предпросмотр закрытия сделки</FxText>
        <FxAlert v-if="closePreview.partial" type="warning" title="Часть источников недоступна: показан неполный предпросмотр." />
        <FxText v-if="closePreview.blockers.length > 0" size="xs" muted>
          Причины запрета: {{ closePreview.blockers.length }} (задач: {{ closePreview.openTasks.length }}, предложений: {{ closePreview.activeQuotes.length }}, дел: {{ closePreview.openActivities.length }})
        </FxText>
        <FxFlex gap="xs">
          <FxButton
            size="sm"
            :disabled="!closePreview.canClose || busy"
            data-testid="deal-close-confirm"
            @click="emit('moveStage', { dealId: deal.id, stageId: closePreview.targetStageId, version: closePreview.currentVersion, idempotencyKey: newSalesIdempotencyKey('deal-close') })"
          >
            Закрыть сделку
          </FxButton>
        </FxFlex>
      </FxFlex>
    </FxSurface>

    <div class="deal-history" data-testid="deal-stage-history">
      <FxText as="h3" size="sm" weight="semibold">Хронология стадий</FxText>
      <ul v-if="deal.stage_history && deal.stage_history.length > 0">
        <li v-for="entry in deal.stage_history" :key="entry.id">
          <span>#{{ entry.visit_seq }} · {{ entry.transition_kind }} · </span>
          <span>{{ stageNameById.get(entry.to_stage_id) ?? entry.to_stage_id }}</span>
        </li>
      </ul>
      <FxText v-else size="xs" muted>История переходов пуста.</FxText>
    </div>

    <ActivityTimeline
      v-if="timeline"
      :entries="timeline"
      :has-more="timelineHasMore"
      :busy="busy"
      @filter-change="emit('timelineFilterChange', $event)"
      @load-more="emit('timelineLoadMore')"
    />
  </FxSurface>
</template>

<style scoped>
.deal-panel {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.stage-strip {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.stage-pill {
  padding: 6px 10px;
  border-radius: 6px;
  border: 1px solid var(--fx-border, #d0d7de);
  background: transparent;
  cursor: pointer;
}
.stage-pill.active {
  font-weight: 600;
  border-color: var(--fx-accent, #2563eb);
}
.stage-pill:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}
.deal-fields {
  display: flex;
  gap: 8px;
  align-items: center;
}
</style>
