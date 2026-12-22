import type { PendingGesture } from './sceneSession'
import {
  CANVAS_SCHEMA_VERSION,
  cloneCanvasScene,
  cloneTemplateWithFreshIds,
  normalizeCanvasViewport,
  type CanvasLinkTargetKind,
  type CanvasObjectLink,
  type CanvasScene,
  type CanvasTemplateId,
  type CanvasViewport,
} from './scene'

export type BoardSyncStatus = 'local-draft' | 'saved' | 'dirty'
export type BoardListView = 'grid' | 'list'
export type BoardSortMode = 'updated' | 'name'

export interface CanvasTemplateMeta {
  readonly id: CanvasTemplateId
  readonly label: string
  readonly description: string
  readonly purpose: string
  readonly objectCount: number
}

export interface BoardRecord {
  id: string
  title: string
  templateId: CanvasTemplateId
  folder: string
  driveId?: string
  parentId?: string | null
  pending?: PendingGesture[]
  owner: string
  updatedAt: string
  syncStatus: BoardSyncStatus
  etag: string
  scene: CanvasScene
  links?: Record<string, CanvasObjectLink>
}

export const BOARD_ROOT = 'Корень диска'

export const CANVAS_TEMPLATES: readonly CanvasTemplateMeta[] = [
  {
    id: 'blank',
    label: 'Пустой холст',
    description: 'Чистая сцена для произвольных схем',
    purpose: 'Свободные заметки, эскизы и мозговой штурм',
    objectCount: 0,
  },
  {
    id: 'kanban-sketch',
    label: 'Канбан-эскиз',
    description: 'Две рамки и стартовый стикер',
    purpose: 'Черновое планирование потоков и задач',
    objectCount: 3,
  },
  {
    id: 'bpmn-flow',
    label: 'BPMN-процесс',
    description: 'Старт, обработка, финиш и соединители',
    purpose: 'Визуальная схема процесса (не исполняемая)',
    objectCount: 5,
  },
  {
    id: 'retro-board',
    label: 'Ретроспектива',
    description: 'Две колонки для командного разбора',
    purpose: 'Итоги спринта и точки улучшения',
    objectCount: 2,
  },
]

const VALID_TEMPLATE_IDS = new Set<CanvasTemplateId>(CANVAS_TEMPLATES.map((t) => t.id))

export function getTemplateMeta(templateId: CanvasTemplateId): CanvasTemplateMeta {
  return CANVAS_TEMPLATES.find((t) => t.id === templateId) ?? CANVAS_TEMPLATES[0]!
}

export function formatObjectCount(count: number): string {
  if (count === 0) return 'Пустая сцена'
  const mod10 = count % 10
  const mod100 = count % 100
  if (mod10 === 1 && mod100 !== 11) return `${count} объект`
  if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) return `${count} объекта`
  return `${count} объектов`
}

export function getBoardsScopeKey(workspace: string, company: string, user: string, role: string): string {
  return 'flexcrm:canvas-boards:v2:' + [workspace, company, user, role].map(encodeURIComponent).join(':')
}

export function getBoardViewportStorageKey(scopeKey: string, nodeId: string): string {
  return `${scopeKey}:viewport:${encodeURIComponent(nodeId)}`
}

export function loadBoardViewport(scopeKey: string, nodeId: string): CanvasViewport {
  if (typeof window === 'undefined' || !nodeId.trim()) {
    return { x: 0, y: 0, scale: 1 }
  }
  try {
    const raw = window.localStorage.getItem(getBoardViewportStorageKey(scopeKey, nodeId))
    if (!raw) return { x: 0, y: 0, scale: 1 }
    return normalizeCanvasViewport(JSON.parse(raw))
  } catch {
    return { x: 0, y: 0, scale: 1 }
  }
}

export function clearBoardViewport(scopeKey: string, nodeId: string) {
  try {
    window.localStorage.removeItem(getBoardViewportStorageKey(scopeKey, nodeId))
  } catch {
    // Storage may be disabled.
  }
}

export function saveBoardViewport(scopeKey: string, nodeId: string, viewport: CanvasViewport): void {
  if (typeof window === 'undefined' || !nodeId.trim()) return
  try {
    window.localStorage.setItem(
      getBoardViewportStorageKey(scopeKey, nodeId),
      JSON.stringify(normalizeCanvasViewport(viewport)),
    )
  } catch {
    // Ignore storage quota or private-mode access errors.
  }
}

