import { resolve } from 'node:path'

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
    viteEnvironmentApi: true,
    viewTransition: true,
  },

  devtools: { enabled: false },

  modules: ['@themeply/nuxt', '@pinia/nuxt'],

  themeply: {
    theme: './theme/theme.config.ts',
    storageKey: 'flexcrm-theme',
    attribute: 'data-theme',
    fouc: true,
  },

  alias: {
    '#theme': resolve(import.meta.dirname, 'theme/theme.config.ts'),
  },

  components: [
    { path: '~/components/ui', pathPrefix: false },
    { path: '~/components/navigation', pathPrefix: false },
    { path: '~/components/layout', pathPrefix: false },
  ],

  css: ['~/assets/styles/main.scss'],

  vite: {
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
