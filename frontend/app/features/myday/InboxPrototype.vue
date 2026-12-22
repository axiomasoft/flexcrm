<script setup lang="ts">
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'
import {
  FxCard,
  FxTag,
} from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxCounterBadge from '~/components/ui/FxCounterBadge.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import {
  MYDAY_SOURCE_LABELS,
  useMyDayPrototype,
  type MyDayApprovalItem,
  type MyDayApprovalStatus,
  type MyDayInboxItem,
  type MyDaySource,
} from './mydayMockData'

type InboxFilter = 'all' | 'unread' | 'action'
type InboxGroupBy = 'date' | 'source'

interface InboxGroup {
  readonly key: string
  readonly label: string
  readonly items: readonly MyDayInboxItem[]
  readonly unreadCount: number
}

const myday = useMyDayPrototype()

const activeFilter = ref<InboxFilter>('all')
const groupBy = ref<InboxGroupBy>('date')
const selectedSource = ref<MyDaySource | 'all'>('all')

const FILTER_OPTIONS: readonly { readonly value: InboxFilter; readonly label: string }[] = [
  { value: 'all', label: 'Все' },
  { value: 'unread', label: 'Непрочитанные' },
  { value: 'action', label: 'Ожидают решения' },
]

const GROUP_OPTIONS: readonly { readonly value: InboxGroupBy; readonly label: string }[] = [
  { value: 'date', label: 'По дате' },
  { value: 'source', label: 'По источнику' },
]

const DATE_GROUP_ORDER: readonly MyDayInboxItem['dateGroup'][] = ['today', 'yesterday', 'earlier']
const DATE_GROUP_LABELS: Readonly<Record<MyDayInboxItem['dateGroup'], string>> = {
  today: 'Сегодня',
  yesterday: 'Вчера',
  earlier: 'Ранее',
}

const APPROVAL_STATUS_META: Readonly<
  Record<MyDayApprovalStatus, { readonly label: string; readonly type: 'warning' | 'success' | 'error' | 'info' }>
> = {
  pending: { label: 'Ожидает решения', type: 'warning' },
  approved: { label: 'Согласовано', type: 'success' },
  returned: { label: 'Возвращено', type: 'error' },
  decided_by_other: { label: 'Решено другим', type: 'info' },
}

const approvalsById = computed(() => {
  const map = new Map<string, MyDayApprovalItem>()
  for (const item of myday.approvals.value) {
    map.set(item.id, item)
  }
  return map
})

const availableSources = computed<MyDaySource[]>(() => {
  const present = new Set<MyDaySource>()
  for (const item of myday.inbox.value) {
    present.add(item.source)
  }
  return [...present]
})

const actionItemsCount = computed(
  () => myday.inbox.value.filter((item) => item.requiresAction).length,
)

const filteredItems = computed<MyDayInboxItem[]>(() => {
  return myday.inbox.value.filter((item) => {
    if (selectedSource.value !== 'all' && item.source !== selectedSource.value) {
      return false
    }
    if (activeFilter.value === 'unread') {
      return !item.read
    }
    if (activeFilter.value === 'action') {
      return item.requiresAction
    }
    return true
  })
})

const groupedInbox = computed<InboxGroup[]>(() => {
  if (groupBy.value === 'date') {
    const groups: InboxGroup[] = []
    for (const dateKey of DATE_GROUP_ORDER) {
      const items = filteredItems.value.filter((item) => item.dateGroup === dateKey)
      if (items.length === 0) continue
      groups.push({
        key: `date-${dateKey}`,
        label: DATE_GROUP_LABELS[dateKey],
        items,
        unreadCount: items.filter((item) => !item.read).length,
      })
    }
    return groups
  }

  const bySource = new Map<MyDaySource, MyDayInboxItem[]>()
  for (const item of filteredItems.value) {
    const list = bySource.get(item.source)
    if (list) list.push(item)
    else bySource.set(item.source, [item])
  }

  const groups: InboxGroup[] = []
  for (const [source, items] of bySource.entries()) {
    groups.push({
      key: `source-${source}`,
      label: MYDAY_SOURCE_LABELS[source],
      items,
      unreadCount: items.filter((item) => !item.read).length,
    })
  }
  return groups
})

