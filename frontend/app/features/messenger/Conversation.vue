<script setup lang="ts">
import type { ActorRef, Attachment, SendMessageInput, StoredMessage } from '@axiomasoft/chatom'
import { computed, inject, ref, shallowRef, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxChatomChannel from '~/components/ui/FxChatomChannel.vue'
import { workspaceExtensions, type ConversationProps, type DiscussionSubject } from '~/core/contracts/extensions'
import { useWorkspace } from '~/composables/useWorkspace'
import { useSessionStore } from '~/stores/session.store'
import { connectDiscussion, DiscussionResolutionUnavailable } from './chatomClient'

const props = withDefaults(defineProps<ConversationProps>(), { embedded: true })
const enabled = import.meta.env.VITE_FLEXCRM_DISCUSSIONS !== 'off'
const extensions = inject(workspaceExtensions)
const session = useSessionStore()
const { name, state } = useWorkspace({ view: 'people' })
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
const lastRead = ref<string | null>(null)
let watermarkTask = 0

watch([subject, () => session.queryScope, resolutionAttempt], ([selected], _, cleanup) => {
  const controller = new AbortController()
  cleanup(() => {
    window.clearTimeout(watermarkTask)
    controller.abort()
  })
  discussion.value = undefined
  pending.value = true
  error.value = ''
  retryable.value = false
  unconfirmed.value = []
  lastRead.value = null
  if (!enabled) {
    pending.value = false
    error.value = 'Обсуждение недоступно'
    return
  }

  void connectDiscussion(selected, props.title, controller, () => {
    pending.value = false
    discussion.value = undefined
    unconfirmed.value = []
    retryable.value = false
    error.value = 'Доступ к обсуждению отозван'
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
    error.value = retryable.value
      ? 'Обсуждение временно недоступно'
      : discussion.value ? 'Не удалось сверить отправленные сообщения' : 'Обсуждение недоступно'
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

async function recover(index: number) {
  const value = discussion.value
  const input = unconfirmed.value[index]
  if (!value || !input || value.access.mode !== 'write') return
  unconfirmed.value = unconfirmed.value.filter((_, position) => position !== index)
  try {
    await value.chat.channel(value.channelId).send(input).result
  } catch {
    if (discussion.value === value) error.value = 'Не удалось подтвердить отправку'
  }
}

function markRead(message: StoredMessage) {
  const value = discussion.value
  if (!value || message._local || message.id === lastRead.value || document.visibilityState !== 'visible') return
  window.clearTimeout(watermarkTask)
  watermarkTask = window.setTimeout(() => {
    const handle = value.chat.channel(value.channelId)
    const newest = handle.messages.get().find((row) => !row._local)
    if (discussion.value !== value || !newest || newest.id === lastRead.value) return
    void handle.markRead(newest.id).then(() => {
      if (discussion.value === value) lastRead.value = newest.id
    }).catch(() => undefined)
  }, 50)
}

function actions(message: StoredMessage) {
  const value = discussion.value
  if (!value || message._local || value.access.mode !== 'write') return []
  const source = { subject: subject.value, space: value.access.space, channelId: value.channelId, messageId: message.id }
  const actionList = extensions?.discussions.messageActions
    .filter((action) => action.allows(source))
    .map((action) => ({
      id: action.id, label: action.label,
      run: () => {
        if (discussion.value === value) {
          void action.run(source).catch(() => { error.value = 'Не удалось выполнить действие' })
        }
      },
    })) ?? []
  if (value.access.capabilities.includes('react')) {
    actionList.unshift({ id: 'react', label: '👍', run: () => {
      if (discussion.value !== value) return
      void value.chat.channel(value.channelId).react(message.id, '👍')
        .catch(() => { error.value = 'Не удалось добавить реакцию' })
    } })
  }
  return actionList
}

async function readAttachment(file: Attachment) {
  const value = discussion.value
  if (!value) return
  try {
    await value.download(file.url)
  } catch {
    if (discussion.value === value) error.value = 'Вложение недоступно'
  }
}
</script>

<template>
  <FxAlert v-if="error" type="error" role="alert">{{ error }}</FxAlert>
  <FxButton v-if="retryable" @click="retryResolution">Повторить загрузку</FxButton>
  <p v-if="pending" class="muted pad" role="status">Загрузка обсуждения…</p>
  <template v-else-if="discussion">
    <component
      :is="extensions?.discussions.passport"
      v-if="extensions?.discussions.passport"
      :subject="subject"
      :channel-id="discussion.channelId"
    />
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
      :name-for="author"
      :resolve-mention="mentions"
      :read-attachment="readAttachment"
    />
    <div v-if="lastRead" class="sr-only" :data-last-read-message-id="lastRead">Прочитано</div>
    <template v-if="discussion.access.mode === 'write'">
      <FxButton v-for="(attempt, index) in unconfirmed" :key="attempt.client_message_id ?? index" @click="recover(index)">
        Повторить отправку: {{ attempt.body }}
      </FxButton>
    </template>
  </template>
</template>
