<script setup lang="ts">
import { computed, defineAsyncComponent, onScopeDispose, ref, useTemplateRef, watch } from 'vue'
import {
  FxCheckbox,
  FxEmpty,
  FxSelect,
  FxSpin,
  FxTable,
  FxTag,
  FxTabs,
  FxTab,
  FxBadge,
} from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { ApiError } from '~/core/contracts/problem.contracts'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable } from '~/core/api/cellTransport'
import { useWorkspace } from '~/composables/useWorkspace'
import { useSessionStore } from '~/stores/session.store'
import { closed, overdue, statuses, statusTone } from './taskList'
import { useTaskList } from './useTaskList'

const TaskForm = defineAsyncComponent(() => import('./TaskForm.vue'))

const {
  state,
  error,
  can,
  name,
  project,
  creating,
  search,
  page,
  role,
  filter,
  sort,
  now,
  projectId,
  tabs,
  rows,
  show,
  chooseProject,
} = useTaskList()
const taskForm = useTemplateRef<InstanceType<typeof TaskForm>>('taskForm')
let createdTask: string | undefined
function finishCreation(id?: string) {
  createdTask = id
  creating.value = false
}
function openCreatedTask() {
  if (!createdTask) return
  show(createdTask)
  createdTask = undefined
}
const roleOptions = [
  { label: 'Все роли', value: 'all' },
  { label: 'Делаю', value: 'self' },
  { label: 'Поручил', value: 'author' },
]
const projectOptions = computed(() =>
  state.value?.projects.map((p) => ({ value: p.id, label: p.title })),
)

const session = useSessionStore()
const { refresh, busy, run, error: commandError } = useWorkspace(null)
const operations = { start: 'Начать работу', pause: 'Отложить', resume: 'Продолжить' } as const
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

watch([projectId, role, filter, page, search, sort], clearBatch, { flush: 'sync' })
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
</script>
<template>
  <section class="fx-work">
    <header class="bar">
      <h1>Задачи</h1>
      <FxButton v-if="can('tasks.task.create')" type="primary" @click="creating = true"
        ><template #icon><FxIcon name="plus" /></template>Создать</FxButton
      >
      <FxSearchInput v-model="search" placeholder="Поиск по задачам" />
    </header>
    <div class="tools">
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
    </div>
    <FxAlert v-if="error" type="error" role="alert">{{ error }}</FxAlert>
    <FxAlert v-if="commandError" type="error" role="alert">{{ commandError }}</FxAlert>
    <div v-if="(selected.size || outcomes.size) && can('tasks.task.edit')" class="row">
      <span role="status">Выбрано {{ selected.size }} · Изменено {{ updated }}</span>
      <template v-if="selected.size">
        <FxButton v-for="(label, action) in operations" :key="action" :disabled="busy" @click="apply(action)">
          {{ label }}
        </FxButton>
      </template>
      <FxButton text :disabled="busy" @click="clearBatch">Сбросить</FxButton>
    </div>
    <div class="surface scroll">
      <FxTable :bordered="false" :single-line="true" size="medium" style="white-space: nowrap">
        <thead>
          <tr>
            <th v-if="can('tasks.task.edit')">Выбор</th>
            <th>Название</th>
            <th>Статус</th>
            <th>
              <FxButton text type="primary" @click="sort = !sort">
                Крайний срок {{ sort ? '↑' : '↕' }}
              </FxButton>
            </th>
            <th>Постановщик</th>
            <th>Исполнитель</th>
            <th>Проект</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="t in rows" :key="t.id">
            <td v-if="can('tasks.task.edit')">
              <FxCheckbox :checked="selected.has(t.id)" :disabled="busy" :aria-label="'Выбрать ' + t.title"
                @update:checked="toggle(t.id, $event)" />
              <small v-if="outcomes.has(t.id)">{{ outcomes.get(t.id) }}</small>
            </td>
            <td>
              <FxButton text type="primary" class="title" :data-panel-trigger="`task:${t.id}`" @click="show(t.id)">
                <FxIcon
                  :name="closed(t) ? 'done' : t.priority === 3 ? 'flag' : 'dot'"
                  :class="{ late: t.priority === 3 && !closed(t) }"
                />{{ t.title }}
              </FxButton>
            </td>
            <td>
              <FxTag round :bordered="false" size="small" :type="statusTone(t.status)">{{
                statuses[t.status]
              }}</FxTag>
            </td>
            <td :class="{ late: overdue(t, +now) }">{{ localDate(t.due_at, true) }}</td>
            <td>{{ name(t.author_id) }}</td>
            <td>
              <div class="row">
                <FxAvatar :name="name(t.assignee_id)" :size="26" />{{ name(t.assignee_id) }}
              </div>
            </td>
            <td>{{ project(t.project_id)?.title || '—' }}</td>
          </tr>
        </tbody>
      </FxTable>
      <div v-if="!rows.length && !error" class="empty">
        <FxSpin v-if="!state" />
        <FxEmpty
          v-else
          :description="
            search || projectId || role !== 'all' || filter !== 'open' || state.counts?.all
              ? 'Нет подходящих задач'
              : 'Задач пока нет'
          "
        >
          <template v-if="!state.tasks.length && can('tasks.task.create')" #extra>
            <FxButton secondary type="primary" @click="creating = true">Новая задача</FxButton>
          </template>
        </FxEmpty>
      </div>
    </div>
    <FxPager v-model="page" :total="state?.total" :size="state?.size" />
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
        @close="finishCreation()"
        @created="finishCreation"
      />
    </FxSheet>
  </section>
</template>
<style scoped lang="scss">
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
.late {
  color: var(--color-status-error);
}
.task-tabs {
  flex: 1;
  min-width: min(410px, 100%);
}
.filter {
  width: 170px;
}
.title :deep(.n-button__content) {
  white-space: normal;
  text-align: left;
  gap: 8px;
}
@media (max-width: 767px) {
  .filter {
    flex: 1;
    min-width: 120px;
  }
}
</style>
