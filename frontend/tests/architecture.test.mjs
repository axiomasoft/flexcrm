import { strict as assert } from 'node:assert'
import { spawnSync } from 'node:child_process'
import { mkdirSync, mkdtempSync, rmSync, symlinkSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import test from 'node:test'

test('the actual dependency rules catch forbidden Vue, TS, alias and lazy edges', (t) => {
  const cwd = mkdtempSync(join(tmpdir(), 'flexcrm-rules-'))
  t.after(() => rmSync(cwd, { force: true, recursive: true }))
  symlinkSync(resolve('node_modules'), join(cwd, 'node_modules'), 'dir')
  const files = {
    '.nuxt/tsconfig.app.json': JSON.stringify({
      include: ['../app/**/*.ts'],
      compilerOptions: { paths: { '~/*': ['../app/*'], '@/*': ['../app/*'] } },
    }),
    'app/features/auth/index.ts': "export { default as Login } from './Login.vue'",
    'app/features/auth/Login.vue': '<template><div/></template>',
    'app/features/tasks/index.ts': "export { Login } from '../auth'",
    'app/features/tasks/Board.vue': `<script setup lang="ts">
      import { NAlert } from 'naive-ui'
      const lazy = () => import('~/features/auth/Login.vue')
    </script><template><NAlert @click="lazy" /></template>`,
    'app/pages/login.vue': `<script setup lang="ts">
      import Login from '@/features/auth/Login.vue'
    </script><template><Login /></template>`,
    'app/core/index.ts': "export * from '~/features/tasks'",
    'app/core/a.ts': "import './b'",
    'app/core/b.ts': "import './a'",
    'app/components/ui/FxExample.vue': `<script setup>import '~/stores/session'</script>`,
    'app/stores/session.ts': 'export const session = 1',
  }
  for (const [file, contents] of Object.entries(files)) {
    mkdirSync(dirname(join(cwd, file)), { recursive: true })
    writeFileSync(join(cwd, file), contents)
  }
  const failure = spawnSync(
    resolve('node_modules/.bin/depcruise'),
    ['app', '--config', resolve('scripts/dependency-cruiser.mjs')],
    { cwd, encoding: 'utf8' },
  )
  assert.notEqual(failure.status, 0, 'CI must fail on an illegal dependency')
  const run = spawnSync(
    resolve('node_modules/.bin/depcruise'),
    ['app', '--config', resolve('scripts/dependency-cruiser.mjs'), '-T', 'json'],
    { cwd, encoding: 'utf8' },
  )
  assert.equal(run.status, 0, run.stderr)
  assert.ok(run.stdout, run.stderr)
  const { violations } = JSON.parse(run.stdout).summary
  for (const [rule, source] of [
    ['feature-public-entry-only', 'app/pages/login.vue'],
    ['only-pages-and-plugins-compose-features', 'app/core/index.ts'],
    ['no-cross-feature-imports', 'app/features/tasks/index.ts'],
    ['no-cross-feature-imports', 'app/features/tasks/Board.vue'],
    ['use-ui-facade', 'app/features/tasks/Board.vue'],
    ['ui-has-no-business-state', 'app/components/ui/FxExample.vue'],
    ['no-runtime-cycles', 'app/core/a.ts'],
  ]) {
    assert.ok(
      violations.some((v) => v.rule.name === rule && v.from === source),
      `Missing ${rule} on ${source}: ${JSON.stringify(violations)}`,
    )
  }
})
