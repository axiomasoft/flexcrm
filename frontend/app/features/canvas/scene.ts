export type CanvasObjectKind = 'frame' | 'sticky' | 'rect' | 'ellipse' | 'text' | 'line' | 'connector'
export type CanvasTemplateId = 'blank' | 'kanban-sketch' | 'bpmn-flow' | 'retro-board'
export type CanvasLinkTargetKind = 'task' | 'deal' | 'project' | 'document'

export interface CanvasObjectLink {
  kind: CanvasLinkTargetKind
  taskId?: string
  targetId?: string
  label?: string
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
  statusCode: 409 | 412
  localDraft: CanvasScene
  serverEtag?: string
}

export interface CanvasAccessError {
  statusCode: 403 | 404
  message: string
}

export interface CanvasRevisionSnapshot {
  id: string
  nodeId: string
  name: string
  type: string
  schemaVersion: number
  mode: 'head' | 'pin'
  revisionId: string
  stateVersion: number
  etag: string
  content: CanvasScene
  abilities: {
    view: boolean
    edit: boolean
  }
}

export const CANVAS_DOCUMENT_TYPE = 'flexcrm/canvas'
export const CANVAS_SCHEMA_VERSION = 1
export const CANVAS_MIN_SCALE = 0.25
export const CANVAS_MAX_SCALE = 3

const LINK_LABELS: Readonly<Record<CanvasLinkTargetKind, string>> = Object.freeze({
  task: 'Задача',
  deal: 'Сделка',
  project: 'Проект',
  document: 'Документ',
})

export function getLinkKindLabel(kind: CanvasLinkTargetKind): string {
  return LINK_LABELS[kind] ?? 'Объект'
}

export function getLinkTargetId(link: CanvasObjectLink): string {
  return (link.targetId ?? link.taskId ?? '').trim()
}

export function buildLinkTargetRoute(
  link: CanvasObjectLink,
  context: {
    workspace?: string | null
    company?: string | null
    returnNodeId?: string | null
    returnObjectId?: string | null
    returnRevisionId?: string | null
  } = {},
): { path: string; query: Record<string, string> } {
  const targetId = getLinkTargetId(link)
  const query: Record<string, string> = {}
  if (context.workspace) query.workspace = context.workspace
  if (context.company) query.company = context.company
  if (context.returnNodeId) query.fromBoard = context.returnNodeId
  if (context.returnObjectId) query.fromObject = context.returnObjectId
  if (context.returnRevisionId) query.fromRevision = context.returnRevisionId

  switch (link.kind) {
    case 'task':
      if (targetId) query.task = targetId
      return { path: '/work/tasks', query }
    case 'deal':
      if (targetId) query.deal = targetId
      if (context.returnNodeId && context.returnObjectId) {
        query.node = context.returnNodeId
        query.focusObject = context.returnObjectId
        if (context.returnRevisionId) query.revision = context.returnRevisionId
        return { path: '/drive/boards', query }
      }
      return { path: '/sales', query }
    case 'project':
      if (targetId) query.project = targetId
      return { path: '/work/projects', query }
    case 'document':
      return { path: targetId ? `/doc/${encodeURIComponent(targetId)}` : '/drive/documents', query }
  }
}

export function clampCanvasScale(scale: number): number {
  if (!Number.isFinite(scale)) return 1
  return Math.min(CANVAS_MAX_SCALE, Math.max(CANVAS_MIN_SCALE, Number(scale.toFixed(2))))
}

export function normalizeCanvasViewport(value: unknown): CanvasViewport {
  if (!value || typeof value !== 'object') {
    return { x: 0, y: 0, scale: 1 }
  }
  const candidate = value as Record<string, unknown>
  const x = typeof candidate.x === 'number' && Number.isFinite(candidate.x) ? Math.round(candidate.x) : 0
  const y = typeof candidate.y === 'number' && Number.isFinite(candidate.y) ? Math.round(candidate.y) : 0
  const scale = typeof candidate.scale === 'number' ? clampCanvasScale(candidate.scale) : 1
  return { x, y, scale }
}

