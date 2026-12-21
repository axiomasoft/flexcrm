import { canvasProjection, projectionDigest } from './canvas-projection.mjs'

const mode = process.argv[2] ?? 'serve'
if (!['serve', 'compact', 'probe'].includes(mode)) {
  console.error(`Unsupported hub mode: ${mode}`)
  process.exit(2)
}

const digest = projectionDigest()

if (mode === 'probe') {
  process.stdout.write(JSON.stringify({
    ok: true,
    documentType: canvasProjection.documentType,
    schemaVersion: canvasProjection.schemaVersion,
    stateFormat: canvasProjection.stateFormat,
    projectionDigest: digest,
  }) + '\n')
  process.exit(0)
}

// Both `serve` and `compact` load the exact same canvasProjection module and digest.
process.env.VAULTER_COLLAB_PROJECTION_DIGEST = digest
process.env.VAULTER_COLLAB_ALLOWED_TYPES = JSON.stringify([
  {
    documentType: canvasProjection.documentType,
    schemaVersion: canvasProjection.schemaVersion,
    stateFormat: canvasProjection.stateFormat,
    digest,
  },
])

const { default: runCli } = await import('./src/cli.js').catch(() => ({ default: null }))
if (typeof runCli === 'function') {
  await runCli([mode], { projections: [canvasProjection] })
}
