<script setup lang="ts">
import { computed, defineAsyncComponent, onScopeDispose, ref, useTemplateRef, watch } from 'vue'
import {
  FxBadge,
  FxCheckbox,
  FxSelect,
  FxTab,
  FxTable,
  FxTabs,
  FxTag,
} from '~/components/ui/controls'
import {
  FxAlert,
  FxEmptyState,
  FxPager,
  FxSearchInput,
  FxSelectionBar,
  FxSurface,
  FxViewBar,
} from '~/components/ui'
import FxAvatar from '~/components/ui/FxAvatar.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { ApiError } from '~/core/contracts/problem.contracts'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable } from '~/core/api/cellTransport'
import { localDate, useWorkspace } from '~/composables/useWorkspace'
import { useSessionStore } from '~/stores/session.store'
import TaskGantt from './TaskGantt.vue'
import TaskKanbanBoard from './TaskKanbanBoard.vue'
import { taskToGanttRow } from './taskGantt'
import {
  TASK_VIEW_OPTIONS,
  type StageColumnId,
  type TaskReschedulePayload,
  type TaskStageMovePayload,
} from './taskKanban'
import { closed, overdue, statuses, statusTone } from './taskList'
import { useTaskList } from './useTaskList'

const TaskForm = defineAsyncComponent(() => import('./TaskForm.vue'))

const {
  state,
  error,
  errorStatus,
  isFetching,
  retry,
  can,
  name,
  project,
  activeProject,
  hasActiveFilters,
  onlyCompleted,
  creating,
  search,
  q,
  page,
  role,
  filter,
  view,
  sort,
  now,
  projectId,
  tabs,
  rows,
  show,
  chooseProject,
  resetFilters,
} = useTaskList()
const taskForm = useTemplateRef<InstanceType<typeof TaskForm>>('taskForm')
const creatingDueAt = ref<number | null>(null)
let createdTask: string | undefined
function openCreate(dueAt: number | null = null) {
  creatingDueAt.value = dueAt
  creating.value = true
}
function finishCreation(id?: string) {
  createdTask = id
  creating.value = false
  creatingDueAt.value = null
}
function openCreatedTask() {
  if (!createdTask) return
  show(createdTask)
  createdTask = undefined
}
function handleQuickCreate(hint: { dueAt?: number | null; status?: StageColumnId }) {
  if (hint.status && hint.status !== 'open') return
  openCreate(hint.dueAt ?? null)
}
const roleOptions = [
  { label: 'Все роли', value: 'all' },
  { label: 'Делаю', value: 'self' },
  { label: 'Поручил', value: 'author' },
]
const projectOptions = computed(() =>
  state.value?.projects.map((p) => ({ value: p.id, label: p.title })) ?? [],
)
const activeProjectLabel = computed(() => activeProject.value?.title || projectId.value)
const isForbidden = computed(() => errorStatus.value === 403)
const surfaceState = computed<'pending' | 'empty' | 'error' | 'ready'>(() => {
  if (error.value) return 'error'
  if (!state.value) return 'pending'
  if (view.value !== 'gantt' && !rows.value.length) return 'empty'
  return 'ready'
})

const session = useSessionStore()
const { refresh, busy, run, error: commandError } = useWorkspace(null)
const operations = { start: 'Начать работу', pause: 'Отложить', resume: 'Продолжить' } as const
const selectionActions = (Object.entries(operations) as [Operation, string][]).map(([id, label]) => ({
  id,
  label,
}))
const selected = ref(new Set<string>())
const outcomes = ref(new Map<string, string>())
const updated = computed(() => [...outcomes.value.values()].filter((item) => item === 'Готово').length)
type Operation = keyof typeof operations
type Pending = { action: Operation; version: number; idempotencyKey: string }
const unresolved = new Map<string, Pending>()
let batch: { action: Operation; remaining: string; key: string } | undefined
let request: AbortController | undefined

function clearBatch() {
  request?.abort()
  batch = undefined
  selected.value.clear()
  outcomes.value.clear()
}

function toggle(id: string, value: boolean) {
  if (busy.value) return
  outcomes.value.clear()
  if (value) selected.value.add(id)
  else selected.value.delete(id)
}

function handleOpenTask(id: string, event: MouseEvent) {
  const trigger = event.currentTarget instanceof HTMLElement ? event.currentTarget : undefined
  show(id, trigger)
}

