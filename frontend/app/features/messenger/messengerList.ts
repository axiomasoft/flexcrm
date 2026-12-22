import type { ConversationProps } from '~/core/contracts/extensions'

export type MessengerEntryKind = ConversationProps['kind']
export type MessengerCategory = 'all' | 'channels' | 'projects' | 'tasks'

export interface MessengerListItem {
  id: string
  kind: MessengerEntryKind
  title: string
  channelKind?: string | null
  projectChannelId?: string
  lastMessageAt?: string | null
  unreadCount: number
  isFrozen?: boolean
}

export const MESSENGER_KIND_LABELS: Readonly<Record<MessengerEntryKind, string>> = {
  company: 'Компания',
  project: 'Проект',
  task: 'Задача',
  channel: 'Чат',
}

export const CHANNEL_KIND_LABELS: Readonly<Record<string, string>> = {
  direct: 'Личный диалог',
  group_dm: 'Групповой чат',
  team_public: 'Открытый чат',
  team_private: 'Закрытый чат',
  announcement: 'Канал объявлений',
}

export const MESSENGER_CATEGORY_OPTIONS: readonly { id: MessengerCategory; label: string }[] = [
  { id: 'all', label: 'Все' },
  { id: 'channels', label: 'Чаты' },
  { id: 'projects', label: 'Проекты' },
  { id: 'tasks', label: 'Задачи' },
]

export const MESSENGER_KIND_ICONS: Readonly<Record<MessengerEntryKind, string>> = {
  company: 'users',
  project: 'folder',
  task: 'check-square',
  channel: 'messages',
}

const KIND_ORDER: Readonly<Record<MessengerEntryKind, number>> = {
  company: 0,
  channel: 1,
  project: 2,
  task: 3,
}

export function formatConversationSubtitle(item: Pick<MessengerListItem, 'kind' | 'channelKind' | 'isFrozen'>): string {
  const base =
    item.kind === 'channel'
      ? (item.channelKind && CHANNEL_KIND_LABELS[item.channelKind]) || MESSENGER_KIND_LABELS.channel
      : MESSENGER_KIND_LABELS[item.kind]
  return item.isFrozen ? `${base} · Только чтение` : base
}

export function parseMessengerTimestamp(value: string | null | undefined): number | null {
  if (!value) return null
  const normalized = value.includes('T')
    ? value
    : value.replace(' ', 'T')
  const withZone = /(Z|[+-]\d{2}(:?\d{2})?)$/.test(normalized)
    ? normalized.replace(/([+-]\d{2})$/, '$1:00')
    : `${normalized}Z`
  const ms = Date.parse(withZone)
  return Number.isFinite(ms) ? ms : null
}

export function formatConversationTime(value: string | null | undefined, now: Date = new Date()): string {
  const ms = parseMessengerTimestamp(value)
  if (ms === null) return ''
  const date = new Date(ms)
  const sameDay =
    date.getFullYear() === now.getFullYear() &&
    date.getMonth() === now.getMonth() &&
    date.getDate() === now.getDate()
  if (sameDay) {
    return date.toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit' })
  }
  if (date.getFullYear() === now.getFullYear()) {
    return date.toLocaleDateString('ru-RU', { day: 'numeric', month: 'short' })
  }
  return date.toLocaleDateString('ru-RU', { day: '2-digit', month: '2-digit', year: 'numeric' })
}

export interface MessengerFilterOptions {
  search: string
  category: MessengerCategory
  unreadOnly: boolean
  tasksOnly: boolean
}

export function matchesMessengerCategory(
  item: Pick<MessengerListItem, 'kind'>,
  category: MessengerCategory,
  tasksOnly: boolean,
): boolean {
  if (tasksOnly) return item.kind === 'task'
  if (category === 'all') return true
  if (category === 'channels') return item.kind === 'channel' || item.kind === 'company'
  if (category === 'projects') return item.kind === 'project'
  return item.kind === 'task'
}

export function sortMessengerItems(items: readonly MessengerListItem[]): MessengerListItem[] {
  return [...items].sort((a, b) => {
    const at = parseMessengerTimestamp(a.lastMessageAt)
    const bt = parseMessengerTimestamp(b.lastMessageAt)
    if (at !== null && bt !== null && at !== bt) return bt - at
    if (at !== null && bt === null) return -1
    if (at === null && bt !== null) return 1
    if (a.unreadCount > 0 && b.unreadCount === 0) return -1
    if (a.unreadCount === 0 && b.unreadCount > 0) return 1
    const kindDiff = KIND_ORDER[a.kind] - KIND_ORDER[b.kind]
    if (kindDiff !== 0) return kindDiff
    return a.title.localeCompare(b.title, 'ru')
  })
}

export function filterMessengerItems(
  items: readonly MessengerListItem[],
  options: MessengerFilterOptions,
): MessengerListItem[] {
  const needle = options.search.trim().toLocaleLowerCase()
  const filtered = items.filter((item) => {
    if (!matchesMessengerCategory(item, options.category, options.tasksOnly)) return false
    if (options.unreadOnly && item.unreadCount <= 0) return false
    if (!needle) return true
    const title = item.title.toLocaleLowerCase()
    const subtitle = formatConversationSubtitle(item).toLocaleLowerCase()
    return title.includes(needle) || subtitle.includes(needle)
  })
  return sortMessengerItems(filtered)
}

export function sumUnreadMessages(items: readonly MessengerListItem[]): number {
  return items.reduce((total, item) => total + (item.unreadCount > 0 ? item.unreadCount : 0), 0)
}

export function countUnreadConversations(items: readonly MessengerListItem[]): number {
  return items.reduce((total, item) => total + (item.unreadCount > 0 ? 1 : 0), 0)
}

export function getMessengerErrorStatus(err: unknown): number | null {
  if (
    typeof err === 'object' &&
    err !== null &&
    'status' in err &&
    typeof (err as { status: unknown }).status === 'number'
  ) {
    return (err as { status: number }).status
  }
  return null
}

export function isAccessDeniedError(err: unknown): boolean {
  const status = getMessengerErrorStatus(err)
  return status === 401 || status === 403
}

export function describeMessengerError(err: unknown, target: 'subjects' | 'channels'): string {
  if (isAccessDeniedError(err)) {
    return target === 'subjects' ? 'Доступ к беседам запрещён' : 'Доступ к чатам запрещён'
  }
  if (err instanceof Error && err.message.trim()) return err.message
  return target === 'subjects'
    ? 'Не удалось загрузить беседы'
    : 'Не удалось загрузить список чатов'
}
