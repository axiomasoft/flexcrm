<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import {
  clampCanvasScale,
  cloneCanvasScene,
  emptyCanvasScene,
  fitViewportToScene,
  getLinkKindLabel,
  getLinkTargetId,
  isProcessDiagramScene,
  normalizeCanvasViewport,
  saveCanvasSnapshot,
  type CanvasAccessError,
  type CanvasRequest,
  type CanvasConflictState,
  type CanvasLinkTargetKind,
  type CanvasObject,
  type CanvasObjectKind,
  type CanvasObjectLink,
  type CanvasScene,
  type CanvasViewport,
} from './scene'
import {
  type PendingGesture,
  applyLocalGesture,
  attachObjectLink,
  createCanvasSession,
  detachObjectLink,
  exportSessionLinks,
  exportSessionScene,
  moveObjectGroup,
  rebasePendingOntoBase,
  reorderObjectLayer,
  syncAttachedConnectors,
  toggleObjectLock,
  undoLocalUncommitted,
} from './sceneSession'

export type CanvasInteractionMode = 'select' | 'pan'

const props = withDefaults(defineProps<{
  nodeId: string
  request: CanvasRequest
  createDocument?: () => Promise<void>
  initialPending?: PendingGesture[]
  title?: string
  initialScene?: CanvasScene
  initialEtag?: string
  initialViewport?: CanvasViewport
  initialLinks?: Record<string, CanvasObjectLink>
  initialSelectedId?: string | null
  revisionId?: string
  readOnly?: boolean
  accessError?: CanvasAccessError | null
  loadError?: string
  loading?: boolean
  isProcessDiagram?: boolean
}>(), {
  title: 'Свободный холст',
  initialScene: () => emptyCanvasScene(),
  initialEtag: '',
  initialViewport: () => ({ x: 0, y: 0, scale: 1 }),
  initialLinks: () => ({}),
  initialSelectedId: null,
  revisionId: '',
  readOnly: false,
  accessError: null,
  loadError: '',
  loading: false,
  isProcessDiagram: false,
})

const emit = defineEmits<{
  close: []
  saved: [etag: string, scene: CanvasScene]
  sceneChange: [scene: CanvasScene, pending: PendingGesture[], links: Record<string, CanvasObjectLink>]
  viewportChange: [viewport: CanvasViewport]
  linksChange: [links: Record<string, CanvasObjectLink>]
  openLink: [payload: { objectId: string; link: CanvasObjectLink }]
  reloadBase: []
  retryLoad: []
  accessDenied: [payload: CanvasAccessError]
  rebased: [etag: string, scene: CanvasScene]
  selectionChange: [selectedIds: string[]]
  createTaskFromObject: [objectId: string]
  exportSvg: []
}>()

const stageEl = ref<HTMLElement | null>(null)
let dragState: DragState | null = null

const session = ref(createCanvasSession(
  cloneCanvasScene(props.initialScene),
  props.initialEtag || 'head',
  1,
  props.initialLinks,
))
function restoreQueue() {
  session.value.pendingQueue = props.initialPending?.slice() ?? []
  for (const gesture of session.value.pendingQueue) {
    if (!gesture.next) session.value.deletedIds.add(gesture.objectId)
  }
}
restoreQueue()
const scene = ref<CanvasScene>(cloneCanvasScene(props.initialScene))
const links = ref<Record<string, CanvasObjectLink>>(exportSessionLinks(session.value))
const etag = ref(props.initialEtag)
const selectedIds = ref<string[]>(
  props.initialSelectedId && props.initialScene.objects.some((o) => o.id === props.initialSelectedId)
    ? [props.initialSelectedId]
    : [],
)
const viewport = ref<CanvasViewport>(normalizeCanvasViewport(props.initialViewport))
const mode = ref<CanvasInteractionMode>('select')
const objectListOpen = ref(false)
const objectSearch = ref('')
const saving = ref(false)
const saveError = ref('')
const conflict = ref<CanvasConflictState | null>(null)
const internalAccessError = ref<CanvasAccessError | null>(null)
const rebaseNotice = ref('')

// Link draft form in inspector
const linkKindDraft = ref<CanvasLinkTargetKind>('task')
const linkTargetDraft = ref('')
const linkLabelDraft = ref('')
const linkFormError = ref('')

const pendingCount = computed(() => session.value.pendingQueue.length)
const effectiveAccessError = computed<CanvasAccessError | null>(() => props.accessError ?? internalAccessError.value)
const effectiveReadOnly = computed(() => props.loading || props.readOnly || Boolean(props.revisionId) || Boolean(effectiveAccessError.value))
const showProcessDisclaimer = computed(() => props.isProcessDiagram || isProcessDiagramScene(scene.value))

const primarySelectedId = computed<string | null>(() => selectedIds.value.at(-1) ?? null)
const selectedObject = computed<CanvasObject | null>(
  () => scene.value.objects.find((item) => item.id === primarySelectedId.value) ?? null,
)
const selectedLink = computed<CanvasObjectLink | null>(
  () => (primarySelectedId.value ? links.value[primarySelectedId.value] ?? null : null),
)

const syncLabel = computed(() => {
  if (effectiveAccessError.value) return 'Нет доступа'
  if (props.loading) return 'Загрузка…'
  if (props.loadError && !etag.value) return 'Ошибка загрузки'
  if (props.revisionId) return 'Версия (чтение)'
  if (!etag.value) return props.createDocument ? 'Локальный черновик' : 'Версия не подтверждена'
  if (pendingCount.value) return 'Не сохранено'
  return 'Сохранено'
})

const palette: ReadonlyArray<{ kind: CanvasObjectKind; label: string }> = [
  { kind: 'frame', label: 'Рамка' },
  { kind: 'sticky', label: 'Стикер' },
  { kind: 'rect', label: 'Прямоугольник' },
  { kind: 'ellipse', label: 'Эллипс' },
  { kind: 'text', label: 'Текст' },
  { kind: 'line', label: 'Линия' },
  { kind: 'connector', label: 'Соединитель' },
]

