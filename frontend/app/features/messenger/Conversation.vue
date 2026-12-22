<script setup lang="ts">
import type { ActorRef, Attachment, Message, SendMessageInput, StoredMessage } from '@axiomasoft/chatom'
import { computed, inject, nextTick, onScopeDispose, ref, shallowRef, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import ChannelDetails from './ChannelDetails.vue'
import { useRoute, useRouter } from 'vue-router'
import { useQueryClient } from '@tanstack/vue-query'
import FxChatomChannel from '~/components/ui/FxChatomChannel.vue'
import { workspaceExtensions, type DriveChoice, type ConversationProps, type DiscussionSubject } from '~/core/contracts/extensions'
import { useWorkspace } from '~/composables/useWorkspace'
import { useSessionStore } from '~/stores/session.store'
import * as v from 'valibot'
import { usePanelStackStore } from '~/stores/panelStack.store'
import {
  connectDiscussion,
  describeDiscussionError,
  DiscussionHttpError,
  discussionOwner,
  DiscussionResolutionUnavailable,
  isDefinitiveDiscussionRejection,
} from './chatomClient'

const props = withDefaults(defineProps<ConversationProps & { channelKind?: string | null }>(), {
  embedded: true,
  channelKind: null,
})
const emit = defineEmits<{
  read: [payload: { kind: ConversationProps['kind']; id: string; messageId: string; position: number }]
  accessDenied: [payload: { kind: ConversationProps['kind']; id: string; status: number | null }]
}>()
const enabled = import.meta.env.VITE_FLEXCRM_DISCUSSIONS !== 'off'
const extensions = inject(workspaceExtensions)
const session = useSessionStore()
const panels = usePanelStackStore()
const route = useRoute()
const router = useRouter()
const queryClient = useQueryClient()
const { name, state, scope } = useWorkspace({ view: 'people' })
const subject = computed<DiscussionSubject>(() => ({
  type: props.kind === 'company' ? 'tenant_company' : props.kind,
  id: props.id,
}))
const discussion = shallowRef<Awaited<ReturnType<typeof connectDiscussion>>>()
const pending = ref(true)
const error = ref('')
const retryable = ref(false)
const resolutionAttempt = ref(0)
const unconfirmed = shallowRef<SendMessageInput[]>([])
const recoveringIds = ref<string[]>([])
const unconfirmedErrors = ref<Record<string, { message: string; retryable: boolean }>>({})
const corrections = ref<Record<string, string>>({})
const lastRead = ref<string | null>(null)
let readPosition = 0
let reading = 0
const atAnchor = ref(false)
const jumping = ref(false)
const conversationEl = ref<HTMLElement>()
const details = ref(false)
const searchOpen = ref(false)
const query = ref('')
const searchRows = shallowRef<Message[]>([])
const searchCursor = ref<string | null>(null)
const busySearch = ref(false)
const loaded = shallowRef<readonly StoredMessage[]>([])
const files = computed(() => [...new Map(loaded.value.flatMap((message) => message.type === 'deleted' ? [] : message.attachments ?? [])
  .map((file) => [file.url, file])).values()])
const editor = shallowRef<{ kind: 'edit' | 'reply' | 'delete'; message: StoredMessage }>()
const editorError = ref('')
const draft = ref('')
const busyEditor = ref(false)
const replyAttempt = shallowRef<{ client_message_id: string; body: string; reply_to_id: string }>()
const reactionAttempts = new Map<string, { present: boolean; operationId: string }>()
const activeReactions = new Set<string>()
const capabilities = computed(() => new Set(discussion.value?.access.capabilities ?? []))

watch(discussion, (value, _, cleanup) => {
  atAnchor.value = false
  searchOpen.value = false
  searchRows.value = []
  searchCursor.value = null
  busySearch.value = false
  query.value = ''
  editor.value = undefined
  editorError.value = ''
  replyAttempt.value = undefined
  draft.value = ''
  busyEditor.value = false
  recoveringIds.value = []
  unconfirmedErrors.value = {}
  corrections.value = {}
  reactionAttempts.clear()
  activeReactions.clear()
  loaded.value = []
  if (!value) return
  const messages = value.chat.channel(value.channelId).messages
  loaded.value = messages.get()
  cleanup(messages.subscribe((rows) => { loaded.value = rows }))
})

async function jump(message: string, reason: 'restore' | 'search') {
  jumping.value = true
  try {
    await scrollToMessage(message, reason)
  } finally {
    jumping.value = false
  }
}

async function scrollToMessage(message: string, reason: 'restore' | 'search') {
  const value = discussion.value
  const current = router.currentRoute.value
  const { signal } = session.contextHeaders
  const active = () => atAnchor.value && !signal.aborted && discussion.value === value && router.currentRoute.value === current
  if (!value || !/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(message)) return
  atAnchor.value = true
  const handle = value.chat.channel(value.channelId)
  while (active() && !handle.messages.get().some((row) => row.id === message)) {
    if (!await handle.loadMore()) break
  }
  await nextTick()
  if (!active()) return
  const row = conversationEl.value?.querySelector<HTMLElement>(`[data-channel-id="${value.channelId}"] [data-message-id="${message}"]`)
  if (!row) {
    error.value = 'Сообщение недоступно'
    return
  }
  row.scrollIntoView({ block: 'center' })
  row.tabIndex = -1
  row.focus({ preventScroll: true })
  if (reason === 'search' && current.path.startsWith('/messenger') &&
      current.query.chat === props.id && current.query.message !== message) {
    restoredAnchor = message
    await router.replace({ query: { ...current.query, message }, hash: current.hash })
  }
}

function returnToLatest() {
  const list = conversationEl.value?.querySelector<HTMLElement>('.chatom-message-list')
  if (list) list.scrollTop = list.scrollHeight
  atAnchor.value = false
  if (route.query.chat === props.id && route.query.message) {
    void router.replace({ query: { ...route.query, message: undefined }, hash: route.hash })
  }
}

let restoredAnchor: string | null = null
watch(discussion, () => { restoredAnchor = null })
watch([loaded, () => route.query.message], ([rows, anchor]) => {
  if (!anchor) restoredAnchor = null
  if (route.query.chat === props.id && typeof anchor === 'string' && anchor !== restoredAnchor && rows.length) {
    restoredAnchor = anchor
    void jump(anchor, 'restore').catch(() => { error.value = 'Не удалось открыть сообщение' })
  }
}, { flush: 'post' })

async function searchHistory(more = false) {
  const value = discussion.value
  const text = query.value.trim()
  if (!value || !text || busySearch.value) return
  busySearch.value = true
  try {
    const result = await value.search(text, more ? searchCursor.value : null)
    if (discussion.value === value && query.value.trim() === text && searchOpen.value) {
      searchRows.value = more ? [...searchRows.value, ...result.messages] : result.messages
      searchCursor.value = result.cursor
    }
  } catch {
    if (discussion.value === value) error.value = 'Не удалось найти сообщения'
  } finally {
    if (discussion.value === value) busySearch.value = false
  }
}

function openEditor(kind: 'edit' | 'reply' | 'delete', message: StoredMessage) {
  editor.value = { kind, message }
  editorError.value = ''
  draft.value = kind === 'edit' ? message.body ?? '' : ''
  replyAttempt.value = undefined
}

function closeEditor() {
  if (busyEditor.value) return
  editor.value = undefined
  editorError.value = ''
  replyAttempt.value = undefined
}

async function submitEditor() {
  const value = discussion.value
  const command = editor.value
  const body = draft.value.trim()
  if (!value || !command || busyEditor.value || (command.kind !== 'delete' && !body)) return
  busyEditor.value = true
  editorError.value = ''
  error.value = ''
  try {
    if (command.kind === 'edit') await value.edit(command.message.id, command.message.revision, body)
    if (command.kind === 'delete') await value.remove(command.message.id, command.message.revision)
    if (command.kind === 'reply') {
      const input = replyAttempt.value ?? { body, reply_to_id: command.message.id, client_message_id: crypto.randomUUID() }
      replyAttempt.value = input
      await value.sendReply(input)
    }
    if (discussion.value === value) {
      editor.value = undefined
      editorError.value = ''
      replyAttempt.value = undefined
    }
  } catch (cause) {
    if (discussion.value !== value) return
    const info = describeDiscussionError(
      cause,
      command.kind === 'reply'
        ? 'Не удалось подтвердить ответ. Черновик сохранён.'
        : 'Изменение не сохранено. Проверьте актуальную версию сообщения.',
    )
    editorError.value = info.message
    if (command.kind === 'reply' && isDefinitiveDiscussionRejection(cause)) {
      replyAttempt.value = undefined
    }
  } finally {
    if (discussion.value === value) busyEditor.value = false
  }
}

async function toggleReaction(message: StoredMessage) {
  const value = discussion.value
  if (!value || activeReactions.has(message.id)) return
  const own = message.viewer_state?.own_reactions
  const attempt = reactionAttempts.get(message.id) ?? {
    present: !(Array.isArray(own) && own.includes('👍')), operationId: crypto.randomUUID(),
  }
  reactionAttempts.set(message.id, attempt)
  activeReactions.add(message.id)
  try {
    await value.setReaction(message.id, '👍', attempt.present, attempt.operationId)
    if (discussion.value === value) reactionAttempts.delete(message.id)
  } catch {
    if (discussion.value === value) error.value = 'Не удалось подтвердить реакцию'
  } finally {
    if (discussion.value === value) activeReactions.delete(message.id)
  }
}


// A new channel ACL epoch remounts ChannelDetails with fresh capabilities.
watch([subject, () => session.queryScope], () => { details.value = false }, { flush: 'sync' })
watch([subject, () => session.queryScope, resolutionAttempt], ([selected], _, cleanup) => {
  const controller = new AbortController()
  const workspace = scope.value
  const { signal } = session.contextHeaders
  let disposed = false
  cleanup(() => {
    disposed = true
    controller.abort()
  })
  discussion.value = undefined
  pending.value = true
  error.value = ''
  retryable.value = false
  unconfirmed.value = []
  lastRead.value = null
  readPosition = reading = 0
  if (!enabled) {
    pending.value = false
    error.value = 'Обсуждение недоступно'
    return
  }

  void connectDiscussion(selected, props.title, controller, (reason) => {
    // The discussion controller is already aborted when access is revoked.
    if (disposed || signal.aborted || scope.value !== workspace) return
    if (reason === 'changed') {
      resolutionAttempt.value += 1
      return
    }
    pending.value = false
    discussion.value = undefined
    unconfirmed.value = []
    retryable.value = false
    error.value = 'Доступ к обсуждению отозван'
    void queryClient.resetQueries({ queryKey: [...workspace, 'discussion-subjects'], exact: true })
    emit('accessDenied', { kind: props.kind, id: props.id, status: 403 })
  }).then(async (value) => {
    if (controller.signal.aborted) return
    lastRead.value = value.access.lastReadMessageId ?? null
    try {
      const pendingSends = await value.reconcile()
      if (!controller.signal.aborted) unconfirmed.value = pendingSends
    } catch {
      if (!controller.signal.aborted) error.value = 'Не удалось сверить отправленные сообщения'
    }
    if (controller.signal.aborted) return
    discussion.value = value
    value.chat.connect()
    pending.value = false
  }).catch((cause: unknown) => {
    if (controller.signal.aborted) return
    pending.value = false
    retryable.value = cause instanceof DiscussionResolutionUnavailable
    const status = cause instanceof DiscussionHttpError ? cause.status : null
    error.value = retryable.value
      ? 'Обсуждение временно недоступно'
      : status === 401 || status === 403
        ? 'Доступ к обсуждению запрещён'
        : discussion.value ? 'Не удалось сверить отправленные сообщения' : 'Обсуждение недоступно'
    if (status === 401 || status === 403) {
      emit('accessDenied', { kind: props.kind, id: props.id, status })
    }
  })
}, { immediate: true, flush: 'sync' })

function retryResolution() {
  if (retryable.value && !pending.value) resolutionAttempt.value += 1
}

function author(id: string, actor: ActorRef) {
  return actor.type === 'system' ? 'FlexCRM' : name(id)
}

const people = computed(() => new Map(state.value?.users.map((user) => [user.id, user.name])))
const mentions = {
  actorFor: (handle: string) => people.value.has(handle) ? { type: 'user', id: handle } : undefined,
  nameFor: (handle: string) => people.value.get(handle),
}

function unconfirmedKey(input: SendMessageInput, index: number) {
  return input.client_message_id ?? String(index)
}

async function recover(index: number) {
  const value = discussion.value
  const original = unconfirmed.value[index]
  if (!value || !original || value.access.mode !== 'write') return
  const key = unconfirmedKey(original, index)
  if (recoveringIds.value.includes(key)) return
  const correcting = unconfirmedErrors.value[key]?.retryable === false
  const body = corrections.value[key]?.trim() ?? ''
  if (correcting && !body) return
  recoveringIds.value = [...recoveringIds.value, key]
  error.value = ''
  let input = original
  try {
    if (correcting) {
      const replacement = { body, client_message_id: crypto.randomUUID(), reply_to_id: original.reply_to_id }
      await value.prepareCorrection(replacement)
      if (discussion.value !== value) return
      input = replacement
    }
    await value.retrySend(input)
    if (discussion.value === value) unconfirmed.value = unconfirmed.value.filter(item => item !== original)
  } catch (cause) {
    if (discussion.value !== value) return
    const info = describeDiscussionError(cause, 'Не удалось подтвердить отправку. Текст сохранён.')
    const retry = !(correcting && input === original) && (info.retryable || !info.definitive)
    const nextKey = unconfirmedKey(input, index)
    if (!retry) corrections.value[nextKey] = input === original && correcting ? body : input.body ?? ''
    unconfirmed.value = unconfirmed.value.map(item => item === original ? input : item)
    unconfirmedErrors.value[nextKey] = { message: info.message, retryable: retry }
  } finally {
    if (discussion.value === value) recoveringIds.value = recoveringIds.value.filter(id => id !== key)
  }
}

async function dismissUnconfirmed(index: number) {
  const value = discussion.value
  const input = unconfirmed.value[index]
  if (!value || !input) return
  const key = unconfirmedKey(input, index)
  if (recoveringIds.value.includes(key)) return
  if (input.client_message_id) {
    await value.discardUnconfirmed(input.client_message_id).catch(() => undefined)
  }
  if (discussion.value !== value) return
  unconfirmed.value = unconfirmed.value.filter((item, position) =>
    input.client_message_id ? item.client_message_id !== input.client_message_id : position !== index)
  const nextErrors = { ...unconfirmedErrors.value }
  delete nextErrors[key]
  unconfirmedErrors.value = nextErrors
}

function markRead(message: StoredMessage) {
  const value = discussion.value
  const position = message.position ?? 0
  if (!value || message.channel_id !== value.channelId || message._local || message.type === 'deleted'
    || document.visibilityState !== 'visible' || message.id === lastRead.value) return
  const previous = loaded.value.find(row => row.id === lastRead.value)?.position ?? 0
  if (position <= Math.max(previous, readPosition, reading)) return
  reading = position
  void value.chat.channel(value.channelId).markRead(message.id).then(() => {
    if (discussion.value !== value || position <= readPosition) return
    readPosition = position
    lastRead.value = message.id
    emit('read', { kind: props.kind, id: props.id, messageId: message.id, position })
  }).catch(() => undefined).finally(() => {
    if (discussion.value === value && reading === position) reading = 0
  })
}

const taskLinkPage = v.strictObject({
  data: v.pipe(v.array(v.strictObject({ taskId: v.pipe(v.string(), v.uuid()) })), v.maxLength(10)),
  next_cursor: v.nullable(v.pipe(v.string(), v.nonEmpty(), v.maxLength(2048))),
})
const linkMessage = ref('')
const taskLinks = shallowRef<v.InferOutput<typeof taskLinkPage>>()
const loadingLinks = ref(false)
const linkError = ref(false)
let linkRequest: AbortController | undefined
let linkTrigger: HTMLElement | null = null

function closeLinks() {
  linkRequest?.abort()
  linkRequest = undefined
  linkMessage.value = ''
  taskLinks.value = undefined
  loadingLinks.value = false
  linkError.value = false
}
watch([discussion, () => session.queryScope], closeLinks, { flush: 'sync' })
watch(loaded, (rows) => {
  if (linkMessage.value && !rows.some((row) =>
    row.id === linkMessage.value && !row._local && row.type !== 'deleted')) closeLinks()
})
onScopeDispose(() => {
  discussion.value = undefined
  closeLinks()
})

async function readLinks(message: string, cursor?: string) {
  const value = discussion.value
  if (!value || !capabilities.value.has('read')) return
  if (!linkMessage.value) linkTrigger = document.activeElement instanceof HTMLElement ? document.activeElement : null
  linkRequest?.abort()
  const controller = linkRequest = new AbortController()
  linkMessage.value = message
  taskLinks.value = undefined
  linkError.value = false
  loadingLinks.value = true
  try {
    const owner = discussionOwner(controller.signal)
    const base = value.access.space === 'messenger'
      ? '/api/v1/comms/channels/' + value.channelId
      : '/api/v1/comms/discussions/' + subject.value.type + '/' + subject.value.id
    const path = base + '/messages/' + v.parse(v.pipe(v.string(), v.uuid()), message) + '/task-links'
    const response = await owner.request(path + (cursor ? '?' + new URLSearchParams({ cursor }) : ''),
      'GET', undefined, value.channelId)
    if (!response.ok) throw new Error('Ссылки недоступны')
    const result = v.parse(taskLinkPage, await response.json())
    owner.assertCurrent()
    if (discussion.value === value) taskLinks.value = result
  } catch {
    if (!controller.signal.aborted) linkError.value = true
  } finally {
    if (linkRequest === controller) loadingLinks.value = false
  }
}

async function openLinkedTask(id: string) {
  const value = discussion.value
  if (!value || !taskLinks.value?.data.some((item) => item.taskId === id)) return
  const message = linkMessage.value
  const trigger = linkTrigger ?? undefined
  const scope = session.queryScope
  const { signal } = session.contextHeaders
  const current = router.currentRoute.value
  closeLinks()
  if (current.path.startsWith('/messenger') && current.query.chat === props.id && current.query.message !== message) {
    const target = { query: { ...current.query, message }, hash: current.hash }
    const expected = router.resolve(target).fullPath
    // Opening a panel records the current URL as its parent. Do not start a second
    // navigation from the anchor watcher while the panel is being pushed.
    restoredAnchor = message
    const failure = await router.replace(target)
    if (failure || router.currentRoute.value.fullPath !== expected) return
  }
  if (signal.aborted || session.queryScope !== scope || discussion.value !== value) return
  await panels.open({ kind: 'task', id }, trigger)
}

function actions(message: StoredMessage) {
  const value = discussion.value
  if (!value || message._local || message.type === 'deleted') return []
  const source = { subject: subject.value, space: value.access.space, channelId: value.channelId, messageId: message.id }
  const actionList = value.access.mode === 'write' ? (extensions?.discussions.messageActions
    .filter((action) => action.allows(source))
    .map((action) => ({
      id: action.id, label: action.label,
      run: () => {
        if (discussion.value === value) {
          void action.run(source).catch(() => { error.value = 'Не удалось выполнить действие' })
        }
      },
    })) ?? []) : []
  if (capabilities.value.has('read')) actionList.push({
    id: 'tasks.messages.task_links', label: 'Связанные задачи',
    run: () => { if (discussion.value === value) void readLinks(message.id) },
  })
  if (capabilities.value.has('send')) actionList.unshift({ id: 'reply', label: 'Ответить', run: () => openEditor('reply', message) })
  const own = message.sender.type === 'user' && message.sender.id === value.actorId
  if (own && value.access.mode === 'write' && capabilities.value.has('send') && extensions?.DrivePicker)
    actionList.push({ id: 'drive', label: 'Прикрепить', run: () => { if (!attachment.value) picking.value = message.id } })
  if (capabilities.value.has('edit') && own) actionList.push({ id: 'edit', label: 'Редактировать', run: () => openEditor('edit', message) })
  if (capabilities.value.has('delete') && (own || capabilities.value.has('moderate'))) actionList.push({ id: 'delete', label: 'Удалить', run: () => openEditor('delete', message) })
  if (capabilities.value.has('reaction_state')) {
    const ownReactions = message.viewer_state?.own_reactions
    actionList.unshift({ id: 'reaction-state', label: Array.isArray(ownReactions) && ownReactions.includes('👍') ? 'Убрать 👍' : '👍', run: () => { void toggleReaction(message) } })
  } else if (value.access.capabilities.includes('react')) {
    actionList.unshift({ id: 'react', label: '👍', run: () => {
      if (discussion.value !== value) return
      void value.chat.channel(value.channelId).react(message.id, '👍')
        .catch(() => { error.value = 'Не удалось добавить реакцию' })
    } })
  }
  return actionList
}

const picking = ref('')
const attachment = shallowRef<Parameters<NonNullable<typeof discussion.value>['attach']>[0]>()
const attachmentError = ref('')
const attachmentRetryable = ref(false)
const caption = ref('')
const prepared = shallowRef<{ client_message_id: string; body: string }>()
function resetAttachment() {
  caption.value = ''
  prepared.value = undefined
  attachment.value = undefined
  attachmentError.value = ''
  attachmentRetryable.value = false
}
const attaching = ref(false)
watch(discussion, async (value) => {
  picking.value = ''
  resetAttachment()
  attaching.value = false
  if (value?.access.mode !== 'write') return
  try {
    const pending = await value.pendingAttachment()
    if (!pending || discussion.value !== value) return
    attachment.value = pending.command
    prepared.value = pending.caption
    caption.value = pending.caption?.body ?? ''
  } catch {
    if (discussion.value === value) error.value = 'Не удалось восстановить очередь вложений'
  }
})

async function cancelAttachment() {
  const value = discussion.value
  if (!value || !attachment.value || attaching.value) return
  if (attachment.value.message === 'new' && !prepared.value) return resetAttachment()
  attaching.value = true
  try {
    await value.cancelAttachment(attachment.value.key)
    if (discussion.value === value) resetAttachment()
  } catch {
    if (discussion.value === value) attachmentError.value = 'Не удалось отменить прикрепление'
  } finally {
    if (discussion.value === value) attaching.value = false
  }
}
function selectDrive(choice: DriveChoice) {
  if (!picking.value || attachment.value) return
  const random = crypto.randomUUID()
  const time = Date.now().toString(16).padStart(12, '0')
  const key = time.slice(0, 8) + '-' + time.slice(8) + '-7' + random.slice(15)
  attachmentError.value = ''
  attachmentRetryable.value = false
  attachment.value = { message: picking.value, key, nodeId: choice.nodeId, mode: choice.mode,
    revisionId: choice.mode === 'pin' ? choice.revisionId : undefined }
  picking.value = ''
  if (attachment.value.message !== 'new') void bind()
}
async function bind() {
  const value = discussion.value
  if (!value || !attachment.value || attaching.value) return
  attaching.value = true
  attachmentError.value = ''
  attachmentRetryable.value = false
  error.value = ''
  const creatingMessage = attachment.value.message === 'new'
  try {
    if (creatingMessage) {
      if (!caption.value.trim()) return
      prepared.value ??= { client_message_id: crypto.randomUUID(), body: caption.value.trim() }
      const message = await value.attachmentMessage(prepared.value, attachment.value)
      if (discussion.value !== value) return
      attachment.value = { ...attachment.value, message }
    }
    await value.attach(attachment.value)
    if (discussion.value === value) resetAttachment()
  } catch (cause) {
    if (discussion.value !== value) return
    const info = describeDiscussionError(cause, 'Не удалось подтвердить вложение. Повторите попытку.')
    attachmentError.value = info.message
    attachmentRetryable.value = info.retryable || !info.definitive || attachment.value?.message !== 'new'
    error.value = info.message
    if (attachment.value?.message === 'new' && isDefinitiveDiscussionRejection(cause)) {
      prepared.value = undefined
    }
  } finally { if (discussion.value === value) attaching.value = false }
}

async function readAttachment(file: Attachment) {
  const value = discussion.value
  if (!value) return
  try {
    if (file.type === 'drive') {
      const row = await value.openDrive(file.url)
      const drive = await extensions?.locateDrive(row.nodeId)
      if (!drive) throw new Error()
      if (discussion.value !== value) return
      const version = row.mode === 'pin' ? row.revisionId : undefined
      await router.push(row.revisionKind === 'document'
        ? { path: '/doc/' + row.nodeId, query: { revisionId: version } }
        : { path: '/drive/files', query: { drive, node: row.nodeId, revision: version } })
    } else await value.download(file.url)
  } catch (cause) {
    if (discussion.value === value) {
      error.value = describeDiscussionError(cause, 'Вложение недоступно').message
    }
  }
}
</script>

<template>
  <div ref="conversationEl" class="fx-conversation">
    <FxAlert v-if="error && !editor && !attachmentError" type="error" role="alert">{{ error }}</FxAlert>
    <FxButton v-if="retryable" @click="retryResolution">Повторить загрузку</FxButton>
    <p v-if="pending" class="muted pad" role="status">Загрузка обсуждения…</p>
    <template v-else-if="discussion">
      <component
        :is="extensions?.discussions.passport"
        v-if="extensions?.discussions.passport"
        :key="discussion.channelId"
        :subject="subject"
        :channel-id="discussion.channelId"
      />
      <div class="conversation-toolbar">
        <FxButton v-if="atAnchor" text @click="returnToLatest">К новым сообщениям</FxButton>
        <FxButton v-if="capabilities.has('search')" text @click="searchOpen = true">Поиск в чате</FxButton>
        <FxButton v-if="capabilities.has('members') || files.length" text @click="details = true">Сведения о чате</FxButton>
      </div>
      <ChannelDetails
        :show="details" :title="title || 'Обсуждение'" :files="files"
        :channel-kind="channelKind || kind" :actor-id="discussion.actorId"
        :can-manage="capabilities.has('membership')" :can-list="capabilities.has('members')"
        :can-add="capabilities.has('add_member')" :can-remove="capabilities.has('remove_member')" :can-change-role="capabilities.has('change_member_role')"
        :list-members="discussion.members" :change-member="discussion.changeMember" :download="readAttachment"
        @close="details = false"
      />
      <FxSheet :show="!!linkMessage" title="Связанные задачи" @close="closeLinks" @after-leave="linkTrigger?.focus({ preventScroll: true })">
        <p v-if="loadingLinks" role="status">Загрузка…</p>
        <p v-else-if="linkError" role="alert">Ссылки недоступны</p>
        <template v-else-if="taskLinks">
          <p v-if="!taskLinks.data.length">Нет доступных задач</p>
          <FxButton v-for="({ taskId }, index) in taskLinks.data" :key="taskId" @click="openLinkedTask(taskId)">
            Открыть задачу {{ index + 1 }}
          </FxButton>
          <FxButton v-if="taskLinks.next_cursor" text @click="readLinks(linkMessage, taskLinks.next_cursor)">Следующие задачи</FxButton>
        </template>
      </FxSheet>
      <FxSheet :show="searchOpen" title="Поиск в чате" @close="searchOpen = false; searchRows = []; searchCursor = null">
        <form class="row" @submit.prevent="searchHistory()">
          <input v-model="query" class="wide" aria-label="Поиск сообщений" maxlength="256" required />
          <FxButton attr-type="submit" :loading="busySearch" :disabled="!query.trim()">Найти</FxButton>
        </form>
        <FxButton v-for="row in searchRows" :key="row.id" text @click="searchOpen = false; jump(row.id, 'search').catch(() => { error = 'Не удалось открыть сообщение' })">{{ row.body }}</FxButton>
        <FxButton v-if="searchCursor" :loading="busySearch" @click="searchHistory(true)">Ещё результаты</FxButton>
      </FxSheet>
      <FxSheet :show="!!editor" :title="editor?.kind === 'edit' ? 'Редактировать сообщение' : editor?.kind === 'reply' ? 'Ответить на сообщение' : 'Удалить сообщение'"
        :busy="busyEditor" @close="closeEditor">
        <FxAlert v-if="editorError" type="error" role="alert">{{ editorError }}</FxAlert>
        <form v-if="editor" class="stack" @submit.prevent="submitEditor">
          <p v-if="editor.kind === 'delete'">Удалить выбранное сообщение?</p>
          <template v-else>
            <blockquote v-if="editor.kind === 'reply'" class="reply-quote">{{ editor.message.body }}</blockquote>
            <textarea v-model="draft" aria-label="Текст сообщения" maxlength="4000" required :disabled="busyEditor || !!replyAttempt" />
          </template>
          <div class="editor-actions">
            <FxButton :disabled="busyEditor" @click="closeEditor">Отмена</FxButton>
            <FxButton attr-type="submit" type="primary" :loading="busyEditor" :disabled="editor.kind !== 'delete' && !draft.trim()">
              {{ editor.kind === 'reply' && replyAttempt ? 'Повторить ответ' : 'Подтвердить' }}
            </FxButton>
          </div>
        </form>
      </FxSheet>
      <component v-if="picking && extensions" :is="extensions.DrivePicker" purpose="message_attachment"
        @close="picking = ''" @select="selectDrive" />
      <FxChatomChannel
        :key="discussion.channelId"
        :chat="discussion.chat"
        :channel-id="discussion.channelId"
        :writable="discussion.access.mode === 'write'"
        :embedded="embedded"
        :before-send="discussion.beforeSend"
        :draft-adapter="discussion.draftAdapter"
        :actions="actions"
        :mark-read="markRead"
        :read-paused="jumping || searchOpen || details || !!editor || !!linkMessage || !!picking"
        :name-for="author"
        :resolve-mention="mentions"
        :read-attachment="readAttachment"
      />
      <div v-if="lastRead" class="sr-only" :data-last-read-message-id="lastRead">Прочитано</div>
      <div v-if="discussion.access.mode === 'write'" class="composer-dock">
        <div v-if="attachment" class="attachment-queue" data-attachment-queue>
          <div class="attachment-queue__meta">
            <strong class="attachment-queue__label">Файл с диска</strong>
            <span class="attachment-queue__mode">{{ attachment.mode === 'pin' ? 'Закреплённая версия' : 'Текущая версия' }}</span>
          </div>
          <FxAlert
            v-if="attachmentError"
            type="error"
            role="alert"
            :retry-label="!attaching && attachmentRetryable ? 'Повторить' : ''"
            :retrying="attaching"
            @retry="bind"
          >
            {{ attachmentError }}
          </FxAlert>
          <div class="attachment-queue__controls">
            <input
              v-if="attachment.message === 'new'"
              v-model="caption"
              class="attachment-queue__caption"
              aria-label="Текст сообщения с вложением"
              placeholder="Текст сообщения"
              maxlength="4000"
              :disabled="!!prepared || attaching"
            >
            <FxButton
              type="primary"
              :loading="attaching"
              :disabled="attaching || (attachment.message === 'new' && !caption.trim())"
              @click="bind"
            >
              {{ attachment.message === 'new' ? 'Отправить с вложением' : 'Повторить прикрепление' }}
            </FxButton>
            <FxButton :disabled="attaching" @click="cancelAttachment">
              {{ attachment.message === 'new' ? 'Удалить вложение' : 'Отменить' }}
            </FxButton>
          </div>
        </div>
        <div v-else-if="extensions && capabilities.has('send')" class="composer-dock__bar">
          <FxButton @click="picking = 'new'">Прикрепить</FxButton>
        </div>
        <div v-if="unconfirmed.length" class="unconfirmed-queue" data-unconfirmed-queue>
          <div
            v-for="(attempt, index) in unconfirmed"
            :key="unconfirmedKey(attempt, index)"
            class="unconfirmed-item"
          >
            <div class="unconfirmed-item__body">
              <textarea
                v-if="unconfirmedErrors[unconfirmedKey(attempt, index)]?.retryable === false"
                v-model="corrections[unconfirmedKey(attempt, index)]"
                aria-label="Исправить сообщение"
                maxlength="4000"
                :disabled="recoveringIds.includes(unconfirmedKey(attempt, index))"
              />
              <span v-else class="unconfirmed-item__text">{{ attempt.body }}</span>
              <small v-if="unconfirmedErrors[unconfirmedKey(attempt, index)]" class="unconfirmed-item__error" role="alert">
                {{ unconfirmedErrors[unconfirmedKey(attempt, index)]?.message }}
              </small>
            </div>
            <div class="unconfirmed-item__actions">
              <FxButton
                :loading="recoveringIds.includes(unconfirmedKey(attempt, index))"
                :disabled="recoveringIds.includes(unconfirmedKey(attempt, index))"
                @click="recover(index)"
              >
                {{ unconfirmedErrors[unconfirmedKey(attempt, index)]?.retryable === false
                  ? 'Отправить исправленное' : 'Повторить отправку' }}
              </FxButton>
              <FxButton
                text
                :disabled="recoveringIds.includes(unconfirmedKey(attempt, index))"
                @click="dismissUnconfirmed(index)"
              >
                Убрать
              </FxButton>
            </div>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>

<style scoped>
.fx-conversation {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
}
.conversation-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs, 8px);
  padding: var(--spacing-xs, 8px) var(--spacing-sm, 12px);
}
.reply-quote {
  margin: 0;
  padding: 6px 10px;
  border-left: 3px solid var(--color-border);
  color: var(--color-text-muted);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.editor-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: var(--spacing-xs, 8px);
}
.composer-dock {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs, 8px);
  padding: var(--spacing-xs, 8px) var(--spacing-sm, 12px);
  padding-bottom: max(var(--spacing-xs, 8px), env(safe-area-inset-bottom));
  border-top: 1px solid var(--color-border);
  background: var(--color-surface);
}
.composer-dock__bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs, 8px);
}
.attachment-queue,
.unconfirmed-queue {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs, 8px);
}
.attachment-queue {
  padding: var(--spacing-xs, 8px);
  border: 1px solid var(--color-border);
  border-radius: 8px;
}
.attachment-queue__meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs, 8px);
  font-size: 13px;
}
.attachment-queue__mode {
  color: var(--color-text-muted);
}
.attachment-queue__controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs, 8px);
}
.attachment-queue__caption {
  flex: 1 1 180px;
  min-width: 0;
  padding: 6px 10px;
  border: 1px solid var(--color-border);
  border-radius: 6px;
  background: inherit;
  color: inherit;
}
.unconfirmed-item {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs, 8px);
  padding: 6px 10px;
  border: 1px solid var(--color-border);
  border-radius: 6px;
}
.unconfirmed-item__body {
  display: flex;
  flex-direction: column;
  min-width: 0;
  flex: 1 1 160px;
  overflow-wrap: anywhere;
}
.unconfirmed-item__error {
  color: var(--color-danger, #c62828);
  font-size: 12px;
}
.unconfirmed-item__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs, 8px);
}
@media (max-width: 767px), (pointer: coarse) {
  .conversation-toolbar :deep(button),
  .composer-dock :deep(button),
  .editor-actions :deep(button) {
    min-height: var(--layout-touch-target, 44px);
  }
}
</style>
