export type CanvasObjectKind = 'frame' | 'sticky' | 'rect' | 'ellipse' | 'text' | 'line' | 'connector'
export type CanvasTemplateId = 'blank' | 'kanban-sketch' | 'bpmn-flow' | 'retro-board'

export interface CanvasObjectLink {
  kind: 'task'
  taskId: string
}

export interface CanvasObject {
  id: string
  kind: CanvasObjectKind
  x: number
  y: number
  width?: number
  height?: number
  text?: string
  fill?: string
  stroke?: string
  points?: number[]
  fromId?: string | null
  toId?: string | null
  frameId?: string | null
  zIndex?: number
  locked?: boolean
}

export interface CanvasScene {
  schemaVersion: 1
  objects: CanvasObject[]
}

export interface CanvasViewport {
  x: number
  y: number
  scale: number
}

export interface CanvasConflictState {
  staleEtag: string
  localDraft: CanvasScene
}

export const CANVAS_DOCUMENT_TYPE = 'flexcrm/canvas'
export const CANVAS_SCHEMA_VERSION = 1

const TEMPLATES: Readonly<Record<CanvasTemplateId, readonly CanvasObject[]>> = Object.freeze({
  blank: [],
  'kanban-sketch': [
    { id: 'tpl-k-1', kind: 'frame', x: 40, y: 40, width: 280, height: 420, text: 'К выполнению', fill: '#F8FAFC', stroke: '#CBD5E1', zIndex: 0 },
    { id: 'tpl-k-2', kind: 'frame', x: 360, y: 40, width: 280, height: 420, text: 'В работе', fill: '#F8FAFC', stroke: '#CBD5E1', zIndex: 1 },
    { id: 'tpl-k-3', kind: 'sticky', x: 64, y: 96, width: 220, height: 120, text: 'Новая идея', fill: '#FEF08A', stroke: '#CA8A04', frameId: 'tpl-k-1', zIndex: 2 },
  ],
  'bpmn-flow': [
    { id: 'tpl-b-1', kind: 'ellipse', x: 80, y: 160, width: 64, height: 64, text: 'Старт', fill: '#DCFCE7', stroke: '#16A34A', zIndex: 0 },
    { id: 'tpl-b-2', kind: 'rect', x: 220, y: 152, width: 180, height: 80, text: 'Обработка', fill: '#DBEAFE', stroke: '#2563EB', zIndex: 1 },
    { id: 'tpl-b-3', kind: 'ellipse', x: 480, y: 160, width: 64, height: 64, text: 'Финиш', fill: '#FEE2E2', stroke: '#DC2626', zIndex: 2 },
    { id: 'tpl-b-4', kind: 'connector', x: 0, y: 0, points: [144, 192, 220, 192], stroke: '#334155', fromId: 'tpl-b-1', toId: 'tpl-b-2', zIndex: 3 },
    { id: 'tpl-b-5', kind: 'connector', x: 0, y: 0, points: [400, 192, 480, 192], stroke: '#334155', fromId: 'tpl-b-2', toId: 'tpl-b-3', zIndex: 4 },
  ],
  'retro-board': [
    { id: 'tpl-r-1', kind: 'frame', x: 40, y: 40, width: 300, height: 360, text: 'Что получилось', fill: '#F0FDF4', stroke: '#86EFAC', zIndex: 0 },
    { id: 'tpl-r-2', kind: 'frame', x: 380, y: 40, width: 300, height: 360, text: 'Что улучшить', fill: '#FEF2F2', stroke: '#FCA5A5', zIndex: 1 },
  ],
})

export function emptyCanvasScene(): CanvasScene {
  return { schemaVersion: 1, objects: [] }
}

export function cloneCanvasScene(scene: CanvasScene): CanvasScene {
  return {
    schemaVersion: scene.schemaVersion,
    objects: scene.objects.map((obj) => ({
      ...obj,
      points: obj.points ? [...obj.points] : undefined,
    })),
  }
}

export function cloneTemplateWithFreshIds(
  templateId: CanvasTemplateId = 'blank',
  generateId: () => string = () => crypto.randomUUID(),
): CanvasScene {
  const source = TEMPLATES[templateId] ?? []
  const idMap = new Map<string, string>()
  for (const obj of source) {
    idMap.set(obj.id, generateId())
  }

  const objects: CanvasObject[] = source.map((obj) => ({
    ...obj,
    id: idMap.get(obj.id)!,
    points: obj.points ? [...obj.points] : undefined,
    fromId: obj.fromId ? (idMap.get(obj.fromId) ?? null) : obj.fromId,
    toId: obj.toId ? (idMap.get(obj.toId) ?? null) : obj.toId,
    frameId: obj.frameId ? (idMap.get(obj.frameId) ?? null) : obj.frameId,
  }))

  return { schemaVersion: 1, objects }
}

export function getTemplatePreviewScene(templateId: CanvasTemplateId): CanvasScene {
  let idx = 0
  return cloneTemplateWithFreshIds(templateId, () => `preview-${templateId}-${++idx}`)
}

export function validateCanvasScene(scene: CanvasScene): { ok: boolean; error?: string } {
  if (scene.schemaVersion !== CANVAS_SCHEMA_VERSION || !Array.isArray(scene.objects)) {
    return { ok: false, error: 'Неверная версия схемы холста' }
  }
  const ids = new Set<string>()
  for (const obj of scene.objects) {
    if (!obj.id || ids.has(obj.id)) {
      return { ok: false, error: 'Дублирующийся или пустой идентификатор фигуры' }
    }
    ids.add(obj.id)
  }
  for (const obj of scene.objects) {
    if (obj.fromId && !ids.has(obj.fromId)) return { ok: false, error: 'Неверная ссылка fromId' }
    if (obj.toId && !ids.has(obj.toId)) return { ok: false, error: 'Неверная ссылка toId' }
    if (obj.frameId && !ids.has(obj.frameId)) return { ok: false, error: 'Неверная ссылка frameId' }
  }
  return { ok: true }
}

export type SaveSceneResult =
  | { status: 'saved'; etag: string; scene: CanvasScene }
  | { status: 'conflict'; conflict: CanvasConflictState }
  | { status: 'error'; message: string }

export async function saveCanvasSnapshot(
  nodeId: string,
  scene: CanvasScene,
  etag: string,
  fetchImpl: typeof fetch = fetch,
): Promise<SaveSceneResult> {
  const check = validateCanvasScene(scene)
  if (!check.ok) {
    return { status: 'error', message: check.error ?? 'Некорректная сцена' }
  }
  const response = await fetchImpl(`/api/vaulter/v1/documents/${encodeURIComponent(nodeId)}/content`, {
    method: 'PUT',
    headers: {
      'Content-Type': 'application/json',
      'If-Match': etag,
    },
    body: JSON.stringify({ content: scene }),
  })
  if (response.status === 412) {
    return {
      status: 'conflict',
      conflict: {
        staleEtag: etag,
        localDraft: cloneCanvasScene(scene),
      },
    }
  }
  if (!response.ok) {
    return { status: 'error', message: `Ошибка сохранения (${response.status})` }
  }
  const nextEtag = response.headers.get('ETag') ?? etag
  return { status: 'saved', etag: nextEtag, scene }
}