function filterCount(filter: InboxFilter): number {
  if (filter === 'unread') return myday.unreadInboxCount.value
  if (filter === 'action') return actionItemsCount.value
  return myday.inbox.value.length
}

function linkedApproval(item: MyDayInboxItem): MyDayApprovalItem | null {
  if (!item.linkedApprovalId) return null
  return approvalsById.value.get(item.linkedApprovalId) ?? null
}

function resetFilters(): void {
  activeFilter.value = 'all'
  selectedSource.value = 'all'
}

function resetDemo(): void {
  resetFilters()
  myday.reset()
}
</script>

<template>
  <section class="fx-inbox" data-myday-inbox>
    <header class="fx-inbox__header">
      <div class="fx-inbox__title-block">
        <div class="fx-inbox__title-row">
          <h1 class="fx-inbox__title">Входящие</h1>
          <FxTag size="small" type="warning" :bordered="false" data-prototype-badge>
            {{ myday.markerLabel }}
          </FxTag>
        </div>
        <p class="fx-inbox__subtitle">
          <span>{{ myday.dateLabel }}</span>
          <span aria-hidden="true">·</span>
          <span>Непрочитанных: <strong class="fx-tabular">{{ myday.unreadInboxCount.value }}</strong></span>
          <span aria-hidden="true">·</span>
          <span>Ожидают согласования: <strong class="fx-tabular">{{ myday.pendingApprovalsCount.value }}</strong></span>
        </p>
      </div>

      <div class="fx-inbox__controls">
        <RouterLink to="/my-day/today" class="fx-inbox__nav-link" data-link-today>
          <FxIcon name="back" :size="14" />
          Сегодня
        </RouterLink>
        <RouterLink to="/my-day/approvals" class="fx-inbox__nav-link" data-link-approvals>
          Согласования
          <FxCounterBadge :count="myday.pendingApprovalsCount.value" tone="primary" />
        </RouterLink>
        <FxButton
          size="small"
          secondary
          :disabled="myday.unreadInboxCount.value === 0"
          data-mark-all-read
          @click="myday.markAllInboxRead()"
        >
          Отметить все прочитанными
        </FxButton>
        <FxButton size="small" quaternary data-reset-demo @click="resetDemo">
          Сбросить
        </FxButton>
      </div>
    </header>

    <FxAlert type="info" :bordered="true" data-prototype-banner>
      <strong>{{ myday.markerLabel }}.</strong>
      События для ознакомления и задания, требующие решения, разделены.
      Отметка «Прочитано» <strong>не означает согласие</strong> и не меняет статус согласования.
    </FxAlert>

    <nav class="fx-inbox__counters" aria-label="Счётчики входящих">
      <button
        type="button"
        class="fx-inbox__counter-card"
        :class="{ '--active': activeFilter === 'unread' }"
        data-counter-inbox
        @click="activeFilter = 'unread'"
      >
        <span class="fx-inbox__counter-label">Непрочитанные</span>
        <span class="fx-inbox__counter-row">
          <span class="fx-inbox__counter-value fx-tabular">{{ myday.unreadInboxCount.value }}</span>
          <FxCounterBadge :count="myday.unreadInboxCount.value" tone="alert" />
        </span>
      </button>

      <button
        type="button"
        class="fx-inbox__counter-card"
        :class="{ '--active': activeFilter === 'action' }"
        data-counter-action-required
        @click="activeFilter = 'action'"
      >
        <span class="fx-inbox__counter-label">Требуют решения</span>
        <span class="fx-inbox__counter-value fx-tabular">{{ actionItemsCount }}</span>
      </button>

      <RouterLink to="/my-day/approvals" class="fx-inbox__counter-card" data-counter-approvals>
        <span class="fx-inbox__counter-label">Ожидают согласования</span>
        <span class="fx-inbox__counter-row">
          <span class="fx-inbox__counter-value fx-tabular">{{ myday.pendingApprovalsCount.value }}</span>
          <FxCounterBadge :count="myday.pendingApprovalsCount.value" tone="primary" />
        </span>
      </RouterLink>
    </nav>

    <!-- Filter and grouping toolbar -->
    <FxCard :bordered="true" class="fx-inbox__toolbar-card">
      <div class="fx-inbox__toolbar">
        <div class="fx-inbox__filter-group" role="group" aria-label="Фильтр событий">
          <FxButton
            v-for="option in FILTER_OPTIONS"
            :key="option.value"
            size="small"
            :type="activeFilter === option.value ? 'primary' : 'default'"
            :secondary="activeFilter !== option.value"
            :aria-pressed="activeFilter === option.value"
            :data-filter="option.value"
            @click="activeFilter = option.value"
          >
            {{ option.label }} ({{ filterCount(option.value) }})
          </FxButton>
        </div>

        <div class="fx-inbox__filter-group" role="group" aria-label="Группировка входящих">
          <span class="fx-inbox__toolbar-label">Группировка:</span>
          <FxButton
            v-for="option in GROUP_OPTIONS"
            :key="option.value"
            size="small"
            :type="groupBy === option.value ? 'primary' : 'default'"
            :quaternary="groupBy !== option.value"
            :aria-pressed="groupBy === option.value"
            :data-group-by="option.value"
            @click="groupBy = option.value"
          >
            {{ option.label }}
          </FxButton>
        </div>
      </div>

      <div
        v-if="availableSources.length > 1"
        class="fx-inbox__source-chips"
        role="group"
        aria-label="Фильтр по источнику"
      >
        <FxButton
          size="tiny"
          :type="selectedSource === 'all' ? 'primary' : 'default'"
          :secondary="selectedSource !== 'all'"
          :aria-pressed="selectedSource === 'all'"
          data-source-filter="all"
          @click="selectedSource = 'all'"
        >
          Все источники
        </FxButton>
        <FxButton
          v-for="source in availableSources"
          :key="source"
          size="tiny"
          :type="selectedSource === source ? 'primary' : 'default'"
          :secondary="selectedSource !== source"
          :aria-pressed="selectedSource === source"
          :data-source-filter="source"
          @click="selectedSource = source"
        >
          {{ MYDAY_SOURCE_LABELS[source] }}
        </FxButton>
      </div>
    </FxCard>

    <div class="fx-inbox__layout">
      <main class="fx-inbox__main">
        <FxCard v-if="groupedInbox.length === 0" :bordered="true" data-inbox-empty>
          <FxEmptyState
            icon="bell"
            :title="myday.isEmptyDay.value ? 'Во входящих пока пусто' : 'По выбранным фильтрам записей нет'"
            :description="
              myday.isEmptyDay.value
                ? 'В пустом демо-сценарии нет уведомлений и событий. Верните обычный день, чтобы увидеть примеры.'
                : 'Сбросьте фильтр статуса или источника, чтобы увидеть остальные события.'
            "
            :action-label="myday.isEmptyDay.value ? 'Вернуть обычный день' : 'Показать все'"
            @action="myday.isEmptyDay.value ? resetDemo() : resetFilters()"
          />
        </FxCard>

        <section
          v-for="group in groupedInbox"
          :key="group.key"
          class="fx-inbox__group"
          :data-inbox-group="group.key"
        >
          <FxCard :bordered="true">
            <div class="fx-inbox__section-head">
              <div class="fx-inbox__section-title-row">
                <h2>{{ group.label }}</h2>
                <FxTag size="small" :bordered="false">{{ group.items.length }}</FxTag>
                <FxCounterBadge v-if="group.unreadCount > 0" :count="group.unreadCount" tone="alert" />
              </div>
            </div>

            <ul class="fx-inbox__list">
              <li
                v-for="item in group.items"
                :key="item.id"
                class="fx-inbox__item"
                :class="{
                  '--unread': !item.read,
                  '--action': item.requiresAction,
                  '--read': item.read,
                }"
                :data-inbox-item="item.id"
              >
                <div class="fx-inbox__item-head">
                  <div class="fx-inbox__item-title-row">
                    <span
                      v-if="!item.read"
                      class="fx-inbox__unread-dot"
                      aria-label="Непрочитано"
                    />
                    <span class="fx-inbox__item-title">{{ item.title }}</span>
                  </div>

                  <div class="fx-inbox__tags">
                    <FxTag
                      v-if="item.requiresAction"
                      size="small"
                      type="warning"
                      :bordered="false"
                      data-requires-action-badge
                    >
                      Требует решения
                    </FxTag>
                    <FxTag v-else size="small" :bordered="false">
                      Ознакомление
                    </FxTag>

                    <FxTag
                      v-if="item.read"
                      size="small"
                      type="success"
                      :bordered="false"
                      data-read-badge
                    >
                      Прочитано
                    </FxTag>
                    <FxTag v-else size="small" type="info" :bordered="false" data-unread-badge>
                      Не прочитано
                    </FxTag>
                  </div>
                </div>

                <p class="fx-inbox__summary">{{ item.summary }}</p>

                <div class="fx-inbox__meta">
                  <FxTag size="small" :bordered="false">{{ item.sourceLabel }}</FxTag>
                  <span>{{ item.author }}</span>
                  <span aria-hidden="true">·</span>
                  <span>{{ item.dateLabel }}</span>
                  <span class="fx-tabular">{{ item.time }}</span>

                  <template v-if="linkedApproval(item)">
                    <span aria-hidden="true">·</span>
                    <FxTag
                      size="small"
                      :type="APPROVAL_STATUS_META[linkedApproval(item)!.status].type"
                      :bordered="false"
                      :data-linked-approval-status="linkedApproval(item)!.status"
                    >
                      Согласование: {{ APPROVAL_STATUS_META[linkedApproval(item)!.status].label }}
                    </FxTag>
                    <FxTag
                      v-if="myday.isApprovalStale(linkedApproval(item)!)"
                      size="small"
                      type="warning"
                      :bordered="false"
                    >
                      v{{ linkedApproval(item)!.version }} / v{{ linkedApproval(item)!.latestVersion }}
                    </FxTag>
                  </template>
                </div>

                <div class="fx-inbox__item-actions">
                  <div class="fx-inbox__action-buttons">
                    <FxButton
                      size="small"
                      :secondary="!item.read"
                      :quaternary="item.read"
                      :data-mark-read="item.id"
                      @click="myday.markInboxRead(item.id, !item.read)"
                    >
                      {{ item.read ? 'Отметить непрочитанным' : 'Отметить прочитанным' }}
                    </FxButton>

                    <RouterLink
                      v-if="item.linkedApprovalId"
                      :to="`/my-day/approvals?selected=${item.linkedApprovalId}`"
                      class="fx-inbox__primary-link"
                      :data-open-approval="item.linkedApprovalId"
                    >
                      Перейти к согласованию
                      <FxIcon name="next" :size="14" />
                    </RouterLink>

                    <RouterLink v-else :to="item.href" class="fx-inbox__inline-link">
                      Открыть источник
                      <FxIcon name="open" :size="14" />
                    </RouterLink>
                  </div>

                  <span v-if="item.requiresAction" class="fx-inbox__hint">
                    Прочтение не влияет на статус согласования
                  </span>
                </div>
              </li>
            </ul>
          </FxCard>
        </section>
      </main>

      <aside class="fx-inbox__side" aria-label="Пояснение и локальный журнал">
        <FxCard :bordered="true">
          <div class="fx-inbox__section-head">
            <div class="fx-inbox__section-title-row">
              <FxIcon name="check-square" :size="16" />
              <h3>Два разных типа событий</h3>
            </div>
          </div>
          <ul class="fx-inbox__legend">
            <li>
              <FxTag size="small" :bordered="false">Ознакомление</FxTag>
              <span>Упоминания, новости и комментарии — достаточно отметить прочитанным.</span>
            </li>
            <li>
              <FxTag size="small" type="warning" :bordered="false">Требует решения</FxTag>
              <span>Заявки на согласование. Решение принимается только в разделе «Согласования».</span>
            </li>
          </ul>
          <div class="fx-inbox__card-footer">
            <RouterLink to="/my-day/approvals" class="fx-inbox__inline-link">
              Открыть согласования ({{ myday.pendingApprovalsCount.value }})
              <FxIcon name="next" :size="14" />
            </RouterLink>
          </div>
        </FxCard>

        <FxCard :bordered="true" data-local-log>
          <div class="fx-inbox__section-head">
            <div class="fx-inbox__section-title-row">
              <FxIcon name="shield" :size="16" />
              <h3>Локальный журнал макета</h3>
            </div>
            <FxTag size="small" type="success" :bordered="false">0 запросов в сеть</FxTag>
          </div>
          <p v-if="myday.actionLog.value.length === 0" class="fx-inbox__muted">
            Действий пока нет. Отметки меняют только локальное состояние прототипа.
          </p>
          <ul v-else class="fx-inbox__log-list">
            <li v-for="entry in myday.actionLog.value" :key="entry.id">
              <span class="fx-tabular">{{ entry.time }}</span>
              <span>{{ entry.message }}</span>
            </li>
          </ul>
        </FxCard>
      </aside>
    </div>
  </section>
