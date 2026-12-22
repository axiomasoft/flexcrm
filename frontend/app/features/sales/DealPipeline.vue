<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxTag, FxText } from '~/components/ui/controls'
import {
  aggregateMinorByCurrency,
  formatCurrencyTotals,
  formatMinorAmount,
  type SalesDealRow,
  type SalesDealStageSummary,
} from './ClientPicker.vue'

const props = withDefaults(
  defineProps<{
    deals: readonly SalesDealRow[]
    stages: readonly SalesDealStageSummary[]
    amountRedacted?: boolean
    canMoveStage?: boolean
    movingDealId?: string | null
    selectedDealId?: string | null
  }>(),
  {
    amountRedacted: false,
    canMoveStage: true,
    movingDealId: null,
    selectedDealId: null,
  },
)

const emit = defineEmits<{
  'move-deal': [payload: { deal: SalesDealRow; targetStageId: string; method: 'drag' | 'keyboard' | 'menu' }]
  'select-deal': [deal: SalesDealRow]
}>()

const rootEl = ref<HTMLElement | null>(null)
const draggingDealId = ref<string | null>(null)
const dragOverStageId = ref<string | null>(null)
const activeStageTabId = ref<string | null>(null)

const menuDealId = ref<string | null>(null)
const selectedTargetStageId = ref<string>('')

const orderedStages = computed<SalesDealStageSummary[]>(() =>
  [...props.stages].sort((a, b) => a.sort_order - b.sort_order || a.id.localeCompare(b.id)),
)

watch(
  orderedStages,
  (list) => {
    if (list.length === 0) {
      activeStageTabId.value = null
      return
    }
    if (!activeStageTabId.value || !list.some((s) => s.id === activeStageTabId.value)) {
      activeStageTabId.value = list[0]!.id
    }
  },
  { immediate: true },
)

const dealsByStage = computed(() => {
  const map = new Map<string, SalesDealRow[]>()
  for (const stage of orderedStages.value) {
    map.set(stage.id, [])
  }
  for (const deal of props.deals) {
    const bucket = map.get(deal.stage_id)
    if (bucket) bucket.push(deal)
  }
  return map
})

const overallTotals = computed(() =>
  aggregateMinorByCurrency(props.deals, props.amountRedacted),
)

const overallTotalsText = computed(() =>
  formatCurrencyTotals(overallTotals.value, props.amountRedacted),
)

function stageTotalsText(stageId: string): string {
  const list = dealsByStage.value.get(stageId) ?? []
  if (props.amountRedacted) return 'Скрыто'
  if (list.length === 0) return '—'
  return formatCurrencyTotals(aggregateMinorByCurrency(list, false), false)
}

function dealClientLabel(deal: SalesDealRow): string {
  const label = deal.client_name || deal.company_name || deal.requester_company_name
  return typeof label === 'string' && label.trim() ? label.trim() : 'Клиент не указан'
}

function dealOwnerLabel(deal: SalesDealRow): string {
  return deal.owner_id ? deal.owner_id.slice(0, 8) : 'Не назначен'
}

function dealAmountLabel(deal: SalesDealRow): string {
  if (props.amountRedacted) return 'Скрыто'
  return formatMinorAmount(deal.amount_minor, deal.currency ?? 'RUB')
}

function statusTagType(status: SalesDealRow['status']): 'success' | 'error' | 'info' {
  if (status === 'won') return 'success'
  if (status === 'lost') return 'error'
  return 'info'
}

function isDealBusy(dealId: string): boolean {
  return props.movingDealId === dealId
}

function onDragStart(deal: SalesDealRow, event: DragEvent): void {
  if (!props.canMoveStage || isDealBusy(deal.id)) {
    event.preventDefault()
    return
  }
  draggingDealId.value = deal.id
  if (event.dataTransfer) {
    event.dataTransfer.effectAllowed = 'move'
    event.dataTransfer.setData('text/plain', deal.id)
  }
}

function onDragEnd(): void {
  draggingDealId.value = null
  dragOverStageId.value = null
}

function onDragOver(stageId: string, event: DragEvent): void {
  if (!props.canMoveStage) return
  event.preventDefault()
  dragOverStageId.value = stageId
  if (event.dataTransfer) {
    event.dataTransfer.dropEffect = 'move'
  }
}

function onDragLeave(stageId: string): void {
  if (dragOverStageId.value === stageId) {
    dragOverStageId.value = null
  }
}

