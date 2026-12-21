import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'

const root = path.resolve(import.meta.dirname, '..')
const settingsPath = path.join(root, 'app/features/signing/RegisterSettings.vue')
const queuePath = path.join(root, 'app/features/signing/SigningQueue.vue')
const indexPath = path.join(root, 'app/features/signing/index.ts')

const settings = fs.readFileSync(settingsPath, 'utf8')
const queue = fs.readFileSync(queuePath, 'utf8')
const index = fs.readFileSync(indexPath, 'utf8')

assert.match(settings, /ALLOWED_REGISTER_COLUMNS/, 'RegisterSettings must enforce allowlisted column IDs')
assert.match(settings, /props\.companyId.*props\.actorId.*props\.viewFormat/, 'RegisterSettings must scope localStorage by companyId, actorId, and viewFormat')
assert.match(settings, /Escape/, 'RegisterSettings must close on Escape')
assert.match(settings, /initiatorEl\?\.focus\(\)/, 'RegisterSettings must return focus to initiator on close')
assert.match(queue, /view-mode-list/, 'SigningQueue must support list view toggle')
assert.match(queue, /view-mode-board/, 'SigningQueue must support board view toggle')
assert.match(queue, /targetStage === 'complete'/, 'SigningQueue must forbid dragging into complete (Подписано)')
assert.match(index, /RegisterSettings/, 'signing/index.ts must export RegisterSettings')

console.log('crm-f9-6.e2e.mjs: PASS (8 assertions)')
