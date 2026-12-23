<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, reactive, ref, shallowRef, watch } from 'vue'
import { BlockId, useDocumentDock, useDocumentPanels } from '@vaulter/vue'
import '@vaulter/vue/theme.css'
import '@vaulter/editor-pro-vue/style.css'
import DocumentHistory, { type HistoryComparePayload } from './DocumentHistory.vue'
import { Editor, EditorContent } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import Collaboration from '@tiptap/extension-collaboration'
import { TableKit } from '@tiptap/extension-table'
import { ySyncPluginKey } from '@tiptap/y-tiptap'
import {
  buildYjsRelativePayload,
  RangeAnchorHighlight,
  resolveHistoryNavigationTarget,
  resolveYjsRangeAnchor,
  resolveXmlTextPosition,
  safeResolveRelativePos,
  VaulterHistoryCompare,
  type YjsRelativePayload,
} from '@vaulter/editor-pro-vue'
import {
  ArrowUp,
  Check,
  ChevronLeft,
  ChevronRight,
  CloudCheck,
  History,
  ListTree,
  MessageSquare,
  MessageSquarePlus,
  PanelRightOpen,
  RotateCcw,
  Sparkles,
  Users,
  X,
} from 'lucide-vue-next'
import { FxFlex, FxIconBox, FxSpin, FxTag, FxTextField, useMessage } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { localDate, useWorkspace } from '~/composables/useWorkspace'
import { useDocumentSession, type HistoryTargetOutcome, type HistoryTargetRequest } from './useDocumentSession'
import { useDocumentComments } from './useDocumentComments'
import { AI_MAX_PROMPT_LENGTH, useDocumentAi } from './useDocumentAi'
import { documentImage, validUrl } from './documentFiles'
import {
  findMatchingRanges,
  formatGroupCounter,
  layoutMarginComments,
  type MarginSlot,
} from './commentLayout'
import DocumentToolbar from './DocumentToolbar.vue'
import AiPanel from './AiPanel.vue'
import CommentPanel from './CommentPanel.vue'

const props = defineProps<{ id: string; name: string; parent: string }>()
defineEmits<{ share: []; rename: [] }>()
const { doc, connected, writable, writeAccess, label, peers, failed, connect, dirty } = useDocumentSession(
  props.id
)
const { api } = useWorkspace(null)
const editor = shallowRef<Editor>()
const message = useMessage()
const zoom = ref(100)
const canvas = ref<HTMLElement>()
const paper = ref<HTMLElement>()
const canvasWidth = ref(1280)
const deskWidth = ref(1280)
const { panel, outlineOpen, narrow: isNarrow, marginCards: canFitMarginCards, togglePanel, closePanel } =
  useDocumentPanels(deskWidth, canvasWidth)
const historyPanelRef = ref<InstanceType<typeof DocumentHistory>>()
const compareViewRef = ref<InstanceType<typeof VaulterHistoryCompare>>()
const comparePayload = shallowRef<HistoryComparePayload | null>(null)
const activeChangeKey = ref<string | null>(null)
const compareLayout = ref<'inline' | 'side-by-side' | 'before-only' | 'after-only'>('inline')
const savedEditorState = shallowRef<{
  scrollTop: number
  zoom: number
  anchor: YjsRelativePayload | null
  caret: ReturnType<typeof resolveXmlTextPosition>
  fallbackPos: number
} | null>(null)
const isWideCompare = computed(() => canvasWidth.value >= 960 && deskWidth.value >= 1100)
const compareChangeCount = computed(() => comparePayload.value?.semantic.allItems.length ?? 0)
const compareChangeIndex = computed(() => {
  const key = activeChangeKey.value
  const items = comparePayload.value?.semantic.allItems ?? []
  if (!key || !items.length) return -1
  return items.findIndex((i) => i.key === key)
})

function saveLiveCursorState() {
  const e = editor.value
  const scrollTop = canvas.value?.scrollTop ?? 0
  let anchor: YjsRelativePayload | null = null
  let caret: ReturnType<typeof resolveXmlTextPosition> = null
  let fallbackPos = 1
  if (e && !e.isDestroyed) {
    fallbackPos = e.state.selection.from
    const sync = ySyncPluginKey.getState(e.state)
    if (sync?.binding) {
      try {
        if (e.state.selection.empty) caret = resolveXmlTextPosition(sync.doc, sync.type, fallbackPos, sync.binding.mapping, 0)
        else anchor = buildYjsRelativePayload(sync.doc, sync.type, e.state.selection.from, e.state.selection.to, 'default', sync.binding.mapping)
      } catch {
        anchor = null
      }
    }
  }
  savedEditorState.value = { scrollTop, zoom: zoom.value, anchor, caret, fallbackPos }
}

function restoreLiveCursorState() {
  const saved = savedEditorState.value
  savedEditorState.value = null
  if (!saved) return
  zoom.value = saved.zoom
  void nextTick(() => {
    if (comparePayload.value) return
    if (canvas.value) canvas.value.scrollTop = saved.scrollTop
    const e = editor.value
    if (!e || e.isDestroyed) return
    if (saved.caret) {
      const sync = ySyncPluginKey.getState(e.state)
      const pos = sync?.binding && safeResolveRelativePos(sync.doc, sync.type, saved.caret, sync.binding.mapping)
      if (typeof pos === 'number') {
        e.commands.setTextSelection(pos)
        return
      }
    }
    if (saved.anchor) {
      const sync = ySyncPluginKey.getState(e.state)
      if (sync?.binding) {
        try {
          const resolved = resolveYjsRangeAnchor(sync.doc, sync.type, saved.anchor, sync.binding.mapping)
          if (resolved.state === 'attached' && resolved.from !== null && resolved.to !== null) {
            e.commands.setTextSelection({ from: resolved.from, to: resolved.to })
            return
          }
        } catch {
          // Fall through to clamped live document position.
        }
      }
    }
    const safePos = Math.max(1, Math.min(e.state.doc.content.size, saved.fallbackPos))
    try {
      e.commands.setTextSelection(safePos)
    } catch {
      // Ignore if editor document is empty.
    }
  })
}

function openCompareOverlay(payload: HistoryComparePayload) {
  if (!comparePayload.value) saveLiveCursorState()
  outlineOpen.value = false
  closePicker()
  comparePayload.value = payload
  if (deskWidth.value < 960) closePanel()
  compareLayout.value = isWideCompare.value ? (compareLayout.value === 'side-by-side' ? 'side-by-side' : 'inline') : 'inline'
  const firstKey = payload.semantic.allItems[0]?.key ?? null
  activeChangeKey.value = firstKey
  void nextTick(() => {
    if (firstKey) compareViewRef.value?.jumpToChangeKey(firstKey)
  })
}

