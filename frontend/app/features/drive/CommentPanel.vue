<script setup lang="ts">
import type { UnwrapNestedRefs } from 'vue'
import { Check, ChevronDown, ChevronUp, RotateCcw } from 'lucide-vue-next'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxIconBox, FxTextField } from '~/components/ui/controls'
import { localDate } from '~/composables/useWorkspace'
import type { CommentFilter, useDocumentComments } from './useDocumentComments'

defineEmits<{ selected: [] }>()
const props = defineProps<{
  comments: UnwrapNestedRefs<ReturnType<typeof useDocumentComments>>
  single?: boolean
}>()

const filters: { key: CommentFilter; label: string }[] = [
  { key: 'all', label: 'Все' },
  { key: 'open', label: 'Открытые' },
  { key: 'resolved', label: 'Завершённые' },
  { key: 'detached', label: 'Без привязки' },
]

function filterCount(key: CommentFilter) {
  if (key === 'open') return props.comments.openThreads.length
  if (key === 'resolved') return props.comments.resolvedThreads.length
  if (key === 'detached') return props.comments.detachedThreads.length
  return props.comments.threads.length
}
</script>
<template>
  <div v-if="!single && !comments.denied && !comments.failed && comments.threads.length" class="controls">
    <FxTextField
      v-model:value="comments.search"
      size="small"
      clearable
      :input-props="{ 'aria-label': 'Поиск по обсуждениям' }"
      placeholder="Поиск по цитате или автору…"
    />
    <div class="filter-row" role="group" aria-label="Фильтр обсуждений">
      <FxButton
        v-for="item in filters"
        :key="item.key"
        size="tiny"
        :secondary="comments.filter === item.key"
        :quaternary="comments.filter !== item.key"
        :aria-pressed="comments.filter === item.key"
        @click="comments.filter = item.key"
      >
        {{ item.label }} {{ filterCount(item.key) }}
      </FxButton>
      <div v-if="comments.openThreads.length > 1" class="nav-arrows">
        <FxButton
          size="tiny"
          quaternary
          circle
          aria-label="Предыдущее обсуждение"
          title="Предыдущее обсуждение (Alt+↑)"
          @mousedown.prevent
          @click="comments.stepThread(-1)"
        >
          <template #icon><FxIconBox :component="ChevronUp" :size="14" /></template>
        </FxButton>
        <FxButton
          size="tiny"
          quaternary
          circle
          aria-label="Следующее обсуждение"
          title="Следующее обсуждение (Alt+↓)"
          @mousedown.prevent
          @click="comments.stepThread(1)"
        >
          <template #icon><FxIconBox :component="ChevronDown" :size="14" /></template>
        </FxButton>
      </div>
    </div>
  </div>
  <div class="threads" role="region" aria-label="Список обсуждений">
    <FxAlert v-if="comments.denied" type="error" role="alert">
      Обсуждения недоступны.
    </FxAlert>
    <FxAlert
      v-else-if="comments.failed"
      type="error"
      role="alert"
      retry-label="Повторить"
      :retrying="comments.loading"
      @retry="comments.retry"
    >
      Не удалось загрузить обсуждения.
    </FxAlert>
    <template v-else>
      <p v-if="!comments.anchor && !comments.threads.length" class="hint">
        {{
          comments.permitted ? 'Выделите текст или наведите на абзац и нажмите на значок комментария справа.'
            : 'Обсуждений пока нет.'
        }}
      </p>
      <FxButton
        v-if="!single && comments.permitted && !comments.anchor"
        secondary
        block
        @mousedown.prevent
        @click="comments.begin()"
        >Добавить комментарий</FxButton
      >
      <p v-if="!single && comments.threads.length && !comments.filteredThreads.length" class="hint">
        По выбранному фильтру обсуждений не найдено.
      </p>
      <TransitionGroup name="vaulter-fade" appear>
        <article
          v-for="t in single ? comments.threads.filter((thread) => thread.id === comments.active) : comments.filteredThreads"
          :id="'thread-' + t.id"
          :key="t.id"
          :class="{ active: comments.active === t.id, resolved: t.resolved, detached: !t.attached }"
          @mouseenter="t.attached && (comments.hoveredId = t.id)"
          @mouseleave="comments.hoveredId === t.id && (comments.hoveredId = '')"
        >
          <button
            type="button"
            class="quote"
            :aria-label="'Перейти к фрагменту: ' + (t.quote || 'К документу')"
            @click="comments.select(t.id); $emit('selected')"
          >
            <small v-if="t.source !== null">
              Версия {{ t.source }}<template v-if="t.outdated"> · требуется сверка (текущая {{ comments.currentVersion }})</template>
            </small>
            <small v-if="t.resolved">Обсуждение завершено</small>
            <small v-if="!t.attached">Фрагмент удалён или недоступен</small>
            {{ t.quote || 'К документу' }}
          </button>
          <div class="entries" :class="{ scrollable: comments.active === t.id && t.replies.length > 2 }">
            <div v-for="c in [t, ...t.replies]" :key="c.id" class="entry">
              <strong>{{ comments.name(c.author) }}</strong>
              <small>{{ localDate(c.at, true) }}</small>
              <p>{{ c.body }}</p>
            </div>
          </div>
          <div v-if="t.replies.length" class="reply-meta">
            <small>{{ comments.replyCountLabel(t.replies.length) }}</small>
          </div>
          <div v-if="comments.permitted" class="actions">
            <FxButton
              size="small"
              quaternary
              :disabled="comments.pending"
              @click="comments.toggle(t)"
            >
              <template #icon><FxIconBox :component="t.resolved ? RotateCcw : Check" /></template>
              {{ t.resolved ? 'Открыть снова' : 'Завершить' }}
            </FxButton>
          </div>
        </article>
      </TransitionGroup>
    </template>
  </div>
  <div v-if="!comments.denied && comments.mutationError" class="mutation-alert">
    <FxAlert
      :type="comments.mutationError.kind === 'conflict' ? 'warning' : 'error'"
      :retry-label="comments.mutationError.retryable && (comments.mutationError.thread || comments.canSend) ? 'Повторить' : undefined"
      :retrying="comments.pending"
      @retry="comments.retryMutation"
    >
      {{ comments.mutationError.message }}
    </FxAlert>
  </div>
  <form
    v-if="
      !single && comments.permitted && comments.anchor
    "
    @submit.prevent="comments.send"
  >
    <div v-if="comments.anchor" class="quote">{{ comments.anchor.quote }}</div>
    <FxAlert v-if="comments.needsReview" type="warning">
      Версия фрагмента {{ comments.anchor.version }}, текущая версия {{ comments.currentVersion }}.
      Выделите текст в документе и подтвердите привязку.
      <template #actions>
        <FxButton size="small" :disabled="comments.pending || comments.revisionFailed" @mousedown.prevent @click="comments.begin()">
          Привязать к выделению
        </FxButton>
      </template>
    </FxAlert>
    <FxTextField
      v-model:value="comments.draft"
      type="textarea"
      autofocus
      :disabled="comments.pending"
      :input-props="{ 'aria-label': 'Комментарий' }"
      :autosize="{ minRows: 2, maxRows: 5 }"
      :maxlength="4000"
      placeholder="Ваш комментарий"
      @keydown="comments.submitShortcut"
    />
    <div class="actions">
      <FxButton size="small" :disabled="comments.pending" @click="comments.cancel">Отмена</FxButton>
      <FxButton
        size="small"
        type="primary"
        attr-type="submit"
        :loading="comments.pending"
        :disabled="!comments.canSend"
        >Отправить</FxButton
      >
    </div>
  </form>
