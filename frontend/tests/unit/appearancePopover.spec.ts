import { mount } from '@vue/test-utils'
import { NConfigProvider } from 'naive-ui'
import { h, nextTick, ref, type VNode } from 'vue'
import { THEME_INJECTION_KEY } from '@themeply/vue'
import { describe, expect, it, vi } from 'vitest'
import { FxSelect } from '~/components/ui/controls'
import FxNamePopover from '~/components/ui/FxNamePopover.vue'
import FxThemeSwitch from '~/components/layout/FxThemeSwitch.vue'
import { useAppNaiveTheme, usePalette } from '~/composables/useAppNaiveTheme'

function mountWithTheme(editor: () => VNode) {
  const preference = ref('light')
  const theme = { preference, set: (value: string) => { preference.value = value } }
  return mount({
    setup() {
      const { naiveTheme, naiveOverrides } = useAppNaiveTheme(() => preference.value === 'dark', undefined)
      return () => h(NConfigProvider, { theme: naiveTheme.value, themeOverrides: naiveOverrides.value }, {
        default: () => [editor(), h(FxThemeSwitch)],
      })
    },
  }, {
    attachTo: document.body,
    global: { provide: { [THEME_INJECTION_KEY]: theme } },
  })
}

// Naive's clickoutside directive checks the down/up pair before the click.
async function click(target: HTMLElement) {
  target.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }))
  target.focus()
  target.dispatchEvent(new MouseEvent('mouseup', { bubbles: true }))
  target.dispatchEvent(new MouseEvent('click', { bubbles: true }))
  await nextTick()
}

function get(selector: string) {
  const node = document.querySelector<HTMLElement>(selector)
  if (!node) throw new Error(`Missing ${selector}`)
  return node
}

describe('Appearance changes with an open editor', () => {
  it('respects controlled visibility and accepts a selection after a touch on appearance', async () => {
    const show = ref(true)
    const value = ref<string | null>(null)
    const wrapper = mountWithTheme(() => h(FxSelect, {
      show: show.value,
      'onUpdate:show': (next: boolean) => { show.value = next },
      'onUpdate:value': (next: string) => { value.value = next },
      virtualScroll: false,
      options: [{ label: 'Диск', value: 'files' }],
    }))
    try {
      await nextTick()
      const trigger = get('[aria-label="Оформление"]')
      trigger.dispatchEvent(new Event('touchstart', { bubbles: true }))
      trigger.dispatchEvent(new Event('touchend', { bubbles: true }))
      await nextTick()
      expect(show.value).toBe(true)
      await click(get('.n-base-select-option'))
      expect(value.value).toBe('files')
      expect(show.value).toBe(false)
    } finally {
      wrapper.unmount()
    }
  })

  it('keeps an open select and its search until an ordinary outside click', async () => {
    const palette = usePalette()
    const wrapper = mountWithTheme(() => h(FxSelect, {
      filterable: true, virtualScroll: false, value: 'files',
      options: [{ label: 'Документы', value: 'files' }, { label: 'Архив', value: 'archive' }],
    }))
    try {
      await click(get('.n-base-selection'))
      const input = get('.n-base-selection input') as HTMLInputElement
      input.focus()
      input.value = 'Арх'
      input.dispatchEvent(new Event('input', { bubbles: true }))
      await nextTick()
      expect(get('.n-base-select-menu').textContent).toBe('Архив')

      await click(get('[aria-label="Оформление"]'))
      await click(await vi.waitFor(() => get('[aria-label="Палитра"] button:last-child')))
      await click(get('input[value="dark"]'))
      expect(get('.n-base-selection').classList.contains('n-base-selection--active')).toBe(true)
      expect(input.value).toBe('Арх')
      expect(get('.n-base-select-menu').style.getPropertyValue('--n-option-text-color-active')).toBe('#6be6c2')
      expect(get('.n-base-select-menu').textContent).toBe('Архив')
      await click(document.body)
      expect(get('.n-base-selection').classList.contains('n-base-selection--active')).toBe(false)
      expect(get('.n-base-selection').textContent).toContain('Документы')
    } finally {
      wrapper.unmount()
      palette.value = 'blue'
    }
  })

  it('keeps the name draft through the trigger, popup and both appearance controls', async () => {
    const show = ref(true)
    const palette = usePalette()
    const wrapper = mountWithTheme(() => h(FxNamePopover, {
      show: show.value, busy: false, label: 'Название диска',
      onClose: () => { show.value = false },
    }, () => h('button', 'Создать диск')))
    try {
      await nextTick()
      const input = get('.name-form input') as HTMLInputElement
      input.value = 'Черновик'
      input.dispatchEvent(new Event('input', { bubbles: true }))
      await nextTick()

      await click(get('[aria-label="Оформление"] svg'))
      expect(show.value).toBe(true)
      await click(get('.appearance strong'))
      await click(await vi.waitFor(() => get('[aria-label="Палитра"] button:last-child')))
      expect(palette.value).toBe('green')
      await click(get('input[value="dark"]'))
      expect(get('.name-form .n-button--primary-type').style.getPropertyValue('--n-color')).toBe('#43d5ac')
      expect(show.value).toBe(true)
      expect((get('.name-form input') as HTMLInputElement).value).toBe('Черновик')

      await click(document.body)
      expect(show.value).toBe(false)
      show.value = true
      await nextTick()
      expect((get('.name-form input') as HTMLInputElement).value).toBe('')
    } finally {
      wrapper.unmount()
      palette.value = 'blue'
    }
  })
})