function closeCompareOverlay() {
  if (!comparePayload.value) return
  comparePayload.value = null
  activeChangeKey.value = null
  restoreLiveCursorState()
}

function selectCompareChange(key: string) {
  activeChangeKey.value = key
  void nextTick(() => {
    compareViewRef.value?.jumpToChangeKey(key)
  })
}

function stepCompareChange(delta: number) {
  const items = comparePayload.value?.semantic.allItems ?? []
  if (!items.length) return
  const current = compareChangeIndex.value >= 0 ? compareChangeIndex.value : 0
  const next = (current + delta + items.length) % items.length
  selectCompareChange(items[next]!.key)
}

function setCompareLayout(next: 'inline' | 'side-by-side' | 'before-only' | 'after-only') {
  compareLayout.value = next
  const key = activeChangeKey.value
  if (key && next !== 'before-only' && next !== 'after-only') {
    void nextTick(() => compareViewRef.value?.jumpToChangeKey(key))
  }
}

async function openHistoryTarget(target: HistoryTargetRequest): Promise<HistoryTargetOutcome> {
  if (!target.revisionId) {
    return { status: 'pending_checkpoint', reason: 'no_revision_id' }
  }
  closePicker()
  panel.value = 'history'
  await nextTick()
  const payload = await historyPanelRef.value?.openForRevision(target.revisionId)
  if (!payload) {
    return { status: 'unavailable', reason: 'revision_unavailable' }
  }
  const match = resolveHistoryNavigationTarget(payload.semantic, {
    blockId: target.blockId,
    changeKey: target.changeKey,
    fallbackQuote: target.fallbackQuote,
  })
  if (match.found && match.changeKey) {
    selectCompareChange(match.changeKey)
    return { status: 'opened', changeKey: match.changeKey, blockId: match.blockId }
  }
  if (target.blockId) {
    await nextTick()
    if (!compareViewRef.value?.jumpToBlockId(target.blockId).found) return { status: 'unavailable', reason: 'block_unavailable' }
    return { status: 'opened', changeKey: null, blockId: target.blockId }
  }
  return { status: 'opened', changeKey: null, blockId: null, reason: match.reason }
}

function openHistory() {
  closePicker()
  panel.value = 'history'
}
defineExpose({ openHistory, openHistoryTarget, closeCompareOverlay })
const panelTitle = computed(() => panel.value === 'history' ? 'Изменения' : panel.value === 'ai' ? 'Vaulter AI' : 'Все обсуждения')
const headings = shallowRef<HTMLElement[]>([])
const draftCard = ref<HTMLElement>()
const draftHeight = ref<number>()
const preferredCommentsMode = ref<'cards' | 'markers' | 'hidden'>('cards')
const hover = ref<{ top: number; from: number; to: number }>()
const anchorTops = ref<Record<string, number>>({})
const cardHeights = ref<Record<string, number>>({})
const draftTop = ref<number>()
const expandedGroupKey = ref('')
const picker = ref<{ top: number; pos: number } | { key: string }>()
const aiInlineInput = ref<{ focus?: () => void }>()
let layoutFrame: number | undefined
let resizeObserver: ResizeObserver | undefined

const comments = reactive(useDocumentComments(props.id, editor, computed(() => connected.value && !failed.value)))
const ai = useDocumentAi(props.id, editor, writable, writeAccess)
const chat = reactive(ai.state)

const effectiveCommentsMode = computed<'cards' | 'markers' | 'hidden'>(() => {
  if (preferredCommentsMode.value === 'hidden') return 'hidden'
  if (preferredCommentsMode.value === 'markers' || !canFitMarginCards.value) return 'markers'
  return 'cards'
})
const hideAiDockForMobileComment = computed(
  () => isNarrow.value && (!!comments.anchor || !!panel.value || outlineOpen.value)
)
const {
  expanded: aiDockExpanded, focused: aiInlineFocused, triggerFocused: pillFocused,
  enter: onAiDockEnter, leave: onAiDockLeave, activate: activateAiDock,
  collapse: collapseAiDockKeepDraft, transfer: transferAiDock,
} = useDocumentDock({
  enabled: () => writable.value && !hideAiDockForMobileComment.value,
  hasDraft: () => !!chat.prompt.trim(),
  pending: () => chat.pending || !!chat.proposal,
  capture: () => chat.captureSelection(),
  focus: () => aiInlineInput.value?.focus?.(),
})

const people = computed(() => peers.value.map((peer) => peer.name).join(', '))
const stats = computed(() => {
  const text = editor.value?.getText().trim() ?? ''
  return 'Слов ' + (text.match(/\S+/gu)?.length ?? 0) + ' · Знаков ' + text.length
})

const threadById = computed(() => new Map(comments.threads.map((t) => [t.id, t])))

const activeThread = computed(() => threadById.value.get(comments.active))
const threadIndex = computed(() => comments.openThreads.findIndex((t) => t.id === comments.active))
const marginSlots = computed<MarginSlot[]>(() => {
  if (effectiveCommentsMode.value === 'hidden' || panel.value === 'comments') return []
  const items = comments.openThreads
    .filter((t) => t.attached && t.rangeFrom !== null && anchorTops.value[t.id] !== undefined)
    .map((t) => ({
      id: t.id,
      from: t.rangeFrom!,
      top: anchorTops.value[t.id]!,
      createdAt: t.at,
      height: cardHeights.value[t.id],
    }))
  return layoutMarginComments(items, {
    activeId: effectiveCommentsMode.value === 'cards' ? comments.active : undefined,
    draftTop: draftCard.value ? draftTop.value : undefined,
    draftHeight: draftHeight.value,
  })
})

const showMargin = computed(() =>
  effectiveCommentsMode.value === 'cards' && (!!comments.anchor || marginSlots.value.length > 0)
)

const pickerGroup = computed(() => {
  const current = picker.value
  if (!current || !('key' in current)) return
  const slot = marginSlots.value.find((item) => item.key === current.key)
  return slot?.kind === 'group' ? slot : undefined
})
const pickerTop = computed(() => picker.value && 'top' in picker.value
  ? picker.value.top : (pickerGroup.value?.top ?? 0) / (zoom.value / 100))
const pickerThreads = computed(() => {
  const current = picker.value
  if (!current || effectiveCommentsMode.value === 'hidden') return []
  const ids = 'pos' in current
    ? findMatchingRanges(comments.ranges, current.pos, comments.active).map((r) => r.commentId)
    : pickerGroup.value?.threadIds ?? []
  return ids.map((id) => threadById.value.get(id)).filter((t): t is NonNullable<typeof t> => !!t?.attached)
})

function closePicker() {
  picker.value = undefined
  expandedGroupKey.value = ''
  comments.hoveredId = ''
}

