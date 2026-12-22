<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import {
  cloneCanvasScene,
  emptyCanvasScene,
  saveCanvasSnapshot,
  type CanvasConflictState,
  type CanvasObject,
  type CanvasObjectKind,
  type CanvasScene,
  type CanvasViewport,
} from './scene'
import {
  applyLocalGesture,
  createCanvasSession,
  exportSessionScene,
  undoLocalUncommitted,
} from './sceneSession'

const props = withDefaults(defineProps<{
  nodeId: string
  title?: string
  initialScene?: CanvasScene
  initialEtag?: string
  readOnly?: boolean
}>(), {
  title: 'Свободный холст',
  initialScene: () => emptyCanvasScene(),
  initialEtag: '',
  readOnly: false,
})

const emit = defineEmits<{
  close: []
  saved: [etag: string, scene: CanvasScene]
  sceneChange: [scene: CanvasScene]
  reloadBase: []
  createTaskFromObject: [objectId: string]
  exportSvg: []
}>()

const session = ref(createCanvasSession(cloneCanvasScene(props.initialScene), props.initialEtag || 'head'))
const scene = ref<CanvasScene>(cloneCanvasScene(props.initialScene))
const etag = ref(props.initialEtag)
const selectedId = ref<string | null>(null)
const viewport = ref<CanvasViewport>({ x: 0, y: 0, scale: 1 })
const saving = ref(false)
const saveError = ref('')
const conflict = ref<CanvasConflictState | null>(null)
const dirty = ref(false)
const pendingCount = computed(() => session.value.pendingQueue.length)
const syncLabel = computed(() => {
  if (!etag.value) return 'Локальный черновик'
  if (dirty.value || pendingCount.value > 0) return 'Не сохранено'
  return 'Сохранено'
})

watch(
  () => [props.nodeId, props.initialEtag] as const,
  ([nextNodeId, nextEtag], [prevNodeId]) => {
    if (nextNodeId === prevNodeId && nextEtag === etag.value) return
    session.value = createCanvasSession(cloneCanvasScene(props.initialScene), nextEtag || 'head')
    scene.value = cloneCanvasScene(props.initialScene)
    etag.value = nextEtag
    if (nextNodeId !== prevNodeId) {
      selectedId.value = null
      viewport.value = { x: 0, y: 0, scale: 1 }
    }
    saveError.value = ''
    conflict.value = null
    dirty.value = false
  },
)

function syncFromSession() {
  const nextScene = exportSessionScene(session.value)
  scene.value = nextScene
  dirty.value = true
  emit('sceneChange', cloneCanvasScene(nextScene))
}

const selectedObject = computed<CanvasObject | null>(
  () => scene.value.objects.find((item) => item.id === selectedId.value) ?? null,
)

const palette: ReadonlyArray<{ kind: CanvasObjectKind; label: string }> = [
  { kind: 'frame', label: 'Рамка' },
  { kind: 'sticky', label: 'Стикер' },
  { kind: 'rect', label: 'Прямоугольник' },
  { kind: 'ellipse', label: 'Эллипс' },
  { kind: 'text', label: 'Текст' },
  { kind: 'line', label: 'Линия' },
  { kind: 'connector', label: 'Соединитель' },
]

function addObject(kind: CanvasObjectKind) {
  if (props.readOnly) return
  const id = crypto.randomUUID()
  const baseX = Math.round(120 - viewport.value.x)
  const baseY = Math.round(120 - viewport.value.y)
  const next: CanvasObject = {
    id,
    kind,
    x: baseX,
    y: baseY,
    width: kind === 'frame' ? 320 : kind === 'sticky' ? 200 : 160,
    height: kind === 'frame' ? 240 : kind === 'sticky' ? 120 : 80,
    text: kind === 'sticky' ? 'Заметка' : kind === 'frame' ? 'Фрейм' : kind === 'text' ? 'Текст' : '',
    fill: kind === 'sticky' ? '#FEF08A' : kind === 'frame' ? '#F8FAFC' : '#DBEAFE',
    stroke: '#334155',
    points: kind === 'line' || kind === 'connector' ? [baseX, baseY, baseX + 120, baseY] : undefined,
    zIndex: scene.value.objects.length,
  }
  if (applyLocalGesture(session.value, id, next)) {
    syncFromSession()
    selectedId.value = id
  }
}

