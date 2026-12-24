import { mount } from '@vue/test-utils'
import { THEME_INJECTION_KEY } from '@themeply/vue'
import { NConfigProvider } from 'naive-ui'
import { defineComponent, h, nextTick, provide, ref } from 'vue'
import { describe, expect, it } from 'vitest'
import {
  FxConfigProvider,
  FxDialogProvider,
  FxMessageProvider,
  dateRuRU,
  ruRU,
} from '~/components/ui/controls'
import { useAppNaiveTheme, usePalette } from '~/composables/useAppNaiveTheme'
import { UiAdapterTrial } from '~/features/ui-adapter-trial'

function mountInFlexHost(extraProps: Record<string, unknown> = {}) {
  const preference = ref('light')
  const theme = { preference, set: (value: string) => { preference.value = value } }

  const HostRoot = defineComponent({
    name: 'FlexHostRoot',
    setup() {
      const { naiveTheme, naiveOverrides } = useAppNaiveTheme(() => preference.value === 'dark', undefined)
      provide('flexcrm:provider-root', Object.freeze({ id: 'flexcrm-root', depth: 1 }))
      return () =>
        h(
          FxConfigProvider,
          {
            theme: naiveTheme.value,
            themeOverrides: naiveOverrides.value,
            locale: ruRU,
            dateLocale: dateRuRU,
          },
          {
            default: () =>
              h(FxMessageProvider, null, {
                default: () =>
                  h(FxDialogProvider, null, {
                    default: () => h(UiAdapterTrial, extraProps),
                  }),
              }),
          },
        )
    },
  })

  return {
    preference,
    wrapper: mount(HostRoot, {
      attachTo: document.body,
      global: { provide: { [THEME_INJECTION_KEY]: theme } },
    }),
  }
}

async function click(target: HTMLElement) {
  target.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }))
  target.focus()
  target.dispatchEvent(new MouseEvent('mouseup', { bubbles: true }))
  target.dispatchEvent(new MouseEvent('click', { bubbles: true }))
  await nextTick()
}

