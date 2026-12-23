<script setup lang="ts">
import { nextTick, ref, watch, type UnwrapNestedRefs } from 'vue'
import { ArrowUp, Table2, Mail, ListChecks } from 'lucide-vue-next'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxIconBox, FxTag, FxTextField } from '~/components/ui/controls'
import { AI_MAX_PROMPT_LENGTH, type useDocumentAi } from './useDocumentAi'

const props = defineProps<{ chat: UnwrapNestedRefs<ReturnType<typeof useDocumentAi>['state']> }>()
const log = ref<HTMLElement>()
const samples = [
  { icon: Table2, text: 'Создай таблицу задач 4×3' },
  { icon: Mail, text: 'Напиши приглашение на встречу' },
  { icon: ListChecks, text: 'Составь повестку встречи' },
]
watch(
  () => props.chat.messages.length,
  async () => {
    await nextTick()
    if (log.value) log.value.scrollTop = log.value.scrollHeight
  },
  { immediate: true }
)
function handleEnter(event: KeyboardEvent) {
  if (event.isComposing || event.shiftKey) return
  event.preventDefault()
  props.chat.ask()
}
</script>
<template>
  <div ref="log" role="log" class="conversation">
    <div class="scope-row">
      <FxTag size="small" :bordered="false" type="info">{{ chat.scopeLabel }}</FxTag>
      <small v-if="chat.hasSelection && chat.capturedSelection?.text" class="quote-snippet">
        «{{ chat.capturedSelection.text.slice(0, 80) }}{{ chat.capturedSelection.text.length > 80 ? '…' : '' }}»
      </small>
    </div>
    <strong>Локальный режим · без ключа</strong>
    <p>
      Проверка команд без языковой модели. Доступны шаблоны, таблицы и текст в кавычках. Выделение
      можно сократить или перевести в верхний регистр.
    </p>
    <template v-if="!chat.messages.length">
      <FxButton
        v-for="sample in samples"
        :key="sample.text"
        secondary
        block
        @click="chat.prompt = sample.text"
      >
        <template #icon><FxIconBox :component="sample.icon" /></template>{{ sample.text }}
      </FxButton>
    </template>
    <div
      v-for="(line, index) in chat.messages"
      :key="index"
      class="message"
      :class="{ user: line.user }"
    >
      {{ line.text }}
    </div>
    <p v-if="chat.pending" role="status">Готовлю предложение…</p>
    <FxAlert v-if="chat.error" type="warning" role="alert">{{ chat.error }}</FxAlert>
    <div v-if="chat.proposal" class="proposal-box">
      <p class="proposal-hint">Предложение готово. Документ изменится только после подтверждения.</p>
      <p v-if="chat.proposal.tool === 'insert_table'" class="proposal-preview">
        {{ chat.proposal.headers.join(' · ') }}
      </p>
      <p v-else class="proposal-preview">{{ chat.proposal.text }}</p>
      <FxButton type="primary" block @click="chat.apply">{{
        chat.replacing ? 'Заменить выделение' : 'Вставить в документ'
      }}</FxButton>
    </div>
    <FxButton
      v-if="chat.proposal || chat.pending"
      block
      quaternary
      :aria-label="chat.proposal ? 'Отклонить предложение' : 'Отменить запрос'"
      @click="chat.discard"
      >Отмена</FxButton
    >
  </div>
  <form @submit.prevent="chat.ask">
    <FxTextField
      v-model:value="chat.prompt"
      type="textarea"
      :maxlength="AI_MAX_PROMPT_LENGTH"
      :input-props="{ 'aria-label': 'Запрос Vaulter AI' }"
      :autosize="{ maxRows: 6 }"
      placeholder="Какие изменения внести?"
      @keydown.enter.exact="handleEnter"
    />
    <FxButton
      circle
      attr-type="submit"
      type="primary"
      aria-label="Отправить запрос"
      :disabled="!chat.prompt.trim() || chat.prompt.length > AI_MAX_PROMPT_LENGTH || !!chat.proposal || chat.pending"
      :loading="chat.pending"
    >
      <template #icon><FxIconBox :component="ArrowUp" /></template>
    </FxButton>
  </form>
</template>
<style scoped>
.conversation {
  overflow: auto;
  flex: 1;
  padding: 18px 14px;
  line-height: 1.5;
}
.scope-row {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 4px;
  margin-bottom: 10px;
}
.quote-snippet {
  color: var(--color-text-muted);
  font-size: 12px;
  overflow-wrap: anywhere;
}
p {
  color: var(--color-text-muted);
  margin: 6px 0 16px;
}
.conversation :deep(.n-button) {
  margin-top: 8px;
}
.message {
  padding: 10px 12px;
  margin: 10px 0;
  border-radius: 12px;
  background: var(--color-bg-subtle);
  overflow-wrap: anywhere;
  white-space: pre-wrap;
}
.user {
  margin-left: 20px;
  background: color-mix(in srgb, var(--color-action-primary) 12%, transparent);
}
.proposal-box {
  margin-top: 12px;
  padding: 10px 12px;
  border: 1px solid var(--color-border);
  border-radius: 10px;
  background: var(--color-bg-subtle);
}
.proposal-hint {
  font-size: 12px;
  margin: 0 0 6px;
}
.proposal-preview {
  color: var(--color-text);
  margin: 0 0 8px;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  max-height: 160px;
  overflow-y: auto;
}
/* Reserve both lines before Naive UI measures the incoming prompt. */
form :deep(.n-input__textarea-mirror) {
  min-height: calc(2lh + 2 * var(--n-padding-vertical));
}
form {
  display: flex;
  padding: 12px;
  gap: 8px;
  align-items: flex-end;
  border-top: 1px solid var(--color-border);
}
</style>
