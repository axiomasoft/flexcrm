import assert from 'node:assert/strict'
import { existsSync, readFileSync } from 'node:fs'

const manifest = JSON.parse(readFileSync('.nuxt/client-chunks.json', 'utf8'))
const chunks = new Map(manifest.map((chunk) => [chunk.file, chunk]))
const entries = manifest.filter((chunk) => chunk.entry)
assert.ok(entries.length, 'Missing client entry')
for (const chunk of manifest) {
  const outside = chunk.sources.find((source) => /^(\.\.\/)+node_modules\//.test(source))
  assert.ok(!outside, 'Client dependency outside the frontend lockfile: ' + outside)
  assert.ok(existsSync('.output/public/' + chunk.file), 'Missing generated chunk ' + chunk.file)
}

export function chunkOf(source) {
  const match = manifest.find((chunk) => chunk.sources.includes('app/' + source))
  assert.ok(match, 'Missing module in bundle audit: ' + source)
  return match.file
}

export const loginChunk = chunkOf('features/auth/screens/login/AuthScreen.vue')
const forbidden = [
  /^app\/features\/(?!auth\/)/,
  /^app\/features\/auth\/screens\/registration\//,
  /^app\/(pages\/(?!(login|index)\.vue)|layouts\/default\.vue)/,
  /(?:^|\/)node_modules\/(?:@tiptap|@vaulter|naive-ui\/(es|lib)\/(data-)?table\/src)\//,
]

export function checkLogin(files) {
  const visited = new Set(files)
  for (const file of visited) {
    const chunk = chunks.get(file)
    assert.ok(chunk, 'Unknown client chunk ' + file)
    const violation = chunk.sources.find((path) => forbidden.some((pattern) => pattern.test(path)))
    assert.ok(!violation, `Unexpected module on /login: ${violation} in ${file}`)
    for (const dependency of chunk.imports) visited.add(dependency)
  }
  return visited.size
}

const roots = [
  ...entries.map((chunk) => chunk.file),
  chunkOf('layouts/auth.vue'),
  chunkOf('pages/login.vue'),
  loginChunk,
]
for (const page of ['200.html', 'index.html', 'login/index.html']) {
  const html = readFileSync('.output/public/' + page, 'utf8')
  for (const [, file] of html.matchAll(/(?:src|href)=["']\/?(_nuxt\/[^"'?]+\.js)\b/g)) {
    roots.push(file)
  }
}
console.log(`Login bundle: ${checkLogin(roots)} static chunks checked`)