const kindLabels: Readonly<Record<CanvasObjectKind, string>> = {
  frame: 'Рамка',
  sticky: 'Стикер',
  rect: 'Прямоугольник',
  ellipse: 'Эллипс',
  text: 'Текст',
  line: 'Линия',
  connector: 'Соединитель',
}

const sortedObjects = computed(() => (
  scene.value.objects.slice().sort((a, b) => (a.zIndex ?? 0) - (b.zIndex ?? 0))
))
const shapeObjects = computed(() => sortedObjects.value.filter((o) => o.kind !== 'line' && o.kind !== 'connector'))
const connectorObjects = computed(() => sortedObjects.value.filter((o) => o.kind === 'line' || o.kind === 'connector'))

const filteredObjectList = computed(() => {
  const needle = objectSearch.value.trim().toLocaleLowerCase('ru')
  if (!needle) return sortedObjects.value
  return sortedObjects.value.filter((item) => {
    const label = (item.text ?? '').toLocaleLowerCase('ru')
    const kind = (kindLabels[item.kind] ?? item.kind).toLocaleLowerCase('ru')
    const link = links.value[item.id]
    const linkText = link ? `${getLinkKindLabel(link.kind)} ${link.label ?? ''} ${getLinkTargetId(link)}`.toLocaleLowerCase('ru') : ''
    return label.includes(needle)
      || kind.includes(needle)
      || item.id.toLocaleLowerCase('ru').includes(needle)
      || linkText.includes(needle)
  })
})

const connectorSvgBounds = computed(() => {
  let maxX = 1200
  let maxY = 800
  for (const obj of scene.value.objects) {
    if (obj.points && obj.points.length >= 4) {
      for (let i = 0; i < obj.points.length - 1; i += 2) {
        maxX = Math.max(maxX, obj.points[i]! + 80)
        maxY = Math.max(maxY, obj.points[i + 1]! + 80)
      }
    } else {
      maxX = Math.max(maxX, obj.x + (obj.width ?? 160) + 80)
      maxY = Math.max(maxY, obj.y + (obj.height ?? 80) + 80)
    }
  }
  return { width: maxX, height: maxY }
})

function connectorLineCoords(obj: CanvasObject): { x1: number; y1: number; x2: number; y2: number } {
  if (obj.points && obj.points.length >= 4) {
    return {
      x1: obj.points[0]!,
      y1: obj.points[1]!,
      x2: obj.points[obj.points.length - 2]!,
      y2: obj.points[obj.points.length - 1]!,
    }
  }
  return { x1: obj.x, y1: obj.y, x2: obj.x + 120, y2: obj.y }
}

function setViewport(next: CanvasViewport) {
  const normalized = normalizeCanvasViewport(next)
  viewport.value = normalized
  emit('viewportChange', { ...normalized })
}

function setSelection(ids: string[]) {
  const valid = ids.filter((id) => scene.value.objects.some((o) => o.id === id))
  selectedIds.value = Array.from(new Set(valid))
  emit('selectionChange', [...selectedIds.value])
}

// Fail-closed: wipe in-memory scene/links when parent reports 403/404
watch(
  () => props.accessError,
  (err) => {
    if (!err) return
    onWindowPointerUp()
    session.value = createCanvasSession(emptyCanvasScene(), 'revoked', session.value.epoch + 1)
    session.value.status = 'revoked'
    scene.value = emptyCanvasScene()
    links.value = {}
    selectedIds.value = []
    saveError.value = ''
    conflict.value = null
  },
  { immediate: true },
)

watch(
  () => [props.nodeId, props.initialEtag, props.revisionId, props.accessError] as const,
  ([nextNodeId, nextEtag, nextRev], [prevNodeId, , prevRev]) => {
    if (props.accessError) return
    if (session.value.status !== 'revoked' && nextNodeId === prevNodeId &&
        nextEtag === etag.value && nextRev === prevRev) return
    session.value = createCanvasSession(
      cloneCanvasScene(props.initialScene),
      nextEtag || nextRev || 'head',
      session.value.epoch + 1,
      props.initialLinks,
    )
    restoreQueue()
    scene.value = cloneCanvasScene(props.initialScene)
    links.value = exportSessionLinks(session.value)
    etag.value = nextEtag
    internalAccessError.value = null
    if (nextNodeId !== prevNodeId) {
      setSelection(props.initialSelectedId ? [props.initialSelectedId] : [])
      viewport.value = normalizeCanvasViewport(props.initialViewport)
    } else if (props.initialSelectedId) {
      setSelection([props.initialSelectedId])
    }
    saveError.value = ''
    conflict.value = null
    rebaseNotice.value = ''
  },
)

watch(
  () => props.initialViewport,
  (next) => {
    const normalized = normalizeCanvasViewport(next)
    if (
      normalized.x !== viewport.value.x
      || normalized.y !== viewport.value.y
      || normalized.scale !== viewport.value.scale
    ) {
      viewport.value = normalized
    }
  },
)

watch(
  () => props.initialSelectedId,
  (nextId) => {
    if (nextId && scene.value.objects.some((o) => o.id === nextId)) {
      void focusObject(nextId)
    }
  },
)

watch(
  () => props.initialLinks,
  (nextLinks) => {
    if (effectiveAccessError.value) return
    session.value.links.clear()
    if (nextLinks) {
      for (const [objId, link] of Object.entries(nextLinks)) {
        attachObjectLink(session.value, objId, link)
      }
    }
    links.value = exportSessionLinks(session.value)
  },
)

function syncFromSession() {
  const nextScene = exportSessionScene(session.value)
  scene.value = nextScene
  links.value = exportSessionLinks(session.value)
  emit('sceneChange', cloneCanvasScene(nextScene), session.value.pendingQueue.slice(), links.value)
}

