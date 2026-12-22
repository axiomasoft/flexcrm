<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, reactive, ref, shallowRef, watch } from 'vue'
import { Editor, EditorContent } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import Collaboration from '@tiptap/extension-collaboration'
import { TableKit } from '@tiptap/extension-table'
import { RangeAnchorHighlight } from '@vaulter/editor-pro-vue'
import { CloudCheck, MessageSquare, MessageSquarePlus, Sparkles, X, Users } from 'lucide-vue-next'
import { FxFlex, FxIconBox, FxSpin, useMessage } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { useWorkspace } from '~/composables/useWorkspace'
import { useDocumentSession } from './useDocumentSession'
import { useDocumentComments } from './useDocumentComments'
import { useDocumentAi } from './useDocumentAi'
import { documentImage, validUrl } from './documentFiles'
import DocumentToolbar from './DocumentToolbar.vue'
import AiPanel from './AiPanel.vue'
import CommentPanel from './CommentPanel.vue'

const props = defineProps<{ id: string; name: string; parent: string }>()
defineEmits<{ share: []; rename: [] }>()
const { doc, connected, writable, label, peers, failed, connect, dirty } = useDocumentSession(
  props.id
)
const { api } = useWorkspace(null)
const editor = shallowRef<Editor>()
const message = useMessage()
const zoom = ref(100)
const paper = ref<HTMLElement>()
const panel = ref<'ai' | 'comments'>()
const hover = ref<{ top: number; from: number; to: number }>()
const comments = reactive(useDocumentComments(props.id, editor, writable))
const ai = useDocumentAi(props.id, editor, writable)
const chat = reactive(ai.state)
const people = computed(() => peers.value.map((peer) => peer.name).join(', '))
const stats = computed(() => {
  const text = editor.value?.getText().trim() ?? ''
  return 'Слов ' + (text.match(/\S+/gu)?.length ?? 0) + ' · Знаков ' + text.length
})
function toggle(next: 'ai' | 'comments') {
  panel.value = panel.value === next ? undefined : next
}
function begin(range?: { from: number; to: number }) {
  if (comments.begin(range)) panel.value = 'comments'
}
function locate(event?: MouseEvent) {
  const e = editor.value
  if (!e || !writable.value || !paper.value) return
  const { selection, doc } = e.state
  let { from, to } = selection
  if (event && (event.target as Element).closest('.add-comment')) return
  if (selection.empty && event) {
    const pos = e.view.posAtCoords({ left: event.clientX, top: event.clientY })?.pos
    if (pos == null) return
    const block = doc.resolve(pos)
    if (block.parent.isTextblock) {
      from = block.start()
      to = block.end()
    }
  }
  if (from >= to || !doc.textBetween(from, to).trim()) {
    hover.value = undefined
    return
  }
  const top =
    ((e.view.coordsAtPos(from).top - paper.value.getBoundingClientRect().top) * 100) / zoom.value
  hover.value = { from, to, top }
}
function selectThread(event: MouseEvent) {
  const id = (event.target as Element).closest<HTMLElement>('[data-comment-id]')?.dataset.commentId
  if (!id) {
    const link = (event.target as Element).closest('a')
    if (link && validUrl(link.href) && (!writable.value || event.ctrlKey || event.metaKey)) {
      event.preventDefault()
      window.open(link.href, '_blank', 'noopener,noreferrer')
    }
    return
  }
  panel.value = 'comments'
  comments.select(id)
}
watch(doc, () => {
  editor.value?.destroy()
  editor.value = undefined
  comments.cancel()
  chat.discard()
})
watch([connected, writable, doc], ([ready, canWrite, shared]) => {
  if (ready && !editor.value) {
    editor.value = new Editor({
      editable: canWrite,
      extensions: [
        StarterKit.configure({
          undoRedo: false,
          link: {
            openOnClick: false,
            defaultProtocol: 'https',
            isAllowedUri: (href) => validUrl(href),
          },
        }),
        TableKit,
        documentImage(api),
        Collaboration.configure({ document: shared, field: 'default' }),
        RangeAnchorHighlight.configure({
          ranges: () => comments.ranges.filter((r) => !r.resolved || r.active),
        }),
        ai.extension,
      ],
      editorProps: {
        attributes: {
          role: 'textbox',
          'aria-label': 'Текст документа',
          'aria-multiline': 'true',
          'aria-readonly': String(!canWrite),
        },
        handleKeyDown: (_, event) => {
          if ((event.ctrlKey || event.metaKey) && event.code === 'KeyS') {
            message.info(writable.value ? 'Автосохранение включено. ' + label.value : label.value)
            return true
          }
          if (event.altKey && (event.ctrlKey || event.metaKey) && event.code === 'KeyM') {
            begin()
            return true
          }
          return false
        },
      },
      onCreate: ({ editor }) => {
        if (editor.isEditable && editor.isEmpty && document.activeElement === document.body)
          editor.commands.focus('start')
        comments.refresh()
      },
      onSelectionUpdate: () => {
        void nextTick(() => locate())
      },
      onUpdate: ({ transaction }) => {
        if (writable.value && transaction.docChanged && !transaction.getMeta('y-sync$'))
          dirty.value = true
        hover.value = undefined
        if (comments.threads.length) void nextTick(comments.refresh)
      },
    })
  }
  if (!canWrite && panel.value === 'ai') {
    panel.value = undefined
    chat.discard()
  }
  if (editor.value && editor.value.isEditable !== canWrite) {
    editor.value.setEditable(canWrite, false)
    editor.value.view.dom.setAttribute('aria-readonly', String(!canWrite))
  }
})
onBeforeUnmount(() => editor.value?.destroy())
</script>

