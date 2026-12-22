import { flushPromises, mount } from '@vue/test-utils'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import { NConfigProvider, NMessageProvider } from 'naive-ui'
import { createApp, defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { THEME_INJECTION_KEY } from '@themeply/vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import FxDraftOptions from '~/components/ui/FxDraftOptions.vue'
import FxNamePopover from '~/components/ui/FxNamePopover.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import WorkspacePanelHost from '~/components/layout/WorkspacePanelHost.vue'
import { workspaceExtensions, type WorkspaceExtensions } from '~/core/contracts/extensions'
import { ApiError } from '~/core/contracts/problem.contracts'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'

function provideTheme() {
  const preference = ref('light')
  return {
    [THEME_INJECTION_KEY]: { preference, set: (value: string) => { preference.value = value } },
  }
}

async function setupRouterAndPinia(initialPath = '/work/tasks?project=filter&role=self&q=test') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/:pathMatch(.*)*', component: { render: () => h('div') } },
    ],
  })
  const pinia = createPinia()
  createApp({}).use(router).use(pinia)
  setActivePinia(pinia)
  await router.push(initialPath)
  const session = useSessionStore(pinia)
  session.$patch({
    activeAccountId: 'acc-1',
    activeCompanyId: 'comp-1',
    activeRoleId: 'role-1',
    identity: { id: 'user-1', name: 'Тест' },
  } as Partial<typeof session.$state>)
  return { router, pinia, session, panels: usePanelStackStore(pinia) }
}

function getBodyEl(selector: string) {
  const node = document.body.querySelector<HTMLElement>(selector)
  if (!node) throw new Error(`Missing element: ${selector}`)
  return node
}

describe('UI-05: FxNamePopover interaction & error safety', () => {
  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('opens without a dimming mask, preserves input on error, links aria-invalid/describedby, and closes on Esc returning focus', async () => {
    const show = ref(true)
    const error = ref('')
    const submitted: string[] = []
    const wrapper = mount(defineComponent({
      setup() {
        return () => h(NConfigProvider, null, {
          default: () => h(FxNamePopover, {
            show: show.value,
            label: 'Переименовать',
            inputId: 'rename-item-1',
            initial: 'Договор.pdf',
            submitLabel: 'Сохранить',
            busy: false,
            error: error.value,
            onSubmit: (value: string) => submitted.push(value),
            onClose: () => { show.value = false },
          }, () => h('button', { type: 'button', id: 'rename-trigger' }, 'Переименовать')),
        })
      },
    }), {
      attachTo: document.body,
      global: { plugins: [vaporInteropPlugin], provide: provideTheme() },
    })

    try {
      await nextTick()
      expect(document.body.querySelector('.n-modal-mask')).toBeNull()

      const input = getBodyEl('.name-form input') as HTMLInputElement
      expect(input.value).toBe('Договор.pdf')
      input.value = 'Договор 2026.pdf'
      input.dispatchEvent(new Event('input', { bubbles: true }))
      await nextTick()

      error.value = 'Имя уже занято'
      await nextTick()

      const alert = getBodyEl('.name-error[role="alert"]')
      expect(alert.textContent).toBe('Имя уже занято')
      expect(input.value).toBe('Договор 2026.pdf')
      expect(input.getAttribute('aria-invalid')).toBe('true')
      expect(input.getAttribute('aria-describedby')).toBe(alert.id)

      getBodyEl('.name-form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
      await nextTick()
      expect(submitted).toEqual(['Договор 2026.pdf'])

      input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }))
      await nextTick()
      expect(show.value).toBe(false)
      expect(document.activeElement?.id).toBe('rename-trigger')
    } finally {
      wrapper.unmount()
    }
  })

  it('updates draft when switching objects cleanly and preserves dirty input on background refresh of same object', async () => {
    const initial = ref('Файл А')
    const inputId = ref('rename-a')
    const wrapper = mount(defineComponent({
      setup() {
        return () => h(NConfigProvider, null, {
          default: () => h(FxNamePopover, {
            show: true,
            label: 'Переименовать',
            inputId: inputId.value,
            initial: initial.value,
            busy: false,
          }, () => h('button', { type: 'button' }, 'Изменить')),
        })
      },
    }), {
      attachTo: document.body,
      global: { plugins: [vaporInteropPlugin], provide: provideTheme() },
    })

    try {
      await nextTick()
      const input = getBodyEl('.name-form input') as HTMLInputElement
      expect(input.value).toBe('Файл А')

      // Untouched popover updates cleanly when initial changes
      initial.value = 'Файл Б'
      await nextTick()
      expect(input.value).toBe('Файл Б')

      // Dirty input survives background rename update for the same object
      input.value = 'Мой новый вариант'
      input.dispatchEvent(new Event('input', { bubbles: true }))
      await nextTick()
      initial.value = 'Файл Б (обновлён коллегой)'
      await nextTick()
      expect(input.value).toBe('Мой новый вариант')

      // Switching object identity resets draft to new object's initial value
      inputId.value = 'rename-c'
      initial.value = 'Файл В'
      await nextTick()
      expect(input.value).toBe('Файл В')
    } finally {
      wrapper.unmount()
    }
  })
})