export function buildBoardsRouteQuery(
  currentQuery: Record<string, unknown>,
  patch: {
    node?: string | null
    revision?: string | null
    focusObject?: string | null
    view?: BoardListView | null
    sort?: BoardSortMode | null
    workspace?: string | null
    company?: string | null
  },
): Record<string, string | string[]> {
  const next: Record<string, string | string[]> = {}
  for (const [key, value] of Object.entries(currentQuery)) {
    if (typeof value === 'string') {
      next[key] = value
    } else if (Array.isArray(value)) {
      const items = value.filter((item): item is string => typeof item === 'string')
      if (items.length > 0) next[key] = items
    }
  }

  if (patch.workspace !== undefined) {
    if (patch.workspace) next.workspace = patch.workspace
    else delete next.workspace
  }
  if (patch.company !== undefined) {
    if (patch.company) next.company = patch.company
    else delete next.company
  }

  if (patch.node !== undefined) {
    delete next.deal
    delete next.fromBoard
    delete next.fromObject
    delete next.fromRevision
    if (patch.node) next.node = patch.node
    else delete next.node
  }

  if (patch.revision !== undefined) {
    if (patch.revision) next.revision = patch.revision
    else delete next.revision
  }

  if (patch.focusObject !== undefined) {
    if (patch.focusObject) next.focusObject = patch.focusObject
    else delete next.focusObject
  }

  if (patch.view !== undefined) {
    if (patch.view && patch.view !== 'grid') next.view = patch.view
    else delete next.view
  }

  if (patch.sort !== undefined) {
    if (patch.sort && patch.sort !== 'updated') next.sort = patch.sort
    else delete next.sort
  }

  return next
}

const VALID_LINK_KINDS = new Set<CanvasLinkTargetKind>(['task', 'deal', 'project', 'document'])

function cloneLinksMap(links?: Record<string, CanvasObjectLink>): Record<string, CanvasObjectLink> | undefined {
  if (!links) return undefined
  const out: Record<string, CanvasObjectLink> = {}
  for (const [key, value] of Object.entries(links)) {
    if (!key || !value || typeof value !== 'object') continue
    if (!VALID_LINK_KINDS.has(value.kind)) continue
    const targetId = (value.targetId ?? value.taskId ?? '').trim()
    if (!targetId) continue
    out[key] = {
      kind: value.kind,
      targetId,
      ...(value.kind === 'task' ? { taskId: targetId } : {}),
      ...(typeof value.label === 'string' && value.label.trim() ? { label: value.label.trim() } : {}),
    }
  }
  return Object.keys(out).length > 0 ? out : undefined
}

export function cloneBoardRecord(record: BoardRecord): BoardRecord {
  const clonedLinks = cloneLinksMap(record.links)
  return {
    ...record,
    scene: cloneCanvasScene(record.scene),
    ...(clonedLinks ? { links: clonedLinks } : {}),
  }
}

export function createBoardRecord(
  input: {
    id?: string
    title: string
    templateId: CanvasTemplateId
    folder?: string
    owner?: string
    now?: Date
  },
  generateId: () => string = () => crypto.randomUUID(),
): BoardRecord {
  const meta = getTemplateMeta(input.templateId)
  const title = input.title.trim() || meta.label
  const folder = input.folder?.trim() || BOARD_ROOT
  const owner = input.owner?.trim() || 'Вы'
  const id = input.id?.trim() || generateId()
  const updatedAt = (input.now ?? new Date()).toISOString()

  return {
    id,
    title,
    templateId: meta.id,
    folder,
    owner,
    updatedAt,
    syncStatus: 'local-draft',
    etag: '',
    scene: cloneTemplateWithFreshIds(meta.id, generateId),
  }
}

function isValidScene(value: unknown): value is CanvasScene {
  if (!value || typeof value !== 'object') return false
  const candidate = value as Record<string, unknown>
  return candidate.schemaVersion === CANVAS_SCHEMA_VERSION && Array.isArray(candidate.objects)
}

