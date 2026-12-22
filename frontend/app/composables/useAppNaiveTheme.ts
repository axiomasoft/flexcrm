import { computed, onScopeDispose, ref, watch, type MaybeRefOrGetter, type Ref, toValue } from 'vue'
import { createSheetApplier, themeVars, type SheetApplier } from '@themeply/core'
import { toNaive } from '@themeply/naive'
import { darkTheme, type GlobalThemeOverrides } from 'naive-ui'
import { palettes, resolvedFlexTheme, type PaletteKey, type ThemePalette } from '#theme'

const componentOverrides: GlobalThemeOverrides = {
  common: {
    heightMedium: 'var(--layout-control-medium)',
    heightSmall: 'var(--layout-control-small)',
    heightLarge: 'var(--layout-control-large)',
  },
  // The virtual list measures rows in JS, before CSS can resolve var().
  InternalSelectMenu: {
    optionHeightSmall: resolvedFlexTheme.vars['--layout-control-small'],
    optionHeightMedium: resolvedFlexTheme.vars['--layout-control-medium'],
    optionHeightLarge: resolvedFlexTheme.vars['--layout-control-large'],
  },
  Dropdown: {
    optionHeightSmall: resolvedFlexTheme.vars['--layout-control-small'],
    optionHeightMedium: resolvedFlexTheme.vars['--layout-control-medium'],
    optionHeightLarge: resolvedFlexTheme.vars['--layout-control-large'],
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
  DataTable: {
    tdPaddingMedium: 'var(--fx-cell-padding, var(--spacing-sm))',
    thPaddingMedium: 'var(--fx-cell-padding, var(--spacing-sm))',
  },
}

const baseDarkVars = themeVars(resolvedFlexTheme, 'dark')

export function resolvePaletteKey(
  key: string | undefined,
  registry: Readonly<Record<string, ThemePalette>> = palettes,
): string {
  if (key && Object.hasOwn(registry, key)) return key
  return Object.hasOwn(registry, 'blue') ? 'blue' : Object.keys(registry)[0]!
}

export function resolveEffectiveThemeVars(
  paletteKey: string,
  isDark: boolean,
  tenantOverrides?: Readonly<Record<string, string>>,
  registry: Readonly<Record<string, ThemePalette>> = palettes,
): Record<string, string> {
  const safeKey = resolvePaletteKey(paletteKey, registry)
  const palette = registry[safeKey]
  return {
    ...(palette ? palette[isDark ? 'dark' : 'light'] : {}),
    ...tenantOverrides,
  }
}

export function buildAppNaiveOverrides(
  isDark: boolean,
  effectiveVars: Readonly<Record<string, string>>,
  onInvalidColor: 'skip' | 'throw' = 'skip',
): GlobalThemeOverrides {
  const baseVars = isDark ? { ...resolvedFlexTheme.vars, ...baseDarkVars } : resolvedFlexTheme.vars
  const textColor = effectiveVars['--color-text'] ?? baseVars['--color-text']
  const linkColor = effectiveVars['--color-link'] ?? baseVars['--color-link']
  const resolvedComponentOverrides: GlobalThemeOverrides = {
    ...componentOverrides,
    InternalSelection: {
      color: effectiveVars['--color-bg-elevated'] ?? baseVars['--color-bg-elevated'],
      placeholderColor: effectiveVars['--color-text-muted'] ?? baseVars['--color-text-muted'],
    },
    Popover: {
      ...componentOverrides.Popover,
      ...(textColor ? { textColor } : {}),
    },
    DataTable: {
      ...componentOverrides.DataTable,
      ...(textColor ? { tdTextColor: textColor } : {}),
    },
    InternalSelectMenu: {
      ...componentOverrides.InternalSelectMenu,
      ...(linkColor
        ? {
            optionTextColorActive: linkColor,
            optionCheckColor: linkColor,
          }
        : {}),
    },
  }

  return toNaive(resolvedFlexTheme, {
    theme: isDark ? 'dark' : undefined,
    appearance: isDark ? 'dark' : 'light',
    vars: effectiveVars,
    overrides: resolvedComponentOverrides,
    onInvalidColor,
  })
}

const PALETTE_STORAGE_KEY = 'flexcrm-palette'
let paletteState: Ref<string> | null = null

function readSavedPalette(): string {
  try {
    return typeof window !== 'undefined' ? window.localStorage.getItem(PALETTE_STORAGE_KEY) ?? 'blue' : 'blue'
  } catch {
    return 'blue'
  }
}

function writeSavedPalette(value: string): void {
  try {
    if (typeof window !== 'undefined') window.localStorage.setItem(PALETTE_STORAGE_KEY, value)
  } catch {
    // Ignore storage errors (private mode, quota, restricted contexts).
  }
}

function getPaletteState(): Ref<string> {
  if (!paletteState) {
    paletteState = ref(readSavedPalette())
    if (typeof window !== 'undefined') {
      window.addEventListener('storage', (event) => {
        if (event.key === PALETTE_STORAGE_KEY || event.key === null) {
          paletteState!.value = event.newValue ?? 'blue'
        }
      })
    }
  }
  return paletteState
}

export function usePalette() {
  const saved = getPaletteState()
  return computed({
    get: () => resolvePaletteKey(saved.value) as PaletteKey,
    set: (value: PaletteKey) => {
      const next = resolvePaletteKey(value) as PaletteKey
      saved.value = next
      writeSavedPalette(next)
    },
  })
}

export function useAppNaiveTheme(
  isDark: MaybeRefOrGetter<boolean>,
  tenantVars: MaybeRefOrGetter<Readonly<Record<string, string>> | undefined>,
) {
  const palette = usePalette()
  const effectiveVars = computed(() =>
    resolveEffectiveThemeVars(palette.value, toValue(isDark), toValue(tenantVars)),
  )
  let applier: SheetApplier | null = null

  if (typeof document !== 'undefined') {
    applier = createSheetApplier({ layer: 'themeply.tenant' })
    watch(
      effectiveVars,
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
  const naiveOverrides = computed(() => buildAppNaiveOverrides(toValue(isDark), effectiveVars.value))

  return {
    naiveTheme,
    naiveOverrides,
  }
}