</template>

<style scoped lang="scss">
.fx-inbox {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
  max-width: 1280px;
  margin: 0 auto;
  min-width: 0;
  color: var(--color-text);

  &__header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: var(--spacing-md);
    flex-wrap: wrap;
  }

  &__title-block {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-2xs);
    min-width: 0;
  }

  &__title-row {
    display: flex;
    align-items: center;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
  }

  &__title {
    margin: 0;
    font-size: var(--text-2xl);
    line-height: 1.25;
    font-weight: 700;
  }

  &__subtitle {
    margin: 0;
    display: flex;
    align-items: center;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
    font-size: var(--text-sm);
    color: var(--color-text-muted);
  }

  &__controls {
    display: flex;
    align-items: center;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
  }

  &__nav-link {
    @include fx-focus-ring;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 10px;
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-bg-elevated);
    color: var(--color-text);
    font-size: var(--text-xs);
    font-weight: 600;
    text-decoration: none;

    &:hover {
      border-color: var(--color-border-strong);
      background: var(--color-bg-subtle);
    }
  }

  &__counters {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: var(--spacing-xs);
    min-width: 0;
  }

  &__counter-card {
    @include fx-focus-ring;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: var(--spacing-2xs);
    padding: var(--spacing-sm);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-bg-elevated);
    color: var(--color-text);
    text-align: left;
    text-decoration: none;
    cursor: pointer;
    font: inherit;
    min-width: 0;

    &:hover {
      border-color: var(--color-border-strong);
      background: var(--color-bg-subtle);
    }

    &.--active {
      border-color: var(--color-primary);
      background: color-mix(in srgb, var(--color-primary) 7%, var(--color-bg-elevated));
    }
  }

  &__counter-label {
    font-size: var(--text-xs);
    color: var(--color-text-muted);
  }

  &__counter-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--spacing-xs);
  }

  &__counter-value {
    font-size: 20px;
    font-weight: 700;
    line-height: 1.1;
  }

  &__toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--spacing-sm);
    flex-wrap: wrap;
  }

  &__filter-group {
    display: flex;
    align-items: center;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
  }

  &__toolbar-label {
    font-size: var(--text-xs);
    color: var(--color-text-muted);
  }

  &__source-chips {
    display: flex;
    align-items: center;
    gap: var(--spacing-2xs);
    flex-wrap: wrap;
    margin-top: var(--spacing-sm);
    padding-top: var(--spacing-sm);
    border-top: 1px solid var(--color-border);
  }

  &__layout {
    display: grid;
    grid-template-columns: minmax(0, 1.7fr) minmax(280px, 0.9fr);
    gap: var(--spacing-md);
    align-items: start;
  }

  &__main,
  &__side {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-md);
    min-width: 0;
  }

  &__group {
    min-width: 0;
  }

  &__section-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
    margin-bottom: var(--spacing-sm);

    h2,
    h3 {
      margin: 0;
      font-size: 16px;
      font-weight: 600;
    }

    h3 {
      font-size: var(--text-sm);
    }
  }

  &__section-title-row {
    display: flex;
    align-items: center;
    gap: var(--spacing-xs);
    min-width: 0;
  }

  &__list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: var(--spacing-xs);
  }

  &__item {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-xs);
    padding: var(--spacing-sm);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-bg-default);
    min-width: 0;

    &.--unread {
      border-color: var(--color-border-strong);
      background: var(--color-bg-elevated);
    }

    &.--action {
      border-left: 3px solid var(--color-status-warning);
    }

    &.--read {
      background: var(--color-bg-subtle);
      opacity: 0.85;
    }
  }

  &__item-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
  }

  &__item-title-row {
    display: flex;
    align-items: center;
    gap: var(--spacing-xs);
    min-width: 0;
    flex: 1 1 200px;
  }

  &__unread-dot {
    width: 8px;
    height: 8px;
    border-radius: var(--radius-full);
    background: var(--color-primary);
    flex-shrink: 0;
  }

  &__item-title {
    font-size: var(--text-sm);
    font-weight: 600;
    color: var(--color-text);
    overflow-wrap: anywhere;
  }

  &__tags {
    display: flex;
    align-items: center;
    gap: var(--spacing-2xs);
    flex-wrap: wrap;
  }

  &__summary {
    margin: 0;
    font-size: var(--text-sm);
    color: var(--color-text-muted);
    overflow-wrap: anywhere;
  }

  &__meta {
    display: flex;
    align-items: center;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
    font-size: var(--text-xs);
    color: var(--color-text-muted);
  }

  &__item-actions {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
    padding-top: var(--spacing-2xs);
  }

  &__action-buttons {
    display: flex;
    align-items: center;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
  }

  &__primary-link,
  &__inline-link {
    @include fx-focus-ring;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-link);
    text-decoration: none;

    &:hover {
      text-decoration: underline;
    }
  }

  &__hint {
    font-size: var(--text-xs);
    color: var(--color-text-muted);
  }

  &__legend {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: var(--spacing-xs);
    font-size: var(--text-xs);
    color: var(--color-text-muted);

    li {
      display: flex;
      flex-direction: column;
      align-items: flex-start;
      gap: 4px;
    }
  }

  &__card-footer {
    margin-top: var(--spacing-sm);
    padding-top: var(--spacing-xs);
    border-top: 1px solid var(--color-border);
  }

  &__muted {
    margin: 0;
    font-size: var(--text-xs);
    color: var(--color-text-muted);
    overflow-wrap: anywhere;
  }

  &__log-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 6px;
    font-size: var(--text-xs);
    color: var(--color-text-muted);

    li {
      display: flex;
      gap: var(--spacing-xs);
      overflow-wrap: anywhere;
    }
  }

  @include fx-respond-below($bp-tablet) {
    &__layout {
      grid-template-columns: minmax(0, 1fr);
    }
  }

  @include fx-respond-below($bp-mobile) {
    gap: var(--spacing-sm);

    &__title {
      font-size: var(--text-xl);
    }

    &__counters {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    &__counter-card,
    &__nav-link,
    &__primary-link,
    &__inline-link {
      min-height: var(--layout-touch-target);
    }

    &__item-actions {
      flex-direction: column;
      align-items: flex-start;
    }

    :deep(button) {
      min-height: var(--layout-touch-target);
    }
  }
}
</style>