function normalizeBoardRecord(raw: unknown): BoardRecord | null {
  if (!raw || typeof raw !== 'object') return null
  const r = raw as Record<string, unknown>
  if (typeof r.id !== 'string' || !r.id.trim()) return null
  if (typeof r.title !== 'string' || !r.title.trim()) return null
  if (!isValidScene(r.scene)) return null

  const templateId: CanvasTemplateId = typeof r.templateId === 'string'
    && VALID_TEMPLATE_IDS.has(r.templateId as CanvasTemplateId)
    ? (r.templateId as CanvasTemplateId)
    : 'blank'
  const etag = typeof r.etag === 'string' ? r.etag : ''
  const pending: PendingGesture[] = Array.isArray(r.pending) ? r.pending : []
  if (!pending.every(item => item && typeof item.objectId === 'string' &&
    (item.previous === null || item.previous?.id === item.objectId) &&
    (item.next === null || item.next?.id === item.objectId))) return null
  const syncStatus: BoardSyncStatus = r.syncStatus === 'local-draft' && !etag
    ? 'local-draft'
    : pending.length || !etag || r.syncStatus === 'dirty' ? 'dirty' : 'saved'

  const clonedLinks = cloneLinksMap(
    r.links && typeof r.links === 'object' ? (r.links as Record<string, CanvasObjectLink>) : undefined,
  )

  return {
    id: r.id,
    driveId: typeof r.driveId === 'string' ? r.driveId : undefined,
    parentId: typeof r.parentId === 'string' ? r.parentId : null,
    pending,
    title: r.title,
    templateId,
    folder: typeof r.folder === 'string' && r.folder.trim() ? r.folder : BOARD_ROOT,
    owner: typeof r.owner === 'string' && r.owner.trim() ? r.owner : 'Вы',
    updatedAt: typeof r.updatedAt === 'string' && r.updatedAt ? r.updatedAt : new Date(0).toISOString(),
    syncStatus,
    etag,
    scene: cloneCanvasScene(r.scene),
    ...(clonedLinks ? { links: clonedLinks } : {}),
  }
}

export function loadBoardRecords(scopeKey: string): BoardRecord[] {
  if (typeof window === 'undefined') return []
  try {
    const raw = window.localStorage.getItem(scopeKey)
    if (!raw) return []
    const parsed: unknown = JSON.parse(raw)
    if (!Array.isArray(parsed)) return []
    const records: BoardRecord[] = []
    const seen = new Set<string>()
    for (const item of parsed) {
      const normalized = normalizeBoardRecord(item)
      if (!normalized || seen.has(normalized.id)) continue
      seen.add(normalized.id)
      records.push(normalized)
    }
    return records
  } catch {
    return []
  }
}

export function saveBoardRecords(scopeKey: string, records: readonly BoardRecord[]): void {
  if (typeof window === 'undefined') return
  try {
    window.localStorage.setItem(scopeKey, JSON.stringify(records))
  } catch {
    // Ignore storage quota or private-mode access errors; in-memory state stays usable.
  }
}

export function upsertBoardRecord(records: readonly BoardRecord[], next: BoardRecord): BoardRecord[] {
  const copy = cloneBoardRecord(next)
  const idx = records.findIndex((item) => item.id === copy.id)
  if (idx < 0) return [copy, ...records]
  const updated = records.slice()
  updated[idx] = copy
  return updated
}

export function filterAndSortBoards(
  records: readonly BoardRecord[],
  query: string,
  sort: BoardSortMode,
): BoardRecord[] {
  const needle = query.trim().toLocaleLowerCase('ru')
  const filtered = needle
    ? records.filter((item) => {
        const meta = getTemplateMeta(item.templateId)
        return item.title.toLocaleLowerCase('ru').includes(needle)
          || item.folder.toLocaleLowerCase('ru').includes(needle)
          || item.owner.toLocaleLowerCase('ru').includes(needle)
          || meta.label.toLocaleLowerCase('ru').includes(needle)
      })
    : records.slice()

  return filtered.sort((a, b) => {
    if (sort === 'name') {
      return a.title.localeCompare(b.title, 'ru')
    }
    return Date.parse(b.updatedAt) - Date.parse(a.updatedAt)
  })
}

export function formatBoardDate(iso: string): string {
  const timestamp = Date.parse(iso)
  if (!Number.isFinite(timestamp)) return iso
  try {
    return new Intl.DateTimeFormat('ru-RU', {
      day: '2-digit',
      month: 'short',
      hour: '2-digit',
      minute: '2-digit',
    }).format(new Date(timestamp))
  } catch {
    return iso
  }
}

export function computeSceneViewBox(
  scene: CanvasScene,
  padding = 28,
): { x: number; y: number; width: number; height: number } {
  if (!scene.objects.length) {
    return { x: 0, y: 0, width: 320, height: 180 }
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
      const w = obj.width ?? 120
      const h = obj.height ?? 64
      minX = Math.min(minX, obj.x)
      minY = Math.min(minY, obj.y)
      maxX = Math.max(maxX, obj.x + w)
      maxY = Math.max(maxY, obj.y + h)
    }
  }

  if (!Number.isFinite(minX) || !Number.isFinite(minY)) {
    return { x: 0, y: 0, width: 320, height: 180 }
  }

  return {
    x: minX - padding,
    y: minY - padding,
    width: Math.max(120, maxX - minX + padding * 2),
    height: Math.max(80, maxY - minY + padding * 2),
  }
}
