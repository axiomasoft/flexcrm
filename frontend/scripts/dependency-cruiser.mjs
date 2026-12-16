const root = '^app/'
const feature = '^app/features/'
const composition = '^app/(pages|plugins)/'

export default {
  forbidden: [
    {
      name: 'no-runtime-cycles',
      severity: 'error',
      from: { path: root },
      to: { circular: true, viaOnly: { dependencyTypesNot: ['type-only'] } },
    },
    {
      name: 'resolve-local-imports',
      severity: 'error',
      from: { path: root },
      to: { couldNotResolve: true, path: '^(\\.|[/~]|@@?/|#build/)' },
    },
    {
      name: 'only-pages-and-plugins-compose-features',
      severity: 'error',
      from: { pathNot: '^app/(pages|plugins|features)/' },
      to: { path: feature },
    },
    {
      name: 'feature-public-entry-only',
      severity: 'error',
      from: { path: composition },
      to: { path: feature, pathNot: '^app/features/[^/]+/index\\.ts$' },
    },
    {
      name: 'no-cross-feature-imports',
      severity: 'error',
      from: { path: '^app/features/([^/]+)/' },
      to: { path: feature, pathNot: '^app/features/$1/' },
    },
    {
      name: 'no-imports-from-entry-points',
      severity: 'error',
      from: { path: root },
      to: { path: '^app/(pages|layouts|plugins|middleware)/' },
    },
    {
      name: 'core-is-independent',
      severity: 'error',
      from: { path: '^app/core/' },
      to: { path: root, pathNot: '^app/core/' },
    },
    {
      name: 'no-components-in-state',
      severity: 'error',
      from: { path: '^app/(stores|composables)/' },
      to: { path: '^app/components/' },
    },
    {
      name: 'ui-has-no-business-state',
      severity: 'error',
      from: { path: '^app/components/ui/' },
      to: {
        path: '^app/(core/api|stores|composables|components/(navigation|layout))/|(^|/)(pinia|vue-router|@tanstack/vue-query)(/|$)',
      },
    },
    {
      name: 'use-ui-facade',
      severity: 'error',
      from: { path: root, pathNot: '^app/(components/ui/|composables/useAppNaiveTheme\\.ts$)' },
      to: { path: '(^|/)naive-ui(/|$)' },
    },
  ],
  options: {
    doNotFollow: { path: 'node_modules|^\\.nuxt/' },
    exclude: { path: '\\.(spec|test)\\.[jt]sx?$' },
    tsConfig: { fileName: '.nuxt/tsconfig.app.json' },
    tsPreCompilationDeps: 'specify',
  },
}