describe('UI-05: FxSheet structure, modes, dirty state & mobile viewport', () => {
  afterEach(() => {
    document.body.innerHTML = ''
    vi.restoreAllMocks()
  })

  it('separates view/edit/dirty states, renders pinned header/footer slots, and syncs visualViewport height', async () => {
    let resizeHandler: (() => void) | undefined
    const mockViewport = {
      height: 844,
      addEventListener: vi.fn((event: string, cb: () => void) => {
        if (event === 'resize') resizeHandler = cb
      }),
      removeEventListener: vi.fn(),
    }
    vi.stubGlobal('visualViewport', mockViewport)

    const mode = ref<'view' | 'edit'>('view')
    const dirty = ref(false)
    const wrapper = mount(defineComponent({
      setup() {
        return () => h(NConfigProvider, null, {
          default: () => h(FxSheet, {
            show: true,
            title: 'Карточка проекта',
            variant: 'panel',
            mode: mode.value,
            dirty: dirty.value,
            width: 720,
          }, {
            default: () => h('div', { class: 'sheet-content' }, 'Содержимое карточки'),
            footer: () => h('button', { type: 'button', class: 'sheet-save' }, 'Сохранить'),
          }),
        })
      },
    }), {
      attachTo: document.body,
      global: { plugins: [vaporInteropPlugin], provide: provideTheme() },
    })

    try {
      await nextTick()
      const dialog = getBodyEl('.fx-sheet')
      expect(dialog.getAttribute('data-sheet-variant')).toBe('panel')
      expect(dialog.getAttribute('data-sheet-mode')).toBe('view')
      expect(dialog.getAttribute('data-sheet-dirty')).toBeNull()
      expect(dialog.classList.contains('fx-sheet--panel')).toBe(true)
      expect(dialog.textContent).toContain('Просмотр')
      expect(dialog.querySelector('.fx-sheet__footer .sheet-save')).not.toBeNull()
      expect(dialog.style.getPropertyValue('--fx-sheet-vh')).toBe('844px')

      // Simulate switching to edit mode with unsaved changes and opening mobile keyboard
      mode.value = 'edit'
      dirty.value = true
      mockViewport.height = 460
      resizeHandler?.()
      await nextTick()

      expect(dialog.getAttribute('data-sheet-mode')).toBe('edit')
      expect(dialog.getAttribute('data-sheet-dirty')).toBe('true')
      expect(dialog.textContent).toContain('Редактирование')
      expect(dialog.querySelector('.fx-sheet__badge--dirty[role="status"]')?.textContent?.trim()).toBe('Есть несохранённые изменения')
      expect(dialog.style.getPropertyValue('--fx-sheet-vh')).toBe('460px')
    } finally {
      wrapper.unmount()
      expect(mockViewport.removeEventListener).toHaveBeenCalled()
      vi.unstubAllGlobals()
    }
  })

  it('blocks closing when busy is true', async () => {
    const onClose = vi.fn()
    const wrapper = mount(defineComponent({
      setup() {
        return () => h(NConfigProvider, null, {
          default: () => h(FxSheet, {
            show: true,
            title: 'Сохранение',
            busy: true,
            onClose,
          }, () => h('p', 'Ждите')),
        })
      },
    }), {
      attachTo: document.body,
      global: { plugins: [vaporInteropPlugin], provide: provideTheme() },
    })

    try {
      await nextTick()
      const dialog = getBodyEl('.fx-sheet')
      expect(dialog.querySelector('.n-card-header__close')).toBeNull()
      window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
      await nextTick()
      expect(onClose).not.toHaveBeenCalled()
    } finally {
      wrapper.unmount()
    }
  })
})

