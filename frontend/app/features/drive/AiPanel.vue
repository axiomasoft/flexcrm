<script setup lang="ts">
import { nextTick, ref, watch, type UnwrapNestedRefs } from 'vue'
import { ArrowUp, Table2, Mail, ListChecks } from 'lucide-vue-next'
import FxButton from '~/components/ui/FxButton.vue'
import { FxIconBox, FxTextField } from '~/components/ui/controls'
import type { useDocumentAi } from './useDocumentAi'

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
</script>
<template>
  <div ref="log" role="log" class="conversation">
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
    <p v-if="chat.pending">Готовлю предложение…</p>
    <p v-if="chat.error" role="alert">{{ chat.error }}</p>
    <template v-if="chat.proposal">
      <p v-if="chat.proposal.tool === 'insert_table'">
        {{ chat.proposal.headers.join(' · ') }}
      </p>
      <FxButton type="primary" block @click="chat.apply">{{
        chat.replacing ? 'Заменить выделение' : 'Вставить в документ'
      }}</FxButton>
    </template>
    <FxButton v-if="chat.proposal || chat.pending" block quaternary @click="chat.discard"
      >Отмена</FxButton
    >
  </div>
  <form @submit.prevent="chat.ask">
    <FxTextField
      v-model:value="chat.prompt"
      type="textarea"
      :maxlength="2000"
      :input-props="{ 'aria-label': 'Запрос Vaulter AI' }"
      :autosize="{ minRows: 2, maxRows: 6 }"
      placeholder="Напишите запрос…"
      @keydown.enter.exact.prevent="chat.ask"
    />
    <FxButton
      circle
      attr-type="submit"
      type="primary"
      aria-label="Отправить запрос"
      :disabled="!chat.prompt.trim() || !!chat.proposal"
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
form {
  display: flex;
  padding: 12px;
  gap: 8px;
  align-items: flex-end;
  border-top: 1px solid var(--color-border);
}
</style>