describe('Y04b · UI adapter embedded inside FlexCRM (Z4)', () => {
  it('uses a single NConfigProvider tree, preserves neighbor CRM state/scroll/focus, and restores CRM on close/reopen', async () => {
    const palette = usePalette()
    const { wrapper, preference } = mountInFlexHost()
    try {
      await nextTick()
      // Exactly one NConfigProvider inside the entire host tree!
      expect(wrapper.findAllComponents(NConfigProvider)).toHaveLength(1)
      expect(wrapper.find('[data-fx-provider-mode]').text()).toBe('inherited-host')

      const crmPanel = wrapper.find('[data-fx-neighbor-crm]').element as HTMLElement
      const crmInput = wrapper.find('#fx-crm-neighbor-draft').element as HTMLInputElement
      const trigger = wrapper.find('[data-fx-open-trial]').element as HTMLButtonElement
      const initialCrmStyle = crmPanel.getAttribute('style')
      crmPanel.scrollTop = 120
      crmInput.value = 'Не терять сделку'
      crmInput.dispatchEvent(new Event('input', { bubbles: true }))
      await nextTick()

      // Focus trigger and open trial tab.
      trigger.focus()
      await click(trigger)
      expect(wrapper.find('[data-fx-ui-trial-scope]').exists()).toBe(true)
      expect(wrapper.findAllComponents(NConfigProvider)).toHaveLength(1)

      // Open FxSelect inside trial tab, switch palette & dark theme.
      const selectSelection = wrapper.find('[data-fx-ui-trial-scope] .n-base-selection').element as HTMLElement
      await click(selectSelection)
      expect(document.querySelector('.n-base-select-menu')).not.toBeNull()

      await click(document.querySelector<HTMLElement>('[aria-label="Оформление"]')!)
      await click(document.querySelector<HTMLElement>('[aria-label="Палитра"] button:last-child')!)
      await click(document.querySelector<HTMLElement>('input[value="dark"]')!)
      expect(preference.value).toBe('dark')
      expect(palette.value).toBe('green')
      // Select menu stays open across theme changes and neighbor CRM keeps its style & draft.
      expect(document.querySelector('.n-base-select-menu')).not.toBeNull()
      expect(crmInput.value).toBe('Не терять сделку')
      expect(crmPanel.getAttribute('style')).toBe(initialCrmStyle)

      // Save trial draft, then close with Escape -> restores focus & scrollTop to CRM!
      const trialInput = wrapper.find('#fx-trial-draft').element as HTMLInputElement
      trialInput.value = 'Сохранить при закрытии'
      trialInput.dispatchEvent(new Event('input', { bubbles: true }))
      await nextTick()

      window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
      await nextTick()
      expect(wrapper.find('[data-fx-ui-trial-scope]').exists()).toBe(false)
      expect(document.activeElement).toBe(trigger)
      expect(crmPanel.scrollTop).toBe(120)
      expect(crmInput.value).toBe('Не терять сделку')
      expect(document.documentElement.style.getPropertyValue('--ax-color-accent')).toBe('')

      // Reopen trial tab -> still single provider, draft preserved!
      await click(trigger)
      expect(wrapper.findAllComponents(NConfigProvider)).toHaveLength(1)
      expect((wrapper.find('#fx-trial-draft').element as HTMLInputElement).value).toBe('Сохранить при закрытии')
    } finally {
      wrapper.unmount()
      palette.value = 'blue'
    }
  })

  it('reports standalone mode when mounted outside FlexCRM host provider', async () => {
    const preference = ref('light')
    const theme = { preference, set: (v: string) => { preference.value = v } }
    const wrapper = mount(UiAdapterTrial, {
      attachTo: document.body,
      global: { provide: { [THEME_INJECTION_KEY]: theme } },
    })
    try {
      await nextTick()
      expect(wrapper.find('[data-fx-provider-mode]').text()).toBe('standalone')
      expect(wrapper.findAllComponents(NConfigProvider)).toHaveLength(0)
    } finally {
      wrapper.unmount()
    }
  })

  it('handles 403/503, 404 without auto-substitution, org/role isolation, posted unlock, and popstate return', async () => {
    const orgId = ref('org-flex-a')
    const roleId = ref('manager')
    const canSubmit = ref(true)
    const objectId = ref<string | null>('deal-42')
    const preference = ref('light')
    const theme = { preference, set: (value: string) => { preference.value = value } }

    const Host = defineComponent({
      setup() {
        const { naiveTheme, naiveOverrides } = useAppNaiveTheme(() => preference.value === 'dark', undefined)
        provide('flexcrm:provider-root', Object.freeze({ id: 'flexcrm-root', depth: 1 }))
        return () =>
          h(
            FxConfigProvider,
            { theme: naiveTheme.value, themeOverrides: naiveOverrides.value, locale: ruRU, dateLocale: dateRuRU },
            {
              default: () =>
                h(UiAdapterTrial, {
                  initialOpen: true,
                  orgId: orgId.value,
                  roleId: roleId.value,
                  canSubmit: canSubmit.value,
                  objectId: objectId.value,
                }),
            },
          )
      },
    })

    const wrapper = mount(Host, {
      attachTo: document.body,
      global: { provide: { [THEME_INJECTION_KEY]: theme } },
    })
    try {
      await nextTick()

      // Save draft in org-flex-a/manager.
      const trialInput = wrapper.find('#fx-trial-draft').element as HTMLInputElement
      trialInput.value = 'Черновик A'
      trialInput.dispatchEvent(new Event('input', { bubbles: true }))
      await nextTick()

      // 503 failure keeps draft intact.
      await click(wrapper.find('[data-fx-trial-err-503]').element as HTMLElement)
      expect(wrapper.find('[data-fx-trial-error]').text()).toContain('503')
      expect(trialInput.value).toBe('Черновик A')

      // 403 failure refuses action with reason.
      await click(wrapper.find('[data-fx-trial-err-403]').element as HTMLElement)
      expect(wrapper.find('[data-fx-trial-error]').text()).toContain('403')

      // Posted + unlock.
      await click(wrapper.find('[data-fx-trial-submit]').element as HTMLElement)
      expect(wrapper.find('[data-fx-trial-receipt]').text()).toContain('FLEX-org-flex-a-')
      await click(wrapper.find('[data-fx-trial-unlock]').element as HTMLElement)
      expect(wrapper.find('[data-fx-trial-receipt]').exists()).toBe(false)

      // Save fresh draft before switching org.
      trialInput.value = 'Сохранить для A'
      trialInput.dispatchEvent(new Event('input', { bubbles: true }))
      await nextTick()

      // Disappeared object -> NO auto-substitution!
      objectId.value = null
      await nextTick()
      const trial = wrapper.findComponent(UiAdapterTrial)
      trial.vm.simulateAction('ok')
      await nextTick()
      expect(wrapper.find('[data-fx-trial-error]').text()).toContain('404')
      expect(wrapper.find('[data-fx-trial-submit]').attributes('disabled')).toBeDefined()

      // Org/role switch isolates draft and clears stale state.
      orgId.value = 'org-flex-b'
      roleId.value = 'viewer'
      canSubmit.value = false
      objectId.value = 'deal-99'
      await nextTick()
      expect(trialInput.value).toBe('')
      expect(wrapper.find('[data-fx-trial-submit]').attributes('disabled')).toBeDefined()

      // Return to org-flex-a/manager restores isolated draft.
      orgId.value = 'org-flex-a'
      roleId.value = 'manager'
      canSubmit.value = true
      objectId.value = 'deal-42'
      await nextTick()
      expect(trialInput.value).toBe('Сохранить для A')

      // History popstate closes tab cleanly.
      window.dispatchEvent(new PopStateEvent('popstate'))
      await nextTick()
      expect(wrapper.find('[data-fx-ui-trial-scope]').exists()).toBe(false)
    } finally {
      wrapper.unmount()
    }
  })
})
