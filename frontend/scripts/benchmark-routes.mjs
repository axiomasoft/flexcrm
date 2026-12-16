import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import {
  appendFileSync,
  cpSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'

const sandbox = mkdtempSync(join(tmpdir(), 'flexcrm-routes-'))
const file = (name) => join(sandbox, name)
const read = (name) => readFileSync(file(name), 'utf8')
function run(...args) {
  const started = performance.now()
  execFileSync('pnpm', args, {
    cwd: sandbox,
    stdio: 'inherit',
    env: { ...process.env, NUXT_TELEMETRY_DISABLED: '1', FLEXCRM_VERTICALS: enabled },
  })
  return Math.round(performance.now() - started)
}
let enabled = ''
try {
  for (const name of [
    'app',
    'scripts',
    'tests',
    'theme',
    'local-packages',
    'public',
    'package.json',
    'pnpm-lock.yaml',
    'nuxt.config.ts',
    'tsconfig.json',
  ]) {
    cpSync(name, file(name), { recursive: true })
  }
  run('install', '--prefer-offline', '--ignore-scripts', '--frozen-lockfile')
  run('feature:new', 'probe-deals', '--vertical')
  const pages = 'app/pages/vertical/probe-deals/'
  const feature = 'app/features/probe-deals/'
  appendFileSync(
    file(feature + 'index.ts'),
    `
export const dealKeys = ['deals'] as const
export const ProbeBoard = defineAsyncComponent(() => import('./ProbeBoard.vue'))
`,
  )
  writeFileSync(
    file(feature + 'ProbeBoard.vue'),
    `<script setup lang="ts">
import { Editor } from '@tiptap/core'
</script>
<template><h1>Kanban {{ Editor.name }}</h1></template>
`,
  )
  mkdirSync(file('app/plugins/verticals'), { recursive: true })
  writeFileSync(
    file('app/plugins/verticals/probe-deals.client.ts'),
    `import { defineNuxtPlugin } from '#app'
import { defineAsyncComponent } from 'vue'
import { useWorkspaceExtensions } from '~/composables/useWorkspaceExtensions'

export default defineNuxtPlugin({
  name: 'probe-deals',
  dependsOn: ['workspace-extensions'],
  setup({ vueApp }) {
    const extensions = vueApp.runWithContext(useWorkspaceExtensions)
    extensions.taskExtensions.push({
      id: 'probe', slot: 'section', permission: 'tasks.task.accept',
      view: defineAsyncComponent(() => import('~/features/probe-deals').then((m) => m.ProbeSection)),
    })
  },
})
`,
  )
  appendFileSync(
    file(feature + 'index.ts'),
    "export const ProbeSection = defineAsyncComponent(() => import('./ProbeSection.vue'))\n",
  )
  writeFileSync(
    file(feature + 'ProbeSection.vue'),
    `<script setup lang="ts">
import type { Task } from '~/core/contracts/workspace'
defineProps<{ task: Readonly<Task> }>()
</script>
<template><p>Probe {{ task.title }}</p></template>
`,
  )
  const route = read(pages + 'index.vue')
  writeFileSync(file(pages + 'board.vue'), route.replaceAll('ProbeDealsScreen', 'ProbeBoard'))
  run('generate')
  assert.ok(
    !read('.nuxt/client-chunks.json').includes('probe-deals'),
    'Disabled module reached the client',
  )
  assert.ok(!read('.nuxt/types/typed-router.d.ts').includes('probe-deals'), 'Disabled typed route')
  enabled = 'probe-deals'
  let created = 2
  const sizes = process.argv.includes('--smoke') ? [10] : [10, 100, 1000]
  for (const routes of sizes) {
    while (created < routes) writeFileSync(file(pages + 'item-' + ++created + '.vue'), route)
    rmSync(file('.nuxt'), { recursive: true, force: true })
    const prepareMs = run('exec', 'nuxt', 'prepare')
    const typed = '.nuxt/types/typed-router.d.ts'
    assert.equal(read(typed).split(pages).length - 1, routes)
    if (routes === 10) run('check:architecture')
    const typecheckMs = run('typecheck')
    const generateMs = run('generate')
    const bytes = (path) => statSync(file(path)).size
    console.log(
      JSON.stringify({
        routes,
        prepareMs,
        typecheckMs,
        generateMs,
        routerBytes: bytes(typed),
        importsBytes: bytes('.nuxt/imports.d.ts'),
        componentsBytes: bytes('.nuxt/components.d.ts'),
      }),
    )
    run('exec', 'node', 'tests/login.e2e.mjs')
    run('exec', 'node', 'tests/vertical.e2e.mjs')
  }
} finally {
  rmSync(sandbox, { recursive: true, force: true })
}
