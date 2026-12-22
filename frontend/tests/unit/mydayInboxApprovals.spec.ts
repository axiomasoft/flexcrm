import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { nextTick, vaporInteropPlugin } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  ApprovalsPrototype,
  InboxPrototype,
  PROTOTYPE_MARKER_LABEL,
  TodayPrototype,
  resetMyDayPrototype,
  useMyDayPrototype,
} from '~/features/myday'

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/my-day/today', component: TodayPrototype },
      { path: '/my-day/inbox', component: InboxPrototype },
      { path: '/my-day/approvals', component: ApprovalsPrototype },
    ],
  })
}

async function mountComponent(
  component: typeof InboxPrototype | typeof ApprovalsPrototype | typeof TodayPrototype,
  initialPath: string,
  fetchSpy: ReturnType<typeof vi.spyOn>,
) {
  const router = makeRouter()
  await router.push(initialPath)
  await router.isReady()

  const wrapper = mount(component, {
    attachTo: document.body,
    global: {
      plugins: [router, vaporInteropPlugin],
    },
  })
  await nextTick()
  expect(fetchSpy).not.toHaveBeenCalled()
  return { wrapper, router }
}

describe('UI-40 · InboxPrototype & ApprovalsPrototype (/my-day/inbox, /my-day/approvals)', () => {
  let fetchSpy: ReturnType<typeof vi.spyOn>

  beforeEach(() => {
    resetMyDayPrototype('default')
    fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(() => {
      throw new Error('Prototype must not perform network requests')
    })
  })

  afterEach(() => {
    fetchSpy.mockRestore()
    document.body.innerHTML = ''
  })

  describe('InboxPrototype (/my-day/inbox)', () => {
    it('renders heading "Входящие", explicit prototype marker, and zero network calls', async () => {
      const { wrapper } = await mountComponent(InboxPrototype, '/my-day/inbox', fetchSpy)
      try {
        expect(wrapper.get('h1').text()).toBe('Входящие')
        expect(wrapper.get('[data-prototype-badge]').text()).toContain(PROTOTYPE_MARKER_LABEL)
        expect(wrapper.get('[data-prototype-banner]').text()).toContain(PROTOTYPE_MARKER_LABEL)
        expect(wrapper.get('[data-local-log]').text()).toContain('0 запросов в сеть')
        expect(wrapper.findAll('[data-inbox-item]')).toHaveLength(5)
        expect(fetchSpy).toHaveBeenCalledTimes(0)
      } finally {
        wrapper.unmount()
      }
    })

    it('filters by all / unread / action-required and groups by date or source', async () => {
      const { wrapper } = await mountComponent(InboxPrototype, '/my-day/inbox', fetchSpy)
      try {
        // Default grouping is by date: today / yesterday / earlier
        expect(wrapper.find('[data-inbox-group="date-today"]').exists()).toBe(true)
        expect(wrapper.find('[data-inbox-group="date-yesterday"]').exists()).toBe(true)
        expect(wrapper.find('[data-inbox-group="date-earlier"]').exists()).toBe(true)

        // Filter: unread (3 items)
        await wrapper.get('[data-filter="unread"]').trigger('click')
        await nextTick()
        expect(wrapper.findAll('[data-inbox-item]')).toHaveLength(3)

        // Filter: action-required (2 items)
        await wrapper.get('[data-filter="action"]').trigger('click')
        await nextTick()
        expect(wrapper.findAll('[data-inbox-item]')).toHaveLength(2)
        expect(wrapper.find('[data-inbox-item="inbox-approval-discount"]').exists()).toBe(true)
        expect(wrapper.find('[data-inbox-item="inbox-doc-version"]').exists()).toBe(true)

        // Back to all and switch grouping to source
        await wrapper.get('[data-filter="all"]').trigger('click')
        await wrapper.get('[data-group-by="source"]').trigger('click')
        await nextTick()
        expect(wrapper.find('[data-inbox-group="source-crm"]').exists()).toBe(true)
        expect(wrapper.find('[data-inbox-group="source-messenger"]').exists()).toBe(true)
        expect(wrapper.find('[data-inbox-group="source-documents"]').exists()).toBe(true)
        expect(wrapper.find('[data-inbox-group="source-feed"]').exists()).toBe(true)
        expect(wrapper.find('[data-inbox-group="source-tasks"]').exists()).toBe(true)

        // Narrow by source chip with no action items → empty state
        await wrapper.get('[data-filter="action"]').trigger('click')
        await wrapper.get('[data-source-filter="messenger"]').trigger('click')
        await nextTick()
        expect(wrapper.find('[data-inbox-empty]').exists()).toBe(true)
        expect(fetchSpy).toHaveBeenCalledTimes(0)
      } finally {
        wrapper.unmount()
      }
    })

    it('marks items read (single & all) without changing approval status', async () => {
      const { wrapper } = await mountComponent(InboxPrototype, '/my-day/inbox', fetchSpy)
      const state = useMyDayPrototype()
      try {
        const initialPending = state.pendingApprovalsCount.value
        expect(state.unreadInboxCount.value).toBe(3)

        // Mark approval-linked item as read
        await wrapper.get('[data-mark-read="inbox-approval-discount"]').trigger('click')
        await nextTick()
        expect(state.unreadInboxCount.value).toBe(2)
        expect(state.pendingApprovalsCount.value).toBe(initialPending)
        expect(
          wrapper.get('[data-inbox-item="inbox-approval-discount"] [data-linked-approval-status]').text(),
        ).toContain('Ожидает решения')

        // Toggle back to unread
        await wrapper.get('[data-mark-read="inbox-approval-discount"]').trigger('click')
        await nextTick()
        expect(state.unreadInboxCount.value).toBe(3)

        // Mark ALL read — still does NOT approve any pending item
        await wrapper.get('[data-mark-all-read]').trigger('click')
        await nextTick()
        expect(state.unreadInboxCount.value).toBe(0)
        expect(state.pendingApprovalsCount.value).toBe(initialPending)
        expect(wrapper.get('[data-mark-all-read]').attributes('disabled')).toBeDefined()
        expect(
          wrapper.get('[data-inbox-item="inbox-approval-discount"] [data-linked-approval-status]').text(),
        ).toContain('Ожидает решения')
        expect(fetchSpy).toHaveBeenCalledTimes(0)
      } finally {
        wrapper.unmount()
      }
    })

    it('navigates from approval-linked inbox item to /my-day/approvals with selected query', async () => {
      const { wrapper, router } = await mountComponent(InboxPrototype, '/my-day/inbox', fetchSpy)
      try {
        const link = wrapper.get('[data-open-approval="apr-discount-402"]')
        expect(link.attributes('href')).toBe('/my-day/approvals?selected=apr-discount-402')
        await link.trigger('click')
        await flushPromises()
        expect(router.currentRoute.value.path).toBe('/my-day/approvals')
        expect(router.currentRoute.value.query.selected).toBe('apr-discount-402')
        expect(fetchSpy).toHaveBeenCalledTimes(0)
      } finally {
        wrapper.unmount()
      }
    })
  })

  describe('ApprovalsPrototype (/my-day/approvals)', () => {
    it('renders heading "Согласования", tabs, prototype marker, and zero network calls', async () => {
      const { wrapper } = await mountComponent(ApprovalsPrototype, '/my-day/approvals', fetchSpy)
      try {
        expect(wrapper.get('h1').text()).toBe('Согласования')
        expect(wrapper.get('[data-prototype-badge]').text()).toContain(PROTOTYPE_MARKER_LABEL)
        expect(wrapper.get('[data-prototype-banner]').text()).toContain(PROTOTYPE_MARKER_LABEL)
        expect(wrapper.get('[data-tab="pending"]').text()).toContain('3')
        expect(wrapper.get('[data-tab="completed"]').text()).toContain('2')
        expect(wrapper.get('[data-local-log]').text()).toContain('0 запросов в сеть')
        expect(fetchSpy).toHaveBeenCalledTimes(0)
      } finally {
        wrapper.unmount()
      }
    })

    it('blocks actions with explanation on stale version (v2 / v3)', async () => {
      const { wrapper } = await mountComponent(
        ApprovalsPrototype,
        '/my-day/approvals?selected=apr-policy-stale',
        fetchSpy,
      )
      try {
        expect(wrapper.get('[data-detail-title]').text()).toContain('v2')
        expect(wrapper.get('[data-detail-version]').text()).toContain('v2')
        expect(wrapper.get('[data-detail-version]').text()).toContain('v3')

        const blockAlert = wrapper.get('[data-approval-block-reason]')
        expect(blockAlert.attributes('data-conflict-stale')).toBe('true')
        expect(blockAlert.text()).toContain('устаревшая версия v2')
        expect(blockAlert.text()).toContain('v3')

        expect(wrapper.get('[data-btn-approve]').attributes('disabled')).toBeDefined()
        expect(wrapper.get('[data-btn-return]').attributes('disabled')).toBeDefined()
        expect(wrapper.find('[data-decision-comment] textarea').attributes('disabled')).toBeDefined()
        expect(fetchSpy).toHaveBeenCalledTimes(0)
      } finally {
        wrapper.unmount()
      }
    })

    it('blocks actions with explanation when already decided by another approver', async () => {
      const { wrapper } = await mountComponent(
        ApprovalsPrototype,
        '/my-day/approvals?selected=apr-other-decided',
        fetchSpy,
      )
      try {
        // Automatically switches to completed tab for decided item
        expect(wrapper.get('[data-tab="completed"]').attributes('aria-selected')).toBe('true')
        const blockAlert = wrapper.get('[data-approval-block-reason]')
        expect(blockAlert.attributes('data-conflict-other')).toBe('true')
        expect(blockAlert.text()).toContain('другой согласующий')
        expect(blockAlert.text()).toContain('Елена Морозова')

        expect(wrapper.get('[data-btn-approve]').attributes('disabled')).toBeDefined()
        expect(wrapper.get('[data-btn-return]').attributes('disabled')).toBeDefined()
        expect(fetchSpy).toHaveBeenCalledTimes(0)
      } finally {
        wrapper.unmount()
      }
    })

    it('approves pending item locally and moves it to completed tab', async () => {
      const { wrapper } = await mountComponent(
        ApprovalsPrototype,
        '/my-day/approvals?selected=apr-discount-402',
        fetchSpy,
      )
      const state = useMyDayPrototype()
      try {
        const textarea = wrapper.get('[data-decision-comment] textarea')
        await textarea.setValue('Согласовано в демо-проверке')
        await wrapper.get('[data-btn-approve]').trigger('click')
        await nextTick()

        expect(wrapper.get('[data-decision-feedback]').text()).toContain('локально согласована')
        expect(state.pendingApprovalsCount.value).toBe(2)
        expect(state.completedApprovals.value).toHaveLength(3)
        expect(wrapper.get('[data-tab="pending"]').text()).toContain('2')
        expect(wrapper.get('[data-tab="completed"]').text()).toContain('3')
        expect(wrapper.get('[data-btn-approve]').attributes('disabled')).toBeDefined()
        expect(fetchSpy).toHaveBeenCalledTimes(0)
      } finally {
        wrapper.unmount()
      }
    })

    it('requires a reason before return, previews the reason before confirm, and supports cancel', async () => {
      const { wrapper } = await mountComponent(
        ApprovalsPrototype,
        '/my-day/approvals?selected=apr-travel-88',
        fetchSpy,
      )
      const state = useMyDayPrototype()
      try {
        // Attempt return with empty reason → inline error, status unchanged
        await wrapper.get('[data-btn-return]').trigger('click')
        await nextTick()
        expect(wrapper.get('[data-return-error]').text()).toContain('причину возврата')
        expect(wrapper.find('[data-return-confirm]').exists()).toBe(false)
        expect(state.pendingApprovalsCount.value).toBe(3)

        // Provide reason → opens preview confirmation with the exact reason
        const reason = 'Нужно приложить смету гостиницы'
        await wrapper.get('[data-decision-comment] textarea').setValue(reason)
        await wrapper.get('[data-btn-return]').trigger('click')
        await nextTick()
        expect(wrapper.find('[data-return-error]').exists()).toBe(false)
        expect(wrapper.get('[data-return-confirm]').text()).toContain(reason)
        expect(wrapper.get('[data-btn-approve]').attributes('disabled')).toBeDefined()

        // Cancel preserves pending status
        await wrapper.get('[data-btn-cancel-return]').trigger('click')
        await nextTick()
        expect(wrapper.find('[data-return-confirm]').exists()).toBe(false)
        expect(state.pendingApprovalsCount.value).toBe(3)

        // Open preview again and confirm
        await wrapper.get('[data-btn-return]').trigger('click')
        await nextTick()
        await wrapper.get('[data-btn-confirm-return]').trigger('click')
        await nextTick()

        expect(wrapper.get('[data-decision-feedback]').text()).toContain('возвращена на доработку')
        expect(state.pendingApprovalsCount.value).toBe(2)
        const updated = state.approvals.value.find((item) => item.id === 'apr-travel-88')
        expect(updated?.status).toBe('returned')
        expect(updated?.comment).toBe(reason)
        expect(fetchSpy).toHaveBeenCalledTimes(0)
      } finally {
        wrapper.unmount()
      }
    })

    it('shows read-does-not-approve notice and toggles mobile queue/detail state', async () => {
      const state = useMyDayPrototype()
      state.markInboxRead('inbox-approval-discount', true)

      const { wrapper } = await mountComponent(ApprovalsPrototype, '/my-day/approvals', fetchSpy)
      try {
        // Without ?selected= mobile layout starts on the queue
        expect(wrapper.get('.fx-approvals__layout').classes()).not.toContain('--detail-open')

        // Select the approval whose inbox notification was read
        await wrapper.get('[data-approval-item="apr-discount-402"]').trigger('click')
        await nextTick()
        expect(wrapper.get('.fx-approvals__layout').classes()).toContain('--detail-open')
        expect(wrapper.get('[data-read-not-approved-notice]').text()).toContain('не означает согласие')

        // Back button returns to mobile queue
        await wrapper.get('[data-mobile-back]').trigger('click')
        await nextTick()
        expect(wrapper.get('.fx-approvals__layout').classes()).not.toContain('--detail-open')
        expect(fetchSpy).toHaveBeenCalledTimes(0)
      } finally {
        wrapper.unmount()
      }
    })
  })

  describe('Shared state parity with TodayPrototype (UI-39)', () => {
    it('keeps unread inbox and pending approval counters synchronized across all three screens with zero network calls', async () => {
      const today = await mountComponent(TodayPrototype, '/my-day/today', fetchSpy)
      const inbox = await mountComponent(InboxPrototype, '/my-day/inbox', fetchSpy)
      const approvals = await mountComponent(
        ApprovalsPrototype,
        '/my-day/approvals?selected=apr-discount-402',
        fetchSpy,
      )
      try {
        // Initial parity
        expect(today.wrapper.get('[data-counter-inbox]').text()).toContain('3')
        expect(inbox.wrapper.get('[data-counter-inbox]').text()).toContain('3')
        expect(approvals.wrapper.get('[data-counter-inbox]').text()).toContain('3')

        expect(today.wrapper.get('[data-counter-approvals]').text()).toContain('3')
        expect(inbox.wrapper.get('[data-counter-approvals]').text()).toContain('3')
        expect(approvals.wrapper.get('[data-counter-pending]').text()).toContain('3')

        // Read in Inbox → Today & Approvals inbox counters drop to 2; approvals stay 3
        await inbox.wrapper.get('[data-mark-read="inbox-approval-discount"]').trigger('click')
        await nextTick()
        expect(today.wrapper.get('[data-counter-inbox]').text()).toContain('2')
        expect(inbox.wrapper.get('[data-counter-inbox]').text()).toContain('2')
        expect(approvals.wrapper.get('[data-counter-inbox]').text()).toContain('2')

        expect(today.wrapper.get('[data-counter-approvals]').text()).toContain('3')
        expect(inbox.wrapper.get('[data-counter-approvals]').text()).toContain('3')
        expect(approvals.wrapper.get('[data-counter-pending]').text()).toContain('3')

        // Approve in Approvals → Today & Inbox counters drop to 2 and linked badge updates
        await approvals.wrapper.get('[data-btn-approve]').trigger('click')
        await nextTick()
        expect(today.wrapper.get('[data-counter-approvals]').text()).toContain('2')
        expect(inbox.wrapper.get('[data-counter-approvals]').text()).toContain('2')
        expect(approvals.wrapper.get('[data-counter-pending]').text()).toContain('2')
        expect(
          inbox.wrapper.get('[data-inbox-item="inbox-approval-discount"] [data-linked-approval-status]').text(),
        ).toContain('Согласовано')

        expect(fetchSpy).toHaveBeenCalledTimes(0)
      } finally {
        today.wrapper.unmount()
        inbox.wrapper.unmount()
        approvals.wrapper.unmount()
      }
    })
  })
})
