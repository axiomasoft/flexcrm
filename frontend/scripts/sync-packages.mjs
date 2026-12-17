// Build pinned Git snapshots. Working files in developer checkouts are never copied.
import { execFileSync, spawnSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import {
  copyFileSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  realpathSync,
  rmSync,
  writeFileSync,
} from 'node:fs'
import { homedir, tmpdir } from 'node:os'
import { basename, dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { setTimeout as delay } from 'node:timers/promises'

const frontend = fileURLToPath(new URL('../', import.meta.url))
const root = resolve(frontend, '..')
const json = (file) => JSON.parse(readFileSync(file, 'utf8'))
const app = json(join(frontend, 'package.json'))
const manifest = json(join(root, 'architecture/manifests/private-packages.json'))
const packages = process.env.AXIOMA_PACKAGES_DIR || join(homedir(), 'projects/packages')
const lock = readFileSync(join(frontend, 'pnpm-lock.yaml'), 'utf8')
const groups = {
  chatom: { chatom: ['core'] },
  vaulter: {
    vaulter: ['vue'],
    'vaulter-collaboration': ['vue-collaboration'],
    'vaulter-editor-pro': ['docx', 'vue'],
    'vaulter-ai': ['vue'],
  },
  themeply: { themeply: ['core', 'colors', 'css', 'vue', 'naive', 'nuxt'] },
}

function read(cwd, command, ...args) {
  return execFileSync(command, args, { cwd, encoding: 'utf8' }).trim()
}

function run(cwd, command, ...args) {
  execFileSync(command, args, { cwd, stdio: 'inherit' })
}

async function checkout(work, id) {
  const privateRepo = manifest.repositories.find((repo) => repo.id === id)
  const repo = privateRepo ?? app.axioma[id]
  if (!repo || !/^[a-f0-9]{40}$/.test(repo.commit)) throw new Error('Missing Git pin for ' + id)
  if (privateRepo && !/^[a-f0-9]{40}$/.test(repo.tree_sha256))
    throw new Error('Missing Git tree for ' + id)
  const sources = [join(packages, id), join(root, '.private-vendor', id)]
  if (id === 'themeply') sources.unshift(process.env.THEMEPLY_SRC || join(packages, 'themeon'))
  const local =
    !process.argv.includes('--remote') &&
    sources.find(
      (path) =>
        existsSync(join(path, '.git')) &&
        spawnSync('git', ['-C', path, 'cat-file', '-e', repo.commit + '^{commit}'], {
          stdio: 'ignore',
        }).status === 0,
    )
  const source = local || repo.url
  const dir = join(work, id)
  console.log('Preparing', id, repo.commit, 'from', source)
  run(work, 'git', 'init', '--quiet', dir)
  for (let attempt = 1; ; attempt++) {
    try {
      run(
        dir,
        'git',
        '-c',
        'http.version=HTTP/1.1',
        'fetch',
        '--quiet',
        '--no-tags',
        '--depth=1',
        source,
        repo.commit,
      )
      break
    } catch (error) {
      if (local || attempt === 5) throw error
      // Avoid immediately retrying a transient connection reset.
      await delay(500 * 2 ** (attempt - 1))
    }
  }
  run(dir, 'git', 'checkout', '--quiet', '--detach', repo.commit)
  if (
    read(dir, 'git', 'rev-parse', 'HEAD') !== repo.commit ||
    (privateRepo && read(dir, 'git', 'rev-parse', 'HEAD^{tree}') !== repo.tree_sha256)
  )
    throw new Error('Git snapshot differs from the pin for ' + id)
  return dir
}

function checkHubProtocol(dir) {
  // Both protocol definitions come from the verified Collaboration tree used by Files and the Hub.
  const backend = readFileSync(join(dir, 'packages/hub/src/backend.js'), 'utf8')
  const php = readFileSync(
    join(dir, 'packages/collaboration/src/Http/Support/HubProtocol.php'),
    'utf8',
  )
  const hubHeader = backend.match(/^export const PROTOCOL_HEADER = '([^']+)'$/m)?.[1]
  const hubVersion = backend.match(/^export const PROTOCOL_VERSION = '(\d+)'$/m)?.[1]
  const phpHeader = php.match(/public const string HEADER = '([^']+)';/)?.[1]
  const phpVersion = php.match(/public const int VERSION = (\d+);/)?.[1]
  if (!hubHeader || !hubVersion || hubHeader !== phpHeader || hubVersion !== phpVersion)
    throw new Error('Collaboration Hub and PHP protocol declarations differ')
  console.log('Verified Collaboration Hub/PHP protocol', hubVersion, 'at', read(dir, 'git', 'rev-parse', 'HEAD'))
}