function onDrop(targetStageId: string, event: DragEvent): void {
  event.preventDefault()
  dragOverStageId.value = null
  if (!props.canMoveStage) return
  const rawId = event.dataTransfer?.getData('text/plain') || draggingDealId.value
  draggingDealId.value = null
  if (!rawId) return
  const deal = props.deals.find((d) => d.id === rawId)
  if (!deal || deal.stage_id === targetStageId || isDealBusy(deal.id)) return
  emit('move-deal', { deal, targetStageId, method: 'drag' })
}

function openMoveMenu(deal: SalesDealRow): void {
  if (!props.canMoveStage || isDealBusy(deal.id)) return
  menuDealId.value = deal.id
  const nextStage = orderedStages.value.find((s) => s.id !== deal.stage_id)
  selectedTargetStageId.value = nextStage?.id ?? deal.stage_id
}

async function closeMoveMenu(): Promise<void> {
  const prevId = menuDealId.value
  menuDealId.value = null
  if (prevId && rootEl.value) {
    await nextTick()
    const trigger = rootEl.value.querySelector<HTMLElement>(`[data-deal-move-trigger="${prevId}"]`)
    trigger?.focus({ preventScroll: true })
  }
}

function confirmMenuMove(deal: SalesDealRow): void {
  if (!props.canMoveStage || isDealBusy(deal.id)) return
  const targetStageId = selectedTargetStageId.value
  if (!targetStageId || targetStageId === deal.stage_id) {
    void closeMoveMenu()
    return
  }
  menuDealId.value = null
  emit('move-deal', { deal, targetStageId, method: 'menu' })
}

function onCardKeydown(deal: SalesDealRow, event: KeyboardEvent): void {
  if (event.key === 'Escape' && menuDealId.value === deal.id) {
    event.preventDefault()
    void closeMoveMenu()
    return
  }
  if (!props.canMoveStage || isDealBusy(deal.id)) return
  if (!event.altKey) return

  const stageIdx = orderedStages.value.findIndex((s) => s.id === deal.stage_id)
  if (stageIdx < 0) return

  if (event.key === 'ArrowRight' && stageIdx < orderedStages.value.length - 1) {
    event.preventDefault()
    const nextStage = orderedStages.value[stageIdx + 1]!
    emit('move-deal', { deal, targetStageId: nextStage.id, method: 'keyboard' })
  } else if (event.key === 'ArrowLeft' && stageIdx > 0) {
    event.preventDefault()
    const prevStage = orderedStages.value[stageIdx - 1]!
    emit('move-deal', { deal, targetStageId: prevStage.id, method: 'keyboard' })
  }
}
</script>

