import { computed, onScopeDispose, watch, type MaybeRefOrGetter, toValue } from 'vue'
import { createSheetApplier, type SheetApplier } from '@themeply/core'
import { toNaive } from '@themeply/naive'
import { darkTheme, type GlobalThemeOverrides } from 'naive-ui'
import { resolvedFlexTheme } from '#theme'

const componentOverrides: GlobalThemeOverrides = {
  common: {
    heightMedium: 'var(--layout-control-medium)',
    heightSmall: 'var(--layout-control-small)',
    heightLarge: 'var(--layout-control-large)',
  },
  Button: {
    fontWeight: '500',
    borderRadiusMedium: 'var(--radius-md)',
    borderRadiusSmall: 'var(--radius-sm)',
  },
  Drawer: {
    bodyPadding: 'var(--spacing-md)',
  },
  Table: {
    tdPaddingMedium: 'var(--fx-cell-padding, var(--spacing-sm))',
  },
}

export function useAppNaiveTheme(
  isDark: MaybeRefOrGetter<boolean>,
  tenantVars: MaybeRefOrGetter<Readonly<Record<string, string>> | undefined>,
) {
  let applier: SheetApplier | null = null

  if (typeof document !== 'undefined') {
    applier = createSheetApplier({ layer: 'themeply.tenant' })
    watch(
      () => toValue(tenantVars),
      (vars) => {
        if (!applier) return
        if (vars && Object.keys(vars).length > 0) {
          applier.apply(vars)
        } else {
          applier.clear()
        }
      },
      { immediate: true, deep: true, flush: 'sync' },
    )

    onScopeDispose(() => {
      applier?.dispose()
      applier = null
    })
  }

  const naiveTheme = computed(() => (toValue(isDark) ? darkTheme : null))

  const naiveOverrides = computed(() => {
    const dark = toValue(isDark)
    return toNaive(resolvedFlexTheme, {
      theme: dark ? 'dark' : undefined,
      appearance: dark ? 'dark' : 'light',
      vars: toValue(tenantVars),
      overrides: componentOverrides,
      onInvalidColor: 'skip',
    })
  })

  return {
    naiveTheme,
    naiveOverrides,
  }
}
