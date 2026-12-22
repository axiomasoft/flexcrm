<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import {
  FxCard,
  FxInput,
  FxTag,
} from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxCounterBadge from '~/components/ui/FxCounterBadge.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import {
  useMyDayPrototype,
  type MyDayApprovalItem,
  type MyDayApprovalStatus,
} from './mydayMockData'

type ApprovalsTab = 'pending' | 'completed'

const STATUS_META: Readonly<
  Record<MyDayApprovalStatus, { readonly label: string; readonly type: 'warning' | 'success' | 'error' | 'info' }>
> = {
  pending: { label: 'Ожидает решения', type: 'warning' },
  approved: { label: 'Согласовано', type: 'success' },
  returned: { label: 'Возвращено на доработку', type: 'error' },
  decided_by_other: { label: 'Решение принял другой', type: 'info' },
}

const route = useRoute()
const myday = useMyDayPrototype()

const activeTab = ref<ApprovalsTab>('pending')
const selectedId = ref<string | null>(null)
const mobileDetailOpen = ref(false)
const comment = ref('')
const returnError = ref<string | null>(null)
const returnConfirmOpen = ref(false)
const decisionFeedback = ref<{ readonly type: 'success' | 'error' | 'warning'; readonly text: string } | null>(null)

const currentList = computed<MyDayApprovalItem[]>(() =>
  activeTab.value === 'pending' ? myday.pendingApprovals.value : myday.completedApprovals.value,
)

const selectedApproval = computed<MyDayApprovalItem | null>(() => {
  if (!selectedId.value) return null
  return myday.approvals.value.find((item) => item.id === selectedId.value) ?? null
})

const selectedBlockReason = computed<string | null>(() => {
  if (!selectedApproval.value) return null
  return myday.getApprovalBlockReason(selectedApproval.value)
})

const selectedIsStale = computed(() =>
  selectedApproval.value ? myday.isApprovalStale(selectedApproval.value) : false,
)

const selectedIsDecidedByOther = computed(
  () => selectedApproval.value?.status === 'decided_by_other',
)

const linkedInboxItem = computed(() => {
  if (!selectedApproval.value) return null
  return myday.inbox.value.find((item) => item.linkedApprovalId === selectedApproval.value!.id) ?? null
})

function syncSelectionFromQuery(querySelected: unknown): void {
  const id = typeof querySelected === 'string' && querySelected.trim() ? querySelected.trim() : null
  if (id) {
    const match = myday.approvals.value.find((item) => item.id === id)
    if (match) {
      activeTab.value = match.status === 'pending' ? 'pending' : 'completed'
      selectedId.value = match.id
      mobileDetailOpen.value = true
      resetDraftState()
      return
    }
  }
  if (!selectedId.value || !myday.approvals.value.some((item) => item.id === selectedId.value)) {
    const fallback = currentList.value[0] ?? myday.approvals.value[0] ?? null
    selectedId.value = fallback?.id ?? null
  }
}

function resetDraftState(): void {
  comment.value = ''
  returnError.value = null
  returnConfirmOpen.value = false
}

watch(
  () => route.query.selected,
  (next) => {
    syncSelectionFromQuery(next)
  },
  { immediate: true },
)

watch(activeTab, () => {
  resetDraftState()
  decisionFeedback.value = null
  const inTab = currentList.value.some((item) => item.id === selectedId.value)
  if (!inTab) {
    selectedId.value = currentList.value[0]?.id ?? null
    mobileDetailOpen.value = false
  }
})

function switchTab(tab: ApprovalsTab): void {
  activeTab.value = tab
}

function selectItem(item: MyDayApprovalItem): void {
  selectedId.value = item.id
  mobileDetailOpen.value = true
  resetDraftState()
  decisionFeedback.value = null
}

function closeMobileDetail(): void {
  mobileDetailOpen.value = false
  returnConfirmOpen.value = false
}

function handleApprove(): void {
  if (!selectedApproval.value) return
  returnError.value = null
  returnConfirmOpen.value = false
  const result = myday.approveItem(selectedApproval.value.id, comment.value)
  if (!result.ok) {
    decisionFeedback.value = {
      type: 'error',
      text: result.reason ?? 'Действие недоступно.',
    }
    return
  }
  decisionFeedback.value = {
    type: 'success',
    text: `Заявка «${selectedApproval.value.title}» локально согласована (не отправлено на сервер).`,
  }
  comment.value = ''
}

