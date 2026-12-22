<script setup lang="ts">
import { computed, onScopeDispose, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { getApiClient } from '~/core/api/clientSingleton'
import { type CellResult, unavailable } from '~/core/api/cellTransport'
import { useSessionStore } from '~/stores/session.store'
import { useIntervalFn } from '@vueuse/core'
import { FxSpin, FxTag } from '~/components/ui/controls'
import { FxAlert, FxEmptyState } from '~/components/ui'
import FxButton from '~/components/ui/FxButton.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { localDate, useWorkspace } from '~/composables/useWorkspace'
import { useWorkspaceExtensions } from '~/composables/useWorkspaceExtensions'
import type { PanelProps } from '~/core/contracts/panel'
import TaskResult from './TaskResult.vue'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { describeTaskError, overdue, statuses, statusTone, type TaskErrorInfo } from './taskList'

const props = defineProps<PanelProps>()
const emit = defineEmits<{ close: []; afterLeave: [] }>()
const { Conversation, taskExtensions } = useWorkspaceExtensions()
const { state, run, error, errorStatus, isFetching, retry: retryWorkspace, busy, can, name, project, refresh } = useWorkspace(
  () => ({ view: 'task', id: props.id }) as const,
)
const sections = computed(() =>
  taskExtensions.filter((item) => item.slot === 'section' && can(item.permission)),
)
const buttons = computed(() =>
  taskExtensions.filter((item) => item.slot === 'action' && can(item.permission)),
)
const panels = usePanelStackStore()
const selected = computed(() => state.value?.tasks.find((t) => t.id === props.id))
const router = useRouter()
const session = useSessionStore()
const origin = ref<'loading' | 'available' | 'discussion' | 'unavailable'>('loading')
const originNotice = ref('')
let sourceRequest: AbortController | undefined

async function readOrigin(navigate = false) {
  sourceRequest?.abort()
  const id = selected.value?.id
  origin.value = 'loading'
  originNotice.value = ''
  if (!props.show || !id) return
  const controller = sourceRequest = new AbortController()
  const context = session.contextHeaders
  try {
    const call = getApiClient().call
    if (!call) throw unavailable()
    const result = await call('tasks.task.read_source', { id }, context, controller.signal)
    if (controller.signal.aborted || context.signal.aborted) return
    if (result.state === 'unavailable') {
      origin.value = 'unavailable'
      if (navigate) originNotice.value = 'Исходное сообщение недоступно.'
      return
    }
    const source = result.source
    const channel = source.space === 'messenger'
    if (!channel && source.subject.type !== 'task' && source.subject.type !== 'tenant_company') {
      origin.value = 'discussion'
      return
    }
    origin.value = 'available'
    if (!navigate) return
    await router.push({
      path: !channel && source.subject.type === 'task' ? '/messenger/tasks' : '/messenger',
      query: {
        workspace: session.activeAccountId, company: context.companyId,
        chat: channel ? source.channelId : source.subject.id,
        kind: channel ? 'channel' : undefined,
        message: source.messageId,
      },
    })
  } catch {
    if (!controller.signal.aborted && !context.signal.aborted) {
      origin.value = 'unavailable'
      if (navigate) originNotice.value = 'Не удалось открыть исходное сообщение.'
    }
  }
}
watch([() => props.show, () => selected.value?.id, () => session.queryScope],
  () => { void readOrigin() }, { immediate: true, flush: 'sync' })
onScopeDispose(() => sourceRequest?.abort())

const now = ref(Date.now())
useIntervalFn(() => { now.value = Date.now() }, 30000)

type Detail = CellResult<'tasks.task.get'>['data']
const detail = shallowRef<Detail>()
const accessScope = computed(() => JSON.stringify([
  session.queryScope, state.value?.company, state.value?.actor, state.value?.task_submit,
  state.value?.permissions.slice().sort(),
]))
const resultBusy = ref(false)
const resultDirty = ref(false)
const blocked = computed(() => busy.value || resultBusy.value)
const detailError = ref<TaskErrorInfo | null>(null)
const detailLoading = ref(false)
const commandError = ref<TaskErrorInfo | null>(null)
const actions = computed(() => detail.value?.actions ?? [])
const controls = { start: 'Начать работу', pause: 'Отложить', resume: 'Продолжить' } as const
type ActionKey = keyof typeof controls | 'timer_start' | 'timer_stop'
type PendingCommand = { action: ActionKey; id: string; version: number; key: string }
const pendingAction = ref<ActionKey | null>(null)
const retryCommand = shallowRef<PendingCommand | null>(null)
const detailRevision = ref(0)
const actionsDisabled = computed(() =>
  busy.value || detailLoading.value || !!detailError.value || !!retryCommand.value,
)
const counts = {
  checklistCount: 'Пункты чек-листа', coassigneeCount: 'Соисполнители',
  watcherCount: 'Наблюдатели', dependencyCount: 'Зависимости',
} as const
const visibleCounts = computed(() => {
  const data = detail.value
  return (Object.keys(counts) as (keyof typeof counts)[]).filter((key) => data?.[key] !== undefined)
})
const timer = computed(() => detail.value?.activeTimer)
const workspaceErrorInfo = computed(() => {
  if (!error.value) return null
  return describeTaskError(
    errorStatus.value !== null ? { status: errorStatus.value, message: error.value } : new Error(error.value),
    'Задача недоступна',
  )
})
let requests = new AbortController()
let detailRequest = 0

async function loadDetail() {
  const id = selected.value?.id
  if (!id || !props.show) return
  const { signal } = requests
  const request = ++detailRequest
  detailError.value = null
  detailLoading.value = true
  try {
    const call = getApiClient().call
    if (!call) throw unavailable()
    const { data } = await call('tasks.task.get', { id }, session.contextHeaders, signal)
    if (signal.aborted || request !== detailRequest) return
    if (selected.value?.version !== data.version) {
      await refresh('task')
      if (signal.aborted || request !== detailRequest) return
      if (selected.value?.version !== data.version) throw unavailable()
    }
    detail.value = data
    detailRevision.value++
  } catch (failure) {
    if (signal.aborted || request !== detailRequest) return
    const info = describeTaskError(failure, 'Не удалось загрузить действия задачи.')
    detailError.value = info
    if (info.status === 401 || info.status === 403 || info.status === 404) clearActions()
  } finally {
    if (!signal.aborted && request === detailRequest) detailLoading.value = false
  }
}

function clearActions() {
  requests.abort()
  requests = new AbortController()
  detail.value = undefined
  commandError.value = null
  retryCommand.value = null
  pendingAction.value = null
  detailLoading.value = resultDirty.value = resultBusy.value = false
}

watch([() => props.show, () => selected.value?.id, accessScope, () => selected.value?.version],
  ([show, id, scope], [wasShown, previousId, previousScope]) => {
    if (show !== wasShown || id !== previousId || scope !== previousScope) {
      clearActions()
      detailError.value = null
    }
    void loadDetail()
  }, { immediate: true, flush: 'sync' })
onScopeDispose(() => requests.abort())

onScopeDispose(panels.beforeClose({ kind: 'task', id: props.id }, () =>
  !blocked.value && (!resultDirty.value || window.confirm('Закрыть задачу без сохранения результата?')),
))

function history(id: string, cursor?: string) {
  const call = getApiClient().call
  if (!call || detail.value?.id !== id) throw unavailable()
  return call('tasks.task.result_attempts', { id, cursor }, session.contextHeaders, requests.signal)
}

const transition: InstanceType<typeof TaskResult>['$props']['transition'] = async ({ id, action, body, key }, replay) => {
  const call = getApiClient().call
  if (!call || detail.value?.id !== id || (!replay && !actions.value.includes(action))) throw unavailable()
  await call(`tasks.task.${action}`, { id, ...body },
    { ...session.contextHeaders, idempotencyKey: key }, requests.signal)
}

async function reload() {
  const { signal } = requests
  const request = detailRequest
  await refresh('task')
  // A changed workspace version already triggered its own detail request.
  if (!signal.aborted && request === detailRequest) await loadDetail()
}

function refreshReview() {
  commandError.value = null
  void run(reload)
}

function execute(command: PendingCommand) {
  if (blocked.value) return
  pendingAction.value = command.action
  commandError.value = null
  void run(async () => {
    const call = getApiClient().call
    if (!call) {
      commandError.value = describeTaskError(unavailable())
      pendingAction.value = null
      return
    }
    const context = { ...session.contextHeaders, idempotencyKey: command.key }
    const { action, id, version } = command
    const { signal } = requests
    let failedInfo: TaskErrorInfo | null = null
    try {
      if (action === 'timer_start' || action === 'timer_stop') {
        await call(action === 'timer_start' ? 'tasks.timer.start' : 'tasks.timer.stop', { id }, context, signal)
      } else {
        await call(`tasks.task.${action}`, { id, version }, context, signal)
      }
      retryCommand.value = null
    } catch (failure) {
      if (signal.aborted || context.signal.aborted) return
      failedInfo = describeTaskError(failure, 'Не удалось выполнить действие.')
      if (failedInfo.retryable) {
        retryCommand.value = command
      } else {
        retryCommand.value = null
      }
      commandError.value = failedInfo
    } finally {
      pendingAction.value = null
      // Reconcile state after success or definitive conflict/revocation without wiping retry state on transient errors.
      if (!signal.aborted && !context.signal.aborted && !failedInfo?.retryable) {
        const preserved = failedInfo
        await reload()
        if (preserved && !signal.aborted) commandError.value = preserved
      }
    }
  })
}

function change(action: ActionKey) {
  const task = detail.value
  if (!task || !task.actions.includes(action) || actionsDisabled.value || resultBusy.value || resultDirty.value) return
  if (action === 'timer_start' && task.activeTimer) return
  if (action === 'timer_stop' && task.activeTimer?.task_id !== task.id) return
  execute({ action, id: task.id, version: task.version, key: crypto.randomUUID() })
}

function retryPendingCommand() {
  if (retryCommand.value) execute(retryCommand.value)
}

function handleCommandAction() {
  if (retryCommand.value) {
    retryPendingCommand()
  } else if (commandError.value?.refreshRecommended) {
    commandError.value = null
    void run(reload)
  }
}
</script>

<template>
  <FxSheet
    :show="show"
    :width="980"
    :busy="blocked"
    title="Задача"
    @close="emit('close')"
    @after-leave="emit('afterLeave')"
  >
    <div v-if="selected" class="details" :data-task-id="selected.id">
      <div class="stack parameters" aria-label="Параметры задачи">
        <div class="row">
          <FxTag round :bordered="false" :type="statusTone(selected.status)">{{
            statuses[selected.status] ?? selected.status
          }}</FxTag>
          <FxTag v-if="selected.requires_acceptance" round :bordered="false" size="small" type="warning">Требуется приёмка</FxTag>
          <FxTag v-if="timer" round :bordered="false" size="small" type="info" data-active-timer>Таймер: с {{ localDate(timer.started_at, true) }}</FxTag>
          <small>{{ ['', 'Низкий', 'Обычный', 'Высокий'][selected.priority] }} приоритет</small>
        </div>
        <h2>{{ selected.title }}</h2>
        <div class="origin-row">
          <FxButton v-if="origin === 'available'" text :disabled="blocked || resultDirty" @click="readOrigin(true)">Исходное сообщение</FxButton>
          <small v-else-if="origin === 'discussion'" class="muted">Сообщение в обсуждении</small>
          <small v-else-if="origin === 'unavailable'" class="muted">Исходное сообщение недоступно</small>
          <small v-else class="muted">Проверка источника…</small>
          <small v-if="originNotice" role="status" class="muted">{{ originNotice }}</small>
        </div>
        <details v-if="selected.description" open>
          <summary>Описание</summary>
          <p class="body">{{ selected.description }}</p>
        </details>
        <div class="meta-grid">
          <div>
            <small>Постановщик</small>
            <p>{{ name(selected.author_id) }}</p>
          </div>
          <div>
            <small>Исполнитель</small>
            <p>{{ name(selected.assignee_id) }}</p>
          </div>
          <div>
            <small>Крайний срок</small>
            <p v-if="selected.due_at" :class="{ late: overdue(selected, +now) }">
              {{ localDate(selected.due_at, true) }}
              <span v-if="overdue(selected, +now)" class="overdue-label">Просрочено</span>
            </p>
            <p v-else class="muted">Без срока</p>
          </div>
          <div>
            <small>Проект</small>
            <p v-if="selected.project_id">
              <FxButton
                text
                type="primary"
                @click="panels.open({ kind: 'project', id: selected.project_id })"
              >
                {{ project(selected.project_id)?.title || 'Открыть проект' }}
              </FxButton>
            </p>
            <p v-else class="muted">Без проекта</p>
          </div>
        </div>
        <component v-for="item in sections" :key="item.id" :is="item.view" :task="selected" />
        <FxAlert
          v-if="detailError"
          :type="detailError.retryable ? 'error' : 'warning'"
          :retry-label="detailError.retryable ? 'Повторить' : 'Обновить'"
          :retrying="detailLoading"
          @retry="loadDetail()"
        >
          {{ detailError.message }}
        </FxAlert>
        <template v-if="detail">
          <div class="row">
            <template v-for="(label, action) in controls" :key="action">
              <FxButton
                v-if="actions.includes(action)"
                :disabled="actionsDisabled || resultBusy || resultDirty"
                :loading="pendingAction === action"
                @click="change(action)"
              >
                {{ label }}
              </FxButton>
            </template>
            <component v-for="item in buttons" :key="item.id" :is="item.view" :task="selected" />
          </div>
          <details v-if="visibleCounts.length">
            <summary>Участники и план работы</summary>
            <p v-for="field in visibleCounts" :key="field">{{ counts[field] }} · {{ detail[field] }}</p>
          </details>
          <small v-if="detail.attemptsSummary?.count">Попыток сдачи · {{ detail.attemptsSummary.count }}</small>
          <TaskResult
            :task="selected" :access-scope="accessScope" :actions="actions" :result-formats="detail.resultFormats"
            :revision="detailRevision" :history="history" :transition="transition" :disabled="actionsDisabled"
            @busy="resultBusy = $event" @dirty="resultDirty = $event"
            @refresh="refreshReview"
          />
          <details v-if="timer || actions.includes('timer_start')">
            <summary>Учёт времени</summary>
            <template v-if="timer">
              <p>Начало отсчёта {{ localDate(timer.started_at, true) }}</p>
              <FxButton
                v-if="actions.includes('timer_stop')"
                :disabled="actionsDisabled || resultBusy || resultDirty"
                :loading="pendingAction === 'timer_stop'"
                @click="change('timer_stop')"
              >
                Остановить таймер
              </FxButton>
            </template>
            <FxButton
              v-else-if="actions.includes('timer_start')"
              :disabled="actionsDisabled || resultBusy || resultDirty"
              :loading="pendingAction === 'timer_start'"
              @click="change('timer_start')"
            >
              Запустить таймер
            </FxButton>
          </details>
        </template>
        <FxSpin v-else-if="!detailError" />
        <FxAlert
          v-if="commandError"
          type="error"
          role="alert"
          :retry-label="retryCommand ? 'Повторить команду' : commandError.refreshRecommended ? 'Обновить карточку' : ''"
          :retrying="blocked"
          @retry="handleCommandAction"
        >
          {{ commandError.message }}
        </FxAlert>
        <FxAlert v-if="error" type="error" retry-label="Повторить" :retrying="isFetching" @retry="retryWorkspace()">
          {{ error }}
        </FxAlert>
      </div>
      <div v-if="can('messenger.channel.read') || can('messenger.chats.read')" class="stack chat" aria-label="Обсуждение задачи">
        <div class="row">
          <h3>Обсуждение</h3>
          <NuxtLink class="push" :to="'/messenger/tasks?chat=' + selected.id"
            >В мессенджер ↗</NuxtLink
          >
        </div>
        <Conversation v-if="show" kind="task" :id="selected.id" :key="selected.id" />
      </div>
    </div>
    <template v-else-if="workspaceErrorInfo">
      <FxEmptyState
        v-if="errorStatus === 403"
        variant="forbidden"
        title="Нет доступа к задаче"
        :description="workspaceErrorInfo.message"
        reset-label="Проверить снова"
        @reset="retryWorkspace()"
      />
      <FxEmptyState
        v-else-if="errorStatus === 404"
        title="Задача не найдена"
        :description="workspaceErrorInfo.message"
        reset-label="Проверить снова"
        @reset="retryWorkspace()"
      />
      <FxAlert
        v-else
        type="error"
        retry-label="Повторить"
        :retrying="isFetching"
        @retry="retryWorkspace()"
      >
        {{ workspaceErrorInfo.message }}
      </FxAlert>
    </template>
    <FxAlert v-else-if="state" type="warning">Задача недоступна</FxAlert>
    <FxSpin v-else />
  </FxSheet>
</template>

<style scoped lang="scss">
.late {
  color: var(--color-status-error);
}
.overdue-label {
  display: inline-block;
  margin-left: 6px;
  font-size: var(--text-xs);
  font-weight: 600;
}
.muted {
  color: var(--color-text-muted);
}
.origin-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
}
.meta-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--spacing-sm) var(--spacing-md);
}
.meta-grid p {
  margin: 2px 0 0;
}
.details {
  display: grid;
  grid-template-columns: 1fr 1.15fr;
  gap: 24px;
  overflow-wrap: anywhere;
}
.body {
  white-space: pre-wrap;
  max-height: 28vh;
  overflow: auto;
}
.chat {
  height: clamp(340px, 62vh, 640px);
}
.chat :deep(.conversation) {
  border-radius: 12px;
}
@media (max-width: 767px) {
  .details {
    grid-template-columns: minmax(0, 1fr);
  }
  .meta-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