describe('UI-05: FxDraftOptions states', () => {
  it('exposes idle, shared, dirty, conflict, and failed states cleanly and preserves actions', async () => {
    const wrapper = mount(FxDraftOptions, {
      props: { shared: false, conflict: false, failed: false, dirty: false },
      global: { plugins: [vaporInteropPlugin] },
    })
    expect(wrapper.attributes('data-draft-state')).toBe('idle')
    expect(wrapper.text()).toContain('Хранить черновик на устройстве до 24 ч и синхронизировать вкладки')

    await wrapper.setProps({ dirty: true })
    expect(wrapper.attributes('data-draft-state')).toBe('dirty')
    expect(wrapper.find('[role="status"]').text()).toContain('Есть несохранённые изменения')

    await wrapper.setProps({ shared: true, dirty: false })
    expect(wrapper.attributes('data-draft-state')).toBe('shared')

    await wrapper.setProps({ conflict: true })
    expect(wrapper.attributes('data-draft-state')).toBe('conflict')
    expect(wrapper.find('[role="alert"]').text()).toContain('Черновик изменён в другой вкладке.')
    const buttons = wrapper.findAll('button')
    expect(buttons).toHaveLength(2)
    await buttons[0]!.trigger('click')
    await buttons[1]!.trigger('click')
    expect(wrapper.emitted('reconcile')).toEqual([[false], [true]])

    await wrapper.setProps({ failed: true })
    expect(wrapper.attributes('data-draft-state')).toBe('failed')
    expect(wrapper.find('[role="alert"]').text()).toContain('Не удалось сохранить черновик.')
  })
})

describe('UI-05: Panel stack context, scroll/focus restoration & direct links', () => {
  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('closes project -> task -> document one layer at a time, keeps filter, and restores trigger focus + scroll position', async () => {
    const { router, panels } = await setupRouterAndPinia('/work/tasks?project=filter&role=self&q=report')

    const workspace = document.createElement('div')
    workspace.className = 'fx-shell__workspace'
    const list = document.createElement('div')
    list.setAttribute('data-workspace-list', '')
    list.tabIndex = -1
    const trigger = document.createElement('button')
    trigger.setAttribute('data-panel-trigger', 'project:p1')
    list.appendChild(trigger)
    workspace.appendChild(list)
    document.body.appendChild(workspace)

    workspace.scrollTop = 420
    workspace.scrollLeft = 12
    trigger.focus()

    await panels.open({ kind: 'project', id: 'p1' }, trigger)
    await panels.open({ kind: 'task', id: 't1' })
    await panels.open({ kind: 'document', id: 'd1' })

    expect(router.currentRoute.value.query).toEqual({
      project: 'filter',
      role: 'self',
      q: 'report',
      panels: 'project:p1,task:t1,document:d1',
    })

    // Simulate list scroll drifting while panels are open
    workspace.scrollTop = 0
    workspace.scrollLeft = 0

    // Dirty guard blocks close on document layer
    const block = vi.fn(() => false)
    const release = panels.beforeClose({ kind: 'document', id: 'd1' }, block)
    await panels.requestClose()
    expect(block).toHaveBeenCalledTimes(1)
    expect(panels.stack).toHaveLength(3)

    // Allow closing one layer at a time
    release()
    await panels.requestClose()
    expect(panels.stack).toEqual([
      { kind: 'project', id: 'p1' },
      { kind: 'task', id: 't1' },
    ])
    await panels.requestClose()
    expect(panels.stack).toEqual([{ kind: 'project', id: 'p1' }])
    await panels.requestClose()
    expect(panels.stack).toEqual([])
    expect(router.currentRoute.value.query).toEqual({
      project: 'filter',
      role: 'self',
      q: 'report',
    })

    panels.restoreFocus({ kind: 'project', id: 'p1' }, 0)
    expect(document.activeElement).toBe(trigger)
    expect(workspace.scrollTop).toBe(420)
    expect(workspace.scrollLeft).toBe(12)
  })

  it('handles browser Back on a deep link one layer at a time, including a cancelled close', async () => {
    const url = '/work/tasks?q=report&project=filter&panels=project:p1,task:t1,document:d1#row'
    const { router, panels } = await setupRouterAndPinia('/work/calendar')
    await router.push(url)
    const taskGuard = vi.fn(() => true)
    panels.beforeClose({ kind: 'task', id: 't1' }, taskGuard)
    const allowClose = panels.beforeClose({ kind: 'document', id: 'd1' }, () => false)
    router.back()
    await flushPromises()
    expect(router.currentRoute.value.fullPath).toBe(url)
    expect(panels.stack).toHaveLength(3)
    expect(taskGuard).not.toHaveBeenCalled()
    allowClose()

    for (const remaining of ['project:p1,task:t1', 'project:p1', undefined]) {
      router.back()
      await flushPromises()
      expect(router.currentRoute.value.query).toEqual({
        q: 'report', project: 'filter', ...(remaining ? { panels: remaining } : {}),
      })
      expect(router.currentRoute.value.hash).toBe('#row')
      expect(taskGuard).toHaveBeenCalledTimes(remaining?.includes('task') ? 0 : 1)
    }
    router.back()
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/work/calendar')
    router.forward()
    await flushPromises()
    expect(panels.stack).toEqual([])
    router.forward()
    await flushPromises()
    expect(panels.stack).toEqual([{ kind: 'project', id: 'p1' }])
  })

  it('unwinds a direct link layer by layer without losing filters or parent panels', async () => {
    const { router, panels } = await setupRouterAndPinia('/work/tasks?project=filter&panels=project:p1,task:t1,document:d1')
    expect(panels.stack).toEqual([
      { kind: 'project', id: 'p1' },
      { kind: 'task', id: 't1' },
      { kind: 'document', id: 'd1' },
    ])

    await panels.requestClose()
    expect(router.currentRoute.value.query).toEqual({
      project: 'filter',
      panels: 'project:p1,task:t1',
    })
    await panels.requestClose()
    expect(router.currentRoute.value.query).toEqual({
      project: 'filter',
      panels: 'project:p1',
    })
    await panels.requestClose()
    expect(router.currentRoute.value.query).toEqual({
      project: 'filter',
    })
  })
})