function addObject(kind: CanvasObjectKind) {
  if (effectiveReadOnly.value) return
  const id = crypto.randomUUID()
  const baseX = Math.round((120 - viewport.value.x) / viewport.value.scale)
  const baseY = Math.round((120 - viewport.value.y) / viewport.value.scale)
  const next: CanvasObject = {
    id,
    kind,
    x: baseX,
    y: baseY,
    width: kind === 'frame' ? 320 : kind === 'sticky' ? 200 : kind === 'ellipse' ? 120 : 160,
    height: kind === 'frame' ? 240 : kind === 'sticky' ? 120 : kind === 'ellipse' ? 80 : 80,
    text: kind === 'sticky' ? 'Заметка' : kind === 'frame' ? 'Фрейм' : kind === 'text' ? 'Текст' : '',
    fill: kind === 'sticky' ? '#FEF08A' : kind === 'frame' ? '#F8FAFC' : '#DBEAFE',
    stroke: '#334155',
    points: kind === 'line' || kind === 'connector' ? [baseX, baseY, baseX + 120, baseY] : undefined,
    zIndex: scene.value.objects.length,
  }
  if (applyLocalGesture(session.value, id, next)) {
    syncFromSession()
    setSelection([id])
  }
}

function updateSelected(patch: Partial<CanvasObject>) {
  if (effectiveReadOnly.value || !primarySelectedId.value) return
  const id = primarySelectedId.value
  const groupId = patch.x !== undefined || patch.y !== undefined ? crypto.randomUUID() : undefined
  if (applyLocalGesture(session.value, id, patch, crypto.randomUUID(), groupId)) {
    if (patch.x !== undefined || patch.y !== undefined || patch.width !== undefined || patch.height !== undefined) {
      syncAttachedConnectors(session.value, [id], groupId)
    }
    syncFromSession()
  }
}

function moveSelectedGroup(dx: number, dy: number) {
  if (effectiveReadOnly.value || selectedIds.value.length === 0) return
  if (moveObjectGroup(session.value, selectedIds.value, dx, dy)) {
    syncFromSession()
  }
}

function reorderSelected(direction: 'front' | 'back' | 'forward' | 'backward') {
  if (effectiveReadOnly.value || selectedIds.value.length === 0) return
  if (reorderObjectLayer(session.value, selectedIds.value, direction)) {
    syncFromSession()
  }
}

function toggleLockSelected() {
  if (effectiveReadOnly.value || !primarySelectedId.value) return
  if (toggleObjectLock(session.value, primarySelectedId.value)) {
    syncFromSession()
  }
}

function undoLocal() {
  if (saving.value || effectiveReadOnly.value) return
  if (undoLocalUncommitted(session.value)) {
    syncFromSession()
    setSelection(selectedIds.value)
  }
}

function deleteSelected() {
  if (effectiveReadOnly.value || selectedIds.value.length === 0) return
  const groupId = crypto.randomUUID()
  let deleted = false
  for (const id of selectedIds.value.slice()) {
    if (applyLocalGesture(session.value, id, null, crypto.randomUUID(), groupId)) {
      deleted = true
    }
  }
  if (deleted) {
    syncFromSession()
    setSelection([])
  }
}

function duplicateSelected() {
  if (effectiveReadOnly.value || !selectedObject.value) return
  const copyId = crypto.randomUUID()
  const src = selectedObject.value
  if (applyLocalGesture(session.value, copyId, {
    ...src,
    id: copyId,
    x: src.x + 24,
    y: src.y + 24,
    locked: false,
    zIndex: scene.value.objects.length,
  })) {
    syncFromSession()
    setSelection([copyId])
  }
}

function attachLinkToSelected() {
  if (effectiveReadOnly.value || !primarySelectedId.value) return
  const targetId = linkTargetDraft.value.trim()
  if (!targetId) {
    linkFormError.value = 'Укажите идентификатор связанного объекта'
    return
  }
  linkFormError.value = ''
  const nextLink: CanvasObjectLink = {
    kind: linkKindDraft.value,
    targetId,
    ...(linkKindDraft.value === 'task' ? { taskId: targetId } : {}),
    ...(linkLabelDraft.value.trim() ? { label: linkLabelDraft.value.trim() } : {}),
  }
  if (attachObjectLink(session.value, primarySelectedId.value, nextLink)) {
    links.value = exportSessionLinks(session.value)
    linkTargetDraft.value = ''
    linkLabelDraft.value = ''
    emit('linksChange', exportSessionLinks(session.value))
  }
}

function detachLinkFromSelected() {
  if (effectiveReadOnly.value || !primarySelectedId.value) return
  if (detachObjectLink(session.value, primarySelectedId.value)) {
    links.value = exportSessionLinks(session.value)
    emit('linksChange', exportSessionLinks(session.value))
  }
}

function openSelectedLink() {
  if (!primarySelectedId.value || !selectedLink.value) return
  emit('openLink', {
    objectId: primarySelectedId.value,
    link: { ...selectedLink.value },
  })
}

function selectNode(objectId: string, multi = false) {
  if (multi) {
    if (selectedIds.value.includes(objectId)) {
      setSelection(selectedIds.value.filter((id) => id !== objectId))
    } else {
      setSelection([...selectedIds.value, objectId])
    }
  } else {
    setSelection([objectId])
  }
}

function pan(dx: number, dy: number) {
  setViewport({ ...viewport.value, x: Math.round(viewport.value.x + dx), y: Math.round(viewport.value.y + dy) })
}

function zoom(delta: number) {
  const next = clampCanvasScale(viewport.value.scale + delta)
  setViewport({ ...viewport.value, scale: next })
}

function fitToScene() {
  const width = stageEl.value?.clientWidth || 960
  const height = stageEl.value?.clientHeight || 560
  setViewport(fitViewportToScene(scene.value, width, height, 48))
}

function resetViewport() {
  setViewport({ x: 0, y: 0, scale: 1 })
}

async function focusObject(objectId: string, multi = false) {
  const obj = scene.value.objects.find((item) => item.id === objectId)
  if (!obj) return
  selectNode(objectId, multi)
  await nextTick()
  const escapedId = typeof CSS !== 'undefined' && typeof CSS.escape === 'function' ? CSS.escape(objectId) : objectId
  const btn = stageEl.value?.querySelector<HTMLElement>(`[data-node-id="${escapedId}"]`)
  btn?.focus?.()
}

