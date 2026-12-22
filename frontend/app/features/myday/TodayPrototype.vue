<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import { RouterLink } from 'vue-router'
import {
  FxCard,
  FxCheckbox,
  FxModal,
  FxTag,
} from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxCounterBadge from '~/components/ui/FxCounterBadge.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import {
  MYDAY_SCENARIO_LABELS,
  useMyDayPrototype,
  type MyDayAgendaItem,
  type MyDayScenario,
  type MyDayTask,
} from './mydayMockData'

const myday = useMyDayPrototype()

const SCENARIO_OPTIONS: readonly MyDayScenario[] = [
  'default',
  'empty',
  'overlap',
  'calendar_unavailable',
]

const selectedTaskId = ref<string | null>(null)
const returnNotice = ref<string | null>(null)
const nowAnchorEl = ref<HTMLElement | null>(null)
const overdueSectionEl = ref<HTMLElement | null>(null)
const agendaSectionEl = ref<HTMLElement | null>(null)

const selectedTask = computed<MyDayTask | null>(() => {
  if (!selectedTaskId.value) return null
  return myday.tasks.value.find((task) => task.id === selectedTaskId.value) ?? null
})

const mergedDuplicatesCount = computed(() =>
  myday.agendaItems.value.reduce((acc, item) => acc + Math.max(0, item.mergedCount - 1), 0),
)

const unreadInboxPreview = computed(() => {
  const unread = myday.inbox.value.filter((item) => !item.read)
  return (unread.length > 0 ? unread : myday.inbox.value).slice(0, 3)
})

const pendingApprovalsPreview = computed(() => myday.pendingApprovals.value.slice(0, 4))

const timelineBeforeNow = computed(() =>
  myday.agendaItems.value.filter((item) => item.minutes <= myday.currentMinutes),
)

const timelineAfterNow = computed(() =>
  myday.agendaItems.value.filter((item) => item.minutes > myday.currentMinutes),
)

function scrollToSection(el: HTMLElement | null): void {
  if (!el) return
  el.scrollIntoView?.({ behavior: 'smooth', block: 'start' })
  el.focus?.({ preventScroll: true })
}

function jumpToCurrentTime(): void {
  scrollToSection(nowAnchorEl.value)
}

function jumpToOverdue(): void {
  scrollToSection(overdueSectionEl.value)
}

function jumpToAgenda(): void {
  scrollToSection(agendaSectionEl.value)
}

function openTaskPreview(task: MyDayTask, anchorTime?: string): void {
  myday.setAnchorTime(anchorTime ?? task.dueTime)
  selectedTaskId.value = task.id
  returnNotice.value = null
}

function openAgendaTask(item: MyDayAgendaItem): void {
  if (!item.primaryTaskId) return
  const task = myday.tasks.value.find((entry) => entry.id === item.primaryTaskId)
  if (task) openTaskPreview(task, item.time)
}

async function closeTaskPreview(): Promise<void> {
  const anchor = myday.lastSelectedAnchorTime.value
  selectedTaskId.value = null
  if (!anchor) return
  await nextTick()
  returnNotice.value = `Возврат к слоту ${anchor}`
  const target = document.querySelector<HTMLElement>(`[data-agenda-time="${anchor}"]`)
  target?.scrollIntoView?.({ behavior: 'smooth', block: 'center' })
  target?.focus?.({ preventScroll: true })
}

function switchScenario(next: MyDayScenario): void {
  selectedTaskId.value = null
  returnNotice.value = null
  myday.setScenario(next)
}

function resetDemo(): void {
  selectedTaskId.value = null
  returnNotice.value = null
  myday.reset()
}
</script>

