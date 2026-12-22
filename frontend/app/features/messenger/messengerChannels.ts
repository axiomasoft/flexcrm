import { DiscussionHttpError, type DiscussionMember } from './chatomClient'

export type CreateChannelType = 'direct' | 'group_dm' | 'team_public' | 'team_private' | 'announcement'
export type MemberRole = DiscussionMember['role']
export type MutableMemberRole = 'participant' | 'moderator'

export interface ChannelTypeOption {
  id: CreateChannelType
  label: string
  publishing: string
  history: string
  hint: string
}

export interface ChannelAccessSummary {
  label: string
  publishing: string
  history: string
}

export const MEMBER_ROLE_LABELS: Readonly<Record<MemberRole, string>> = {
  owner: 'Владелец',
  moderator: 'Модератор',
  participant: 'Участник',
  guest: 'Гость',
}

export const CHANNEL_TYPE_OPTIONS: readonly ChannelTypeOption[] = [
  {
    id: 'direct',
    label: 'Личный диалог',
    publishing: 'Оба собеседника',
    history: 'Видна обоим участникам',
    hint: 'Если диалог с этим сотрудником уже существует, он откроется без создания копии.',
  },
  {
    id: 'group_dm',
    label: 'Групповой чат',
    publishing: 'Все участники',
    history: 'Настраивается при добавлении новых участников',
    hint: 'Закрытая беседа для рабочей группы.',
  },
  {
    id: 'team_public',
    label: 'Открытый чат',
    publishing: 'Все участники',
    history: 'Доступна участникам; для новых можно скрыть прошлые сообщения',
    hint: 'Чат, доступный для сотрудников компании.',
  },
  {
    id: 'team_private',
    label: 'Закрытый чат',
    publishing: 'Только приглашённые участники',
    history: 'По умолчанию скрыта до момента добавления',
    hint: 'Состав контролируют владелец и модераторы.',
  },
  {
    id: 'announcement',
    label: 'Канал объявлений',
    publishing: 'Публиковать могут владелец и модератор канала',
    history: 'Настраивается при добавлении участников',
    hint: 'Участники читают публикации и могут оставлять реакции.',
  },
]

const SUBJECT_ACCESS_SUMMARIES: Readonly<Record<string, ChannelAccessSummary>> = {
  company: {
    label: 'Общий чат компании',
    publishing: 'Сотрудники компании',
    history: 'Доступна текущим участникам компании',
  },
  project: {
    label: 'Обсуждение проекта',
    publishing: 'Участники проекта',
    history: 'Управляется доступом к проекту',
  },
  task: {
    label: 'Обсуждение задачи',
    publishing: 'Участники задачи',
    history: 'Управляется доступом к задаче',
  },
}

export function getChannelAccessSummary(kind: string | null | undefined): ChannelAccessSummary {
  if (kind) {
    const channel = CHANNEL_TYPE_OPTIONS.find((option) => option.id === kind)
    if (channel) {
      return {
        label: channel.label,
        publishing: channel.publishing,
        history: channel.history,
      }
    }
    const subject = SUBJECT_ACCESS_SUMMARIES[kind]
    if (subject) return subject
  }
  return {
    label: 'Чат',
    publishing: 'Согласно правам канала',
    history: 'Согласно политике доступа канала',
  }
}

export type ChannelMutationAction = 'create' | 'load_members' | 'change_member' | 'refresh_members'

export interface ChannelErrorInfo {
  status: number | null
  code: string | null
  retryable: boolean
  definitive: boolean
  needsRefresh: boolean
  message: string
}

