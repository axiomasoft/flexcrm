<script setup lang="ts">
import { ChannelList, ChatProvider } from '@axiomasoft/chatom/vue'
import { createChatomChat, createChatomClient, type Channel } from '@axiomasoft/chatom'
import Conversation from './Conversation.vue'
import { discussionOwner, useRecipientDirectory } from './chatomClient'
import FxButton from '~/components/ui/FxButton.vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { useListRoute } from '~/composables/useListRoute'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useQuery } from '@tanstack/vue-query'
import { useRoute, useRouter } from 'vue-router'
import { useMediaQuery } from '@vueuse/core'
import * as v from 'valibot'
import { WorkspaceSchema } from '~/core/contracts/workspace'
import { useWorkspace } from '~/composables/useWorkspace'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useShellStore } from '~/stores/shell.store'
import type { ConversationProps } from '~/core/contracts/extensions'

type Entry = Required<Pick<ConversationProps, 'kind' | 'id' | 'title'>>
const shell = useShellStore()
const panels = usePanelStackStore()
const route = useRoute()
const router = useRouter()
const mobile = useMediaQuery('(max-width:767px)')
const { api, scope, error } = useWorkspace(null)
const { search } = useListRoute()
const tasksOnly = computed(() => route.path.startsWith('/messenger/tasks'))
const subjects = useQuery({
  queryKey: computed(() => [...scope.value, 'discussion-subjects']),
  queryFn: async ({ signal }) => {
    const data = v.parse(WorkspaceSchema, await api('', undefined, signal))
    if (data.company !== scope.value[1]) throw new Error('Рабочий контекст изменился')
    const result: Entry[] = data.tasks.map(({ id, title }) => ({ kind: 'task', id, title }))
    if (data.permissions.some((permission) => ['messenger.chats.read', 'messenger.channel.read'].includes(permission))) {
      result.unshift({ id: data.company, kind: 'company', title: 'Общий чат' })
      result.push(...data.projects.map(({ id, title }): Entry => ({ id, title, kind: 'project' })))
    }
    return { entries: result, permissions: data.permissions, actor: data.actor }
  },
  retry: false,
  refetchOnWindowFocus: true,
})
const channels = useQuery({
  enabled: computed(() => !tasksOnly.value),
  queryKey: computed(() => [...scope.value, 'ordinary-channels']),
  queryFn: ({ signal }) => discussionOwner(signal).channels(),
  retry: false,
  refetchOnWindowFocus: true,
})
const entries = computed(() => subjects.isError.value ? [] :
  (subjects.data.value?.entries ?? []).filter((entry) => !tasksOnly.value || entry.kind === 'task'))
const matches = computed(() => entries.value.filter((entry) =>
  entry.title.toLocaleLowerCase().includes(search.value.trim().toLocaleLowerCase())))
const ordinary = computed((): Entry[] => channels.isError.value ? [] :
  (channels.data.value ?? []).map(({ id, title }) => ({ id, title: title ?? 'Беседа', kind: 'channel' })))
const directory = computed(() => {
  const list: Channel[] = (channels.data.value ?? [])
    .filter((entry) => (entry.title ?? 'Беседа').toLocaleLowerCase().includes(search.value.trim().toLocaleLowerCase()))
    .map(({ id, title, channel_kind, is_frozen, acl_version, last_message_at }) => ({
      id, title, name: title ?? 'Беседа', type: channel_kind ?? 'team_private', revision: acl_version, archived_at: null, locked_at: null,
      created_at: new Date(0).toISOString(), updated_at: new Date(0).toISOString(), frozen: is_frozen,
      member_count: 0, last_message_at, extra_data: null, settings: null,
    }))
  return createChatomChat({
    client: createChatomClient({
      baseUrl: '/api/v1/chatom',
      fetch: async () => new Response(JSON.stringify({ data: list, meta: { next_cursor: null, has_more: false, limit: 50 } }),
        { headers: { 'Content-Type': 'application/json' } }),
    }),
  })
})
const channelId = v.pipe(v.string(), v.uuid())
const selected = computed<Entry | null | undefined>(() => {
  const { kind, chat } = route.query
  if (kind !== undefined) {
    if (kind !== 'channel' || tasksOnly.value || !v.is(channelId, chat)) return null
    // The directory is paged. Conversation resolves this exact channel with the owner.
    return ordinary.value.find((entry) => entry.id === chat) ?? { kind: 'channel', id: chat, title: 'Чат' }
  }
  const all = [...entries.value, ...ordinary.value]
  return chat ? all.find((entry) => entry.id === chat) : mobile.value ? null : all[0]
})
const canCreate = computed(() => !tasksOnly.value && !subjects.isError.value &&
  subjects.data.value?.permissions.includes('messenger.channel.create'))
