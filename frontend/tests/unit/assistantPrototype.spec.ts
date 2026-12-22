import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { nextTick, vaporInteropPlugin } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  ASSISTANT_PROTOTYPE_MARKER_LABEL,
  AssistantPrototype,
  buildLocalPreviewReply,
  createDemoDialogs,
  createDemoKnowledgeSources,
  evaluateMessageGrounding,
  resolveCitationStatus,
  type AssistantPrototypeProps,
} from '~/features/assistant-prototype'
import AssistantActionsPage from '~/pages/assistant/actions.vue'
import AssistantDialogsPage from '~/pages/assistant/dialogs.vue'
import AssistantKnowledgePage from '~/pages/assistant/knowledge.vue'
import { useShellStore } from '~/stores/shell.store'

function mountPrototype(
  props: AssistantPrototypeProps = {},
  options?: { withPinia?: boolean },
) {
  const plugins = options?.withPinia ? [createPinia(), vaporInteropPlugin] : [vaporInteropPlugin]
  return mount(AssistantPrototype, {
    props,
    attachTo: document.body,
    global: {
      plugins,
    },
  })
}

describe('UI-66 assistantPrototype helpers', () => {
  it('resolves citation status and detects revoked and ungrounded messages', () => {
    const sources = createDemoKnowledgeSources('demo-acme')
    const dialogs = createDemoDialogs('demo-acme')

    expect(resolveCitationStatus({ sourceId: 'src-deal-418', label: 'x' }, sources)).toBe('active')
    expect(resolveCitationStatus({ sourceId: 'src-discounts-2025', label: 'x' }, sources)).toBe(
      'revoked',
    )
    expect(resolveCitationStatus({ sourceId: 'missing-id', label: 'x' }, sources)).toBe('missing')

    const handoff = dialogs[0]!
    expect(evaluateMessageGrounding(handoff.messages[1]!, sources)).toBe('grounded')
    expect(evaluateMessageGrounding(handoff.messages[3]!, sources)).toBe('has_revoked')

    const ungrounded = dialogs[1]!
    expect(evaluateMessageGrounding(ungrounded.messages[1]!, sources)).toBe('ungrounded')
  })

  it('ignores revoked sources when building local preview replies', () => {
    const sources = createDemoKnowledgeSources('demo-acme')
    const grounded = buildLocalPreviewReply('Напомни условия по сделке #418', sources)
    expect(grounded.grounding).toBe('grounded')
    expect(grounded.citations[0]?.sourceId).toBe('src-deal-418')

    // Query referencing revoked discount policy must return ungrounded reply
    const revokedOnly = buildLocalPreviewReply('скидки 2025', sources)
    expect(revokedOnly.grounding).toBe('ungrounded')
    expect(revokedOnly.citations).toHaveLength(0)

    const unknown = buildLocalPreviewReply('космодром байконур 2099', sources)
    expect(unknown.grounding).toBe('ungrounded')
    expect(unknown.text).toContain('Ответ без основания')
  })

  it('returns isolated clones from createDemoKnowledgeSources', () => {
    const a = createDemoKnowledgeSources('demo-acme')
    const b = createDemoKnowledgeSources('demo-acme')
    a[0]!.status = 'revoked'
    expect(b[0]!.status).toBe('active')
  })
})

