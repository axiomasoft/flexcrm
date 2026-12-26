import { existsSync } from 'node:fs'
import { createRequire } from 'node:module'
import { resolve } from 'node:path'
import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

// Use the UI library's ESM entries so its components, test utils and Vapor share one Vue runtime.
const ui = createRequire(createRequire(import.meta.url).resolve('naive-ui'))
// Fallback for stale local @vaulter/vue tarballs that predate the ./theme.css export.
const vaulterThemeCss = resolve(import.meta.dirname, 'node_modules/@vaulter/vue/dist/theme.css')
const vaulterThemeAlias = existsSync(vaulterThemeCss)
  ? {}
  : { '@vaulter/vue/theme.css': resolve(import.meta.dirname, 'node_modules/@vaulter/vue/dist/vaulter-vue.css') }
const hasChatom = existsSync(resolve(import.meta.dirname, 'node_modules/@axiomasoft/chatom/package.json'))
const aifinaF1HostEntry = process.env.AIFINA_F1_HOST_ENTRY
  ? resolve(import.meta.dirname, process.env.AIFINA_F1_HOST_ENTRY)
  : resolve(import.meta.dirname, '../../aifina/apps/aifina-web/dist-f1-host/aifina-f1-host-view.js')
const hasAifinaF1Host = existsSync(aifinaF1HostEntry)
export default defineConfig({
  plugins: [
    vue(),
    {
      name: 'vitest-nuxt-app-stub',
      resolveId(id) {
        if (id === '#app') return '\0#app'
        if (id === '#imports') return '\0#imports'
        if (id === '#components') return '\0#components'
        if (id === '@aifina/f1-host' && !hasAifinaF1Host) return '\0@aifina/f1-host'
        if (!hasChatom) {
          if (id === '@axiomasoft/chatom') return '\0@axiomasoft/chatom'
          if (id === '@axiomasoft/chatom/vue') return '\0@axiomasoft/chatom/vue'
          if (id === '@axiomasoft/chatom/vue/style.css' || id === '@axiomasoft/chatom/vue/theme.css') {
            return '\0@axiomasoft/chatom/empty.css'
          }
        }
      },
      load(id) {
        if (id === '\0#app') return 'export function clearError() {}'
        if (id === '\0#imports')
          return "import { ref } from 'vue'\nexport function useState(_key, init) { return ref(init()) }\nexport function useHead() {}"
        if (id === '\0#components')
          return "export { RouterLink as NuxtLink } from 'vue-router'"
        if (id === '\0@aifina/f1-host')
          return "export const F1_SUPPORTED_VERSIONS = undefined\nexport const F1AccountingReadView = undefined\nexport async function loadF1AccountingReadView() { throw new Error('Aifina F1 host bundle is absent') }"
        if (id === '\0@axiomasoft/chatom')
          return 'export function createChatomChat() { return {} }\nexport function createChatomClient() { return {} }\nexport function channelName(id, space) { return `${space}:${id}` }'
        if (id === '\0@axiomasoft/chatom/vue')
          return "import { defineComponent, h } from 'vue'\nconst Pass = defineComponent({ setup(_, { slots }) { return () => slots.default?.() ?? null } })\nexport const ChannelView = Pass\nexport const ChatProvider = Pass\nexport const MessageItem = Pass\nexport const TypingIndicator = Pass\nexport function provideComponents() {}\nexport function provideExtensions() {}"
        if (id === '\0@axiomasoft/chatom/empty.css') return ''
      },
    },
  ],
  resolve: {
    conditions: ['browser', 'module', 'import', 'default'],
    alias: {
      ...vaulterThemeAlias,
      ...(hasAifinaF1Host ? { '@aifina/f1-host': aifinaF1HostEntry } : {}),
      '~': resolve(import.meta.dirname, 'app'),
      '@': resolve(import.meta.dirname, 'app'),
      '#theme': resolve(import.meta.dirname, 'theme/theme.config.ts'),
      vueuc: ui.resolve('vueuc/es/index.js'),
      vooks: ui.resolve('vooks/es/index.js'),
      vdirs: ui.resolve('vdirs/es/index.js'),
      'naive-ui': resolve(import.meta.dirname, 'node_modules/naive-ui/es/index.mjs'),
      vue: resolve(
        import.meta.dirname,
        'node_modules/vue/dist/vue.runtime-with-vapor.esm-browser.js',
      ),
      '@vue/test-utils': resolve(
        import.meta.dirname,
        'node_modules/@vue/test-utils/dist/vue-test-utils.esm-bundler.mjs',
      ),
    },
  },
  css: {
    preprocessorOptions: {
      scss: {
        additionalData: '@use "~/assets/styles/tokens" as *; @use "~/assets/styles/mixins" as *;\n',
      },
    },
  },
  test: {
    environment: 'happy-dom',
    globals: true,
    include: ['tests/**/*.spec.ts', 'app/**/*.spec.ts'],
    server: {
      deps: {
        inline: [
          '@vue/test-utils',
          'vueuc',
          'vooks',
          'vdirs',
          'vue',
          /^@vue\//,
          'naive-ui',
          'pinia',
          'vue-router',
          '@tanstack/vue-query',
          '@vueuse/core',
          '@vueuse/shared',
          '@vaulter/vue',
          '@vaulter/ai-vue',
          '@vaulter/editor-pro-vue',
        ],
      },
    },
  },
})
