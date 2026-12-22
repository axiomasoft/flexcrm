<script setup lang="ts">
import { computed, h, ref } from 'vue'
import type { Editor } from '@tiptap/vue-3'
import {
  Bold,
  Italic,
  Underline,
  Strikethrough,
  Quote,
  List,
  ListOrdered,
  Code,
  CodeXml,
  Undo2,
  Redo2,
  Eraser,
  ImagePlus,
  Link2,
  Unlink,
  Table2,
  MessageSquarePlus,
  Printer,
  Share2,
  Download,
  ChevronDown,
  Minus,
  Pencil,
  TextSelect,
  Copy,
  ClipboardPaste,
  Scissors,
  Heading1,
  Heading2,
  Heading3,
  Pilcrow,
  Sparkles,
  Check,
  Plus,
  Trash2,
  ZoomIn,
  ZoomOut,
  FileText,
  MessageSquare,
  RemoveFormatting,
} from 'lucide-vue-next'
import FxButton from '~/components/ui/FxButton.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import {
  FxDropdown,
  FxIconBox,
  FxInputNumber,
  FxTextField,
  FxCheckbox,
  type DropdownOption,
  useMessage,
} from '~/components/ui/controls'
import { useWorkspace } from '~/composables/useWorkspace'
import { saveAs, validUrl, uploadImage } from './documentFiles'

const props = defineProps<{
  editor: Editor
  writable: boolean
  canComment?: boolean
  name: string
  parent: string
  zoom: number
  commentsMode?: 'cards' | 'markers' | 'hidden'
}>()
const emit = defineEmits<{
  share: []
  rename: []
  comment: []
  panel: [panel: 'comments' | 'ai']
  zoom: [value: number]
  commentsMode: [mode: 'cards' | 'markers' | 'hidden']
}>()
const { api, notify } = useWorkspace(null)
const message = useMessage()
const dialog = ref<'link' | 'image' | 'table'>()
const url = ref('')
const file = ref<File>()
const busy = ref(false)
const rows = ref(3)
const cols = ref(3)
const header = ref(true)
const problem = ref('')
function open(kind: 'link' | 'image' | 'table') {
  url.value = kind === 'link' ? props.editor.getAttributes('link').href ?? '' : ''
  file.value = undefined
  problem.value = ''
  dialog.value = kind
}
function close() {
  dialog.value = undefined
  props.editor.commands.focus()
}
async function insert() {
  const e = props.editor
  if (!props.writable || busy.value) return
  const kind = dialog.value
  let src = url.value.trim()
  if (kind !== 'table' && !file.value && !validUrl(src, kind === 'image')) {
    problem.value = 'Введите полный адрес, например https://example.com'
    return
  }
  busy.value = true
  try {
    if (kind === 'image' && file.value) {
      src = await uploadImage(file.value, props.parent, api)
      notify('drive')
    }
    if (!props.writable || e.isDestroyed) return
    const chain = e.chain().focus()
    if (kind === 'table') {
      chain.insertTable({
        rows: rows.value || 3,
        cols: cols.value || 3,
        withHeaderRow: header.value,
      })
    } else if (kind === 'image') chain.setImage({ src, alt: file.value?.name ?? 'Изображение' })
    else if (e.state.selection.empty && !e.isActive('link'))
      chain.insertContent({
        type: 'text',
        text: src,
        marks: [{ type: 'link', attrs: { href: src } }],
      })
    else chain.extendMarkRange('link').setLink({ href: src })
    if (!chain.run()) throw new Error('Здесь вставка недоступна.')
    close()
  } catch (error) {
    problem.value = error instanceof Error ? error.message : 'Не удалось вставить объект.'
  } finally {
    busy.value = false
  }
}

