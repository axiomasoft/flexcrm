import * as v from 'valibot'
import type { ProjectCreate } from '~/core/api/cellTransport'
import { lifetime, readRecord } from '~/core/drafts/storage'
import { ApiError } from '~/core/contracts/problem.contracts'

export const PROJECT_CODE_PATTERN = /^[A-Z0-9][A-Z0-9_-]{1,15}$/
export const PROJECT_MAX_NAME = 160
export const PROJECT_MAX_GOAL = 500
export const PROJECT_MAX_DESCRIPTION = 12000
export const PROJECT_MAX_TAGS = 20
export const PROJECT_MAX_TAG_LENGTH = 64
export const PROJECT_MAX_MEMBERS = 100

export const PROJECT_WIZARD_STAGES = [
  'Описание',
  'Участники и доступ',
  'Инструменты и сводка',
] as const

export type ProjectWizardStep = 0 | 1 | 2
export type ProjectToolKey = 'tasks' | 'drive' | 'chat' | 'feed' | 'notifications'
export type ProjectRoleKey = 'owner' | 'moderators' | 'members' | 'guests'

export const PROJECT_VISIBILITY_CHOICES = [
  {
    label: 'Только участники',
    value: 'private',
    hint: 'Закрытый проект: вход только по приглашению. Виден руководителю, модераторам, участникам и гостям.',
  },
  {
    label: 'Все сотрудники компании',
    value: 'internal_company',
    hint: 'Открытый проект компании: любой сотрудник компании видит проект и может вступить самостоятельно.',
  },
] as const satisfies readonly {
  label: string
  value: Exclude<ProjectCreate['visibility'], 'public_portal'>
  hint: string
}[]

export const PROJECT_TOOLS: Record<ProjectToolKey, { label: string; hint: string }> = {
  tasks: { label: 'Задачи', hint: 'Постановка, сроки и контроль исполнения' },
  drive: { label: 'Файлы', hint: 'Отдельная папка проекта на диске' },
  chat: { label: 'Общий чат', hint: 'Канал обсуждений команды проекта' },
  feed: { label: 'Группа в ленте', hint: 'Новости и объявления по проекту' },
  notifications: { label: 'Уведомления', hint: 'Оповещения о событиях и составе' },
}

export const ProjectDraftSchema = v.object({
  step: v.picklist([0, 1, 2]),
  code: v.string(),
  name: v.string(),
  goal: v.string(),
  description: v.string(),
  tags: v.string(),
  startsOn: v.nullable(v.string()),
  endsOn: v.nullable(v.string()),
  visibility: v.picklist(['private', 'internal_company']),
  owner: v.nullable(v.string()),
  moderators: v.array(v.string()),
  members: v.array(v.string()),
  guests: v.array(v.string()),
  switches: v.object({
    tasks: v.boolean(),
    drive: v.boolean(),
    chat: v.boolean(),
    feed: v.boolean(),
    notifications: v.boolean(),
  }),
})

export type ProjectDraft = v.InferOutput<typeof ProjectDraftSchema>

export function createEmptyProjectDraft(): ProjectDraft {
  return {
    step: 0,
    code: '',
    name: '',
    goal: '',
    description: '',
    tags: '',
    startsOn: null,
    endsOn: null,
    visibility: 'private',
    owner: null,
    moderators: [],
    members: [],
    guests: [],
    switches: {
      tasks: true,
      drive: true,
      chat: true,
      feed: true,
      notifications: true,
    },
  }
}

export function isEmptyProjectDraft(draft: ProjectDraft): boolean {
  return (
    !draft.code &&
    !draft.name &&
    !draft.goal &&
    !draft.description &&
    !draft.tags &&
    draft.startsOn === null &&
    draft.endsOn === null &&
    draft.visibility === 'private' &&
    draft.owner === null &&
    draft.moderators.length === 0 &&
    draft.members.length === 0 &&
    draft.guests.length === 0 &&
    draft.switches.tasks &&
    draft.switches.drive &&
    draft.switches.chat &&
    draft.switches.feed &&
    draft.switches.notifications
  )
}

export function parseProjectTags(raw: string): string[] {
  return Array.from(
    new Set(
      raw
        .split(',')
        .map((tag) => tag.trim())
        .filter(Boolean),
    ),
  )
}

export type ProjectStep0Errors = Partial<
  Record<'name' | 'code' | 'goal' | 'description' | 'dates' | 'tags', string>
>

export function validateProjectStep0(draft: ProjectDraft): ProjectStep0Errors {
  const errors: ProjectStep0Errors = {}
  const trimmedName = draft.name.trim()
  if (!trimmedName) {
    errors.name = 'Укажите название проекта.'
  } else if (trimmedName.length > PROJECT_MAX_NAME) {
    errors.name = `Название не должно превышать ${PROJECT_MAX_NAME} символов.`
  }

  if (!draft.code.trim()) {
    errors.code = 'Укажите код проекта.'
  } else if (!PROJECT_CODE_PATTERN.test(draft.code)) {
    errors.code = 'От 2 до 16 символов: латинские буквы A–Z, цифры, «-» и «_» (начинается с буквы или цифры).'
  }

  if (draft.goal.trim().length > PROJECT_MAX_GOAL) {
    errors.goal = `Цель не должна превышать ${PROJECT_MAX_GOAL} символов.`
  }

  if (draft.description.trim().length > PROJECT_MAX_DESCRIPTION) {
    errors.description = `Описание не должно превышать ${PROJECT_MAX_DESCRIPTION} символов.`
  }

  if (draft.startsOn && draft.endsOn && draft.endsOn < draft.startsOn) {
    errors.dates = 'Дата завершения раньше начала проекта.'
  }

  const parsedTags = parseProjectTags(draft.tags)
  if (parsedTags.length > PROJECT_MAX_TAGS) {
    errors.tags = `Не более ${PROJECT_MAX_TAGS} тегов.`
  } else if (parsedTags.some((tag) => tag.length > PROJECT_MAX_TAG_LENGTH)) {
    errors.tags = `Каждый тег не должен превышать ${PROJECT_MAX_TAG_LENGTH} символа.`
  }

  return errors
}

