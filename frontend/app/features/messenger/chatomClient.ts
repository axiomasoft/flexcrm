import {
  createChatomChat, createChatomClient, channelName,
  type Channel, type ChatomChat, type ChatomTransport, type ConnectionState, type Message,
  type RecoverySnapshot, type SendMessageInput, type TransportEventHandler,
} from '@axiomasoft/chatom'
import type { ComposerBeforeSend } from '@axiomasoft/chatom/vue'
import * as v from 'valibot'
import { ref, shallowRef, watch } from 'vue'
import { getApiClient, getRuntimeConfigSnapshot } from '~/core/api/clientSingleton'
import { unavailable } from '~/core/api/cellTransport'
import type { DiscussionSubject } from '~/core/contracts/extensions'
import { draftKey, readRecord } from '~/core/drafts/storage'
import { useSessionStore } from '~/stores/session.store'
import { parseMessengerTimestamp } from './messengerList'
import { canonicalSend, createSendJournal, type AttachmentCommand } from './chatomSendJournal'

const discussions = '/api/v1/comms/discussions'
const sdk = '/api/v1/chatom'
const uuid = v.pipe(v.string(), v.regex(/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/))
const epoch = v.pipe(v.number(), v.safeInteger(), v.minValue(1))
const resolution = v.variant('mode', [
  v.object({ mode: v.literal('disabled') }),
  v.object({
    mode: v.picklist(['readonly', 'write']),
    channelId: uuid,
    space: v.picklist(['entity_discussions', 'messenger']),
    capabilities: v.array(v.string()),
    accessEpoch: epoch,
    principalAccessEpoch: v.optional(epoch),
    roleRevision: v.optional(epoch),
    lastReadMessageId: v.optional(v.nullable(uuid)),
  }),
])
const nonNegativeInt = v.pipe(v.number(), v.safeInteger(), v.minValue(0))
export const MessageRowSchema = v.object({
  id: uuid,
  channel_id: uuid,
  sender_id: v.string(),
  sender_type: v.nullish(v.string(), 'user'),
  client_message_id: v.nullish(v.string(), null),
  body: v.nullish(v.string(), ''),
  created_at: v.string(),
  position: epoch,
  revision: v.nullish(epoch, 1),
  edited_at: v.nullish(v.string(), null),
  deleted: v.nullish(v.boolean(), false),
  own_reactions: v.nullish(v.array(v.string()), () => []),
  reply_to_id: v.nullish(uuid, null),
  reaction_summary: v.optional(v.nullable(v.record(v.string(), v.union([
    v.number(), v.object({ count: v.optional(v.number()), me: v.optional(v.boolean()) }),
  ])))),
  attachments: v.nullish(v.array(v.object({
    id: uuid, type: v.string(), size_bytes: v.nullish(v.pipe(v.number(), v.minValue(0)), null),
  })), () => []),
})
export const ChannelDirectorySchema = v.object({
  data: v.array(v.object({
    id: uuid,
    title: v.nullish(v.string(), null),
    channel_kind: v.nullish(v.string(), null),
    is_frozen: v.nullish(v.boolean(), false),
    acl_version: v.nullish(epoch, 1),
    last_message_at: v.nullish(v.string(), null),
    last_message_seq: v.nullish(nonNegativeInt, 0),
    unread_count: v.nullish(nonNegativeInt, 0),
  })),
})
export type ChannelDirectoryItem = v.InferOutput<typeof ChannelDirectorySchema>['data'][number]
const rowSchema = MessageRowSchema
const directory = ChannelDirectorySchema
const memberSchema = v.object({
  user_id: uuid,
  role: v.picklist(['owner', 'moderator', 'participant', 'guest']),
  history_visible: v.boolean(),
})
export type DiscussionMember = v.InferOutput<typeof memberSchema>

const pageSchema = v.object({
  data: v.optional(v.array(rowSchema)),
  items: v.optional(v.array(rowSchema)),
  next_cursor: v.optional(v.nullable(v.string()), null),
})

export class DiscussionResolutionUnavailable extends Error {}

export class DiscussionHttpError extends Error {
  constructor(
    readonly status: number,
    readonly code?: string,
    readonly detail?: string,
  ) {
    super(detail || 'Обсуждение недоступно')
  }
}

export type DiscussionErrorInfo = {
  status: number | null
  code: string | null
  retryable: boolean
  definitive: boolean
  message: string
}

export async function readDiscussionError(response: Response): Promise<DiscussionHttpError> {
  let code: string | undefined
  let detail: string | undefined
  try {
    const payload: unknown = await response.clone().json()
    if (payload && typeof payload === 'object') {
      const record = payload as Record<string, unknown>
      if (typeof record.error_code === 'string' && record.error_code) code = record.error_code
      else if (typeof record.errorCode === 'string' && record.errorCode) code = record.errorCode
      else if (typeof record.code === 'string' && record.code) code = record.code
      if (typeof record.detail === 'string' && record.detail.trim()) detail = record.detail.trim()
      else if (typeof record.message === 'string' && record.message.trim()) detail = record.message.trim()
      else if (typeof record.title === 'string' && record.title.trim()) detail = record.title.trim()
    }
  } catch {
    // Non-JSON error body is expected on some proxy/server failures.
  }
  return new DiscussionHttpError(response.status, code, detail)
}

export function isDefinitiveDiscussionRejection(error: unknown): boolean {
  const status = error instanceof DiscussionHttpError
    ? error.status
    : (error && typeof error === 'object' && 'status' in error && typeof error.status === 'number' && Number.isFinite(error.status)
        ? error.status
        : null)
  const code = error instanceof DiscussionHttpError
    ? error.code
    : (error && typeof error === 'object' && 'code' in error && typeof error.code === 'string'
        ? error.code
        : undefined)
  if (status === null) return false
  if ([400, 401, 403, 404, 422].includes(status)) return true
  return status === 409 && code !== 'command_in_progress'
}