function extractStatusAndCode(error: unknown): { status: number | null; code: string | null; detail: string } {
  const status = error && typeof error === 'object' && 'status' in error && typeof error.status === 'number' && Number.isFinite(error.status)
    ? error.status
    : null
  const code = error && typeof error === 'object' && 'code' in error && typeof error.code === 'string' && error.code
    ? error.code
    : null
  const rawDetail = error instanceof DiscussionHttpError
    ? (error.detail?.trim() ?? '')
    : (error && typeof error === 'object' && 'detail' in error && typeof error.detail === 'string' && error.detail.trim()
        ? error.detail.trim()
        : (error && typeof error === 'object' && 'message' in error && typeof error.message === 'string' && error.message.trim()
            ? error.message.trim()
            : ''))
  const detail = /[а-яёА-ЯЁ]/.test(rawDetail) ? rawDetail : ''
  return { status, code, detail }
}

export function describeChannelMutationError(error: unknown, action: ChannelMutationAction): ChannelErrorInfo {
  const { status, code, detail } = extractStatusAndCode(error)

  if (status === 401) {
    return {
      status,
      code,
      retryable: false,
      definitive: true,
      needsRefresh: false,
      message: detail || 'Сессия истекла. Введённые данные сохранены — войдите заново.',
    }
  }
  if (status === 403) {
    const fallback = action === 'create'
      ? 'Недостаточно прав для создания чата. Введённые данные сохранены.'
      : action === 'load_members'
        ? 'Недостаточно прав для просмотра списка участников.'
        : action === 'refresh_members'
          ? 'Изменение сохранено, но нет прав для повторной загрузки участников.'
          : 'Недостаточно прав для изменения состава или роли. Введённые данные сохранены.'
    return {
      status,
      code,
      retryable: false,
      definitive: true,
      needsRefresh: false,
      message: detail || fallback,
    }
  }
  if (status === 404) {
    const fallback = action === 'create'
      ? 'Сервис создания чата недоступен. Введённые данные сохранены.'
      : action === 'change_member'
        ? 'Участник или чат не найдены. Обновите список; введённые данные сохранены.'
        : 'Чат не найден или был удалён.'
    return {
      status,
      code,
      retryable: false,
      definitive: true,
      needsRefresh: action === 'change_member',
      message: detail || fallback,
    }
  }
  if (status === 409) {
    if (code === 'command_in_progress') {
      return {
        status,
        code,
        retryable: true,
        definitive: false,
        needsRefresh: false,
        message: 'Операция ещё выполняется. Повторите попытку позже; введённые данные сохранены.',
      }
    }
    const fallback = action === 'create'
      ? 'Конфликт: такой чат уже существует или состояние изменилось. Проверьте список; ввод сохранён.'
      : action === 'change_member'
        ? 'Конфликт: состав или права чата изменились. Обновите список участников; введённые данные сохранены.'
        : 'Конфликт при загрузке списка участников. Повторите обновление.'
    return {
      status,
      code,
      retryable: false,
      definitive: true,
      needsRefresh: action !== 'create',
      message: detail || fallback,
    }
  }
  if (status === 400 || status === 422) {
    const fallback = action === 'create'
      ? 'Проверьте тип, название и выбранных участников. Введённые данные сохранены.'
      : action === 'change_member'
        ? 'Некорректные параметры участника или роли. Проверьте выбор; введённые данные сохранены.'
        : 'Не удалось запросить список участников.'
    return {
      status,
      code,
      retryable: false,
      definitive: true,
      needsRefresh: false,
      message: detail || fallback,
    }
  }
  if (status === null || status === 408 || status === 429 || status >= 500) {
    const fallback = action === 'create'
      ? 'Нет связи с сервером. Введённые данные сохранены — повторите попытку.'
      : action === 'load_members'
        ? 'Нет связи с сервером. Не удалось загрузить участников — повторите попытку.'
        : action === 'refresh_members'
          ? 'Изменение сохранено, но не удалось обновить список участников. Повторите обновление.'
          : 'Нет связи с сервером. Изменение не подтверждено, ввод сохранён — повторите попытку.'
    return {
      status,
      code,
      retryable: true,
      definitive: false,
      needsRefresh: action === 'refresh_members',
      message: detail && status !== null ? detail : fallback,
    }
  }
  return {
    status,
    code,
    retryable: false,
    definitive: false,
    needsRefresh: false,
    message: detail || 'Не удалось выполнить операцию. Введённые данные сохранены.',
  }
}

