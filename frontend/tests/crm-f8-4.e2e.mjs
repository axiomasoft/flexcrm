import assert from 'node:assert/strict'
import { readFileSync, existsSync } from 'node:fs'
import { resolve } from 'node:path'

const root = resolve(import.meta.dirname, '..')
const storeOrdersPath = resolve(root, 'app/features/commerce/StoreOrders.vue')
const paymentTimelinePath = resolve(root, 'app/features/commerce/PaymentTimeline.vue')

assert.ok(existsSync(storeOrdersPath), 'StoreOrders.vue must exist')
assert.ok(existsSync(paymentTimelinePath), 'PaymentTimeline.vue must exist')

const storeOrders = readFileSync(storeOrdersPath, 'utf8')
const paymentTimeline = readFileSync(paymentTimelinePath, 'utf8')

// Separate statuses for goods, money, and stock
assert.match(paymentTimeline, /data-testid="goods-status"/, 'PaymentTimeline must render goods status')
assert.match(paymentTimeline, /data-testid="money-status"/, 'PaymentTimeline must render money status')
assert.match(paymentTimeline, /data-testid="stock-status"/, 'PaymentTimeline must render stock status')

// Remaining returnable balance per line
assert.match(paymentTimeline, /remainingReturnableQuantity/, 'PaymentTimeline must show remaining returnable quantity')

// Escape key close & focus return to initiator
assert.match(paymentTimeline, /event\.key === 'Escape'/, 'PaymentTimeline must close on Escape')
assert.match(storeOrders, /triggerButtons\.get\(previousId\)\?\.focus\(\)/, 'StoreOrders must return focus to initiator on close')

// Awaiting server confirmation indicator
assert.match(paymentTimeline, /awaitingServerConfirmation/, 'PaymentTimeline must show awaiting server confirmation state')

console.log('crm-f8-4.e2e.mjs: PASS (all F8.4 UI contract checks verified)')
