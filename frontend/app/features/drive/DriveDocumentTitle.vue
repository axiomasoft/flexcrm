<script setup lang="ts">
import { ref } from 'vue'
import { FxIconBox, FxTextField, FxText, type InputInst } from '~/components/ui/controls'
import { Pencil } from 'lucide-vue-next'

const props = defineProps<{
  name: string
  sequence: number
  rename: (name: string, sequence: number) => Promise<void>
}>()

const input = ref<InputInst>()
const draft = ref<string>()
const saving = ref(false)
const error = ref('')
let original: string
let sequence: number

function edit() {
  original = props.name
  sequence = props.sequence
  draft.value ??= original
  input.value?.select()
}

defineExpose({ focus: () => input.value?.focus() })

function cancel() {
  draft.value = undefined
  error.value = ''
  input.value?.blur()
}

function onKeydown(event: KeyboardEvent) {
  if (event.isComposing || (event.key !== 'Enter' && event.key !== 'Escape')) return
  event.preventDefault()
  if (event.key === 'Escape') cancel()
  else input.value?.blur()
}

async function save() {
  if (draft.value === undefined || saving.value) return
  const name = draft.value.trim()
  if (!name || name === original || name === props.name) {
    cancel()
    return
  }
  saving.value = true
  try {
    await props.rename(name, sequence)
    draft.value = undefined
    error.value = ''
  } catch (e) {
    error.value = e instanceof Error ? e.message : 'Не удалось сохранить название.'
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="document-title">
    <FxTextField
      ref="input"
      :value="draft ?? name"
      :input-props="{ 'aria-label': 'Название документа', title: 'Переименовать документ' }"
      :maxlength="180"
      :readonly="saving"
      :loading="saving"
      :status="error ? 'error' : undefined"
      :bordered="false"
      autosize
      size="medium"
      @focus="edit"
      @update:value="draft = $event"
      @keydown="onKeydown"
      @blur="save"
    >
      <template #suffix><FxIconBox v-if="!saving" :component="Pencil" :size="16" /></template>
    </FxTextField>
    <FxText v-if="error" style="display: block" role="alert" type="error">{{ error }}</FxText>
  </div>
</template>
<style scoped>
.document-title {
  flex: 1;
  min-width: 0;
  max-width: 640px;
}
.document-title .n-input {
  max-width: 100%;
  min-width: min(160px, 100%);
  background: transparent;
  color: var(--color-text);
  font-size: 16px;
  font-weight: 600;
  letter-spacing: normal;
}
.document-title :deep(input:not(:focus)) {
  text-overflow: ellipsis;
}
.document-title .n-input:is(:hover, :focus-within) {
  background: var(--color-bg-elevated);
  box-shadow: inset 0 0 0 1px var(--color-border);
}
.document-title .n-input:focus-within {
  box-shadow: inset 0 0 0 1px var(--color-action-primary);
}
</style>