describe('UI-66 · AssistantPrototype', () => {
  let fetchSpy: ReturnType<typeof vi.fn>

  beforeEach(() => {
    setActivePinia(undefined as never)
    fetchSpy = vi.fn(() => {
      throw new Error('Network fetch must never be called in AssistantPrototype!')
    })
    vi.stubGlobal('fetch', fetchSpy)
  })

  afterEach(() => {
    document.body.innerHTML = ''
    vi.unstubAllGlobals()
  })

  it('renders explicit mockup marker, dialogs, citations, revoked warning and makes 0 fetch calls', async () => {
    const wrapper = mountPrototype({ initialTab: 'dialogs' })
    await nextTick()

    const banner = wrapper.find('[data-testid="assistant-prototype-banner"]')
    expect(banner.exists()).toBe(true)
    expect(banner.text()).toContain(ASSISTANT_PROTOTYPE_MARKER_LABEL)

    expect(wrapper.find('[data-testid="dialog-item-dlg-deal-handoff"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="dialog-message-m2"]').text()).toContain('Сделка #418')
    expect(wrapper.find('[data-testid="revoked-source-warning"]').exists()).toBe(true)

    // Switch to ungrounded dialog
    await wrapper.find('[data-testid="dialog-item-dlg-ungrounded-forecast"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="ungrounded-warning"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="ungrounded-warning"]').text()).toContain(
      'Ответ без основания',
    )

    expect(fetchSpy).toHaveBeenCalledTimes(0)
    wrapper.unmount()
  })

  it('opens source viewer drawer with excerpt for active source and hides content for revoked source', async () => {
    const wrapper = mountPrototype({ initialTab: 'dialogs' })
    await nextTick()

    // Active source citation
    await wrapper.find('[data-testid="citation-btn-src-deal-418"]').trigger('click')
    await nextTick()
    const excerpt = document.body.querySelector('[data-testid="drawer-source-excerpt"]')
    expect(excerpt).not.toBeNull()
    expect(excerpt?.textContent).toContain('пилот на 30 рабочих мест')

    // Back to answer closes drawer
    const backBtn = document.body.querySelector('[data-testid="drawer-back-btn"]') as HTMLElement
    expect(backBtn).not.toBeNull()
    backBtn.click()
    await nextTick()

    // Revoked source citation hides excerpt and shows warning alert
    await wrapper.find('[data-testid="citation-btn-src-discounts-2025"]').trigger('click')
    await nextTick()
    expect(document.body.querySelector('[data-testid="drawer-revoked-alert"]')).not.toBeNull()
    expect(document.body.querySelector('[data-testid="drawer-source-excerpt"]')).toBeNull()

    expect(fetchSpy).toHaveBeenCalledTimes(0)
    wrapper.unmount()
  })

  it('handles local prompt submission without network calls', async () => {
    const wrapper = mountPrototype({ initialTab: 'dialogs' })
    await nextTick()

    const textarea = wrapper.find('[data-testid="assistant-prompt-input"] textarea')
    await textarea.setValue('неизвестный запрос без источника xyz')
    await wrapper.find('form').trigger('submit.prevent')
    await nextTick()

    const logText = wrapper.find('[data-testid="assistant-messages-log"]').text()
    expect(logText).toContain('неизвестный запрос без источника xyz')
    expect(logText).toContain('Ответ без основания')
    expect(wrapper.find('[data-testid="assistant-local-log"]').text()).toContain(
      'Локальный запрос без подтверждённого источника',
    )
    expect(fetchSpy).toHaveBeenCalledTimes(0)
    wrapper.unmount()
  })

  it('revokes and restores a knowledge source locally and reflects revocation in dialogs', async () => {
    const wrapper = mountPrototype({ initialTab: 'knowledge' })
    await nextTick()

    expect(wrapper.find('[data-testid="source-status-src-deal-418"]').text()).toContain('Актуально')
    await wrapper.find('[data-testid="toggle-revoke-src-deal-418"]').trigger('click')
    await nextTick()

    expect(wrapper.find('[data-testid="source-status-src-deal-418"]').text()).toContain('Отозван')
    expect(wrapper.find('[data-testid="source-card-src-deal-418"]').text()).toContain(
      'Содержимое скрыто',
    )

    // Switch back to dialogs and verify message m2 now shows revoked warning
    await wrapper.find('[data-testid="assistant-tab-dialogs"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="dialog-message-m2"]').text()).toContain('Источник отозван')

    // Restore source
    await wrapper.find('[data-testid="assistant-tab-knowledge"]').trigger('click')
    await nextTick()
    await wrapper.find('[data-testid="toggle-revoke-src-deal-418"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="source-status-src-deal-418"]').text()).toContain('Актуально')

    expect(fetchSpy).toHaveBeenCalledTimes(0)
    wrapper.unmount()
  })

  it('supports local confirm (with impact modal), cancel, simulated failure, and retry for actions', async () => {
    const wrapper = mountPrototype({ initialTab: 'actions' })
    await nextTick()

    expect(wrapper.find('[data-testid="actions-count-pending"]').text()).toBe('1')
    expect(wrapper.find('[data-testid="actions-count-cancelled"]').text()).toBe('1')
    expect(wrapper.find('[data-testid="actions-count-failed"]').text()).toBe('1')

    // 1. Confirm via impact summary modal
    await wrapper.find('[data-testid="action-confirm-open-act-update-task-204"]').trigger('click')
    await nextTick()
    const modal = document.body.querySelector('[data-testid="action-confirm-modal"]')
    expect(modal).not.toBeNull()
    expect(modal?.textContent).toContain('Сводка последствий')
    expect(modal?.textContent).toContain('реальные задачи и сделки в CRM не будут изменены')

    const confirmBtn = document.body.querySelector(
      '[data-testid="action-confirm-submit-act-update-task-204"]',
    ) as HTMLElement
    confirmBtn.click()
    await nextTick()
    expect(wrapper.find('[data-testid="action-status-act-update-task-204"]').text()).toContain(
      'Подтверждено в макете',
    )

    // 2. Cancel confirmed action locally
    await wrapper.find('[data-testid="action-cancel-act-update-task-204"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="action-status-act-update-task-204"]').text()).toContain(
      'Отменено',
    )

    // 3. Retry failed action -> returns to pending queue with incremented attempt counter
    expect(wrapper.find('[data-testid="action-error-act-send-checklist"]').exists()).toBe(true)
    await wrapper.find('[data-testid="action-retry-act-send-checklist"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="action-status-act-send-checklist"]').text()).toContain(
      'Ожидает подтверждения',
    )
    expect(wrapper.find('[data-testid="action-card-act-send-checklist"]').text()).toContain(
      'Попытка #2',
    )

    // 4. Simulate failure on pending action -> can retry again
    await wrapper.find('[data-testid="action-simulate-fail-act-send-checklist"]').trigger('click')
    await nextTick()
    expect(wrapper.find('[data-testid="action-status-act-send-checklist"]').text()).toContain(
      'Сбой в макете',
    )
    expect(wrapper.find('[data-testid="action-retry-act-send-checklist"]').exists()).toBe(true)

    expect(wrapper.find('[data-testid="assistant-local-log"]').text()).toContain(
      'Подтверждено в макете (без записи в CRM)',
    )
    expect(fetchSpy).toHaveBeenCalledTimes(0)
    wrapper.unmount()
  })

  it('clears draft, selected dialog, drawer, modal, and local log on company change', async () => {
    const wrapper = mountPrototype({ initialTab: 'dialogs', companyId: 'demo-acme' })
    await nextTick()

    const textarea = wrapper.find('[data-testid="assistant-prompt-input"] textarea')
    await textarea.setValue('секретный черновик первой компании')
    await wrapper.find('[data-testid="citation-btn-src-deal-418"]').trigger('click')
    await nextTick()
    expect(document.body.querySelector('[data-testid="drawer-source-excerpt"]')).not.toBeNull()

    await wrapper.setProps({ companyId: 'demo-north' })
    await nextTick()

    expect(wrapper.find('[data-testid="company-cleared-notice"]').exists()).toBe(true)
    expect(
      (wrapper.find('[data-testid="assistant-prompt-input"] textarea').element as HTMLTextAreaElement)
        .value,
    ).toBe('')
    expect(wrapper.find('[data-testid="dialogs-empty-selection"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="dialog-item-dlg-deal-handoff"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="dialog-item-dlg-north-sla"]').exists()).toBe(true)
    expect(document.body.querySelector('[data-testid="drawer-source-excerpt"]')).toBeNull()
    expect(wrapper.find('[data-testid="assistant-local-log"]').text()).toContain(
      'События этой сессии появятся здесь',
    )
    expect(fetchSpy).toHaveBeenCalledTimes(0)
    wrapper.unmount()
  })

  it('reacts to Pinia shell store company switch without leaking previous company state', async () => {
    const store = new Map<string, string>()
    vi.stubGlobal('localStorage', {
      getItem: (key: string) => store.get(key) ?? null,
      setItem: (key: string, value: string) => void store.set(key, value),
      removeItem: (key: string) => void store.delete(key),
      clear: () => void store.clear(),
    })

    const pinia = createPinia()
    setActivePinia(pinia)
    const shell = useShellStore(pinia)
    shell.bootstrap = {
      context: {
        company_id: 'demo-acme',
        company_name: 'ООО «Вектор»',
        active_role_id: 'role-user',
        active_role_name: 'Сотрудник',
        role_epoch: 1,
        companies: [],
        switchable_roles: [],
      },
      navigation: { default_route: '/messenger/chats', sidebar: [] },
      tenant: { account_id: 'acc-1', name: 'Demo', theme_patch: null },
      user: { id: 'u-1', display_name: 'Тест', email: 't@example.com' },
    } as never

    const wrapper = mount(AssistantPrototype, {
      props: { initialTab: 'dialogs' },
      attachTo: document.body,
      global: { plugins: [pinia, vaporInteropPlugin] },
    })
    await nextTick()

    expect(wrapper.find('[data-testid="assistant-company-tag"]').text()).toContain('ООО «Вектор»')
    await wrapper.find('[data-testid="assistant-prompt-input"] textarea').setValue('черновик acme')

    shell.bootstrap = {
      ...shell.bootstrap!,
      context: {
        ...shell.bootstrap!.context,
        company_id: 'demo-north',
        company_name: 'АО «Север-Сервис»',
      },
    } as never
    await nextTick()

    expect(wrapper.find('[data-testid="assistant-company-tag"]').text()).toContain('Север-Сервис')
    expect(wrapper.find('[data-testid="company-cleared-notice"]').exists()).toBe(true)
    expect(
      (wrapper.find('[data-testid="assistant-prompt-input"] textarea').element as HTMLTextAreaElement)
        .value,
    ).toBe('')
    expect(fetchSpy).toHaveBeenCalledTimes(0)
    wrapper.unmount()
  })

  it('mounts all three thin route pages cleanly on their matching tabs with 0 fetch calls', async () => {
    const dialogsPage = mount(AssistantDialogsPage, {
      attachTo: document.body,
      global: { plugins: [vaporInteropPlugin] },
    })
    const knowledgePage = mount(AssistantKnowledgePage, {
      attachTo: document.body,
      global: { plugins: [vaporInteropPlugin] },
    })
    const actionsPage = mount(AssistantActionsPage, {
      attachTo: document.body,
      global: { plugins: [vaporInteropPlugin] },
    })
    await nextTick()

    expect(dialogsPage.find('[data-testid="assistant-tab-dialogs"]').attributes('aria-selected')).toBe(
      'true',
    )
    expect(
      knowledgePage.find('[data-testid="assistant-tab-knowledge"]').attributes('aria-selected'),
    ).toBe('true')
    expect(actionsPage.find('[data-testid="assistant-tab-actions"]').attributes('aria-selected')).toBe(
      'true',
    )
    expect(fetchSpy).toHaveBeenCalledTimes(0)

    dialogsPage.unmount()
    knowledgePage.unmount()
    actionsPage.unmount()
  })
})