// Pointer drag state for pan mode vs object/group drag
type DragState =
  | { kind: 'pan'; startX: number; startY: number; originX: number; originY: number }
  | { kind: 'move'; startX: number; startY: number; lastDx: number; lastDy: number; groupId: string; movedIds: string[] }

let dragged = false

function onNodeClick(event: MouseEvent, id: string) {
  if (!dragged && mode.value === 'select') selectNode(id, event.shiftKey || event.ctrlKey || event.metaKey)
  dragged = false
}

function onStagePointerDown(event: PointerEvent) {
  if (mode.value !== 'pan') return
  dragState = {
    kind: 'pan',
    startX: event.clientX,
    startY: event.clientY,
    originX: viewport.value.x,
    originY: viewport.value.y,
  }
  window.addEventListener('pointermove', onWindowPointerMove)
  window.addEventListener('pointerup', onWindowPointerUp)
  window.addEventListener('pointercancel', onWindowPointerUp)
}

function onNodePointerDown(event: PointerEvent, item: CanvasObject) {
  dragged = false
  if (mode.value === 'pan') {
    onStagePointerDown(event)
    return
  }
  if (effectiveReadOnly.value || item.locked) return
  const alreadySelected = selectedIds.value.includes(item.id)
  const multi = event.shiftKey || event.ctrlKey || event.metaKey
  const activeIds = alreadySelected ? selectedIds.value.slice() : multi ? [...selectedIds.value, item.id] : [item.id]
  dragState = {
    kind: 'move',
    startX: event.clientX,
    startY: event.clientY,
    lastDx: 0,
    lastDy: 0,
    groupId: crypto.randomUUID(),
    movedIds: activeIds,
  }
  window.addEventListener('pointermove', onWindowPointerMove)
  window.addEventListener('pointerup', onWindowPointerUp)
  window.addEventListener('pointercancel', onWindowPointerUp)
}

function onWindowPointerMove(event: PointerEvent) {
  if (!dragState) return
  if (dragState.kind === 'pan') {
    setViewport({
      ...viewport.value,
      x: Math.round(dragState.originX + (event.clientX - dragState.startX)),
      y: Math.round(dragState.originY + (event.clientY - dragState.startY)),
    })
    return
  }
  if (effectiveReadOnly.value) return
  const totalDx = Math.round((event.clientX - dragState.startX) / viewport.value.scale)
  const totalDy = Math.round((event.clientY - dragState.startY) / viewport.value.scale)
  const stepDx = totalDx - dragState.lastDx
  const stepDy = totalDy - dragState.lastDy
  if (stepDx === 0 && stepDy === 0) return
  if (!dragged) setSelection(dragState.movedIds)
  dragged = true
  dragState.lastDx = totalDx
  dragState.lastDy = totalDy
  if (moveObjectGroup(session.value, dragState.movedIds, stepDx, stepDy, dragState.groupId)) {
    syncFromSession()
  }
}

function onWindowPointerUp() {
  dragState = null
  window.removeEventListener('pointermove', onWindowPointerMove)
  window.removeEventListener('pointerup', onWindowPointerUp)
  window.removeEventListener('pointercancel', onWindowPointerUp)
}

function applyRebasedBase(baseScene: CanvasScene, baseEtag: string) {
  const { rebasedCount, skippedDeletedCount } = rebasePendingOntoBase(session.value, baseScene, baseEtag)
  etag.value = baseEtag
  conflict.value = null
  saveError.value = ''
  emit('rebased', baseEtag, cloneCanvasScene(exportSessionScene(session.value)))
  syncFromSession()
  setSelection(selectedIds.value)
  rebaseNotice.value = skippedDeletedCount > 0
    ? `Актуальная база загружена (${baseEtag}). Перенесено правок: ${rebasedCount}, пропущено удалённых: ${skippedDeletedCount}. Проверьте и сохраните.`
    : `Актуальная база загружена (${baseEtag}). Локальных правок к проверке: ${rebasedCount}.`
}

async function save() {
  if (effectiveReadOnly.value || saving.value) return
  saving.value = true
  saveError.value = ''
  try {
    if (props.createDocument) {
      try {
        await props.createDocument()
      } catch (error) {
        saveError.value = error instanceof Error ? error.message : 'Не удалось создать доску.'
      }
      return
    }
    const owner = session.value
    const sent = cloneCanvasScene(scene.value)
    const sentCount = owner.pendingQueue.length
    const result = await saveCanvasSnapshot(props.nodeId, sent, etag.value, props.request)
    if (owner !== session.value || disposed || props.loading) return
    if (result.status === 'saved') {
      etag.value = result.etag
      conflict.value = null
      rebaseNotice.value = ''
      owner.pendingQueue.splice(0, sentCount)
      owner.revisionId = result.etag
      emit('saved', result.etag, sent)
      syncFromSession()
    } else if (result.status === 'conflict') {
      conflict.value = result.conflict
    } else if (result.status === 'forbidden' || result.status === 'not_found') {
      const err: CanvasAccessError = { statusCode: result.statusCode, message: result.message }
      internalAccessError.value = err
      session.value = createCanvasSession(emptyCanvasScene(), 'revoked', session.value.epoch + 1)
      session.value.status = 'revoked'
      scene.value = emptyCanvasScene()
      links.value = {}
      selectedIds.value = []
      conflict.value = null
      emit('accessDenied', err)
    } else {
      saveError.value = result.message
    }
  } finally {
    saving.value = false
  }
}

