<script setup lang="ts">
import { NInput, NAlert, NForm, NButton } from 'naive-ui'
import { computed, ref, watch, nextTick } from 'vue'
import { useInfiniteQuery, useQueryClient } from '@tanstack/vue-query'
import * as v from 'valibot'
import { MessagesSchema, type Thread } from '~/core/contracts/workspace'
import { localDate, useWorkspace } from '~/composables/useWorkspace'

const props = defineProps<{ kind: Thread['kind']; id: string }>()
const { state, scope, api, error, busy, run, name } = useWorkspace()
const client = useQueryClient()
const scroll = ref<HTMLElement>()
const draft = ref('')
const key = computed(() => [...scope.value, 'thread', props.kind, props.id])
const query = useInfiniteQuery({
  queryKey: key,
  initialPageParam: null as number | null,
  queryFn: async ({ pageParam }) =>
    v.parse(
      MessagesSchema,
      await api('thread', { kind: props.kind, id: props.id, before: pageParam }),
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
let pending: { text: string; client_id: string } | undefined
function send() {
  const text = draft.value.trim()
  if (!text) return
  void run(async () => {
    if (pending?.text !== text) pending = { text, client_id: crypto.randomUUID() }
    const current = key.value
    const result = v.parse(
      MessagesSchema,
      await api('send', { kind: props.kind, id: props.id, ...pending }),
    )
    if (current.join('.') !== key.value.join('.')) return
    pending = undefined
    draft.value = ''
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
      <NButton
        text
        type="primary"
        v-else-if="query.hasNextPage.value && !query.isError.value"
        :disabled="query.isFetching.value"
        @click="older"
      >
        Ранние сообщения
      </NButton>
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
    <NAlert v-if="error || query.error.value" type="error" role="alert">
      {{ error || query.error.value?.message }}
    </NAlert>
    <NForm v-if="state?.chat_write && !query.isError.value" class="compose" @submit.prevent="send">
      <NInput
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
    </NForm>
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
