<script setup lang="ts">
import { computed, onScopeDispose, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable } from '~/core/api/cellTransport'
import { useSessionStore } from '~/stores/session.store'
import { useIntervalFn } from '@vueuse/core'
import { FxSpin, FxTag, FxTextField } from '~/components/ui/controls'
import { useWorkspace } from '~/composables/useWorkspace'
import { useWorkspaceExtensions } from '~/composables/useWorkspaceExtensions'
import type { PanelProps } from '~/core/contracts/panel'
import type { Task } from '~/core/contracts/workspace'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { overdue, statuses, statusTone, taskActions } from './taskList'

const props = defineProps<PanelProps>()
const emit = defineEmits<{ close: []; afterLeave: [] }>()
const { Conversation, taskExtensions } = useWorkspaceExtensions()
const { api, state, run, error, busy, can, name, project, refresh } = useWorkspace(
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

const reason = ref('')
const rejecting = ref(false)
const now = ref(Date.now())
useIntervalFn(() => {
  now.value = Date.now()
}, 30000)
const actions = computed(() =>
  selected.value && state.value ? taskActions(selected.value, state.value.actor, can) : [],
)

onScopeDispose(
  panels.beforeClose(
    { kind: 'task', id: props.id },
    () =>
      !busy.value &&
      (!reason.value.trim() || window.confirm('Закрыть задачу без сохранения причины доработки?')),
  ),
)

function change(t: Task, action: string) {
  if (action === 'reject' && !rejecting.value) {
    rejecting.value = true
    return
  }
  void run(async () => {
    await api('transition', {
      id: t.id,
      version: t.version,
      action,
      reason: reason.value || null,
    })
    rejecting.value = false
    reason.value = ''
    await refresh('task')
  })
}
</script>

<template>
  <FxSheet
    :show="show"
    :width="980"
    :busy="busy"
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
        <FxButton v-if="origin === 'available'" text @click="readOrigin(true)">Исходное сообщение</FxButton>
        <small v-else-if="origin === 'discussion'">Сообщение в обсуждении</small>
        <small v-else-if="origin === 'unavailable'">Исходное сообщение недоступно</small>
        <p v-if="selected.description" class="body">{{ selected.description }}</p>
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
        <FxTextField
          v-if="rejecting"
          v-model:value="reason"
          type="textarea"
          placeholder="Что доработать?"
          :maxlength="2000"
          :autosize="{ minRows: 2, maxRows: 5 }"
        />
        <div class="row">
          <FxButton
            v-for="(action, i) in actions"
            :key="action.id"
            :type="i === 0 ? 'primary' : 'default'"
            :disabled="busy || (action.id === 'reject' && rejecting && !reason.trim())"
            @click="change(selected, action.id)"
            >{{ action.title }}</FxButton
          >
          <component v-for="item in buttons" :key="item.id" :is="item.view" :task="selected" />
        </div>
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
