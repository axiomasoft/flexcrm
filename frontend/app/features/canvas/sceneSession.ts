import type { CanvasObject, CanvasObjectLink, CanvasScene } from './scene'

export type CanvasConnectionStatus = 'connected' | 'reconnecting' | 'disconnected' | 'revoked'

export interface PendingGesture {
  gestureId: string
  groupId?: string
  objectId: string
  previous: CanvasObject | null
  next: CanvasObject | null
  previousLink?: CanvasObjectLink
  detached?: { id: string; key: ReferenceKey }[]
  createdAt: number
}

export interface CanvasDurableReceipt {
  gestureId: string
  revisionId: string
  checkpointVersion: number
}

export interface CanvasSessionState {
  status: CanvasConnectionStatus
  epoch: number
  checkpointVersion: number
  revisionId: string
  pendingQueue: PendingGesture[]
  deletedIds: Set<string>
  objects: Map<string, CanvasObject>
  links: Map<string, CanvasObjectLink>
  followModeEnabled: false
}

function cloneObject(obj: CanvasObject): CanvasObject {
  return {
    ...obj,
    points: obj.points ? [...obj.points] : undefined,
  }
}

function cloneLink(link: CanvasObjectLink): CanvasObjectLink {
  return { ...link }
}

function objectCenter(obj: CanvasObject): { cx: number; cy: number } {
  const w = obj.width ?? (obj.kind === 'ellipse' ? 64 : 160)
  const h = obj.height ?? (obj.kind === 'ellipse' ? 64 : 80)
  return { cx: obj.x + w / 2, cy: obj.y + h / 2 }
}

function computeConnectorPoints(
  objects: Map<string, CanvasObject>,
  connector: CanvasObject,
): number[] | undefined {
  if (!connector.fromId && !connector.toId) return connector.points ? [...connector.points] : undefined
  const from = connector.fromId ? objects.get(connector.fromId) : undefined
  const to = connector.toId ? objects.get(connector.toId) : undefined
  if (!from && !to) return connector.points ? [...connector.points] : undefined
  const current = connector.points && connector.points.length >= 4
    ? connector.points
    : [connector.x, connector.y, connector.x + 120, connector.y]
  const start = from ? objectCenter(from) : { cx: current[0]!, cy: current[1]! }
  const end = to ? objectCenter(to) : { cx: current[current.length - 2]!, cy: current[current.length - 1]! }
  return [Math.round(start.cx), Math.round(start.cy), Math.round(end.cx), Math.round(end.cy)]
}

export function createCanvasSession(
  initial: CanvasScene,
  revisionId: string,
  epoch = 1,
  initialLinks?: Record<string, CanvasObjectLink>,
): CanvasSessionState {
  const objects = new Map<string, CanvasObject>()
  for (const obj of initial.objects) {
    objects.set(obj.id, cloneObject(obj))
  }
  const links = new Map<string, CanvasObjectLink>()
  if (initialLinks) {
    for (const [objectId, link] of Object.entries(initialLinks)) {
      if (objects.has(objectId)) {
        links.set(objectId, cloneLink(link))
      }
    }
  }
  return {
    status: 'connected',
    epoch,
    checkpointVersion: 1,
    revisionId,
    pendingQueue: [],
    deletedIds: new Set<string>(),
    objects,
    links,
    followModeEnabled: false,
  }
}

const referenceKeys = ['fromId', 'toId', 'frameId'] as const
type ReferenceKey = typeof referenceKeys[number]

// Keep lines at their last coordinates and release children of a deleted frame.
function detachReferences(objects: Map<string, CanvasObject>, deletedId?: string) {
  const detached: NonNullable<PendingGesture['detached']> = []
  for (const obj of objects.values()) {
    for (const key of referenceKeys) {
      const target = obj[key]
      if (target && (deletedId ? target === deletedId : !objects.has(target))) {
        detached.push({ id: obj.id, key })
        obj[key] = null
      }
    }
  }
  return detached
}

/**
 * Apply a local gesture to a shape's nested map entry.
 * Locked shapes cannot be moved; deleted shapes cannot be resurrected by a late move.
 */
