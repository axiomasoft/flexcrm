import type { CanvasObject, CanvasObjectLink, CanvasScene } from './scene'

export type CanvasConnectionStatus = 'connected' | 'reconnecting' | 'disconnected' | 'revoked'

export interface PendingGesture {
  gestureId: string
  objectId: string
  previous: CanvasObject | null
  next: CanvasObject | null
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

export function createCanvasSession(initial: CanvasScene, revisionId: string, epoch = 1): CanvasSessionState {
  const objects = new Map<string, CanvasObject>()
  for (const obj of initial.objects) {
    objects.set(obj.id, cloneObject(obj))
  }
  return {
    status: 'connected',
    epoch,
    checkpointVersion: 1,
    revisionId,
    pendingQueue: [],
    deletedIds: new Set<string>(),
    objects,
    links: new Map<string, CanvasObjectLink>(),
    followModeEnabled: false,
  }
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
): boolean {
  if (state.status === 'revoked') return false
  if (state.deletedIds.has(objectId)) return false

  const existing = state.objects.get(objectId) ?? null
  if (patch === null) {
    if (!existing || existing.locked) return false
    state.deletedIds.add(objectId)
    state.objects.delete(objectId)
    state.pendingQueue.push({ gestureId, objectId, previous: cloneObject(existing), next: null, createdAt: Date.now() })
    return true
  }

  if (existing?.locked && (patch.x !== undefined || patch.y !== undefined)) {
    return false
  }

  const next: CanvasObject = existing
    ? { ...existing, ...patch, id: existing.id }
    : { id: objectId, kind: patch.kind ?? 'sticky', x: patch.x ?? 0, y: patch.y ?? 0, ...patch }

  state.objects.set(objectId, next)
  state.pendingQueue.push({ gestureId, objectId, previous: existing ? cloneObject(existing) : null, next: cloneObject(next), createdAt: Date.now() })
  return true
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
 * Undo ONLY the caller's latest uncommitted local gesture.
 * Never rewrites shared confirmed history or another participant's edits.
 */
export function undoLocalUncommitted(state: CanvasSessionState): boolean {
  const last = state.pendingQueue.pop()
  if (!last) return false
  if (last.previous === null) {
    state.objects.delete(last.objectId)
  } else {
    state.deletedIds.delete(last.objectId)
    state.objects.set(last.objectId, cloneObject(last.previous))
  }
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
