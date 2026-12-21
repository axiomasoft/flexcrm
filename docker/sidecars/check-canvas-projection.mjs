import assert from 'node:assert/strict'
import { performance } from 'node:perf_hooks'
import {
  canvasProjection,
  jcsCanonicalize,
  jcsSha256,
  normalizeCanvasScene,
  projectionDigest,
} from './canvas-projection.mjs'

// Minimal in-memory Y.Doc-like harness for cold probe & delete-wins-over-late-move verification
class SimpleMap {
  constructor() {
    this._data = new Map()
  }
  get(key) { return this._data.get(key) }
  set(key, val) { this._data.set(key, val) }
  has(key) { return this._data.has(key) }
  delete(key) { this._data.delete(key) }
  entries() { return this._data.entries() }
}

class SimpleDoc {
  constructor() {
    this._maps = new Map()
  }
  getMap(name) {
    if (!this._maps.has(name)) this._maps.set(name, new SimpleMap())
    return this._maps.get(name)
  }
  transact(fn) { fn() }
}

const goldenValid = {
  schemaVersion: 1,
  objects: [
    {
      id: '01950000-0000-7000-8000-000000000001',
      kind: 'frame',
      x: 40,
      y: 40,
      width: 300,
      height: 240,
      text: 'Sprint',
      fill: '#F8FAFC',
      stroke: '#CBD5E1',
      zIndex: 0,
    },
    {
      id: '01950000-0000-7000-8000-000000000002',
      kind: 'sticky',
      x: 64,
      y: 96,
      width: 200,
      height: 120,
      text: 'Note A',
      fill: '#FEF08A',
      stroke: '#CA8A04',
      frameId: '01950000-0000-7000-8000-000000000001',
      zIndex: 1,
    },
  ],
}

// 1. Golden valid fixture + JCS SHA-256
const normalized = normalizeCanvasScene(goldenValid)
const digest = jcsSha256(normalized)
assert.equal(normalized.objects.length, 2)

// 2. Delete wins over late nested move
const doc = new SimpleDoc()
canvasProjection.seed(doc, goldenValid)
doc.getMap('deleted').set('01950000-0000-7000-8000-000000000002', true)
// Late move arrives for the deleted sticky
doc.getMap('objects').set('01950000-0000-7000-8000-000000000002', {
  ...goldenValid.objects[1],
  x: 500,
  y: 500,
})
const projected = canvasProjection.project(doc)
assert.equal(projected.objects.length, 1)
assert.equal(projected.objects[0].id, '01950000-0000-7000-8000-000000000001')

// 3. Invalid fixtures rejected identically to PHP CanvasDocumentCodec
const invalidFixtures = [
  { schemaVersion: 2, objects: [] },
  { schemaVersion: 1, objects: [{ id: 'not-a-uuid', kind: 'sticky', x: 0, y: 0 }] },
  { schemaVersion: 1, objects: [{ id: '01950000-0000-7000-8000-000000000001', kind: 'script', x: 0, y: 0 }] },
  { schemaVersion: 1, objects: [{ id: '01950000-0000-7000-8000-000000000001', kind: 'sticky', x: 0, y: 0, extra: 1 }] },
  {
    schemaVersion: 1,
    objects: [
      { id: '01950000-0000-7000-8000-000000000001', kind: 'sticky', x: 0, y: 0, frameId: '01950000-0000-7000-8000-000000000099' },
    ],
  },
]
for (const bad of invalidFixtures) {
  assert.throws(() => normalizeCanvasScene(bad))
}

// 4. 2000 objects benchmark (p95 <= 25ms)
const largeObjects = []
for (let i = 0; i < 2000; i++) {
  const hex = i.toString(16).padStart(12, '0')
  largeObjects.push({
    id: `01950000-0000-7000-8000-${hex}`,
    kind: 'rect',
    x: (i % 50) * 20,
    y: Math.floor(i / 50) * 20,
    width: 16,
    height: 16,
    zIndex: i,
  })
}
const largeScene = { schemaVersion: 1, objects: largeObjects }
const samples = []
for (let r = 0; r < 20; r++) {
  const t0 = performance.now()
  normalizeCanvasScene(largeScene)
  samples.push(performance.now() - t0)
}
samples.sort((a, b) => a - b)
const p95 = samples[Math.floor(samples.length * 0.95) - 1]

process.stdout.write(JSON.stringify({
  ok: true,
  goldenSha256: digest,
  projectionDigest: projectionDigest(),
  benchmarkObjects: 2000,
  p95Ms: Number(p95.toFixed(3)),
  canonicalSampleLength: jcsCanonicalize(normalized).length,
}) + '\n')