export function applyLocalGesture(
  state: CanvasSessionState,
  objectId: string,
  patch: Partial<CanvasObject> | null,
  gestureId: string = crypto.randomUUID(),
  groupId?: string,
): boolean {
  if (state.status === 'revoked') return false
  if (state.deletedIds.has(objectId)) return false

  const existing = state.objects.get(objectId) ?? null
  if (patch === null) {
    if (!existing || existing.locked) return false
    state.deletedIds.add(objectId)
    state.objects.delete(objectId)
    const previousLink = state.links.get(objectId)
    state.links.delete(objectId)
    state.pendingQueue.push({
      previousLink: previousLink && cloneLink(previousLink),
      detached: detachReferences(state.objects, objectId),
      gestureId,
      groupId,
      objectId,
      previous: cloneObject(existing),
      next: null,
      createdAt: Date.now(),
    })
    return true
  }

  if (existing?.locked && (patch.x !== undefined || patch.y !== undefined)) {
    return false
  }

  const next: CanvasObject = existing
    ? { ...existing, ...patch, id: existing.id }
    : { id: objectId, kind: patch.kind ?? 'sticky', x: patch.x ?? 0, y: patch.y ?? 0, ...patch }

  state.objects.set(objectId, next)
  state.pendingQueue.push({
    gestureId,
    groupId,
    objectId,
    previous: existing ? cloneObject(existing) : null,
    next: cloneObject(next),
    createdAt: Date.now(),
  })
  return true
}

/**
 * Move a group of selected shapes together and update attached connectors atomically
 * under one groupId so a single local undo restores the whole move and its links.
 */
export function moveObjectGroup(
  state: CanvasSessionState,
  objectIds: readonly string[],
  dx: number,
  dy: number,
  groupId: string = crypto.randomUUID(),
): boolean {
  if (state.status === 'revoked' || (!dx && !dy)) return false
  const uniqueIds = Array.from(new Set(objectIds)).filter((id) => {
    const obj = state.objects.get(id)
    return !!obj && !obj.locked && !state.deletedIds.has(id)
  })
  if (uniqueIds.length === 0) return false

  const movedSet = new Set(uniqueIds)
  let changed = false

  for (const id of uniqueIds) {
    const obj = state.objects.get(id)!
    const patch: Partial<CanvasObject> = {
      x: Math.round(obj.x + dx),
      y: Math.round(obj.y + dy),
    }
    if ((obj.kind === 'line' || obj.kind === 'connector') && obj.points && obj.points.length >= 4 && !obj.fromId && !obj.toId) {
      patch.points = obj.points.map((coord, index) => Math.round(coord + (index % 2 === 0 ? dx : dy)))
    }
    if (applyLocalGesture(state, id, patch, crypto.randomUUID(), groupId)) {
      changed = true
    }
  }

  if (!changed) return false

  // Recompute endpoints for connectors referencing any moved shape
  for (const [id, obj] of state.objects.entries()) {
    if (obj.kind !== 'connector' && obj.kind !== 'line') continue
    if (movedSet.has(id)) continue
    if ((obj.fromId && movedSet.has(obj.fromId)) || (obj.toId && movedSet.has(obj.toId))) {
      const nextPoints = computeConnectorPoints(state.objects, obj)
      if (nextPoints) {
        applyLocalGesture(state, id, { points: nextPoints }, crypto.randomUUID(), groupId)
      }
    }
  }

  return true
}

/**
 * Recompute connected lines/connectors for a specific set of object IDs.
 */
export function syncAttachedConnectors(
  state: CanvasSessionState,
  movedIds: readonly string[],
  groupId?: string,
): void {
  const movedSet = new Set(movedIds)
  for (const [id, obj] of state.objects.entries()) {
    if (obj.kind !== 'connector' && obj.kind !== 'line') continue
    if ((obj.fromId && movedSet.has(obj.fromId)) || (obj.toId && movedSet.has(obj.toId))) {
      const nextPoints = computeConnectorPoints(state.objects, obj)
      if (nextPoints) {
        applyLocalGesture(state, id, { points: nextPoints }, crypto.randomUUID(), groupId)
      }
    }
  }
}

/**
 * Reorder zIndex of selected shapes cleanly within the scene.
 */