<template>
  <section ref="rootEl" class="fx-deal-pipeline" aria-label="Воронка сделок" data-deal-pipeline>
    <div
      class="fx-deal-pipeline__stage-tabs"
      role="tablist"
      aria-label="Стадии воронки"
      data-pipeline-stage-tabs
    >
      <button
        v-for="stage in orderedStages"
        :key="stage.id"
        type="button"
        role="tab"
        class="fx-deal-stage-tab"
        :class="{ '--active': activeStageTabId === stage.id }"
        :aria-selected="activeStageTabId === stage.id"
        :data-pipeline-stage-tab="stage.id"
        @click="activeStageTabId = stage.id"
      >
        <span>{{ stage.name }}</span>
        <span class="fx-deal-stage-tab__count">{{ (dealsByStage.get(stage.id) ?? []).length }}</span>
      </button>
    </div>

    <div class="fx-deal-pipeline__columns" role="list">
      <article
        v-for="stage in orderedStages"
        :key="stage.id"
        class="fx-deal-column"
        :class="{
          '--drag-over': dragOverStageId === stage.id,
          '--mobile-active': activeStageTabId === stage.id,
        }"
        role="listitem"
        :data-pipeline-stage="stage.id"
        :data-stage-semantics="stage.semantics"
        @dragover="onDragOver(stage.id, $event)"
        @dragleave="onDragLeave(stage.id)"
        @drop="onDrop(stage.id, $event)"
      >
        <header class="fx-deal-column__header">
          <div class="fx-deal-column__title-row">
            <span
              v-if="stage.color_hex"
              class="fx-deal-column__dot"
              :style="{ backgroundColor: stage.color_hex }"
              aria-hidden="true"
            />
            <h3 class="fx-deal-column__title">{{ stage.name }}</h3>
            <FxTag size="small" :bordered="false" :data-stage-count="stage.id">
              {{ (dealsByStage.get(stage.id) ?? []).length }}
            </FxTag>
          </div>
          <div class="fx-deal-column__total" :data-stage-total="stage.id">
            {{ stageTotalsText(stage.id) }}
          </div>
        </header>

        <div class="fx-deal-column__cards">
          <div
            v-for="deal in dealsByStage.get(stage.id) ?? []"
            :key="deal.id"
            class="fx-deal-card"
            :class="{
              '--selected': selectedDealId === deal.id,
              '--moving': isDealBusy(deal.id),
            }"
            tabindex="0"
            :draggable="canMoveStage && !isDealBusy(deal.id)"
            :data-deal-card="deal.id"
            :data-deal-stage="deal.stage_id"
            :data-deal-version="deal.version"
            @dragstart="onDragStart(deal, $event)"
            @dragend="onDragEnd"
            @keydown="onCardKeydown(deal, $event)"
          >
            <div class="fx-deal-card__head">
              <button
                type="button"
                class="fx-deal-card__title"
                :data-open-deal="deal.id"
                @click="emit('select-deal', deal)"
              >
                {{ deal.title }}
              </button>
              <FxTag size="small" :type="statusTagType(deal.status)">
                {{ deal.status }}
              </FxTag>
            </div>

            <div class="fx-deal-card__amount" :data-deal-amount="deal.id">
              {{ dealAmountLabel(deal) }}
            </div>

            <dl class="fx-deal-card__meta">
              <div>
                <dt>Клиент</dt>
                <dd>{{ dealClientLabel(deal) }}</dd>
              </div>
              <div>
                <dt>Владелец</dt>
                <dd>{{ dealOwnerLabel(deal) }}</dd>
              </div>
              <div v-if="deal.next_activity_title || deal.next_activity_at">
                <dt>Следующее дело</dt>
                <dd>{{ deal.next_activity_title || deal.next_activity_at }}</dd>
              </div>
            </dl>

            <div class="fx-deal-card__actions">
              <FxButton
                v-if="canMoveStage && orderedStages.length > 1"
                size="tiny"
                secondary
                :disabled="isDealBusy(deal.id)"
                :data-deal-move-trigger="deal.id"
                @click="openMoveMenu(deal)"
              >
                Перевести
              </FxButton>
              <FxText depth="3" class="fx-deal-card__hint">
                v{{ deal.version }}
              </FxText>
            </div>

            <div
              v-if="menuDealId === deal.id"
              class="fx-deal-move-menu"
              role="dialog"
              :aria-label="`Перевести сделку ${deal.title}`"
              :data-deal-move-menu="deal.id"
              @keydown.esc.stop.prevent="closeMoveMenu"
            >
              <label class="fx-deal-move-menu__label">
                Целевая стадия
                <select
                  v-model="selectedTargetStageId"
                  class="fx-deal-move-menu__select"
                  :data-deal-move-select="deal.id"
                >
                  <option
                    v-for="opt in orderedStages"
                    :key="opt.id"
                    :value="opt.id"
                    :disabled="opt.id === deal.stage_id"
                  >
                    {{ opt.name }}{{ opt.id === deal.stage_id ? ' (текущая)' : '' }}
                  </option>
                </select>
              </label>
              <div class="fx-deal-move-menu__actions">
                <FxButton
                  size="tiny"
                  type="primary"
                  :disabled="!selectedTargetStageId || selectedTargetStageId === deal.stage_id || isDealBusy(deal.id)"
                  :data-deal-move-apply="deal.id"
                  @click="confirmMenuMove(deal)"
                >
                  Применить
                </FxButton>
                <FxButton
                  size="tiny"
                  secondary
                  :data-deal-move-cancel="deal.id"
                  @click="closeMoveMenu"
                >
                  Отмена
                </FxButton>
              </div>
            </div>
          </div>

          <div
            v-if="(dealsByStage.get(stage.id) ?? []).length === 0"
            class="fx-deal-column__empty"
            :data-stage-empty="stage.id"
          >
            Нет сделок на стадии
          </div>
        </div>
      </article>
    </div>

    <footer class="fx-deal-pipeline__summary" data-pipeline-summary>
      <span>Всего сделок: <strong>{{ deals.length }}</strong></span>
      <span data-pipeline-overall-total>Итого: <strong>{{ overallTotalsText }}</strong></span>
      <FxText depth="3" class="fx-deal-pipeline__kbd-hint">
        Перемещение без мыши: «Перевести» или Alt+←/→ на карточке
      </FxText>
    </footer>
  </section>