watch([projectId, role, filter, page, search, sort], clearBatch, { flush: 'sync' })
watch(errorStatus, (status) => {
  if (status === 403) clearBatch()
}, { flush: 'sync' })
watch(() => session.queryScope, () => {
  clearBatch()
  unresolved.clear()
  createdTask = undefined
  creating.value = false
}, { flush: 'sync' })
onScopeDispose(() => request?.abort())

function apply(action: Operation) {
  if (busy.value || !selected.value.size || !can('tasks.task.edit')) return
  const ids = [...selected.value].sort()
  const selection = ids.join(',')
  // A partial retry keeps the original group even after successful rows leave the selection.
  if (batch?.action !== action || batch.remaining !== selection) {
    outcomes.value.clear()
    batch = { action, remaining: selection, key: crypto.randomUUID() }
  }
  const group = batch
  request = new AbortController()
  const { signal } = request
  const context = session.contextHeaders
  const cancelled = () => signal.aborted || context.signal.aborted
  void run(async () => {
    const call = getApiClient().call
    if (!call) throw unavailable()
    // Resolve lost receipts before asking for the next actions. A committed start is no longer offered.
    const outstanding = ids.filter((id) => unresolved.has(id))
    const fresh = ids.filter((id) => !unresolved.has(id))
    for (const id of [...outstanding, ...fresh]) {
      if (cancelled()) return
      let command = unresolved.get(id)
      if (command && command.action !== action) {
        outcomes.value.set(id, 'Сначала повторите «' + operations[command.action] + '»')
        continue
      }
      try {
        if (!command) {
          const { data } = await call('tasks.task.get', { id }, context, signal)
          if (cancelled()) return
          if (!data.actions.includes(action)) {
            outcomes.value.set(id, 'Действие недоступно')
            continue
          }
          command = { action, version: data.version, idempotencyKey: [group.key, id, data.version].join('.') }
          unresolved.set(id, command)
        }
        await call(`tasks.task.${action}`, { id, version: command.version },
          { ...context, idempotencyKey: command.idempotencyKey }, signal)
        if (cancelled()) return
        unresolved.delete(id)
        outcomes.value.set(id, 'Готово')
        selected.value.delete(id)
      } catch (error) {
        if (cancelled()) return
        const refused = error instanceof ApiError && error.errorCode !== 'command_in_progress' &&
          [400, 401, 403, 404, 409, 422].includes(error.status)
        if (refused) unresolved.delete(id)
        outcomes.value.set(id, refused ? 'Действие отклонено' : 'Изменение не подтверждено')
      }
    }
    group.remaining = ids.filter((id) => selected.value.has(id)).join(',')
    await refresh('task')
  })
}

function handleSelectionAction(actionId: string) {
  if (actionId in operations) apply(actionId as Operation)
}

watch(view, (nextView) => {
  if (nextView !== 'list') clearBatch()
}, { flush: 'sync' })

const props = withDefaults(
  defineProps<{
    wipLimits?: Partial<Record<StageColumnId, number | null>>
    onReschedule?: (payload: TaskReschedulePayload) => Promise<void>
  }>(),
  {
    wipLimits: undefined,
    onReschedule: undefined,
  },
)

const canMoveTasks = computed(() =>
  can('tasks.task.edit') || can('tasks.task.transition') || can('tasks.task.accept'),
)

async function handleMoveStage(payload: TaskStageMovePayload): Promise<void> {
  const call = getApiClient().call
  if (!call) throw unavailable()
  const context = session.contextHeaders
  const { data } = await call('tasks.task.get', { id: payload.task.id }, context)
  if (!data.actions.includes(payload.action)) {
    throw new ApiError({
      status: 403,
      type: 'about:blank',
      title: 'Недостаточно прав или переход недоступен для текущей стадии задачи.',
    })
  }
  const input = { id: payload.task.id, version: data.version }
  const command = { ...context, idempotencyKey: crypto.randomUUID() }
  if (payload.action === 'accept') {
    // History is newest first. A legacy review may have no result attempt.
    const { items } = await call('tasks.task.result_attempts', { id: input.id }, context)
    const pending = items.find((item) => item.reviewState === 'pending')
    await call('tasks.task.accept', pending ? { ...input, attemptNo: pending.attemptNo } : input, command)
  } else {
    await call(`tasks.task.${payload.action}`, input, command)
  }
  await refresh('task')
}

