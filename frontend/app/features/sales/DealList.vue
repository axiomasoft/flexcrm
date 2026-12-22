<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxFlex, FxTable, FxTag, FxText } from '~/components/ui/controls'
import {
  aggregateMinorByCurrency,
  formatCurrencyTotals,
  formatMinorAmount,
  type SalesDealRow,
  type SalesDealSort,
  type SalesDealStageSummary,
  type SalesSortDir,
} from './ClientPicker.vue'

const props = withDefaults(
  defineProps<{
    deals: readonly SalesDealRow[]
    stages: readonly SalesDealStageSummary[]
    sort: SalesDealSort
    dir: SalesSortDir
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
  sort: [field: SalesDealSort]
  'move-deal': [payload: { deal: SalesDealRow; targetStageId: string; method: 'menu' }]
  'select-deal': [deal: SalesDealRow]
}>()

const rootEl = ref<HTMLElement | null>(null)
const menuDealId = ref<string | null>(null)
const selectedTargetStageId = ref<string>('')

const orderedStages = computed<SalesDealStageSummary[]>(() =>
  [...props.stages].sort((a, b) => a.sort_order - b.sort_order || a.id.localeCompare(b.id)),
)

const stageNameById = computed(() => {
  const map = new Map<string, string>()
  for (const s of props.stages) map.set(s.id, s.name)
  return map
})

const overallTotalsText = computed(() =>
  formatCurrencyTotals(aggregateMinorByCurrency(props.deals, props.amountRedacted), props.amountRedacted),
)

function dealClientLabel(deal: SalesDealRow): string {
  const label = deal.client_name || deal.company_name || deal.requester_company_name
  return typeof label === 'string' && label.trim() ? label.trim() : '—'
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

function ariaSortFor(field: SalesDealSort): 'ascending' | 'descending' | 'none' {
  if (props.sort !== field) return 'none'
  return props.dir === 'asc' ? 'ascending' : 'descending'
}

function sortArrow(field: SalesDealSort): string {
  if (props.sort !== field) return ''
  return props.dir === 'asc' ? ' ↑' : ' ↓'
}

function openMoveMenu(deal: SalesDealRow): void {
  if (!props.canMoveStage || props.movingDealId === deal.id) return
  menuDealId.value = deal.id
  const nextStage = orderedStages.value.find((s) => s.id !== deal.stage_id)
  selectedTargetStageId.value = nextStage?.id ?? deal.stage_id
}

async function closeMoveMenu(): Promise<void> {
  const prevId = menuDealId.value
  menuDealId.value = null
  if (prevId && rootEl.value) {
    await nextTick()
    const trigger = rootEl.value.querySelector<HTMLElement>(`[data-deal-list-move-trigger="${prevId}"]`)
    trigger?.focus({ preventScroll: true })
  }
}

function confirmMenuMove(deal: SalesDealRow): void {
  if (!props.canMoveStage || props.movingDealId === deal.id) return
  const targetStageId = selectedTargetStageId.value
  if (!targetStageId || targetStageId === deal.stage_id) {
    void closeMoveMenu()
    return
  }
  menuDealId.value = null
  emit('move-deal', { deal, targetStageId, method: 'menu' })
}
</script>

<template>
  <section ref="rootEl" class="fx-deal-list" aria-label="Список сделок" data-deal-list>
    <div class="fx-deal-list__table-wrap">
      <FxTable :bordered="false" :single-line="false" data-deals-table>
        <thead>
          <tr>
            <th :aria-sort="ariaSortFor('title')">
              <button
                type="button"
                class="fx-deal-sort-btn"
                data-deal-sort="title"
                @click="emit('sort', 'title')"
              >
                Сделка{{ sortArrow('title') }}
              </button>
            </th>
            <th>Стадия</th>
            <th>Клиент</th>
            <th :aria-sort="ariaSortFor('amount_minor')">
              <button
                type="button"
                class="fx-deal-sort-btn"
                data-deal-sort="amount_minor"
                @click="emit('sort', 'amount_minor')"
              >
                Сумма{{ sortArrow('amount_minor') }}
              </button>
            </th>
            <th>Владелец</th>
            <th>Следующее дело</th>
            <th>Статус</th>
            <th :aria-sort="ariaSortFor('updated_at')">
              <button
                type="button"
                class="fx-deal-sort-btn"
                data-deal-sort="updated_at"
                @click="emit('sort', 'updated_at')"
              >
                Обновлено{{ sortArrow('updated_at') }}
              </button>
            </th>
            <th>Действия</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="deal in deals"
            :key="deal.id"
            :class="{ '--selected': selectedDealId === deal.id }"
            :data-deal-row="deal.id"
            :data-deal-stage="deal.stage_id"
            :data-deal-version="deal.version"
          >
            <td>
              <button
                type="button"
                class="fx-deal-list__title"
                :data-open-deal="deal.id"
                @click="emit('select-deal', deal)"
              >
                {{ deal.title }}
              </button>
              <div class="fx-deal-list__sub">v{{ deal.version }}</div>
            </td>
            <td>{{ stageNameById.get(deal.stage_id) ?? deal.stage_id }}</td>
            <td>{{ dealClientLabel(deal) }}</td>
            <td :data-deal-amount="deal.id">{{ dealAmountLabel(deal) }}</td>
            <td>{{ deal.owner_id ? deal.owner_id.slice(0, 8) : 'Не назначен' }}</td>
            <td>{{ deal.next_activity_title || deal.next_activity_at || '—' }}</td>
            <td>
              <FxTag size="small" :type="statusTagType(deal.status)">
                {{ deal.status }}
              </FxTag>
            </td>
            <td>{{ deal.updated_at ? deal.updated_at.slice(0, 10) : '—' }}</td>
            <td>
              <FxFlex :size="6" align="center" wrap>
                <FxButton
                  v-if="canMoveStage && orderedStages.length > 1"
                  size="tiny"
                  secondary
                  :disabled="movingDealId === deal.id"
                  :data-deal-list-move-trigger="deal.id"
                  @click="openMoveMenu(deal)"
                >
                  Перевести
                </FxButton>
                <FxButton
                  size="tiny"
                  secondary
                  type="primary"
                  :data-deal-list-open="deal.id"
                  @click="emit('select-deal', deal)"
                >
                  Открыть
                </FxButton>
              </FxFlex>

              <div
                v-if="menuDealId === deal.id"
                class="fx-deal-list-move-menu"
                role="dialog"
                :aria-label="`Перевести сделку ${deal.title}`"
                :data-deal-list-move-menu="deal.id"
                @keydown.esc.stop.prevent="closeMoveMenu"
              >
                <select
                  v-model="selectedTargetStageId"
                  class="fx-deal-list-move-menu__select"
                  :data-deal-list-move-select="deal.id"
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
                <FxButton
                  size="tiny"
                  type="primary"
                  :disabled="!selectedTargetStageId || selectedTargetStageId === deal.stage_id || movingDealId === deal.id"
                  :data-deal-list-move-apply="deal.id"
                  @click="confirmMenuMove(deal)"
                >
                  Применить
                </FxButton>
                <FxButton
                  size="tiny"
                  secondary
                  :data-deal-list-move-cancel="deal.id"
                  @click="closeMoveMenu"
                >
                  Отмена
                </FxButton>
              </div>
            </td>
          </tr>
        </tbody>
      </FxTable>
    </div>

    <footer class="fx-deal-list__summary" data-list-summary>
      <span>Всего сделок: <strong>{{ deals.length }}</strong></span>
      <span data-list-overall-total>Итого: <strong>{{ overallTotalsText }}</strong></span>
      <FxText depth="3">Разные валюты выводятся раздельно без прямого сложения</FxText>
    </footer>
  </section>
</template>

<style scoped lang="scss">
.fx-deal-list {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.fx-deal-list__table-wrap {
  overflow-x: auto;
}

.fx-deal-sort-btn {
  background: none;
  border: none;
  padding: 0;
  font: inherit;
  font-weight: 600;
  color: inherit;
  cursor: pointer;

  &:hover {
    color: var(--color-link);
  }
}

.fx-deal-list__title {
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

.fx-deal-list__sub {
  font-size: 12px;
  color: var(--color-text-muted);
}

.fx-deal-list-move-menu {
  margin-top: 6px;
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}

.fx-deal-list-move-menu__select {
  padding: 4px 8px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  font: inherit;
}

.fx-deal-list__summary {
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
</style>
