import { createApp, effectScope } from 'vue'
import { createPinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import * as v from 'valibot'
import { describe, expect, it, vi } from 'vitest'
import { useDraft } from '~/composables/useDraft'
import { readPanels } from '~/core/contracts/panel'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'

async function setup() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: ['/', '/work/tasks', '/work/projects', '/messenger/tasks'].map((path) => ({
      path,
      component: {},
    })),
  })
  const pinia = createPinia()
  createApp({}).use(router).use(pinia)
  await router.push('/work/tasks?project=filter&role=self')
  return { router, panels: usePanelStackStore(pinia), session: useSessionStore(pinia) }
}

describe('workspace panel stack', () => {
  const task = { kind: 'task', id: '1' } as const
  const project = { kind: 'project', id: '2' } as const
  const document = { kind: 'document', id: '3' } as const

  it('preserves filters and checks only the panels being closed, from top to bottom', async () => {
    const { router, panels } = await setup()
    await panels.open(task)
    await panels.open(project)
    await panels.open({ ...task, id: '3' })
    expect(router.currentRoute.value.query).toEqual({
      project: 'filter',
      role: 'self',
      task: '1',
      panels: 'project:2,task:3',
    })
    const guard = vi.fn(() => false)
    const unregister = panels.beforeClose(project, guard)
    await panels.requestClose()
    expect(guard).not.toHaveBeenCalled()
    await panels.requestClose()
    expect(panels.stack).toEqual([task, project])
    await router.push('/work/projects')
    expect(guard).toHaveBeenCalledTimes(2)
    expect(panels.stack).toEqual([task, project])
    unregister()
    await panels.resetForce()
    expect(router.currentRoute.value.query).toEqual({ project: 'filter', role: 'self' })
  })

  it('drops old panels and callbacks immediately on context change', async () => {
    const { panels, router, session } = await setup()
    await panels.open(task)
    const guard = vi.fn(() => false)
    panels.beforeClose(task, guard)
    session.invalidateContext()
    expect(panels.stack).toEqual([])
    await panels.resetForce()
    expect(guard).not.toHaveBeenCalled()
    expect(router.currentRoute.value.query.task).toBeUndefined()
    await router.push('/messenger/tasks?panels=task:1,project:2')
    expect(panels.stack).toEqual([task, project])
  })

  it('keeps project links distinct from filters and limits untrusted URL input', () => {
    const query = { project: '2', panels: 'task:1,project:2,task:3' }
    expect(readPanels({ path: '/work/projects', query })).toEqual([project, task])
    expect(readPanels({ path: '/work/tasks', query: { project: '2' } })).toEqual([])
    expect(readPanels({ path: '/', query: { panels: 'unknown:id,task:1' } })).toEqual([])
    expect(
      readPanels({ path: '/', query: { panels: 'task:1,task:2,task:3,task:4,task:5' } }),
    ).toHaveLength(4)
  })

  it('accepts a document only as the last layer under a task', async () => {
    const { router, panels } = await setup()
    await panels.open(document)
    expect(panels.stack).toEqual([])
    await panels.open(project)
    await panels.open(task)
    await panels.open(document)
    expect(panels.stack).toEqual([project, task, document])
    expect(router.currentRoute.value.query.panels).toBe('project:2,task:1,document:3')
    await panels.open({ ...task, id: '4' })
    expect(panels.stack).toEqual([project, task, document])
    expect(readPanels({ path: '/', query: { panels: 'project:2,document:3,task:1' } })).toEqual([project])
  })

  it('removes a refused suffix immediately, bypasses its guards and keeps the originating filter', async () => {
    const { panels, router } = await setup()
    await panels.open(task)
    await panels.open(document)
    const dirty = vi.fn(() => false)
    panels.beforeClose(document, dirty)
    const rejected = panels.rejectFrom(1)
    expect(panels.stack).toEqual([task])
    await rejected
    expect(dirty).not.toHaveBeenCalled()
    expect(router.currentRoute.value.query).toEqual({ project: 'filter', role: 'self', task: '1' })
  })
})

describe('draft context', () => {
  it('isolates the account, company, role, author and object and clears mounted drafts by epoch', async () => {
    const { session } = await setup()
    for (const name of ['localStorage', 'sessionStorage']) {
      const entries = new Map<string, string>()
      vi.stubGlobal(name, {
        getItem: (key: string) => entries.get(key) ?? null,
        setItem: (key: string, value: string) => entries.set(key, value),
        removeItem: (key: string) => entries.delete(key),
      })
    }
    const source = {
      activeAccountId: 'account-a', activeCompanyId: 'company-a', activeRoleId: 'role-a',
      identity: { id: 'author-a' },
    } as typeof session.$state
    session.$patch(structuredClone(source))
    const scopes: ReturnType<typeof effectScope>[] = []
    function open(id = 'task-a') {
      const scope = effectScope()
      scopes.push(scope)
      return scope.run(() => useDraft(['task', id], v.string(), () => '', (value) => !value))!
    }
    try {
      const a = open()
      a.value.value = 'draft from A'
      a.toggle(true)
      expect(open().value.value).toBe('draft from A')
      expect(open('task-b').value.value).toBe('')
      for (const changes of [
        { activeAccountId: 'account-b' }, { activeCompanyId: 'company-b' },
        { activeRoleId: 'role-b' }, { identity: { id: 'author-b' } },
      ]) {
        session.$patch(structuredClone({ ...source, ...changes }) as typeof session.$state)
        expect(a.value.value).toBe('')
        expect(open().value.value).toBe('')
      }
      session.$patch(structuredClone(source))
      const restored = open()
      expect(restored.value.value).toBe('draft from A')
      session.invalidateContext()
      expect(restored.value.value).toBe('')
      restored.value.value = 'stale write'
      expect(open().value.value).toBe('draft from A')
    } finally {
      for (const scope of scopes) scope.stop()
      vi.unstubAllGlobals()
    }
  })
})
