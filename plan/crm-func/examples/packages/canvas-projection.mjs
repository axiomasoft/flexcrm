const root = 'rectangles'
const idPattern = /^fig-[a-z0-9][a-z0-9-]{0,59}$/

function isPlainObject(value) {
  if (!value || Array.isArray(value) || typeof value !== 'object') return false
  const prototype = Object.getPrototypeOf(value)
  return prototype === null || prototype === Object.prototype
}

function point(value) {
  if (
    !isPlainObject(value)
    || Object.keys(value).length !== 2 || !Object.hasOwn(value, 'x') || !Object.hasOwn(value, 'y')
    || !Number.isSafeInteger(value.x) || !Number.isSafeInteger(value.y)
    || Math.abs(value.x) > 10_000 || Math.abs(value.y) > 10_000
  ) {
    throw new TypeError('Invalid rectangle position')
  }
  return { x: value.x, y: value.y }
}

function normalize(rectangles) {
  if (!isPlainObject(rectangles)) {
    throw new TypeError('Invalid rectangle map')
  }
  const ids = Object.keys(rectangles).sort()
  if (ids.length > 2000) throw new RangeError('Rectangle limit exceeded')

  return Object.fromEntries(ids.map((id) => {
    if (!idPattern.test(id)) throw new TypeError('Invalid rectangle ID')
    return [id, point(rectangles[id])]
  }))
}

export const canvasProjection = Object.freeze({
  documentType: 'flexcrm/canvas',
  schemaVersion: 1,
  stateFormat: 'yjs-update-v2',

  seed(doc, snapshot) {
    if (!isPlainObject(snapshot) || Object.keys(snapshot).length !== 1 || !Object.hasOwn(snapshot, root)) {
      throw new TypeError('Invalid canvas snapshot')
    }
    const rectangles = normalize(snapshot[root])
    doc.transact(() => {
      const map = doc.getMap(root)
      for (const [id, position] of Object.entries(rectangles)) map.set(id, position)
    })
  },

  project(_doc, context) {
    return { [root]: normalize(Object.fromEntries(context.readMapRoot(root, [root]))) }
  },
})
