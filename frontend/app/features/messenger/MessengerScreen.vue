<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useQuery } from '@tanstack/vue-query'
import { useRoute, useRouter } from 'vue-router'
import { useMediaQuery } from '@vueuse/core'
import * as v from 'valibot'
import Conversation from './Conversation.vue'
import { discussionOwner, useRecipientDirectory } from './chatomClient'
import {
  MESSENGER_CATEGORY_OPTIONS,
  MESSENGER_KIND_ICONS,
  MESSENGER_KIND_LABELS,
  countUnreadConversations,
  describeMessengerError,
  filterMessengerItems,
  formatConversationSubtitle,
  formatConversationTime,
  isAccessDeniedError,
  sumUnreadMessages,
  type MessengerCategory,
  type MessengerEntryKind,
  type MessengerListItem,
} from './messengerList'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxCounterBadge from '~/components/ui/FxCounterBadge.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxSearchInput from '~/components/ui/FxSearchInput.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import ShellSectionRail from '~/components/layout/ShellSectionRail.vue'
import { useListRoute } from '~/composables/useListRoute'
import { useWorkspace } from '~/composables/useWorkspace'
import { WorkspaceSchema } from '~/core/contracts/workspace'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useShellStore } from '~/stores/shell.store'

type Entry = { kind: MessengerEntryKind; id: string; title: string }

const shell = useShellStore()
const panels = usePanelStackStore()
const route = useRoute()
const router = useRouter()
const mobile = useMediaQuery('(max-width:767px)')
const { api, scope, error } = useWorkspace(null)
const { search } = useListRoute()
const tasksOnly = computed(() => route.path.startsWith('/messenger/tasks'))

const category = ref<MessengerCategory>('all')
const unreadOnly = ref(false)
const localReadAt = ref<Record<string, number>>({})
const deniedKeys = ref<string[]>([])
const threadsEl = ref<HTMLElement | null>(null)
const savedListScrollTop = ref(0)