function buildVaulter(dir, names, out) {
  run(dir, 'npm', 'ci', '--ignore-scripts', '--no-fund', '--no-audit', '--prefer-offline')
  if (names.includes('vue-collaboration')) {
    // The workspace symlink would load a second Vue instance for the peer's Ref types.
    // Use the built peer in this temporary install, just as a consumer would.
    const pkg = join(dir, 'packages/vue-collaboration')
    const peer = join(pkg, 'node_modules/@vaulter/vue')
    const source = join(dir, '../vaulter/packages/vue')
    // Use the packed public entry, including emitted declaration files, as the peer.
    rmSync(peer, { recursive: true, force: true })
    mkdirSync(peer, { recursive: true })
    run(peer, 'tar', '-xf', join(out, 'vaulter-vue-' + json(join(source, 'package.json')).version + '.tgz'), '--strip-components=1')
  }
  for (const name of names) {
    const pkg = join(dir, 'packages', name)
    if (name === 'vue' && basename(dir) === 'vaulter') {
      run(pkg, 'npm', 'run', 'build')
      run(pkg, 'npm', 'pack', '--ignore-scripts', '--silent', '--pack-destination', out)
      continue
    }
    const file = join(pkg, 'tsconfig.json')
    const config = json(file)
    // Keep monorepo source aliases out of the public declarations.
    delete config.compilerOptions.paths
    config.include = ['src']
    writeFileSync(file, JSON.stringify(config))
    const vite = 'node_modules/.bin/vite'
    run(pkg, existsSync(join(pkg, vite)) ? join(pkg, vite) : join(dir, vite), 'build')
    if (!existsSync(join(pkg, 'dist/index.d.ts'))) throw new Error('Missing declarations in ' + pkg)
    run(pkg, 'npm', 'pack', '--ignore-scripts', '--silent', '--pack-destination', out)
  }
}

function workspacePnpm(dir) {
  const manager = json(join(dir, 'package.json')).packageManager.split('+')[0]
  const corepack = spawnSync('corepack', ['--version'], { stdio: 'ignore' }).status === 0
  return (cwd, ...args) => {
    if (corepack) run(cwd, 'corepack', 'pnpm', ...args)
    else run(cwd, 'npm', 'exec', '--yes', '--package', manager, '--', 'pnpm', ...args)
  }
}

function buildChatom(dir, out) {
  const pkg = join(dir, 'packages/core')
  const pnpm = workspacePnpm(dir)
  pnpm(dir, 'install', '--frozen-lockfile', '--ignore-scripts', '--prefer-offline')
  pnpm(pkg, 'run', 'build')
  const exports = json(join(pkg, 'package.json')).exports
  for (const [key, conditions] of [
    ['./vue', ['types', 'import']],
    ['./vue/style.css', ['types', 'default']],
  ]) {
    for (const condition of conditions) {
      const file = exports[key]?.[condition]
      if (!file || !existsSync(join(pkg, file)) || !realpathSync(join(pkg, file)).startsWith(pkg + '/'))
        throw new Error('Missing built Chatom export ' + key + ' (' + condition + ')')
    }
  }
  run(pkg, 'npm', 'pack', '--ignore-scripts', '--silent', '--pack-destination', out)
}

function buildThemeply(dir, names, out) {
  const pnpm = workspacePnpm(dir)
  pnpm(dir, 'install', '--frozen-lockfile', '--ignore-scripts', '--prefer-offline')
  pnpm(dir, '-r', ...names.flatMap((name) => ['--filter', '@themeply/' + name]), 'build')
  for (const name of names) {
    const pkg = join(dir, 'packages', name)
    const file = join(pkg, 'package.json')
    const config = json(file)
    // pnpm resolves workspace:* concurrently. Keep the original order for stable tarball hashes.
    for (const [dep, version] of Object.entries(config.dependencies ?? {})) {
      if (version !== 'workspace:*') continue
      delete config.dependencies[dep]
      config.dependencies[dep] = json(
        join(dir, 'packages', dep.split('/')[1], 'package.json'),
      ).version
    }
    writeFileSync(file, JSON.stringify(config))
    pnpm(pkg, 'pack', '--pack-destination', out)
  }
}

function matchesLock(path, file) {
  if (!existsSync(file)) return false
  const hash = createHash('sha512').update(readFileSync(file)).digest('base64')
  return lock.includes('integrity: sha512-' + hash + ', tarball: file:' + path + '}')
}

async function build(group, repos) {
  const paths = Object.values(app.dependencies)
    .map((spec) => spec.replace(/^file:(\.\/)?/, ''))
    .filter((path) => path.startsWith('local-packages/' + group + '/'))
  if (!paths.length) throw new Error('No consumer dependencies for ' + group)
  const update = process.argv.includes('--update')
  if (
    !update &&
    !process.argv.includes('--remote') &&
    paths.every((path) => matchesLock(path, join(frontend, path)))
  ) {
    console.log('Verified cached archives for', group)
    return
  }
  if (process.argv.includes('--check')) process.exit(1)
  const work = mkdtempSync(join(tmpdir(), 'flexcrm-' + group + '-'))
  try {
    const out = join(work, 'dist')
    mkdirSync(out)
    for (const [id, names] of Object.entries(repos)) {
      const dir = await checkout(work, id)
      if (id === 'vaulter-collaboration') checkHubProtocol(dir)
      if (group === 'chatom') buildChatom(dir, out)
      else if (group === 'themeply') buildThemeply(dir, names, out)
      else buildVaulter(dir, names, out)
    }
    for (const path of paths) {
      if (!update && !matchesLock(path, join(out, basename(path))))
        throw new Error(
          'Build differs from pnpm-lock.yaml for ' + path + '. Check Node and package versions.',
        )
    }
    for (const path of paths) {
      mkdirSync(dirname(join(frontend, path)), { recursive: true })
      copyFileSync(join(out, basename(path)), join(frontend, path))
    }
  } finally {
    rmSync(work, { recursive: true, force: true })
  }
}

const selected = process.argv.slice(2).filter((arg) => !arg.startsWith('--'))
for (const group of selected.length ? selected : Object.keys(groups)) {
  if (!Object.hasOwn(groups, group)) throw new Error('Unknown package group ' + group)
  await build(group, groups[group])
}
