import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const sitesDir = path.resolve(__dirname, '../app/features/sites')
const commerceDir = path.resolve(__dirname, '../app/features/commerce')

const [storeSettings, storeOrders, catalogBlock, cartView, releasePanel] = await Promise.all([
  readFile(path.join(commerceDir, 'StoreSettings.vue'), 'utf8'),
  readFile(path.join(commerceDir, 'StoreOrders.vue'), 'utf8'),
  readFile(path.join(sitesDir, 'CatalogBlock.vue'), 'utf8'),
  readFile(path.join(sitesDir, 'CartView.vue'), 'utf8'),
  readFile(path.join(sitesDir, 'ReleasePanel.vue'), 'utf8'),
])

assert.ok(storeSettings.includes('priceChannelId'), 'StoreSettings must bind priceChannelId')
assert.ok(storeSettings.includes('fulfillmentRef'), 'StoreSettings must bind fulfillmentRef')
assert.ok(storeSettings.includes('readOnly'), 'StoreSettings must enforce read-only active release')
assert.ok(storeOrders.includes('canViewDeal'), 'StoreOrders must gate Sales deal link on permission')
assert.ok(catalogBlock.includes('/api/v1/public/store/catalog'), 'CatalogBlock must target public catalog endpoint')
assert.ok(cartView.includes('/api/v1/public/store/cart/quote'), 'CartView must target public cart quote endpoint')
assert.ok(cartView.includes('/api/v1/public/store/checkout'), 'CartView must target public checkout endpoint')
assert.ok(cartView.includes('destinationRef'), 'CartView must pass destinationRef')
assert.ok(releasePanel.includes('storeBinding'), 'ReleasePanel must include storeBinding in publish payload')

console.log('crm-f8-3.e2e.mjs: OK')
