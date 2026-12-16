<script setup lang="ts">
import { FxTextField, FxForm } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { computed, ref, watch, nextTick } from 'vue'
import { useInfiniteQuery, useQueryClient } from '@tanstack/vue-query'
import * as v from 'valibot'
import type { ConversationProps } from '~/core/contracts/extensions'
import { useDraft } from '~/composables/useDraft'
import { MessagesSchema } from '~/core/contracts/workspace'
import { localDate, useWorkspace } from '~/composables/useWorkspace'

const props = defineProps<ConversationProps>()
const { state, scope, api, notify, error, busy, run, name } = useWorkspace({ view: 'people' })
const client = useQueryClient()
const scroll = ref<HTMLElement>()
const {
  value: message,
  shared,
  conflict,
  failed,
  toggle,
  reconcile,
  clear,
} = useDraft(
  ['conversation', props.kind, props.id],
  v.object({
    text: v.pipe(v.string(), v.maxLength(5000)),
    client_id: v.nullable(v.pipe(v.string(), v.uuid())),
  }),
  () => ({ text: '', client_id: null as string | null }),
  (item) => !item.text,
)
const draft = computed({
  get: () => message.value.text,
  set(text: string) {
    if (text !== message.value.text) message.value = { text, client_id: null }
  },
})
const key = computed(() => [...scope.value, 'thread', props.kind, props.id])
const query = useInfiniteQuery({
  queryKey: key,
  initialPageParam: null as number | null,
  queryFn: async ({ pageParam, signal }) =>
    v.parse(
      MessagesSchema,
      await api('thread', { kind: props.kind, id: props.id, before: pageParam }, signal),
    ),
  getNextPageParam: (last) => last.before,
  refetchInterval: (q) => ((q.state.data?.pages.length ?? 0) > 1 ? 30000 : 12000),
  refetchOnWindowFocus: true,
  retry: false,
})
const messages = computed(() =>
  query.isError.value
    ? []
    : (query.data.value?.pages
        .slice()
        .reverse()
        .flatMap((page) => page.messages) ?? []),
)
async function older() {
  const view = scroll.value
  if (!view || query.isFetching.value) return
  const height = view.scrollHeight
  await query.fetchNextPage()
  await nextTick()
  view.scrollTop += view.scrollHeight - height
}
watch(
  () => messages.value.at(-1)?.id,
  async (_, previous) => {
    const view = scroll.value
    if (previous && view && view.scrollHeight - view.scrollTop - view.clientHeight > 70) return
    await nextTick()
    if (scroll.value) scroll.value.scrollTop = scroll.value.scrollHeight
  },
)
function send() {
  const text = draft.value.trim()
  if (!text) return
  void run(async () => {
    // Keep the operation ID with the unsent text if the response is lost, even across reload.
    const client_id = (message.value.client_id ??= crypto.randomUUID())
    const current = key.value
    const result = v.parse(
      MessagesSchema,
      await api('send', { kind: props.kind, id: props.id, text, client_id }),
    )
    if (current !== key.value) return
    notify('message')
    if (message.value.client_id === client_id) clear()
    if ((query.data.value?.pages.length ?? 0) <= 1) {
      client.setQueryData(current, { pages: [result], pageParams: [null] })
    } else {
      await query.refetch()
    }
    await nextTick()
    if (scroll.value) scroll.value.scrollTop = scroll.value.scrollHeight
    await client.invalidateQueries({ queryKey: [...scope.value, 'threads'] })
  })
}
</script>

<template>
  <div class="conversation">
    <div ref="scroll" class="history" role="log" aria-label="Сообщения">
      <p v-if="query.isPending.value" class="empty">Загрузка…</p>
      <FxButton
        text
        type="primary"
        v-else-if="query.hasNextPage.value && !query.isError.value"
        :disabled="query.isFetching.value"
        @click="older"
      >
        Ранние сообщения
      </FxButton>
      <div v-else-if="!messages.length && !query.isError.value" class="empty">
        <FxIcon name="messages" :size="36" />
        <h3>Здесь пока нет сообщений</h3>
      </div>
      <div
        v-for="m in messages"
        :key="m.id"
        class="bubble"
        :class="{ mine: m.sender_id === state?.actor }"
      >
        <div class="row">
          <strong>{{ m.sender_type === 'system' ? 'FlexCRM' : name(m.sender_id) }}</strong>
          <small>{{ localDate(m.created_at, true) }}</small>
        </div>
        <p>{{ m.body }}</p>
      </div>
    </div>
    <FxAlert v-if="error || query.error.value" type="error" role="alert">
      {{ error || query.error.value?.message }}
    </FxAlert>
    <template v-if="state?.chat_write && !query.isError.value">
      <FxDraftOptions
        v-if="draft || conflict || failed"
        :shared="shared"
        :conflict="conflict"
        :failed="failed"
        @toggle="toggle"
        @reconcile="reconcile"
      />
      <FxForm class="compose" @submit.prevent="send">
        <FxTextField
          type="textarea"
          v-model:value="draft"
          :input-props="{ 'aria-label': 'Сообщение' }"
          :autosize="{ minRows: 2, maxRows: 6 }"
          :bordered="false"
          placeholder="Написать сообщение"
          :maxlength="5000"
          :disabled="busy"
          @keydown.enter.exact.prevent="send"
        />
        <FxButton
          type="primary"
          attr-type="submit"
          circle
          aria-label="Отправить"
          :disabled="!draft.trim()"
          :loading="busy"
          ><FxIcon name="send" :size="16"
        /></FxButton>
      </FxForm>
    </template>
    <p v-else class="muted pad">Только чтение</p>
  </div>
</template>

<style scoped lang="scss">
.conversation {
  display: flex;
  flex-direction: column;
  flex: 1;
  min-height: 0;
  background: linear-gradient(145deg, var(--color-bg-page), var(--color-shell-sidebar-hover));
}
.history {
  overflow-anchor: none;
  overflow: auto;
  flex: 1;
  padding: 20px;
  display: flex;
  flex-direction: column;
  gap: 12px;
  @include fx-scrollbar;
}
.bubble {
  align-self: flex-start;
  border-radius: 16px 16px 16px 4px;
  box-shadow: var(--shadow-sm);
  background: var(--color-bg-elevated);
  padding: 12px 16px;
  max-width: min(86%, 550px);
  overflow-wrap: anywhere;
}
.bubble.mine {
  align-self: flex-end;
  border-radius: 16px 16px 4px 16px;
  background: color-mix(in srgb, var(--color-action-primary) 13%, var(--color-bg-elevated));
}
.bubble strong {
  font-size: 13px;
  color: var(--color-link);
}
.bubble p {
  line-height: 1.55;
  white-space: pre-wrap;
  margin: 4px 0 0;
}
.compose {
  margin: 12px;
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 14px 8px 4px;
  border-radius: 14px;
  background: var(--color-bg-elevated);
  border: 1px solid var(--color-border);
}
.compose .n-input {
  flex: 1;
  background: transparent;
}
@media (max-width: 767px) {
  .history {
    padding: 10px;
  }
  .compose {
    margin: 5px;
  }
}
</style>