async function clipboard(action: 'copy' | 'cut' | 'paste') {
  const e = props.editor
  const { from, to } = e.state.selection
  const before = e.state.doc
  try {
    const content = action === 'paste' ? await navigator.clipboard.readText() : ''
    if (action !== 'paste') await navigator.clipboard.writeText(before.textBetween(from, to, '\n'))
    if (action === 'copy' || !props.writable || e.isDestroyed || !before.eq(e.state.doc)) return
    const chain = e.chain().focus().setTextSelection({ from, to })
    if (action === 'cut') chain.deleteSelection().run()
    else if (content) chain.insertContent({ type: 'text', text: content }).run()
  } catch {
    message.info('Используйте сочетание клавиш для работы с буфером обмена.')
  }
}
function zoom(value: number) {
  emit('zoom', Math.min(175, Math.max(50, value)))
}
type Command = {
  title: string
  icon: typeof Bold
  run: () => unknown
  active?: boolean
  disabled?: boolean
  read?: boolean
}
const commands = computed<Record<string, Command>>(() => {
  const e = props.editor
  const selected = !e.state.selection.empty
  const chain = () => e.chain().focus()
  const item = (
    title: string,
    icon: typeof Bold,
    run: () => unknown,
    active?: boolean,
    disabled = false,
    read = false
  ) => ({ title, icon, run, active, disabled, read })
  const save = (format: string) => () =>
    saveAs(e, props.name, format).catch((err) => message.error(err.message))
  return {
    docx: item('Документ Word (.docx)', FileText, save('docx'), undefined, false, true),
    html: item('Веб-страница (.html)', CodeXml, save('html'), undefined, false, true),
    txt: item('Текст (.txt)', FileText, save('txt'), undefined, false, true),
    print: item('Печать', Printer, () => window.print(), undefined, false, true),
    rename: item('Переименовать', Pencil, () => emit('rename')),
    share: item('Поделиться', Share2, () => emit('share'), undefined, false, true),
    undo: item('Отменить', Undo2, () => chain().undo().run()),
    redo: item('Повторить', Redo2, () => chain().redo().run()),
    cut: item('Вырезать текст', Scissors, () => clipboard('cut'), undefined, !selected),
    copy: item('Копировать текст', Copy, () => clipboard('copy'), undefined, !selected, true),
    paste: item('Вставить текст', ClipboardPaste, () => clipboard('paste')),
    select: item(
      'Выделить всё',
      TextSelect,
      () => chain().selectAll().run(),
      undefined,
      false,
      true
    ),
    paragraph: item(
      'Обычный текст',
      Pilcrow,
      () => chain().setParagraph().run(),
      e.isActive('paragraph')
    ),
    h1: item(
      'Заголовок 1',
      Heading1,
      () => chain().setHeading({ level: 1 }).run(),
      e.isActive('heading', { level: 1 })
    ),
    h2: item(
      'Заголовок 2',
      Heading2,
      () => chain().setHeading({ level: 2 }).run(),
      e.isActive('heading', { level: 2 })
    ),
    h3: item(
      'Заголовок 3',
      Heading3,
      () => chain().setHeading({ level: 3 }).run(),
      e.isActive('heading', { level: 3 })
    ),
    bold: item('Полужирный', Bold, () => chain().toggleBold().run(), e.isActive('bold')),
    italic: item('Курсив', Italic, () => chain().toggleItalic().run(), e.isActive('italic')),
    underline: item(
      'Подчёркнутый',
      Underline,
      () => chain().toggleUnderline().run(),
      e.isActive('underline')
    ),
    strike: item(
      'Зачёркнутый',
      Strikethrough,
      () => chain().toggleStrike().run(),
      e.isActive('strike')
    ),
    code: item('Код', Code, () => chain().toggleCode().run(), e.isActive('code')),
    block: item(
      'Блок кода',
      CodeXml,
      () => chain().toggleCodeBlock().run(),
      e.isActive('codeBlock')
    ),
    quote: item('Цитата', Quote, () => chain().toggleBlockquote().run(), e.isActive('blockquote')),
    bullet: item(
      'Маркированный список',
      List,
      () => chain().toggleBulletList().run(),
      e.isActive('bulletList')
    ),
    numbered: item(
      'Нумерованный список',
      ListOrdered,
      () => chain().toggleOrderedList().run(),
      e.isActive('orderedList')
    ),
    clear: item('Очистить форматирование', RemoveFormatting, () =>
      chain().unsetAllMarks().clearNodes().run()
    ),
    image: item('Изображение', ImagePlus, () => open('image')),
    table: item('Таблица', Table2, () => open('table')),
    link: item('Ссылка', Link2, () => open('link'), e.isActive('link')),
    unlink: item(
      'Удалить ссылку',
      Unlink,
      () => chain().extendMarkRange('link').unsetLink().run(),
      undefined,
      !e.isActive('link')
    ),
    line: item('Горизонтальная линия', Minus, () => chain().setHorizontalRule().run()),
    comment: item('Комментарий', MessageSquarePlus, () => emit('comment'), undefined, !props.canComment, props.canComment),
    comments: item(
      'Все обсуждения',
      MessageSquare,
      () => emit('panel', 'comments'),
      undefined,
      false,
      true
    ),
    commentsCards: item(
      'Карточки на полях',
      MessageSquare,
      () => emit('commentsMode', 'cards'),
      props.commentsMode === 'cards',
      false,
      true
    ),
    commentsMarkers: item(
      'Значки у строк',
      MessageSquare,
      () => emit('commentsMode', 'markers'),
      props.commentsMode === 'markers',
      false,
      true
    ),
    commentsHidden: item(
      'Скрыть обсуждения',
      MessageSquare,
      () => emit('commentsMode', 'hidden'),
      props.commentsMode === 'hidden',
      false,
      true
    ),
    ai: item('Vaulter AI', Sparkles, () => emit('panel', 'ai')),
    row: item('Добавить строку ниже', Plus, () => chain().addRowAfter().run()),
    col: item('Добавить столбец справа', Plus, () => chain().addColumnAfter().run()),
    header: item('Переключить строку заголовков', Table2, () => chain().toggleHeaderRow().run()),
    merge: item(
      'Объединить ячейки',
      Table2,
      () => chain().mergeCells().run(),
      undefined,
      !e.can().mergeCells()
    ),
    split: item(
      'Разделить ячейку',
      Table2,
      () => chain().splitCell().run(),
      undefined,
      !e.can().splitCell()
    ),
    delRow: item('Удалить строку', Eraser, () => chain().deleteRow().run()),
    delCol: item('Удалить столбец', Eraser, () => chain().deleteColumn().run()),
    delTable: item('Удалить таблицу', Trash2, () => chain().deleteTable().run()),
    bigger: item(
      'Увеличить',
      ZoomIn,
      () => zoom(props.zoom + 10),
      undefined,
      props.zoom >= 175,
      true
    ),
    smaller: item(
      'Уменьшить',
      ZoomOut,
      () => zoom(props.zoom - 10),
      undefined,
      props.zoom <= 50,
      true
    ),
    reset: item('Масштаб 100%', Check, () => zoom(100), undefined, false, true),
  }
})
const styles = ['paragraph', 'h1', 'h2', 'h3', 'quote', 'block']
const groups = [
  ['undo', 'redo', 'print'],
  ['bold', 'italic', 'underline', 'strike', 'code'],
  ['bullet', 'numbered', 'quote'],
  ['link', 'image', 'table', 'comment'],
  ['clear'],
]
const style = computed(
  () =>
    styles
      .slice()
      .reverse()
      .find((key) => commands.value[key]?.active) ?? 'paragraph'
)
const tools = computed(() => groups.map((keys) => keys.map((key) => commands.value[key]!)))
function options(keys: string[]): DropdownOption[] {
  return keys.map((key, index) => {
    if (key === '-') return { key: 'separator-' + index, type: 'divider' }
    if (key === 'save')
      return {
        key,
        label: 'Сохранить как',
        icon: () => h(Download, { size: 16 }),
        children: options(['docx', 'html', 'txt']),
      }
    const c = commands.value[key]!
    return {
      key,
      label: c.title,
      disabled: c.disabled || (!props.writable && !c.read),
      icon: () => h(c.active ? Check : c.icon, { size: 16 }),
    }
  })
}
const menus = computed(() =>
  [
    { title: 'Файл', keys: ['rename', 'save', 'share', '-', 'print'] },
    { title: 'Правка', keys: ['undo', 'redo', '-', 'cut', 'copy', 'paste', 'select'] },
    { title: 'Вид', keys: ['bigger', 'smaller', 'reset', '-', 'commentsCards', 'commentsMarkers', 'commentsHidden', '-', 'comments'] },
    { title: 'Вставка', keys: ['image', 'table', 'link', 'unlink', 'line', '-', 'comment'] },
    {
      title: 'Формат',
      keys: [
        ...styles,
        '-',
        'bold',
        'italic',
        'underline',
        'strike',
        'code',
        '-',
        'bullet',
        'numbered',
        'clear',
      ],
    },
    ...(props.editor.isActive('table')
      ? [
          {
            title: 'Таблица',
            keys: ['row', 'col', 'header', 'merge', 'split', '-', 'delRow', 'delCol', 'delTable'],
          },
        ]
      : []),
    { title: 'Инструменты', keys: ['comments', 'ai'] },
  ].map((menu) => ({ title: menu.title, options: options(menu.keys) }))
)
function execute(key: string) {
  const command = commands.value[key]
  if (command && !command.disabled && (command.read || props.writable)) command.run()
}
</script>
<template>
  <div class="menus">
    <div class="strip" role="group" aria-label="Меню документа">
      <FxDropdown
        v-for="menu in menus"
        :key="menu.title"
        trigger="click"
        placement="bottom-start"
        :options="menu.options"
        @select="execute"
      >
        <FxButton size="small" quaternary aria-haspopup="menu" @mousedown.prevent>{{
          menu.title
        }}</FxButton>
      </FxDropdown>
    </div>
    <slot />
  </div>
  <div class="strip toolbar" role="toolbar" aria-label="Форматирование">
    <template v-for="(group, index) in tools" :key="index">
      <div v-if="index === 1" class="group">
        <FxDropdown
          trigger="click"
          :options="
            [50, 75, 90, 100, 110, 125, 150, 175].map((key) => ({
              key,
              label: key + '%',
            }))
          "
          @select="zoom"
        >
          <FxButton quaternary size="small" aria-label="Масштаб" @mousedown.prevent
            >{{ props.zoom }}% <ChevronDown :size="13"
          /></FxButton>
        </FxDropdown>
        <FxDropdown v-if="writable" trigger="click" :options="options(styles)" @select="execute">
          <FxButton quaternary size="small" aria-label="Стиль абзаца" @mousedown.prevent
            >{{ commands[style]?.title }} <ChevronDown :size="13"
          /></FxButton>
        </FxDropdown>
      </div>
      <div v-if="writable || !index || group.some((tool) => tool.read)" class="group">
        <template v-for="tool in group" :key="tool.title">
          <FxButton
            v-if="writable || tool.read"
            quaternary
            size="small"
            :title="tool.title"
            :aria-label="tool.title"
            :aria-pressed="tool.active"
            :disabled="tool.disabled"
            @mousedown.prevent
            @click="tool.run"
          >
            <template #icon><FxIconBox :component="tool.icon" :size="17" /></template>
          </FxButton>
        </template>
      </div>
    </template>
  </div>
  <FxSheet
    :show="!!dialog"
    :busy="busy"
    :title="
      dialog === 'link'
        ? 'Вставить ссылку'
        : dialog === 'image'
        ? 'Вставить изображение'
        : 'Вставить таблицу'
    "
    @close="close"
  >
    <form class="stack" @submit.prevent="insert">
      <template v-if="dialog === 'table'">
        <label
          >Строки<FxInputNumber v-model:value="rows" :min="1" :max="30" :precision="0"
        /></label>
        <label
          >Столбцы<FxInputNumber v-model:value="cols" :min="1" :max="10" :precision="0"
        /></label>
        <FxCheckbox v-model:checked="header">Первая строка — заголовок</FxCheckbox>
      </template>
      <template v-else>
        <label v-if="dialog === 'image'"
          >Загрузить в папку документа (до 5 МБ)
          <input
            type="file"
            accept="image/png,image/jpeg,image/gif,image/webp"
            @change="file = ($event.target as HTMLInputElement).files?.[0]"
          />
        </label>
        <small v-if="dialog === 'link'"
          >Чтобы открыть ссылку в редакторе, нажмите на неё с зажатой клавишей Ctrl или ⌘.</small
        >
        <FxTextField
          v-model:value="url"
          :disabled="!!file"
          :input-props="{ 'aria-label': 'Адрес' }"
          placeholder="https://"
        />
      </template>
      <div v-if="problem" role="alert">{{ problem }}</div>
      <FxButton type="primary" attr-type="submit" :loading="busy" :disabled="!writable"
        >Вставить</FxButton
      >
    </form>
  </FxSheet>
