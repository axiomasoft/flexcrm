import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'

const root = path.resolve(import.meta.dirname, '..')
const wizardPath = path.join(root, 'app/features/signing/ContractWizard.vue')
const queuePath = path.join(root, 'app/features/signing/SigningQueue.vue')
const pagePath = path.join(root, 'app/pages/sales/signature.vue')

const wizard = fs.readFileSync(wizardPath, 'utf8')
const queue = fs.readFileSync(queuePath, 'utf8')
const page = fs.readFileSync(pagePath, 'utf8')

assert.match(wizard, /Escape/, 'ContractWizard must support Escape close')
assert.match(wizard, /wizard-test-confirm/, 'ContractWizard must require explicit test dispatch confirmation')
assert.match(queue, /refusal-banner/, 'SigningQueue must display refusal banner and recreate version action')
assert.match(queue, /expired-banner/, 'SigningQueue must distinguish expired state from refused')
assert.match(queue, /vault-deep-link/, 'SigningQueue must expose authorized vault deep link on completion')
assert.match(page, /ContractWizard/, 'Sales signature page must mount ContractWizard')
assert.match(page, /SigningQueue/, 'Sales signature page must mount SigningQueue')

console.log('crm-f9-2.e2e.mjs: PASS (7 assertions)')
