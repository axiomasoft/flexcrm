<script setup lang="ts">
import { computed, onBeforeUnmount, shallowRef, watch } from 'vue'
import { Editor, EditorContent } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import Collaboration from '@tiptap/extension-collaboration'
import {
  FxCard,
  FxDivider,
  FxFlex,
  FxIconBox,
  FxSpin,
  FxTag,
  FxText,
  FxTooltip,
} from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import {
  Bold,
  Italic,
  Underline,
  Heading2,
  List,
  ListOrdered,
  Undo2,
  Redo2,
  Quote,
  Strikethrough,
} from 'lucide-vue-next'
import { useDocumentSession } from './useDocumentSession'

const props = defineProps<{ id: string }>()
const { doc, connected, writable, label, peers, failed, connect, dirty } = useDocumentSession(
  props.id,
)
const editor = shallowRef<Editor>()
const tools = [
  { title: 'Отменить', icon: Undo2, run: (e: Editor) => e.chain().focus().undo().run() },
  { title: 'Повторить', icon: Redo2, run: (e: Editor) => e.chain().focus().redo().run() },
  {
    title: 'Заголовок',
    icon: Heading2,
    mark: 'heading',
    run: (e: Editor) => e.chain().focus().toggleHeading({ level: 2 }).run(),
  },
  {
    title: 'Полужирный',
    icon: Bold,
    mark: 'bold',
    run: (e: Editor) => e.chain().focus().toggleBold().run(),
  },
  {
    title: 'Курсив',
    icon: Italic,
    mark: 'italic',
    run: (e: Editor) => e.chain().focus().toggleItalic().run(),
  },
  {
    title: 'Подчёркнутый',
    icon: Underline,
    mark: 'underline',
    run: (e: Editor) => e.chain().focus().toggleUnderline().run(),
  },
  {
    title: 'Зачёркнутый',
    icon: Strikethrough,
    mark: 'strike',
    run: (e: Editor) => e.chain().focus().toggleStrike().run(),
  },
  {
    title: 'Маркированный список',
    icon: List,
    mark: 'bulletList',
    run: (e: Editor) => e.chain().focus().toggleBulletList().run(),
  },
  {
    title: 'Нумерованный список',
    icon: ListOrdered,
    mark: 'orderedList',
    run: (e: Editor) => e.chain().focus().toggleOrderedList().run(),
  },
  {
    title: 'Цитата',
    icon: Quote,
    mark: 'blockquote',
    run: (e: Editor) => e.chain().focus().toggleBlockquote().run(),
  },
]
const people = computed(() => peers.value.map((peer) => peer.name).join(', '))
watch(doc, () => {
  editor.value?.destroy()
  editor.value = undefined
})
watch([connected, writable, doc], ([ready, canWrite, shared]) => {
  if (ready && !editor.value) {
    editor.value = new Editor({
      editable: canWrite,
      extensions: [
        StarterKit.configure({ undoRedo: false, link: false, horizontalRule: false }),
        Collaboration.configure({ document: shared, field: 'default' }),
      ],
      editorProps: {
        attributes: {
          role: 'textbox',
          'aria-label': 'Текст документа',
          'aria-multiline': 'true',
          'aria-readonly': String(!canWrite),
        },
      },
      onCreate: ({ editor }) => {
        if (editor.isEditable && editor.isEmpty && document.activeElement === document.body)
          editor.commands.focus('start')
      },
      onUpdate: ({ transaction }) => {
        if (writable.value && transaction.docChanged && !transaction.getMeta('y-sync$'))
          dirty.value = true
      },
    })
  }
  if (editor.value && editor.value.isEditable !== canWrite) {
    editor.value.setEditable(canWrite, false)
    editor.value.view.dom.setAttribute('aria-readonly', String(!canWrite))
  }
})
onBeforeUnmount(() => editor.value?.destroy())
</script>

<template>
  <FxFlex vertical :size="14" class="document">
    <FxFlex align="center" justify="space-between">
      <FxFlex
        v-if="writable && editor"
        role="toolbar"
        aria-label="Форматирование"
        align="center"
        :size="2"
      >
        <template v-for="(tool, index) in tools" :key="tool.title">
          <FxDivider v-if="index === 2 || index === 7" vertical />
          <FxTooltip :delay="400">
            <template #trigger>
              <FxButton
                quaternary
                size="small"
                :aria-label="tool.title"
                :aria-pressed="tool.mark ? editor.isActive(tool.mark) : undefined"
                :type="tool.mark && editor.isActive(tool.mark) ? 'primary' : 'default'"
                @mousedown.prevent
                @click="tool.run(editor!)"
              >
                <template #icon><FxIconBox :component="tool.icon" /></template>
              </FxButton>
            </template>
            {{ tool.title }}
          </FxTooltip>
        </template>
      </FxFlex>
      <FxFlex align="center" size="small">
        <FxText v-if="people" depth="3">Сейчас в документе · {{ people }}</FxText>
        <FxTag
          role="status"
          size="small"
          :bordered="false"
          :type="failed ? 'error' : connected && !dirty ? 'success' : 'default'"
          >{{ label }}</FxTag
        >
      </FxFlex>
    </FxFlex>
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
    <FxCard v-if="editor" class="paper" content-style="padding: 0">
      <EditorContent :editor="editor" />
    </FxCard>
    <FxSpin v-else-if="!failed" />
  </FxFlex>
</template>
<style scoped lang="scss">
.document {
  width: min(100%, 980px);
  margin-inline: auto;
}
.paper {
  border-radius: 12px;
  box-shadow: var(--shadow-sm);
}
.paper :deep(.tiptap) {
  min-height: 60vh;
  padding: clamp(20px, 5vw, 72px);
  outline: none;
  color: var(--color-text);
  font-size: 16px;
  line-height: 1.65;
  overflow-wrap: anywhere;
  p {
    margin-bottom: 0.65em;
  }
  h2 {
    font-size: 24px;
    margin-block: 0.7em;
  }
  blockquote {
    margin-inline: 0;
    padding-left: 18px;
    border-left: 3px solid var(--color-action-primary);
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
}
</style>
