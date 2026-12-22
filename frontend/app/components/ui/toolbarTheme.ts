import type { GlobalThemeOverrides } from 'naive-ui'

// Only the trigger sits over the wallpaper. Lists and dialogs use the normal surface.
const ink = 'var(--color-shell-foreground)'
const field = {
  color: 'var(--color-shell-glass)',
  textColor: ink,
  caretColor: ink,
  placeholderColor: 'var(--color-shell-secondary)',
  clearColor: 'var(--color-shell-secondary)',
  clearColorHover: ink,
  border: '1px solid var(--color-shell-line)',
  borderHover: '1px solid var(--color-shell-secondary)',
  borderFocus: '1px solid var(--color-shell-foreground)',
  fontSizeMedium: '14px',
}
export const toolbarTheme: GlobalThemeOverrides = {
  InternalSelection: {
    ...field, colorActive: 'var(--color-shell-header-bg)', borderActive: field.borderFocus, arrowColor: ink,
  },
  Radio: {
    buttonColor: 'transparent', buttonColorActive: 'var(--color-shell-highlight)',
    buttonTextColor: 'var(--color-shell-secondary)', buttonTextColorHover: ink, buttonTextColorActive: ink,
    buttonBorderColor: 'transparent', buttonBorderColorActive: 'transparent',
    buttonBoxShadow: 'none', buttonBoxShadowHover: 'none', buttonBoxShadowFocus: 'none',
    fontSizeMedium: '14px',
  },
  Button: {
    colorSuccess: 'var(--color-shell-create)', colorHoverSuccess: 'var(--color-shell-create-hover)',
    colorPressedSuccess: 'var(--color-shell-create-hover)', colorFocusSuccess: 'var(--color-shell-create-hover)',
    textColorSuccess: ink, textColorHoverSuccess: ink, textColorPressedSuccess: ink, textColorFocusSuccess: ink,
    borderSuccess: 'none', borderHoverSuccess: 'none', borderPressedSuccess: 'none', borderFocusSuccess: 'none',
    fontSizeMedium: '14px',
  },
}

export const toolbarSearchTheme: GlobalThemeOverrides = {
  Input: { ...field, colorHover: 'var(--color-shell-highlight)', colorFocus: 'var(--color-shell-header-bg)', iconColor: ink },
}
