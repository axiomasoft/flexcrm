import crypto from 'node:crypto'

export const CANVAS_DOCUMENT_TYPE = 'flexcrm/canvas'
export const CANVAS_SCHEMA_VERSION = 1
export const CANVAS_STATE_FORMAT = 'yjs-update-v2'
export const MAX_OBJECTS = 2000
export const MAX_SIZE_BYTES = 2_097_152
export const MAX_TEXT_LENGTH = 4000
export const MAX_COORD = 100_000

const ALLOWED_KINDS = new Set(['frame', 'sticky', 'rect', 'ellipse', 'text', 'line', 'connector'])
const ALLOWED_OBJECT_KEYS = new Set([
  'id', 'kind', 'x', 'y', 'width', 'height', 'text', 'fill', 'stroke',
  'points', 'fromId', 'toId', 'frameId', 'zIndex', 'locked',
])
const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i
const COLOR_PATTERN = /^(#[0-9a-fA-F]{3,8}|transparent)$/

const ROOT_OBJECTS = 'objects'
const ROOT_TOMBSTONES = 'deleted'

function isPlainObject(value) {
  if (!value || Array.isArray(value) || typeof value !== 'object') return false
  const proto = Object.getPrototypeOf(value)
  return proto === null || proto === Object.prototype
}

function assertCoord(value, field) {
  if (typeof value !== 'number' || !Number.isFinite(value) || Math.abs(value) > MAX_COORD) {
    throw new TypeError(`Invalid coordinate for ${field}`)
  }
  return value
}

export function normalizeCanvasObject(item) {
  if (!isPlainObject(item)) {
    throw new TypeError('Canvas object must be a plain object')
  }
  for (const key of Object.keys(item)) {
    if (!ALLOWED_OBJECT_KEYS.has(key)) {
      throw new TypeError(`Unknown canvas object key: ${key}`)
    }
  }
  if (typeof item.id !== 'string' || !UUID_PATTERN.test(item.id)) {
    throw new TypeError('Invalid canvas object id')
  }
  if (typeof item.kind !== 'string' || !ALLOWED_KINDS.has(item.kind)) {
    throw new TypeError('Invalid canvas object kind')
  }

  const out = {
    id: item.id.toLowerCase(),
    kind: item.kind,
    x: assertCoord(item.x, 'x'),
    y: assertCoord(item.y, 'y'),
  }

  for (const dim of ['width', 'height']) {
    if (Object.hasOwn(item, dim) && item[dim] !== null && item[dim] !== undefined) {
      const val = assertCoord(item[dim], dim)
      if (val < 0) throw new TypeError(`Negative dimension: ${dim}`)
      out[dim] = val
    }
  }

  if (Object.hasOwn(item, 'text') && item.text !== null && item.text !== undefined) {
    if (typeof item.text !== 'string' || Array.from(item.text).length > MAX_TEXT_LENGTH) {
      throw new TypeError('Invalid text')
    }
    out.text = item.text
  }

  for (const colorKey of ['fill', 'stroke']) {
    if (Object.hasOwn(item, colorKey) && item[colorKey] !== null && item[colorKey] !== undefined) {
      if (typeof item[colorKey] !== 'string' || !COLOR_PATTERN.test(item[colorKey])) {
        throw new TypeError(`Invalid color for ${colorKey}`)
      }
      out[colorKey] = item[colorKey]
    }
  }

  if (Object.hasOwn(item, 'points') && item.points !== null && item.points !== undefined) {
    if (!Array.isArray(item.points) || item.points.length > 100 || item.points.length % 2 !== 0) {
      throw new TypeError('Invalid points')
    }
    out.points = item.points.map((p, idx) => assertCoord(p, `points[${idx}]`))
  }

  for (const refKey of ['fromId', 'toId', 'frameId']) {
    if (Object.hasOwn(item, refKey) && item[refKey] !== undefined) {
      if (item[refKey] === null) {
        out[refKey] = null
      } else if (typeof item[refKey] === 'string' && UUID_PATTERN.test(item[refKey])) {
        out[refKey] = item[refKey].toLowerCase()
      } else {
        throw new TypeError(`Invalid reference for ${refKey}`)
      }
    }
  }

  if (Object.hasOwn(item, 'zIndex') && item.zIndex !== null && item.zIndex !== undefined) {
    if (!Number.isInteger(item.zIndex)) throw new TypeError('Invalid zIndex')
    out.zIndex = item.zIndex
  }

  if (Object.hasOwn(item, 'locked') && item.locked !== null && item.locked !== undefined) {
    if (typeof item.locked !== 'boolean') throw new TypeError('Invalid locked')
    out.locked = item.locked
  }

  return out
}

export function normalizeCanvasScene(raw) {
  if (!isPlainObject(raw)) {
    throw new TypeError('Canvas scene must be a plain object')
  }
  const keys = Object.keys(raw)
  if (keys.some((k) => k !== 'schemaVersion' && k !== 'objects')) {
    throw new TypeError('Unknown top-level canvas scene key')
  }
  if (raw.schemaVersion !== CANVAS_SCHEMA_VERSION) {
    throw new TypeError('Unsupported canvas schemaVersion')
  }
  if (!Array.isArray(raw.objects)) {
    throw new TypeError('Canvas objects must be an array')
  }
  if (raw.objects.length > MAX_OBJECTS) {
    throw new RangeError('Canvas object limit exceeded')
  }

  const normalized = []
  const ids = new Set()
  for (const item of raw.objects) {
    const obj = normalizeCanvasObject(item)
    if (ids.has(obj.id)) {
      throw new TypeError(`Duplicate canvas object id: ${obj.id}`)
    }
    ids.add(obj.id)
    normalized.push(obj)
  }

  for (const obj of normalized) {
    for (const refKey of ['fromId', 'toId', 'frameId']) {
      if (typeof obj[refKey] === 'string' && !ids.has(obj[refKey])) {
        throw new TypeError(`Dangling ${refKey} reference: ${obj[refKey]}`)
      }
    }
  }

  const scene = { schemaVersion: CANVAS_SCHEMA_VERSION, objects: normalized }
  const bytes = Buffer.byteLength(jcsCanonicalize(scene), 'utf8')
  if (bytes > MAX_SIZE_BYTES) {
    throw new RangeError('Canvas scene exceeds maximum byte size')
  }

  return scene
}

/**
 * RFC 8785 (JCS) canonical JSON serializer.
 */
export function jcsCanonicalize(value) {
  if (value === null || typeof value === 'boolean' || typeof value === 'number' || typeof value === 'string') {
    return JSON.stringify(value)
  }
  if (Array.isArray(value)) {
    return `[${value.map((item) => jcsCanonicalize(item)).join(',')}]`
  }
  if (typeof value === 'object') {
    const keys = Object.keys(value).sort()
    const parts = []
    for (const key of keys) {
      if (value[key] === undefined) continue
      parts.push(`${JSON.stringify(key)}:${jcsCanonicalize(value[key])}`)
    }
    return `{${parts.join(',')}}`
  }
  throw new TypeError('Unsupported JCS value type')
}

export function jcsSha256(value) {
  return crypto.createHash('sha256').update(jcsCanonicalize(value), 'utf8').digest('hex')
}

export const canvasProjection = Object.freeze({
  documentType: CANVAS_DOCUMENT_TYPE,
  schemaVersion: CANVAS_SCHEMA_VERSION,
  stateFormat: CANVAS_STATE_FORMAT,

  /**
   * Seed a Yjs-compatible document from a canonical snapshot.
   * Each object lives in a nested map keyed by its immutable UUID; deletions are recorded in `deleted`
   * so a late nested-field update cannot resurrect a deleted shape.
   */
  seed(doc, snapshot) {
    const scene = normalizeCanvasScene(snapshot)
    doc.transact(() => {
      const objectsMap = doc.getMap(ROOT_OBJECTS)
      const deletedMap = doc.getMap(ROOT_TOMBSTONES)
      for (const obj of scene.objects) {
        if (deletedMap.has(obj.id)) continue
        objectsMap.set(obj.id, obj)
      }
    })
  },

  /**
   * Project the live CRDT state into a canonical canvas-v1 snapshot.
   * Any entry present in `deleted` is excluded even if a concurrent nested-field update arrived late.
   */
  project(doc, context) {
    const deletedEntries = context?.readMapRoot
      ? Object.fromEntries(context.readMapRoot(ROOT_TOMBSTONES, [ROOT_OBJECTS, ROOT_TOMBSTONES]))
      : Object.fromEntries(doc.getMap(ROOT_TOMBSTONES).entries())
    const objectEntries = context?.readMapRoot
      ? Object.fromEntries(context.readMapRoot(ROOT_OBJECTS, [ROOT_OBJECTS, ROOT_TOMBSTONES]))
      : Object.fromEntries(doc.getMap(ROOT_OBJECTS).entries())

    const ids = Object.keys(objectEntries).filter((id) => !deletedEntries[id]).sort()
    const objects = []
    for (const id of ids) {
      const entry = objectEntries[id]
      const raw = typeof entry?.toJSON === 'function' ? entry.toJSON() : entry
      if (!raw || typeof raw !== 'object') continue
      // Enforce immutable UUID matching the map key
      const normalized = normalizeCanvasObject({ ...raw, id })
      // Clean dangling references to deleted shapes instead of resurrecting them
      for (const refKey of ['fromId', 'toId', 'frameId']) {
        if (typeof normalized[refKey] === 'string' && deletedEntries[normalized[refKey]]) {
          normalized[refKey] = null
        }
      }
      objects.push(normalized)
    }

    return normalizeCanvasScene({ schemaVersion: CANVAS_SCHEMA_VERSION, objects })
  },
})

export function projectionDigest() {
  return jcsSha256({
    documentType: canvasProjection.documentType,
    schemaVersion: canvasProjection.schemaVersion,
    stateFormat: canvasProjection.stateFormat,
    allowedKinds: [...ALLOWED_KINDS].sort(),
    allowedKeys: [...ALLOWED_OBJECT_KEYS].sort(),
    maxObjects: MAX_OBJECTS,
    maxSizeBytes: MAX_SIZE_BYTES,
  })
}
