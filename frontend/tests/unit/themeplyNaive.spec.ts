import { describe, expect, it } from 'vitest'
import { checkThemeContrast } from '@themeply/colors'
import { toNaive } from '@themeply/naive'
import { resolvedFlexTheme } from '#theme'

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

  it('passes WCAG 2.2 AA contrast checks on core semantic pairs', () => {
    const report = checkThemeContrast(resolvedFlexTheme.vars, { level: 'AA' })
    expect(report.pass).toBe(true)
  })
})
