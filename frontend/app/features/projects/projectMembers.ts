import type { CellResult } from '~/core/api/cellTransport'
import { ApiError } from '~/core/contracts/problem.contracts'

export type ProjectDetail = CellResult<'projects.project.get'>['data']
export type ProjectMemberRole = 'project_member' | 'project_moderator' | 'external_guest'
export type ProjectDisplayRole = ProjectMemberRole | 'project_owner'
export type ProjectSpaceKey = 'drive' | 'chat' | 'feed'
export type ProjectSpaceState = 'ready' | 'provisioning' | 'degraded'

export const PROJECT_ROLE_LABELS: Record<ProjectDisplayRole, string> = {
  project_owner: 'Руководитель',
  project_moderator: 'Модератор',
  project_member: 'Участник',
  external_guest: 'Гость',
}

export const PROJECT_ROLE_OPTIONS: readonly {
  value: ProjectMemberRole
  label: string
  hint: string
}[] = [
  {
    value: 'project_member',
    label: 'Участник',
    hint: 'Работает с задачами, файлами, чатом и лентой проекта.',
  },
  {
    value: 'project_moderator',
    label: 'Модератор',
    hint: 'Помогает вести проект, задачи и обсуждения команды.',
  },
  {
    value: 'external_guest',
    label: 'Гость',
    hint: 'Видит только назначенные ему задачи и задачи, за которыми наблюдает.',
  },
]

export const PROJECT_SPACE_LABELS: Record<ProjectSpaceKey, string> = {
  drive: 'Диск',
  chat: 'Общий чат',
  feed: 'Группа',
}

export const PROJECT_SPACE_STATE_META: Record<
  ProjectSpaceState,
  { label: string; type: 'success' | 'info' | 'warning' }
> = {
  ready: { label: 'Готово', type: 'success' },
  provisioning: { label: 'Подключается', type: 'info' },
  degraded: { label: 'Сбой подключения', type: 'warning' },
}

export function isProjectMember(
  project: Pick<ProjectDetail, 'memberRefs'> | null | undefined,
  userId: string | null | undefined,
): boolean {
  if (!project?.memberRefs || !userId) return false
  return project.memberRefs.some((member) => member.userId === userId)
}

export function roleHint(role: ProjectMemberRole): string {
  return PROJECT_ROLE_OPTIONS.find((option) => option.value === role)?.hint ?? ''
}

export function projectFailedSpaces(
  project: Pick<ProjectDetail, 'resources'> | null | undefined,
): ProjectSpaceKey[] {
  if (!project?.resources) return []
  return (['drive', 'chat', 'feed'] as const).filter(
    (key) => project.resources?.[key] === 'degraded',
  )
}

export function canRetryProjectProvisioning(
  project: Pick<ProjectDetail, 'provisioning_state' | 'operation_id' | 'resources'> | null | undefined,
  mutable: boolean,
): boolean {
  if (!mutable || !project?.operation_id) return false
  return project.provisioning_state === 'degraded' || projectFailedSpaces(project).length > 0
}

export function formatProjectSpaceStatus(
  kind: ProjectSpaceKey,
  project: ProjectDetail,
): {
  label: string
  type: 'success' | 'info' | 'warning'
  reason: string
} {
  const state: ProjectSpaceState = project.resources?.[kind] ?? 'provisioning'
  const meta = PROJECT_SPACE_STATE_META[state]
  if (state === 'ready') {
    return { ...meta, reason: '' }
  }
  if (state === 'provisioning') {
    return {
      ...meta,
      reason: 'Подключение выполняется — повтор не требуется.',
    }
  }
  return { ...meta, reason: 'Не удалось подтвердить подключение области.' }
}

export function projectVisibilityConsequence(
  nextVisibility: 'private' | 'internal_company',
): string {
  if (nextVisibility === 'private') {
    return 'Проект станет закрытым: вход только по приглашению. Посторонние сотрудники компании потеряют доступ к просмотру и самостоятельному вступлению.'
  }
  return 'Проект станет открытым для компании: сотрудники смогут видеть проект и вступать самостоятельно.'
}

export interface ProjectMutationErrorView {
  message: string
  clearPending: boolean
  needsRefresh: boolean
}

export function formatProjectMutationError(error: unknown): ProjectMutationErrorView {
  if (error instanceof ApiError) {
    if (error.status === 403) {
      return {
        message: 'Недостаточно прав для этого изменения. Проверьте вашу роль в проекте.',
        clearPending: true,
        needsRefresh: false,
      }
    }
    if (error.status === 404) {
      return {
        message: 'Проект или участник не найден. Обновите данные карточки.',
        clearPending: true,
        needsRefresh: true,
      }
    }
    if (error.status === 409) {
      if (error.errorCode === 'projects.command_busy') {
        return {
          message: 'Сервер ещё обрабатывает команду. Повторите её позже.',
          clearPending: false,
          needsRefresh: false,
        }
      }
      if (error.errorCode === 'projects.membership_changed') {
        return {
          message: 'Состав команды уже изменился. Обновите данные и проверьте список участников.',
          clearPending: true,
          needsRefresh: true,
        }
      }
      if (error.errorCode === 'projects.invalid_owner') {
        return {
          message: 'Руководителя проекта нельзя изменить или исключить через список участников.',
          clearPending: true,
          needsRefresh: true,
        }
      }
      if (error.errorCode === 'projects.operation_mismatch') {
        return {
          message: 'Операция подготовки изменилась или уже завершена. Обновите карточку проекта.',
          clearPending: true,
          needsRefresh: true,
        }
      }
      return {
        message: 'Конфликт версий: проект изменился. Обновите данные перед повторной попыткой.',
        clearPending: true,
        needsRefresh: true,
      }
    }
    if (error.status === 422) {
      const fields = Object.keys(error.fieldErrors)
      const detail = fields.length ? ` Поля: ${fields.join(', ')}.` : ''
      return {
        message: `Сервер не принял изменение. Проверьте выбранную роль и параметры.${detail}`,
        clearPending: true,
        needsRefresh: false,
      }
    }
    if (error.status === 503 && error.errorCode === 'projects.fence_pending') {
      return {
        message: 'Изменение доступа ещё подтверждается. Повторите исходную команду позже — дубликат не создастся.',
        clearPending: false,
        needsRefresh: true,
      }
    }
  }
  return {
    message: 'Ответ от сервера не получен. Изменение ещё не подтверждено — повторите исходную команду, чтобы избежать дубликата.',
    clearPending: false,
    needsRefresh: false,
  }
}
