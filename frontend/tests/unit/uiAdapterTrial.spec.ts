import { mount } from '@vue/test-utils'
import { THEME_INJECTION_KEY } from '@themeply/vue'
import { NConfigProvider } from 'naive-ui'
import { defineComponent, h, nextTick, provide, ref } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import { createAxActionController, type AxActionContext, type AxActionResult } from '@axioma/ui-vue/action'
import AxZ3ActionForm from '@axioma/ui-vue/action-form'
import { createAxThemeController } from '@axioma/ui-vue/theme'
import { dateRuRU, ruRU } from '~/components/ui/locales'
import {
  FxConfigProvider,
  FxDialogProvider,
  FxMessageProvider,
} from '~/components/ui/providers'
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

async function flush() {
  await Promise.resolve()
  await nextTick()
  await Promise.resolve()
  await nextTick()
}

describe('Y04b · Real axioma-ui Y04a adapter embedded inside FlexCRM (Z4)', () => {
  it('mounts real AxZ3ActionForm/AxButton/AxField inside single Flex NConfigProvider, keeps FxSelect open across theme switch, and restores CRM focus/scroll/keyboard', async () => {
    const palette = usePalette()
    const calls: AxActionContext[] = []
    const { wrapper, preference } = mountInFlexHost({
      submitHandler: async (ctx: AxActionContext): Promise<AxActionResult> => {
        calls.push(ctx)
        return { ok: true, outcomeKnown: true, httpStatus: 200, receiptId: `FLEX-${ctx.intentKey}` }
      },
    })
    try {
      await nextTick()
      // Exactly one NConfigProvider inside the entire FlexCRM host tree!
      expect(wrapper.findAllComponents(NConfigProvider)).toHaveLength(1)
      expect(wrapper.find('[data-fx-provider-mode]').text()).toBe('inherited-host')

      const crmPanel = wrapper.find('[data-fx-neighbor-crm]').element as HTMLElement
      const crmInput = wrapper.find('#fx-crm-neighbor-draft').element as HTMLInputElement
      const trigger = wrapper.find('[data-fx-open-trial]').element as HTMLButtonElement
      const beforeStyle = getComputedStyle(crmPanel)
      const beforeFont = beforeStyle.fontSize
      const beforeDisplay = beforeStyle.display
      crmPanel.scrollTop = 120
      crmInput.value = 'Не терять сделку'
      crmInput.dispatchEvent(new Event('input', { bubbles: true }))
      await nextTick()

      // Open trial tab -> still single NConfigProvider (AxThemeScope inherits host!).
      trigger.focus()
      await click(trigger)
      expect(wrapper.find('[data-fx-ui-trial-scope]').exists()).toBe(true)
      expect(wrapper.find('[data-ax-z3-form]').exists()).toBe(true)
      expect(wrapper.findAllComponents(NConfigProvider)).toHaveLength(1)

      // Open FxSelect inside trial tab, switch palette & dark theme.
      const selectSelection = wrapper.find('[data-fx-ui-trial-scope] .n-base-selection').element as HTMLElement
      await click(selectSelection)
      expect(document.querySelector('.n-base-select-menu')).not.toBeNull()

      await click(document.querySelector<HTMLElement>('[aria-label="Оформление"]')!)
      const lastPaletteBtn = await vi.waitFor(() => {
        const el = document.querySelector<HTMLElement>('[aria-label="Палитра"] button:last-child')
        if (!el) throw new Error('Waiting for palette popover')
        return el
      })
      await click(lastPaletteBtn)
      await click(document.querySelector<HTMLElement>('input[value="dark"]')!)
      expect(preference.value).toBe('dark')
      expect(palette.value).toBe('green')
      // Select menu stays open across theme changes and neighbor CRM keeps computed style & draft.
      expect(document.querySelector('.n-base-select-menu')).not.toBeNull()
      expect(crmInput.value).toBe('Не терять сделку')
      const duringStyle = getComputedStyle(crmPanel)
      expect(duringStyle.fontSize).toBe(beforeFont)
      expect(duringStyle.display).toBe(beforeDisplay)

      // Edit real AxZ3ActionForm draft, close with Escape -> restores focus & scrollTop to CRM!
      const adapterInput = wrapper.find('[data-ax-field-input="comment"]').element as HTMLInputElement
      adapterInput.value = 'Сохранить при закрытии'
      adapterInput.dispatchEvent(new Event('input', { bubbles: true }))
      await nextTick()

      window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
      await nextTick()
      expect(wrapper.find('[data-fx-ui-trial-scope]').exists()).toBe(false)
      expect(document.activeElement).toBe(trigger)
      expect(crmPanel.scrollTop).toBe(120)
      expect(document.documentElement.style.getPropertyValue('--ax-color-accent')).toBe('')

      // Verify next keyboard event reaches CRM neighbor directly after close.
      crmInput.focus()
      crmInput.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
      await nextTick()
      expect(wrapper.find('[data-fx-crm-enter-count]').text()).toContain('CRM Enter: 1')

      // Reopen via trigger -> still single provider, draft preserved in external controller!
      await click(trigger)
      expect(wrapper.findAllComponents(NConfigProvider)).toHaveLength(1)
      expect(
        (wrapper.find('[data-ax-field-input="comment"]').element as HTMLInputElement).value,
      ).toBe('Сохранить при закрытии')
      expect(calls).toHaveLength(0)
    } finally {
      wrapper.unmount()
    }
  })

  it('compares embedded Flex Y04a host against independent standalone Vue Y04a root on identical input and action state', async () => {
    const input = '1 250,50'
    const flexCalls: AxActionContext[] = []
    const standaloneCalls: AxActionContext[] = []

    const flex = mountInFlexHost({
      initialOpen: true,
      initialDraft: input,
      submitHandler: async (ctx: AxActionContext): Promise<AxActionResult> => {
        flexCalls.push(ctx)
        return { ok: true, outcomeKnown: true, httpStatus: 200, receiptId: 'RCP-SHARED' }
      },
    })

    const standaloneTheme = createAxThemeController({ mode: 'light', profile: 'airesto', orgId: 'org-flex-a' })
    const standaloneAction = createAxActionController(
      { orgId: 'org-flex-a', roleId: 'manager', objectId: 'deal-42' },
      input,
    )
    const standaloneWrapper = mount(AxZ3ActionForm, {
      attachTo: document.body,
      props: {
        controller: standaloneTheme,
        actionController: standaloneAction,
        orgId: 'org-flex-a',
        roleId: 'manager',
        objectId: 'deal-42',
        inheritProvider: false,
        submitHandler: async (ctx: AxActionContext): Promise<AxActionResult> => {
          standaloneCalls.push(ctx)
          return { ok: true, outcomeKnown: true, httpStatus: 200, receiptId: 'RCP-SHARED' }
        },
      },
    })

    try {
      await nextTick()
      // Flex host owns 1 NConfigProvider; standalone Vue owns 1 independent NConfigProvider.
      expect(flex.wrapper.findAllComponents(NConfigProvider)).toHaveLength(1)
      expect(standaloneWrapper.findAllComponents(NConfigProvider)).toHaveLength(1)
      expect(flex.wrapper.find('[data-fx-provider-mode]').text()).toBe('inherited-host')

      await click(flex.wrapper.find('button[type="submit"]').element as HTMLButtonElement)
      await click(standaloneWrapper.find('button[type="submit"]').element as HTMLButtonElement)
      await flush()

      expect(flexCalls).toHaveLength(1)
      expect(standaloneCalls).toHaveLength(1)
      expect(flexCalls[0]?.value).toBe(standaloneCalls[0]?.value)
      expect(flexCalls[0]?.orgId).toBe(standaloneCalls[0]?.orgId)
      expect(flexCalls[0]?.objectId).toBe(standaloneCalls[0]?.objectId)
      expect(flex.wrapper.find('[data-ax-posted-receipt]').text()).toContain('RCP-SHARED')
      expect(standaloneWrapper.find('[data-ax-posted-receipt]').text()).toContain('RCP-SHARED')
    } finally {
      flex.wrapper.unmount()
      standaloneWrapper.unmount()
    }
  })

  it('preserves unknown_outcome across close/reopen, locks 403 after editing, blocks 404 auto-substitution, and closes cleanly on popstate', async () => {
    let mode: '503' | '403' | 'ok' = '503'
    let calls = 0
    const { wrapper } = mountInFlexHost({
      initialOpen: true,
      submitHandler: async (): Promise<AxActionResult> => {
        calls += 1
        if (mode === '503') {
          return { ok: false, outcomeKnown: false, httpStatus: 503, code: 'TIMEOUT', message: 'Сбой связи (503)' }
        }
        if (mode === '403') {
          return { ok: false, outcomeKnown: true, httpStatus: 403, code: 'FORBIDDEN', message: 'Нет доступа (403)' }
        }
        return { ok: true, outcomeKnown: true, httpStatus: 200, receiptId: 'RCP-FLEX-OK' }
      },
    })
    try {
      await nextTick()
      const submitBtn = () => wrapper.find('button[type="submit"]').element as HTMLButtonElement
      const input = () => wrapper.find('[data-ax-field-input="comment"]').element as HTMLInputElement

      // 503 unknown_outcome survives close (popstate) and reopen!
      await click(submitBtn())
      await flush()
      expect(calls).toBe(1)
      expect(wrapper.find('[data-ax-z3-state="unknown_outcome"]').exists()).toBe(true)

      window.dispatchEvent(new PopStateEvent('popstate'))
      await nextTick()
      expect(wrapper.find('[data-fx-ui-trial-scope]').exists()).toBe(false)

      await click(wrapper.find('[data-fx-open-trial]').element as HTMLButtonElement)
      expect(wrapper.find('[data-ax-z3-state="unknown_outcome"]').exists()).toBe(true)
      expect(submitBtn().disabled).toBe(true)
      await click(submitBtn())
      expect(calls).toBe(1)

      // Reconcile as not_found -> 403 -> editing draft MUST NOT unlock retry!
      const trialVm = wrapper.findComponent(UiAdapterTrial).vm as any
      expect(trialVm.reconcileOutcome({ status: 'not_found' })).toBe(true)
      await nextTick()
      mode = '403'
      await click(submitBtn())
      await flush()
      expect(calls).toBe(2)
      expect(submitBtn().disabled).toBe(true)

      input().value = 'Правка после 403'
      input().dispatchEvent(new Event('input', { bubbles: true }))
      await nextTick()
      expect(submitBtn().disabled).toBe(true)
      await click(submitBtn())
      expect(calls).toBe(2)

      // Confirm access restored -> retry succeeds!
      expect(trialVm.confirmAccessUpdated(true)).toBe(true)
      await nextTick()
      mode = 'ok'
      await click(submitBtn())
      await flush()
      expect(calls).toBe(3)
      expect(wrapper.find('[data-ax-posted-receipt]').text()).toContain('RCP-FLEX-OK')
    } finally {
      wrapper.unmount()
    }
  })
})