function onKeyDown(event: KeyboardEvent) {
  if (event.defaultPrevented) return
  const target = event.target as HTMLElement | null
  const isTyping = target && ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName)

  if (event.key === 'Escape') {
    emit('close')
    return
  }
  if (isTyping || effectiveReadOnly.value) return

  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'z') {
    event.preventDefault()
    undoLocal()
    return
  }
  if (selectedIds.value.length > 0 && ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)) {
    event.preventDefault()
    const step = event.shiftKey ? 40 : 10
    if (event.key === 'ArrowLeft') moveSelectedGroup(-step, 0)
    else if (event.key === 'ArrowRight') moveSelectedGroup(step, 0)
    else if (event.key === 'ArrowUp') moveSelectedGroup(0, -step)
    else if (event.key === 'ArrowDown') moveSelectedGroup(0, step)
  }
}

onMounted(() => window.addEventListener('keydown', onKeyDown))
let disposed = false
onBeforeUnmount(() => {
  disposed = true
  window.removeEventListener('keydown', onKeyDown)
  onWindowPointerUp()
})

function linkTask(id: string, taskId: string, label: string) {
  if (effectiveReadOnly.value || !attachObjectLink(session.value, id, { kind: 'task', taskId, label })) return
  links.value = exportSessionLinks(session.value)
  emit('linksChange', links.value)
}

defineExpose({
  save,
  linkTask,
  applyRebasedBase,
  focusObject,
  fitToScene,
  resetViewport,
  getViewport: () => ({ ...viewport.value }),
  getSelectedIds: () => [...selectedIds.value],
})
</script>

