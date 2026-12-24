<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch, type UnwrapNestedRefs } from 'vue'
import {
  Archive,
  ArchiveRestore,
  ArrowUp,
  History,
  ListChecks,
  Mail,
  Pencil,
  Pin,
  Plus,
  ShieldAlert,
  Table2,
  Trash2,
  X,
} from 'lucide-vue-next'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxIconBox, FxModal, FxSelect, FxTag, FxTextField } from '~/components/ui/controls'
import { AI_MAX_PROMPT_LENGTH, type AiChatLine, type useDocumentAi } from './useDocumentAi'

const props = defineProps<{ chat: UnwrapNestedRefs<ReturnType<typeof useDocumentAi>['state']> }>()
const log = ref<HTMLElement>()
const showRules = ref(false)
const newRuleText = ref('')
const renaming = ref(false)
const renameDraft = ref('')
const confirmDeleteOpen = ref(false)

const samples = [
  { icon: Table2, text: 'Создай таблицу задач 4×3' },
  { icon: Mail, text: 'Напиши приглашение на встречу' },
  { icon: ListChecks, text: 'Составь повестку встречи' },
]

const threadOptions = computed(() => [
  { value: '', label: 'Новый диалог (черновик)' },
  ...props.chat.sessions.map((s) => ({
    value: s.session_id,
    label: s.title || 'Новый диалог',
  })),
])

const providerOptions = computed(() =>
  props.chat.providers.map((p) => ({
    value: p.id,
    label: p.available ? p.label : `${p.label} (недоступен)`,
    disabled: !p.available,
  })),
)

const activeProviderMeta = computed(() =>
  props.chat.providers.find((p) => p.id === props.chat.selectedProvider) ?? null,
)

onMounted(() => {
  if (props.chat.persistent) {
    void props.chat.loadThreadList()
  }
})

const unread = ref(false)

function jumpToLatest() {
  if (log.value) log.value.scrollTop = log.value.scrollHeight
  unread.value = false
}

watch(() => props.chat.sessionId, () => {
  newRuleText.value = ''
  renameDraft.value = ''
  renaming.value = false
  confirmDeleteOpen.value = false
  showRules.value = false
  unread.value = false
})

watch(() => props.chat.messages, async (lines, previous) => {
  const view = log.value
  const height = view?.scrollHeight ?? 0
  const top = view?.scrollTop ?? 0
  const nearEnd = !view || height - top - view.clientHeight < 48
  const prepended = previous?.length && lines.length > previous.length
    && lines.at(-1)?.id === previous.at(-1)?.id
  await nextTick()
  if (view && prepended) view.scrollTop = top + view.scrollHeight - height
  else if (!previous?.length || nearEnd) jumpToLatest()
  else if (lines.at(-1)?.id !== previous.at(-1)?.id) unread.value = true
}, { immediate: true })

function handleEnter(event: KeyboardEvent) {
  if (event.isComposing || event.shiftKey) return
  event.preventDefault()
  props.chat.ask()
}

function onSelectThread(value: string) {
  if (!value) {
    props.chat.startNewThread()
    return
  }
  void props.chat.switchSession(value)
}

function beginRename() {
  if (!props.chat.sessionId) return
  renameDraft.value = props.chat.sessionTitle
  renaming.value = true
}

async function saveRename() {
  const next = renameDraft.value.trim()
  if (next && props.chat.sessionId) {
    await props.chat.renameThread(next)
  }
  if (!props.chat.error) renaming.value = false
}

async function submitRule() {
  const body = newRuleText.value.trim()
  if (!body) return
  await props.chat.addRule(body)
  if (!props.chat.error) newRuleText.value = ''
}

async function confirmDelete() {
  confirmDeleteOpen.value = false
  await props.chat.deleteThread()
}

function isApplied(line: AiChatLine): boolean {
  return Boolean(line.applied_revision_id || (line.proposal && (line.proposal as { status?: string }).status === 'applied'))
}
</script>