describe('UI-05: WorkspacePanelHost access control & unregistered deal panel', () => {
  beforeEach(() => {
    document.body.innerHTML = ''
  })

  function mountHost(
    router: Awaited<ReturnType<typeof setupRouterAndPinia>>['router'],
    pinia: Awaited<ReturnType<typeof setupRouterAndPinia>>['pinia'],
    panelsRegistry: WorkspaceExtensions['panels'],
  ) {
    const queryClient = new QueryClient({
      defaultOptions: { queries: { retry: false } },
    })
    const extensions: WorkspaceExtensions = {
      locateDrive: async () => '',
      DrivePicker: defineComponent({ render: () => null }),
      taskExtensions: [],
      EmbeddedRail: defineComponent({ render: () => null }),
      Conversation: defineComponent({ render: () => null }),
      discussions: { messageActions: [] },
      panels: panelsRegistry,
    }
    const wrapper = mount(defineComponent({
      setup() {
        return () => h(NConfigProvider, null, {
          default: () => h(NMessageProvider, null, {
            default: () => h(WorkspacePanelHost),
          }),
        })
      },
    }), {
      attachTo: document.body,
      global: {
        plugins: [router, pinia, [VueQueryPlugin, { queryClient }], vaporInteropPlugin],
        provide: {
          ...provideTheme(),
          [workspaceExtensions as symbol]: extensions,
        },
      },
    })
    return { wrapper, queryClient }
  }

  it('does not open an empty panel for unregistered deal kind and trims URL suffix cleanly', async () => {
    const { router, pinia, panels } = await setupRouterAndPinia('/work/tasks?project=filter&panels=deal:42')
    const { wrapper } = mountHost(router, pinia, {})
    try {
      await flushPromises()
      expect(document.body.querySelector('[data-workspace-panel]')).toBeNull()
      expect(panels.stack).toEqual([])
      expect(router.currentRoute.value.query).toEqual({ project: 'filter' })
      expect(document.body.textContent).toContain('Карточка этого типа пока не подключена')
    } finally {
      wrapper.unmount()
    }
  })

  it('does not open an empty panel for forbidden object and preserves valid parent layer', async () => {
    const { router, pinia, panels } = await setupRouterAndPinia('/work/tasks?project=filter&task=t1&panels=document:secret')
    const taskView = defineComponent({
      props: { id: { type: String, required: true }, show: { type: Boolean, required: true } },
      setup: (props) => () => h('div', { class: 'mock-task-panel' }, `Task ${props.id}`),
    })
    const docView = defineComponent({
      props: { id: { type: String, required: true }, show: { type: Boolean, required: true } },
      setup: (props) => () => h('div', { class: 'mock-doc-panel' }, `Doc ${props.id}`),
    })
    const { wrapper } = mountHost(router, pinia, {
      task: {
        view: taskView,
        access: {
          key: (id) => ['task', id],
          read: async (id) => ({ id }),
          allows: (id, data) => !!(data && (data as { id: string }).id === id),
        },
      },
      document: {
        view: docView,
        access: {
          key: (id) => ['doc', id],
          read: async () => { throw new ApiError({ type: 'about:blank', title: 'Forbidden', status: 403 }) },
          allows: () => false,
        },
      },
    })
    try {
      await flushPromises()
      expect(document.body.querySelector('.mock-task-panel')?.textContent).toBe('Task t1')
      expect(document.body.querySelector('.mock-doc-panel')).toBeNull()
      expect(panels.stack).toEqual([{ kind: 'task', id: 't1' }])
      expect(router.currentRoute.value.query).toEqual({ project: 'filter', task: 't1' })
      expect(panels.denied.has('document:secret')).toBe(true)
    } finally {
      wrapper.unmount()
    }
  })

  it('does not mark panel as denied on transient 503 failure and renders no empty shell', async () => {
    const { router, pinia, panels } = await setupRouterAndPinia('/work/tasks?project=filter&task=t-flaky')
    const { wrapper } = mountHost(router, pinia, {
      task: {
        view: defineComponent({ render: () => h('div', { class: 'mock-task-panel' }, 'Task') }),
        access: {
          key: (id) => ['task', id],
          read: async () => { throw new ApiError({ type: 'about:blank', title: 'Unavailable', status: 503 }) },
          allows: () => true,
        },
      },
    })
    try {
      await flushPromises()
      expect(document.body.querySelector('.mock-task-panel')).toBeNull()
      expect(panels.stack).toEqual([])
      expect(panels.denied.has('task:t-flaky')).toBe(false)
      expect(router.currentRoute.value.query).toEqual({ project: 'filter' })
      expect(document.body.textContent).toContain('Не удалось загрузить панель. Повторите попытку.')
    } finally {
      wrapper.unmount()
    }
  })

  it('closes an already-mounted panel on revoked access and restores focus to the parent list', async () => {
    const { router, pinia, panels } = await setupRouterAndPinia('/work/tasks?project=filter&task=t-live')
    const list = document.createElement('div')
    list.setAttribute('data-workspace-list', '')
    list.tabIndex = -1
    const trigger = document.createElement('button')
    trigger.setAttribute('data-panel-trigger', 'task:t-live')
    list.appendChild(trigger)
    document.body.appendChild(list)

    const { wrapper, queryClient } = mountHost(router, pinia, {
      task: {
        view: defineComponent({
          props: { id: { type: String, required: true }, show: { type: Boolean, required: true } },
          setup: (props) => () => h('div', { class: 'mock-task-panel' }, `Task ${props.id}`),
        }),
        access: {
          key: (id) => ['task', id],
          read: async (id) => ({ id, allowed: true }),
          allows: (id, data) => !!(data && (data as { id: string; allowed: boolean }).id === id && (data as { allowed: boolean }).allowed),
        },
      },
    })
    try {
      await flushPromises()
      expect(document.body.querySelector('.mock-task-panel')?.textContent).toBe('Task t-live')

      // Simulate background revocation flipping projection to disallowed
      const session = useSessionStore(pinia)
      queryClient.setQueryData([...session.queryScope, 'workspace', 'task', 't-live'], { id: 't-live', allowed: false })
      await flushPromises()

      expect(document.body.querySelector('.mock-task-panel')).toBeNull()
      expect(panels.stack).toEqual([])
      expect(router.currentRoute.value.query).toEqual({ project: 'filter' })
      expect(panels.denied.has('task:t-live')).toBe(true)
      expect(document.activeElement).toBe(trigger)
    } finally {
      wrapper.unmount()
    }
  })
})