export function reorderObjectLayer(
  state: CanvasSessionState,
  objectIds: readonly string[],
  direction: 'front' | 'back' | 'forward' | 'backward',
  groupId: string = crypto.randomUUID(),
): boolean {
  if (state.status === 'revoked' || objectIds.length === 0) return false
  const selected = new Set(objectIds)
  const ordered = Array.from(state.objects.values())
    .sort((a, b) => (a.zIndex ?? 0) - (b.zIndex ?? 0))
  if (ordered.length < 2) return false

  let nextOrder: CanvasObject[]
  if (direction === 'front') {
    nextOrder = [
      ...ordered.filter((o) => !selected.has(o.id)),
      ...ordered.filter((o) => selected.has(o.id)),
    ]
  } else if (direction === 'back') {
    nextOrder = [
      ...ordered.filter((o) => selected.has(o.id)),
      ...ordered.filter((o) => !selected.has(o.id)),
    ]
  } else if (direction === 'forward') {
    nextOrder = ordered.slice()
    for (let i = nextOrder.length - 2; i >= 0; i--) {
      if (selected.has(nextOrder[i]!.id) && !selected.has(nextOrder[i + 1]!.id)) {
        const tmp = nextOrder[i]!
        nextOrder[i] = nextOrder[i + 1]!
        nextOrder[i + 1] = tmp
      }
    }
  } else {
    nextOrder = ordered.slice()
    for (let i = 1; i < nextOrder.length; i++) {
      if (selected.has(nextOrder[i]!.id) && !selected.has(nextOrder[i - 1]!.id)) {
        const tmp = nextOrder[i]!
        nextOrder[i] = nextOrder[i - 1]!
        nextOrder[i - 1] = tmp
      }
    }
  }

  let changed = false
  for (let i = 0; i < nextOrder.length; i++) {
    const obj = nextOrder[i]!
    if ((obj.zIndex ?? 0) !== i) {
      if (applyLocalGesture(state, obj.id, { zIndex: i }, crypto.randomUUID(), groupId)) {
        changed = true
      }
    }
  }
  return changed
}

/**
 * Toggle lock state on a shape. Unlocking is permitted on locked shapes.
 */
export function toggleObjectLock(
  state: CanvasSessionState,
  objectId: string,
  gestureId: string = crypto.randomUUID(),
): boolean {
  const existing = state.objects.get(objectId)
  if (!existing) return false
  return applyLocalGesture(state, objectId, { locked: !existing.locked }, gestureId)
}

/**
 * Apply a remote CRDT update. Delete always wins over a late nested-field move.
 * Events from a stale epoch are ignored.
 */
export function applyRemoteUpdate(
  state: CanvasSessionState,
  epoch: number,
  objectId: string,
  patch: Partial<CanvasObject> | null,
): boolean {
  if (epoch < state.epoch || state.status === 'revoked') return false
  if (patch === null) {
    state.deletedIds.add(objectId)
    state.objects.delete(objectId)
    state.links.delete(objectId)
    state.pendingQueue = state.pendingQueue.filter((item) => item.objectId !== objectId)
    detachReferences(state.objects, objectId)
    return true
  }
  if (state.deletedIds.has(objectId)) {
    // Delete wins over late move
    return false
  }
  const existing = state.objects.get(objectId)
  if (existing) {
    state.objects.set(objectId, { ...existing, ...patch, id: existing.id })
  } else if (patch.kind && patch.x !== undefined && patch.y !== undefined) {
    state.objects.set(objectId, { id: objectId, kind: patch.kind, x: patch.x, y: patch.y, ...patch })
  }
  return true
}

/**
 * Rebase uncommitted local gestures onto a newly fetched authoritative base revision.
 * Delete-wins semantics: if a shape was deleted on the server, a local move does not resurrect it.
 */
export function rebasePendingOntoBase(
  state: CanvasSessionState,
  baseScene: CanvasScene,
  baseEtag: string,
  epoch?: number,
): { rebasedCount: number; skippedDeletedCount: number } {
  const pending = state.pendingQueue.slice()
  const baseObjects = new Map<string, CanvasObject>()
  for (const obj of baseScene.objects) {
    baseObjects.set(obj.id, cloneObject(obj))
  }

  let rebasedCount = 0
  let skippedDeletedCount = 0
  const retainedPending: PendingGesture[] = []

  for (const gesture of pending) {
    const current = baseObjects.get(gesture.objectId)
    if (gesture.next === null) {
      baseObjects.delete(gesture.objectId)
      state.deletedIds.add(gesture.objectId)
      state.links.delete(gesture.objectId)
      if (!current) {
        skippedDeletedCount++
        continue
      }
      retainedPending.push({
        ...gesture,
        previous: cloneObject(current),
        detached: detachReferences(baseObjects, gesture.objectId),
      })
      rebasedCount++
      continue
    }

    if (!current) {
      if (gesture.previous === null) {
        // Local creation survives rebase
        baseObjects.set(gesture.objectId, cloneObject(gesture.next))
        retainedPending.push(gesture)
        rebasedCount++
      } else {
        // Deleted remotely -> delete wins over late move
        state.deletedIds.add(gesture.objectId)
        state.links.delete(gesture.objectId)
        skippedDeletedCount++
      }
      continue
    }

    const merged: CanvasObject = { ...current }
    const keys = Object.keys(gesture.next) as Array<keyof CanvasObject>
    for (const key of keys) {
      if (key === 'id') continue
      const prevVal = gesture.previous ? gesture.previous[key] : undefined
      const nextVal = gesture.next[key]
      if (JSON.stringify(prevVal) !== JSON.stringify(nextVal)) {
        Object.assign(merged, { [key]: Array.isArray(nextVal) ? [...nextVal] : nextVal })
      }
    }
    baseObjects.set(gesture.objectId, merged)
    retainedPending.push({
      ...gesture,
      previous: cloneObject(current),
      next: cloneObject(merged),
    })
    rebasedCount++
  }

  detachReferences(baseObjects)
  state.objects = baseObjects
  state.pendingQueue = retainedPending
  state.revisionId = baseEtag
  if (epoch !== undefined) {
    state.epoch = epoch
  } else {
    state.epoch += 1
  }

  // Drop links referencing objects that no longer exist
  for (const objectId of Array.from(state.links.keys())) {
    if (!state.objects.has(objectId)) {
      state.links.delete(objectId)
    }
  }

  return { rebasedCount, skippedDeletedCount }
}

