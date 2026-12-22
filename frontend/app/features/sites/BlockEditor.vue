<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import {
  ALLOWED_BLOCK_TYPES,
  cloneBlocks,
  createBlockId,
  createDefaultBlockProps,
  formatPageLabel,
  getAffectedPagesForSharedBlock,
  getBlockSharedKey,
  getBlockTypeLabel,
  isBlockHidden,
  isValidUuid,
  validateSafeUrl,
  type SiteBlock,
  type SiteBlockType,
  type SitePageSummary,
} from './sitesRequest'

export type { SiteBlock }

const props = withDefaults(defineProps<{
  modelValue: SiteBlock[]
  readonly?: boolean
  selectedId?: string | null
  pages?: SitePageSummary[]
  activePageId?: string
  compact?: boolean
  canUndo?: boolean
  canRedo?: boolean
}>(), {
  readonly: false,
  selectedId: null,
  pages: () => [],
  activePageId: '',
  compact: false,
  canUndo: false,
  canRedo: false,
})

const emit = defineEmits<{
  'update:modelValue': [SiteBlock[]]
  'update:selectedId': [string | null]
  undo: []
  redo: []
}>()

const internalSelectedId = ref<string | null>(props.selectedId)
const blockItemEls = new Map<string, HTMLElement>()
const inspectorOpenOnCompact = ref(false)

const blocks = computed(() => props.modelValue)
const activeSelectedId = computed(() =>
  props.selectedId !== null ? props.selectedId : internalSelectedId.value,
)
const selectedIndex = computed(() =>
  blocks.value.findIndex((block) => block.id === activeSelectedId.value),
)
const selectedBlock = computed(() =>
  selectedIndex.value >= 0 ? blocks.value[selectedIndex.value] ?? null : null,
)
const showInspector = computed(() =>
  selectedBlock.value !== null && (!props.compact || inspectorOpenOnCompact.value),
)

const selectedSharedKey = computed(() =>
  selectedBlock.value ? getBlockSharedKey(selectedBlock.value) : '',
)
const affectedPages = computed(() => {
  if (!selectedSharedKey.value) return []
  return getAffectedPagesForSharedBlock(
    selectedSharedKey.value,
    props.pages,
    props.activePageId,
    blocks.value,
  )
})

const selectedUrlError = computed(() => {
  const block = selectedBlock.value
  if (!block || block.type !== 'button') return null
  const raw = block.props.ctaUrl
  if (typeof raw !== 'string' || !raw.trim()) return null
  return validateSafeUrl(raw)
})

const selectedAssetError = computed(() => {
  const block = selectedBlock.value
  if (!block || block.type !== 'image') return null
  const raw = block.props.assetRef
  if (typeof raw !== 'string' || !raw.trim()) return null
  return isValidUuid(raw) ? null : 'Введите корректный UUID файла из Vaulter.'
})

const selectedTextError = computed(() => {
  const block = selectedBlock.value
  if (!block) return null
  for (const key of ['heading', 'text', 'label', 'alt', 'formKey', 'sharedKey']) {
    const val = block.props[key]
    if (typeof val === 'string' && /[<>]/.test(val)) {
      return `Поле «${key}» не должно содержать символы < или >.`
    }
  }
  return null
})

function setBlockItemRef(id: string, el: unknown) {
  if (el instanceof HTMLElement) {
    blockItemEls.set(id, el)
  } else {
    blockItemEls.delete(id)
  }
}

function selectBlock(id: string | null) {
  internalSelectedId.value = id
  emit('update:selectedId', id)
  if (id !== null && props.compact) {
    inspectorOpenOnCompact.value = true
  } else if (id === null) {
    inspectorOpenOnCompact.value = false
  }
}

function closeInspector() {
  inspectorOpenOnCompact.value = false
  if (props.compact) {
    const id = activeSelectedId.value
    if (id) {
      nextTick(() => blockItemEls.get(id)?.focus())
    }
  }
}

function emitBlocks(next: SiteBlock[]) {
  emit('update:modelValue', next)
}