export function describeDiscussionError(
  error: unknown,
  fallback = 'Не удалось выполнить действие. Попробуйте ещё раз.',
): DiscussionErrorInfo {
  const status = error instanceof DiscussionHttpError
    ? error.status
    : (error && typeof error === 'object' && 'status' in error && typeof error.status === 'number' && Number.isFinite(error.status)
        ? error.status
        : null)
  const code = error instanceof DiscussionHttpError && error.code
    ? error.code
    : (error && typeof error === 'object' && 'code' in error && typeof error.code === 'string' && error.code
        ? error.code
        : null)
  const rawDetail = error instanceof DiscussionHttpError
    ? (error.detail?.trim() ?? '')
    : (error && typeof error === 'object' && 'detail' in error && typeof error.detail === 'string' && error.detail.trim()
        ? error.detail.trim()
        : (error && typeof error === 'object' && 'message' in error && typeof error.message === 'string' && error.message.trim()
            ? error.message.trim()
            : ''))
  const localizedDetail = /[а-яёА-ЯЁ]/.test(rawDetail) ? rawDetail : ''

  if (status === 401) {
    return {
      status,
      code,
      retryable: false,
      definitive: true,
      message: localizedDetail || 'Сессия истекла. Черновик сохранён — войдите заново.',
    }
  }
  if (status === 403) {
    return {
      status,
      code,
      retryable: false,
      definitive: true,
      message: localizedDetail || 'Недостаточно прав для выполнения действия. Черновик сохранён.',
    }
  }
  if (status === 404) {
    return {
      status,
      code,
      retryable: false,
      definitive: true,
      message: localizedDetail || 'Сообщение или беседа не найдены или удалены.',
    }
  }
  if (status === 409) {
    if (code === 'command_in_progress') {
      return {
        status,
        code,
        retryable: true,
        definitive: false,
        message: 'Операция ещё выполняется. Повторите попытку, чтобы проверить результат.',
      }
    }
    return {
      status,
      code,
      retryable: false,
      definitive: true,
      message: localizedDetail || 'Конфликт версии: сообщение изменилось. Проверьте актуальную историю; черновик сохранён.',
    }
  }
  if (status === 400 || status === 422) {
    return {
      status,
      code,
      retryable: false,
      definitive: true,
      message: localizedDetail || 'Проверьте текст и параметры сообщения. Черновик сохранён.',
    }
  }
  if (status === null || status === 408 || status === 429 || status >= 500) {
    return {
      status,
      code,
      retryable: true,
      definitive: false,
      message: localizedDetail && status !== null
        ? localizedDetail
        : 'Нет связи с сервером. Черновик сохранён — повторите попытку.',
    }
  }
  return {
    status,
    code,
    retryable: false,
    definitive: false,
    message: localizedDetail || fallback,
  }
}

function json(data: unknown, status = 200) {
  return new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } })
}

function timestamp(date: string) {
  const ms = parseMessengerTimestamp(date)
  if (ms === null) throw new Error('Некорректная дата сообщения')
  return new Date(ms).toISOString()
}

type Session = ReturnType<typeof useSessionStore>
type ChannelJournal = { authorization: AbortController; journal: ReturnType<typeof createSendJournal> }
const sessions = new WeakMap<Session['queryScope'], Map<string, ChannelJournal>>()

// One adapter gives Chatom the same serialized draft queue across panel and route mounts.
function sessionJournal(session: Session, key: string, channel: string) {
  const identity = session.queryScope
  let channels = sessions.get(identity)
  if (!channels) {
    const active = new Map<string, ChannelJournal>()
    const stop = session.$subscribe(() => {
      if (session.queryScope === identity) return
      stop()
      sessions.delete(identity)
      for (const entry of active.values()) entry.authorization.abort()
      active.clear()
    }, { detached: true, flush: 'sync' })
    sessions.set(identity, active)
    channels = active
  }
  const previous = channels.get(key)
  if (previous && !previous.authorization.signal.aborted) return previous
  const authorization = new AbortController()
  const journal = createSendJournal(key, channel, session.contextEpoch, authorization.signal)
  const entry = { authorization, journal }
  channels.set(key, entry)
  return entry
}

// Keep directory results local to an open picker and its authenticated context.
export function useRecipientDirectory(open: () => boolean) {
  const session = useSessionStore()
  const names = shallowRef(new Map<string, string>())
  const loading = ref(false)
  const error = ref('')
  watch([open, () => session.queryScope], async ([show], _, cleanup) => {
    names.value = new Map()
    loading.value = false
    error.value = ''
    if (!show || !session.isAuthenticated) return

    const controller = new AbortController()
    cleanup(() => controller.abort())
    const context = session.contextHeaders
    loading.value = true
    try {
      const call = getApiClient().call
      if (!call) throw unavailable()
      const visible = new Map<string, string>()
      const cursors = new Set<string>()
      let cursor: string | undefined
      do {
        const { data, meta } = await call('org.users.index', { q: '', limit: 100, cursor }, context, controller.signal)
        controller.signal.throwIfAborted()
        context.signal.throwIfAborted()
        for (const { id, full_name, status } of data) {
          if (id && full_name?.trim() && (status === undefined || status === 'active')) visible.set(id, full_name.trim())
        }
        if (!meta.has_more) break
        if (!meta.next_cursor || cursors.has(meta.next_cursor)) throw unavailable()
        cursors.add(meta.next_cursor)
        cursor = meta.next_cursor
      } while (cursor)
      names.value = visible
    } catch {
      if (!controller.signal.aborted) error.value = 'Не удалось загрузить список сотрудников'
    } finally {
      if (!controller.signal.aborted) loading.value = false
    }
  }, { immediate: true, flush: 'sync' })
  return { names, loading, error }
}