function updateOutline() {
  if (!outlineOpen.value || !paper.value) return
  headings.value = Array.from(paper.value.querySelectorAll<HTMLElement>('.tiptap :is(h1,h2,h3,h4,h5,h6)'))
}
watch(outlineOpen, updateOutline)

function jumpToHeading(heading: HTMLElement) {
  heading.scrollIntoView({ block: 'start' })
  if (isNarrow.value) outlineOpen.value = false
}

function toggle(next: 'ai' | 'comments' | 'history') {
  closePicker()
  if (next !== 'history') closeCompareOverlay()
  if (next === 'ai') {
    if (panel.value === 'ai') {
      panel.value = undefined
    } else {
      expandAiToSidebar()
    }
    return
  }
  togglePanel(next)
}

function setCommentsMode(mode: 'cards' | 'markers' | 'hidden') {
  preferredCommentsMode.value = mode
  closePicker()
  if (panel.value === 'thread') panel.value = undefined
  comments.refresh()
  scheduleLayout()
}

function begin(range?: { from: number; to: number }) {
  closePicker()
  if (!comments.begin(range)) return
  if (effectiveCommentsMode.value !== 'cards') {
    panel.value = 'comments'
  }
  scheduleLayout()
}

function coordsTop(pos: number): number | undefined {
  const e = editor.value
  const sheet = paper.value
  if (!e || e.isDestroyed || !sheet) return undefined
  try {
    const coords = e.view.coordsAtPos(pos)
    const rect = sheet.getBoundingClientRect()
    // The margin is outside CSS zoom. Only children of .paper need local units.
    return Math.max(0, coords.top - rect.top)
  } catch {
    return undefined
  }
}

function measureLayout() {
  layoutFrame = undefined
  const e = editor.value
  if (!e || e.isDestroyed || !paper.value) return
  if (canvas.value && canvas.value.clientWidth > 0) {
    canvasWidth.value = canvas.value.clientWidth
    // The sheet must not switch back to a sidebar when it frees up canvas width.
    deskWidth.value = canvas.value.parentElement?.clientWidth || canvasWidth.value
  }

  // Read phase: gather anchor coordinates once per frame.
  const nextTops: Record<string, number> = {}
  for (const r of comments.ranges) {
    if (r.resolved && r.commentId !== comments.active) continue
    const top = coordsTop(r.from)
    if (top !== undefined) nextTops[r.commentId] = Math.round(top)
  }
  let nextDraftTop: number | undefined
  if (comments.anchor) {
    const pos = comments.draftPosition()
    const top = pos === undefined ? draftTop.value ?? 0 : coordsTop(pos)
    if (top !== undefined) nextDraftTop = Math.round(top)
  }

  const height = draftCard.value?.offsetHeight

  // Write phase.
  draftHeight.value = height || undefined
  anchorTops.value = nextTops
  draftTop.value = nextDraftTop
}

function scheduleLayout() {
  if (typeof requestAnimationFrame !== 'function') {
    measureLayout()
    return
  }
  if (layoutFrame !== undefined) return
  layoutFrame = requestAnimationFrame(measureLayout)
}

function recordCardHeight(id: string, el: unknown) {
  if (!(el instanceof HTMLElement)) return
  const h = Math.round(el.offsetHeight)
  if (h > 0 && cardHeights.value[id] !== h) {
    cardHeights.value = { ...cardHeights.value, [id]: h }
  }
}

function locate(event?: MouseEvent) {
  const e = editor.value
  if (!e || !comments.permitted || !paper.value) return
  const { selection, doc: pmDoc } = e.state
  let { from, to } = selection
  if (event && (event.target as Element).closest('.add-comment, .comment-picker')) return
  if (selection.empty && event) {
    const pos = e.view.posAtCoords?.({ left: event.clientX, top: event.clientY })?.pos
    if (pos == null) return
    const block = pmDoc.resolve(pos)
    if (block.parent.isTextblock) {
      from = block.start()
      to = block.end()
    }
  }
  if (from >= to || !pmDoc.textBetween(from, to).trim()) {
    hover.value = undefined
    return
  }
  const top = coordsTop(from)
  if (top !== undefined) hover.value = { from, to, top }
}

function openThread(id: string, scroll = true) {
  closePicker()
  comments.select(id, { scroll })
  if (effectiveCommentsMode.value === 'markers') panel.value = 'thread'
  scheduleLayout()
}

function returnToText() {
  panel.value = undefined
  comments.hoveredId = ''
  void nextTick(() => {
    comments.select(comments.active)
    editor.value?.commands.focus()
  })
}

function selectThread(event: MouseEvent) {
  const target = event.target as Element
  if (target.closest('.comment-picker, .add-comment')) return
  const e = editor.value
  const visible = effectiveCommentsMode.value !== 'hidden'
  if (visible && e && !e.isDestroyed && paper.value) {
    const coord = e.view.posAtCoords?.({ left: event.clientX, top: event.clientY })
    if (coord) {
      const hits = findMatchingRanges(comments.ranges, coord.pos, comments.active)
      if (hits.length === 1) {
        openThread(hits[0]!.commentId, false)
        return
      }
      if (hits.length > 1) {
        const scale = zoom.value / 100 || 1
        const top = Math.max(0, (event.clientY - paper.value.getBoundingClientRect().top) / scale + 8)
        picker.value = { top, pos: coord.pos }
        return
      }
    }
  }
  const id = visible && target.closest<HTMLElement>('[data-comment-id]')?.dataset.commentId
  if (!id) {
    closePicker()
    const link = target.closest('a')
    if (link && validUrl(link.href) && (!writable.value || event.ctrlKey || event.metaKey)) {
      event.preventDefault()
      window.open(link.href, '_blank', 'noopener,noreferrer')
    }
    return
  }
  openThread(id, false)
}

function onGroupToggle(key: string) {
  comments.hoveredId = ''
  expandedGroupKey.value = expandedGroupKey.value === key ? '' : key
}

function expandAiToSidebar() {
  transferAiDock()
  panel.value = 'ai'
}

function handleAiInlineKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    event.preventDefault()
    event.stopPropagation()
    collapseAiDockKeepDraft()
    return
  }
  if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
    event.preventDefault()
    chat.ask()
  }
}

function handleGlobalKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    if (picker.value || expandedGroupKey.value) closePicker()
    else if (comparePayload.value) closeCompareOverlay()
    else if (panel.value === 'thread') returnToText()
    else if (panel.value) closePanel()
    else outlineOpen.value = false
  }
}

watch(deskWidth, width => {
  if (width < 960 && comparePayload.value && panel.value === 'history') closePanel()
})

watch(isWideCompare, () => {
  if (comparePayload.value) setCompareLayout('inline')
})

watch(doc, () => {
  savedEditorState.value = null
  closeCompareOverlay()
  closePanel()
  chat.reset()
  editor.value?.destroy()
  editor.value = undefined
  comments.cancel()
  closePicker()
  headings.value = []
  collapseAiDockKeepDraft()
})