export type ProjectStep1Errors = Partial<
  Record<'owner' | 'moderators' | 'members' | 'guests' | 'total', string>
>

export function validateProjectStep1(
  draft: ProjectDraft,
  actorId?: string | null,
): ProjectStep1Errors {
  const errors: ProjectStep1Errors = {}
  const effectiveOwner = draft.owner || actorId || null
  if (!effectiveOwner) {
    errors.owner = 'Не удалось определить руководителя. Выберите руководителя вручную.'
  }

  const seen = new Set<string>()
  if (effectiveOwner) {
    seen.add(effectiveOwner)
  }

  const roleGroups: { key: 'moderators' | 'members' | 'guests'; list: readonly string[] }[] = [
    { key: 'moderators', list: draft.moderators },
    { key: 'members', list: draft.members },
    { key: 'guests', list: draft.guests },
  ]

  let totalRefs = 0
  for (const { key, list } of roleGroups) {
    totalRefs += list.length
    const hasDup = list.some((userId) => {
      if (seen.has(userId)) return true
      seen.add(userId)
      return false
    })
    if (hasDup) {
      errors[key] = 'Один из выбранных сотрудников уже указан в другой роли или добавлен повторно.'
    }
  }

  if (totalRefs > PROJECT_MAX_MEMBERS) {
    errors.total = `Можно добавить не более ${PROJECT_MAX_MEMBERS} участников, модераторов и гостей.`
  }

  return errors
}

export function buildProjectCreatePayload(draft: ProjectDraft): ProjectCreate {
  return {
    code: draft.code,
    name: draft.name.trim(),
    description: draft.description.trim() || null,
    goal: draft.goal.trim() || null,
    startsOn: draft.startsOn,
    endsOn: draft.endsOn,
    visibility: draft.visibility,
    tags: parseProjectTags(draft.tags),
    ownerId: draft.owner ?? undefined,
    switches: { ...draft.switches },
    guestScope: 'assigned_or_followed_only',
    memberRefs: [
      ...draft.moderators.map((userId) => ({ userId, role: 'project_moderator' as const })),
      ...draft.members.map((userId) => ({ userId, role: 'project_member' as const })),
      ...draft.guests.map((userId) => ({ userId, role: 'external_guest' as const })),
    ],
  }
}

// Keep the command private to this tab, even when the editable draft is shared.
const PendingCreateSchema = v.object({
  key: v.pipe(v.string(), v.uuid()),
  snapshot: ProjectDraftSchema,
  body: v.string(),
})

export function saveProjectCreate(storageKey: string, draft: ProjectDraft) {
  const snapshot = v.parse(ProjectDraftSchema, draft)
  const command = {
    key: crypto.randomUUID(),
    snapshot,
    body: JSON.stringify(buildProjectCreatePayload(snapshot)),
  }
  sessionStorage.setItem(storageKey, JSON.stringify({
    value: JSON.stringify(command),
    expires: Date.now() + lifetime,
  }))
  return command
}

export function restoreProjectCreate(storageKey: string) {
  const raw = readRecord(sessionStorage, storageKey)
  if (raw === null) return null
  const command = v.parse(PendingCreateSchema, JSON.parse(raw))
  if (command.snapshot.step !== 2 || command.body !== JSON.stringify(buildProjectCreatePayload(command.snapshot))) {
    throw new Error('Invalid project creation snapshot')
  }
  return command
}

export function formatProjectCreateError(error: unknown): {
  message: string
  clearPending: boolean
  targetStep: 0 | 1 | null
} {
  if (error instanceof ApiError) {
    if (error.status === 403) {
      return {
        message: 'Недостаточно прав для создания проекта или изменения состава. Проверьте роль и выбранных участников.',
        clearPending: true,
        targetStep: null,
      }
    }
    if (error.status === 404) {
      return {
        message: 'Один из выбранных участников или ресурсов не найден. Обновите список сотрудников и повторите.',
        clearPending: true,
        targetStep: 1,
      }
    }
    if (error.status === 409) {
      if (error.errorCode === 'projects.command_busy') {
        return {
          message: 'Сервер ещё обрабатывает команду. Повторите её позже.',
          clearPending: false,
          targetStep: null,
        }
      }
      return {
        message: 'Конфликт при создании: проект с таким кодом уже существует или данные устарели. Измените код и повторите отправку.',
        clearPending: true,
        targetStep: 0,
      }
    }
    if (error.status === 422) {
      const fields = Object.keys(error.fieldErrors)
      const detail = fields.length ? ` Поля: ${fields.join(', ')}.` : ''
      return {
        message: `Сервер не принял данные проекта. Проверьте название, код, сроки, теги и состав участников.${detail}`,
        clearPending: true,
        targetStep: null,
      }
    }
  }
  return {
    message: 'Ответ от сервера не получен. Данные сохранены — повторите создание с теми же параметрами, чтобы избежать дубликата.',
    clearPending: false,
    targetStep: null,
  }
}