export function discussionOwner(signal: AbortSignal, session = useSessionStore()) {
  const config = getRuntimeConfigSnapshot()
  const { activeCompanyId: company, activeAccountId: account, activeRoleId: role, contextEpoch, sessionEpoch } = session
  const actor = session.identity?.id
  const active = v.parse(uuid, actor)
  const activeCompany = v.parse(uuid, company)
  const activeRole = v.parse(uuid, role)
  const activeAccount = v.parse(uuid, account)
  const base = new URL(config.apiBaseUrl || location.origin, location.origin)
  if (config.apiMode !== 'live' || base.origin !== location.origin || !company || !role || !account) {
    throw new Error('Обсуждение недоступно')
  }

  function assertCurrent() {
    signal.throwIfAborted()
    if (contextEpoch !== session.contextEpoch || sessionEpoch !== session.sessionEpoch || !session.isAuthenticated) {
      throw new DOMException('Рабочая область изменилась', 'AbortError')
    }
  }

  async function request(path: string, method = 'GET', body?: string, channelId?: string, requestSignal?: AbortSignal, operation?: string) {
    assertCurrent()
    const activeSignal = requestSignal ? AbortSignal.any([signal, requestSignal]) : signal
    const assertion = await session.ensureAssertion()
    assertCurrent()
    activeSignal.throwIfAborted()
    if (!assertion) throw new DiscussionHttpError(401)
    const headers = new Headers({
      Accept: 'application/json',
      Authorization: 'Bearer ' + assertion,
      'FlexCrm-Company-Id': activeCompany,
      'FlexCrm-Active-Role': activeRole,
      'FlexCrm-UI-Version': config.uiVersion,
    })
    if (body !== undefined) headers.set('Content-Type', 'application/json')
    if (operation) headers.set('Idempotency-Key', operation)
    if (channelId !== undefined) headers.set('X-Discussion-Channel', channelId)
    const response = await fetch(base.href.replace(/\/+$/, '') + path, {
      method, body, headers, signal: activeSignal, credentials: 'same-origin', redirect: 'error', cache: 'no-store',
    })
    assertCurrent()
    activeSignal.throwIfAborted()
    return response
  }

  async function resolve(subject: DiscussionSubject) {
    const response = await request(discussions + '/resolve', 'POST', JSON.stringify({
      subject: { type: subject.type, id: v.parse(uuid, subject.id) },
    }))
    if (!response.ok) throw new DiscussionHttpError(response.status)
    const access = v.parse(resolution, await response.json())
    if (subject.type === 'channel' && access.mode !== 'disabled') {
      if (access.space !== 'messenger' || access.channelId !== subject.id || !access.capabilities.includes('read')
        || (access.mode === 'write' && !access.capabilities.includes('send'))) throw new DiscussionHttpError(403)
    }
    return access
  }

  async function channels() {
    const rows: ChannelDirectoryItem[] = []
    let after = ''
    for (;;) {
      const result = await request('/api/v1/comms/channels' + (after ? '?after=' + after : ''))
      if (!result.ok) throw new DiscussionHttpError(result.status)
      const { data } = v.parse(directory, await result.json())
      rows.push(...data)
      if (data.length < 50) return rows
      const next = data.at(-1)!.id
      if (next <= after) throw new Error('Некорректная страница чатов')
      after = next
    }
  }

  async function discussionBadges(subjects: DiscussionSubject[]) {
    const response = await request('/api/v1/discussions/badges')
    if (!response.ok) throw new DiscussionHttpError(response.status)
    const { items } = v.parse(v.object({
      items: v.array(v.object({ channel_id: uuid, unread: nonNegativeInt })),
    }), await response.json())
    const remaining = new Map(items.filter(row => row.unread > 0).map(row => [row.channel_id, row.unread]))
    const counts: Record<string, number> = {}
    // PgMemberlessChat binds new task and tenant-company channels to the subject UUID.
    // Older bindings can have a separate channel UUID. Only resolve unmatched entries.
    const unmatched: DiscussionSubject[] = []
    for (const subject of subjects) {
      const count = remaining.get(subject.id)
      if (count) {
        counts[subject.type + ':' + subject.id] = count
        remaining.delete(subject.id)
      } else {
        unmatched.push(subject)
      }
    }
    for (const subject of unmatched) {
      if (!remaining.size) break
      const access = await resolve(subject).catch((error: unknown) => {
        if (error instanceof DiscussionHttpError && [403, 404].includes(error.status)) return null
        throw error
      })
      if (!access || access.mode === 'disabled' || access.space !== 'entity_discussions'
        || !access.capabilities.includes('read')) continue
      const count = remaining.get(access.channelId)
      if (count) {
        counts[subject.type + ':' + subject.id] = count
        remaining.delete(access.channelId)
      }
    }
    return counts
  }

  async function createChannel(input: { type: 'direct'; recipientId: string } | { type: 'group_dm' | 'team_public' | 'team_private' | 'announcement'; title: string }) {
    const direct = input.type === 'direct'
    const response = await request(direct ? '/api/v1/comms/direct' : '/api/v1/comms/channels', 'POST', JSON.stringify(
      direct ? { recipient_id: v.parse(uuid, input.recipientId) } : { type: input.type, title: input.title },
    ))
    if (!response.ok) throw await readDiscussionError(response)
    return v.parse(v.object({ data: v.object({ id: uuid }) }), await response.json()).data.id
  }

  async function setChannelMember(channelId: string, memberId: string, role: 'participant' | 'moderator' | null, historyVisible: boolean) {
    const safeChannel = v.parse(uuid, channelId)
    const safeMember = v.parse(uuid, memberId)
    const response = await request(
      '/api/v1/comms/channels/' + safeChannel + '/members/' + safeMember,
      'PUT',
      JSON.stringify({ role, history_visible: historyVisible }),
      safeChannel,
    )
    if (!response.ok) throw await readDiscussionError(response)
  }

  return { request, resolve, channels, discussionBadges, createChannel, setChannelMember, assertCurrent, active, account: activeAccount, company: activeCompany, role: activeRole, sessionEpoch, contextEpoch }
}