async function handleReschedule(payload: TaskReschedulePayload): Promise<void> {
  if (props.onReschedule) {
    await props.onReschedule(payload)
  } else {
    const call = getApiClient().call
    if (!call) {
      throw new ApiError({
        status: 501, type: 'about:blank', title: 'Перенос срока не подключён к серверу.',
      })
    }
    await call('tasks.task.update', {
      id: payload.task.id, version: payload.snapshot.version, due_at: payload.newDueAt,
    }, { ...session.contextHeaders, idempotencyKey: crypto.randomUUID() })
  }
  await refresh('task')
}

async function reloadBoard(): Promise<void> {
  await refresh('task')
}

const ganttRows = computed(() => rows.value.map(taskToGanttRow))
</script>

<template>
  <section class="fx-work tasks-board" aria-label="Задачи">
    <FxPageHeader title="Задачи">
      <template v-if="can('tasks.task.create') && !isForbidden" #primary>
        <FxButton type="primary" @click="openCreate()">
          <template #icon><FxIcon name="plus" /></template>Создать
        </FxButton>
      </template>
      <template #search>
        <FxSearchInput v-model="search" placeholder="Поиск по задачам" />
      </template>
    </FxPageHeader>

    <div class="tools tasks-tools">
      <FxTabs v-model:value="filter" type="line" size="small" class="task-tabs" :tabs-padding="4">
        <FxTab v-for="tab in tabs" :key="tab.id" :name="tab.id">
          {{ tab.label }}
          <FxBadge
            style="margin-left: 6px"
            :type="tab.id === 'late' && tab.count ? 'error' : 'default'"
            :value="tab.count"
            show-zero
          />
        </FxTab>
      </FxTabs>
      <div class="tasks-filters">
        <FxSelect
          v-model:value="role"
          aria-label="Моя роль в задаче"
          class="filter"
          :options="roleOptions"
        />
        <FxSelect
          :value="projectId || null"
          placeholder="Все проекты"
          aria-label="Проект"
          clearable
          filterable
          class="filter"
          :options="projectOptions"
          @update:value="chooseProject"
        />
        <FxViewBar
          v-model="view"
          label="Представление задач"
          :options="TASK_VIEW_OPTIONS"
        />
        <FxButton
          v-if="hasActiveFilters"
          size="small"
          secondary
          data-reset-filters
          @click="resetFilters"
        >
          Сбросить фильтры
        </FxButton>
      </div>
    </div>

    <div v-if="projectId" class="active-filters" role="region" aria-label="Активные фильтры">
      <FxTag
        round
        closable
        size="small"
        type="info"
        data-active-project-filter
        @close="chooseProject(null)"
      >
        Проект: {{ activeProjectLabel }}
      </FxTag>
    </div>

    <FxAlert v-if="commandError" type="error" role="alert">{{ commandError }}</FxAlert>

    <FxSelectionBar
      v-if="view === 'list' && selected.size && can('tasks.task.edit')"
      :count="selected.size"
      label="Выбрано"
      :actions="selectionActions"
      :busy="busy"
      clear-label="Сбросить"
      @action="handleSelectionAction"
      @clear="clearBatch"
    >
      <template v-if="updated" #extra>
        <small role="status">Изменено {{ updated }}</small>
      </template>
    </FxSelectionBar>
    <div v-else-if="view === 'list' && outcomes.size && can('tasks.task.edit')" class="row outcomes-bar">
      <span role="status">Изменено {{ updated }}</span>
      <FxButton text :disabled="busy" @click="clearBatch">Сбросить</FxButton>
    </div>

    <FxSurface
      :state="surfaceState"
      label="Список задач"
      :refreshing="isFetching && !!state"
      :error-message="error"
      :retrying="isFetching"
      pending-label="Загрузка задач…"
      @retry="retry"
    >
      <template #error="{ retry: retryLoad }">
        <FxEmptyState
          v-if="isForbidden"
          variant="forbidden"
          title="Нет доступа к задачам"
          :description="error || 'У активной роли недостаточно прав для просмотра задач.'"
          reset-label="Проверить снова"
          @reset="retryLoad"
        />
        <FxAlert
          v-else
          type="error"
          retry-label="Повторить"
          :retrying="isFetching"
          @retry="retryLoad"
        >
          {{ error }}
        </FxAlert>
      </template>

      <template #empty>
        <FxEmptyState
          v-if="page > 1"
          variant="search"
          title="На этой странице нет задач"
          description="Попробуйте вернуться на первую страницу или сбросить фильтры."
          reset-label="На первую страницу"
          @reset="page = 1"
        />
        <FxEmptyState
          v-else-if="onlyCompleted"
          variant="search"
          title="Нет активных задач"
          reset-label="Показать завершённые"
          :action-label="can('tasks.task.create') ? 'Новая задача' : ''"
          @reset="filter = 'done'"
          @action="creating = true"
        />
        <FxEmptyState
          v-else-if="hasActiveFilters || state?.counts?.all"
          variant="search"
          title="Нет подходящих задач"
          description="Попробуйте изменить условия поиска или сбросить фильтры."
          reset-label="Сбросить фильтры"
          :action-label="can('tasks.task.create') ? 'Новая задача' : ''"
          @reset="resetFilters"
          @action="creating = true"
        />
        <FxEmptyState
          v-else
          title="Задач пока нет"
          description="Создайте первую задачу, чтобы распределить работу."
          :action-label="can('tasks.task.create') ? 'Новая задача' : ''"
          @action="creating = true"
        />
      </template>

      <div v-if="view === 'list'" class="scroll">
        <FxTable :bordered="false" :single-line="true" size="medium" class="tasks-table">
          <thead>
            <tr>
              <th v-if="can('tasks.task.edit')" class="col-select">Выбор</th>
              <th>Название</th>
              <th class="col-desktop">Статус</th>
              <th :aria-sort="sort ? 'ascending' : 'none'">
                <FxButton text type="primary" data-sort-due @click="sort = !sort">
                  Крайний срок {{ sort ? '↑' : '↕' }}
                </FxButton>
              </th>
              <th class="col-desktop">Постановщик</th>
              <th>Исполнитель</th>
              <th class="col-desktop">Проект</th>
              <th class="col-desktop">Результат</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="t in rows" :key="t.id" class="task-row" :data-task-id="t.id">
              <td v-if="can('tasks.task.edit')" class="col-select">
                <FxCheckbox
                  :checked="selected.has(t.id)"
                  :disabled="busy"
                  :aria-label="'Выбрать ' + t.title"
                  @update:checked="toggle(t.id, $event)"
                />
                <small v-if="outcomes.has(t.id)" class="outcome">{{ outcomes.get(t.id) }}</small>
              </td>
              <td class="col-title">
                <FxButton
                  text
                  type="primary"
                  class="title"
                  :data-panel-trigger="`task:${t.id}`"
                  @click="handleOpenTask(t.id, $event)"
                >
                  <FxIcon
                    :name="closed(t) ? 'done' : t.priority === 3 ? 'flag' : 'dot'"
                    :class="{ late: t.priority === 3 && !closed(t) }"
                  />{{ t.title }}
                </FxButton>
                <details class="mobile-meta">
                  <summary>Подробнее</summary>
                  <dl>
                    <div>
                      <dt>Статус</dt>
                      <dd>{{ statuses[t.status] ?? t.status }}</dd>
                    </div>
                    <div>
                      <dt>Постановщик</dt>
                      <dd>{{ name(t.author_id) }}</dd>
                    </div>
                    <div>
                      <dt>Проект</dt>
                      <dd>{{ project(t.project_id)?.title || 'Без проекта' }}</dd>
                    </div>
                    <div>
                      <dt>Результат</dt>
                      <dd>{{ t.requires_acceptance ? 'Требуется' : 'Не требуется' }}</dd>
                    </div>
                  </dl>
                </details>
              </td>
              <td class="col-desktop">
                <FxTag round :bordered="false" size="small" :type="statusTone(t.status)">{{
                  statuses[t.status] ?? t.status
                }}</FxTag>
              </td>
              <td class="col-due" :class="{ late: overdue(t, +now) }">
                <template v-if="t.due_at">
                  <span>{{ localDate(t.due_at, true) }}</span>
                  <span v-if="overdue(t, +now)" class="overdue-label">Просрочено</span>
                </template>
                <span v-else class="muted">Без срока</span>
              </td>
              <td class="col-desktop">{{ name(t.author_id) }}</td>
              <td class="col-assignee">
                <div class="row assignee">
                  <FxAvatar :name="name(t.assignee_id)" :size="26" />
                  <span>{{ name(t.assignee_id) }}</span>
                </div>
              </td>
              <td class="col-desktop">{{ project(t.project_id)?.title || 'Без проекта' }}</td>
              <td class="col-desktop">
                <FxTag v-if="t.requires_acceptance" round :bordered="false" size="small" type="warning">
                  Требуется
                </FxTag>
                <span v-else class="muted">—</span>
              </td>
            </tr>
          </tbody>
        </FxTable>
      </div>
      <TaskGantt
        v-else-if="view === 'gantt'"
        :project-id="projectId"
        :items="ganttRows"
        :q="q"
        :status="filter"
        :role="role"
        :actor-id="state?.actor"
        :sort-by-due="sort"
        :auto-load="true"
        :bulk-shift-enabled="can('tasks.task.edit') && !isForbidden"
        @open-task="show"
        @applied="reloadBoard"
      />
      <TaskKanbanBoard
        v-else
        :mode="view === 'deadlines' ? 'deadlines' : 'kanban'"
        :tasks="rows"
        :now="+now"
        :can-create="can('tasks.task.create') && !isForbidden"
        :can-move="(view === 'deadlines' ? can('tasks.task.edit') : canMoveTasks) && !isForbidden"
        :name="name"
        :project-title="(id) => project(id)?.title || 'Без проекта'"
        :wip-limits="props.wipLimits"
        :on-move-stage="handleMoveStage"
        :on-reschedule="handleReschedule"
        :on-reload="reloadBoard"
        @open-task="show"
        @quick-create="handleQuickCreate"
      />
    </FxSurface>

    <FxPager v-if="view !== 'gantt'" v-model="page" :total="state?.total" :size="state?.size" :loading="isFetching" show-total />

    <FxSheet
      :show="creating"
      title="Новая задача"
      :width="660"
      :busy="taskForm?.busy"
      @close="finishCreation()"
      @after-leave="openCreatedTask"
    >
      <TaskForm
        ref="taskForm"
        :project-id="projectId"
        :initial-due-at="creatingDueAt"
        @close="finishCreation()"
        @created="finishCreation"
      />
    </FxSheet>
  </section>