function requestReturn(): void {
  if (!selectedApproval.value) return
  decisionFeedback.value = null
  const blocked = myday.getApprovalBlockReason(selectedApproval.value)
  if (blocked) {
    returnError.value = blocked
    returnConfirmOpen.value = false
    return
  }
  if (!comment.value.trim()) {
    returnError.value = 'Укажите причину возврата перед подтверждением.'
    returnConfirmOpen.value = false
    return
  }
  returnError.value = null
  returnConfirmOpen.value = true
}

function cancelReturn(): void {
  returnConfirmOpen.value = false
}

function confirmReturn(): void {
  if (!selectedApproval.value) return
  const result = myday.returnItem(selectedApproval.value.id, comment.value)
  if (!result.ok) {
    returnError.value = result.reason ?? 'Не удалось выполнить возврат.'
    returnConfirmOpen.value = false
    return
  }
  decisionFeedback.value = {
    type: 'warning',
    text: `Заявка «${selectedApproval.value.title}» локально возвращена на доработку (не отправлено на сервер).`,
  }
  resetDraftState()
}

function handleCommentUpdate(value: string): void {
  comment.value = value
  if (value.trim() && returnError.value) {
    returnError.value = null
  }
}

function resetDemo(): void {
  resetDraftState()
  decisionFeedback.value = null
  myday.reset()
  activeTab.value = 'pending'
  selectedId.value = myday.pendingApprovals.value[0]?.id ?? null
  mobileDetailOpen.value = false
}
</script>