export async function connectDiscussion(
  subject: DiscussionSubject,
  title: string | undefined,
  controller: AbortController,
  unavailable: (reason?: 'changed') => void,
) {
  const signal = controller.signal
  const session = useSessionStore()
  const owner = discussionOwner(signal, session)
  const access = await owner.resolve(subject).catch((error: unknown) => {
    if (error instanceof DiscussionHttpError && error.status === 503) {
      throw new DiscussionResolutionUnavailable()
    }
    throw error
  })
  owner.assertCurrent()
  if (access.mode === 'disabled') throw new DiscussionHttpError(404)
  const { channelId, space, accessEpoch, principalAccessEpoch, roleRevision } = access
  const path = space === 'messenger'
    ? '/api/v1/comms/channels/' + channelId
    : discussions + '/' + subject.type + '/' + subject.id
  const { journal, authorization } = sessionJournal(session,
    JSON.stringify([owner.account, owner.company, owner.role, owner.active, owner.sessionEpoch, space, channelId, accessEpoch, principalAccessEpoch, roleRevision]),
    channelId,
  )
  // An operation already handed to the SDK may finish after normal navigation.
  const sender = discussionOwner(authorization.signal, session)

  let changed = false
  authorization.signal.addEventListener('abort', () => {
    controller.abort()
    unavailable(changed ? 'changed' : undefined)
  }, { once: true, signal })

  function deny() {
    authorization.abort()
  }

  async function currentAccess(write = false, client = owner) {
    try {
      const current = await client.resolve(subject)
      if (current.mode === 'disabled' || current.space !== space || current.channelId !== channelId
        || current.principalAccessEpoch !== principalAccessEpoch || current.roleRevision !== roleRevision) {
        deny()
        throw new DiscussionHttpError(403)
      }
      if (current.accessEpoch !== accessEpoch || current.mode !== access.mode) {
        changed = true
        deny()
        throw new DiscussionHttpError(403)
      }
      if (write && (current.mode !== 'write' || !current.capabilities.includes('send'))) {
        deny()
        throw new DiscussionHttpError(403)
      }
      return current
    } catch (error) {
      if (error instanceof DiscussionHttpError && [401, 403, 404].includes(error.status)) deny()
      if (subject.type === 'channel' && (v.isValiError(error) || error instanceof SyntaxError)) deny()
      throw error
    }
  }

  async function channelRequest(suffix: string, method = 'GET', body?: string, requestSignal?: AbortSignal) {
    const response = await owner.request(path + suffix, method, body, channelId, requestSignal)
    if (response.status === 401 || response.status === 403) deny()
    return response
  }

  function project(raw: unknown): Message {
    const row = v.parse(rowSchema, raw)
    if (row.channel_id !== channelId) throw new Error('Ответ относится к другому каналу')
    const created = timestamp(row.created_at)
    const edited = row.edited_at ? timestamp(row.edited_at) : null
    return {
      id: row.id, channel_id: channelId, position: row.position, body: row.deleted ? 'Сообщение удалено' : row.body, content: null,
      sender: { type: row.sender_type, id: row.sender_id }, revision: row.revision, nodes: [],
      client_message_id: row.sender_type === 'user' && row.sender_id === owner.active ? row.client_message_id : null,
      reaction_summary: row.reaction_summary
        ? Object.fromEntries(Object.entries(row.reaction_summary).map(([emoji, count]) => [emoji, typeof count === 'number' ? count : count.count ?? 0]))
        : null,
      reply_to_id: row.reply_to_id, extra: null, extra_data: null, viewer_state: { own_reactions: row.own_reactions }, parent_id: null,
      created_at: created, updated_at: edited ?? created,
      edited_at: edited, silent: false, status: 'sent',
      type: row.deleted ? 'deleted' : row.sender_type === 'system' ? 'system' : 'regular',
      attachments: !row.deleted ? row.attachments.filter(file => space === 'messenger' || file.type === 'drive').map(({ id, type, size_bytes }) => ({
        url: new URL((space === 'messenger' ? '/api/v1/comms/attachments' : attachmentPath(row.id)) + '/' + id, location.origin).href,
        meta: null, name: type === 'drive' ? 'Открыть на диске' : null, type, size_bytes: size_bytes ?? 0,
      })) : [],
    }
  }

  const channel: Channel = {
    id: channelId, name: title?.trim() || 'Обсуждение', title: title ?? null,
    archived_at: null, frozen: access.mode !== 'write', locked_at: null, last_message_at: null,
    type: 'entity_bound', member_count: 0, revision: accessEpoch,
    created_at: new Date(0).toISOString(), updated_at: new Date(0).toISOString(), extra_data: null, settings: null,
  }

  async function history(cursor: string | null, requestSignal?: AbortSignal) {
    const query = cursor === null ? '' : '?' + new URLSearchParams({ cursor }).toString()
    const response = await channelRequest('/messages' + query, 'GET', undefined, requestSignal)
    if (!response.ok) throw new DiscussionHttpError(response.status)
    const page = v.parse(pageSchema, await response.json())
    const rows = space === 'messenger' ? page.data : page.items
    if (!rows) throw new Error('Некорректная страница сообщений')
    return { messages: rows.map(project), cursor: page.next_cursor }
  }

  async function requireCapability(capability: string) {
    const current = await currentAccess()
    if (!current.capabilities.includes(capability)) throw new DiscussionHttpError(403)
  }

  async function readPage(suffix: string) {
    const response = await channelRequest(suffix)
    if (!response.ok) throw new DiscussionHttpError(response.status)
    const page = v.parse(pageSchema, await response.json())
    const rows = page.items ?? page.data
    if (!rows) throw new Error('Некорректная страница сообщений')
    return { messages: rows.map(project), cursor: page.next_cursor }
  }

  async function search(query: string, cursor: string | null = null) {
    await requireCapability('search')
    const params = new URLSearchParams({ q: query })
    if (cursor) params.set('cursor', cursor)
    return readPage('/messages/search?' + params)
  }

  async function edit(message: string, revision: number, body: string) {
    await requireCapability('edit')
    const response = await channelRequest('/messages/' + v.parse(uuid, message), 'PATCH', JSON.stringify({ revision, body }))
    if (!response.ok) throw await readDiscussionError(response)
    const raw = await response.json()
    chat.store.upsertMessage(project(space === 'messenger' ? v.parse(v.object({ data: v.unknown() }), raw).data : raw))
  }

  async function remove(message: string, revision: number) {
    await requireCapability('delete')
    const response = await channelRequest('/messages/' + v.parse(uuid, message), 'DELETE', JSON.stringify({ revision }))
    if (!response.ok) throw await readDiscussionError(response)
    chat.store.removeMessage(channelId, message, revision + 1)
  }

  async function setReaction(message: string, emoji: string, present: boolean, operationId: string) {
    await requireCapability('reaction_state')
    const response = await channelRequest('/messages/' + v.parse(uuid, message) + '/reactions', 'PUT', JSON.stringify({
      emoji, present, operation_id: v.parse(uuid, operationId),
    }))
    if (!response.ok) throw await readDiscussionError(response)
    const raw = await response.json()
    chat.store.upsertMessage(project(space === 'messenger' ? v.parse(v.object({ data: v.unknown() }), raw).data : raw))
  }

  async function members() {
    await requireCapability('members')
    const response = await channelRequest('/members')
    if (!response.ok) throw await readDiscussionError(response)
    return v.parse(v.object({ items: v.array(memberSchema) }), await response.json()).items
  }

  async function changeMember(member: string, role: 'participant' | 'moderator' | null, historyVisible: boolean) {
    await requireCapability('membership')
    const response = await owner.request(path + '/members/' + v.parse(uuid, member), 'PUT',
      JSON.stringify({ role, history_visible: historyVisible }), channelId)
    if (response.status === 401) deny()
    if (response.status === 403) {
      // Membership can be denied while the same user still has read access.
      try {
        await currentAccess()
      } catch (error) {
        deny()
        throw error
      }
    }
    if (!response.ok) throw await readDiscussionError(response)
  }

  async function outcome(clientId: string, client = owner): Promise<Message | null> {
    await currentAccess(false, client)
    const receipt = await client.request(path + '/messages/by-client-id?' + new URLSearchParams({ client_message_id: clientId }), 'GET', undefined, channelId)
    if (receipt.status === 401 || receipt.status === 403) deny()
    if (receipt.status === 404) return null
    if (!receipt.ok) throw new DiscussionHttpError(receipt.status)
    const message = project(v.parse(v.object({ data: v.unknown() }), await receipt.json()).data)
    if (message.client_message_id !== clientId) throw new Error('Исход относится к другому сообщению')
    return message
  }

  const recovered = new Set<string>()
  async function settle(message: Message) {
    const key = message.client_message_id
    if (key) {
      await journal.bindCaption(key, message.id)
      await journal.settle(key, recovered.has(key))
      recovered.delete(key)
    }
    return message
  }

  function validatedSend(input: Readonly<SendMessageInput>) {
    const key = v.parse(uuid, input.client_message_id)
    const reply = input.reply_to_id ? v.parse(uuid, input.reply_to_id) : undefined
    if (typeof input.body !== 'string' || !input.body.trim() || input.body.length > 4000
      || input.attachments?.length || input.parent_id || input.content || input.extra_data
      || input.mentions?.length || input.silent || (input.type !== undefined && input.type !== 'regular')) {
      throw new Error('Не удалось подготовить сообщение')
    }
    const body = canonicalSend({ body: input.body, client_message_id: key, reply_to_id: reply })
    return { key, body }
  }

  const beforeSend: ComposerBeforeSend = async (attempt) => {
    // The pinned composer hands the transport a detached copy of this exact JSON.
    validatedSend(JSON.parse(canonicalSend(attempt.input)))
    await currentAccess(true)
    await journal.prepare(attempt)
  }

  const preparedReplies = new Set<string>()
  async function sendReply(input: { client_message_id: string; body: string; reply_to_id: string }) {
    if (!input.reply_to_id) throw new Error('Исходное сообщение недоступно')
    if (!preparedReplies.has(input.client_message_id)) {
      await beforeSend({ channelId, input, snapshot: null, signal })
      preparedReplies.add(input.client_message_id)
    }
    try {
      await chat.channel(channelId).send(input).result
      preparedReplies.delete(input.client_message_id)
    } catch (error) {
      if (isDefinitiveDiscussionRejection(error)) {
        preparedReplies.delete(input.client_message_id)
        if (error instanceof DiscussionHttpError && error.status !== 401 && error.status !== 403) {
          await journal.discard(input.client_message_id).catch(() => undefined)
        }
      }
      throw error
    }
  }

  async function attachmentMessage(input: { client_message_id: string; body: string }, command: AttachmentCommand) {
    await journal.saveAttachment(command, input)
    if (!preparedReplies.has(input.client_message_id)) {
      await beforeSend({ channelId, input, snapshot: null, signal })
      preparedReplies.add(input.client_message_id)
    } else {
      const found = await outcome(input.client_message_id)
      if (found) {
        chat.store.upsertMessage(found)
        preparedReplies.delete(input.client_message_id)
        return (await settle(found)).id
      }
    }
    try {
      const message = await chat.channel(channelId).send(input).result
      preparedReplies.delete(input.client_message_id)
      return message.id
    } catch (error) {
      if (isDefinitiveDiscussionRejection(error)) {
        await journal.finishAttachment(command.key).catch(() => undefined)
        preparedReplies.delete(input.client_message_id)
        if (error instanceof DiscussionHttpError && error.status !== 401 && error.status !== 403) {
          await journal.discard(input.client_message_id).catch(() => undefined)
        }
      }
      throw error
    }
  }

  async function send(input: SendMessageInput): Promise<Response> {
    const { key, body } = validatedSend(input)
    await currentAccess(true, sender)
    const intent = await journal.dispatch({ ...input, client_message_id: key }, path + '/messages', body)
    await currentAccess(true, sender)
    let response: Response
    try {
      response = await sender.request(intent.path, 'POST', intent.body, channelId)
    } catch (error) {
      if (authorization.signal.aborted) throw error
      const found = await outcome(key, sender)
      if (!found) throw error
      return json({ data: await settle(found) }, 201)
    }
    if (response.status === 401 || response.status === 403) deny()
    if (!response.ok) {
      const failure = await readDiscussionError(response)
      if (isDefinitiveDiscussionRejection(failure) && failure.status !== 401 && failure.status !== 403) {
        await journal.discard(key).catch(() => undefined)
      }
      return response
    }
    const raw = await response.json()
    const message = project(space === 'messenger' ? v.parse(v.object({ data: v.unknown() }), raw).data : raw)
    if (message.client_message_id !== key) throw new Error('Ответ относится к другой отправке')
    return json({ data: await settle(message) }, 201)
  }

  let refreshing = false
  async function refreshHistory() {
    if (refreshing || signal.aborted) return
    refreshing = true
    try {
      await currentAccess()
      const handle = chat.channel(channelId)
      const count = handle.messages.get().filter((message) => !message._local).length
      const rows: Message[] = []
      let cursor: string | null = null
      do {
        const page = await history(cursor)
        rows.push(...page.messages)
        cursor = page.cursor
      } while (cursor !== null && rows.length < Math.min(count, 250))
      signal.throwIfAborted()
      const optimistic = handle.messages.get().filter((message) => message._local && !rows.some((row) => row.client_message_id && row.client_message_id === message.client_message_id))
      chat.store.replaceChannelMessages(channelId, rows)
      for (const local of optimistic) chat.store.insertOptimistic(local)
      chat.store.setCursor(channelId, { nextCursor: cursor, hasMore: cursor !== null, loaded: true })
    } finally {
      refreshing = false
    }
  }

  const chat: ChatomChat = createChatomChat({
    client: createChatomClient({
      baseUrl: sdk,
      fetch: async (target, init) => {
        authorization.signal.throwIfAborted()
        const route = new URL(target, location.origin)
        const method = init?.method ?? 'GET'
        const endpoint = sdk + '/channels/' + channelId
        const options = typeof init?.body === 'string' ? JSON.parse(init.body) : {}
        if (route.pathname === endpoint + '/messages' && method === 'POST') return send(options)
        signal.throwIfAborted()
        if (route.pathname === sdk + '/channels' && method === 'GET') {
          return json({ data: [channel], meta: { next_cursor: null, has_more: false, limit: 1 } })
        }
        if (route.pathname === endpoint + '/messages' && method === 'GET') {
          const page = await history(route.searchParams.get('cursor'), init?.signal ?? undefined)
          return json({ data: page.messages, meta: { next_cursor: page.cursor, has_more: page.cursor !== null, limit: 50 } })
        }
        if (route.pathname === endpoint + '/recovery' && method === 'GET') {
          const current = await currentAccess()
          const page = await history(null, init?.signal ?? undefined)
          const watermark = page.messages.find((message) => message.id === current.lastReadMessageId)
          const snapshot: RecoverySnapshot = {
            channel: { ...channel }, checkpoint: '', checkpoint_verdict: 'unavailable', core_only: true, disposition: 'replace',
            high_position: page.messages[0]?.position ?? 0, history_continuation: page.cursor, history_cursor: page.cursor,
            members: [], messages: page.messages.map((message) => ({ ...message, visible: true, deleted: message.type === 'deleted' })),
            nodes: [], pins: [], reactions: [], reason: null, removed_members: [], replacement: [],
            schema: 1, viewer: { last_read_position: watermark?.position ?? null },
          }
          return json(snapshot)
        }
        if (route.pathname === endpoint + '/read' && method === 'POST' && v.is(uuid, options.up_to)) {
          const response = await channelRequest('/watermark', 'PUT', JSON.stringify({ message_id: options.up_to }))
          if (!response.ok) return response
          chat.store.applyMessageRead(channelId, owner.active, options.up_to, 0)
          return json({ channel_id: channelId, unread_count: 0 })
        }
        if (method === 'POST' && (route.pathname === endpoint + '/typing/start' || route.pathname === endpoint + '/typing/stop')) {
          if (chat.transport.state() !== 'open') return new Response(null, { status: 204 })
          const state = route.pathname.endsWith('/start') ? 'start' : 'stop'
          return channelRequest('/typing/' + state, 'POST', '{}')
        }
        const reaction = route.pathname.match(/^\/api\/v1\/chatom\/messages\/([^/]+)\/reactions$/)
        if (space === 'messenger' && access.capabilities.includes('react') && method === 'POST' && reaction && v.is(uuid, reaction[1])
          && chat.channel(channelId).messages.get().some((message) => message.id === reaction[1])) {
          await currentAccess(true)
          const response = await owner.request('/api/v1/comms/messages/' + reaction[1] + '/reactions', 'POST', JSON.stringify({ emoji: options.emoji }))
          if (response.status === 401 || response.status === 403) deny()
          return response
        }
        return json({ title: 'Действие недоступно' }, 404)
      },
    }),
    userId: owner.active,
    space,
    transport: versionedTransport(owner, channelId, space, accessEpoch, signal, currentAccess, refreshHistory),
  })
  chat.store.upsertChannel(channel)

  async function migrateLegacyDraft() {
    if (subject.type !== 'task' && subject.type !== 'tenant_company') return
    const kind = subject.type === 'tenant_company' ? 'company' : subject.type
    const key = draftKey(owner.active, [owner.account, owner.company, owner.role], ['conversation', kind, subject.id])
    const local = readRecord(sessionStorage, key)
    const storage = local === null ? localStorage : sessionStorage
    const raw = local ?? readRecord(storage, key)
    if (!raw) return
    const legacy = v.parse(v.object({ text: v.string(), client_id: v.nullable(uuid) }), JSON.parse(raw))
    if (legacy.client_id) {
      const found = await outcome(legacy.client_id)
      if (found) {
        chat.store.upsertMessage(found)
      } else {
        const input = { body: legacy.text.trim(), client_message_id: legacy.client_id }
        await journal.importLegacySend(input, path + '/messages', validatedSend(input).body)
      }
    } else {
      const migrated = await journal.drafts.save(channelId, legacy.text, null)
      if (migrated.kind === 'conflict') return
    }
    owner.assertCurrent()
    if (readRecord(storage, key) === raw) storage.removeItem(key)
  }

  async function reconcile() {
    await migrateLegacyDraft()
    const queued = await journal.pendingAttachment()
    const missing: SendMessageInput[] = []
    for (const attempt of await journal.outstanding()) {
      const found = await outcome(attempt.input.client_message_id)
      recovered.add(attempt.input.client_message_id)
      if (found) {
        chat.store.upsertMessage(found)
        await settle(found)
      } else if (queued?.caption?.client_message_id !== attempt.input.client_message_id) {
        missing.push(attempt.input)
      }
    }
    return missing
  }

  function attachmentPath(message: string) {
    return space === 'messenger' ? path + '/attachments'
      : '/api/v1/discussions/' + subject.type + '/' + subject.id + '/messages/' + message + '/attachments'
  }

  async function attach(command: AttachmentCommand) {
    await currentAccess(true)
    const { message, key, nodeId, mode, revisionId } = command
    const body = space === 'messenger'
      ? { operation_id: key, message_id: message, node_id: nodeId, mode, revision_id: revisionId }
      : { operationId: key, nodeId, mode, revisionId }
    await journal.saveAttachment(command)
    const response = await owner.request(attachmentPath(v.parse(uuid, message)), 'POST', JSON.stringify(body), channelId, signal, key)
    if (response.status === 401 || response.status === 403) deny()
    if (response.status !== 201) throw await readDiscussionError(response)
    v.parse(v.object({ id: uuid }), await response.json())
    owner.assertCurrent()
    await journal.finishAttachment(key)
    check()
  }

  async function openDrive(locator: string) {
    await currentAccess()
    const url = new URL(locator)
    const row = chat.channel(channelId).messages.get().find(m => m.type !== 'deleted'
      && m.attachments?.some(f => f.type === 'drive' && f.url === locator))
    if (!row) throw new Error('Вложение недоступно')
    const id = v.parse(uuid, url.pathname.split('/').at(-1))
    const base = space === 'messenger' ? '/api/v1/comms/attachments' : attachmentPath(row.id)
    const response = await owner.request(base + '/' + id, 'GET', undefined, channelId)
    if (!response.ok) throw await readDiscussionError(response)
    const result = v.parse(v.object({ id: v.literal(id), nodeId: uuid, revisionId: uuid,
      revisionKind: v.picklist(['file', 'document']), mode: v.picklist(['live', 'pin']) }), await response.json())
    owner.assertCurrent()
    return result
  }

  async function download(locator: string) {
    await currentAccess()
    const url = new URL(locator, location.origin)
    if (space !== 'messenger' || url.origin !== location.origin || url.search || url.hash
      || !url.pathname.startsWith('/api/v1/comms/attachments/')
      || !v.is(uuid, url.pathname.split('/').at(-1))) {
      throw new Error('Вложение недоступно')
    }
    const response = await owner.request(url.pathname)
    if (!response.ok) throw await readDiscussionError(response)
    const file = await response.blob()
    owner.assertCurrent()
    const link = document.createElement('a')
    link.href = URL.createObjectURL(file)
    link.download = 'Вложение'
    link.click()
    window.setTimeout(() => URL.revokeObjectURL(link.href), 5000)
  }

  const check = () => {
    void refreshHistory().catch(() => undefined)
  }
  const timer = window.setInterval(check, 5000)
  window.addEventListener('focus', check)
  signal.addEventListener('abort', () => {
    chat.disconnect()
    window.clearInterval(timer)
    window.removeEventListener('focus', check)
  }, { once: true })
  async function discardUnconfirmed(clientId: string) {
    preparedReplies.delete(clientId)
    await journal.discard(clientId)
  }

  async function prepareCorrection(input: { client_message_id: string; body: string; reply_to_id?: string | null }) {
    await beforeSend({ channelId, input, snapshot: null, signal })
  }

  // The recovery queue owns the retry UI. Avoid a second SDK placeholder
  // that would still offer to retry a definitively rejected client ID.
  async function retrySend(input: SendMessageInput) {
    const response = await send(input)
    if (!response.ok) throw await readDiscussionError(response)
    const { data } = await response.json() as { data: Message }
    if (!signal.aborted) chat.store.upsertMessage(data)
  }

  return { pendingAttachment: journal.pendingAttachment, cancelAttachment: journal.finishAttachment, prepareCorrection, retrySend,
    chat, channelId, access, actorId: owner.active, draftAdapter: journal.drafts, beforeSend, reconcile, discardUnconfirmed, download, search, edit, remove, setReaction, members, changeMember, sendReply, attach, openDrive, attachmentMessage }
}

