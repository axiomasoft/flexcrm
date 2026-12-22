<script setup lang="ts">
import { defineComponent, h, type Component, type PropType } from 'vue'
import { useTheme } from '@themeply/vue'
import type { ActorRef, Attachment, ChatomChat, StoredMessage } from '@axiomasoft/chatom'
import {
  ChannelView, ChatProvider, MessageItem, TypingIndicator, provideComponents, provideExtensions,
  type ComposerBeforeSend, type ComposerDraftAdapter, type MentionResolver,
} from '@axiomasoft/chatom/vue'
import '@axiomasoft/chatom/vue/style.css'
import '@axiomasoft/chatom/vue/theme.css'

const props = defineProps<{
  chat: ChatomChat
  channelId: string
  writable: boolean
  embedded?: boolean
  beforeSend: ComposerBeforeSend
  draftAdapter: ComposerDraftAdapter
  nameFor: (id: string, actor: ActorRef) => string
  resolveMention?: MentionResolver
  readAttachment: (file: Attachment) => Promise<void>
  actions: (message: StoredMessage) => readonly { id: string; label: string; run: () => void }[]
  markRead: (message: StoredMessage) => void
  inputRenderer?: Component
}>()

const { isDark } = useTheme()

const NeverToggle = defineComponent({
  props: { message: { type: Object as PropType<StoredMessage>, required: true } },
  setup(properties) {
    return () => h('div', { class: 'fx-chatom-reactions' }, Object.entries(properties.message.reaction_summary ?? {})
      .map(([emoji, count]) => h('span', { key: emoji }, emoji + ' ' + count)))
  },
})
const Actions = defineComponent({
  props: { message: { type: Object as PropType<StoredMessage>, required: true } },
  setup(properties) {
    return () => {
      const actions = props.actions(properties.message)
      return actions.length ? h('details', { class: 'fx-chatom-actions' }, [
        h('summary', { 'aria-label': 'Действия с сообщением' }, '⋯'),
        ...actions.map((action) => h('button', {
          type: 'button',
          key: action.id,
          onClick: (event: MouseEvent) => {
            (event.currentTarget as HTMLElement | null)?.closest('details')?.removeAttribute('open')
            action.run()
          },
        }, action.label)),
      ]) : null
    }
  },
})
function formatAttachmentLabel(file: Attachment): string {
  const base = file.name ?? (file.type === 'drive' ? 'Открыть на диске' : 'Скачать вложение')
  const prefix = file.type === 'drive' && !base.toLowerCase().includes('диск') ? 'Диск · ' : ''
  const size = typeof file.size_bytes === 'number' && file.size_bytes > 0
    ? ` (${file.size_bytes < 1024 ? `${file.size_bytes} Б` : file.size_bytes < 1024 * 1024 ? `${Math.round(file.size_bytes / 1024)} КБ` : `${(file.size_bytes / (1024 * 1024)).toFixed(1)} МБ`})`
    : ''
  return `${prefix}${base}${size}`
}
const Files = defineComponent({
  props: { files: { type: Array as PropType<readonly Attachment[]>, required: true } },
  setup(properties) {
    return () => h('ul', { class: 'fx-chatom-files' }, properties.files.map((file) =>
      h('li', { key: file.url }, [
        h('button', { type: 'button', onClick: () => void props.readAttachment(file) }, formatAttachmentLabel(file)),
      ])))
  },
})
const Renderers = defineComponent({
  setup(_, { slots }) {
    provideExtensions({
      ...(props.inputRenderer ? { 'chatom.attachments.input': props.inputRenderer } : {}),
      'chatom.attachments.files': Files,
    })
    provideComponents({ MessageActions: Actions, MessageReactions: NeverToggle })
    return () => slots.default?.()
  },
})
</script>

<template>
  <div class="fx-office" :data-office-theme="isDark ? 'dark' : 'light'">
    <div class="chatom fx-chatom-channel" :data-chatom-theme="isDark ? 'dark' : undefined" :data-channel-id="channelId">
    <ChatProvider :chat="chat">
      <Renderers>
        <ChannelView
          :channel-id="channelId"
          :before-send="beforeSend"
          :draft-adapter="draftAdapter"
          :name-for="nameFor"
          :resolve-mention="resolveMention"
        >
          <template v-if="embedded" #header />
          <template #typing="{ channelId: id }">
            <TypingIndicator :channel-id="id">
              <template #default="{ userIds }">
                <span v-for="userId in userIds" :key="userId">{{ nameFor(userId.replace(/^user:/, ''), { type: 'user', id: userId.replace(/^user:/, '') }) }}</span>
                {{ userIds.length === 1 ? 'печатает…' : 'печатают…' }}
              </template>
            </TypingIndicator>
          </template>
          <template v-if="!writable" #input>
            <p class="fx-chatom-readonly">Только чтение</p>
          </template>
          <template #message="{ message, own, grouped, retry }">
            <MessageItem
              :message="message"
              :own="own"
              :grouped="grouped"
              :author-name="nameFor(message.sender.id, message.sender)"
              :resolve-mention="resolveMention"
              @retry="retry"
              @vue:mounted="markRead(message)"
            />
          </template>
        </ChannelView>
      </Renderers>
    </ChatProvider>
    </div>
  </div>
</template>

<style>
@layer chatom.overrides {
  .fx-office:has(> .fx-chatom-channel) {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-height: 0;
  }
  .fx-chatom-channel {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-width: 0;
    min-height: 0;
    height: min(60vh, 38rem);
  }
  .fx-chatom-readonly,
  .fx-chatom-files,
  .fx-chatom-reactions {
    padding: 0.5rem;
  }
  .fx-chatom-actions summary {
    cursor: pointer;
    list-style: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 28px;
    min-height: 28px;
    border-radius: 6px;
  }
  .fx-chatom-actions button {
    display: block;
    width: 100%;
    text-align: left;
    padding: 6px 10px;
  }
  @media (max-width: 767px), (pointer: coarse) {
    .fx-chatom-actions summary {
      min-width: var(--layout-touch-target, 44px);
      min-height: var(--layout-touch-target, 44px);
    }
    .fx-chatom-actions button {
      min-height: var(--layout-touch-target, 44px);
    }
  }
  .fx-chatom-channel .chatom-channel-view {
    height: 100%;
    min-height: 0;
  }
  .fx-chatom-channel .chatom-message-list {
    scroll-behavior: auto;
  }
}
</style>
