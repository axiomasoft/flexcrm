<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useQuery } from '@tanstack/vue-query'
import { useRoute, useRouter } from 'vue-router'
import { useMediaQuery } from '@vueuse/core'
import * as v from 'valibot'
import Conversation from './Conversation.vue'
import { discussionOwner, useRecipientDirectory } from './chatomClient'
import {
  CHANNEL_TYPE_OPTIONS,
  describeChannelMutationError,
  filterDirectoryPeople,
  hasDuplicateChannelTitle,
  type CreateChannelType,
} from './messengerChannels'
import {
  CHANNEL_KIND_LABELS,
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
import type { DiscussionSubject } from '~/core/contracts/extensions'
import { WorkspaceSchema } from '~/core/contracts/workspace'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useShellStore } from '~/stores/shell.store'

type Entry = Pick<MessengerListItem, 'kind' | 'id' | 'title' | 'channelKind' | 'projectChannelId'>

const messengerWorkspace = v.object({
  ...WorkspaceSchema.entries,
  projects: v.array(v.object({
    ...WorkspaceSchema.entries.projects.item.entries,
    chat_space_id: v.nullish(v.pipe(v.string(), v.uuid())),
  })),
})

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
    const data = v.parse(messengerWorkspace, await api('', undefined, signal))
    if (data.company !== expectedCompany) throw new Error('Рабочий контекст изменился')
    const result: Entry[] = data.tasks.map(({ id, title }) => ({ kind: 'task', id, title }))
    if (data.permissions.some((permission) => ['messenger.chats.read', 'messenger.channel.read'].includes(permission))) {
      result.unshift({ id: data.company, kind: 'company', title: 'Общий чат' })
      result.push(...data.projects.map(({ id, title, chat_space_id }): Entry =>
        ({ id, title, kind: 'project', projectChannelId: chat_space_id ?? undefined })))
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

const availableChannels = computed(() => tasksOnly.value || channels.isError.value ? [] :
  (channels.data.value ?? []).filter(entry => !deniedKeySet.value.has(`channel:${entry.id}`)))
const visibleSubjects = computed(() => subjects.isError.value ? [] :
  (subjects.data.value?.entries ?? []).filter(entry => (!tasksOnly.value || entry.kind === 'task')
    && !deniedKeySet.value.has(`${entry.kind}:${entry.id}`)
    && (!entry.projectChannelId || (!channels.isError.value && !deniedKeySet.value.has('channel:' + entry.projectChannelId)))))

const badgeSubjects = computed((): DiscussionSubject[] => visibleSubjects.value
  .filter(entry => entry.kind === 'company' || entry.kind === 'task')
  .map(entry => ({ type: entry.kind === 'company' ? 'tenant_company' : entry.kind, id: entry.id })))
const badges = useQuery({
  enabled: computed(() => badgeSubjects.value.length > 0),
  queryKey: computed(() => [...scope.value, 'discussion-badges', badgeSubjects.value]),
  queryFn: ({ signal }) => discussionOwner(signal).discussionBadges(badgeSubjects.value),
  retry: false,
  refetchOnWindowFocus: true,
})

const projectChannels = computed(() => new Set(visibleSubjects.value.map(entry => entry.projectChannelId)))
const directoryItems = computed((): MessengerListItem[] => availableChannels.value
  .map((entry): MessengerListItem => {
    const readAtSeq = localReadAt.value[entry.id] ?? 0
    const unreadCount = readAtSeq > 0 && entry.last_message_seq > 0
      ? Math.min(entry.unread_count, Math.max(0, entry.last_message_seq - readAtSeq))
      : entry.unread_count
    return {
      id: entry.id,
      kind: 'channel',
      title: entry.title?.trim() || 'Беседа',
      channelKind: entry.channel_kind,
      lastMessageAt: entry.last_message_at,
      isFrozen: entry.is_frozen,
      unreadCount,
    }
  }))

const channelItems = computed(() => directoryItems.value.filter(item => !projectChannels.value.has(item.id)))
const subjectItems = computed((): MessengerListItem[] => {
  const directory = new Map(directoryItems.value.map(item => [item.id, item]))
  return visibleSubjects.value.map(entry => {
    const channel = entry.projectChannelId ? directory.get(entry.projectChannelId) : undefined
    const key = (entry.kind === 'company' ? 'tenant_company' : entry.kind) + ':' + entry.id
    return {
      ...entry,
      lastMessageAt: channel?.lastMessageAt,
      unreadCount: channel?.unreadCount ?? (badges.isError.value ? 0 : badges.data.value?.[key] ?? 0),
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
const automaticSelection = ref<string>()
watch([scope, tasksOnly, mobile, () => route.query.chat], () => { automaticSelection.value = undefined }, { flush: 'sync' })
watch([filteredItems, isListLoading], ([items, loading]) => {
  if (loading || mobile.value || route.query.chat) return
  if (allItems.value.some(item => item.kind + ':' + item.id === automaticSelection.value)) return
  const first = items[0] ?? allItems.value[0]
  automaticSelection.value = first ? first.kind + ':' + first.id : undefined
}, { immediate: true })

const selected = computed<Entry | null | undefined>(() => {
  const { kind, chat } = route.query
  if (kind !== undefined) {
    if (kind !== 'channel' || tasksOnly.value || !v.is(channelId, chat)) return null
    if (channels.isError.value || deniedKeySet.value.has(`channel:${chat}`)) return null
    const project = subjectItems.value.find(entry => entry.projectChannelId === chat)
    if (project) return project
    const existing = directoryItems.value.find((entry) => entry.id === chat)
    return existing
      ? { kind: 'channel', id: existing.id, title: existing.title, channelKind: existing.channelKind }
      : { kind: 'channel', id: chat, title: 'Чат' }
  }
  if (typeof chat === 'string' && chat) {
    const found = allItems.value.find((entry) => entry.id === chat)
    return found ?? null
  }
  if (mobile.value) return null
  if (isListLoading.value && !automaticSelection.value) return undefined
  return allItems.value.find(item => item.kind + ':' + item.id === automaticSelection.value)
    ?? filteredItems.value[0] ?? allItems.value[0]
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
const canManageInitialMembers = computed(() =>
  !!subjects.data.value?.permissions.includes('messenger.channel.membership'))
const creating = ref(false)
const creatingBusy = ref(false)
const creationError = ref('')
const createType = ref<CreateChannelType>('direct')
const createTitle = ref('')
const recipient = ref('')
const recipientSearch = ref('')
const memberSearch = ref('')
const selectedMemberIds = ref<string[]>([])
const initialHistoryVisible = ref(false)
const createdChannelId = ref<string | null>(null)
const failedMemberIds = ref<string[]>([])
const { names, loading: loadingPeople, error: directoryError } = useRecipientDirectory(
  () => creating.value && !!canCreate.value && (createType.value === 'direct' || canManageInitialMembers.value),
)
const actorIdSet = computed(() => new Set(subjects.data.value?.actor ? [subjects.data.value.actor] : []))
const recipients = computed(() =>
  filterDirectoryPeople(names.value, '', actorIdSet.value),
)
const filteredRecipients = computed(() =>
  filterDirectoryPeople(names.value, recipientSearch.value, actorIdSet.value, recipient.value),
)
const filteredMemberCandidates = computed(() =>
  filterDirectoryPeople(names.value, memberSearch.value, actorIdSet.value),
)
const selectedRecipient = computed(() => recipients.value.some(([id]) => id === recipient.value))
const createTypeOption = computed(() =>
  CHANNEL_TYPE_OPTIONS.find((option) => option.id === createType.value) ?? CHANNEL_TYPE_OPTIONS[0],
)
const duplicateTitleWarning = computed(() =>
  !createdChannelId.value && hasDuplicateChannelTitle(availableChannels.value, createType.value, createTitle.value),
)
const selectedCountLabel = computed(() => {
  if (createdChannelId.value) return `Не добавлено: ${failedMemberIds.value.length}`
  if (createType.value === 'direct') return `Выбрано: ${selectedRecipient.value ? 1 : 0}`
  if (!canManageInitialMembers.value) return ''
  return `Выбрано участников: ${selectedMemberIds.value.length}`
})
const canSubmitCreate = computed(() => {
  if (creatingBusy.value) return false
  if (createdChannelId.value) return failedMemberIds.value.length > 0
  return createType.value === 'direct' ? selectedRecipient.value : !!createTitle.value.trim()
})
const createSubmitLabel = computed(() => {
  if (createdChannelId.value) return `Повторить добавление (${failedMemberIds.value.length})`
  return createType.value === 'direct' ? 'Открыть диалог' : 'Создать чат'
})
let creationController: AbortController | undefined
let createTrigger: HTMLElement | undefined

function toggleInitialMember(id: string) {
  if (creatingBusy.value || createdChannelId.value) return
  if (selectedMemberIds.value.includes(id)) {
    selectedMemberIds.value = selectedMemberIds.value.filter((entry) => entry !== id)
  } else {
    selectedMemberIds.value = [...selectedMemberIds.value, id]
  }
}

function showCreate(event: MouseEvent) {
  createTrigger = event.currentTarget as HTMLElement
  createType.value = 'direct'
  createTitle.value = ''
  recipient.value = ''
  recipientSearch.value = ''
  memberSearch.value = ''
  selectedMemberIds.value = []
  initialHistoryVisible.value = false
  createdChannelId.value = null
  failedMemberIds.value = []
  creationError.value = ''
  creating.value = true
}

function closeCreate() {
  creationController?.abort()
  creationController = undefined
  creatingBusy.value = false
  creating.value = false
  recipient.value = ''
  recipientSearch.value = ''
  memberSearch.value = ''
  selectedMemberIds.value = []
  initialHistoryVisible.value = false
  createdChannelId.value = null
  failedMemberIds.value = []
}

function requestCloseCreate() {
  if (creatingBusy.value) return
  if (createdChannelId.value) {
    const id = createdChannelId.value
    closeCreate()
    open({ id, kind: 'channel' })
    void channels.refetch()
    return
  }
  closeCreate()
}

function openCreatedChannel() {
  if (creatingBusy.value || !createdChannelId.value) return
  const id = createdChannelId.value
  closeCreate()
  open({ id, kind: 'channel' })
  void channels.refetch()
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
watch(createType, () => {
  if (!createdChannelId.value) creationError.value = ''
})
onBeforeUnmount(closeCreate)

async function createChannel() {
  if (!canCreate.value || creatingBusy.value) return
  const title = createTitle.value.trim()
  const isRetryMembers = !!createdChannelId.value
  if (!isRetryMembers && (createType.value === 'direct' ? !selectedRecipient.value : !title)) return
  const controller = new AbortController()
  creationController = controller
  creatingBusy.value = true
  creationError.value = ''
  try {
    const owner = discussionOwner(controller.signal)
    let id = createdChannelId.value
    if (!id) {
      id = await owner.createChannel(createType.value === 'direct'
        ? { type: 'direct', recipientId: recipient.value }
        : { type: createType.value, title })
      owner.assertCurrent()
    }
    const membersToAdd = isRetryMembers
      ? [...failedMemberIds.value]
      : (createType.value !== 'direct' && canManageInitialMembers.value
          ? [...new Set(selectedMemberIds.value)].filter((memberId) => memberId !== owner.active)
          : [])
    if (membersToAdd.length) {
      const failed: string[] = []
      let lastMemberError: unknown = null
      for (const memberId of membersToAdd) {
        try {
          await owner.setChannelMember(id, memberId, 'participant', initialHistoryVisible.value)
        } catch (cause) {
          if (controller.signal.aborted) throw cause
          failed.push(memberId)
          lastMemberError = cause
        }
      }
      owner.assertCurrent()
      if (failed.length) {
        createdChannelId.value = id
        failedMemberIds.value = failed
        const memberError = describeChannelMutationError(lastMemberError, 'change_member').message
        creationError.value = `Чат создан, но не удалось добавить ${failed.length} уч.: ${memberError}`
        void channels.refetch()
        return
      }
    }
    closeCreate()
    open({ id, kind: 'channel' })
    void channels.refetch()
  } catch (cause) {
    if (!controller.signal.aborted) {
      creationError.value = describeChannelMutationError(cause, 'create').message
    }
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

function handleConversationRead(payload: { kind: MessengerEntryKind; id: string; position: number }) {
  if (payload.kind !== 'channel') {
    void badges.refetch()
    return
  }
  if (payload.position > (localReadAt.value[payload.id] ?? 0)) {
    localReadAt.value[payload.id] = payload.position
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

function open(entry: { id: string; kind?: MessengerEntryKind; projectChannelId?: string }) {
  if (mobile.value && threadsEl.value) {
    savedListScrollTop.value = threadsEl.value.scrollTop
  }
  const kind = entry.kind === 'channel' || entry.projectChannelId ? 'channel' : undefined
  void router.push({ path: route.path, query: { ...route.query, kind, chat: entry.projectChannelId ?? entry.id, message: undefined } })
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
            selected.kind === 'company'
              ? 'Все сотрудники компании'
              : selected.kind === 'channel' && selected.channelKind && CHANNEL_KIND_LABELS[selected.channelKind]
                ? CHANNEL_KIND_LABELS[selected.channelKind]
                : MESSENGER_KIND_LABELS[selected.kind]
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
        :id="selected.projectChannelId ?? selected.id"
        :kind="selected.projectChannelId ? 'channel' : selected.kind"
        :channel-kind="selected.projectChannelId ? 'project' : selected.channelKind ?? null"
        :title="selected.title"
        @read="handleConversationRead"
        @access-denied="handleAccessDenied"
      />
    </template>
    <div v-else class="empty wide" data-unavailable-pane>
      <FxIcon name="messages" :size="44" />
      <h2>{{ selectedDenied ? 'Доступ к беседе запрещён' : route.query.kind !== undefined || route.query.chat ? 'Беседа недоступна' : 'Выберите беседу' }}</h2>
    </div>
    <FxSheet
      :show="creating"
      title="Создать чат"
      :busy="creatingBusy"
      @close="requestCloseCreate"
      @after-leave="createTrigger?.focus()"
    >
      <form class="stack" @submit.prevent="createChannel">
        <FxAlert v-if="creationError" type="error" role="alert">{{ creationError }}</FxAlert>
        <label>Тип чата
          <select v-model="createType" :disabled="creatingBusy || !!createdChannelId">
            <option v-for="option in CHANNEL_TYPE_OPTIONS" :key="option.id" :value="option.id">
              {{ option.label }}
            </option>
          </select>
        </label>
        <div v-if="createTypeOption" class="create-type-summary" data-create-type-summary>
          <div><strong>Публикация:</strong> {{ createTypeOption.publishing }}</div>
          <div><strong>История:</strong> {{ createTypeOption.history }}</div>
          <small class="create-type-summary__hint">{{ createTypeOption.hint }}</small>
        </div>
        <template v-if="createType === 'direct'">
          <FxAlert v-if="directoryError" type="error" role="alert">{{ directoryError }}</FxAlert>
          <label>Поиск сотрудника
            <input
              v-model="recipientSearch"
              type="search"
              data-recipient-search
              placeholder="Введите имя сотрудника"
              :disabled="creatingBusy || loadingPeople"
            >
          </label>
          <label>Собеседник
            <select v-model="recipient" required :disabled="creatingBusy || !filteredRecipients.length">
              <option value="" disabled>
                {{ loadingPeople ? 'Загрузка…' : filteredRecipients.length ? 'Выберите сотрудника' : recipientSearch.trim() ? 'Сотрудники не найдены' : 'Нет доступных сотрудников' }}
              </option>
              <option v-for="[id, name] in filteredRecipients" :key="id" :value="id">{{ name }}</option>
            </select>
          </label>
          <div v-if="recipientSearch.trim() && !filteredRecipients.length" class="empty-filter">
            <span>По запросу «{{ recipientSearch.trim() }}» никого не найдено</span>
            <FxButton size="small" text @click="recipientSearch = ''">Сбросить</FxButton>
          </div>
        </template>
        <template v-else>
          <label>Название
            <input
              v-model="createTitle"
              maxlength="255"
              required
              placeholder="Например, Команда проекта"
              :disabled="creatingBusy || !!createdChannelId"
            >
          </label>
          <FxAlert v-if="duplicateTitleWarning" type="warning" role="status" data-duplicate-title-warning>
            Чат с таким названием уже есть в списке. Убедитесь, что не создаёте дубль.
          </FxAlert>
          <div v-if="canManageInitialMembers && !createdChannelId" class="stack initial-members" data-initial-members>
            <label>Участники (необязательно)
              <input
                v-model="memberSearch"
                type="search"
                data-initial-member-search
                placeholder="Найти сотрудника"
                :disabled="creatingBusy || loadingPeople"
              >
            </label>
            <FxAlert v-if="directoryError" type="error" role="alert">{{ directoryError }}</FxAlert>
            <p v-if="loadingPeople" class="hint-text" role="status">Загрузка списка сотрудников…</p>
            <ul v-else-if="filteredMemberCandidates.length" class="candidate-list">
              <li v-for="[id, name] in filteredMemberCandidates" :key="id">
                <label class="checkbox-row">
                  <input
                    type="checkbox"
                    :value="id"
                    :checked="selectedMemberIds.includes(id)"
                    :disabled="creatingBusy"
                    @change="toggleInitialMember(id)"
                  >
                  <span>{{ name }}</span>
                </label>
              </li>
            </ul>
            <p v-else class="hint-text">
              {{ memberSearch.trim() ? 'Сотрудники не найдены' : 'Нет доступных сотрудников' }}
            </p>
            <label v-if="selectedMemberIds.length" class="checkbox-row">
              <input v-model="initialHistoryVisible" type="checkbox" :disabled="creatingBusy">
              <span>Разрешить просмотр предыдущей истории</span>
            </label>
            <small class="hint-text">Вы станете владельцем чата.</small>
          </div>
        </template>
      </form>
      <template #footer>
        <div class="create-footer">
          <span v-if="selectedCountLabel" class="create-footer__count" data-selected-count>
            {{ selectedCountLabel }}
          </span>
          <div class="create-footer__actions">
            <FxButton v-if="createdChannelId" :disabled="creatingBusy" @click="openCreatedChannel">
              Открыть чат
            </FxButton>
            <FxButton v-else :disabled="creatingBusy" @click="requestCloseCreate">
              Отмена
            </FxButton>
            <FxButton
              type="primary"
              data-create-submit
              :loading="creatingBusy"
              :disabled="!canSubmitCreate"
              @click="createChannel"
            >
              {{ createSubmitLabel }}
            </FxButton>
          </div>
        </div>
      </template>
    </FxSheet>
  </ShellSectionRail>
</template>
<style scoped lang="scss">
select, input:not([type='checkbox']) {
  display: block;
  width: 100%;
  padding: 8px;
  border: 1px solid var(--color-border);
  color: inherit;
  background: var(--color-surface);
  border-radius: 6px;
  box-sizing: border-box;
}
.create-type-summary {
  display: grid;
  gap: 3px;
  padding: 8px 10px;
  border: 1px solid var(--color-border);
  border-radius: 6px;
  background: var(--color-bg-subtle);
  font-size: 12px;
}
.create-type-summary__hint,
.hint-text {
  color: var(--color-text-muted);
  font-size: 12px;
  margin: 0;
}
.initial-members {
  padding-top: 4px;
}
.candidate-list {
  list-style: none;
  margin: 0;
  padding: 0;
  max-height: 180px;
  overflow-y: auto;
  display: grid;
  gap: 6px;
}
.checkbox-row {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
}
.checkbox-row input {
  width: auto;
}
.empty-filter {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  font-size: 12px;
  color: var(--color-text-muted);
}
.create-footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  width: 100%;
}
.create-footer__count {
  font-size: 12px;
  color: var(--color-text-muted);
}
.create-footer__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-left: auto;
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