function versionedTransport(
  owner: ReturnType<typeof discussionOwner>,
  channel: string,
  space: 'messenger' | 'entity_discussions',
  version: number,
  signal: AbortSignal,
  currentAccess: () => Promise<unknown>,
  refreshHistory: () => Promise<void>,
): ChatomTransport {
  const label = 'private-chatom.tenant.' + owner.account.replaceAll('-', '') +
    '.' + (space === 'messenger' ? 'msg' : 'ent') + '.' + channel + '.v' + version
  let socket: WebSocket | undefined
  let socketId: string | undefined
  let state: ConnectionState = 'closed'
  let opened = false
  let enabled = false
  let retry: number | undefined
  const listeners = new Set<(value: ConnectionState) => void>()
  const reconnect = new Set<() => void>()
  const handlers = new Set<TransportEventHandler>()

  function change(next: ConnectionState) {
    if (next === state) return
    state = next
    for (const listen of listeners) listen(state)
    if (next !== 'open') return
    if (opened) for (const listen of reconnect) listen()
    opened = true
  }

  async function receive(event: MessageEvent, current: WebSocket) {
    const packet: unknown = JSON.parse(String(event.data))
    const data = v.parse(v.object({ event: v.string(), channel: v.optional(v.string()), data: v.unknown() }), packet)
    const payload: unknown = typeof data.data === 'string' && data.data ? JSON.parse(data.data) : data.data
    if (data.event === 'pusher:ping') {
      current.send(JSON.stringify({ event: 'pusher:pong', data: {} }))
      return
    }
    if (data.event === 'pusher:connection_established') {
      const { socket_id } = v.parse(v.object({ socket_id: v.string() }), payload)
      const signin = await owner.request('/broadcasting/user-auth', 'POST', JSON.stringify({ socket_id }))
      if (!signin.ok) {
        await currentAccess()
        current.close()
        return
      }
      const signature = v.parse(v.object({ auth: v.string(), user_data: v.string() }), await signin.json())
      if (socket === current && current.readyState === WebSocket.OPEN) {
        socketId = socket_id
        current.send(JSON.stringify({ event: 'pusher:signin', data: signature }))
      }
      return
    }
    if (data.event === 'pusher:signin_success' && socketId) {
      const authorization = await owner.request('/broadcasting/auth', 'POST', JSON.stringify({ socket_id: socketId, channel_name: label }))
      if (!authorization.ok) {
        await currentAccess()
        current.close()
        return
      }
      const { auth } = v.parse(v.object({ auth: v.string() }), await authorization.json())
      if (socket === current && current.readyState === WebSocket.OPEN && handlers.size) {
        current.send(JSON.stringify({ event: 'pusher:subscribe', data: { channel: label, auth } }))
      }
      return
    }
    if (data.channel !== label || socket !== current) return
    if (data.event === 'pusher_internal:subscription_succeeded') {
      change('open')
      return
    }
    await currentAccess()
    if (signal.aborted || socket !== current) return
    if (['comms.message.posted', 'comms.message.updated', 'comms.message.deleted', 'comms.reaction.changed'].includes(data.event)) {
      await refreshHistory()
      return
    }
    for (const handler of handlers) handler(data.event.replace(/^\./, ''), payload)
  }

  function open() {
    if (!enabled || signal.aborted || socket || !handlers.size) return
    const key = import.meta.env.VITE_FLEXCRM_REVERB_APP_KEY || 'reverb'
    const url = new URL('/app/' + encodeURIComponent(key), location.origin)
    url.protocol = location.protocol === 'https:' ? 'wss:' : 'ws:'
    url.search = 'protocol=7&client=flexcrm&version=1.0&flash=false'
    change('connecting')
    const current = new WebSocket(url)
    socket = current
    current.onmessage = (event) => {
      void receive(event, current).catch(() => current.close())
    }
    current.onclose = () => {
      if (socket !== current) return
      socket = undefined
      change('closed')
      if (enabled && handlers.size && !signal.aborted) retry = window.setTimeout(open, 3000)
    }
  }

  function close() {
    window.clearTimeout(retry)
    const previous = socket
    socket = undefined
    socketId = undefined
    previous?.close()
    change('closed')
  }

  return {
    connect() { enabled = true; open() },
    disconnect() { enabled = false; close(); handlers.clear() },
    state: () => state,
    subscribe(name, onEvent) {
      if (name !== channelName(channel, space)) return () => undefined
      handlers.add(onEvent)
      open()
      return () => {
        handlers.delete(onEvent)
        if (handlers.size === 0) close()
      }
    },
    onStateChange(handler) {
      listeners.add(handler)
      return () => listeners.delete(handler)
    },
    onReconnect(handler) {
      reconnect.add(handler)
      return () => reconnect.delete(handler)
    },
  }
}
