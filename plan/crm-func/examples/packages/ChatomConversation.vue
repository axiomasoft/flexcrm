<script setup lang="ts">
import type { ChatomChat } from '@axiomasoft/chatom'
import { ChannelView, ChatProvider, type ComposerDraftAdapter, type ComposerBeforeSend } from '@axiomasoft/chatom/vue'
import type { Component } from 'vue'
import ChatomVaulterRenderers from './ChatomVaulterRenderers.vue'
import '@axiomasoft/chatom/vue/style.css'
import './theme.css'

defineProps<{
  chat: ChatomChat
  channelId: string
  draftAdapter: ComposerDraftAdapter
  beforeSend: ComposerBeforeSend
  vaulterAttachmentRow: Component
  vaulterAttachmentFiles: Component
  dark?: boolean
}>()
</script>

<template>
  <section class="fx-office" :data-office-theme="dark ? 'dark' : 'light'">
    <div class="chatom" :data-chatom-theme="dark ? 'dark' : undefined">
      <ChatProvider :chat="chat">
        <ChatomVaulterRenderers
          :attachment-input="vaulterAttachmentRow"
          :attachment-files="vaulterAttachmentFiles"
        >
          <ChannelView
            :channel-id="channelId"
            :draft-adapter="draftAdapter"
            :before-send="beforeSend"
          >
            <template #draft-status="{ state, resolveConflict }">
              <div v-if="state.channelId === channelId && state.kind === 'conflict'">
                <p role="status">Черновик изменился в другом окне.</p>
                <button type="button" @click="resolveConflict('use-current')">Загрузить сохранённый</button>
                <button type="button" @click="resolveConflict('keep-local')">Оставить мой</button>
              </div>
              <p v-else-if="state.channelId === channelId && state.kind === 'error'" role="status">
                Черновик хранится только в этом окне.
              </p>
            </template>
          </ChannelView>
        </ChatomVaulterRenderers>
      </ChatProvider>
    </div>
  </section>
</template>
