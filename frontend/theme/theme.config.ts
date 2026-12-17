import { defineTheme, defineTokens, resolveTheme } from '@themeply/core'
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
        success: '#149a3e',
        warning: '#c97a00',
        error: '#e53935',
        info: '#0284c7',
      },
      onSuccess: '#ffffff',
      onWarning: '#1e293b',
      onError: '#ffffff',
      onInfo: '#ffffff',
      shell: {
        sidebarBg: 'rgba(255, 255, 255, 0.78)',
        sidebarHover: 'rgba(0, 112, 224, 0.07)',
        sidebarActive: 'rgba(0, 112, 224, 0.12)',
        headerBg: 'rgba(255, 255, 255, 0.86)',
        railBg: '#f8fafc',
        railActive: 'rgba(0, 112, 224, 0.12)',
        counterAlert: '#ff5752',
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
          sidebarBg: 'rgba(22, 32, 50, 0.86)',
          sidebarHover: 'rgba(56, 155, 255, 0.12)',
          sidebarActive: 'rgba(56, 155, 255, 0.20)',
          headerBg: 'rgba(22, 32, 50, 0.88)',
          railBg: '#131d2f',
          railActive: 'rgba(56, 155, 255, 0.18)',
          counterAlert: '#ef4444',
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

export default flexTheme
