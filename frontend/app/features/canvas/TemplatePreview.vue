<script setup lang="ts">
import { computed } from 'vue'
import { computeSceneViewBox } from './boardGallery'
import { getTemplatePreviewScene, type CanvasScene, type CanvasTemplateId } from './scene'

const props = withDefaults(defineProps<{
  scene?: CanvasScene
  templateId?: CanvasTemplateId
  large?: boolean
}>(), {
  scene: undefined,
  templateId: undefined,
  large: false,
})

const resolvedScene = computed<CanvasScene>(() => {
  if (props.scene) return props.scene
  if (props.templateId) return getTemplatePreviewScene(props.templateId)
  return { schemaVersion: 1, objects: [] }
})

const viewBox = computed(() => computeSceneViewBox(resolvedScene.value, props.large ? 32 : 24))
const viewBoxAttr = computed(() => {
  const vb = viewBox.value
  return `${vb.x} ${vb.y} ${vb.width} ${vb.height}`
})
</script>

<template>
  <div
    class="board-preview"
    :class="{ 'is-large': large, 'is-empty': resolvedScene.objects.length === 0 }"
    aria-hidden="true"
  >
    <div v-if="resolvedScene.objects.length === 0" class="board-preview__empty">
      <span class="board-preview__grid-dot" />
      <span>Пустой холст</span>
    </div>
    <svg
      v-else
      class="board-preview__svg"
      :viewBox="viewBoxAttr"
      preserveAspectRatio="xMidYMid meet"
      focusable="false"
    >
      <template v-for="obj in resolvedScene.objects" :key="obj.id">
        <line
          v-if="(obj.kind === 'line' || obj.kind === 'connector') && obj.points && obj.points.length >= 4"
          :x1="obj.points[0]"
          :y1="obj.points[1]"
          :x2="obj.points[obj.points.length - 2]"
          :y2="obj.points[obj.points.length - 1]"
          :stroke="obj.stroke ?? '#334155'"
          stroke-width="3"
          stroke-linecap="round"
        />
        <ellipse
          v-else-if="obj.kind === 'ellipse'"
          :cx="obj.x + (obj.width ?? 64) / 2"
          :cy="obj.y + (obj.height ?? 64) / 2"
          :rx="(obj.width ?? 64) / 2"
          :ry="(obj.height ?? 64) / 2"
          :fill="obj.fill ?? '#dbeafe'"
          :stroke="obj.stroke ?? '#2563eb'"
          stroke-width="3"
        />
        <rect
          v-else
          :x="obj.x"
          :y="obj.y"
          :width="obj.width ?? 140"
          :height="obj.height ?? 72"
          :rx="obj.kind === 'frame' ? 12 : 6"
          :fill="obj.fill ?? '#f8fafc'"
          :stroke="obj.stroke ?? '#94a3b8'"
          :stroke-dasharray="obj.kind === 'frame' ? '8 6' : undefined"
          stroke-width="3"
        />
        <text
          v-if="obj.text && obj.kind !== 'line' && obj.kind !== 'connector'"
          :x="obj.kind === 'ellipse' ? obj.x + (obj.width ?? 64) / 2 : obj.x + 12"
          :y="obj.kind === 'ellipse' ? obj.y + (obj.height ?? 64) / 2 + 5 : obj.kind === 'frame' ? obj.y + 26 : obj.y + (obj.height ?? 72) / 2 + 5"
          :text-anchor="obj.kind === 'ellipse' ? 'middle' : 'start'"
          fill="#1e293b"
          font-size="16"
          font-family="sans-serif"
          font-weight="600"
        >
          {{ obj.text.slice(0, 18) }}
        </text>
      </template>
    </svg>
  </div>
</template>

<style scoped>
.board-preview {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  aspect-ratio: 16 / 9;
  border-radius: 6px;
  border: 1px solid var(--color-border, #e2e8f0);
  background: var(--office-bg-fallback, #f8fafc);
  overflow: hidden;
}

.board-preview.is-large {
  min-height: 240px;
}

.board-preview.is-empty {
  border-style: dashed;
}

.board-preview__svg {
  width: 100%;
  height: 100%;
  display: block;
}

.board-preview__empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
  color: var(--color-text-muted, #64748b);
  font-size: 12px;
}

.board-preview__grid-dot {
  width: 24px;
  height: 24px;
  border-radius: 4px;
  border: 1px dashed var(--color-border-strong, #94a3b8);
}
</style>
