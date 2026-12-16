import { describe, it, expect } from 'vitest'
import type { Task } from '~/core/contracts/workspace'
import { taskActions, overdue } from './taskList'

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