<template>
  <FxAlert v-if="failed" type="error" role="alert">
    <FxFlex align="center">
      {{
        dirty
          ? 'Скопируйте текст, чтобы не потерять правки.'
          : 'Не удалось открыть документ. Проверьте подключение и доступ.'
      }}
      <FxButton size="small" @click="connect">Подключиться снова</FxButton>
    </FxFlex>
  </FxAlert>
  <template v-if="editor">
    <DocumentToolbar
      :editor="editor"
      :name="name"
      :writable="writable"
      :parent="parent"
      :zoom="zoom"
      @share="$emit('share')"
      @rename="$emit('rename')"
      @zoom="zoom = $event"
      @panel="toggle"
      @comment="begin()"
    >
      <div class="actions">
        <FxButton
          size="small"
          quaternary
          :aria-pressed="panel === 'comments'"
          @click="toggle('comments')"
        >
          <template #icon><FxIconBox :component="MessageSquare" /></template>
          Комментарии {{ comments.count || '' }}
        </FxButton>
        <FxButton
          v-if="writable"
          size="small"
          secondary
          type="primary"
          :aria-pressed="panel === 'ai'"
          @click="toggle('ai')"
        >
          <template #icon><FxIconBox :component="Sparkles" /></template>Vaulter AI
        </FxButton>
      </div>
    </DocumentToolbar>
    <div class="desk">
      <div class="canvas">
        <div
          ref="paper"
          class="paper"
          :style="{ zoom: zoom / 100 }"
          @mousemove="locate"
          @mouseleave="editor.state.selection.empty && (hover = undefined)"
          @click="selectThread"
        >
          <EditorContent :editor="editor" />
          <button
            v-if="hover && writable"
            class="add-comment"
            :style="{ top: hover.top + 'px' }"
            aria-label="Комментировать фрагмент"
            title="Комментировать (Ctrl+Alt+M)"
            @mousedown.prevent
            @click.stop="begin(hover)"
          >
            <MessageSquarePlus :size="18" />
          </button>
        </div>
      </div>
      <aside v-if="panel" :aria-label="panel === 'ai' ? 'Vaulter AI' : 'Комментарии'">
        <header>
          <strong>{{ panel === 'ai' ? 'Vaulter AI' : 'Комментарии' }}</strong>
          <FxButton
            quaternary
            circle
            size="small"
            aria-label="Закрыть панель"
            @click="panel = undefined"
          >
            <template #icon><FxIconBox :component="X" /></template>
          </FxButton>
        </header>
        <AiPanel v-if="panel === 'ai'" :chat="chat" />
        <CommentPanel v-else :comments="comments" :writable="writable" />
      </aside>
    </div>
    <footer>
      <span role="status"
        ><CloudCheck v-if="connected && !dirty && !failed" :size="16" />{{ label }}</span
      >
      <span v-if="people" :title="people"
        ><Users :size="14" /> Сейчас в документе · {{ people }}</span
      >
      <span class="stats">{{ stats }}</span>
    </footer>
  </template>
  <FxSpin v-else-if="!failed" />