</template>

<style scoped lang="scss">
.fx-deal-pipeline {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.fx-deal-pipeline__stage-tabs {
  display: none;
  gap: var(--spacing-xs);
  overflow-x: auto;
  padding-bottom: 2px;
}

.fx-deal-stage-tab {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 12px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  font: inherit;
  white-space: nowrap;
  cursor: pointer;

  &.--active {
    border-color: var(--color-action-primary);
    background: var(--color-action-primary);
    color: var(--color-on-primary);
  }
}

.fx-deal-stage-tab__count {
  font-size: 12px;
  opacity: 0.85;
}

.fx-deal-pipeline__columns {
  display: flex;
  gap: var(--spacing-sm);
  overflow-x: auto;
  padding-bottom: var(--spacing-xs);
  align-items: flex-start;
}

.fx-deal-column {
  flex: 1 0 264px;
  min-width: 264px;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  padding: var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);

  &.--drag-over {
    border-color: var(--color-action-primary);
    background: var(--color-bg-elevated);
  }
}

.fx-deal-column__header {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding-bottom: var(--spacing-xs);
  border-bottom: 1px solid var(--color-border);
}

.fx-deal-column__title-row {
  display: flex;
  align-items: center;
  gap: 6px;
}

.fx-deal-column__dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  flex-shrink: 0;
}

.fx-deal-column__title {
  margin: 0;
  font-size: 14px;
  font-weight: 600;
  flex: 1 1 auto;
}

.fx-deal-column__total {
  font-size: 13px;
  font-weight: 600;
  color: var(--color-text);
}

.fx-deal-column__cards {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  min-height: 72px;
}

.fx-deal-card {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
  outline: none;

  &:focus-visible {
    border-color: var(--color-action-primary);
    box-shadow: 0 0 0 2px color-mix(in srgb, var(--color-action-primary) 25%, transparent);
  }

  &.--selected {
    border-color: var(--color-action-primary);
  }

  &.--moving {
    opacity: 0.65;
  }
}

.fx-deal-card__head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 6px;
}

.fx-deal-card__title {
  background: none;
  border: none;
  padding: 0;
  text-align: left;
  font: inherit;
  font-weight: 600;
  color: var(--color-link);
  cursor: pointer;

  &:hover {
    text-decoration: underline;
  }
}

.fx-deal-card__amount {
  font-size: 14px;
  font-weight: 600;
}

.fx-deal-card__meta {
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 2px;
  font-size: 12px;

  div {
    display: flex;
    justify-content: space-between;
    gap: 8px;
  }

  dt {
    color: var(--color-text-muted);
  }

  dd {
    margin: 0;
    text-align: right;
    overflow: hidden;
    text-overflow: ellipsis;
  }
}

.fx-deal-card__actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
  padding-top: 4px;
}

.fx-deal-card__hint {
  font-size: 11px;
}

.fx-deal-move-menu {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 8px;
  border: 1px solid var(--color-border-strong);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
}

.fx-deal-move-menu__label {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 12px;
}

.fx-deal-move-menu__select {
  padding: 4px 8px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  font: inherit;
}

.fx-deal-move-menu__actions {
  display: flex;
  gap: 6px;
}

.fx-deal-column__empty {
  padding: var(--spacing-md) var(--spacing-xs);
  text-align: center;
  font-size: 12px;
  color: var(--color-text-muted);
  border: 1px dashed var(--color-border);
  border-radius: var(--radius-md);
}

.fx-deal-pipeline__summary {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--spacing-md);
  padding: var(--spacing-sm) var(--spacing-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
  font-size: 13px;
}

.fx-deal-pipeline__kbd-hint {
  margin-left: auto;
  font-size: 12px;
}

@media (max-width: 768px) {
  .fx-deal-pipeline__stage-tabs {
    display: flex;
  }

  .fx-deal-pipeline__columns {
    overflow-x: visible;
  }

  .fx-deal-column {
    display: none;
    flex: 1 1 100%;
    min-width: 0;

    &.--mobile-active {
      display: flex;
    }
  }

  .fx-deal-pipeline__kbd-hint {
    margin-left: 0;
  }
}
</style>
