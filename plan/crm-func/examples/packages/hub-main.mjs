// Точка входа доверенного образа. Параметры используются в serve и compact --pending.
import { main } from '@vaulter/collaboration-hub/cli'
import { canvasProjection } from './canvas-projection.mjs'

const exitCode = await main(process.argv.slice(2), {
  documentProjections: [canvasProjection],
})
if (exitCode !== null) process.exitCode = exitCode