function updateSelected(patch: Partial<CanvasObject>) {
  if (props.readOnly || !selectedId.value) return
  if (applyLocalGesture(session.value, selectedId.value, patch)) {
    syncFromSession()
  }
}

function undoLocal() {
  if (props.readOnly) return
  if (undoLocalUncommitted(session.value)) {
    syncFromSession()
  }
}

function deleteSelected() {
  if (props.readOnly || !selectedId.value) return
  if (applyLocalGesture(session.value, selectedId.value, null)) {
    syncFromSession()
    selectedId.value = null
  }
}

function duplicateSelected() {
  if (props.readOnly || !selectedObject.value) return
  const copyId = crypto.randomUUID()
  const src = selectedObject.value
  if (applyLocalGesture(session.value, copyId, {
    ...src,
    id: copyId,
    x: src.x + 24,
    y: src.y + 24,
    locked: false,
  })) {
    syncFromSession()
    selectedId.value = copyId
  }
}

function pan(dx: number, dy: number) {
  viewport.value = { ...viewport.value, x: viewport.value.x + dx, y: viewport.value.y + dy }
}

function zoom(delta: number) {
  const next = Math.min(3, Math.max(0.25, Number((viewport.value.scale + delta).toFixed(2))))
  viewport.value = { ...viewport.value, scale: next }
}

async function save() {
  if (props.readOnly || saving.value) return
  saving.value = true
  saveError.value = ''
  try {
    const result = await saveCanvasSnapshot(props.nodeId, scene.value, etag.value)
    if (result.status === 'saved') {
      etag.value = result.etag
      dirty.value = false
      conflict.value = null
      session.value.pendingQueue = []
      session.value.revisionId = result.etag
      emit('saved', result.etag, cloneCanvasScene(scene.value))
    } else if (result.status === 'conflict') {
      conflict.value = result.conflict
    } else {
      saveError.value = result.message
    }
  } finally {
    saving.value = false
  }
}

function onKeyDown(event: KeyboardEvent) {
  if (event.defaultPrevented) return
  if (event.key === 'Escape') {
    emit('close')
  }
}

onMounted(() => window.addEventListener('keydown', onKeyDown))
onBeforeUnmount(() => window.removeEventListener('keydown', onKeyDown))
</script>