<template>
  <section class="fx-approvals" data-myday-approvals>
    <header class="fx-approvals__header">
      <div class="fx-approvals__title-block">
        <div class="fx-approvals__title-row">
          <h1 class="fx-approvals__title">Согласования</h1>
          <FxTag size="small" type="warning" :bordered="false" data-prototype-badge>
            {{ myday.markerLabel }}
          </FxTag>
        </div>
        <p class="fx-approvals__subtitle">
          <span>{{ myday.dateLabel }}</span>
          <span aria-hidden="true">·</span>
          <span>Ожидают решения: <strong class="fx-tabular">{{ myday.pendingApprovalsCount.value }}</strong></span>
          <span aria-hidden="true">·</span>
          <span>Готовы к действию: <strong class="fx-tabular">{{ myday.actionableApprovalsCount.value }}</strong></span>
        </p>
      </div>

      <div class="fx-approvals__controls">
        <RouterLink to="/my-day/today" class="fx-approvals__nav-link" data-link-today>
          <FxIcon name="back" :size="14" />
          Сегодня
        </RouterLink>
        <RouterLink to="/my-day/inbox" class="fx-approvals__nav-link" data-link-inbox>
          Входящие
          <FxCounterBadge :count="myday.unreadInboxCount.value" tone="alert" />
        </RouterLink>
        <FxButton size="small" quaternary data-reset-demo @click="resetDemo">
          Сбросить
        </FxButton>
      </div>
    </header>

    <FxAlert type="info" :bordered="true" data-prototype-banner>
      <strong>{{ myday.markerLabel }}.</strong>
      Прототип очереди согласований: решения сохраняются только локально в браузере (0 запросов к серверу).
      Устаревшие версии и заявки, уже решённые другим согласующим, блокируются с объяснением.
    </FxAlert>

    <nav class="fx-approvals__counters" aria-label="Счётчики согласований">
      <button
        type="button"
        class="fx-approvals__counter-card"
        :class="{ '--active': activeTab === 'pending' }"
        data-counter-pending
        @click="switchTab('pending')"
      >
        <span class="fx-approvals__counter-label">Ожидают решения</span>
        <span class="fx-approvals__counter-row">
          <span class="fx-approvals__counter-value fx-tabular">{{ myday.pendingApprovalsCount.value }}</span>
          <FxCounterBadge :count="myday.pendingApprovalsCount.value" tone="primary" />
        </span>
      </button>

      <div class="fx-approvals__counter-card --static" data-counter-actionable>
        <span class="fx-approvals__counter-label">Готовы к решению</span>
        <span class="fx-approvals__counter-value fx-tabular">{{ myday.actionableApprovalsCount.value }}</span>
      </div>

      <button
        type="button"
        class="fx-approvals__counter-card"
        :class="{ '--active': activeTab === 'completed' }"
        data-counter-completed
        @click="switchTab('completed')"
      >
        <span class="fx-approvals__counter-label">Завершённые</span>
        <span class="fx-approvals__counter-value fx-tabular">{{ myday.completedApprovals.value.length }}</span>
      </button>

      <RouterLink to="/my-day/inbox" class="fx-approvals__counter-card" data-counter-inbox>
        <span class="fx-approvals__counter-label">Непрочитанные входящие</span>
        <span class="fx-approvals__counter-row">
          <span class="fx-approvals__counter-value fx-tabular">{{ myday.unreadInboxCount.value }}</span>
          <FxCounterBadge :count="myday.unreadInboxCount.value" tone="alert" />
        </span>
      </RouterLink>
    </nav>

    <div class="fx-approvals__tabs" role="tablist" aria-label="Разделы согласований">
      <FxButton
        role="tab"
        size="small"
        :type="activeTab === 'pending' ? 'primary' : 'default'"
        :secondary="activeTab !== 'pending'"
        :aria-selected="activeTab === 'pending'"
        data-tab="pending"
        @click="switchTab('pending')"
      >
        Ожидают ({{ myday.pendingApprovalsCount.value }})
      </FxButton>
      <FxButton
        role="tab"
        size="small"
        :type="activeTab === 'completed' ? 'primary' : 'default'"
        :secondary="activeTab !== 'completed'"
        :aria-selected="activeTab === 'completed'"
        data-tab="completed"
        @click="switchTab('completed')"
      >
        Завершённые ({{ myday.completedApprovals.value.length }})
      </FxButton>
    </div>

    <FxAlert
      v-if="decisionFeedback"
      :type="decisionFeedback.type"
      closable
      data-decision-feedback
      @close="decisionFeedback = null"
    >
      {{ decisionFeedback.text }}
    </FxAlert>

    <div
      v-if="myday.isEmptyDay.value"
      class="fx-approvals__empty-wrap"
      data-approvals-empty
    >
      <FxCard :bordered="true">
        <FxEmptyState
          icon="check-square"
          title="Заявок на согласование нет"
          description="В пустом демо-сценарии очередь согласований пуста. Верните обычный день, чтобы проверить решения и конфликты версий."
          action-label="Вернуть обычный день"
          @action="resetDemo"
        />
      </FxCard>
    </div>

    <div
      v-else
      class="fx-approvals__layout"
      :class="{ '--detail-open': mobileDetailOpen }"
    >
      <!-- Left column: approval queue -->
      <aside class="fx-approvals__queue" aria-label="Очередь согласований" data-approval-queue>
        <FxCard :bordered="true">
          <div class="fx-approvals__section-head">
            <h2>{{ activeTab === 'pending' ? 'Ожидающие заявки' : 'Завершённые решения' }}</h2>
            <FxTag size="small" :bordered="false">{{ currentList.length }}</FxTag>
          </div>

          <div v-if="currentList.length === 0" class="fx-approvals__inline-empty" data-queue-empty>
            {{ activeTab === 'pending' ? 'Все заявки уже рассмотрены.' : 'Завершённых заявок пока нет.' }}
          </div>

          <ul v-else class="fx-approvals__list">
            <li v-for="item in currentList" :key="item.id">
              <button
                type="button"
                class="fx-approvals__queue-item"
                :class="{
                  '--selected': selectedId === item.id,
                  '--stale': myday.isApprovalStale(item),
                  '--overdue': item.overdue && item.status === 'pending',
                }"
                :aria-pressed="selectedId === item.id"
                :data-approval-item="item.id"
                @click="selectItem(item)"
              >
                <div class="fx-approvals__queue-title-row">
                  <span class="fx-approvals__queue-title">{{ item.title }}</span>
                </div>

                <div class="fx-approvals__tags">
                  <FxTag
                    size="small"
                    :type="STATUS_META[item.status].type"
                    :bordered="false"
                  >
                    {{ STATUS_META[item.status].label }}
                  </FxTag>
                  <FxTag
                    v-if="item.overdue && item.status === 'pending'"
                    size="small"
                    type="error"
                    :bordered="false"
                  >
                    Просрочено
                  </FxTag>
                  <FxTag
                    v-if="myday.isApprovalStale(item)"
                    size="small"
                    type="warning"
                    :bordered="false"
                    data-stale-badge
                  >
                    v{{ item.version }} / v{{ item.latestVersion }} · устарела
                  </FxTag>
                  <FxTag v-else size="small" :bordered="false">
                    v{{ item.version }}
                  </FxTag>
                </div>

                <div class="fx-approvals__meta">
                  <span>{{ item.sourceLabel }}</span>
                  <span aria-hidden="true">·</span>
                  <span>{{ item.initiator }}</span>
                  <span aria-hidden="true">·</span>
                  <span>{{ item.dueAt }}</span>
                </div>
              </button>
            </li>
          </ul>
        </FxCard>
      </aside>

      <!-- Right column (desktop) / full-screen card (mobile 390px) -->
      <main class="fx-approvals__detail" aria-label="Карточка согласования" data-approval-detail>
        <FxCard :bordered="true" class="fx-approvals__detail-card">
          <div class="fx-approvals__mobile-bar">
            <FxButton size="small" secondary data-mobile-back @click="closeMobileDetail">
              <template #icon><FxIcon name="back" :size="14" /></template>
              К очереди
            </FxButton>
            <FxTag size="small" type="warning" :bordered="false">
              {{ myday.markerLabel }}
            </FxTag>
          </div>

          <FxEmptyState
            v-if="!selectedApproval"
            icon="check-square"
            title="Выберите заявку"
            description="Откройте элемент в очереди слева, чтобы просмотреть основание, версию документа и принять решение."
          />

          <template v-else>
            <div class="fx-approvals__detail-head">
              <div class="fx-approvals__tags">
                <FxTag
                  size="small"
                  :type="STATUS_META[selectedApproval.status].type"
                  :bordered="false"
                  data-detail-status
                >
                  {{ STATUS_META[selectedApproval.status].label }}
                </FxTag>
                <FxTag size="small" :bordered="false">{{ selectedApproval.sourceLabel }}</FxTag>
                <FxTag
                  size="small"
                  :type="selectedIsStale ? 'warning' : 'default'"
                  :bordered="false"
                  data-detail-version
                >
                  <template v-if="selectedIsStale">
                    Версия v{{ selectedApproval.version }} (актуальна v{{ selectedApproval.latestVersion }})
                  </template>
                  <template v-else>
                    Версия v{{ selectedApproval.version }}
                  </template>
                </FxTag>
                <FxTag
                  v-if="selectedApproval.overdue && selectedApproval.status === 'pending'"
                  size="small"
                  type="error"
                  :bordered="false"
                >
                  Просрочено
                </FxTag>
              </div>
              <h2 class="fx-approvals__detail-title" data-detail-title>
                {{ selectedApproval.title }}
              </h2>
            </div>

            <dl class="fx-approvals__facts">
              <div>
                <dt>Инициатор</dt>
                <dd>{{ selectedApproval.initiator }}</dd>
              </div>
              <div>
                <dt>Создано</dt>
                <dd>{{ selectedApproval.createdAt }}</dd>
              </div>
              <div>
                <dt>Срок решения</dt>
                <dd>{{ selectedApproval.dueAt }}</dd>
              </div>
              <div>
                <dt>Версия карточки</dt>
                <dd class="fx-tabular">
                  v{{ selectedApproval.version }}
                  <span v-if="selectedIsStale">из v{{ selectedApproval.latestVersion }}</span>
                </dd>
              </div>
            </dl>

            <div class="fx-approvals__basis" data-approval-basis>
              <h3>Основание и описание</h3>
              <p>{{ selectedApproval.summary }}</p>
              <p class="fx-approvals__muted">{{ selectedApproval.basis }}</p>
            </div>

            <FxAlert
              v-if="linkedInboxItem && linkedInboxItem.read && selectedApproval.status === 'pending'"
              type="info"
              data-read-not-approved-notice
            >
              Уведомление во «Входящих» отмечено прочитанным, но это <strong>не означает согласие</strong> — заявка всё ещё ожидает решения.
            </FxAlert>

            <!-- Blocked / Conflict explanations -->
            <FxAlert
              v-if="selectedBlockReason"
              :type="selectedIsStale ? 'error' : 'warning'"
              :title="
                selectedIsStale
                  ? 'Конфликт версии документа'
                  : selectedIsDecidedByOther
                    ? 'Решение уже принято другим согласующим'
                    : 'Решение уже зафиксировано'
              "
              data-approval-block-reason
              :data-conflict-stale="selectedIsStale ? 'true' : undefined"
              :data-conflict-other="selectedIsDecidedByOther ? 'true' : undefined"
            >
              <p class="fx-approvals__alert-text">{{ selectedBlockReason }}</p>
              <div v-if="selectedApproval.decidedBy" class="fx-approvals__decision-record">
                <span><strong>Кто:</strong> {{ selectedApproval.decidedBy }}</span>
                <span v-if="selectedApproval.decidedAt"><strong>Когда:</strong> {{ selectedApproval.decidedAt }}</span>
                <span v-if="selectedApproval.comment"><strong>Комментарий:</strong> {{ selectedApproval.comment }}</span>
              </div>
            </FxAlert>

            <!-- Decision controls -->
            <div class="fx-approvals__decision-box">
              <label class="fx-approvals__label" for="myday-approval-comment">
                Комментарий к решению
                <span class="fx-approvals__muted">(обязателен для возврата на доработку)</span>
              </label>
              <FxInput
                id="myday-approval-comment"
                type="textarea"
                :rows="3"
                :value="comment"
                :disabled="Boolean(selectedBlockReason)"
                placeholder="Например: согласовано в рамках лимита или опишите причину возврата..."
                data-decision-comment
                @update:value="handleCommentUpdate"
              />

              <p v-if="returnError" class="fx-approvals__error" role="alert" data-return-error>
                {{ returnError }}
              </p>

              <!-- Explicit return reason preview before final confirmation -->
              <div v-if="returnConfirmOpen" class="fx-approvals__confirm-box" data-return-confirm>
                <div class="fx-approvals__confirm-title">Подтвердите возврат на доработку</div>
                <p class="fx-approvals__confirm-reason">
                  <strong>Причина возврата:</strong> {{ comment.trim() }}
                </p>
                <p class="fx-approvals__muted">
                  Заявка останется в локальном макете (0 запросов в сеть).
                </p>
                <div class="fx-approvals__actions">
                  <FxButton
                    type="error"
                    size="medium"
                    data-btn-confirm-return
                    @click="confirmReturn"
                  >
                    Подтвердить возврат
                  </FxButton>
                  <FxButton
                    size="medium"
                    secondary
                    data-btn-cancel-return
                    @click="cancelReturn"
                  >
                    Отмена
                  </FxButton>
                </div>
              </div>

              <div class="fx-approvals__actions">
                <FxButton
                  type="primary"
                  size="medium"
                  :disabled="Boolean(selectedBlockReason) || returnConfirmOpen"
                  data-btn-approve
                  @click="handleApprove"
                >
                  Согласовать
                </FxButton>
                <FxButton
                  type="warning"
                  secondary
                  size="medium"
                  :disabled="Boolean(selectedBlockReason)"
                  data-btn-return
                  @click="requestReturn"
                >
                  Вернуть на доработку
                </FxButton>
              </div>
              <p v-if="selectedBlockReason" class="fx-approvals__muted">
                Кнопки решения заблокированы: {{ selectedBlockReason }}
              </p>
            </div>
          </template>
        </FxCard>

        <FxCard :bordered="true" data-local-log>
          <div class="fx-approvals__section-head">
            <div class="fx-approvals__section-title-row">
              <FxIcon name="shield" :size="16" />
              <h3>Локальный журнал макета</h3>
            </div>
            <FxTag size="small" type="success" :bordered="false">0 запросов в сеть</FxTag>
          </div>
          <p v-if="myday.actionLog.value.length === 0" class="fx-approvals__muted">
            Действий пока нет. Решения сохраняются только локально в прототипе.
          </p>
          <ul v-else class="fx-approvals__log-list">
            <li v-for="entry in myday.actionLog.value" :key="entry.id">
              <span class="fx-tabular">{{ entry.time }}</span>
              <span>{{ entry.message }}</span>
            </li>
          </ul>
        </FxCard>
      </main>
    </div>
  </section>