<template>
  <section class="fx-myday" data-myday-today>
    <header class="fx-myday__header">
      <div class="fx-myday__title-block">
        <div class="fx-myday__title-row">
          <h1 class="fx-myday__title">Сегодня</h1>
          <FxTag size="small" type="warning" :bordered="false" data-prototype-badge>
            {{ myday.markerLabel }}
          </FxTag>
        </div>
        <p class="fx-myday__subtitle">
          <span>{{ myday.dateLabel }}</span>
          <span aria-hidden="true">·</span>
          <span class="fx-tabular">{{ myday.currentTime }}</span>
          <template v-if="mergedDuplicatesCount > 0">
            <span aria-hidden="true">·</span>
            <span data-dedup-summary>Объединено дублей: {{ mergedDuplicatesCount }}</span>
          </template>
        </p>
      </div>

      <div class="fx-myday__controls" role="group" aria-label="Сценарии макета">
        <FxButton
          v-for="option in SCENARIO_OPTIONS"
          :key="option"
          size="small"
          :type="myday.scenario.value === option ? 'primary' : 'default'"
          :secondary="myday.scenario.value !== option"
          :aria-pressed="myday.scenario.value === option"
          :data-scenario-btn="option"
          @click="switchScenario(option)"
        >
          {{ MYDAY_SCENARIO_LABELS[option] }}
        </FxButton>
        <FxButton size="small" quaternary data-reset-demo @click="resetDemo">
          Сбросить
        </FxButton>
      </div>
    </header>

    <FxAlert type="info" :bordered="true" class="fx-myday__notice" data-prototype-banner>
      <strong>{{ myday.markerLabel }}.</strong>
      Локальный прототип экрана «Мой день»: действия не отправляются на сервер и не меняют рабочие данные.
    </FxAlert>

    <!-- First-screen highlight: nearest meeting (or calendar failure) + live counters -->
    <div class="fx-myday__top-grid">
      <FxAlert
        v-if="myday.isCalendarUnavailable.value"
        type="error"
        title="Календарь временно недоступен"
        retry-label="Повторить (демо)"
        class="fx-myday__meeting-error"
        data-calendar-error
        @retry="switchScenario('default')"
      >
        Не удалось получить список встреч. Это сбой источника, а не пустой день — задачи, входящие и согласования доступны ниже.
      </FxAlert>

      <FxCard
        v-else-if="myday.nextMeeting.value"
        :bordered="true"
        class="fx-myday__next-meeting"
        data-next-meeting
      >
        <div class="fx-myday__next-meeting-head">
          <span class="fx-myday__eyebrow">
            <FxIcon name="calendar-check" :size="16" />
            Ближайшая встреча
          </span>
          <div class="fx-myday__tags">
            <FxTag size="small" :bordered="false" type="info">
              {{ myday.nextMeeting.value.sourceLabel }}
            </FxTag>
            <FxTag
              v-if="myday.overlappingMeetingIds.value.has(myday.nextMeeting.value.id)"
              size="small"
              :bordered="false"
              type="warning"
              data-overlap-badge
            >
              Пересечение
            </FxTag>
          </div>
        </div>
        <div class="fx-myday__next-meeting-body">
          <div>
            <p class="fx-myday__meeting-time fx-tabular">
              {{ myday.nextMeeting.value.startTime }}–{{ myday.nextMeeting.value.endTime }}
            </p>
            <h2 class="fx-myday__meeting-title">{{ myday.nextMeeting.value.title }}</h2>
            <p class="fx-myday__muted">
              {{ myday.nextMeeting.value.location }} · {{ myday.nextMeeting.value.organizer }} · {{ myday.nextMeeting.value.participantsCount }} уч.
            </p>
          </div>
          <FxButton size="small" secondary data-jump-now-top @click="jumpToCurrentTime">
            К текущему времени ({{ myday.currentTime }})
          </FxButton>
        </div>
      </FxCard>

      <FxCard v-else :bordered="true" class="fx-myday__next-meeting" data-no-meetings>
        <div class="fx-myday__next-meeting-head">
          <span class="fx-myday__eyebrow">
            <FxIcon name="calendar" :size="16" />
            Встречи
          </span>
          <FxTag size="small" :bordered="false">Календарь</FxTag>
        </div>
        <p class="fx-myday__meeting-title">Встреч на сегодня нет</p>
        <p class="fx-myday__muted">Календарь доступен — можно сосредоточиться на задачах.</p>
      </FxCard>

      <!-- Live interactive counters synced with /my-day/inbox and /my-day/approvals -->
      <nav class="fx-myday__counters" aria-label="Счётчики дня">
        <button
          type="button"
          class="fx-myday__counter-card"
          :class="{ '--alert': myday.overdueTasksCount.value > 0 }"
          data-counter-overdue
          @click="jumpToOverdue"
        >
          <span class="fx-myday__counter-label">Просрочено</span>
          <span class="fx-myday__counter-value fx-tabular">{{ myday.overdueTasksCount.value }}</span>
        </button>

        <button
          type="button"
          class="fx-myday__counter-card"
          data-counter-tasks
          @click="jumpToAgenda"
        >
          <span class="fx-myday__counter-label">Задачи сегодня</span>
          <span class="fx-myday__counter-value fx-tabular">{{ myday.activeTodayTasksCount.value }}</span>
        </button>

        <button
          type="button"
          class="fx-myday__counter-card"
          data-counter-meetings
          @click="jumpToAgenda"
        >
          <span class="fx-myday__counter-label">Встречи</span>
          <span class="fx-myday__counter-value fx-tabular">
            {{ myday.isCalendarUnavailable.value ? '—' : myday.meetingsCount.value }}
          </span>
        </button>

        <RouterLink to="/my-day/inbox" class="fx-myday__counter-card" data-counter-inbox>
          <span class="fx-myday__counter-label">Входящие</span>
          <span class="fx-myday__counter-row">
            <span class="fx-myday__counter-value fx-tabular">{{ myday.unreadInboxCount.value }}</span>
            <FxCounterBadge :count="myday.unreadInboxCount.value" tone="alert" />
          </span>
        </RouterLink>

        <RouterLink to="/my-day/approvals" class="fx-myday__counter-card" data-counter-approvals>
          <span class="fx-myday__counter-label">Согласования</span>
          <span class="fx-myday__counter-row">
            <span class="fx-myday__counter-value fx-tabular">{{ myday.pendingApprovalsCount.value }}</span>
            <FxCounterBadge :count="myday.pendingApprovalsCount.value" tone="primary" />
          </span>
        </RouterLink>
      </nav>
    </div>

    <FxAlert
      v-if="myday.hasOverlap.value && !myday.isCalendarUnavailable.value"
      type="warning"
      class="fx-myday__overlap-alert"
      data-overlap-alert
    >
      Обнаружено пересечение встреч в расписании ({{ myday.overlappingMeetingIds.value.size }} события). Проверьте повестку дня ниже.
    </FxAlert>

    <div v-if="returnNotice" class="fx-myday__return-notice" role="status" data-return-notice>
      <FxIcon name="back" :size="14" />
      <span>{{ returnNotice }}</span>
    </div>

    <!-- Empty day state -->
    <FxCard v-if="myday.isEmptyDay.value" :bordered="true" class="fx-myday__empty-card" data-empty-day>
      <FxEmptyState
        icon="calendar-check"
        title="На сегодня ничего не запланировано"
        description="В этом демо-сценарии нет встреч, просроченных задач, непрочитанных входящих и согласований. Календарь и источники работают штатно."
        action-label="Вернуть обычный день"
        @action="switchScenario('default')"
      />
    </FxCard>

    <!-- Main 2-column layout (desktop) / single chronology (mobile 390px) -->
    <div v-else class="fx-myday__layout">
      <main class="fx-myday__main">
        <!-- Overdue tasks -->
        <section
          ref="overdueSectionEl"
          tabindex="-1"
          class="fx-myday__section"
          aria-labelledby="myday-overdue-title"
          data-overdue-section
        >
          <FxCard :bordered="true">
            <div class="fx-myday__section-head">
              <div class="fx-myday__section-title-row">
                <FxIcon name="flag" :size="18" />
                <h2 id="myday-overdue-title">Просроченные задачи</h2>
                <FxCounterBadge :count="myday.overdueTasksCount.value" tone="alert" />
              </div>
              <span class="fx-myday__muted">Локальное состояние</span>
            </div>

            <div v-if="myday.overdueTasks.value.length === 0" class="fx-myday__inline-empty">
              Просроченных задач нет.
            </div>

            <ul v-else class="fx-myday__list">
              <li
                v-for="task in myday.overdueTasks.value"
                :key="task.id"
                class="fx-myday__task-row"
                :data-overdue-task="task.id"
              >
                <FxCheckbox
                  :checked="task.done"
                  :aria-label="`Отметить задачу «${task.title}»`"
                  @update:checked="myday.toggleTaskDone(task.id)"
                />
                <div class="fx-myday__item-body">
                  <div class="fx-myday__item-title-row">
                    <span class="fx-myday__item-title">{{ task.title }}</span>
                    <FxTag size="small" :bordered="false" type="error">{{ task.overdueLabel }}</FxTag>
                  </div>
                  <div class="fx-myday__item-meta">
                    <FxTag size="small" :bordered="false">{{ task.sourceLabel }}</FxTag>
                    <span>{{ task.project }}</span>
                    <span class="fx-tabular">срок {{ task.dueTime }}</span>
                  </div>
                </div>
                <FxButton
                  size="small"
                  secondary
                  :data-open-task="task.id"
                  @click="openTaskPreview(task)"
                >
                  Открыть
                </FxButton>
              </li>
            </ul>
          </FxCard>
        </section>

        <!-- Chronological agenda with deduplication -->
        <section
          ref="agendaSectionEl"
          tabindex="-1"
          class="fx-myday__section"
          aria-labelledby="myday-agenda-title"
          data-agenda-section
        >
          <FxCard :bordered="true">
            <div class="fx-myday__section-head">
              <div class="fx-myday__section-title-row">
                <FxIcon name="clock" :size="18" />
                <h2 id="myday-agenda-title">Повестка и хронология дня</h2>
              </div>
              <FxButton size="small" secondary data-jump-now @click="jumpToCurrentTime">
                К текущему времени
              </FxButton>
            </div>

            <div class="fx-myday__timeline">
              <div
                v-for="item in timelineBeforeNow"
                :key="item.id"
                tabindex="-1"
                class="fx-myday__agenda-row"
                :class="{
                  '--done': item.done,
                  '--overdue': item.overdue,
                  '--overlap': item.hasOverlap,
                }"
                :data-agenda-item="item.objectKey"
                :data-agenda-time="item.time"
              >
                <div class="fx-myday__time fx-tabular">
                  <span>{{ item.time }}</span>
                  <small v-if="item.endTime">{{ item.endTime }}</small>
                </div>
                <div class="fx-myday__item-body">
                  <div class="fx-myday__item-title-row">
                    <span class="fx-myday__item-title">{{ item.title }}</span>
                    <FxTag v-if="item.mergedCount > 1" size="small" type="info" :bordered="false" data-merged-badge>
                      Объединено · {{ item.mergedCount }}
                    </FxTag>
                    <FxTag v-if="item.hasOverlap" size="small" type="warning" :bordered="false">
                      Пересечение
                    </FxTag>
                    <FxTag v-if="item.staleVersion" size="small" type="warning" :bordered="false">
                      Устарела версия
                    </FxTag>
                    <FxTag v-if="item.done" size="small" type="success" :bordered="false">
                      Готово
                    </FxTag>
                  </div>
                  <p class="fx-myday__muted">{{ item.subtitle }}</p>
                  <div class="fx-myday__item-meta">
                    <FxTag
                      v-for="label in item.sourceLabels"
                      :key="label"
                      size="small"
                      :bordered="false"
                    >
                      {{ label }}
                    </FxTag>
                  </div>
                </div>
                <div class="fx-myday__row-action">
                  <FxButton
                    v-if="item.primaryTaskId"
                    size="small"
                    secondary
                    @click="openAgendaTask(item)"
                  >
                    Задача
                  </FxButton>
                  <RouterLink
                    v-else-if="item.primaryApprovalId"
                    :to="item.href"
                    class="fx-myday__inline-link"
                  >
                    Решение
                  </RouterLink>
                </div>
              </div>

              <!-- Current time divider -->
              <div
                ref="nowAnchorEl"
                tabindex="-1"
                class="fx-myday__now-line"
                data-now-marker
              >
                <span class="fx-myday__now-pill fx-tabular">Сейчас · {{ myday.currentTime }}</span>
                <span class="fx-myday__now-rule" aria-hidden="true" />
              </div>

              <div
                v-for="item in timelineAfterNow"
                :key="item.id"
                tabindex="-1"
                class="fx-myday__agenda-row"
                :class="{
                  '--done': item.done,
                  '--overdue': item.overdue,
                  '--overlap': item.hasOverlap,
                }"
                :data-agenda-item="item.objectKey"
                :data-agenda-time="item.time"
              >
                <div class="fx-myday__time fx-tabular">
                  <span>{{ item.time }}</span>
                  <small v-if="item.endTime">{{ item.endTime }}</small>
                </div>
                <div class="fx-myday__item-body">
                  <div class="fx-myday__item-title-row">
                    <span class="fx-myday__item-title">{{ item.title }}</span>
                    <FxTag v-if="item.mergedCount > 1" size="small" type="info" :bordered="false" data-merged-badge>
                      Объединено · {{ item.mergedCount }}
                    </FxTag>
                    <FxTag v-if="item.hasOverlap" size="small" type="warning" :bordered="false">
                      Пересечение
                    </FxTag>
                    <FxTag v-if="item.staleVersion" size="small" type="warning" :bordered="false">
                      Устарела версия
                    </FxTag>
                    <FxTag v-if="item.done" size="small" type="success" :bordered="false">
                      Готово
                    </FxTag>
                  </div>
                  <p class="fx-myday__muted">{{ item.subtitle }}</p>
                  <div class="fx-myday__item-meta">
                    <FxTag
                      v-for="label in item.sourceLabels"
                      :key="label"
                      size="small"
                      :bordered="false"
                    >
                      {{ label }}
                    </FxTag>
                  </div>
                </div>
                <div class="fx-myday__row-action">
                  <FxButton
                    v-if="item.primaryTaskId"
                    size="small"
                    secondary
                    @click="openAgendaTask(item)"
                  >
                    Задача
                  </FxButton>
                  <RouterLink
                    v-else-if="item.primaryApprovalId"
                    :to="item.href"
                    class="fx-myday__inline-link"
                  >
                    Решение
                  </RouterLink>
                </div>
              </div>
            </div>
          </FxCard>
        </section>
      </main>

      <!-- Side column: pending approvals + inbox + local activity log -->
      <aside class="fx-myday__side" aria-label="Входящие и ожидающие решения">
        <FxCard :bordered="true" data-approvals-summary>
          <div class="fx-myday__section-head">
            <div class="fx-myday__section-title-row">
              <FxIcon name="check-square" :size="18" />
              <h2>Ожидают решения</h2>
              <FxCounterBadge :count="myday.pendingApprovalsCount.value" tone="primary" />
            </div>
          </div>

          <div v-if="pendingApprovalsPreview.length === 0" class="fx-myday__inline-empty">
            Нет заявок, ожидающих вашего решения.
          </div>

          <ul v-else class="fx-myday__list">
            <li
              v-for="approval in pendingApprovalsPreview"
              :key="approval.id"
              class="fx-myday__side-item"
              :data-summary-approval="approval.id"
            >
              <div class="fx-myday__item-title-row">
                <span class="fx-myday__item-title">{{ approval.title }}</span>
              </div>
              <div class="fx-myday__item-meta">
                <FxTag size="small" :bordered="false">{{ approval.sourceLabel }}</FxTag>
                <span>{{ approval.initiator }}</span>
                <FxTag v-if="approval.overdue" size="small" type="error" :bordered="false">
                  Просрочено
                </FxTag>
                <FxTag v-if="myday.isApprovalStale(approval)" size="small" type="warning" :bordered="false">
                  v{{ approval.version }} / v{{ approval.latestVersion }}
                </FxTag>
              </div>
              <RouterLink
                :to="`/my-day/approvals?selected=${approval.id}`"
                class="fx-myday__inline-link"
              >
                Открыть заявку
                <FxIcon name="next" :size="14" />
              </RouterLink>
            </li>
          </ul>

          <div class="fx-myday__card-footer">
            <RouterLink to="/my-day/approvals" class="fx-myday__footer-link" data-link-approvals>
              Все согласования ({{ myday.pendingApprovalsCount.value }})
              <FxIcon name="next" :size="14" />
            </RouterLink>
          </div>
        </FxCard>

        <FxCard :bordered="true" data-inbox-summary>
          <div class="fx-myday__section-head">
            <div class="fx-myday__section-title-row">
              <FxIcon name="bell" :size="18" />
              <h2>Входящие</h2>
              <FxCounterBadge :count="myday.unreadInboxCount.value" tone="alert" />
            </div>
          </div>

          <div v-if="unreadInboxPreview.length === 0" class="fx-myday__inline-empty">
            Новых входящих событий нет.
          </div>

          <ul v-else class="fx-myday__list">
            <li
              v-for="item in unreadInboxPreview"
              :key="item.id"
              class="fx-myday__side-item"
              :class="{ '--read': item.read }"
              :data-summary-inbox="item.id"
            >
              <div class="fx-myday__item-title-row">
                <span class="fx-myday__item-title">{{ item.title }}</span>
              </div>
              <p class="fx-myday__muted">{{ item.summary }}</p>
              <div class="fx-myday__item-meta">
                <FxTag size="small" :bordered="false">{{ item.sourceLabel }}</FxTag>
                <span>{{ item.author }}</span>
                <span class="fx-tabular">{{ item.time }}</span>
              </div>
              <div class="fx-myday__side-actions">
                <FxButton
                  v-if="!item.read"
                  size="tiny"
                  secondary
                  :data-mark-read="item.id"
                  @click="myday.markInboxRead(item.id, true)"
                >
                  Прочитано
                </FxButton>
                <span v-else class="fx-myday__muted">Прочитано</span>
                <RouterLink :to="item.href" class="fx-myday__inline-link">
                  {{ item.linkedApprovalId ? 'К согласованию' : 'Открыть' }}
                </RouterLink>
              </div>
            </li>
          </ul>

          <div class="fx-myday__card-footer">
            <RouterLink to="/my-day/inbox" class="fx-myday__footer-link" data-link-inbox>
              Перейти во входящие ({{ myday.unreadInboxCount.value }})
              <FxIcon name="next" :size="14" />
            </RouterLink>
          </div>
        </FxCard>

        <FxCard :bordered="true" data-local-log>
          <div class="fx-myday__section-head">
            <div class="fx-myday__section-title-row">
              <FxIcon name="shield" :size="16" />
              <h3>Локальный журнал макета</h3>
            </div>
            <FxTag size="small" type="success" :bordered="false">0 запросов в сеть</FxTag>
          </div>
          <p v-if="myday.actionLog.value.length === 0" class="fx-myday__muted">
            Действий пока нет. Любые отметки меняют только локальное состояние прототипа.
          </p>
          <ul v-else class="fx-myday__log-list">
            <li v-for="entry in myday.actionLog.value" :key="entry.id">
              <span class="fx-tabular">{{ entry.time }}</span>
              <span>{{ entry.message }}</span>
            </li>
          </ul>
        </FxCard>
      </aside>
    </div>

    <!-- Task preview modal (restores scroll/focus to original agenda time on close) -->
    <FxModal
      :show="Boolean(selectedTask)"
      preset="card"
      :title="selectedTask?.title ?? 'Задача'"
      style="max-width: 520px; width: min(94vw, 520px)"
      data-task-preview-modal
      @update:show="(visible) => { if (!visible) closeTaskPreview() }"
    >
      <template v-if="selectedTask">
        <div class="fx-myday__modal-body">
          <div class="fx-myday__item-meta">
            <FxTag size="small" type="warning" :bordered="false">{{ myday.markerLabel }}</FxTag>
            <FxTag size="small" :bordered="false">{{ selectedTask.sourceLabel }}</FxTag>
            <span>{{ selectedTask.project }}</span>
            <span class="fx-tabular">Срок: {{ selectedTask.dueTime }}</span>
          </div>
          <p>{{ selectedTask.description }}</p>
          <p class="fx-myday__muted">
            Локальный предпросмотр задачи. При закрытии фокус вернётся к слоту
            <strong class="fx-tabular">{{ myday.lastSelectedAnchorTime.value ?? selectedTask.dueTime }}</strong>
            в повестке дня.
          </p>
          <div class="fx-myday__modal-actions">
            <FxButton
              size="medium"
              :type="selectedTask.done ? 'default' : 'primary'"
              @click="myday.toggleTaskDone(selectedTask.id)"
            >
              {{ selectedTask.done ? 'Вернуть в работу' : 'Отметить выполненной (локально)' }}
            </FxButton>
            <FxButton size="medium" secondary data-close-task-preview @click="closeTaskPreview">
              Вернуться к повестке
            </FxButton>
          </div>
        </div>
      </template>
    </FxModal>
  </section>