/**
 * Acknowledge a durable receipt from the Hub, removing the gesture from the local undoable queue.
 */
export function acknowledgeReceipt(state: CanvasSessionState, receipt: CanvasDurableReceipt): void {
  state.pendingQueue = state.pendingQueue.filter((g) => g.gestureId !== receipt.gestureId)
  if (receipt.checkpointVersion >= state.checkpointVersion) {
    state.checkpointVersion = receipt.checkpointVersion
    state.revisionId = receipt.revisionId
  }
}

/**
 * Undo ONLY the caller's latest uncommitted local gesture (or atomic group gesture sharing groupId).
 * Never rewrites shared confirmed history or another participant's edits.
 */
export function undoLocalUncommitted(state: CanvasSessionState): boolean {
  const last = state.pendingQueue.pop()
  if (!last) return false

  const revertOne = (gesture: PendingGesture) => {
    if (gesture.previous === null) {
      state.objects.delete(gesture.objectId)
      state.links.delete(gesture.objectId)
    } else {
      state.deletedIds.delete(gesture.objectId)
      state.objects.set(gesture.objectId, cloneObject(gesture.previous))
      if (gesture.previousLink) state.links.set(gesture.objectId, cloneLink(gesture.previousLink))
      for (const { id, key } of gesture.detached ?? []) {
        const dependent = state.objects.get(id)
        if (dependent && !dependent[key]) dependent[key] = gesture.objectId
      }
    }
  }

  revertOne(last)
  if (last.groupId) {
    while (state.pendingQueue.length > 0 && state.pendingQueue[state.pendingQueue.length - 1]?.groupId === last.groupId) {
      revertOne(state.pendingQueue.pop()!)
    }
  }
  detachReferences(state.objects)
  return true
}

/**
 * Attach a neutral logical task link to an existing live shape (recovery step after lost response).
 */
export function attachTaskLink(state: CanvasSessionState, objectId: string, taskId: string): boolean {
  if (state.status === 'revoked' || state.deletedIds.has(objectId) || !state.objects.has(objectId)) {
    return false
  }
  state.links.set(objectId, { kind: 'task', taskId })
  return true
}

/**
 * Attach a neutral logical CRM/task/project/document link to an existing live shape.
 */
export function attachObjectLink(
  state: CanvasSessionState,
  objectId: string,
  link: CanvasObjectLink,
): boolean {
  if (state.status === 'revoked' || state.deletedIds.has(objectId) || !state.objects.has(objectId)) {
    return false
  }
  const targetId = (link.targetId ?? link.taskId ?? '').trim()
  if (!targetId) return false
  state.links.set(objectId, {
    kind: link.kind,
    targetId,
    ...(link.kind === 'task' ? { taskId: targetId } : {}),
    ...(link.label?.trim() ? { label: link.label.trim() } : {}),
  })
  return true
}

export function detachObjectLink(state: CanvasSessionState, objectId: string): boolean {
  return state.links.delete(objectId)
}

export function exportSessionLinks(state: CanvasSessionState): Record<string, CanvasObjectLink> {
  const result: Record<string, CanvasObjectLink> = {}
  for (const [objectId, link] of state.links.entries()) {
    if (state.objects.has(objectId)) {
      result[objectId] = cloneLink(link)
    }
  }
  return result
}

/**
 * Deferred follow-mode command: must not mutate state or trigger external effects while disabled.
 */
export function requestFollowLeader(_state: CanvasSessionState, _leaderId: string): false {
  return false
}

export function exportSessionScene(state: CanvasSessionState): CanvasScene {
  return {
    schemaVersion: 1,
    objects: Array.from(state.objects.values()),
  }
}
