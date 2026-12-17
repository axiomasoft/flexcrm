import { describe, expect, it } from 'vitest'
import { effectScope, ref } from 'vue'
import { checkThemeContrast } from '@themeply/colors'
import { themeVars } from '@themeply/core'
import { toNaive } from '@themeply/naive'
import { resolvedFlexTheme } from '#theme'
import { useAppNaiveTheme } from '../../app/composables/useAppNaiveTheme'

describe('Themeply + Naive UI bridge', () => {
  it('converts base light theme to Naive GlobalThemeOverrides without BAD_COLOR', () => {
    const overrides = toNaive(resolvedFlexTheme, {
      appearance: 'light',
      onInvalidColor: 'throw',
    })
    expect(overrides.common?.primaryColor).toBe('#0070e0')
    expect(overrides.common?.bodyColor).toBe('#eef2f7')
  })

  it('converts dark theme and tenant vars overlay without BAD_COLOR', () => {
    const overrides = toNaive(resolvedFlexTheme, {
      theme: 'dark',
      appearance: 'dark',
      vars: { '--color-action-primary': '#0f766e' },
      onInvalidColor: 'throw',
    })
    expect(overrides.common?.primaryColor).toBe('#0f766e')
    expect(overrides.common?.bodyColor).toBe('#0f172a')
  })

  it.each(['light', 'dark'])('passes AA contrast checks on core %s semantic pairs', (appearance) => {
    const vars = appearance === 'dark' ? themeVars(resolvedFlexTheme, 'dark') : resolvedFlexTheme.vars
    const report = checkThemeContrast(vars, { level: 'AA' })
    expect(report.pass).toBe(true)
  })

  it('updates popup and command colors on tenant change and restores theme defaults on clear', () => {
    const dark = ref(false)
    const tenant = ref<Readonly<Record<string, string>>>({
      '--color-bg-elevated': '#fdf6e3',
      '--color-action-primary': '#115e59',
      '--color-on-primary': '#ffffff',
    })
    const scope = effectScope()
    try {
      const { naiveTheme, naiveOverrides } = scope.run(() => useAppNaiveTheme(dark, tenant))!
      expect(naiveTheme.value).toBeNull()
      expect(naiveOverrides.value.common?.popoverColor).toBe('#fdf6e3')
      expect(naiveOverrides.value.common?.modalColor).toBe('#fdf6e3')
      expect(naiveOverrides.value.common?.primaryColor).toBe('#115e59')
      expect(naiveOverrides.value.Button?.textColorPrimary).toBe('#ffffff')
      expect(naiveOverrides.value.common?.heightMedium).toBe('var(--layout-control-medium)')

      dark.value = true
      tenant.value = {}
      expect(naiveTheme.value?.name).toBe('dark')
      expect(naiveOverrides.value.common?.popoverColor).toBe('#1b263b')
      expect(naiveOverrides.value.common?.primaryColor).toBe('#389bff')
      expect(naiveOverrides.value.Button?.textColorPrimary).toBe('#08111f')
    } finally {
      scope.stop()
    }
  })
})