<template>
  <section class="canvas-editor" aria-label="Редактор свободного холста">
    <header class="canvas-toolbar">
      <div class="canvas-title">
        <strong>{{ title }}</strong>
        <span
          class="canvas-badge"
          :data-sync-state="etag ? (dirty || pendingCount > 0 ? 'dirty' : 'saved') : 'local-draft'"
        >
          {{ syncLabel }}
        </span>
        <span v-if="readOnly" class="canvas-badge">Только чтение</span>
      </div>
      <div class="canvas-palette" role="toolbar" aria-label="Палитра фигур">
        <FxButton
          v-for="tool in palette"
          :key="tool.kind"
          size="small"
          :disabled="readOnly"
          @click="addObject(tool.kind)"
        >
          {{ tool.label }}
        </FxButton>
      </div>
      <div class="canvas-actions">
        <FxButton size="small" @click="zoom(-0.1)">−</FxButton>
        <span class="canvas-zoom">{{ Math.round(viewport.scale * 100) }}%</span>
        <FxButton size="small" @click="zoom(0.1)">+</FxButton>
        <FxButton size="small" @click="pan(-40, 0)">←</FxButton>
        <FxButton size="small" @click="pan(40, 0)">→</FxButton>
        <FxButton v-if="!readOnly" type="primary" size="small" :loading="saving" @click="save">
          Сохранить
        </FxButton>
        <FxButton size="small" @click="emit('close')">Закрыть</FxButton>
      </div>
    </header>

    <FxAlert v-if="saveError" type="error" :title="saveError" />
    <FxAlert
      v-if="conflict"
      type="warning"
      title="Холст был изменён в другой сессии (412). Ваша локальная правка сохранена."
    >
      <FxButton size="small" @click="emit('reloadBase')">
        Загрузить актуальную базу и перенести правку
      </FxButton>
    </FxAlert>

    <div class="canvas-body">
      <div
        class="canvas-stage"
        tabindex="0"
        role="region"
        aria-label="Сцена холста"
        :style="{ transform: `translate(${viewport.x}px, ${viewport.y}px) scale(${viewport.scale})` }"
      >
        <button
          v-for="item in scene.objects"
          :key="item.id"
          type="button"
          class="canvas-node"
          :class="{ 'is-selected': item.id === selectedId }"
          :style="{
            left: `${item.x}px`,
            top: `${item.y}px`,
            width: item.width ? `${item.width}px` : undefined,
            height: item.height ? `${item.height}px` : undefined,
            background: item.fill ?? 'transparent',
            borderColor: item.stroke ?? '#334155',
          }"
          @click="selectedId = item.id"
        >
          <span>{{ item.text || item.kind }}</span>
        </button>
      </div>

      <aside v-if="selectedObject" class="canvas-inspector" aria-label="Свойства объекта">
        <h3>Свойства ({{ selectedObject.kind }})</h3>
        <label>
          Текст
          <input
            type="text"
            :value="selectedObject.text ?? ''"
            :disabled="readOnly"
            @input="updateSelected({ text: ($event.target as HTMLInputElement).value })"
          />
        </label>
        <label>
          X
          <input
            type="number"
            :value="selectedObject.x"
            :disabled="readOnly"
            @input="updateSelected({ x: Number(($event.target as HTMLInputElement).value) })"
          />
        </label>
        <label>
          Y
          <input
            type="number"
            :value="selectedObject.y"
            :disabled="readOnly"
            @input="updateSelected({ y: Number(($event.target as HTMLInputElement).value) })"
          />
        </label>
      </aside>
    </div>
  </section>
</template>

<style scoped>
.canvas-editor { display: flex; flex-direction: column; height: 100%; min-height: 460px; background: var(--fx-bg-canvas, #fff); }
.canvas-toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; padding: 8px 12px; border-bottom: 1px solid var(--fx-border, #e2e8f0); }
.canvas-title, .canvas-palette, .canvas-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; min-width: 0; }
.canvas-badge { font-size: 12px; padding: 2px 6px; border-radius: 4px; background: #f1f5f9; color: #334155; }
.canvas-badge[data-sync-state='local-draft'], .canvas-badge[data-sync-state='dirty'] { background: #fef3c7; color: #92400e; }
.canvas-badge[data-sync-state='saved'] { background: #dcfce7; color: #166534; }
.canvas-zoom { min-width: 44px; text-align: center; font-variant-numeric: tabular-nums; }
.canvas-body { position: relative; flex: 1; display: flex; overflow: hidden; min-height: 360px; }
.canvas-stage { position: relative; flex: 1; transform-origin: 0 0; overflow: auto; min-width: 0; }
.canvas-node { position: absolute; border: 1px solid #334155; border-radius: 6px; padding: 6px; text-align: left; cursor: pointer; }
.canvas-node.is-selected { outline: 2px solid #2563eb; outline-offset: 2px; }
.canvas-inspector { width: 240px; flex-shrink: 0; padding: 12px; border-left: 1px solid var(--fx-border, #e2e8f0); display: flex; flex-direction: column; gap: 8px; }
.canvas-inspector label { display: flex; flex-direction: column; gap: 4px; font-size: 12px; }
@media (max-width: 767px) {
  .canvas-body { flex-direction: column; }
  .canvas-stage { min-height: 280px; }
  .canvas-inspector { width: 100%; border-left: none; border-top: 1px solid var(--fx-border, #e2e8f0); }
}
</style>
