<script setup lang="ts">
import { computed, onScopeDispose, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { getApiClient } from '~/core/api/clientSingleton'
import { type CellResult, unavailable } from '~/core/api/cellTransport'
import { useSessionStore } from '~/stores/session.store'
import { useIntervalFn } from '@vueuse/core'
import { FxSpin, FxTag } from '~/components/ui/controls'
import { useWorkspace } from '~/composables/useWorkspace'
import { useWorkspaceExtensions } from '~/composables/useWorkspaceExtensions'
import type { PanelProps } from '~/core/contracts/panel'
import TaskResult from './TaskResult.vue'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { overdue, statuses, statusTone } from './taskList'

const props = defineProps<PanelProps>()
const emit = defineEmits<{ close: []; afterLeave: [] }>()
const { Conversation, taskExtensions } = useWorkspaceExtensions()
const { state, run, error, busy, can, name, project, refresh } = useWorkspace(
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
let sourceRequest: AbortController | undefined

async function readOrigin(navigate = false) {
  sourceRequest?.abort()
  const id = selected.value?.id
  origin.value = 'loading'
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
    if (!controller.signal.aborted && !context.signal.aborted) origin.value = 'unavailable'
  }
}
watch([() => props.show, () => selected.value?.id, () => session.queryScope],
  () => { void readOrigin() }, { immediate: true, flush: 'sync' })
onScopeDispose(() => sourceRequest?.abort())

const now = ref(Date.now())
useIntervalFn(() => { now.value = Date.now() }, 30000)

type Detail = CellResult<'tasks.task.get'>['data']
const detail = shallowRef<Detail>()
const accessScope = computed(() => JSON.stringify([session.queryScope, state.value?.permissions]))
const resultBusy = ref(false)
const resultDirty = ref(false)
const blocked = computed(() => busy.value || resultBusy.value)
const failed = ref(false)
const actions = computed(() => detail.value?.actions ?? [])
const controls = { start: 'Начать работу', pause: 'Отложить', resume: 'Продолжить' } as const
const counts = {
  checklistCount: 'Пункты чек-листа', coassigneeCount: 'Соисполнители',
  watcherCount: 'Наблюдатели', dependencyCount: 'Зависимости',
} as const
const visibleCounts = computed(() => {
  const data = detail.value
  return (Object.keys(counts) as (keyof typeof counts)[]).filter((key) => data?.[key] !== undefined)
})
const timer = computed(() => detail.value?.activeTimer)
let requests = new AbortController()

async function loadDetail() {
  const id = selected.value?.id
  if (!id || !props.show) return
  const { signal } = requests
  failed.value = false
  try {
    const call = getApiClient().call
    if (!call) throw unavailable()
    const { data } = await call('tasks.task.get', { id }, session.contextHeaders, signal)
    if (signal.aborted) return
    if (selected.value?.version !== data.version) {
      await refresh('task')
      if (signal.aborted) return
      if (selected.value?.version !== data.version) throw unavailable()
    }
    detail.value = data
  } catch {
    if (signal.aborted) return
    detail.value = undefined
    failed.value = true
  }
}

watch([() => props.show, () => selected.value?.id, () => selected.value?.version, accessScope], () => {
  requests.abort()
  requests = new AbortController()
  detail.value = undefined
  failed.value = resultDirty.value = resultBusy.value = false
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

const transition: InstanceType<typeof TaskResult>['$props']['transition'] = async ({ id, action, body, key }) => {
  const call = getApiClient().call
  if (!call || detail.value?.id !== id || !actions.value.includes(action)) throw unavailable()
  await call(`tasks.task.${action}`, { id, ...body },
    { ...session.contextHeaders, idempotencyKey: key }, requests.signal)
}

async function reload() {
  const { signal } = requests
  await refresh('task')
  if (!signal.aborted) await loadDetail()
}

function refreshReview() {
  detail.value = undefined
  resultDirty.value = false
  void run(reload)
}

function change(action: keyof typeof controls | 'timer_start' | 'timer_stop') {
  const task = detail.value
  if (!task || !task.actions.includes(action) || blocked.value || resultDirty.value) return
  void run(async () => {
    const call = getApiClient().call
    if (!call) throw unavailable()
    const context = { ...session.contextHeaders, idempotencyKey: crypto.randomUUID() }
    const { id, version } = task
    const { signal } = requests
    try {
      if (action === 'timer_start' || action === 'timer_stop') {
        if (action === 'timer_start' ? !!task.activeTimer : task.activeTimer?.task_id !== id) return
        await call(action === 'timer_start' ? 'tasks.timer.start' : 'tasks.timer.stop', { id }, context, signal)
      } else {
        await call(`tasks.task.${action}`, { id, version }, context, signal)
      }
    } finally {
      // Reconcile the current timer even if its acknowledgement was lost.
      if (!signal.aborted && !context.signal.aborted) await reload()
    }
  })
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
    <div v-if="selected" class="details">
      <div class="stack">
        <div class="row">
          <FxTag round :bordered="false" :type="statusTone(selected.status)">{{
            statuses[selected.status]
          }}</FxTag
          ><small>{{ ['', 'Низкий', 'Обычный', 'Высокий'][selected.priority] }} приоритет</small>
        </div>
        <h2>{{ selected.title }}</h2>
        <FxButton v-if="origin === 'available'" text :disabled="blocked || resultDirty" @click="readOrigin(true)">Исходное сообщение</FxButton>
        <small v-else-if="origin === 'discussion'">Сообщение в обсуждении</small>
        <small v-else-if="origin === 'unavailable'">Исходное сообщение недоступно</small>
        <details v-if="selected.description">
          <summary>Описание</summary>
          <p class="body">{{ selected.description }}</p>
        </details>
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
          <p :class="{ late: overdue(selected, +now) }">
            {{ localDate(selected.due_at, true) }}
          </p>
        </div>
        <div v-if="selected.project_id">
          <small>Проект</small>
          <p>
            <FxButton
              text
              type="primary"
              @click="panels.open({ kind: 'project', id: selected.project_id })"
            >
              {{ project(selected.project_id)?.title }}
            </FxButton>
          </p>
        </div>
        <component v-for="item in sections" :key="item.id" :is="item.view" :task="selected" />
        <FxAlert v-if="failed" type="warning" role="alert">
          Действия недоступны. <FxButton text @click="loadDetail()">Обновить</FxButton>
        </FxAlert>
        <template v-if="detail">
          <div class="row">
            <template v-for="(label, action) in controls" :key="action">
              <FxButton v-if="actions.includes(action)" :disabled="blocked || resultDirty" @click="change(action)">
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
            :history="history" :transition="transition" :disabled="busy"
            @busy="resultBusy = $event" @dirty="resultDirty = $event"
            @refresh="refreshReview"
          />
          <details v-if="timer || actions.includes('timer_start')">
            <summary>Учёт времени</summary>
            <template v-if="timer">
              <p>Начало отсчёта {{ localDate(timer.started_at, true) }}</p>
              <FxButton v-if="actions.includes('timer_stop')" :disabled="blocked || resultDirty" @click="change('timer_stop')">
                Остановить таймер
              </FxButton>
            </template>
            <FxButton v-else-if="actions.includes('timer_start')" :disabled="blocked || resultDirty" @click="change('timer_start')">
              Запустить таймер
            </FxButton>
          </details>
        </template>
        <FxSpin v-else-if="!failed" />
        <FxAlert type="error" v-if="error">{{ error }}</FxAlert>
      </div>
      <div v-if="can('messenger.channel.read') || can('messenger.chats.read')" class="stack chat">
        <div class="row">
          <h3>Обсуждение</h3>
          <NuxtLink class="push" :to="'/messenger/tasks?chat=' + selected.id"
            >В мессенджер ↗</NuxtLink
          >
        </div>
        <Conversation v-if="show" kind="task" :id="selected.id" :key="selected.id" />
      </div>
    </div>
    <FxAlert v-else-if="error || state" type="warning">{{ error || 'Задача недоступна' }}</FxAlert>
    <FxSpin v-else />
  </FxSheet>
</template>

<style scoped lang="scss">
.late {
  color: var(--color-status-error);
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
}
</style>
