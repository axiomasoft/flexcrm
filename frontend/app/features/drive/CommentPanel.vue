<script setup lang="ts">
import type { UnwrapNestedRefs } from 'vue'
import { Check, RotateCcw } from 'lucide-vue-next'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxIconBox, FxTextField } from '~/components/ui/controls'
import { localDate } from '~/composables/useWorkspace'
import type { useDocumentComments } from './useDocumentComments'

defineProps<{
  comments: UnwrapNestedRefs<ReturnType<typeof useDocumentComments>>
  writable: boolean
}>()
</script>
<template>
  <div class="threads">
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
          writable
            && comments.permitted ? 'Выделите текст или наведите на абзац и нажмите на значок комментария справа.'
            : 'Обсуждений пока нет.'
        }}
      </p>
      <FxButton v-if="writable && comments.permitted && !comments.anchor" secondary block @click="comments.begin()"
        >Добавить комментарий</FxButton
      >
      <article
        v-for="t in comments.threads"
        :id="'thread-' + t.id"
        :key="t.id"
        :class="{ active: comments.active === t.id }"
      >
        <button class="quote" @click="comments.select(t.id)">
          <small v-if="t.source !== null">
            Версия {{ t.source }}<template v-if="t.outdated"> · требуется сверка (текущая {{ comments.currentVersion }})</template>
          </small>
          <small v-if="t.resolved">Обсуждение завершено</small>
          <small v-if="!t.attached">Фрагмент удалён или недоступен</small>
          {{ t.quote || 'К документу' }}
        </button>
        <div v-for="c in [t, ...t.replies]" :key="c.id" class="entry">
          <strong>{{ comments.name(c.author) }}</strong>
          <small>{{ localDate(c.at, true) }}</small>
          <p>{{ c.body }}</p>
        </div>
        <div v-if="writable && comments.permitted" class="actions">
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
      !comments.denied && writable && comments.permitted && comments.anchor
    "
    @submit.prevent="comments.send"
  >
    <div v-if="comments.anchor" class="quote">{{ comments.anchor.quote }}</div>
    <FxAlert v-if="comments.needsReview" type="warning">
      Версия фрагмента {{ comments.anchor.version }}, текущая версия {{ comments.currentVersion }}.
      Выделите текст в документе и подтвердите привязку.
      <template #actions>
        <FxButton size="small" :disabled="comments.pending || comments.revisionFailed" @click="comments.begin()">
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
      @keydown.ctrl.enter.prevent="comments.send"
      @keydown.meta.enter.prevent="comments.send"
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
}
article.active {
  border-color: var(--color-action-primary);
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
.quote {
  display: block;
  width: 100%;
  font: inherit;
  text-align: left;
  color: inherit;
  font-size: 13px;
  padding: 4px 8px;
  border: none;
  border-left: 3px solid #e8ad29;
  background: var(--color-bg-subtle);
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
}
form .quote {
  margin-bottom: 8px;
}
</style>
