import { computed, onScopeDispose, watch, type MaybeRefOrGetter, toValue } from 'vue'
import { createSheetApplier, type SheetApplier } from '@themeply/core'
import { useNaiveTheme } from '@themeply/naive'
import { darkTheme, type GlobalThemeOverrides } from 'naive-ui'
import { resolvedFlexTheme } from '#theme'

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
      { immediate: true, deep: true },
    )

    onScopeDispose(() => {
      applier?.dispose()
      applier = null
    })
  }

  const componentOverrides: GlobalThemeOverrides = {
    common: {
      heightMedium: '34px',
      heightSmall: '28px',
      heightLarge: '40px',
    },
    Button: {
      fontWeight: '500',
      borderRadiusMedium: '8px',
      borderRadiusSmall: '6px',
    },
    Input: {
      borderRadius: '8px',
    },
    Card: {
      borderRadius: '14px',
    },
    Modal: {
      borderRadius: '14px',
    },
    Drawer: {
      bodyPadding: '16px',
    },
    Dropdown: {
      borderRadius: '10px',
    },
  }

  const naiveTheme = computed(() => (toValue(isDark) ? darkTheme : null))

  const naiveOverrides = useNaiveTheme(resolvedFlexTheme, {
    theme: () => (toValue(isDark) ? 'dark' : undefined),
    appearance: () => (toValue(isDark) ? 'dark' : 'light'),
    vars: () => toValue(tenantVars),
    overrides: componentOverrides,
    onInvalidColor: 'skip',
  })

  return {
    naiveTheme,
    naiveOverrides,
  }
}