const creating = ref(false)
const creatingBusy = ref(false)
const creationError = ref('')
const createType = ref<'direct' | 'group_dm' | 'team_public' | 'team_private' | 'announcement'>('direct')
const createTitle = ref('')
const recipient = ref('')
const { names, loading: loadingPeople, error: directoryError } = useRecipientDirectory(
  () => creating.value && createType.value === 'direct' && !!canCreate.value,
)
const recipients = computed(() => [...names.value].filter(([id]) => id !== subjects.data.value?.actor))
const selectedRecipient = computed(() => recipients.value.some(([id]) => id === recipient.value))
let creationController: AbortController | undefined
let createTrigger: HTMLElement | undefined

function showCreate(event: MouseEvent) {
  createTrigger = event.currentTarget as HTMLElement
  createType.value = 'direct'
  createTitle.value = ''
  recipient.value = ''
  creationError.value = ''
  creating.value = true
}

function closeCreate() {
  creationController?.abort()
  creationController = undefined
  creatingBusy.value = false
  creating.value = false
  recipient.value = ''
}

watch([scope, tasksOnly], closeCreate, { flush: 'sync' })
watch(createType, () => { recipient.value = '' })
onBeforeUnmount(closeCreate)

async function createChannel() {
  if (!canCreate.value || creatingBusy.value) return
  const title = createTitle.value.trim()
  if (createType.value === 'direct' ? !selectedRecipient.value : !title) return
  const controller = new AbortController()
  creationController = controller
  creatingBusy.value = true
  creationError.value = ''
  try {
    const owner = discussionOwner(controller.signal)
    const id = await owner.createChannel(createType.value === 'direct'
      ? { type: 'direct', recipientId: recipient.value }
      : { type: createType.value, title })
    owner.assertCurrent()
    closeCreate()
    open(id, 'channel')
    void channels.refetch()
  } catch {
    if (!controller.signal.aborted) creationError.value = 'Не удалось создать чат'
  } finally {
    if (creationController === controller) creatingBusy.value = false
  }
}

const hideList = computed(() => mobile.value && !!selected.value)
const labels = { company: 'Компания', project: 'Проект', task: 'Задача', channel: 'Чат' }
const icons = { company: 'users', project: 'folder', task: 'check-square', channel: 'messages' }

function open(id: string, kind?: 'channel') {
  void router.push({ path: route.path, query: { ...route.query, kind, chat: id, message: undefined } })
}

function openPanel(entry: Entry, event: MouseEvent) {
  if (entry.kind === 'task' || entry.kind === 'project') {
    void panels.open({ kind: entry.kind, id: entry.id }, event.currentTarget as HTMLElement)
  }
}
</script>

