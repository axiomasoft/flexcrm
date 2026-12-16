import { resolve } from 'node:path'
import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

export default defineConfig({
  plugins: [vue()],
  resolve: {
    conditions: ['browser', 'module', 'import', 'default'],
    alias: {
      '~': resolve(import.meta.dirname, 'app'),
      '@': resolve(import.meta.dirname, 'app'),
      '#theme': resolve(import.meta.dirname, 'theme/theme.config.ts'),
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
        inline: ['vue', /^@vue\//, 'naive-ui', 'pinia', 'vue-router', '@tanstack/vue-query'],
      },
    },
  },
})