</template>
<style scoped>
.menus :deep(.n-button),
.toolbar :deep(.n-button) {
  font-size: 13px;
}
.menus,
.strip,
.group {
  display: flex;
  align-items: center;
}
.menus {
  justify-content: space-between;
  gap: 8px;
  padding: 5px 12px;
}
.strip {
  overflow-x: auto;
  scrollbar-width: thin;
  min-width: 0;
}
.toolbar {
  flex: none;
  padding: 5px 10px;
  background: color-mix(in srgb, var(--color-action-primary) 5%, var(--color-bg-elevated));
  border-block: 1px solid var(--color-border);
}
.group {
  gap: 2px;
  padding: 0 6px;
  flex: none;
}
.group + .group {
  border-left: 1px solid var(--color-border);
}
.group :deep([aria-pressed='true']) {
  color: var(--color-action-primary);
  background: color-mix(in srgb, currentColor 14%, transparent);
}
label {
  display: grid;
  gap: 6px;
}
@media (max-width: 760px) {
  .menus {
    flex-wrap: wrap;
    padding: 4px;
    gap: 4px;
  }
  .toolbar {
    padding-inline: 2px;
  }
  .menus .strip {
    flex-wrap: wrap;
  }
  .menus .strip :deep(.n-button) {
    padding-inline: 6px;
    font-size: 12px;
  }
}
</style>