watch([zoom, () => comments.ranges, () => comments.anchor, panel, draftCard], () => {
  void nextTick(scheduleLayout)
})

watch([canvas, paper, draftCard], ([el, sheet, draft]) => {
  resizeObserver?.disconnect()
  if (!el || typeof ResizeObserver === 'undefined') return
  if (el.clientWidth > 0) canvasWidth.value = el.clientWidth
  resizeObserver = new ResizeObserver(scheduleLayout)
  resizeObserver.observe(el)
  if (el.parentElement) resizeObserver.observe(el.parentElement)
  if (sheet) resizeObserver.observe(sheet)
  if (draft) resizeObserver.observe(draft)
})

watch(() => comments.denied, (denied) => {
  if (denied) chat.reset()
}, { flush: 'sync' })

const editing = computed(() => writable.value && !comparePayload.value)
watch([connected, editing, doc], ([ready, canWrite, shared]) => {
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
        BlockId,
        documentImage(api),
        Collaboration.configure({ document: shared, field: 'default' }),
        RangeAnchorHighlight.configure({
          ranges: () =>
            effectiveCommentsMode.value === 'hidden'
              ? []
              : comments.ranges.filter((r) => !r.resolved || r.active),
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
          if (event.altKey && !event.ctrlKey && !event.metaKey &&
            (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            closePicker()
            const id = comments.stepThread(event.key === 'ArrowDown' ? 1 : -1)
            if (id && effectiveCommentsMode.value === 'markers') panel.value = 'thread'
            return true
          }
          return false
        },
      },
      onCreate: ({ editor }) => {
        if (editor.isEditable && editor.isEmpty && document.activeElement === document.body)
          editor.commands.focus('start')
        comments.refresh()
        scheduleLayout()
      },
      onSelectionUpdate: () => {
        void nextTick(() => locate())
      },
      onUpdate: ({ transaction }) => {
        if (writable.value && transaction.docChanged && !transaction.getMeta('y-sync$'))
          dirty.value = true
        hover.value = undefined
        if (transaction.docChanged) {
          closePicker()
          void nextTick(updateOutline)
        }
        if (comments.threads.length) void nextTick(comments.refresh)
        scheduleLayout()
      },
    })
  }
  if (!canWrite) {
    if (panel.value === 'ai') panel.value = undefined
    collapseAiDockKeepDraft()
  }
  if (editor.value && editor.value.isEditable !== canWrite) {
    editor.value.setEditable(canWrite, false)
    editor.value.view.dom.setAttribute('aria-readonly', String(!canWrite))
  }
}, { immediate: true })