export function countOwners(members: readonly Pick<DiscussionMember, 'role'>[]): number {
  return members.reduce((count, entry) => count + (entry.role === 'owner' ? 1 : 0), 0)
}

export function getMemberProtectionReason(
  entry: Pick<DiscussionMember, 'user_id' | 'role'>,
  members: readonly Pick<DiscussionMember, 'role'>[],
  actorId?: string | null,
): string | null {
  if (entry.role === 'owner') {
    return countOwners(members) <= 1
      ? 'Последний владелец — нельзя исключить или понизить роль'
      : 'Владелец — нельзя исключить или понизить роль'
  }
  if (entry.role === 'guest') {
    return 'Гость — управление недоступно'
  }
  if (actorId && entry.user_id === actorId) {
    return 'Это вы — изменение собственной роли и самоисключение недоступны'
  }
  return null
}

export function canChangeMemberRole(
  entry: Pick<DiscussionMember, 'user_id' | 'role'>,
  perms: { canManage: boolean; canChangeRole: boolean },
  members: readonly Pick<DiscussionMember, 'role'>[],
  actorId?: string | null,
): boolean {
  if (!perms.canManage || !perms.canChangeRole) return false
  if (getMemberProtectionReason(entry, members, actorId)) return false
  return entry.role === 'participant' || entry.role === 'moderator'
}

export function canRemoveMember(
  entry: Pick<DiscussionMember, 'user_id' | 'role'>,
  perms: { canManage: boolean; canRemove: boolean; canChangeRole: boolean },
  members: readonly Pick<DiscussionMember, 'role'>[],
  actorId?: string | null,
): boolean {
  if (!perms.canManage || !perms.canRemove) return false
  if (getMemberProtectionReason(entry, members, actorId)) return false
  return entry.role === 'participant' || (perms.canChangeRole && entry.role === 'moderator')
}

export function filterMembersList(
  members: readonly DiscussionMember[],
  names: ReadonlyMap<string, string>,
  query: string,
): DiscussionMember[] {
  const needle = query.trim().toLocaleLowerCase('ru-RU')
  if (!needle) return [...members]
  return members.filter((entry) => {
    const name = (names.get(entry.user_id) || 'Участник').toLocaleLowerCase('ru-RU')
    const roleLabel = MEMBER_ROLE_LABELS[entry.role].toLocaleLowerCase('ru-RU')
    return name.includes(needle) || roleLabel.includes(needle)
  })
}

export function filterDirectoryPeople(
  entries: Iterable<readonly [string, string]>,
  query: string,
  excludeIds: ReadonlySet<string> = new Set(),
  keepSelectedId?: string,
): [string, string][] {
  const needle = query.trim().toLocaleLowerCase('ru-RU')
  const result: [string, string][] = []
  for (const [id, name] of entries) {
    if (excludeIds.has(id)) continue
    if (!needle || id === keepSelectedId || name.toLocaleLowerCase('ru-RU').includes(needle)) {
      result.push([id, name])
    }
  }
  return result.sort((a, b) => a[1].localeCompare(b[1], 'ru-RU'))
}

export function hasDuplicateChannelTitle(
  existing: readonly { title?: string | null; channel_kind?: string | null }[],
  type: CreateChannelType,
  rawTitle: string,
): boolean {
  if (type === 'direct') return false
  const normalized = rawTitle.trim().toLocaleLowerCase('ru-RU')
  if (!normalized) return false
  return existing.some(
    (item) => item.channel_kind === type && (item.title ?? '').trim().toLocaleLowerCase('ru-RU') === normalized,
  )
}