</template>

<style scoped lang="scss">
.tasks-board {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}
.tasks-tools {
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs) var(--spacing-sm);
  margin: 0;
}
.tasks-filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
  min-width: 0;
}
.active-filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
}
.outcomes-bar {
  font-size: var(--text-sm);
  color: var(--color-text-muted);
}
.tasks-table {
  white-space: nowrap;
}
.title {
  display: flex;
  align-items: center;
  gap: 10px;
  font-weight: 550;
  white-space: normal;
  min-width: 180px;
  max-width: 480px;
  overflow-wrap: anywhere;
}
.assignee {
  flex-wrap: nowrap;
}
.late {
  color: var(--color-status-error);
}
.overdue-label {
  display: block;
  font-size: var(--text-xs);
  font-weight: 600;
}
.outcome {
  display: block;
  margin-top: 2px;
  white-space: normal;
}
.task-tabs {
  flex: 1 1 260px;
  min-width: 0;
  max-width: 100%;
}
.filter {
  width: 170px;
}
.mobile-meta {
  display: none;
  margin-top: 6px;
  font-size: var(--text-xs);
  color: var(--color-text-muted);
}
.mobile-meta dl {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: 2px 10px;
  margin: 6px 0 0;
}
.mobile-meta dt {
  color: var(--color-text-muted);
}
.mobile-meta dd {
  margin: 0;
  color: var(--color-text);
  overflow-wrap: anywhere;
}
.title :deep(.n-button__content) {
  white-space: normal;
  text-align: left;
  gap: 8px;
}
@media (max-width: 767px) {
  .tasks-tools {
    flex-direction: column;
    align-items: stretch;
  }
  .tasks-filters {
    width: 100%;
  }
  .filter {
    flex: 1 1 120px;
    min-width: 0;
  }
  .tasks-table {
    white-space: normal;
  }
  .tasks-table thead,
  .task-row td.col-desktop {
    display: none;
  }
  .task-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    grid-template-areas:
      'title title'
      'assignee due'
      'select select';
    gap: 6px 12px;
    padding: 12px;
    border-bottom: 1px solid var(--color-border);
  }
  .task-row td:not(.col-desktop) {
    display: block;
    height: auto;
    padding: 0;
    border: 0;
  }
  .col-title {
    grid-area: title;
  }
  .col-assignee {
    grid-area: assignee;
  }
  .col-due {
    grid-area: due;
    text-align: right;
  }
  .col-select {
    grid-area: select;
  }
  .title {
    min-width: 0;
    max-width: none;
  }
  .mobile-meta {
    display: block;
  }
}
</style>