</template>

<style scoped lang="scss">
.fx-approvals {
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
    grid-template-columns: repeat(4, minmax(0, 1fr));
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

    &:hover:not(.--static) {
      border-color: var(--color-border-strong);
      background: var(--color-bg-subtle);
    }

    &.--active {
      border-color: var(--color-primary);
      background: color-mix(in srgb, var(--color-primary) 7%, var(--color-bg-elevated));
    }

    &.--static {
      cursor: default;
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

  &__tabs {
    display: flex;
    align-items: center;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
  }

  &__layout {
    display: grid;
    grid-template-columns: minmax(300px, 0.95fr) minmax(0, 1.35fr);
    gap: var(--spacing-md);
    align-items: start;
  }

  &__queue,
  &__detail {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-md);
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

  &__queue-item {
    @include fx-focus-ring;
    width: 100%;
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: var(--spacing-sm);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-bg-default);
    color: var(--color-text);
    text-align: left;
    cursor: pointer;
    font: inherit;
    min-width: 0;

    &:hover {
      border-color: var(--color-border-strong);
      background: var(--color-bg-subtle);
    }

    &.--selected {
      border-color: var(--color-primary);
      background: color-mix(in srgb, var(--color-primary) 7%, var(--color-bg-elevated));
    }

    &.--stale {
      border-left: 3px solid var(--color-status-warning);
    }

    &.--overdue {
      border-left: 3px solid var(--color-status-error);
    }
  }

  &__queue-title-row {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: var(--spacing-xs);
  }

  &__queue-title {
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

  &__meta {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
    font-size: var(--text-xs);
    color: var(--color-text-muted);
  }

  &__mobile-bar {
    display: none;
    align-items: center;
    justify-content: space-between;
    gap: var(--spacing-xs);
    margin-bottom: var(--spacing-sm);
    padding-bottom: var(--spacing-xs);
    border-bottom: 1px solid var(--color-border);
  }

  &__detail-card :deep(.n-card__content) {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-md);
  }

  &__detail-head {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-xs);
  }

  &__detail-title {
    margin: 0;
    font-size: 20px;
    line-height: 1.3;
    font-weight: 700;
    overflow-wrap: anywhere;
  }

  &__facts {
    margin: 0;
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--spacing-sm);
    padding: var(--spacing-sm);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-bg-subtle);

    dt {
      font-size: var(--text-xs);
      color: var(--color-text-muted);
    }

    dd {
      margin: 2px 0 0;
      font-size: var(--text-sm);
      font-weight: 600;
      color: var(--color-text);
      overflow-wrap: anywhere;
    }
  }

  &__basis {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-2xs);

    h3 {
      margin: 0;
      font-size: var(--text-sm);
      font-weight: 600;
    }

    p {
      margin: 0;
      font-size: var(--text-sm);
      overflow-wrap: anywhere;
    }
  }

  &__alert-text {
    margin: 0;
    font-size: var(--text-sm);
  }

  &__decision-record {
    margin-top: var(--spacing-xs);
    display: flex;
    flex-direction: column;
    gap: 2px;
    font-size: var(--text-xs);
  }

  &__decision-box {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-xs);
    padding-top: var(--spacing-sm);
    border-top: 1px solid var(--color-border);
  }

  &__label {
    font-size: var(--text-sm);
    font-weight: 600;
    color: var(--color-text);
  }

  &__error {
    margin: 0;
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-status-error);
  }

  &__confirm-box {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-xs);
    padding: var(--spacing-sm);
    border: 1px solid color-mix(in srgb, var(--color-status-warning) 60%, var(--color-border));
    border-radius: var(--radius-md);
    background: color-mix(in srgb, var(--color-status-warning) 10%, var(--color-bg-elevated));
  }

  &__confirm-title {
    font-size: var(--text-sm);
    font-weight: 700;
  }

  &__confirm-reason {
    margin: 0;
    font-size: var(--text-sm);
    overflow-wrap: anywhere;
  }

  &__actions {
    display: flex;
    align-items: center;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
  }

  &__inline-empty {
    font-size: var(--text-sm);
    color: var(--color-text-muted);
    padding: var(--spacing-xs) 0;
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

  // Mobile 390px / tablet: queue first, then full-screen decision card.
  @include fx-respond-below($bp-tablet) {
    &__layout {
      grid-template-columns: minmax(0, 1fr);
    }

    &__detail {
      display: none;
    }

    &__layout.--detail-open &__queue {
      display: none;
    }

    &__layout.--detail-open &__detail {
      display: flex;
      position: fixed;
      inset: 0;
      z-index: 40;
      overflow-y: auto;
      padding: var(--spacing-sm);
      background: var(--color-bg-default);
    }

    &__mobile-bar {
      display: flex;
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

    &__facts {
      grid-template-columns: minmax(0, 1fr);
    }

    &__counter-card,
    &__nav-link,
    &__queue-item {
      min-height: var(--layout-touch-target);
    }

    &__actions {
      flex-direction: column;
      align-items: stretch;
    }

    :deep(button) {
      min-height: var(--layout-touch-target);
    }
  }
}
</style>
