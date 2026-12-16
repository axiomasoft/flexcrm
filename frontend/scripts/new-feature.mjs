import assert from 'node:assert/strict'
import { existsSync, mkdirSync, writeFileSync } from 'node:fs'

const [, , name, mode, ...extra] = process.argv
assert.ok(
  name &&
    /^[a-z][a-z0-9]*(?:-[a-z][a-z0-9]*)*$/.test(name) &&
    [undefined, '--vertical'].includes(mode) &&
    !extra.length,
  'Usage: pnpm feature:new my-module [--vertical]',
)
const modulePath = 'app/features/' + name
const route = (mode ? 'vertical/' : '') + name
const pages = 'app/pages/' + route
const screen =
  name
    .split('-')
    .map((part) => part[0].toUpperCase() + part.slice(1))
    .join('') + 'Screen'
for (const path of [modulePath, pages, pages + '.vue'])
  assert.ok(!existsSync(path), 'Already exists: ' + path)
mkdirSync(modulePath)
mkdirSync(pages, { recursive: true })
writeFileSync(
  modulePath + '/index.ts',
  `import { defineAsyncComponent } from 'vue'

export const ${screen} = defineAsyncComponent(() => import('./${screen}.vue'))
`,
  { flag: 'wx' },
)
writeFileSync(
  modulePath + '/' + screen + '.vue',
  `<template>
  <section class="fx-work">
    <h1>${name}</h1>
  </section>
</template>
`,
  { flag: 'wx' },
)
writeFileSync(
  pages + '/index.vue',
  `<script setup lang="ts">
import { ${screen} } from '~/features/${name}'
</script>

<template><${screen} /></template>
`,
  { flag: 'wx' },
)
console.log(
  `Created /${route} in ${modulePath}` + (mode ? `. Enable with FLEXCRM_VERTICALS=${name}` : ''),
)