export function fitViewportToScene(
  scene: CanvasScene,
  stageWidth: number,
  stageHeight: number,
  padding = 48,
): CanvasViewport {
  if (!scene.objects.length || stageWidth <= 0 || stageHeight <= 0) {
    return { x: 0, y: 0, scale: 1 }
  }
  let minX = Infinity
  let minY = Infinity
  let maxX = -Infinity
  let maxY = -Infinity

  for (const obj of scene.objects) {
    if ((obj.kind === 'line' || obj.kind === 'connector') && obj.points && obj.points.length >= 4) {
      for (let i = 0; i < obj.points.length - 1; i += 2) {
        const px = obj.points[i]!
        const py = obj.points[i + 1]!
        minX = Math.min(minX, px)
        minY = Math.min(minY, py)
        maxX = Math.max(maxX, px)
        maxY = Math.max(maxY, py)
      }
    } else {
      const w = obj.width ?? 140
      const h = obj.height ?? 72
      minX = Math.min(minX, obj.x)
      minY = Math.min(minY, obj.y)
      maxX = Math.max(maxX, obj.x + w)
      maxY = Math.max(maxY, obj.y + h)
    }
  }

  if (!Number.isFinite(minX) || !Number.isFinite(minY)) {
    return { x: 0, y: 0, scale: 1 }
  }

  const contentW = Math.max(120, maxX - minX)
  const contentH = Math.max(80, maxY - minY)
  const availW = Math.max(120, stageWidth - padding * 2)
  const availH = Math.max(80, stageHeight - padding * 2)
  const scale = clampCanvasScale(Math.min(availW / contentW, availH / contentH, 1.5))

  const x = Math.round((stageWidth - contentW * scale) / 2 - minX * scale)
  const y = Math.round((stageHeight - contentH * scale) / 2 - minY * scale)
  return { x, y, scale }
}