</template>
<style scoped lang="scss">
.desk {
  flex: 1;
  min-height: 0;
  display: flex;
  position: relative;
}
.canvas {
  flex: 1;
  min-width: 0;
  overflow: auto;
  padding: 26px max(16px, 3%);
  scrollbar-width: thin;
  background: color-mix(in srgb, var(--color-text-muted) 9%, var(--color-bg-page));
}
.paper {
  position: relative;
  width: min(100%, 210mm);
  margin-inline: auto;
  background: white;
  color: #242a34;
  box-shadow: 0 1px 3px #162c491c, 0 5px 24px #162c490b;
  border: 1px solid #dfe3e9;
}
.paper :deep(.tiptap) {
  min-height: 297mm;
  padding: clamp(40px, 8%, 22mm) clamp(44px, 10%, 25mm);
  outline: none;
  font: 16px/1.6 Arial, sans-serif;
  overflow-wrap: anywhere;
  p {
    margin: 0 0 0.65em;
  }
  h1,
  h2,
  h3,
  h4,
  h5,
  h6 {
    font-weight: 650;
    line-height: 1.25;
    margin: 0.8em 0 0.5em;
  }
  h1 {
    font-size: 32px;
  }
  h2 {
    font-size: 25px;
  }
  h3 {
    font-size: 20px;
  }
  > :first-child {
    margin-top: 0;
  }
  blockquote {
    margin-inline: 0;
    padding-left: 18px;
    border-left: 3px solid #849ac8;
  }
  ul,
  ol {
    padding-inline-start: 1.5em;
  }
  ul {
    list-style: disc;
  }
  ol {
    list-style: decimal;
  }
  a {
    cursor: pointer;
    text-decoration: underline;
    color: #2058ba;
  }
  hr {
    border: none;
    border-top: 1px solid #b1bac8;
    margin: 1em 0;
  }
  pre,
  code {
    font-family: monospace;
    background: #f0f3f7;
    border-radius: 4px;
    white-space: pre-wrap;
  }
  pre {
    padding: 12px;
  }
  img {
    max-width: 100%;
    height: auto;
  }
  img.ProseMirror-selectednode {
    outline: 2px solid #4d84e2;
  }
  table {
    width: 100%;
    border-collapse: collapse;
    table-layout: fixed;
    margin: 1em 0;
  }
  th,
  td {
    padding: 6px 9px;
    border: 1px solid #aeb8c6;
    vertical-align: top;
    position: relative;
  }
  th {
    background: #edf2f9;
    font-weight: 600;
  }
  td p,
  th p {
    margin: 0;
  }
  .selectedCell {
    background: #cfe2ff;
  }
  .vaulter-comment-range {
    background: #fff1b7;
    border-bottom: 2px solid #e6af38;
    cursor: pointer;
  }
  .vaulter-comment-range.is-active {
    background: #ffde74;
  }
  .vaulter-ai-preview-widget {
    display: none;
  }
}
.add-comment {
  position: absolute;
  right: 6px;
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  border-radius: 8px;
  padding: 7px;
  color: var(--color-action-primary);
  display: grid;
  cursor: pointer;
  box-shadow: var(--shadow-sm);
}
.add-comment:hover {
  background: var(--color-bg-subtle);
}
aside {
  width: min(340px, 100%);
  background: var(--color-bg-elevated);
  border-left: 1px solid var(--color-border);
  display: flex;
  flex-direction: column;
  min-height: 0;
}
.actions,
header,
footer,
footer span {
  display: flex;
  gap: 6px;
  align-items: center;
}
.actions {
  flex: none;
}
header {
  padding: 10px 14px;
  justify-content: space-between;
  border-bottom: 1px solid var(--color-border);
}
footer {
  padding: 7px 16px;
  border-top: 1px solid var(--color-border);
  font-size: 12px;
  color: var(--color-text-muted);
  gap: 18px;
}
footer span {
  white-space: nowrap;
  overflow: hidden;
}
footer span:first-child {
  flex: none;
}
.stats {
  margin-left: auto;
}
@media (max-width: 900px) {
  aside {
    position: absolute;
    inset: 0 0 0 auto;
    z-index: 3;
    box-shadow: var(--shadow-md);
  }
  .canvas {
    padding: 12px 6px;
  }
  .paper :deep(.tiptap) {
    padding: 34px 40px 34px 20px;
  }
}
</style>
<style lang="scss">
@media print {
  @page {
    margin: 20mm;
  }
  body:has(.office .paper) {
    &,
    & *:has(.office .paper),
    & .office,
    & .office .desk,
    & .office .canvas,
    & .office .paper {
      display: block !important;
      height: auto !important;
      min-height: 0 !important;
      margin: 0 !important;
      padding: 0 !important;
      width: auto !important;
      border: none !important;
      box-shadow: none !important;
      overflow: visible !important;
      background: white !important;
      zoom: 1 !important;
    }
    *:has(.office .paper) > :not(:has(.office .paper), .office, .desk, .canvas, .paper),
    .office > :not(.desk),
    .office aside,
    .add-comment,
    .n-modal-container,
    .n-dropdown-menu,
    .n-message-container {
      display: none !important;
    }
    .office .paper .tiptap {
      min-height: 0;
      padding: 0;
    }
    .office .vaulter-comment-range {
      border: none !important;
      background: none !important;
    }
    tr,
    img {
      break-inside: avoid;
    }
  }
}
</style>