function add(type: SiteBlockType) {
  if (props.readonly) return
  const block: SiteBlock = {
    id: createBlockId(),
    type,
    props: createDefaultBlockProps(type),
  }
  emitBlocks([...cloneBlocks(props.modelValue), block])
  selectBlock(block.id)
}

function duplicate(index: number) {
  if (props.readonly) return
  const source = props.modelValue[index]
  if (!source) return
  const next = cloneBlocks(props.modelValue)
  const copy: SiteBlock = {
    id: createBlockId(),
    type: source.type,
    props: cloneBlocks([source])[0]!.props,
  }
  next.splice(index + 1, 0, copy)
  emitBlocks(next)
  selectBlock(copy.id)
}

function remove(index: number) {
  if (props.readonly) return
  const removed = props.modelValue[index]
  if (!removed) return
  const next = cloneBlocks(props.modelValue.filter((_, i) => i !== index))
  emitBlocks(next)
  if (activeSelectedId.value === removed.id) {
    const fallback = next[Math.min(index, next.length - 1)]?.id ?? null
    selectBlock(fallback)
  }
}

function move(index: number, direction: -1 | 1, keepFocus = false) {
  if (props.readonly) return
  const next = cloneBlocks(props.modelValue)
  const target = index + direction
  if (target < 0 || target >= next.length) return
  const movedId = next[index]!.id
  const current = next[index]!
  next[index] = next[target]!
  next[target] = current
  emitBlocks(next)
  if (keepFocus) {
    nextTick(() => blockItemEls.get(movedId)?.focus())
  }
}

function toggleHidden(index: number) {
  if (props.readonly) return
  const next = cloneBlocks(props.modelValue)
  const target = next[index]
  if (!target) return
  target.props = {
    ...target.props,
    hidden: !isBlockHidden(target),
  }
  emitBlocks(next)
}

function updateSelectedProp(key: string, value: unknown) {
  if (props.readonly || selectedIndex.value < 0) return
  const next = cloneBlocks(props.modelValue)
  const target = next[selectedIndex.value]
  if (!target) return
  const nextProps = { ...target.props }
  if (value === undefined || value === null || (typeof value === 'string' && value === '' && key === 'assetRef')) {
    delete nextProps[key]
  } else {
    nextProps[key] = value
  }
  target.props = nextProps
  emitBlocks(next)
}

function readStringProp(block: SiteBlock, key: string): string {
  const val = block.props[key]
  return typeof val === 'string' ? val : ''
}

function getBlockSummary(block: SiteBlock): string {
  for (const key of ['heading', 'text', 'label', 'alt', 'formKey']) {
    const val = block.props[key]
    if (typeof val === 'string' && val.trim()) {
      return val.trim().slice(0, 60)
    }
  }
  if (block.type === 'spacer') return `Отступ (${String(block.props.size ?? 'md')})`
  return 'Без содержимого'
}

function onBlockKeydown(event: KeyboardEvent, index: number, block: SiteBlock) {
  if (event.target !== event.currentTarget) return
  if (event.altKey && event.key === 'ArrowUp') {
    event.preventDefault()
    move(index, -1, true)
    return
  }
  if (event.altKey && event.key === 'ArrowDown') {
    event.preventDefault()
    move(index, 1, true)
    return
  }
  if (event.key === 'Enter' || event.key === ' ') {
    event.preventDefault()
    selectBlock(block.id)
    return
  }
  if (event.key === 'Delete' && !props.readonly) {
    event.preventDefault()
    remove(index)
  }
}

function onInspectorKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape' && props.compact) {
    event.preventDefault()
    closeInspector()
  }
}
</script>