export function isProcessDiagramScene(scene: CanvasScene, templateId?: CanvasTemplateId): boolean {
  if (templateId === 'bpmn-flow') return true
  const hasConnector = scene.objects.some((obj) => obj.kind === 'connector' && (obj.fromId || obj.toId))
  const hasProcessNode = scene.objects.some((obj) => (
    obj.kind === 'ellipse' && /старт|финиш|start|end/i.test(obj.text ?? '')
  ))
  return hasConnector && hasProcessNode
}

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
    if (!obj || typeof obj.id !== 'string' || !obj.id || ids.has(obj.id)) {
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

export type CanvasRequest = (path: string, init?: RequestInit) => Promise<Response>

export type SaveSceneResult =
  | { status: 'saved'; etag: string; scene: CanvasScene }
  | { status: 'conflict'; conflict: CanvasConflictState }
  | { status: 'forbidden' | 'not_found'; statusCode: 403 | 404; message: string }
  | { status: 'error'; statusCode?: number; retryable: boolean; message: string }

export type LoadSceneResult =
  | { status: 'loaded'; snapshot: CanvasRevisionSnapshot }
  | { status: 'forbidden' | 'not_found'; statusCode: 403 | 404; message: string }
  | { status: 'error'; statusCode?: number; retryable: boolean; message: string }

export async function loadCanvasSnapshot(
  nodeId: string,
  revisionId: string | null,
  fetchImpl: CanvasRequest,
): Promise<LoadSceneResult> {
  if (!nodeId.trim()) {
    return { status: 'not_found', statusCode: 404, message: 'Идентификатор доски не указан.' }
  }
  const qs = revisionId && revisionId.trim()
    ? `?revisionId=${encodeURIComponent(revisionId.trim())}`
    : ''
  let response: Response
  try {
    response = await fetchImpl(`/api/v1/docs/scenes/${encodeURIComponent(nodeId)}${qs}`, {
      method: 'GET',
      headers: { Accept: 'application/json' },
    })
  } catch {
    return {
      status: 'error',
      retryable: true,
      message: 'Не удалось связаться с сервером при загрузке версии холста.',
    }
  }

  if (response.status === 403 || response.status === 401) {
    return {
      status: 'forbidden',
      statusCode: 403,
      message: 'Нет доступа к этой доске или указанной версии (403). Права могли быть отозваны.',
    }
  }
  if (response.status === 404) {
    return {
      status: 'not_found',
      statusCode: 404,
      message: 'Доска или указанная версия не найдена (404).',
    }
  }
  if (!response.ok) {
    const retryable = response.status >= 500 || response.status === 408 || response.status === 429
    return {
      status: 'error',
      statusCode: response.status,
      retryable,
      message: `Ошибка загрузки версии холста (${response.status}).`,
    }
  }

  let payload: unknown
  try {
    payload = await response.json()
  } catch {
    return {
      status: 'error',
      retryable: true,
      message: 'Получен некорректный ответ сервера при загрузке холста.',
    }
  }

  if (!payload || typeof payload !== 'object') {
    return { status: 'error', retryable: false, message: 'Некорректная структура ответа версии холста.' }
  }
  const raw = ('data' in payload ? payload.data : payload) as Record<string, unknown>
  if (!raw || (raw.nodeId ?? raw.id) !== nodeId || (revisionId && raw.revisionId !== revisionId)) {
    return { status: 'error', retryable: false, message: 'Ответ относится к другой доске или версии.' }
  }
  const abilitiesRaw = raw.abilities && typeof raw.abilities === 'object'
    ? (raw.abilities as Record<string, unknown>)
    : {}
  if (abilitiesRaw.view !== true) {
    return {
      status: 'forbidden',
      statusCode: 403,
      message: 'Просмотр этой версии холста запрещён (403).',
    }
  }

  const content = raw.content as CanvasScene | undefined
  if (!content || !validateCanvasScene(content).ok) {
    return { status: 'error', retryable: false, message: 'Некорректная схема сцены в ответе сервера.' }
  }
  const mode = raw.mode === 'pin' ? 'pin' : 'head'
  const headerEtag = response.headers.get('ETag')
  const etag = typeof raw.etag === 'string' && raw.etag
    ? raw.etag
    : (headerEtag ?? '')

  return {
    status: 'loaded',
    snapshot: {
      id: typeof raw.id === 'string' ? raw.id : nodeId,
      nodeId: typeof raw.nodeId === 'string' ? raw.nodeId : nodeId,
      name: typeof raw.name === 'string' && raw.name.trim() ? raw.name : 'Свободный холст',
      type: typeof raw.type === 'string' ? raw.type : CANVAS_DOCUMENT_TYPE,
      schemaVersion: typeof raw.schemaVersion === 'number' ? raw.schemaVersion : CANVAS_SCHEMA_VERSION,
      mode,
      revisionId: typeof raw.revisionId === 'string' ? raw.revisionId : (revisionId ?? ''),
      stateVersion: typeof raw.stateVersion === 'number' ? raw.stateVersion : 1,
      etag,
      content: cloneCanvasScene(content),
      abilities: {
        view: true,
        edit: mode === 'head' && abilitiesRaw.edit === true,
      },
    },
  }
}

export async function saveCanvasSnapshot(
  nodeId: string,
  scene: CanvasScene,
  etag: string,
  fetchImpl: CanvasRequest,
): Promise<SaveSceneResult> {
  if (!etag.trim()) return { status: 'error', retryable: false, message: 'Сервер не подтвердил версию доски.' }
  const check = validateCanvasScene(scene)
  if (!check.ok) {
    return { status: 'error', retryable: false, message: check.error ?? 'Некорректная сцена' }
  }
  let response: Response
  try {
    response = await fetchImpl(`/api/vaulter/v1/documents/${encodeURIComponent(nodeId)}/content`, {
      method: 'PUT',
      headers: {
        'Content-Type': 'application/json',
        'If-Match': etag,
      },
      body: JSON.stringify({ content: scene }),
    })
  } catch {
    return {
      status: 'error',
      retryable: true,
      message: 'Нет связи с сервером. Локальные правки сохранены — повторите отправку.',
    }
  }
  if (response.status === 412 || response.status === 409) {
    return {
      status: 'conflict',
      conflict: {
        staleEtag: etag,
        statusCode: response.status,
        localDraft: cloneCanvasScene(scene),
        serverEtag: response.headers.get('ETag') ?? undefined,
      },
    }
  }
  if (response.status === 403 || response.status === 401) {
    return {
      status: 'forbidden',
      statusCode: 403,
      message: 'Нет прав на сохранение этого холста (403). Доступ мог быть отозван.',
    }
  }
  if (response.status === 404) {
    return {
      status: 'not_found',
      statusCode: 404,
      message: 'Холст не найден или был удалён (404).',
    }
  }
  if (!response.ok) {
    const retryable = response.status >= 500 || response.status === 408 || response.status === 429
    return {
      status: 'error',
      statusCode: response.status,
      retryable,
      message: `Ошибка сохранения (${response.status})`,
    }
  }
  const payload = await response.json().catch(() => null)
  const nextEtag = payload?.data?.etag ?? response.headers.get('X-Vaulter-ETag') ?? response.headers.get('ETag')
  if (typeof nextEtag !== 'string' || !nextEtag.trim()) {
    return { status: 'error', retryable: true, message: 'Сервер не подтвердил ETag. Проверьте версию доски.' }
  }
  return { status: 'saved', etag: nextEtag, scene }
}