onBeforeUnmount(() => {
  resizeObserver?.disconnect()
  if (layoutFrame !== undefined && typeof cancelAnimationFrame === 'function') {
    cancelAnimationFrame(layoutFrame)
  }
  chat.reset()
  editor.value?.destroy()
})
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
      :can-comment="comments.permitted && !comparePayload"
      :editor="editor"
      :name="name"
      :writable="editing"
      :parent="parent"
      :zoom="zoom"
      :comments-mode="preferredCommentsMode"
      @share="$emit('share')"
      @rename="$emit('rename')"
      @zoom="zoom = $event"
      @panel="toggle"
      @comments-mode="setCommentsMode"
      @comment="begin()"
    >
      <div class="actions">
        <FxButton
          size="small"
          quaternary
          aria-label="Структура документа"
          :aria-expanded="outlineOpen"
          @click="outlineOpen = !outlineOpen"
        >
          <template #icon><FxIconBox :component="ListTree" /></template>
        </FxButton>
        <FxButton
          size="small"
          quaternary
          :aria-pressed="panel === 'comments'"
          :aria-label="'Все обсуждения' + (comments.count ? ' (' + comments.count + ')' : '')"
          @mousedown.prevent
          @click="toggle('comments')"
        >
          <template #icon><FxIconBox :component="MessageSquare" /></template>
          Обсуждения {{ comments.count || '' }}
        </FxButton>
        <FxButton
          size="small" quaternary circle aria-label="Изменения" title="История изменений"
          :aria-pressed="panel === 'history'" @mousedown.prevent @click="toggle('history')"
        >
          <template #icon><FxIconBox :component="History" /></template>
        </FxButton>
        <FxButton
          v-if="writable"
          size="small"
          secondary
          type="primary"
          :aria-pressed="panel === 'ai'"
          aria-label="Vaulter AI"
          @mousedown.prevent
          @click="toggle('ai')"
        >
          <template #icon><FxIconBox :component="Sparkles" /></template>Vaulter AI
        </FxButton>
      </div>
    </DocumentToolbar>
    <div class="desk vaulter-document-desk" @keydown="handleGlobalKeydown">
      <Transition name="vaulter-slide">
        <nav v-if="outlineOpen" data-side="start" class="outline vaulter-document-side" aria-label="Структура документа">
          <header>
            <strong>Структура</strong>
            <FxButton size="tiny" quaternary aria-label="Свернуть структуру" @click="outlineOpen = false">
              <template #icon><FxIconBox :component="X" /></template>
            </FxButton>
          </header>
          <p v-if="!headings.length">Добавьте заголовки в документ</p>
          <button
            v-for="(heading, index) in headings"
            :key="index"
            type="button"
            :style="{ paddingLeft: Number(heading.tagName.slice(1)) * 10 + 'px' }"
            @click="jumpToHeading(heading)"
          >{{ heading.textContent }}</button>
        </nav>
      </Transition>
      <div ref="canvas" class="canvas vaulter-document-canvas"
        :class="{ 'canvas--compare': !!comparePayload }"
        :data-start="outlineOpen ? '' : undefined" :data-end="panel ? '' : undefined">
        <div v-if="comparePayload" class="compare-overlay" role="region" aria-label="Сравнение редакций документа" data-testid="history-compare-overlay">
          <div class="compare-bar">
            <div class="compare-bar__dates">
              <strong v-if="comparePayload.fromMeta && comparePayload.mode === 'compare'">
                Сравниваем с {{ localDate(comparePayload.fromMeta.created_at, true) }} (№{{ comparePayload.fromMeta.number }})
                → Версия от {{ localDate(comparePayload.toMeta.created_at, true) }} (№{{ comparePayload.toMeta.number }})
              </strong>
              <strong v-else>
                Только просмотр · Версия от {{ localDate(comparePayload.toMeta.created_at, true) }} (№{{ comparePayload.toMeta.number }})
              </strong>
              <span v-if="dirty" class="compare-bar__dirty">Несохранённые правки не входят в снимок</span>
            </div>
            <div class="compare-bar__actions">
              <template v-if="comparePayload.mode === 'compare' && compareChangeCount > 0">
                <FxButton size="tiny" quaternary aria-label="Предыдущее изменение" @click="stepCompareChange(-1)">Назад</FxButton>
                <span class="compare-counter" aria-live="polite">
                  {{ compareChangeIndex >= 0 ? compareChangeIndex + 1 : 0 }} из {{ compareChangeCount }}
                </span>
                <FxButton size="tiny" quaternary aria-label="Следующее изменение" @click="stepCompareChange(1)">Далее</FxButton>
              </template>
              <template v-if="comparePayload.mode === 'compare' && isWideCompare">
                <FxButton size="tiny" :type="compareLayout === 'inline' ? 'primary' : 'default'" secondary @click="setCompareLayout('inline')">На одном листе</FxButton>
                <FxButton size="tiny" :type="compareLayout === 'side-by-side' ? 'primary' : 'default'" secondary @click="setCompareLayout('side-by-side')">Две колонки</FxButton>
              </template>
              <template v-else-if="comparePayload.mode === 'compare'">
                <FxButton size="tiny" :type="compareLayout === 'before-only' ? 'primary' : 'default'" secondary @click="setCompareLayout('before-only')">Раньше</FxButton>
                <FxButton size="tiny" :type="compareLayout === 'inline' ? 'primary' : 'default'" secondary @click="setCompareLayout('inline')">Сейчас</FxButton>
              </template>
              <FxButton size="tiny" type="primary" data-action="exit-compare" @click="closeCompareOverlay">
                Вернуться к редактированию
              </FxButton>
            </div>
          </div>
          <div class="compare-sheet">
            <VaulterHistoryCompare
              ref="compareViewRef"
              :from-content="comparePayload.fromContent"
              :to-content="comparePayload.toContent"
              :mode="comparePayload.mode === 'compare' ? 'compare' : 'preview'"
              :layout="compareLayout"
              :edit-evidence="comparePayload.evidence"
              :active-change-key="activeChangeKey"
              hide-toolbar
              collapse-unchanged
              @update:active-change-key="activeChangeKey = $event"
            />
          </div>
        </div>
        <div v-show="!comparePayload" class="vaulter-document-lane" :style="{
          '--vaulter-margin-space': showMargin ? '344px' : '0px',
          '--vaulter-paper-width': 818 * zoom / 100 + 'px',
        }">
          <div class="page-stage vaulter-document-page">
            <div
              ref="paper"
              class="paper"
              :style="{ zoom: zoom / 100 }"
              @load.capture="scheduleLayout"
              @mousemove="locate"
              @mouseleave="editor.state.selection.empty && (hover = undefined)"
              @click="selectThread"
            >
              <div class="ruler" aria-hidden="true" />
              <EditorContent :editor="editor" />
              <button
                v-if="hover && comments.permitted"
                type="button"
                class="add-comment"
                :style="{ top: hover.top / (zoom / 100) + 'px' }"
                aria-label="Комментировать фрагмент"
                title="Комментировать (Ctrl+Alt+M)"
                @mousedown.prevent
                @click.stop="begin(hover)"
              >
                <MessageSquarePlus :size="18" />
              </button>
              <div
                v-if="picker && pickerThreads.length"
                class="comment-picker"
                role="menu"
                aria-label="Пересекающиеся обсуждения"
                :style="{ top: pickerTop + 'px' }"
              >
                <div class="picker-head">
                  <strong>{{ pickerThreads.length }} пересекающихся обсуждения</strong>
                  <FxButton
                    quaternary
                    circle
                    size="tiny"
                    aria-label="Закрыть выбор"
                    @click="closePicker()"
                  >
                    <template #icon><FxIconBox :component="X" :size="14" /></template>
                  </FxButton>
                </div>
                <button
                  v-for="t in pickerThreads"
                  :key="t.id"
                  type="button"
                  role="menuitem"
                  class="picker-item"
                  @mouseenter="comments.hoveredId = t.id"
                  @mouseleave="comments.hoveredId === t.id && (comments.hoveredId = '')"
                  @click="openThread(t.id, false)"
                >
                  <span class="picker-quote">{{ t.quote || 'Фрагмент' }}</span>
                  <span class="picker-meta">{{ comments.name(t.author) }} · {{ t.body }}</span>
                </button>
              </div>
              <div
                v-if="effectiveCommentsMode === 'markers' && panel !== 'comments'"
                class="edge-markers"
                aria-label="Маркеры обсуждений"
              >
                <button
                  v-for="slot in marginSlots"
                  :key="slot.key"
                  type="button"
                  class="edge-marker"
                  :class="{ active: slot.kind === 'thread' && comments.active === slot.threadId }"
                  :style="{ top: slot.top / (zoom / 100) + 'px' }"
                  :aria-label="slot.kind === 'group' ? slot.label : 'Открыть обсуждение'"
                  @click.stop="
                    slot.kind === 'group'
                      ? (picker = { key: slot.key })
                      : openThread(slot.threadId)
                  "
                >
                  <MessageSquare :size="14" />
                  <span v-if="slot.kind === 'group'">{{ slot.threadIds.length }}</span>
                </button>
              </div>
            </div>

            <Transition name="vaulter-fade">
              <div
                v-if="showMargin"
                class="comment-margin vaulter-document-margin"
                aria-label="Комментарии на полях"
              >
                <Transition name="vaulter-fade">
                  <form
                    v-if="comments.permitted && comments.anchor && draftTop !== undefined"
                    ref="draftCard"
                    class="vaulter-document-card margin-card draft-card"
                    :style="{ top: draftTop + 'px' }"
                    @submit.prevent="comments.send"
                  >
                    <div class="margin-quote">{{ comments.anchor.quote }}</div>
                    <FxAlert v-if="comments.needsReview" type="warning">
                      Версия фрагмента {{ comments.anchor.version }}, текущая версия {{ comments.currentVersion }}.
                      <template #actions>
                        <FxButton size="tiny" :disabled="comments.pending || comments.revisionFailed" @mousedown.prevent @click="comments.begin()">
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
                    <div class="margin-actions">
                      <FxButton size="tiny" :disabled="comments.pending" @click="comments.cancel">Отмена</FxButton>
                      <FxButton
                        size="tiny"
                        type="primary"
                        attr-type="submit"
                        :loading="comments.pending"
                        :disabled="!comments.canSend"
                        >Оставить комментарий</FxButton
                      >
                    </div>
                  </form>
                </Transition>
                <TransitionGroup name="vaulter-fade" appear>
                  <template v-for="slot in marginSlots" :key="slot.key">
                    <div
                      v-if="slot.kind === 'group'"
                      class="vaulter-document-card margin-group"
                      :style="{ top: slot.top + 'px' }"
                    >
                      <button
                        type="button"
                        class="group-pill"
                        :aria-expanded="expandedGroupKey === slot.key"
                        :aria-label="slot.label"
                        @click="onGroupToggle(slot.key)"
                      >
                        <MessageSquare :size="14" />
                        <span>{{ slot.label }}</span>
                      </button>
                      <div
                        v-if="expandedGroupKey === slot.key"
                        class="group-popover"
                        role="menu"
                        :aria-label="slot.label"
                      >
                        <button
                          v-for="id in slot.threadIds"
                          :key="id"
                          type="button"
                          role="menuitem"
                          class="picker-item"
                          @mouseenter="comments.hoveredId = id"
                          @mouseleave="comments.hoveredId === id && (comments.hoveredId = '')"
                          @click="openThread(id)"
                        >
                          <span class="picker-quote">{{ threadById.get(id)?.quote || 'Фрагмент' }}</span>
                          <span class="picker-meta">
                            {{ comments.name(threadById.get(id)?.author ?? '') }} · {{ threadById.get(id)?.body }}
                          </span>
                        </button>
                      </div>
                    </div>

                    <article
                      v-else-if="threadById.get(slot.threadId)"
                      :ref="(el) => recordCardHeight(slot.threadId, el)"
                      class="vaulter-document-card margin-card"
                      :class="{ active: comments.active === slot.threadId }"
                      :style="{ top: slot.top + 'px' }"
                      :aria-label="'Обсуждение: ' + (threadById.get(slot.threadId)!.quote || 'К документу')"
                      @mouseenter="comments.hoveredId = slot.threadId"
                      @mouseleave="comments.hoveredId === slot.threadId && (comments.hoveredId = '')"
                      @click="comments.active !== slot.threadId && openThread(slot.threadId)"
                    >
                      <div v-if="slot.groupIds && slot.totalInGroup && slot.indexInGroup !== undefined" class="group-nav">
                        <FxButton
                          size="tiny"
                          quaternary
                          circle
                          aria-label="Предыдущее обсуждение в группе"
                          @click.stop="comments.stepThread(-1, slot.groupIds)"
                        >
                          <template #icon><FxIconBox :component="ChevronLeft" :size="14" /></template>
                        </FxButton>
                        <span>{{ formatGroupCounter(slot.indexInGroup, slot.totalInGroup) }}</span>
                        <FxButton
                          size="tiny"
                          quaternary
                          circle
                          aria-label="Следующее обсуждение в группе"
                          @click.stop="comments.stepThread(1, slot.groupIds)"
                        >
                          <template #icon><FxIconBox :component="ChevronRight" :size="14" /></template>
                        </FxButton>
                        <FxButton
                          size="tiny"
                          quaternary
                          @click.stop="comments.active = ''; comments.hoveredId = ''; expandedGroupKey = 'group-' + slot.groupIds[0]"
                        >
                          Все {{ slot.totalInGroup }}
                        </FxButton>
                      </div>

                      <div class="margin-head">
                        <strong>{{ comments.name(threadById.get(slot.threadId)!.author) }}</strong>
                        <small>{{ localDate(threadById.get(slot.threadId)!.at, true) }}</small>
                      </div>
                      <div v-if="comments.active === slot.threadId" class="margin-quote">
                        {{ threadById.get(slot.threadId)!.quote || 'К документу' }}
                      </div>
                      <p class="margin-body">{{ threadById.get(slot.threadId)!.body }}</p>

                      <template v-if="comments.active === slot.threadId && threadById.get(slot.threadId)!.replies.length">
                        <div class="margin-replies">
                          <div
                            v-for="reply in threadById.get(slot.threadId)!.replies"
                            :key="reply.id"
                            class="margin-reply"
                          >
                            <div class="margin-head">
                              <strong>{{ comments.name(reply.author) }}</strong>
                              <small>{{ localDate(reply.at, true) }}</small>
                            </div>
                            <p class="margin-body">{{ reply.body }}</p>
                          </div>
                        </div>
                      </template>
                      <small v-else-if="threadById.get(slot.threadId)!.replies.length" class="reply-count">
                        {{ comments.replyCountLabel(threadById.get(slot.threadId)!.replies.length) }}
                      </small>

                      <div
                        v-if="comments.active === slot.threadId && comments.permitted"
                        class="margin-actions"
                      >
                        <FxButton
                          size="tiny"
                          quaternary
                          :disabled="comments.pending"
                          @click.stop="comments.toggle(threadById.get(slot.threadId)!)"
                        >
                          <template #icon>
                            <FxIconBox
                              :component="threadById.get(slot.threadId)!.resolved ? RotateCcw : Check"
                              :size="13"
                            />
                          </template>
                          {{ threadById.get(slot.threadId)!.resolved ? 'Открыть снова' : 'Завершить' }}
                        </FxButton>
                      </div>
                    </article>
                  </template>
                </TransitionGroup>
              </div>
            </Transition>
          </div>

          <Transition name="vaulter-fade" appear>
            <div
              v-if="writable && panel !== 'ai' && !comparePayload && !hideAiDockForMobileComment"
              class="ai-dock vaulter-document-dock"
              :data-expanded="aiDockExpanded ? '' : undefined"
              :class="{ expanded: aiDockExpanded }"
              @mouseenter="onAiDockEnter"
              @mouseleave="onAiDockLeave"
              @focusin="onAiDockEnter(); aiInlineFocused = true"
              @focusout="aiInlineFocused = false; onAiDockLeave()"
            >
              <Transition name="vaulter-fade">
                <button
                  v-if="!aiDockExpanded || pillFocused"
                  type="button"
                  class="ai-pill"
                  :aria-label="chat.prompt.trim() ? 'Открыть Vaulter AI (есть черновик)' : 'Открыть Vaulter AI'"
                  @mousedown.prevent
                  @focus="pillFocused = true"
                  @blur="pillFocused = false"
                  @keydown.enter.prevent="activateAiDock"
                  @click="activateAiDock"
                >
                  <Sparkles :size="15" />
                  <span>Vaulter AI</span>
                  <span v-if="chat.prompt.trim()" class="ai-draft-dot" aria-hidden="true" />
                </button>
              </Transition>
              <Transition name="vaulter-fade">
                <div v-if="aiDockExpanded" class="ai-bar" role="region" aria-label="Быстрый запрос Vaulter AI">
                  <div class="ai-bar-meta">
                    <FxTag size="tiny" :bordered="false" type="info">{{ chat.scopeLabel }}</FxTag>
                    <span v-if="chat.pending" role="status" class="ai-status">Готовлю предложение…</span>
                    <span v-else-if="chat.error" role="alert" class="ai-error">{{ chat.error }}</span>
                    <FxButton v-if="chat.pending" size="tiny" aria-label="Отменить запрос" @click="chat.discard()">
                      Отмена
                    </FxButton>
                    <FxButton
                      quaternary
                      size="tiny"
                      aria-label="Развернуть диалог Vaulter AI"
                      title="Открыть полную историю Vaulter AI"
                      @mousedown.prevent
                      @click="expandAiToSidebar"
                    >
                      <template #icon><FxIconBox :component="PanelRightOpen" :size="14" /></template>
                    </FxButton>
                  </div>
                  <div v-if="chat.proposal" class="ai-bar-proposal">
                    <span class="ai-preview">
                      {{ chat.proposal.tool === 'insert_table' ? chat.proposal.headers.join(' · ') : chat.proposal.text }}
                    </span>
                    <div class="ai-bar-proposal-actions">
                      <FxButton size="tiny" type="primary" @click="chat.apply">
                        {{ chat.replacing ? 'Заменить выделение' : 'Вставить в документ' }}
                      </FxButton>
                      <FxButton size="tiny" quaternary @click="chat.discard()">Отклонить</FxButton>
                    </div>
                  </div>
                  <form class="ai-bar-form" @submit.prevent="chat.ask">
                    <Sparkles :size="16" class="ai-bar-icon" />
                    <FxTextField
                      ref="aiInlineInput"
                      :value="chat.prompt"
                      @update:value="chat.syncDraft"
                      type="textarea"
                      :bordered="false"
                      :maxlength="AI_MAX_PROMPT_LENGTH"
                      :input-props="{ 'aria-label': 'Быстрый запрос Vaulter AI' }"
                      :autosize="{ minRows: 1, maxRows: 4 }"
                      placeholder="Какие изменения внести?"
                      @keydown="handleAiInlineKeydown"
                    />
                    <FxButton
                      circle
                      size="small"
                      attr-type="submit"
                      type="primary"
                      aria-label="Отправить быстрый запрос"
                      :disabled="chat.archived || !chat.prompt.trim() || chat.prompt.length > AI_MAX_PROMPT_LENGTH || !!chat.proposal || chat.pending"
                      :loading="chat.pending"
                    >
                      <template #icon><FxIconBox :component="ArrowUp" :size="15" /></template>
                    </FxButton>
                  </form>
                </div>
              </Transition>
            </div>
          </Transition>
        </div>
      </div>

      <Transition name="vaulter-slide">
        <aside
          v-if="panel === 'thread' && activeThread"
          class="thread-panel vaulter-document-side" data-side="end" :data-bottom="isNarrow ? '' : undefined"
          :class="{ 'bottom-sheet': isNarrow }"
          aria-label="Обсуждение"
          @mouseleave="comments.hoveredId = ''"
        >
          <header>
            <FxButton size="small" aria-label="Предыдущее обсуждение" :disabled="comments.count < 2" @click="comments.stepThread(-1)">
              <template #icon><FxIconBox :component="ChevronLeft" /></template>
            </FxButton>
            <strong aria-live="polite">
              {{ threadIndex >= 0 ? formatGroupCounter(threadIndex, comments.count) : 'Обсуждение' }}
            </strong>
            <FxButton size="small" aria-label="Следующее обсуждение" :disabled="comments.count < 2" @click="comments.stepThread(1)">
              <template #icon><FxIconBox :component="ChevronRight" /></template>
            </FxButton>
            <FxButton size="small" quaternary aria-label="Закрыть обсуждение" @click="returnToText">
              <template #icon><FxIconBox :component="X" /></template>
            </FxButton>
          </header>
          <CommentPanel :comments="comments" single @selected="returnToText" />
          <FxButton v-if="activeThread.attached" @click="returnToText">Вернуться к выделению</FxButton>
        </aside>
        <aside v-else-if="panel && panel !== 'thread'" :key="panel" class="vaulter-document-side" data-side="end" :aria-label="panelTitle">
          <header>
            <strong>{{ panelTitle }}</strong>
            <FxButton
              quaternary
              circle
              size="small"
              aria-label="Закрыть панель"
              @click="panel = undefined; closePicker()"
            >
              <template #icon><FxIconBox :component="X" /></template>
            </FxButton>
          </header>
          <AiPanel v-if="panel === 'ai' && !comparePayload" :chat="chat" />
          <DocumentHistory
            v-else-if="panel === 'history'"
            ref="historyPanelRef"
            :id="id"
            :active-change-key="activeChangeKey"
            :compare-open="!!comparePayload"
            @open-compare="openCompareOverlay"
            @select-change="selectCompareChange"
            @close-compare="closeCompareOverlay"
          />
          <CommentPanel v-else :comments="comments" @selected="isNarrow && (panel = 'thread')" />
        </aside>
      </Transition>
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
.outline {
  max-width: 85%;
  flex: none;
  overflow: auto;
  background: var(--color-bg-page);
  border-right: 1px solid var(--color-border);
  p {
    margin: 14px;
    color: var(--color-text-muted);
  }
  > button {
    display: block;
    width: 100%;
    padding: 8px;
    text-align: left;
    overflow-wrap: anywhere;
    color: inherit;
    cursor: pointer;
    background: transparent;
    border: none;
    &:hover {
      background: var(--color-bg-subtle);
    }
  }
}
.ruler {
  position: absolute;
  inset: -12px 0 auto;
  height: 9px;
  border-bottom: 1px solid var(--color-border);
  background:
    repeating-linear-gradient(to right, var(--color-text-muted) 0 1px, transparent 1px 1cm),
    repeating-linear-gradient(to right, var(--color-text-muted) 0 1px, transparent 1px 2mm) bottom / 100% 4px no-repeat;
  pointer-events: none;
}
.canvas {
  flex: 1;
  min-width: 0;
  overflow: auto;
  padding: 26px max(16px, 3%) 12px;
  scrollbar-width: thin;
  position: relative;
  background: color-mix(in srgb, var(--color-text-muted) 9%, var(--color-bg-page));
}
@container vaulter-desk (min-width: 960px) {
  .canvas--compare[data-end] {
    margin-inline-end: var(--vaulter-end-width, 360px);
  }
}
.compare-overlay {
  display: flex;
  flex-direction: column;
  gap: 12px;
  max-width: 1480px;
  margin: 0 auto;
}
.compare-bar {
  position: sticky;
  top: 0;
  z-index: 6;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px 12px;
  padding: 10px 14px;
  border-radius: 10px;
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08);
  font-size: 13px;
}
.compare-bar__dates {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}
.compare-bar__dirty {
  font-size: 12px;
  color: var(--color-warning, #d97706);
}
.compare-bar__actions {
  max-width: 100%;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}
.compare-counter {
  font-size: 12px;
  color: var(--color-text-muted);
  min-width: 48px;
  text-align: center;
}
.compare-sheet {
  min-width: 0;
  overflow-x: auto;
  padding: clamp(20px, 4vw, 40px);
  border-radius: 8px;
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  overflow-wrap: anywhere;
}
.page-stage { flex: 1; }
.paper {
  position: relative;
  width: 100%;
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
    background: color-mix(in srgb, #f5c344 26%, transparent);
    border-bottom: 2px solid color-mix(in srgb, #e6af38 70%, transparent);
    cursor: pointer;
  }
  .vaulter-comment-range.is-active {
    background: color-mix(in srgb, #f5c344 52%, transparent);
    border-bottom-color: #c98a00;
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
.margin-card {
  position: absolute;
  left: 0;
  right: 0;
  padding: 12px;
  border-radius: 12px;
  border: 1px solid var(--color-border);
  background: var(--color-bg-subtle);
  color: var(--color-text);
  cursor: pointer;
  box-shadow: var(--shadow-sm);
}
.margin-card.active,
.margin-card.draft-card {
  z-index: 2;
  border-color: var(--color-action-primary);
  background: var(--color-bg-elevated);
  box-shadow: var(--shadow-md);
}
.margin-card.draft-card {
  cursor: default;
}
.margin-head {
  display: flex;
  justify-content: space-between;
  gap: 8px;
  align-items: baseline;
  font-size: 13px;
}
.margin-head small,
.reply-count {
  color: var(--color-text-muted);
  font-size: 12px;
}
.margin-body {
  margin: 6px 0 0;
  font-size: 13px;
  line-height: 1.45;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.margin-quote {
  padding: 4px 8px;
  margin-bottom: 8px;
  border-left: 3px solid var(--color-warning, #e8ad29);
  background: var(--color-bg-subtle);
  font-size: 12px;
  color: var(--color-text-muted);
  max-height: 4.5em;
  overflow: auto;
}
.margin-replies {
  margin-top: 8px;
  padding-top: 8px;
  border-top: 1px solid var(--color-border);
  max-height: 220px;
  overflow-y: auto;
  display: grid;
  gap: 8px;
}
.margin-actions {
  display: flex;
  justify-content: flex-end;
  gap: 6px;
  margin-top: 8px;
}
.margin-group {
  position: absolute;
  left: 0;
  right: 0;
  z-index: 1;
}
.margin-group:has(.group-popover) {
  z-index: 3;
}
.group-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 12px;
  border-radius: 999px;
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  font-size: 12px;
  font-weight: 500;
  cursor: pointer;
  box-shadow: var(--shadow-sm);
}
.group-pill:hover {
  border-color: var(--color-action-primary);
}
.group-nav {
  display: flex;
  align-items: center;
  gap: 4px;
  margin-bottom: 6px;
  font-size: 12px;
  color: var(--color-text-muted);
}
.group-popover,
.comment-picker {
  position: absolute;
  z-index: 4;
  min-width: 260px;
  max-width: 340px;
  max-height: 300px;
  overflow-y: auto;
  padding: 8px;
  border-radius: 12px;
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  box-shadow: var(--shadow-md);
  display: grid;
  gap: 4px;
}
.group-popover {
  top: calc(100% + 6px);
  left: 0;
  right: 0;
}
.comment-picker {
  right: 12px;
}
.picker-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 2px 6px 4px;
  font-size: 12px;
}
.picker-item {
  display: grid;
  gap: 2px;
  text-align: left;
  padding: 6px 8px;
  border: none;
  border-radius: 8px;
  background: transparent;
  color: inherit;
  cursor: pointer;
  font: inherit;
}
.picker-item:hover {
  background: var(--color-bg-subtle);
}
.picker-quote {
  font-size: 12px;
  font-weight: 600;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.picker-meta {
  font-size: 12px;
  color: var(--color-text-muted);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.edge-markers {
  position: absolute;
  top: 0;
  right: -14px;
  bottom: 0;
  pointer-events: none;
}
.edge-marker {
  position: absolute;
  right: 0;
  pointer-events: auto;
  display: inline-flex;
  align-items: center;
  gap: 3px;
  padding: 5px 7px;
  border-radius: 999px;
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  font-size: 11px;
  font-weight: 600;
  cursor: pointer;
  box-shadow: var(--shadow-sm);
}
.edge-marker.active {
  border-color: var(--color-action-primary);
  color: var(--color-action-primary);
}
.ai-dock.expanded .ai-pill {
  position: absolute;
  bottom: calc(100% + 4px);
}
.ai-pill {
  position: relative;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  min-width: 96px;
  height: 28px;
  padding: 0 12px;
  border-radius: 999px;
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  font-size: 12px;
  font-weight: 500;
  cursor: pointer;
  box-shadow: var(--shadow-md);
}
.ai-pill::before {
  content: '';
  position: absolute;
  inset: -10px -18px;
}
.ai-pill:hover {
  border-color: var(--color-action-primary);
}
.ai-draft-dot {
  width: 6px;
  height: 6px;
  border-radius: 999px;
  background: var(--color-action-primary);
}
.ai-bar {
  width: 100%;
  border-radius: 24px;
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  box-shadow: var(--shadow-md);
  padding: 8px 12px;
  display: grid;
  gap: 6px;
}
.ai-bar-meta {
  display: flex;
  align-items: center;
  gap: 8px;
  justify-content: space-between;
}
.ai-status {
  font-size: 12px;
  color: var(--color-text-muted);
}
.ai-error {
  font-size: 12px;
  color: var(--color-error, var(--color-text));
}
.ai-bar-proposal {
  padding: 6px 8px;
  border-radius: 12px;
  background: var(--color-bg-subtle);
  display: grid;
  gap: 6px;
}
.ai-preview {
  font-size: 13px;
  max-height: 72px;
  overflow: auto;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.ai-bar-proposal-actions {
  display: flex;
  gap: 6px;
  justify-content: flex-end;
}
.ai-bar-form {
  display: flex;
  align-items: flex-end;
  gap: 8px;
}
.ai-bar-icon {
  flex: none;
  color: var(--color-action-primary);
  margin-bottom: 6px;
}
aside {
  box-shadow: var(--shadow-md);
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
aside.bottom-sheet {
  position: absolute;
  inset: auto 0 0;
  width: 100%;
  max-height: 65%;
  z-index: 7;
  padding-bottom: env(safe-area-inset-bottom);
  border-radius: 16px 16px 0 0;
  box-shadow: var(--shadow-md);
}
@media (max-width: 900px) {
  .canvas {
    padding: 22px 6px 12px;
  }
  .edge-markers {
    right: 4px;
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
    & .office .vaulter-document-lane,
    & .office .page-stage,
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
    *:has(.office .paper) > :not(:has(.office .paper), .office, .desk, .canvas, .vaulter-document-lane, .page-stage, .paper),
    .office > :not(.desk),
    .office aside,
    .outline,
    .ruler,
    .comment-margin,
    .comment-picker,
    .group-popover,
    .edge-markers,
    .ai-dock,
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
