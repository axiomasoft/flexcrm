import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { nextTick, vaporInteropPlugin } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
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
      { path: '/my-day/inbox', component: { template: '<div data-inbox-page>Inbox</div>' } },
      { path: '/my-day/approvals', component: { template: '<div data-approvals-page>Approvals</div>' } },
    ],
  })
}

async function mountToday(fetchSpy: ReturnType<typeof vi.spyOn>) {
  const router = makeRouter()
  await router.push('/my-day/today')
  await router.isReady()

  const wrapper = mount(TodayPrototype, {
    attachTo: document.body,
    global: {
      plugins: [router, vaporInteropPlugin],
    },
  })
  await nextTick()
  expect(fetchSpy).not.toHaveBeenCalled()
  return { wrapper, router }
}

describe('UI-39 · TodayPrototype (/my-day/today)', () => {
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

  it('renders exact heading "Сегодня" with explicit prototype marker and zero network calls', async () => {
    const { wrapper } = await mountToday(fetchSpy)
    try {
      expect(wrapper.get('h1').text()).toBe('Сегодня')
      expect(wrapper.get('[data-prototype-badge]').text()).toContain(PROTOTYPE_MARKER_LABEL)
      expect(wrapper.get('[data-prototype-banner]').text()).toContain(PROTOTYPE_MARKER_LABEL)
      expect(wrapper.get('[data-local-log]').text()).toContain('0 запросов в сеть')
      expect(wrapper.get('[data-next-meeting]').exists()).toBe(true)
      expect(wrapper.get('[data-overdue-section]').exists()).toBe(true)
      expect(wrapper.get('[data-jump-now-top]').exists()).toBe(true)
      expect(wrapper.get('[data-now-marker]').text()).toContain('Сейчас · 10:00')
      expect(fetchSpy).toHaveBeenCalledTimes(0)
    } finally {
      wrapper.unmount()
    }
  })

  it('deduplicates agenda entries sharing the same objectKey and keeps both sources', async () => {
    const { wrapper } = await mountToday(fetchSpy)
    try {
      const mergedItems = wrapper.findAll('[data-agenda-item="deal:402"]')
      expect(mergedItems).toHaveLength(1)
      const text = mergedItems[0]!.text()
      expect(text).toContain('Объединено · 2')
      expect(text).toContain('Календарь')
      expect(text).toContain('Задачи')
      expect(wrapper.get('[data-dedup-summary]').text()).toContain('Объединено дублей: 1')
      expect(fetchSpy).toHaveBeenCalledTimes(0)
    } finally {
      wrapper.unmount()
    }
  })

  it('keeps counters strictly synchronized with shared useMyDayPrototype state and does not conflate read with approval', async () => {
    const { wrapper } = await mountToday(fetchSpy)
    const state = useMyDayPrototype()
    try {
      expect(wrapper.get('[data-counter-overdue]').text()).toContain(String(state.overdueTasksCount.value))
      expect(wrapper.get('[data-counter-tasks]').text()).toContain(String(state.activeTodayTasksCount.value))
      expect(wrapper.get('[data-counter-meetings]').text()).toContain(String(state.meetingsCount.value))
      expect(wrapper.get('[data-counter-inbox]').text()).toContain(String(state.unreadInboxCount.value))
      expect(wrapper.get('[data-counter-approvals]').text()).toContain(String(state.pendingApprovalsCount.value))

      const initialPending = state.pendingApprovalsCount.value
      const initialUnread = state.unreadInboxCount.value

      // Mark inbox item linked to approval as read — pending approvals MUST stay unchanged.
      await wrapper.get('[data-mark-read="inbox-approval-discount"]').trigger('click')
      await nextTick()
      expect(state.unreadInboxCount.value).toBe(initialUnread - 1)
      expect(state.pendingApprovalsCount.value).toBe(initialPending)
      expect(wrapper.get('[data-counter-inbox]').text()).toContain(String(initialUnread - 1))
      expect(wrapper.get('[data-counter-approvals]').text()).toContain(String(initialPending))

      // Local approval decision updates Today counter immediately without network calls.
      const res = state.approveItem('apr-discount-402', 'Подтверждено в тесте')
      expect(res.ok).toBe(true)
      await nextTick()
      expect(state.pendingApprovalsCount.value).toBe(initialPending - 1)
      expect(wrapper.get('[data-counter-approvals]').text()).toContain(String(initialPending - 1))
      expect(fetchSpy).toHaveBeenCalledTimes(0)
    } finally {
      wrapper.unmount()
    }
  })

  it('enforces stale version, decided-by-other, and return-reason guards in shared mock store', () => {
    const state = useMyDayPrototype()

    const staleApprove = state.approveItem('apr-policy-stale')
    expect(staleApprove.ok).toBe(false)
    expect(staleApprove.reason).toContain('устаревшая версия')

    const otherApprove = state.approveItem('apr-other-decided')
    expect(otherApprove.ok).toBe(false)
    expect(otherApprove.reason).toContain('другой согласующий')

    const emptyReturn = state.returnItem('apr-discount-402', '   ')
    expect(emptyReturn.ok).toBe(false)
    expect(emptyReturn.reason).toContain('причину возврата')

    const validReturn = state.returnItem('apr-discount-402', 'Нужно уточнить маржу')
    expect(validReturn.ok).toBe(true)
    expect(state.pendingApprovalsCount.value).toBe(2)
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('distinguishes empty day, meeting overlap, and calendar failure scenarios', async () => {
    const { wrapper } = await mountToday(fetchSpy)
    try {
      // Empty day
      await wrapper.get('[data-scenario-btn="empty"]').trigger('click')
      await nextTick()
      expect(wrapper.find('[data-empty-day]').exists()).toBe(true)
      expect(wrapper.find('[data-calendar-error]').exists()).toBe(false)
      expect(wrapper.get('[data-no-meetings]').exists()).toBe(true)

      // Overlap
      await wrapper.get('[data-scenario-btn="overlap"]').trigger('click')
      await nextTick()
      expect(wrapper.find('[data-empty-day]').exists()).toBe(false)
      expect(wrapper.find('[data-overlap-alert]').exists()).toBe(true)
      expect(wrapper.find('[data-overlap-badge]').exists()).toBe(true)

      // Calendar unavailable (failure != empty)
      await wrapper.get('[data-scenario-btn="calendar_unavailable"]').trigger('click')
      await nextTick()
      expect(wrapper.find('[data-calendar-error]').exists()).toBe(true)
      expect(wrapper.find('[data-calendar-error]').attributes('role')).toBe('alert')
      expect(wrapper.find('[data-empty-day]').exists()).toBe(false)
      expect(wrapper.find('[data-overdue-section]').exists()).toBe(true)
      expect(wrapper.get('[data-counter-meetings]').text()).toContain('—')
      expect(fetchSpy).toHaveBeenCalledTimes(0)
    } finally {
      wrapper.unmount()
    }
  })

  it('navigates cleanly to /my-day/inbox and /my-day/approvals without network calls', async () => {
    const { wrapper, router } = await mountToday(fetchSpy)
    try {
      expect(wrapper.get('[data-link-inbox]').attributes('href')).toBe('/my-day/inbox')
      expect(wrapper.get('[data-link-approvals]').attributes('href')).toBe('/my-day/approvals')

      await wrapper.get('[data-counter-inbox]').trigger('click')
      await flushPromises()
      expect(router.currentRoute.value.path).toBe('/my-day/inbox')

      await router.push('/my-day/today')
      await flushPromises()
      await wrapper.get('[data-counter-approvals]').trigger('click')
      await flushPromises()
      expect(router.currentRoute.value.path).toBe('/my-day/approvals')
      expect(fetchSpy).toHaveBeenCalledTimes(0)
    } finally {
      wrapper.unmount()
    }
  })

  it('restores anchor time when closing the task preview modal', async () => {
    const { wrapper } = await mountToday(fetchSpy)
    try {
      await wrapper.get('[data-open-task="task-overdue-contract"]').trigger('click')
      await nextTick()
      const closeBtn = document.querySelector<HTMLButtonElement>('[data-close-task-preview]')
      expect(closeBtn).not.toBeNull()
      closeBtn!.click()
      await nextTick()
      await nextTick()
      expect(wrapper.get('[data-return-notice]').text()).toContain('09:00')
      expect(fetchSpy).toHaveBeenCalledTimes(0)
    } finally {
      wrapper.unmount()
    }
  })
})