const subjects = useQuery({
  queryKey: computed(() => [...scope.value, 'discussion-subjects']),
  queryFn: async ({ signal }) => {
    const expectedCompany = scope.value[1]
    const data = v.parse(WorkspaceSchema, await api('', undefined, signal))
    if (data.company !== expectedCompany) throw new Error('Рабочий контекст изменился')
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

const deniedKeySet = computed(() => new Set(deniedKeys.value))

const subjectsDenied = computed(() => subjects.isError.value && isAccessDeniedError(subjects.error.value))
const channelsDenied = computed(() => !tasksOnly.value && channels.isError.value && isAccessDeniedError(channels.error.value))

const subjectsErrorMessage = computed(() =>
  error.value || (subjects.error.value ? describeMessengerError(subjects.error.value, 'subjects') : ''),
)
const channelsErrorMessage = computed(() =>
  !tasksOnly.value && channels.error.value ? describeMessengerError(channels.error.value, 'channels') : '',
)

const subjectsRetryable = computed(() => subjects.isError.value && !subjectsDenied.value && !error.value)
const channelsRetryable = computed(() => !tasksOnly.value && channels.isError.value && !channelsDenied.value)

const subjectItems = computed((): MessengerListItem[] => {
  if (subjects.isError.value) return []
  return (subjects.data.value?.entries ?? [])
    .filter((entry) => (!tasksOnly.value || entry.kind === 'task') && !deniedKeySet.value.has(`${entry.kind}:${entry.id}`))
    .map((entry): MessengerListItem => ({
      id: entry.id,
      kind: entry.kind,
      title: entry.title,
      unreadCount: 0,
    }))
})

const channelItems = computed((): MessengerListItem[] => {
  if (tasksOnly.value || channels.isError.value) return []
  return (channels.data.value ?? [])
    .filter((entry) => !deniedKeySet.value.has(`channel:${entry.id}`))
    .map((entry): MessengerListItem => {
      const readAtSeq = localReadAt.value[entry.id]
      const serverSeq = entry.last_message_seq ?? 0
      const unreadCount = readAtSeq !== undefined && serverSeq <= readAtSeq ? 0 : (entry.unread_count ?? 0)
      return {
        id: entry.id,
        kind: 'channel',
        title: entry.title?.trim() || 'Беседа',
        channelKind: entry.channel_kind,
        lastMessageAt: entry.last_message_at,
        isFrozen: entry.is_frozen,
        unreadCount,
      }
    })
})

const allItems = computed((): MessengerListItem[] => [...subjectItems.value, ...channelItems.value])
const totalUnread = computed(() => sumUnreadMessages(allItems.value))
const unreadConversations = computed(() => countUnreadConversations(allItems.value))
const filteredItems = computed(() =>
  filterMessengerItems(allItems.value, {
    search: search.value,
    category: category.value,
    unreadOnly: unreadOnly.value,
    tasksOnly: tasksOnly.value,
  }),
)

const isListLoading = computed(
  () => subjects.isPending.value || (!tasksOnly.value && channels.isPending.value),
)

const emptyState = computed(() => {
  if (isListLoading.value) return { kind: 'loading' as const, text: 'Загрузка…' }
  if (search.value.trim()) return { kind: 'search' as const, text: 'Ничего не найдено' }
  if (unreadOnly.value) return { kind: 'unread' as const, text: 'Нет непрочитанных бесед' }
  if (!tasksOnly.value && category.value !== 'all') {
    return { kind: 'category' as const, text: 'В этой категории нет бесед' }
  }
  return { kind: 'empty' as const, text: 'Нет доступных бесед' }
})

const channelId = v.pipe(v.string(), v.uuid())
const selected = computed<Entry | null | undefined>(() => {
  const { kind, chat } = route.query
  if (kind !== undefined) {
    if (kind !== 'channel' || tasksOnly.value || !v.is(channelId, chat)) return null
    if (channels.isError.value || deniedKeySet.value.has(`channel:${chat}`)) return null
    // The directory is paged. Conversation resolves this exact channel with the owner.
    const existing = channelItems.value.find((entry) => entry.id === chat)
    return existing ? { kind: 'channel', id: existing.id, title: existing.title } : { kind: 'channel', id: chat, title: 'Чат' }
  }
  if (typeof chat === 'string' && chat) {
    const found = allItems.value.find((entry) => entry.id === chat)
    return found ? { kind: found.kind, id: found.id, title: found.title } : null
  }
  if (mobile.value) return null
  const first = filteredItems.value[0] ?? allItems.value[0]
  return first ? { kind: first.kind, id: first.id, title: first.title } : undefined
})

const selectedDenied = computed(() => {
  const { kind, chat } = route.query
  if (kind === 'channel') {
    return typeof chat === 'string' && (channelsDenied.value || deniedKeySet.value.has(`channel:${chat}`))
  }
  if (typeof chat === 'string' && chat) {
    if (subjectsDenied.value && !channelItems.value.some((entry) => entry.id === chat)) return true
    return ['company', 'project', 'task'].some((entryKind) => deniedKeySet.value.has(`${entryKind}:${chat}`))
  }
  return false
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

function resetScopeState() {
  closeCreate()
  category.value = 'all'
  unreadOnly.value = false
  localReadAt.value = {}
  deniedKeys.value = []
  savedListScrollTop.value = 0
}

watch(scope, resetScopeState, { flush: 'sync' })
watch(tasksOnly, () => {
  closeCreate()
  category.value = 'all'
}, { flush: 'sync' })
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
    open({ id, kind: 'channel' })
    void channels.refetch()
  } catch {
    if (!controller.signal.aborted) creationError.value = 'Не удалось создать чат'
  } finally {
    if (creationController === controller) creatingBusy.value = false
  }
}

watch(() => channels.data.value, (rows) => {
  if (!rows || !Object.keys(localReadAt.value).length) return
  const next: Record<string, number> = {}
  for (const [id, readSeq] of Object.entries(localReadAt.value)) {
    const row = rows.find((entry) => entry.id === id)
    if (row && (row.unread_count ?? 0) > 0 && (row.last_message_seq ?? 0) <= readSeq) {
      next[id] = readSeq
    }
  }
  localReadAt.value = next
})

function handleConversationRead(payload: { kind: MessengerEntryKind; id: string }) {
  if (payload.kind !== 'channel') return
  const match = channels.data.value?.find((entry) => entry.id === payload.id)
  if (match) {
    localReadAt.value = {
      ...localReadAt.value,
      [payload.id]: match.last_message_seq ?? 0,
    }
  }
  void channels.refetch()
}

function handleAccessDenied(payload: { kind: MessengerEntryKind; id: string }) {
  const key = `${payload.kind}:${payload.id}`
  if (!deniedKeySet.value.has(key)) {
    deniedKeys.value = [...deniedKeys.value, key]
  }
  if (payload.kind === 'channel') {
    void channels.refetch()
  } else {
    void subjects.refetch()
  }
}

const hideList = computed(() => mobile.value && !!selected.value)

watch(hideList, async (hidden, wasHidden) => {
  if (wasHidden && !hidden) {
    await nextTick()
    if (threadsEl.value) threadsEl.value.scrollTop = savedListScrollTop.value
  }
})

function open(entry: { id: string; kind?: MessengerEntryKind }) {
  if (mobile.value && threadsEl.value) {
    savedListScrollTop.value = threadsEl.value.scrollTop
  }
  const kind = entry.kind === 'channel' ? 'channel' : undefined
  void router.push({ path: route.path, query: { ...route.query, kind, chat: entry.id, message: undefined } })
}

function backToList() {
  void router.push({
    path: route.path,
    query: { ...route.query, kind: undefined, chat: undefined, message: undefined },
  })
}

function resetFilters() {
  category.value = 'all'
  unreadOnly.value = false
  search.value = ''
}

function openPanel(entry: Entry, event: MouseEvent) {
  if (entry.kind === 'task' || entry.kind === 'project') {
    void panels.open({ kind: entry.kind, id: entry.id }, event.currentTarget as HTMLElement)
  }
}

function retrySubjects() {
  if (subjectsRetryable.value) void subjects.refetch()
}

function retryChannels() {
  if (channelsRetryable.value) void channels.refetch()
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
          <h2 class="wide list-heading">
            <span>{{ tasksOnly ? 'Задачи' : 'Мессенджер' }}</span>
            <FxCounterBadge v-if="totalUnread > 0" :count="totalUnread" />
          </h2>
          <FxButton v-if="canCreate" circle aria-label="Создать чат" @click="showCreate">+</FxButton>
        </div>
        <FxSearchInput
          v-model="search"
          label="Поиск бесед"
          :placeholder="tasksOnly ? 'Найти задачу' : 'Найти чат'"
        />
        <div v-if="!tasksOnly || unreadConversations > 0 || unreadOnly" class="filters" role="group" aria-label="Фильтры бесед">
          <template v-if="!tasksOnly">
            <button
              v-for="option in MESSENGER_CATEGORY_OPTIONS"
              :key="option.id"
              type="button"
              class="filter-chip"
              :class="{ active: category === option.id }"
              :aria-pressed="category === option.id"
              @click="category = option.id"
            >
              {{ option.label }}
            </button>
          </template>
          <button
            type="button"
            class="filter-chip unread-chip"
            :class="{ active: unreadOnly }"
            :aria-pressed="unreadOnly"
            data-filter="unread"
            @click="unreadOnly = !unreadOnly"
          >
            Непрочитанные
            <FxCounterBadge v-if="unreadConversations > 0" :count="unreadConversations" />
          </button>
        </div>
      </div>
      <div ref="threadsEl" class="scroll threads">
        <div v-if="subjectsErrorMessage" class="state-alert" data-error-source="subjects">
          <FxAlert type="error" role="alert">{{ subjectsErrorMessage }}</FxAlert>
          <FxButton v-if="subjectsRetryable" size="small" @click="retrySubjects">Повторить</FxButton>
        </div>
        <div v-if="channelsErrorMessage" class="state-alert" data-error-source="channels">
          <FxAlert type="error" role="alert">{{ channelsErrorMessage }}</FxAlert>
          <FxButton v-if="channelsRetryable" size="small" @click="retryChannels">Повторить</FxButton>
        </div>
        <FxButton
          v-for="item in filteredItems"
          :key="item.kind + ':' + item.id"
          text
          class="thread"
          :class="{ chosen: selected?.id === item.id && selected?.kind === item.kind, unread: item.unreadCount > 0 }"
          :data-chat-id="item.id"
          :data-chat-kind="item.kind"
          :aria-current="selected?.id === item.id && selected?.kind === item.kind ? 'true' : undefined"
          @click="open(item)"
        >
          <span class="round" :class="item.kind"><FxIcon :name="MESSENGER_KIND_ICONS[item.kind]" :size="21" /></span>
          <span class="info">
            <span class="title-row">
              <strong class="clip">{{ item.title }}</strong>
              <time v-if="formatConversationTime(item.lastMessageAt)" class="stamp" :datetime="item.lastMessageAt ?? undefined">
                {{ formatConversationTime(item.lastMessageAt) }}
              </time>
            </span>
            <span class="meta-row">
              <small class="line clip">{{ formatConversationSubtitle(item) }}</small>
              <FxCounterBadge v-if="item.unreadCount > 0" :count="item.unreadCount" />
            </span>
          </span>
        </FxButton>
        <div v-if="!filteredItems.length && !subjectsErrorMessage && !channelsErrorMessage" class="empty" data-empty-state>
          <span>{{ emptyState.text }}</span>
          <FxButton v-if="emptyState.kind === 'search'" size="small" text @click="search = ''">
            Сбросить поиск
          </FxButton>
          <FxButton v-else-if="emptyState.kind === 'unread' || emptyState.kind === 'category'" size="small" text @click="resetFilters">
            Показать все
          </FxButton>
          <NuxtLink v-if="tasksOnly && emptyState.kind === 'empty'" to="/work/tasks">Открыть задачи</NuxtLink>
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
          @click="backToList"
        >
          <FxIcon name="back" />
        </FxButton>
        <div class="wide clip">
          <h2 class="clip">{{ selected.title }}</h2>
          <small>{{
            selected.kind === 'company' ? 'Все сотрудники компании' : MESSENGER_KIND_LABELS[selected.kind]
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
        @read="handleConversationRead"
        @access-denied="handleAccessDenied"
      />
    </template>
    <div v-else class="empty wide" data-unavailable-pane>
      <FxIcon name="messages" :size="44" />
      <h2>{{ selectedDenied ? 'Доступ к беседе запрещён' : route.query.kind !== undefined || route.query.chat ? 'Беседа недоступна' : 'Выберите беседу' }}</h2>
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
.list-heading {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}
.filters {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.filter-chip {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  border: 1px solid var(--color-border);
  background: transparent;
  color: var(--color-text-muted);
  border-radius: var(--radius-full);
  padding: 3px 10px;
  font-size: 12px;
  line-height: 1.4;
  cursor: pointer;
}
.filter-chip:hover {
  background: var(--color-shell-sidebar-hover);
  color: var(--color-text);
}
.filter-chip.active {
  background: var(--color-shell-sidebar-active);
  border-color: var(--color-action-primary);
  color: var(--color-text);
}
.state-alert {
  display: grid;
  gap: 6px;
  padding: 6px 3px 10px;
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
  padding: 10px 12px;
  cursor: pointer;
  border-radius: 12px;
  font: inherit;
}
.thread .round {
  border-radius: 50%;
  width: 40px;
  height: 40px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.task {
  background: color-mix(in srgb, var(--color-status-success) 14%, transparent);
  color: var(--color-status-success);
}
.project {
  background: color-mix(in srgb, var(--color-status-warning) 14%, transparent);
  color: var(--color-status-warning);
}
.company,
.channel {
  background: color-mix(in srgb, var(--color-action-primary) 12%, transparent);
  color: var(--color-action-primary);
}
.thread:hover {
  background: var(--color-shell-sidebar-hover);
}
.thread.chosen {
  background: var(--color-shell-sidebar-active);
}
.thread.unread strong {
  font-weight: 700;
}
.info {
  flex: 1;
  display: grid;
  min-width: 0;
  gap: 3px;
}
.title-row,
.meta-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  min-width: 0;
}
.stamp {
  font-size: 11px;
  color: var(--color-text-muted);
  white-space: nowrap;
  flex-shrink: 0;
}
.line {
  font-size: 11px;
  color: var(--color-text-muted);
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
