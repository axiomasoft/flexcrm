import { createApp } from 'vue'
import { createPinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import { describe, expect, it, vi } from 'vitest'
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
})
