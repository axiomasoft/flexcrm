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

export type TaskErrorInfo = {
  status: number | null
  code: string | null
  retryable: boolean
  refreshRecommended: boolean
  message: string
}

export function describeTaskError(
  error: unknown,
  fallback = 'Не удалось выполнить действие. Попробуйте ещё раз.',
): TaskErrorInfo {
  const raw = (error && typeof error === 'object' ? error : {}) as {
    status?: unknown
    errorCode?: unknown
    error_code?: unknown
    detail?: unknown
    title?: unknown
    message?: unknown
    fieldErrors?: Record<string, readonly string[] | undefined>
  }
  const status = typeof raw.status === 'number' && Number.isFinite(raw.status) ? raw.status : null
  const code =
    typeof raw.errorCode === 'string' && raw.errorCode
      ? raw.errorCode
      : typeof raw.error_code === 'string' && raw.error_code
        ? raw.error_code
        : null
  const firstFieldError = raw.fieldErrors
    ? Object.values(raw.fieldErrors).flat().find((item) => typeof item === 'string' && item.trim())
    : undefined
  const rawDetail =
    typeof raw.detail === 'string' && raw.detail.trim()
      ? raw.detail.trim()
      : typeof raw.message === 'string' && raw.message.trim()
        ? raw.message.trim()
        : ''
  const genericTitles = new Set(['ошибка', 'ошибка запроса', 'error', 'forbidden', 'not found', 'conflict', 'bad request', 'unprocessable entity'])
  const detailCandidate = genericTitles.has(rawDetail.toLowerCase()) ? '' : rawDetail
  const localizedDetail = /[а-яёА-ЯЁ]/.test(detailCandidate) ? detailCandidate : ''

  if (status === 401) {
    return {
      status,
      code,
      retryable: false,
      refreshRecommended: true,
      message: localizedDetail || 'Сессия истекла. Обновите страницу или войдите заново.',
    }
  }
  if (status === 403) {
    return {
      status,
      code,
      retryable: false,
      refreshRecommended: true,
      message: localizedDetail || 'Недостаточно прав для выполнения действия.',
    }
  }
  if (status === 404) {
    return {
      status,
      code,
      retryable: false,
      refreshRecommended: true,
      message: localizedDetail || 'Задача не найдена или доступ к ней отозван.',
    }
  }
  if (status === 409) {
    if (code === 'command_in_progress') {
      return {
        status,
        code,
        retryable: true,
        refreshRecommended: false,
        message: 'Команда ещё выполняется. Повторите попытку, чтобы проверить результат.',
      }
    }
    return {
      status,
      code,
      retryable: false,
      refreshRecommended: true,
      message:
        localizedDetail || 'Задача изменилась в другом окне. Обновите карточку, сохранив свой ввод.',
    }
  }
  if (status === 400 || status === 422) {
    return {
      status,
      code,
      retryable: false,
      refreshRecommended: false,
      message:
        firstFieldError || localizedDetail || detailCandidate || 'Проверьте заполненные поля и повторите попытку.',
    }
  }
  if (status === null || status === 408 || status === 429 || status >= 500) {
    return {
      status,
      code,
      retryable: true,
      refreshRecommended: false,
      message:
        localizedDetail && status !== null
          ? localizedDetail
          : 'Не удалось связаться с сервером. Введённые данные сохранены — повторите попытку.',
    }
  }
  return {
    status,
    code,
    retryable: false,
    refreshRecommended: false,
    message: localizedDetail || detailCandidate || fallback,
  }
}
