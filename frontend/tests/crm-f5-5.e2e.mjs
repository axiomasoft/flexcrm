import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'

// Lightweight structural & contract verification for F5.5 canvas scene module
const sceneSource = await readFile(new URL('../app/features/canvas/scene.ts', import.meta.url), 'utf8')
const editorSource = await readFile(new URL('../app/features/canvas/CanvasEditor.vue', import.meta.url), 'utf8')
const boardsSource = await readFile(new URL('../app/pages/drive/boards.vue', import.meta.url), 'utf8')

assert.match(sceneSource, /CANVAS_DOCUMENT_TYPE\s*=\s*'flexcrm\/canvas'/)
assert.match(sceneSource, /cloneTemplateWithFreshIds/)
assert.match(sceneSource, /If-Match/)
assert.match(sceneSource, /response\.status === 412/)
assert.match(editorSource, /readOnly/)
assert.match(editorSource, /event\.key === 'Escape'/)
assert.match(boardsSource, /CanvasEditor/)

console.log('crm-f5-5.e2e.mjs: OK (7 assertions)')