<template>
  <section class="canvas-editor" aria-label="Редактор свободного холста">
    <header class="canvas-toolbar">
      <div class="canvas-title">
        <strong>{{ effectiveAccessError ? 'Доска' : title }}</strong>
        <span
          class="canvas-badge"
          :data-sync-state="effectiveAccessError ? 'revoked' : (etag ? (pendingCount ? 'dirty' : 'saved') : 'local-draft')"
        >
          {{ syncLabel }}
        </span>
        <span v-if="pendingCount > 0 && !effectiveAccessError" class="canvas-badge" data-testid="canvas-pending-count">
          В очереди: {{ pendingCount }}
        </span>
        <span v-if="effectiveReadOnly && !effectiveAccessError" class="canvas-badge" data-testid="canvas-readonly-badge">
          Только чтение
        </span>
        <span v-if="showProcessDisclaimer && !effectiveAccessError" class="canvas-badge canvas-badge--info" data-testid="canvas-process-disclaimer">
          Визуальная схема — не исполняемый процесс
        </span>
      </div>

      <div class="canvas-actions">
        <FxButton
          v-if="!effectiveAccessError"
          size="small"
          :type="objectListOpen ? 'primary' : 'default'"
          :aria-pressed="objectListOpen"
          data-testid="canvas-objects-toggle"
          @click="objectListOpen = !objectListOpen"
        >
          Объекты ({{ scene.objects.length }})
        </FxButton>
        <FxButton
          v-if="!effectiveReadOnly"
          type="primary"
          size="small"
          :loading="saving"
          data-testid="canvas-save-btn"
          @click="save"
        >
          Сохранить
        </FxButton>
        <FxButton size="small" @click="emit('close')">Закрыть</FxButton>
      </div>
    </header>

    <FxAlert
      v-if="effectiveAccessError"
      type="error"
      data-testid="canvas-access-error"
      :title="effectiveAccessError.message"
    >
      <div class="canvas-alert-actions">
        <FxButton size="small" data-testid="canvas-retry-access" @click="emit('retryLoad')">
          Повторить проверку
        </FxButton>
        <FxButton size="small" @click="emit('close')">К галерее</FxButton>
      </div>
    </FxAlert>

    <template v-else>
      <FxAlert
        v-if="loadError"
        type="error"
        data-testid="canvas-load-error"
        :title="loadError"
      >
        <FxButton size="small" data-testid="canvas-retry-load" @click="emit('retryLoad')">
          Повторить загрузку
        </FxButton>
      </FxAlert>

      <FxAlert
        v-if="saveError"
        type="error"
        data-testid="canvas-save-error"
        :title="saveError"
      >
        <FxButton size="small" data-testid="canvas-retry-save" :loading="saving" @click="save">
          Повторить сохранение
        </FxButton>
      </FxAlert>

      <FxAlert
        v-if="conflict"
        type="warning"
        data-testid="canvas-conflict-alert"
        :title="`Холст был изменён в другой сессии (${conflict.statusCode}). Ваша локальная правка сохранена.`"
      >
        <FxButton size="small" :disabled="saving || loading" data-testid="canvas-reload-base" @click="emit('reloadBase')">
          Загрузить актуальную базу и перенести правку
        </FxButton>
      </FxAlert>

      <FxAlert
        v-if="rebaseNotice"
        type="info"
        data-testid="canvas-rebase-notice"
        :title="rebaseNotice"
      />

      <div class="canvas-body">
        <aside class="canvas-tools-rail" aria-label="Инструменты холста">
          <div class="canvas-mode-group" role="group" aria-label="Режим взаимодействия">
            <FxButton
              size="small"
              :type="mode === 'select' ? 'primary' : 'default'"
              :aria-pressed="mode === 'select'"
              data-testid="canvas-mode-select"
              @click="mode = 'select'"
            >
              Выбор
            </FxButton>
            <FxButton
              size="small"
              :type="mode === 'pan' ? 'primary' : 'default'"
              :aria-pressed="mode === 'pan'"
              data-testid="canvas-mode-pan"
              @click="mode = 'pan'"
            >
              Рука
            </FxButton>
          </div>

          <div class="canvas-palette" role="toolbar" aria-label="Палитра фигур">
            <FxButton
              v-for="tool in palette"
              :key="tool.kind"
              size="small"
              :disabled="effectiveReadOnly"
              :data-tool-kind="tool.kind"
              @click="addObject(tool.kind)"
            >
              {{ tool.label }}
            </FxButton>
          </div>
        </aside>

        <aside
          v-if="objectListOpen"
          class="canvas-objects-panel"
          aria-label="Список объектов холста"
          data-testid="canvas-objects-panel"
        >
          <div class="canvas-objects-panel__head">
            <h3>Объекты</h3>
            <FxButton size="small" @click="objectListOpen = false">Скрыть</FxButton>
          </div>
          <input
            v-model="objectSearch"
            type="search"
            class="canvas-objects-search"
            data-testid="canvas-object-search"
            placeholder="Поиск узла по тексту, типу или связи"
            aria-label="Поиск объекта на холсте"
          />
          <ul v-if="filteredObjectList.length > 0" class="canvas-objects-list">
            <li v-for="item in filteredObjectList" :key="item.id">
              <button
                type="button"
                class="canvas-objects-item"
                :class="{ 'is-selected': selectedIds.includes(item.id) }"
                :data-object-list-item="item.id"
                @click="focusObject(item.id, $event.shiftKey || $event.ctrlKey || $event.metaKey)"
              >
                <span class="canvas-objects-item__name">{{ item.text || kindLabels[item.kind] }}</span>
                <span class="canvas-objects-item__meta">
                  {{ kindLabels[item.kind] }}
                  <template v-if="item.locked"> · Заблокирован</template>
                  <template v-if="links[item.id]"> · Связь: {{ getLinkKindLabel(links[item.id]!.kind) }}</template>
                </span>
              </button>
            </li>
          </ul>
          <p v-else class="canvas-objects-empty">Ничего не найдено</p>
        </aside>

        <div class="canvas-stage-wrap">
          <FxButton
            v-if="!selectedIds.length && pendingCount && !effectiveReadOnly"
            size="small" :disabled="saving" data-testid="canvas-undo-btn" @click="undoLocal"
          >Отменить</FxButton>
          <div
            v-if="selectedIds.length > 0 && !effectiveReadOnly"
            class="canvas-selection-bar"
            role="toolbar"
            aria-label="Команды выделения"
            data-testid="canvas-selection-bar"
          >
            <span class="canvas-selection-count">Выделено: {{ selectedIds.length }}</span>
            <FxButton size="small" title="Сдвинуть влево" data-testid="canvas-move-left" @click="moveSelectedGroup(-20, 0)">←</FxButton>
            <FxButton size="small" title="Сдвинуть вверх" data-testid="canvas-move-up" @click="moveSelectedGroup(0, -20)">↑</FxButton>
            <FxButton size="small" title="Сдвинуть вниз" data-testid="canvas-move-down" @click="moveSelectedGroup(0, 20)">↓</FxButton>
            <FxButton size="small" title="Сдвинуть вправо" data-testid="canvas-move-right" @click="moveSelectedGroup(20, 0)">→</FxButton>
            <FxButton size="small" :disabled="saving || pendingCount === 0" data-testid="canvas-undo-btn" @click="undoLocal">
              Отменить
            </FxButton>
            <FxButton size="small" data-testid="canvas-layer-front" @click="reorderSelected('front')">Выше</FxButton>
            <FxButton size="small" data-testid="canvas-layer-back" @click="reorderSelected('back')">Ниже</FxButton>
            <FxButton
              v-if="selectedObject"
              size="small"
              data-testid="canvas-lock-toggle"
              @click="toggleLockSelected"
            >
              {{ selectedObject.locked ? 'Разблокировать' : 'Заблокировать' }}
            </FxButton>
            <FxButton
              v-if="selectedObject"
              size="small"
              data-testid="canvas-duplicate-btn"
              @click="duplicateSelected"
            >
              Дублировать
            </FxButton>
            <FxButton
              v-if="selectedObject"
              size="small"
              data-testid="canvas-create-task-btn"
              @click="emit('createTaskFromObject', selectedObject.id)"
            >
              Задача
            </FxButton>
            <FxButton size="small" data-testid="canvas-delete-btn" @click="deleteSelected">Удалить</FxButton>
          </div>

          <div
            ref="stageEl"
            class="canvas-stage-viewport"
            :class="`is-mode-${mode}`"
            tabindex="0"
            role="region"
            aria-label="Сцена холста"
            @pointerdown="onStagePointerDown"
          >
            <div
              class="canvas-stage"
              data-testid="canvas-stage"
              :style="{ transform: `translate(${viewport.x}px, ${viewport.y}px) scale(${viewport.scale})` }"
            >
              <svg
                v-if="connectorObjects.length > 0"
                class="canvas-connectors"
                :width="connectorSvgBounds.width"
                :height="connectorSvgBounds.height"
                aria-hidden="true"
              >
                <defs>
                  <marker
                    id="canvas-arrow-end"
                    markerWidth="10"
                    markerHeight="7"
                    refX="9"
                    refY="3.5"
                    orient="auto"
                  >
                    <polygon points="0 0, 10 3.5, 0 7" fill="#334155" />
                  </marker>
                </defs>
                <line
                  v-for="conn in connectorObjects"
                  :key="conn.id"
                  :data-connector-id="conn.id"
                  :x1="connectorLineCoords(conn).x1"
                  :y1="connectorLineCoords(conn).y1"
                  :x2="connectorLineCoords(conn).x2"
                  :y2="connectorLineCoords(conn).y2"
                  :stroke="conn.stroke ?? '#334155'"
                  stroke-width="2"
                  :marker-end="conn.kind === 'connector' ? 'url(#canvas-arrow-end)' : undefined"
                />
              </svg>

              <button
                v-for="item in shapeObjects"
                :key="item.id"
                type="button"
                class="canvas-node"
                :class="{
                  'is-selected': selectedIds.includes(item.id),
                  'is-locked': Boolean(item.locked),
                  'is-frame': item.kind === 'frame',
                  'is-ellipse': item.kind === 'ellipse',
                }"
                :data-node-id="item.id"
                :data-locked="item.locked ? 'true' : undefined"
                :data-has-link="links[item.id] ? 'true' : undefined"
                :style="{
                  left: `${item.x}px`,
                  top: `${item.y}px`,
                  width: item.width ? `${item.width}px` : undefined,
                  height: item.height ? `${item.height}px` : undefined,
                  background: item.fill ?? 'transparent',
                  borderColor: item.stroke ?? '#334155',
                  zIndex: item.zIndex ?? 0,
                }"
                @pointerdown.stop="onNodePointerDown($event, item)"
                @click.stop="onNodeClick($event, item.id)"
              >
                <span class="canvas-node__text">{{ item.text || item.kind }}</span>
                <span v-if="item.locked" class="canvas-node__meta" aria-label="Заблокирован">Забл.</span>
                <span v-if="links[item.id]" class="canvas-node__link-badge">
                  {{ getLinkKindLabel(links[item.id]!.kind) }}
                </span>
              </button>
            </div>
          </div>

          <footer class="canvas-viewport-bar" aria-label="Управление видом холста" data-testid="canvas-viewport-bar">
            <div class="canvas-viewport-group">
              <FxButton size="small" data-testid="canvas-zoom-out" @click="zoom(-0.1)">−</FxButton>
              <span class="canvas-zoom" data-testid="canvas-zoom-value">{{ Math.round(viewport.scale * 100) }}%</span>
              <FxButton size="small" data-testid="canvas-zoom-in" @click="zoom(0.1)">+</FxButton>
              <FxButton size="small" data-testid="canvas-fit-btn" @click="fitToScene">Вместить</FxButton>
              <FxButton size="small" data-testid="canvas-reset-view-btn" @click="resetViewport">100%</FxButton>
            </div>
            <div class="canvas-viewport-group">
              <FxButton size="small" @click="pan(-40, 0)">←</FxButton>
              <FxButton size="small" @click="pan(40, 0)">→</FxButton>
              <FxButton size="small" @click="pan(0, -40)">↑</FxButton>
              <FxButton size="small" @click="pan(0, 40)">↓</FxButton>
              <span class="canvas-mode-indicator" data-testid="canvas-mode-indicator">
                {{ mode === 'pan' ? 'Рука' : 'Выбор' }}
              </span>
            </div>
          </footer>
        </div>

        <aside v-if="selectedObject" class="canvas-inspector" aria-label="Свойства объекта">
          <h3>Свойства ({{ kindLabels[selectedObject.kind] }})</h3>
          <label>
            Текст
            <input
              type="text"
              :value="selectedObject.text ?? ''"
              :disabled="effectiveReadOnly"
              @input="updateSelected({ text: ($event.target as HTMLInputElement).value })"
            />
          </label>
          <div class="canvas-inspector__coords">
            <label>
              X
              <input
                type="number"
                :value="selectedObject.x"
                :disabled="effectiveReadOnly || Boolean(selectedObject.locked)"
                @input="updateSelected({ x: Number(($event.target as HTMLInputElement).value) })"
              />
            </label>
            <label>
              Y
              <input
                type="number"
                :value="selectedObject.y"
                :disabled="effectiveReadOnly || Boolean(selectedObject.locked)"
                @input="updateSelected({ y: Number(($event.target as HTMLInputElement).value) })"
              />
            </label>
          </div>

          <section class="canvas-links" data-testid="canvas-links-section" aria-label="Связи с объектами CRM">
            <h4>Связи</h4>
            <div v-if="selectedLink" class="canvas-link-card" data-testid="canvas-active-link">
              <div class="canvas-link-card__info">
                <strong>{{ getLinkKindLabel(selectedLink.kind) }}</strong>
                <span>{{ selectedLink.label || getLinkTargetId(selectedLink) }}</span>
              </div>
              <div class="canvas-link-card__actions">
                <FxButton
                  type="primary"
                  size="small"
                  data-testid="canvas-open-link-btn"
                  @click="openSelectedLink"
                >
                  Открыть связь
                </FxButton>
                <FxButton
                  v-if="!effectiveReadOnly"
                  size="small"
                  data-testid="canvas-detach-link-btn"
                  @click="detachLinkFromSelected"
                >
                  Открепить
                </FxButton>
              </div>
            </div>

            <form
              v-if="!effectiveReadOnly"
              class="canvas-link-form"
              @submit.prevent="attachLinkToSelected"
            >
              <label>
                Тип объекта
                <select v-model="linkKindDraft" data-testid="canvas-link-kind">
                  <option value="task">Задача</option>
                  <option value="deal">Сделка</option>
                  <option value="project">Проект</option>
                  <option value="document">Документ</option>
                </select>
              </label>
              <label>
                Идентификатор
                <input
                  v-model="linkTargetDraft"
                  type="text"
                  data-testid="canvas-link-target"
                  placeholder="ID задачи или сделки"
                />
              </label>
              <label>
                Подпись (необязательно)
                <input
                  v-model="linkLabelDraft"
                  type="text"
                  data-testid="canvas-link-label"
                  placeholder="Короткое название"
                />
              </label>
              <p v-if="linkFormError" class="canvas-link-error" role="alert">{{ linkFormError }}</p>
              <FxButton size="small" attr-type="submit" data-testid="canvas-attach-link-btn">
                Привязать
              </FxButton>
            </form>
          </section>
        </aside>
      </div>
    </template>
  </section>
