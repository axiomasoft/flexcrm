import { defineTheme, defineTokens, resolveTheme, themeVars } from '@themeply/core'
import { generateScalePair, scaleToTokens } from '@themeply/colors'

/**
 * Bitrix24 Air–inspired cool ocean-azure & slate-mist palette,
 * synthesized as 12-step OKLCH scales for light & dark themes.
 */
const neutral = generateScalePair('oklch(0.55 0.015 245)')
const accent = generateScalePair('oklch(0.56 0.19 248)')

export const flexPalette = defineTokens('color', {
  neutral: scaleToTokens(neutral.light),
  neutralDark: scaleToTokens(neutral.dark),
  accent: scaleToTokens(accent.light),
  accentDark: scaleToTokens(accent.dark),
})

export const flexTheme = defineTheme({
  base: {
    color: {
      bg: {
        page: '#eef2f7',
        subtle: '#f5f7fa',
        elevated: '#ffffff',
      },
      text: '#1e293b',
      drive: { folder: '#38bdeb', media: '#9860db' },
      textMuted: '#535c69',
      border: '#dfe5ec',
      borderStrong: '#c6d0dc',
      action: {
        primary: '#0070e0',
        primaryHover: '#005ec0',
        primaryPressed: '#004ca0',
      },
      onPrimary: '#ffffff',
      focusRing: '#1b85f0',
      link: '#0066cc',
      linkHover: '#004f9e',
      status: {
        success: '#117c32',
        warning: '#d98a00',
        error: '#d93025',
        info: '#0369a1',
      },
      onSuccess: '#ffffff',
      onWarning: '#1e293b',
      onError: '#ffffff',
      onInfo: '#ffffff',
      shell: {
        sidebarBg: 'rgba(25, 38, 118, 0.34)',
        backdrop: '#27338e',
        foreground: '#ffffff',
        secondary: 'rgba(255,255,255,0.87)',
        line: 'rgba(255,255,255,0.21)',
        glass: 'rgba(255,255,255,0.12)',
        highlight: 'rgba(255,255,255,0.23)',
        shade: 'rgba(14,24,90,0.16)',
        create: '#07835c',
        createHover: '#066f50',
        blue: '#395bdc',
        green: '#007f66',
        sidebarHover: 'rgba(0, 112, 224, 0.07)',
        sidebarActive: 'rgba(0, 112, 224, 0.12)',
        headerBg: 'rgba(28, 37, 115, 0.28)',
        railBg: '#f8fafc',
        railActive: 'rgba(0, 112, 224, 0.12)',
        counterAlert: '#d93025',
        counterPrimary: '#0070e0',
      },
    },
    font: {
      sans: "'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif",
      mono: "'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, monospace",
    },
    text: {
      xs: { size: '0.75rem', lineHeight: 1.45 },
      sm: { size: '0.8125rem', lineHeight: 1.4 },
      base: { size: '0.875rem', lineHeight: 1.5 },
      lg: { size: '1rem', lineHeight: 1.45 },
      xl: { size: '1.125rem', lineHeight: 1.35 },
      '2xl': { size: '1.375rem', lineHeight: 1.25 },
      '3xl': { size: '1.75rem', lineHeight: 1.2 },
      '4xl': { size: '2.25rem', lineHeight: 1.15 },
    },
    space: {
      '2xs': '0.25rem',
      xs: '0.5rem',
      sm: '0.75rem',
      md: '1rem',
      lg: '1.5rem',
      xl: '2rem',
      '2xl': '3rem',
      '3xl': '4rem',
    },
    radius: {
      sm: '6px',
      md: '10px',
      lg: '14px',
      full: '999px',
    },
    shadow: {
      sm: '0 1px 2px rgb(15 23 42 / 0.06)',
      md: '0 6px 18px rgb(15 23 42 / 0.08)',
      lg: '0 14px 36px rgb(15 23 42 / 0.12)',
    },
    ease: {
      standard: 'cubic-bezier(0.2, 0.8, 0.2, 1)',
    },
    duration: {
      fast: '140ms',
      base: '220ms',
    },
    gradient: {
      brand: 'linear-gradient(135deg, #0070e0 0%, #00b4d8 100%)',
    },
    breakpoint: {
      sm: '640px',
      md: '768px',
      lg: '1024px',
      xl: '1280px',
    },
    layout: {
      wallpaperHue: 0,
      headerHeight: '56px',
      sidebarWidth: '232px',
      sidebarCollapsedWidth: '64px',
      railWidth: '64px',
      controlSmall: '28px',
      controlMedium: '34px',
      controlLarge: '40px',
      rowComfortable: '48px',
      rowCompact: '40px',
      touchTarget: '44px',
    },
  },
  themes: {
    dark: {
      color: {
        bg: {
          page: '#0f172a',
          subtle: '#162032',
          elevated: '#1b263b',
        },
        text: '#f1f5f9',
        textMuted: '#94a3b8',
        border: '#273549',
        borderStrong: '#3b4d68',
        action: {
          primary: '#389bff',
          primaryHover: '#58adff',
          primaryPressed: '#2183eb',
        },
        onPrimary: '#08111f',
        focusRing: '#58adff',
        link: '#60a5fa',
        linkHover: '#93c5fd',
        status: {
          success: '#22c55e',
          warning: '#f59e0b',
          error: '#f87171',
          info: '#38bdf8',
        },
        onSuccess: '#052e16',
        onWarning: '#1e293b',
        onError: '#2b0a0a',
        onInfo: '#082f49',
        shell: {
          sidebarBg: 'rgba(9, 17, 44, 0.54)',
          shade: 'rgba(6, 12, 39, 0.56)',
          sidebarHover: 'rgba(56, 155, 255, 0.12)',
          sidebarActive: 'rgba(56, 155, 255, 0.20)',
          headerBg: 'rgba(9, 17, 44, 0.45)',
          railBg: '#131d2f',
          railActive: 'rgba(56, 155, 255, 0.18)',
          counterAlert: '#dc2626',
          counterPrimary: '#389bff',
        },
      },
      shadow: {
        sm: '0 1px 3px rgb(0 0 0 / 0.35)',
        md: '0 6px 18px rgb(0 0 0 / 0.45)',
        lg: '0 14px 36px rgb(0 0 0 / 0.55)',
      },
    },
  },
})

