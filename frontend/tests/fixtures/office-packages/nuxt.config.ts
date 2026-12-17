import { writeFileSync } from 'node:fs'
import { resolve } from 'node:path'

export default defineNuxtConfig({
  ssr: false,
  compatibilityDate: '2026-12-01',
  devtools: { enabled: false },
  hooks: {
    'build:manifest'(manifest) {
      for (const entry of Object.values(manifest)) {
        if (!entry.isEntry) entry.prefetch = false
      }
    },
  },
  css: [resolve(import.meta.dirname, '../../../app/assets/styles/main.scss')],
  vite: {
    resolve: { dedupe: ['vue'] },
    plugins: [{
      name: 'office-package-chunks',
      apply: 'build',
      generateBundle(_, bundle) {
        if (this.environment.name !== 'client') return
        const chunks = Object.values(bundle).flatMap((chunk) => chunk.type === 'chunk' ? [{
          file: chunk.fileName,
          entry: chunk.isEntry,
          imports: chunk.imports,
          modules: Object.keys(chunk.modules),
        }] : [])
        writeFileSync(resolve(import.meta.dirname, '.nuxt/office-chunks.json'), JSON.stringify(chunks))
      },
    }],
  },
})
