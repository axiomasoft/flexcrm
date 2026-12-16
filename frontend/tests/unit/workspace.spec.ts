import { describe, it, expect } from 'vitest'
import type { SidebarEntry } from '~/core/contracts/shell.contracts'
import type { Task } from '~/core/contracts/workspace'
import { findActiveNavMatch } from '~/core/navigation/navTree'
import { taskActions, overdue } from '~/features/tasks/taskList'

describe('workspace navigation', () => {
  const tree: SidebarEntry[] = [
    {
      id: 'team',
      type: 'group',
      title: 'Совместная работа',
      children: [
        {
          id: 'messenger',
          title: 'Мессенджер',
          type: 'item',
          pinned: true,
          route: '/messenger/chats',
          workspace_rail: {
            mode: 'embedded_vertical_tabs',
            tabs: [
              {
                id: 'all',
                title: 'Все',
                icon: 'messages',
                route: '/messenger/chats',
              },
              {
                id: 'tasks',
                title: 'Задачи',
                icon: 'tasks',
                route: '/messenger/tasks',
              },
            ],
          },
        },
        { id: 'feed', title: 'Лента', type: 'item', route: '/feed/all' },
        { id: 'drive', title: 'Диск', type: 'item', pinned: true, route: '/drive/files' },
      ],
    },
  ]
  it('keeps task discussions inside messenger without duplicating rail tabs', () => {
    const match = findActiveNavMatch(tree, '/messenger/tasks?chat=abc')
    expect(match?.railTab?.id).toBe('tasks')
    expect(match?.topItem?.id).toBe('messenger')
    expect(match?.shortcuts?.map((x) => x.id)).toEqual(['messenger', 'drive'])
  })
  it('keeps non-pinned sections accessible from the sidebar', () => {
    expect(findActiveNavMatch(tree, '/feed/all')?.section.id).toBe('feed')
  })
})
describe('task lifecycle', () => {
  const task: Task = {
    id: '1',
    author_id: 'a',
    assignee_id: 'b',
    requires_acceptance: true,
    project_id: null,
    status: 'in_progress',
    priority: 2,
    version: 1,
    due_at: '2026-01-03T10:00:00Z',
    description: null,
    title: 'Задача',
    created_at: '2026-01-01T10:00:00Z',
    updated_at: null,
  }
  const actions = (t: Task, actor: string, ...permissions: string[]) =>
    taskActions(t, actor, (key) => permissions.includes(key)).map((a) => a.id)
  it('only lets the assigned user send a review task for approval', () => {
    expect(actions(task, 'a', 'tasks.task.submit')).toEqual([])
    expect(actions(task, 'b', 'tasks.task.complete')).toEqual([])
    expect(actions(task, 'b', 'tasks.task.submit')).toEqual(['submit'])
    expect(actions({ ...task, requires_acceptance: false }, 'b', 'tasks.task.complete')).toEqual([
      'complete',
    ])
  })
  it('restricts review actions and does not offer actions after completion', () => {
    expect(actions({ ...task, status: 'review' }, 'a', 'tasks.task.accept')).toEqual([
      'accept',
      'reject',
    ])
    expect(actions({ ...task, status: 'review' }, 'b', 'tasks.task.edit')).toEqual([])
    expect(
      actions({ ...task, status: 'done' }, 'b', 'tasks.task.edit', 'tasks.task.complete'),
    ).toEqual([])
  })
  it('marks only unfinished tasks past their deadline as overdue', () => {
    const date = Date.parse(task.due_at!)
    expect(overdue(task, date)).toBe(false)
    expect(overdue(task, date + 1)).toBe(true)
    for (const status of ['done', 'cancelled'])
      expect(overdue({ ...task, status }, date + 1)).toBe(false)
    expect(overdue({ ...task, due_at: null }, date + 1)).toBe(false)
  })
})