<template>
  <ShellSectionRail
    class="fx-work messenger"
    :tabs="shell.activeWorkspaceRail?.tabs ?? []"
    :active-tab-id="tasksOnly ? 'tasks' : 'chats'"
    :show-secondary-list="!hideList"
    :class="{ browsing: !hideList }"
    @select-tab="router.push($event.route)"
  >
    <template #list>
      <div class="stack pad">
        <div class="row">
          <h2 class="wide">{{ tasksOnly ? 'Задачи' : 'Мессенджер' }}</h2>
          <FxButton v-if="canCreate" circle aria-label="Создать чат" @click="showCreate">+</FxButton>
        </div>
        <FxSearchInput
          v-model="search"
          label="Поиск бесед"
          :placeholder="tasksOnly ? 'Найти задачу' : 'Найти чат'"
        />
      </div>
      <div class="scroll threads">
        <FxButton
          text
          v-for="t in matches"
          :key="t.id"
          class="thread"
          :class="{ chosen: selected?.id === t.id }"
          @click="open(t.id)"
        >
          <span class="round" :class="t.kind"><FxIcon :name="icons[t.kind]" :size="21" /></span>
          <span class="info"
            ><strong class="clip">{{ t.title }}</strong>
            <small class="line">{{ labels[t.kind] }}</small>
          </span>
        </FxButton>
        <ChatProvider v-if="!tasksOnly && ordinary.length" :chat="directory">
          <ChannelList :active-channel-id="selected?.id" @select="open($event.id, 'channel')">
            <template #empty />
          </ChannelList>
        </ChatProvider>
        <FxAlert v-if="error || subjects.error.value" type="error">
          {{ error || subjects.error.value?.message }}
        </FxAlert>
        <div v-else-if="!matches.length && !ordinary.length" class="empty">
          <span>{{
            subjects.isPending.value
              ? 'Загрузка…'
              : search
                ? 'Ничего не найдено'
                : 'Нет доступных бесед'
          }}</span>
          <NuxtLink v-if="tasksOnly" to="/work/tasks">Открыть задачи</NuxtLink>
        </div>
      </div>
    </template>
    <template v-if="selected">
      <header class="row pad">
        <FxButton
          v-if="mobile"
          quaternary
          circle
          aria-label="К списку"
          @click="router.push({ query: { ...route.query, kind: undefined, chat: undefined, message: undefined } })"
        >
          <FxIcon name="back" />
        </FxButton>
        <div class="wide clip">
          <h2 class="clip">{{ selected.title }}</h2>
          <small>{{
            selected.kind === 'company' ? 'Все сотрудники компании' : labels[selected.kind]
          }}</small>
        </div>
        <FxButton
          v-if="selected.kind === 'task' || selected.kind === 'project'"
          text
          type="primary"
          :data-panel-trigger="selected.kind + ':' + selected.id"
          @click="openPanel(selected, $event)"
        >
          Открыть <FxIcon name="open" :size="16" />
        </FxButton>
      </header>
      <Conversation
        v-if="!panels.stack.length"
        :key="selected.kind + ':' + selected.id"
        :id="selected.id"
        :kind="selected.kind"
        :title="selected.title"
      />
    </template>
    <div v-else class="empty wide">
      <FxIcon name="messages" :size="44" />
      <h2>{{ route.query.kind !== undefined || route.query.chat ? 'Беседа недоступна' : 'Выберите беседу' }}</h2>
    </div>
    <FxSheet :show="creating" title="Создать чат" :busy="creatingBusy" @close="closeCreate" @after-leave="createTrigger?.focus()">
      <form class="stack" @submit.prevent="createChannel">
        <FxAlert v-if="creationError" type="error" role="alert">{{ creationError }}</FxAlert>
        <label>Тип чата
          <select v-model="createType" :disabled="creatingBusy">
            <option value="direct">Личный диалог</option>
            <option value="group_dm">Групповой чат</option>
            <option value="team_public">Открытый чат</option>
            <option value="team_private">Закрытый чат</option>
            <option value="announcement">Канал объявлений</option>
          </select>
        </label>
        <template v-if="createType === 'direct'">
          <FxAlert v-if="directoryError" type="error" role="alert">{{ directoryError }}</FxAlert>
          <label>Собеседник
            <select v-model="recipient" required :disabled="creatingBusy || !recipients.length">
              <option value="" disabled>{{ loadingPeople ? 'Загрузка…' : recipients.length ? 'Выберите сотрудника' : 'Нет доступных сотрудников' }}</option>
              <option v-for="[id, name] in recipients" :key="id" :value="id">{{ name }}</option>
            </select>
          </label>
        </template>
        <label v-else>Название
          <input v-model="createTitle" maxlength="255" required :disabled="creatingBusy">
        </label>
        <FxButton attr-type="submit" type="primary" :disabled="creatingBusy || (createType === 'direct' ? !selectedRecipient : !createTitle.trim())">
          {{ createType === 'direct' ? 'Открыть диалог' : 'Создать чат' }}
        </FxButton>
      </form>
    </FxSheet>
  </ShellSectionRail>
</template>
<style scoped lang="scss">
select, input {
  display: block;
  width: 100%;
  padding: 8px;
  border: 1px solid var(--color-border);
  color: inherit;
  background: var(--color-surface);
  border-radius: 6px;
}
.threads {
  padding: 0 9px 10px;
  @include fx-scrollbar;
}
.thread {
  justify-content: flex-start;
  border: 0;
  background: none;
  color: inherit;
  width: 100%;
  text-align: left;
  display: flex;
  align-items: center;
  gap: 11px;
  padding: 12px;
  cursor: pointer;
  border-radius: 12px;
  font: inherit;
}
.thread .round {
  border-radius: 50%;
  width: 43px;
  height: 43px;
}
.task {
  background: color-mix(in srgb, var(--color-status-success) 14%, transparent);
  color: var(--color-status-success);
}
.project {
  background: color-mix(in srgb, var(--color-status-warning) 14%, transparent);
  color: var(--color-status-warning);
}
.thread:hover {
  background: var(--color-shell-sidebar-hover);
}
.thread.chosen {
  background: var(--color-shell-sidebar-active);
}
.info {
  flex: 1;
  display: grid;
  min-width: 0;
  gap: 3px;
}
.line {
  font-size: 11px;
}
header {
  border-bottom: 1px solid var(--color-border);
}
@media (max-width: 767px) {
  .browsing :deep(.fx-rail-shell__list) {
    display: flex;
    flex: 1;
    width: auto;
    min-width: 0;
  }
  .browsing :deep(.fx-rail-shell__content) {
    display: none;
  }
}
</style>