export const resolvedFlexTheme = resolveTheme(flexTheme)

export interface ThemePalette {
  label: string
  swatch: string
  light: Readonly<Record<string, string>>
  dark: Readonly<Record<string, string>>
}

// A palette overlays either appearance. Keep the system preference and tenant overrides independent.
export function createPalette(
  label: string,
  swatch: string,
  definition: Parameters<typeof defineTheme>[0],
): ThemePalette {
  const resolved = resolveTheme(defineTheme(definition))
  return {
    label,
    swatch,
    light: resolved.vars,
    dark: { ...resolved.vars, ...themeVars(resolved, 'dark') },
  }
}

const green = createPalette('Зелёная', '#007f66', {
  base: {
    color: {
      action: { primary: '#00765e', primaryHover: '#006752', primaryPressed: '#005241' },
      focusRing: '#00806a', link: '#006c57', linkHover: '#005140',
      shell: {
        backdrop: '#064e4b', sidebarBg: 'rgba(2, 58, 60, 0.42)', headerBg: 'rgba(4, 65, 66, 0.38)',
        shade: 'rgba(2, 49, 43, 0.27)', create: '#00704c', createHover: '#00583d',
        sidebarHover: 'rgba(0, 130, 102, 0.08)', sidebarActive: 'rgba(0, 130, 102, 0.14)',
        railActive: 'rgba(0, 130, 102, 0.14)', counterPrimary: '#00765e',
      },
    },
    gradient: { brand: 'linear-gradient(135deg, #008668, #00bd99)' },
    layout: { wallpaperHue: -78 },
  },
  themes: {
    dark: {
      color: {
        action: { primary: '#43d5ac', primaryHover: '#74e7c7', primaryPressed: '#27bd97' },
        focusRing: '#60e1ba', link: '#6be6c2', linkHover: '#a1f4dd',
        shell: {
          shade: 'rgba(3, 29, 29, 0.63)', sidebarBg: 'rgba(3, 24, 28, 0.5)', headerBg: 'rgba(3, 24, 28, 0.46)',
          sidebarHover: 'rgba(67, 213, 172, 0.12)', sidebarActive: 'rgba(67, 213, 172, 0.20)',
          railActive: 'rgba(67, 213, 172, 0.20)', counterPrimary: '#43d5ac',
        },
      },
    },
  },
})

export const palettes = {
  blue: { label: 'Синяя', swatch: '#395bdc', light: {}, dark: {} },
  green,
} satisfies Record<string, ThemePalette>

export type PaletteKey = keyof typeof palettes

export default flexTheme
