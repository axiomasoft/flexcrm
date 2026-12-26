import { existsSync, readdirSync, writeFileSync } from 'node:fs'
import { relative, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = import.meta.dirname
const axiomaUiVue = process.env.AXIOMA_UI_VUE_DIR || resolve(root, '../../packages/axioma-ui/vue')
const componentDirs = ['ui', 'navigation', 'layout']

const verticals = [...new Set((process.env.FLEXCRM_VERTICALS ?? '').split(',').filter(Boolean))]
const verticalPlugin = (name: string) => resolve(root, 'app/plugins/verticals', name + '.client.ts')
for (const name of verticals) {
  if (
    !/^[a-z][a-z0-9-]*$/.test(name) ||
    !existsSync(resolve(root, 'app/features', name, 'index.ts')) ||
    !existsSync(resolve(root, 'app/pages/vertical', name, 'index.vue'))
  ) {
    throw new Error('Unknown vertical: ' + name)
  }
}

export default defineNuxtConfig({
  ssr: false,
  compatibilityDate: '2026-12-01',

  future: {
    compatibilityVersion: 5,
  },

  vue: {
    vapor: true,
  },

  experimental: {
    typedPages: true,
    defaults: {
      nuxtLink: { prefetchOn: { visibility: false, interaction: true } },
    },
    viteEnvironmentApi: true,
    viewTransition: true,
  },

  devtools: { enabled: false },

  plugins: verticals.map(verticalPlugin).filter((file) => existsSync(file)),
  modules: ['@themeply/nuxt', '@pinia/nuxt'],

  themeply: {
    theme: './theme/theme.config.ts',
    // Breakpoints are compiled by the SCSS mixins.
    serialize: { emitCustomMedia: false },
    storageKey: 'flexcrm-theme',
    attribute: 'data-theme',
    fouc: true,
  },

  alias: {
    '#theme': resolve(root, 'theme/theme.config.ts'),
    // Resolve the SPA preload helper from this package even in a nested checkout.
    'unhead/lazy': fileURLToPath(import.meta.resolve('unhead/lazy')),
    '@axioma/ui-vue/action-form': resolve(axiomaUiVue, 'src/components/AxZ3ActionForm.vue'),
    '@axioma/ui-vue/button': resolve(axiomaUiVue, 'src/components/AxButton.vue'),
    '@axioma/ui-vue/field': resolve(axiomaUiVue, 'src/components/AxField.vue'),
    '@axioma/ui-vue/provider': resolve(axiomaUiVue, 'src/components/AxThemeScope.vue'),
    '@axioma/ui-vue/action': resolve(axiomaUiVue, 'src/action/index.ts'),
    '@axioma/ui-vue/theme': resolve(axiomaUiVue, 'src/theme/index.ts'),
    '@axioma/ui-vue': resolve(axiomaUiVue, 'src/index.ts'),
  },

  imports: { dirs: [] },
  pinia: { storesDirs: [] },

  components: componentDirs.map((dir) => ({
    path: `~/components/${dir}`,
    pathPrefix: false,
    extensions: ['.vue'],
  })),

  hooks: {
    'pages:extend'(pages) {
      // Optional modules enter the graph through their routes and an optional registration plugin.
      for (const page of [...pages]) {
        const name = page.path.match(/^\/vertical\/([^/]+)/)?.[1]
        if (name && !verticals.includes(name)) pages.splice(pages.indexOf(page), 1)
      }
      for (const file of readdirSync(resolve(root, 'app/pages'), {
        recursive: true,
        withFileTypes: true,
      })) {
        if (file.isFile() && (!file.name.endsWith('.vue') || /\.(spec|test)\./.test(file.name))) {
          throw new Error(`Only route SFCs belong in app/pages: ${file.name}`)
        }
      }
    },
    'components:extend'(components) {
      // Nuxt has already discarded duplicate names by the time this hook runs.
      const registered = new Set(components.map((c) => c.filePath))
      for (const dir of componentDirs) {
        const path = resolve(root, 'app/components', dir)
        for (const file of readdirSync(path, { recursive: true, encoding: 'utf8' })) {
          if (file.endsWith('.vue') && !registered.has(resolve(path, file))) {
            throw new Error(`Missing or shadowed Nuxt component: ${dir}/${file}`)
          }
        }
      }
    },
    'build:manifest'(manifest) {
      for (const entry of Object.values(manifest)) {
        if (!entry.isEntry) entry.prefetch = false
      }
    },
  },

  css: ['~/assets/styles/main.scss'],

  vite: {
    resolve: {
      dedupe: ['vue', 'naive-ui'],
    },
    define: { __FLEXCRM_VERTICALS__: JSON.stringify(verticals) },
    plugins: [
      {
        name: 'flexcrm:client-chunks',
        apply: 'build',
        generateBundle(_, bundle) {
          // The Nuxt manifest lacks the full list of modules folded into shared chunks.
          if (this.environment.name !== 'client') return
          const chunks = Object.values(bundle).flatMap((chunk) =>
            chunk.type === 'chunk'
              ? [
                  {
                    file: chunk.fileName,
                    entry: chunk.isEntry,
                    imports: chunk.imports,
                    sources: Object.keys(chunk.modules).map((id) =>
                      relative(root, id.split('?')[0]!).replaceAll('\\', '/'),
                    ),
                  },
                ]
              : [],
          )
          writeFileSync(resolve(root, '.nuxt/client-chunks.json'), JSON.stringify(chunks))
        },
      },
    ],
    css: {
      preprocessorOptions: {
        scss: {
          additionalData:
            '@use "~/assets/styles/tokens" as *; @use "~/assets/styles/mixins" as *;\n',
        },
      },
    },
    server: {
      proxy: {
        '/api/v1': {
          target: process.env.NUXT_DEV_API_PROXY || 'http://127.0.0.1:8080',
          changeOrigin: false,
        },
        '/sanctum': {
          target: process.env.NUXT_DEV_API_PROXY || 'http://127.0.0.1:8080',
          changeOrigin: false,
        },
        '/broadcasting': {
          target: process.env.NUXT_DEV_API_PROXY || 'http://127.0.0.1:8080',
          changeOrigin: false,
        },
        '/app': {
          target: process.env.NUXT_DEV_API_PROXY || 'http://127.0.0.1:8080',
          ws: true,
          changeOrigin: false,
        },
      },
    },
  },

  nitro: {
    preset: 'static',
  },

  app: {
    head: {
      htmlAttrs: { lang: 'ru' },
      title: 'FlexCRM',
      meta: [
        { charset: 'utf-8' },
        { name: 'viewport', content: 'width=device-width, initial-scale=1' },
      ],
    },
  },
})