<template>
  <div v-if="chat.persistent" class="ai-threads-bar" data-testid="ai-threads-bar">
    <div class="ai-threads-row">
      <FxSelect
        size="small"
        :value="chat.sessionId ?? ''"
        :options="threadOptions"
        placeholder="Мои диалоги"
        aria-label="Мои диалоги"
        style="flex: 1; min-width: 0"
        @update:value="onSelectThread"
      />
      <FxButton size="small" quaternary title="Новый диалог" aria-label="Новый диалог" @click="chat.startNewThread">
        <template #icon><FxIconBox :component="Plus" :size="14" /></template>
      </FxButton>
      <FxButton
        size="small"
        :type="chat.showArchived ? 'primary' : 'default'"
        quaternary
        :title="chat.showArchived ? 'Показать активные' : 'Архив диалогов'"
        aria-label="Архив диалогов"
        @click="chat.showArchived = !chat.showArchived"
      >
        <template #icon><FxIconBox :component="Archive" :size="14" /></template>
      </FxButton>
    </div>

    <FxButton v-if="chat.hasMoreSessions" size="tiny" @click="chat.loadMoreSessions">Ещё диалоги</FxButton>
    <div v-if="chat.sessionId && !renaming" class="ai-thread-actions">
      <FxButton size="tiny" quaternary @click="beginRename">
        <template #icon><FxIconBox :component="Pencil" :size="12" /></template>
        Переименовать
      </FxButton>
      <FxButton v-if="!chat.archived" size="tiny" quaternary @click="chat.archiveThread">
        <template #icon><FxIconBox :component="Archive" :size="12" /></template>
        В архив
      </FxButton>
      <FxButton v-else size="tiny" quaternary @click="chat.unarchiveThread">
        <template #icon><FxIconBox :component="ArchiveRestore" :size="12" /></template>
        Вернуть
      </FxButton>
      <FxButton size="tiny" quaternary type="error" data-action="delete-thread" @click="confirmDeleteOpen = true">
        <template #icon><FxIconBox :component="Trash2" :size="12" /></template>
        Удалить
      </FxButton>
    </div>

    <form v-if="renaming" class="ai-rename-form" @submit.prevent="saveRename">
      <FxTextField v-model:value="renameDraft" size="small" placeholder="Название диалога" @keydown.esc="renaming = false" />
      <FxButton size="small" type="primary" attr-type="submit">Ок</FxButton>
      <FxButton size="small" quaternary @click="renaming = false">
        <template #icon><FxIconBox :component="X" :size="13" /></template>
      </FxButton>
    </form>

    <div class="ai-meta-row">
      <FxButton size="tiny" secondary data-action="toggle-rules" @click="showRules = !showRules">
        <template #icon><FxIconBox :component="Pin" :size="12" /></template>
        Условия работы ({{ chat.rules.length }})
      </FxButton>
      <FxSelect
        v-if="providerOptions.length"
        size="tiny"
        :value="chat.selectedProvider"
        :options="providerOptions"
        aria-label="Режим модели"
        style="max-width: 190px"
        @update:value="(val: string) => {
          const p = chat.providers.find(item => item.id === val)
          if (p) chat.selectProvider(p.id, p.model, p.recipient ?? null, !p.external)
        }"
      />
    </div>

    <div v-if="showRules" class="ai-rules-box" data-testid="ai-rules-box">
      <div v-if="chat.rules.length" class="ai-rules-list">
        <div v-for="rule in chat.rules" :key="rule.rule_id" class="ai-rule-item">
          <span :class="{ unpinned: !rule.pinned }">{{ rule.body }}</span>
          <div class="ai-rule-btns">
            <FxButton size="tiny" quaternary :title="rule.pinned ? 'Открепить' : 'Закрепить'" @click="chat.updateRule(rule.rule_id, { pinned: !rule.pinned })">
              <template #icon><FxIconBox :component="Pin" :size="11" /></template>
            </FxButton>
            <FxButton size="tiny" quaternary @click="chat.deleteRule(rule.rule_id)">
              <template #icon><FxIconBox :component="X" :size="11" /></template>
            </FxButton>
          </div>
        </div>
      </div>
      <form class="ai-rule-form" @submit.prevent="submitRule">
        <FxTextField v-model:value="newRuleText" size="small" placeholder="Например: Сохраняй суммы" aria-label="Новое условие работы" />
        <FxButton size="small" type="primary" attr-type="submit" :disabled="!newRuleText.trim()">Добавить</FxButton>
      </form>
    </div>

    <div v-if="activeProviderMeta?.external && chat.requiresReconsent" class="ai-consent-note" role="status">
      <ShieldAlert :size="14" />
      <span>{{ activeProviderMeta.disclosure }}</span>
      <FxButton size="tiny" type="primary" @click="chat.grantProviderConsent(activeProviderMeta.recipient ?? 'external')">Согласен</FxButton>
    </div>
  </div>

  <div ref="log" role="log" aria-live="polite" class="conversation">
    <div class="scope-row">
      <FxTag size="small" :bordered="false" type="info">{{ chat.scopeLabel }}</FxTag>
      <small v-if="chat.hasSelection && chat.capturedSelection?.text" class="quote-snippet">
        «{{ chat.capturedSelection.text.slice(0, 80) }}{{ chat.capturedSelection.text.length > 80 ? '…' : '' }}»
      </small>
    </div>

    <small v-if="chat.persistent && chat.selectedProvider === 'local'">Локальный режим · {{ chat.selectedModel }} · без отправки вовне</small>
    <template v-if="!chat.persistent">
      <strong>Локальный режим · без ключа</strong>
      <p>
        Проверка команд без языковой модели. Доступны шаблоны, таблицы и текст в кавычках. Выделение
        можно сократить или перевести в верхний регистр.
      </p>
    </template>

    <FxButton v-if="chat.hasOlder" size="tiny" quaternary block :loading="chat.loadingOlder" @click="chat.loadOlder">
      Загрузить ранние сообщения
    </FxButton>

    <template v-if="!chat.messages.length">
      <p class="ai-empty-hint">
        Диалог создаётся при первой отправке сообщения и виден только вам.
      </p>
      <FxButton
        v-for="sample in samples"
        :key="sample.text"
        secondary
        block
        @click="chat.syncDraft(sample.text)"
      >
        <template #icon><FxIconBox :component="sample.icon" /></template>{{ sample.text }}
      </FxButton>
    </template>

    <div
      v-for="(line, index) in chat.messages"
      :key="line.id || index"
      class="message"
      :class="{ user: line.user }"
    >
      <div>{{ line.text }}</div>
      <div v-if="!line.user && (isApplied(line) || line.usage)" class="message-meta">
        <small v-if="line.model">{{ line.model }}</small>
        <small v-if="line.usage?.input_tokens">· {{ line.usage.input_tokens }}→{{ line.usage.output_tokens ?? 0 }} ток.</small>
        <FxButton
          v-if="line.applied_revision_id"
          size="tiny"
          quaternary
          data-action="show-ai-edit-in-history"
          @click="chat.openHistoryForMessage(line)"
        >
          <template #icon><FxIconBox :component="History" :size="12" /></template>
          Показать правку
        </FxButton>
        <small v-else-if="isApplied(line)">Ссылка появится после сохранения редакции</small>
      </div>
    </div>

    <p v-if="chat.pending" role="status">Готовлю предложение…</p>
    <FxAlert v-if="chat.error" type="warning" role="alert">{{ chat.error }}</FxAlert>
    <div v-if="chat.proposal" class="proposal-box" data-testid="ai-proposal-box">
      <p class="proposal-hint">Предложение готово. Документ изменится только после подтверждения.</p>
      <p v-if="chat.proposal.tool === 'insert_table'" class="proposal-preview">
        {{ chat.proposal.headers.join(' · ') }}
      </p>
      <p v-else class="proposal-preview">{{ chat.proposal.text }}</p>
      <FxButton type="primary" block data-action="apply-ai-proposal" @click="chat.apply">{{
        chat.replacing ? 'Заменить выделение' : 'Вставить в документ'
      }}</FxButton>
    </div>
    <FxButton
      v-if="chat.proposal || chat.pending"
      block
      quaternary
      :aria-label="chat.proposal ? 'Отклонить предложение' : 'Отменить запрос'"
      @click="chat.discard()"
    >
      Отмена
    </FxButton>
  </div>

  <FxButton v-if="unread" size="tiny" @click="jumpToLatest">К новому ответу</FxButton>
  <form class="ai-composer" @submit.prevent="chat.ask">
    <FxTextField
      :value="chat.prompt"
      type="textarea"
      :maxlength="AI_MAX_PROMPT_LENGTH"
      :input-props="{ 'aria-label': 'Запрос Vaulter AI' }"
      :autosize="{ maxRows: 6 }"
      placeholder="Какие изменения внести?"
      @update:value="chat.syncDraft"
      @keydown.enter.exact="handleEnter"
    />
    <FxButton
      circle
      attr-type="submit"
      type="primary"
      aria-label="Отправить запрос"
      :disabled="chat.archived || !chat.prompt.trim() || chat.prompt.length > AI_MAX_PROMPT_LENGTH || !!chat.proposal || chat.pending"
      :loading="chat.pending"
    >
      <template #icon><FxIconBox :component="ArrowUp" /></template>
    </FxButton>
  </form>

  <FxModal v-model:show="confirmDeleteOpen" preset="dialog" title="Удалить диалог?" negative-text="Отмена" positive-text="Удалить" @positive-click="confirmDelete">
    Переписка, условия работы и сводка этого диалога будут удалены без возможности восстановления. Правки, уже внесённые в документ, сохранятся.
  </FxModal>