</template>

<style scoped>
.canvas-editor { display: flex; flex-direction: column; height: 100%; min-height: 460px; background: var(--fx-bg-canvas, #fff); border: 1px solid var(--fx-border, #e2e8f0); border-radius: 8px; overflow: hidden; }
.canvas-toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; padding: 8px 12px; border-bottom: 1px solid var(--fx-border, #e2e8f0); }
.canvas-title, .canvas-actions, .canvas-viewport-group, .canvas-alert-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; min-width: 0; }
.canvas-badge { font-size: 12px; padding: 2px 6px; border-radius: 4px; background: #f1f5f9; color: #334155; }
.canvas-badge[data-sync-state='local-draft'], .canvas-badge[data-sync-state='dirty'] { background: #fef3c7; color: #92400e; }
.canvas-badge[data-sync-state='saved'] { background: #dcfce7; color: #166534; }
.canvas-badge[data-sync-state='revoked'] { background: #fee2e2; color: #991b1b; }
.canvas-badge--info { background: #e0f2fe; color: #075985; }
.canvas-body { position: relative; flex: 1; display: flex; overflow: hidden; min-height: 360px; min-width: 0; }
.canvas-tools-rail { width: 148px; flex-shrink: 0; padding: 10px 8px; border-right: 1px solid var(--fx-border, #e2e8f0); display: flex; flex-direction: column; gap: 10px; background: #f8fafc; overflow-y: auto; }
.canvas-mode-group, .canvas-palette { display: flex; flex-direction: column; gap: 6px; }
.canvas-objects-panel { width: 240px; flex-shrink: 0; padding: 10px; border-right: 1px solid var(--fx-border, #e2e8f0); display: flex; flex-direction: column; gap: 8px; background: #fff; overflow-y: auto; }
.canvas-objects-panel__head { display: flex; align-items: center; justify-content: space-between; gap: 6px; }
.canvas-objects-panel__head h3 { margin: 0; font-size: 14px; }
.canvas-objects-search { width: 100%; padding: 6px 8px; border-radius: 6px; border: 1px solid var(--fx-border, #cbd5e1); font-size: 12px; }
.canvas-objects-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 4px; }
.canvas-objects-item { width: 100%; text-align: left; border: 1px solid var(--fx-border, #e2e8f0); border-radius: 6px; padding: 6px 8px; background: #fff; cursor: pointer; display: flex; flex-direction: column; gap: 2px; }
.canvas-objects-item.is-selected { border-color: #2563eb; background: #eff6ff; }
.canvas-objects-item__name { font-size: 13px; font-weight: 500; overflow-wrap: anywhere; }
.canvas-objects-item__meta { font-size: 11px; color: #64748b; }
.canvas-objects-empty { font-size: 12px; color: #64748b; margin: 0; }
.canvas-stage-wrap { flex: 1; display: flex; flex-direction: column; min-width: 0; position: relative; }
.canvas-selection-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; padding: 6px 10px; border-bottom: 1px solid var(--fx-border, #e2e8f0); background: #f8fafc; }
.canvas-selection-count { font-size: 12px; font-weight: 600; color: #1e293b; margin-right: 4px; }
.canvas-stage-viewport { flex: 1; position: relative; overflow: hidden; min-height: 280px; background-image: radial-gradient(#cbd5e1 1px, transparent 1px); background-size: 24px 24px; }
.canvas-stage-viewport.is-mode-pan { cursor: grab; touch-action: none; }
.canvas-stage { position: relative; width: 100%; height: 100%; transform-origin: 0 0; }
.canvas-connectors { position: absolute; left: 0; top: 0; pointer-events: none; overflow: visible; }
.canvas-node { position: absolute; border: 1px solid #334155; border-radius: 6px; padding: 6px; text-align: left; cursor: pointer; display: flex; flex-direction: column; justify-content: flex-start; gap: 4px; overflow: hidden; }
.canvas-node.is-ellipse { border-radius: 999px; align-items: center; justify-content: center; text-align: center; }
.canvas-node.is-frame { border-style: dashed; }
.canvas-node.is-selected { outline: 2px solid #2563eb; outline-offset: 2px; }
.canvas-node.is-locked { border-style: dotted; cursor: default; }
.canvas-node__text { font-size: 13px; overflow-wrap: anywhere; }
.canvas-node__meta, .canvas-node__link-badge { font-size: 10px; padding: 1px 5px; border-radius: 999px; background: rgba(15, 23, 42, 0.08); align-self: flex-start; }
.canvas-node__link-badge { background: #dbeafe; color: #1e40af; }
.canvas-viewport-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; padding: 6px 10px; border-top: 1px solid var(--fx-border, #e2e8f0); background: #f8fafc; }
.canvas-zoom { min-width: 44px; text-align: center; font-size: 12px; font-variant-numeric: tabular-nums; }
.canvas-mode-indicator { font-size: 12px; color: #475569; padding-left: 4px; }
.canvas-inspector { width: 260px; flex-shrink: 0; padding: 12px; border-left: 1px solid var(--fx-border, #e2e8f0); display: flex; flex-direction: column; gap: 10px; overflow-y: auto; background: #fff; }
.canvas-inspector h3, .canvas-inspector h4 { margin: 0; font-size: 14px; }
.canvas-inspector label { display: flex; flex-direction: column; gap: 4px; font-size: 12px; }
.canvas-inspector input, .canvas-inspector select { padding: 5px 8px; border: 1px solid var(--fx-border, #cbd5e1); border-radius: 6px; font-size: 13px; }
.canvas-inspector__coords { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
.canvas-links { border-top: 1px solid var(--fx-border, #e2e8f0); padding-top: 10px; display: flex; flex-direction: column; gap: 8px; }
.canvas-link-card { border: 1px solid #bfdbfe; background: #eff6ff; border-radius: 6px; padding: 8px; display: flex; flex-direction: column; gap: 6px; }
.canvas-link-card__info { display: flex; flex-direction: column; gap: 2px; font-size: 12px; overflow-wrap: anywhere; }
.canvas-link-card__actions { display: flex; flex-wrap: wrap; gap: 6px; }
.canvas-link-form { display: flex; flex-direction: column; gap: 6px; }
.canvas-link-error { margin: 0; font-size: 12px; color: #b91c1c; }
@media (max-width: 767px) {
  .canvas-body { flex-direction: column; }
  .canvas-tools-rail { width: 100%; border-right: none; border-bottom: 1px solid var(--fx-border, #e2e8f0); }
  .canvas-mode-group, .canvas-palette { flex-direction: row; flex-wrap: wrap; }
  .canvas-tools-rail :deep(button), .canvas-viewport-bar :deep(button), .canvas-selection-bar :deep(button) { min-height: 44px; min-width: 44px; }
  .canvas-objects-panel { width: 100%; border-right: none; border-bottom: 1px solid var(--fx-border, #e2e8f0); max-height: 220px; }
  .canvas-stage-viewport { min-height: 280px; }
  .canvas-inspector { width: 100%; border-left: none; border-top: 1px solid var(--fx-border, #e2e8f0); }
}
</style>