<template>
  <section class="block-editor" :data-compact="compact ? 'true' : 'false'" aria-label="Редактор блоков">
    <div class="block-editor-header">
      <div class="block-toolbar" role="toolbar" aria-label="Библиотека блоков">
        <button
          v-for="type in ALLOWED_BLOCK_TYPES"
          :key="type"
          :disabled="readonly"
          :data-add-block="type"
          type="button"
          class="toolbar-btn"
          @click="add(type)"
        >
          Добавить {{ type }}
        </button>
      </div>
      <div v-if="canUndo || canRedo" class="history-controls" aria-label="История изменений">
        <button type="button" class="toolbar-btn" :disabled="readonly || !canUndo" @click="emit('undo')">
          Отменить
        </button>
        <button type="button" class="toolbar-btn" :disabled="readonly || !canRedo" @click="emit('redo')">
          Повторить
        </button>
      </div>
    </div>

    <div class="block-editor-body">
      <div class="block-list-pane">
        <p v-if="blocks.length === 0" class="block-empty" role="status">
          Блоков пока нет. Выберите блок из библиотеки выше.
        </p>
        <ol v-else class="block-list" aria-label="Структура страницы">
          <li
            v-for="(block, index) in blocks"
            :key="block.id"
            :ref="(el) => setBlockItemRef(block.id, el)"
            :data-block-id="block.id"
            :data-block-type="block.type"
            :data-hidden="isBlockHidden(block) ? 'true' : 'false'"
            :data-shared="getBlockSharedKey(block) ? 'true' : 'false'"
            :class="[
              'block-item',
              { 'is-selected': activeSelectedId === block.id, 'is-hidden': isBlockHidden(block) },
            ]"
            tabindex="0"
            @click="selectBlock(block.id)"
            @keydown="(event) => onBlockKeydown(event, index, block)"
          >
            <div class="block-item-main">
              <strong class="block-type">{{ block.type }}</strong>
              <span class="block-summary">{{ getBlockSummary(block) }}</span>
              <span v-if="getBlockSharedKey(block)" class="block-badge block-badge--shared">
                Общий: {{ getBlockSharedKey(block) }}
              </span>
              <span v-if="isBlockHidden(block)" class="block-badge block-badge--hidden">
                Скрыт
              </span>
            </div>
            <div class="block-item-actions" @click.stop>
              <button
                type="button"
                class="action-btn"
                :aria-label="`Переместить блок ${block.type} вверх`"
                :disabled="readonly || index === 0"
                @click="move(index, -1, true)"
              >
                ↑
              </button>
              <button
                type="button"
                class="action-btn"
                :aria-label="`Переместить блок ${block.type} вниз`"
                :disabled="readonly || index === blocks.length - 1"
                @click="move(index, 1, true)"
              >
                ↓
              </button>
              <button
                type="button"
                class="action-btn"
                :aria-label="`Копировать блок ${block.type}`"
                :disabled="readonly"
                @click="duplicate(index)"
              >
                Копия
              </button>
              <button
                type="button"
                class="action-btn"
                :aria-label="`${isBlockHidden(block) ? 'Показать' : 'Скрыть'} блок ${block.type}`"
                :disabled="readonly"
                @click="toggleHidden(index)"
              >
                {{ isBlockHidden(block) ? 'Показать' : 'Скрыть' }}
              </button>
              <button
                type="button"
                class="action-btn action-btn--danger"
                :aria-label="`Удалить блок ${block.type}`"
                :disabled="readonly"
                @click="remove(index)"
              >
                Удалить
              </button>
            </div>
          </li>
        </ol>
        <p class="block-hint">
          Клавиатура: выберите блок и нажмите Alt+↑ / Alt+↓ для изменения порядка, Delete для удаления.
        </p>
      </div>

      <aside
        v-if="showInspector && selectedBlock"
        class="block-inspector"
        aria-label="Свойства выделенного блока"
        @keydown="onInspectorKeydown"
      >
        <div class="inspector-header">
          <h3>Свойства: {{ getBlockTypeLabel(selectedBlock.type) }}</h3>
          <button
            v-if="compact"
            type="button"
            class="action-btn"
            @click="closeInspector"
          >
            Закрыть свойства
          </button>
        </div>

        <div class="inspector-fields">
          <label v-if="['hero', 'columns', 'form'].includes(selectedBlock.type)" class="field">
            Заголовок
            <input
              type="text"
              :value="readStringProp(selectedBlock, 'heading')"
              :disabled="readonly"
              aria-label="Заголовок блока"
              @input="updateSelectedProp('heading', ($event.target as HTMLInputElement).value)"
            />
          </label>

          <label v-if="['hero', 'text'].includes(selectedBlock.type)" class="field">
            Текст блока
            <textarea
              rows="3"
              :value="readStringProp(selectedBlock, 'text')"
              :disabled="readonly"
              aria-label="Текст блока"
              @input="updateSelectedProp('text', ($event.target as HTMLTextAreaElement).value)"
            />
          </label>

          <template v-if="selectedBlock.type === 'button'">
            <label class="field">
              Текст кнопки
              <input
                type="text"
                :value="readStringProp(selectedBlock, 'label')"
                :disabled="readonly"
                aria-label="Текст кнопки"
                @input="updateSelectedProp('label', ($event.target as HTMLInputElement).value)"
              />
            </label>
            <label class="field">
              Ссылка кнопки (https://, /путь или #якорь)
              <input
                type="text"
                :value="readStringProp(selectedBlock, 'ctaUrl')"
                :disabled="readonly"
                aria-label="Ссылка кнопки"
                placeholder="/contact"
                @input="updateSelectedProp('ctaUrl', ($event.target as HTMLInputElement).value)"
              />
            </label>
            <p v-if="selectedUrlError" class="field-error" role="alert">{{ selectedUrlError }}</p>
          </template>

          <template v-if="selectedBlock.type === 'image'">
            <label class="field">
              Ссылка на файл Vaulter (UUID)
              <input
                type="text"
                :value="readStringProp(selectedBlock, 'assetRef')"
                :disabled="readonly"
                aria-label="UUID изображения Vaulter"
                placeholder="0193f1a0-0000-7000-8000-000000000000"
                @input="updateSelectedProp('assetRef', ($event.target as HTMLInputElement).value)"
              />
            </label>
            <p v-if="selectedAssetError" class="field-error" role="alert">{{ selectedAssetError }}</p>
            <label class="field">
              Альтернативный текст
              <input
                type="text"
                :value="readStringProp(selectedBlock, 'alt')"
                :disabled="readonly"
                aria-label="Альтернативный текст изображения"
                @input="updateSelectedProp('alt', ($event.target as HTMLInputElement).value)"
              />
            </label>
          </template>

          <label v-if="selectedBlock.type === 'form'" class="field">
            Ключ формы CRM
            <input
              type="text"
              :value="readStringProp(selectedBlock, 'formKey')"
              :disabled="readonly"
              aria-label="Ключ формы CRM"
              placeholder="lead-form"
              @input="updateSelectedProp('formKey', ($event.target as HTMLInputElement).value)"
            />
          </label>

          <label v-if="selectedBlock.type === 'spacer'" class="field">
            Размер отступа
            <select
              :value="readStringProp(selectedBlock, 'size') || 'md'"
              :disabled="readonly"
              aria-label="Размер отступа"
              @change="updateSelectedProp('size', ($event.target as HTMLSelectElement).value)"
            >
              <option value="sm">Малый</option>
              <option value="md">Средний</option>
              <option value="lg">Большой</option>
            </select>
          </label>

          <label class="checkbox-field">
            <input
              type="checkbox"
              :checked="isBlockHidden(selectedBlock)"
              :disabled="readonly"
              @change="updateSelectedProp('hidden', ($event.target as HTMLInputElement).checked)"
            />
            Скрыть блок на странице
          </label>

          <label class="checkbox-field">
            <input
              type="checkbox"
              :checked="selectedBlock.props.shared === true"
              :disabled="readonly"
              @change="updateSelectedProp('shared', ($event.target as HTMLInputElement).checked)"
            />
            Общий блок для нескольких страниц
          </label>

          <label v-if="selectedBlock.props.shared === true" class="field">
            Ключ общей области
            <input
              type="text"
              :value="readStringProp(selectedBlock, 'sharedKey')"
              :disabled="readonly"
              aria-label="Ключ общей области"
              placeholder="main-menu"
              @input="updateSelectedProp('sharedKey', ($event.target as HTMLInputElement).value)"
            />
          </label>

          <div v-if="selectedSharedKey && affectedPages.length > 0" class="shared-impact" role="status">
            <strong>Затронутые страницы ({{ affectedPages.length }}):</strong>
            <ul>
              <li v-for="page in affectedPages" :key="page.id">{{ formatPageLabel(page) }}</li>
            </ul>
          </div>

          <p v-if="selectedTextError" class="field-error" role="alert">{{ selectedTextError }}</p>
        </div>

        <p class="ai-boundary-note">
          Генерация сайта ИИ отложена и не выполняется из редактора блоков.
        </p>
      </aside>
    </div>
  </section>
</template>

<style scoped>
.block-editor {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm, 0.75rem);
}