</template>

<style scoped lang="scss">
.fx-myday {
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
    color: var(--color-text);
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

  &__top-grid {
    display: grid;
    grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr);
    gap: var(--spacing-md);
    align-items: stretch;
  }

  &__next-meeting {
    border-color: var(--color-border);
    min-width: 0;
  }

  &__next-meeting-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
    margin-bottom: var(--spacing-xs);
  }

  &__eyebrow {
    display: inline-flex;
    align-items: center;
    gap: var(--spacing-2xs);
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-link);
  }

  &__tags {
    display: flex;
    align-items: center;
    gap: var(--spacing-2xs);
    flex-wrap: wrap;
  }

  &__next-meeting-body {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: var(--spacing-sm);
    flex-wrap: wrap;
  }

  &__meeting-time {
    margin: 0 0 2px;
    font-size: var(--text-sm);
    font-weight: 600;
    color: var(--color-link);
  }

  &__meeting-title {
    margin: 0 0 4px;
    font-size: 16px;
    line-height: 1.35;
    font-weight: 600;
    color: var(--color-text);
    overflow-wrap: anywhere;
  }

  &__counters {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(112px, 1fr));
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

    &.--alert {
      border-color: color-mix(in srgb, var(--color-status-error) 45%, var(--color-border));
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

  &__return-notice {
    display: inline-flex;
    align-items: center;
    gap: var(--spacing-2xs);
    align-self: flex-start;
    padding: 4px 10px;
    border-radius: var(--radius-full);
    background: var(--color-bg-subtle);
    border: 1px solid var(--color-border);
    font-size: var(--text-xs);
    color: var(--color-text-muted);
  }

  &__layout {
    display: grid;
    grid-template-columns: minmax(0, 1.65fr) minmax(300px, 1fr);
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

  &__section {
    outline: none;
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

  &__task-row {
    display: flex;
    align-items: flex-start;
    gap: var(--spacing-sm);
    padding: var(--spacing-sm);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-bg-subtle);
    min-width: 0;
  }

  &__timeline {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-xs);
  }

  &__agenda-row {
    @include fx-focus-ring;
    display: grid;
    grid-template-columns: 60px minmax(0, 1fr) auto;
    gap: var(--spacing-sm);
    align-items: start;
    padding: var(--spacing-sm);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-bg-default);
    min-width: 0;

    &.--overdue {
      border-color: color-mix(in srgb, var(--color-status-error) 45%, var(--color-border));
    }

    &.--overlap {
      border-color: color-mix(in srgb, var(--color-status-warning) 60%, var(--color-border));
      background: color-mix(in srgb, var(--color-status-warning) 8%, var(--color-bg-default));
    }

    &.--done {
      opacity: 0.72;
    }
  }

  &__time {
    display: flex;
    flex-direction: column;
    font-size: var(--text-sm);
    font-weight: 600;
    color: var(--color-text);

    small {
      font-weight: 400;
      font-size: var(--text-xs);
      color: var(--color-text-muted);
    }
  }

  &__now-line {
    @include fx-focus-ring;
    display: flex;
    align-items: center;
    gap: var(--spacing-xs);
    padding: 4px 0;
  }

  &__now-pill {
    flex-shrink: 0;
    font-size: var(--text-xs);
    font-weight: 600;
    padding: 2px 10px;
    border-radius: var(--radius-full);
    background: var(--color-primary);
    color: var(--color-on-primary, #fff);
  }

  &__now-rule {
    flex: 1;
    height: 1px;
    background: var(--color-primary);
    opacity: 0.55;
  }

  &__item-body {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 0;
    flex: 1;
  }

  &__item-title-row {
    display: flex;
    align-items: center;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
  }

  &__item-title {
    font-size: var(--text-sm);
    font-weight: 600;
    color: var(--color-text);
    overflow-wrap: anywhere;
  }

  &__item-meta {
    display: flex;
    align-items: center;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
    font-size: var(--text-xs);
    color: var(--color-text-muted);
  }

  &__row-action {
    display: flex;
    align-items: center;
  }

  &__side-item {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: var(--spacing-sm);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-bg-subtle);
    min-width: 0;

    &.--read {
      opacity: 0.72;
    }
  }

  &__side-actions {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
  }

  &__inline-link,
  &__footer-link {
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

  &__card-footer {
    margin-top: var(--spacing-sm);
    padding-top: var(--spacing-xs);
    border-top: 1px solid var(--color-border);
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

  &__modal-body {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-sm);
    color: var(--color-text);

    p {
      margin: 0;
      font-size: var(--text-sm);
    }
  }

  &__modal-actions {
    display: flex;
    align-items: center;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
    padding-top: var(--spacing-xs);
  }

  @include fx-respond-below($bp-tablet) {
    &__top-grid,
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

    &__counter-card {
      min-height: var(--layout-touch-target);
    }

    &__task-row {
      flex-wrap: wrap;
    }

    &__agenda-row {
      grid-template-columns: 52px minmax(0, 1fr);
    }

    &__row-action {
      grid-column: 1 / -1;
      justify-content: flex-end;
    }

    :deep(button),
    &__inline-link,
    &__footer-link {
      min-height: var(--layout-touch-target);
    }
  }
}
</style>