</template>

<style scoped>
.ai-threads-bar {
  display: grid;
  gap: 8px;
  padding: 10px 12px;
  border-bottom: 1px solid var(--color-border);
  background: var(--color-bg-subtle);
}
.ai-threads-row {
  display: flex;
  gap: 6px;
  align-items: center;
}
.ai-thread-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}
.ai-rename-form,
.ai-rule-form {
  display: flex;
  gap: 6px;
  align-items: center;
}
.ai-meta-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.ai-rules-box {
  display: grid;
  gap: 6px;
  padding: 8px;
  border-radius: 8px;
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
}
.ai-rules-list {
  display: grid;
  gap: 4px;
}
.ai-rule-item {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 6px;
  font-size: 12px;
}
.ai-rule-item .unpinned {
  opacity: 0.65;
}
.ai-rule-btns {
  display: flex;
  gap: 2px;
}
.ai-consent-note {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 11px;
  padding: 6px 8px;
  border-radius: 6px;
  background: color-mix(in srgb, var(--color-warning, #d97706) 14%, transparent);
}
.conversation {
  overflow: auto;
  flex: 1;
  padding: 14px;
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
.ai-empty-hint {
  font-size: 12px;
  color: var(--color-text-muted);
  margin: 4px 0 10px;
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
  font-size: 13px;
}
.message-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  margin-top: 6px;
  font-size: 11px;
  color: var(--color-text-muted);
}
.message-meta :deep(.n-button) {
  margin-top: 0;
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
  color: var(--color-text-muted);
  margin: 0 0 6px;
}
.proposal-preview {
  color: var(--color-text);
  margin: 0 0 8px;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  max-height: 160px;
  overflow-y: auto;
  font-size: 13px;
}
.ai-composer :deep(.n-input__textarea-mirror) {
  min-height: calc(2lh + 2 * var(--n-padding-vertical));
}
.ai-composer {
  display: flex;
  padding: 12px;
  gap: 8px;
  align-items: flex-end;
  border-top: 1px solid var(--color-border);
}
</style>