</template>
<style scoped>
.controls {
  padding: 10px 12px;
  border-bottom: 1px solid var(--color-border);
  display: grid;
  gap: 8px;
}
.filter-row {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  align-items: center;
}
.nav-arrows {
  margin-left: auto;
  display: flex;
  gap: 2px;
}
.threads {
  flex: 1;
  overflow: auto;
  padding: 14px;
}
.hint,
small {
  color: var(--color-text-muted);
}
.hint {
  line-height: 1.5;
  margin: 4px 0 16px;
}
article {
  padding: 12px;
  margin-top: 12px;
  border: 1px solid var(--color-border);
  border-radius: 10px;
  background: var(--color-bg-subtle);
  transition: border-color 160ms ease, background 160ms ease;
}
article.active {
  border-color: var(--color-action-primary);
  background: var(--color-bg-elevated);
  box-shadow: var(--shadow-sm);
}
article.resolved {
  opacity: 0.78;
}
.entries.scrollable {
  max-height: 280px;
  overflow-y: auto;
  padding-right: 4px;
}
.entry {
  margin-top: 12px;
  overflow-wrap: anywhere;
}
.entry small {
  display: block;
  margin-top: 2px;
}
.entry p {
  white-space: pre-wrap;
  margin: 4px 0;
}
.reply-meta {
  margin-top: 6px;
}
.quote {
  display: block;
  width: 100%;
  font: inherit;
  text-align: left;
  color: inherit;
  font-size: 13px;
  padding: 4px 8px;
  border: none;
  border-left: 3px solid var(--color-warning, #e8ad29);
  background: var(--color-bg-elevated);
  border-radius: 4px;
  overflow: auto;
  line-height: 1.5;
  max-height: calc(6em + 8px);
  box-sizing: border-box;
  overflow-wrap: anywhere;
}
button.quote {
  cursor: pointer;
}
.quote small {
  display: block;
  margin-bottom: 4px;
}
.actions {
  display: flex;
  justify-content: flex-end;
  gap: 6px;
  margin-top: 10px;
}
.mutation-alert {
  padding: 10px 12px 0;
  border-top: 1px solid var(--color-border);
}
form {
  padding: 12px;
  border-top: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
}
form .quote {
  margin-bottom: 8px;
}
@media (prefers-reduced-motion: reduce) {
  article {
    transition: none;
  }
}
</style>
