import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { darkTheme, NButton, NConfigProvider, NDropdown, NSelect } from 'naive-ui'
import { effectScope, h, nextTick, ref } from 'vue'
import { createMockTransport } from '~/core/api/mockTransport'
import { checkThemeContrast, contrastWCAG22Ratio as contrastRatio } from '@themeply/colors'
import { themeVars } from '@themeply/core'
import { toNaive } from '@themeply/naive'
import { createPalette, palettes, resolvedFlexTheme, type PaletteKey, type ThemePalette } from '#theme'
import {
  buildAppNaiveOverrides,
  resolveEffectiveThemeVars,
  resolvePaletteKey,
  useAppNaiveTheme,
  usePalette,
} from '../../app/composables/useAppNaiveTheme'

function mergedVars(paletteKey: string, mode: 'light' | 'dark', registry: Readonly<Record<string, ThemePalette>> = palettes) {
  const base = mode === 'dark'
    ? { ...resolvedFlexTheme.vars, ...themeVars(resolvedFlexTheme, 'dark') }
    : resolvedFlexTheme.vars
  return { ...base, ...resolveEffectiveThemeVars(paletteKey, mode === 'dark', undefined, registry) }
}

const fourCombos: readonly [PaletteKey, 'light' | 'dark', string, string][] = [
  ['blue', 'light', '#0070e0', '#ffffff'],
  ['blue', 'dark', '#389bff', '#1b263b'],
  ['green', 'light', '#00765e', '#ffffff'],
  ['green', 'dark', '#43d5ac', '#1b263b'],
]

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

  it.each(fourCombos)(
    'aligns Themeply, Naive UI controls and portals for %s/%s',
    (paletteKey, mode, expectedPrimary, expectedElevated) => {
      const effective = resolveEffectiveThemeVars(paletteKey, mode === 'dark')
      const overrides = buildAppNaiveOverrides(mode === 'dark', effective, 'throw')
      const fullVars = mergedVars(paletteKey, mode)

      expect(overrides.common?.primaryColor).toBe(expectedPrimary)
      expect(overrides.common?.bodyColor).toBe(fullVars['--color-bg-page'])
      expect(overrides.common?.popoverColor).toBe(expectedElevated)
      expect(overrides.common?.modalColor).toBe(expectedElevated)
      expect(overrides.common?.tableColor).toBe(expectedElevated)
      expect(overrides.common?.tableHeaderColor).toBe(fullVars['--color-bg-subtle'])

      // NPopover
      expect(overrides.Popover?.textColor).toBe(fullVars['--color-text'])
      // NSelect / InternalSelectMenu
      expect(overrides.InternalSelectMenu?.optionHeightMedium).toBe('34px')
      expect(overrides.InternalSelectMenu?.optionTextColorActive).toBe(fullVars['--color-link'])
      expect(overrides.InternalSelectMenu?.optionCheckColor).toBe(fullVars['--color-link'])
      // NDropdown
      expect(overrides.Dropdown?.optionHeightMedium).toBe('34px')
      expect(overrides.Dropdown?.optionTextColorActive).toBe(fullVars['--color-link'])
      // NDatePicker
      expect(overrides.DatePicker?.itemTextColorActive).toBe(fullVars['--color-on-primary'])
      // NDataTable
      expect(overrides.DataTable?.tdPaddingMedium).toBe('var(--fx-cell-padding, var(--spacing-sm))')
      expect(overrides.DataTable?.thPaddingMedium).toBe('var(--fx-cell-padding, var(--spacing-sm))')
      expect(overrides.DataTable?.tdTextColor).toBe(fullVars['--color-text'])
      // NButton
      expect(overrides.Button?.textColorPrimary).toBe(fullVars['--color-on-primary'])
    },
  )

  it.each(fourCombos)('passes AA contrast checks on %s/%s semantic and status pairs', (paletteKey, mode) => {
    const vars = mergedVars(paletteKey, mode)
    const report = checkThemeContrast(vars, { level: 'AA' })
    expect(report.pass).toBe(true)

    const pairs: [string, string, string][] = [
      ['onSuccess/success', vars['--color-on-success']!, vars['--color-status-success']!],
      ['onWarning/warning', vars['--color-on-warning']!, vars['--color-status-warning']!],
      ['onError/error', vars['--color-on-error']!, vars['--color-status-error']!],
      ['onInfo/info', vars['--color-on-info']!, vars['--color-status-info']!],
      ['shellForeground/shellCreate', vars['--color-shell-foreground']!, vars['--color-shell-create']!],
      ['shellForeground/counterAlert', vars['--color-shell-foreground']!, vars['--color-shell-counter-alert']!],
      ['shellForeground/swatch', vars['--color-shell-foreground']!, palettes[paletteKey].swatch],
      ['link/bgElevated', vars['--color-link']!, vars['--color-bg-elevated']!],
    ]
    for (const [label, fg, bg] of pairs) {
      expect(contrastRatio(fg, bg), `${paletteKey}/${mode} ${label}`).toBeGreaterThanOrEqual(4.5)
    }
  })

  it.each(fourCombos)('keeps the active profile role legible on %s/%s', (palette, mode) => {
    const vars = mergedVars(palette, mode)
    const ratio = contrastRatio(vars['--color-link-hover']!, vars['--color-shell-sidebar-active']!, {
      base: vars['--color-bg-elevated']!,
    })
    expect(ratio).toBeGreaterThanOrEqual(4.5)
  })

  it('keeps mounted fields, active menu items and primary buttons legible with and without Axioma overrides', async () => {
    const api = createMockTransport('axioma-stroy')
    await api.login({ email: 'demo@flexcrm.ru', password: 'secret-password', device_name: 'Vitest' })
    const { tenant } = await api.fetchShellBootstrap()
    expect(tenant.slug).toBe('axioma-stroy')
    const patch = tenant.theme_patch!.vars

    for (const [palette, mode] of fourCombos) {
      const dark = mode === 'dark'
      for (const vars of [undefined, patch]) {
        const effective = resolveEffectiveThemeVars(palette, dark, vars)
        const wrapper = mount(NConfigProvider, {
          attachTo: document.body,
          props: {
            theme: dark ? darkTheme : null,
            themeOverrides: buildAppNaiveOverrides(dark, effective, 'throw'),
          },
          slots: {
            default: () => [
              h(NSelect, { placeholder: 'Выберите диск', show: true, options: [{ label: 'Диск', value: 1 }] }),
              h(NDropdown, { show: true, options: [{ label: 'Диск', key: 1 }], value: 1 }, () => h('span')),
              h(NButton, { type: 'primary' }, () => 'Создать'),
            ],
          },
        })
        try {
          await nextTick()
          const context = `${palette}/${mode} ${vars ? tenant.slug : 'default'}`
          const check = (selector: string, text: string, bg: string) => {
            const style = document.querySelector<HTMLElement>(selector)!.style
            const color = (key: string) => style.getPropertyValue(`--n-${key}`).trim()
            const ratio = contrastRatio(color(text), color(bg), { base: color('color') })
            expect.soft(ratio, `${context} ${selector}`).toBeGreaterThanOrEqual(4.5)
          }
          check('.n-base-selection', 'placeholder-color', 'color')
          check('.n-button', 'text-color', 'color')
          for (const menu of ['.n-base-select-menu', '.n-dropdown']) {
            check(menu, 'option-text-color-active', 'option-color-active')
          }
        } finally {
          wrapper.unmount()
        }
      }
    }
  })

  it('updates popup and command colors on palette, mode and tenant changes', () => {
    const dark = ref(false)
    const tenant = ref<Readonly<Record<string, string>>>({
      '--color-bg-elevated': '#fdf6e3',
      '--color-action-primary': '#115e59',
      '--color-on-primary': '#ffffff',
    })
    const scope = effectScope()
    try {
      const palette = scope.run(() => usePalette())!
      const { naiveTheme, naiveOverrides } = scope.run(() => useAppNaiveTheme(dark, tenant))!

      expect(naiveTheme.value).toBeNull()
      expect(naiveOverrides.value.common?.popoverColor).toBe('#fdf6e3')
      expect(naiveOverrides.value.common?.modalColor).toBe('#fdf6e3')
      expect(naiveOverrides.value.common?.primaryColor).toBe('#115e59')
      expect(naiveOverrides.value.Button?.textColorPrimary).toBe('#ffffff')
      expect(naiveOverrides.value.common?.heightMedium).toBe('var(--layout-control-medium)')
      expect(naiveOverrides.value.InternalSelectMenu?.optionHeightMedium).toBe('34px')

      tenant.value = {}
      palette.value = 'green'
      expect(naiveOverrides.value.common?.primaryColor).toBe('#00765e')
      expect(naiveOverrides.value.common?.popoverColor).toBe('#ffffff')

      dark.value = true
      expect(naiveTheme.value?.name).toBe('dark')
      expect(naiveOverrides.value.common?.primaryColor).toBe('#43d5ac')
      expect(naiveOverrides.value.common?.popoverColor).toBe('#1b263b')
      expect(naiveOverrides.value.Button?.textColorPrimary).toBe('#08111f')

      palette.value = 'blue'
      expect(naiveOverrides.value.common?.primaryColor).toBe('#389bff')
      expect(naiveOverrides.value.common?.popoverColor).toBe('#1b263b')
    } finally {
      scope.stop()
    }
  })

  it('supports adding a third palette purely via config without modifying pages or components', () => {
    const violet = createPalette('Фиолетовая', '#6d28d9', {
      base: {
        color: {
          action: { primary: '#6d28d9', primaryHover: '#5b21b6', primaryPressed: '#4c1d95' },
          focusRing: '#7c3aed',
          link: '#6d28d9',
          linkHover: '#4c1d95',
          shell: {
            backdrop: '#3b0764',
            sidebarBg: 'rgba(59, 7, 100, 0.44)',
            headerBg: 'rgba(59, 7, 100, 0.38)',
            shade: 'rgba(46, 16, 101, 0.28)',
            create: '#047857',
            createHover: '#065f46',
            sidebarHover: 'rgba(109, 40, 217, 0.08)',
            sidebarActive: 'rgba(109, 40, 217, 0.14)',
            railActive: 'rgba(109, 40, 217, 0.14)',
            counterPrimary: '#6d28d9',
          },
        },
        gradient: { brand: 'linear-gradient(135deg, #6d28d9, #a855f7)' },
        layout: { wallpaperHue: 45 },
      },
      themes: {
        dark: {
          color: {
            action: { primary: '#c4b5fd', primaryHover: '#ddd6fe', primaryPressed: '#a78bfa' },
            focusRing: '#c4b5fd',
            link: '#c4b5fd',
            linkHover: '#ede9fe',
            shell: {
              shade: 'rgba(28, 10, 48, 0.62)',
              sidebarBg: 'rgba(28, 10, 48, 0.50)',
              headerBg: 'rgba(28, 10, 48, 0.46)',
              sidebarHover: 'rgba(196, 181, 253, 0.12)',
              sidebarActive: 'rgba(196, 181, 253, 0.20)',
              railActive: 'rgba(196, 181, 253, 0.20)',
              counterPrimary: '#c4b5fd',
            },
          },
        },
      },
    })

    const extendedRegistry = { ...palettes, violet }
    expect(resolvePaletteKey('violet', extendedRegistry)).toBe('violet')
    expect(resolvePaletteKey('unknown', extendedRegistry)).toBe('blue')

    for (const [mode, expectedPrimary] of [
      ['light', '#6d28d9'],
      ['dark', '#c4b5fd'],
    ] as const) {
      const effective = resolveEffectiveThemeVars('violet', mode === 'dark', undefined, extendedRegistry)
      const overrides = buildAppNaiveOverrides(mode === 'dark', effective, 'throw')
      const fullVars = mergedVars('violet', mode, extendedRegistry)
      expect(overrides.common?.primaryColor).toBe(expectedPrimary)
      expect(overrides.Dropdown?.optionTextColorActive).toBe(fullVars['--color-link'])
      expect(overrides.InternalSelectMenu?.optionTextColorActive).toBe(fullVars['--color-link'])
      expect(overrides.Popover?.textColor).toBe(fullVars['--color-text'])
      expect(overrides.DataTable?.tdTextColor).toBe(fullVars['--color-text'])
      expect(checkThemeContrast(fullVars, { level: 'AA' }).pass).toBe(true)
      expect(contrastRatio('#ffffff', violet.swatch)).toBeGreaterThanOrEqual(4.5)
    }
  })
})