.block-editor-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--spacing-sm, 0.75rem);
}

.block-toolbar,
.history-controls {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs, 0.375rem);
}

.toolbar-btn,
.action-btn {
  border: 1px solid var(--color-border, #d0d7de);
  background: var(--color-surface, #ffffff);
  color: var(--color-text, #1f2328);
  border-radius: var(--radius-sm, 6px);
  padding: 0.3rem 0.6rem;
  font-size: var(--text-xs, 0.75rem);
  cursor: pointer;
}

.toolbar-btn:disabled,
.action-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.action-btn--danger {
  color: var(--color-error, #cf222e);
}

.block-editor-body {
  display: grid;
  grid-template-columns: minmax(0, 1.4fr) minmax(240px, 1fr);
  gap: var(--spacing-md, 1rem);
  align-items: start;
}

.block-editor[data-compact='true'] .block-editor-body {
  grid-template-columns: 1fr;
}

.block-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs, 0.375rem);
}

.block-item {
  border: 1px solid var(--color-border, #d0d7de);
  background: var(--color-surface, #ffffff);
  border-radius: var(--radius-sm, 6px);
  padding: 0.5rem 0.65rem;
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--spacing-xs, 0.375rem);
  cursor: pointer;
}

.block-item.is-selected {
  border-color: var(--color-text, #0969da);
  box-shadow: 0 0 0 1px var(--color-text, #0969da);
}

.block-item.is-hidden {
  opacity: 0.65;
  border-style: dashed;
}

.block-item-main {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.4rem;
  min-width: 0;
}

.block-type {
  font-size: var(--text-xs, 0.75rem);
  text-transform: uppercase;
}

.block-summary {
  color: var(--color-text-muted, #59636e);
  font-size: var(--text-sm, 0.875rem);
}

.block-badge {
  font-size: 0.7rem;
  padding: 0.1rem 0.4rem;
  border-radius: 999px;
  border: 1px solid var(--color-border, #d0d7de);
}

.block-badge--shared {
  background: var(--color-surface-muted, #f6f8fa);
}

.block-badge--hidden {
  background: var(--color-warning-subtle, #fff8c5);
  border-color: var(--color-warning, #d4a72c);
}

.block-item-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.25rem;
}

.block-empty,
.block-hint,
.ai-boundary-note {
  margin: 0;
  color: var(--color-text-muted, #59636e);
  font-size: var(--text-xs, 0.75rem);
}

.block-inspector {
  border: 1px solid var(--color-border, #d0d7de);
  background: var(--color-surface, #ffffff);
  border-radius: var(--radius-md, 8px);
  padding: var(--spacing-sm, 0.75rem);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm, 0.75rem);
}

.inspector-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 0.5rem;
}

.inspector-header h3 {
  margin: 0;
  font-size: var(--text-sm, 0.875rem);
}

.inspector-fields {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.field {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  font-size: var(--text-xs, 0.75rem);
}

.field input,
.field textarea,
.field select {
  border: 1px solid var(--color-border, #d0d7de);
  background: var(--color-surface, #ffffff);
  color: var(--color-text, #1f2328);
  border-radius: var(--radius-sm, 6px);
  padding: 0.35rem 0.5rem;
  font-size: var(--text-sm, 0.875rem);
}

.checkbox-field {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  font-size: var(--text-xs, 0.75rem);
}

.field-error {
  margin: 0;
  color: var(--color-error, #cf222e);
  font-size: var(--text-xs, 0.75rem);
}

.shared-impact {
  border: 1px solid var(--color-border, #d0d7de);
  background: var(--color-surface-muted, #f6f8fa);
  border-radius: var(--radius-sm, 6px);
  padding: 0.5rem;
  font-size: var(--text-xs, 0.75rem);
}

.shared-impact ul {
  margin: 0.25rem 0 0;
  padding-left: 1.1rem;
}
</style>
