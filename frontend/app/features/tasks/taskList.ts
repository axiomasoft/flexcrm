import type { Task } from '~/core/contracts/workspace'

export const statuses: Record<string, string> = {
  open: 'Новая',
  in_progress: 'В работе',
  waiting: 'Пауза',
  review: 'На проверке',
  done: 'Завершена',
  cancelled: 'Отменена',
}
export const closed = (t: Task) => ['done', 'cancelled'].includes(t.status)
export const overdue = (t: Task, now = Date.now()) =>
  !!t.due_at && !closed(t) && Date.parse(t.due_at) < now
export function taskActions(t: Task, actor: string, can: (key: string) => boolean) {
  const owner = t.assignee_id === actor
  const editor = owner || t.author_id === actor || can('tasks.task.transition')
  const actions: { id: string; title: string }[] = []
  if (!editor) return actions
  if (can('tasks.task.edit')) {
    if (t.status === 'open') actions.push({ id: 'start', title: 'Начать работу' })
    if (t.status === 'waiting') actions.push({ id: 'resume', title: 'Продолжить' })
    if (t.status === 'in_progress') actions.push({ id: 'pause', title: 'Отложить' })
  }
  if (t.status === 'in_progress' && owner) {
    if (t.requires_acceptance && can('tasks.task.submit'))
      actions.unshift({ id: 'submit', title: 'На проверку' })
    if (!t.requires_acceptance && can('tasks.task.complete'))
      actions.unshift({ id: 'complete', title: 'Завершить' })
  }
  if (t.status === 'review' && can('tasks.task.accept'))
    actions.push({ id: 'accept', title: 'Принять' }, { id: 'reject', title: 'На доработку' })
  return actions
}

export const statusTone = (status: string) =>
  status === 'done' ? 'success' : ['waiting', 'review'].includes(status) ? 'warning' : 'info'
