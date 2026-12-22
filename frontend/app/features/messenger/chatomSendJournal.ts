import type { SendMessageInput } from '@axiomasoft/chatom'
import type {
  ComposerDraft,
  ComposerDraftAdapter,
  ComposerDraftSnapshot,
  ComposerSendAttempt,
} from '@axiomasoft/chatom/vue'

type SavedInput = SendMessageInput & { client_message_id: string }
type DraftRow = ComposerDraft & { key: string }
type SendRow = {
  key: string
  scope: string
  channel: string
  generation: number
  input: SavedInput
  snapshot: ComposerDraftSnapshot | null
  dispatch?: { path: string; body: string }
}

export type AttachmentCommand = {
  key: string
  message: string
  nodeId: string
  mode: 'live' | 'pin'
  revisionId?: string
}
type PendingAttachment = {
  command: AttachmentCommand
  caption?: { client_message_id: string; body: string }
}

type StoreName = 'drafts' | 'sends' | 'attachments'

function request<T>(value: IDBRequest<T>): Promise<T> {
  return new Promise((resolve, reject) => {
    value.onsuccess = () => resolve(value.result)
    value.onerror = () => reject(value.error)
  })
}

function openJournal(): Promise<IDBDatabase> {
  const opening = indexedDB.open('flexcrm-chatom', 2)
  opening.onupgradeneeded = (event) => {
    if (!event.oldVersion) {
      opening.result.createObjectStore('drafts', { keyPath: 'key' })
      opening.result.createObjectStore('sends', { keyPath: 'key' }).createIndex('scope', 'scope')
    }
    opening.result.createObjectStore('attachments', { keyPath: 'key' })
  }
  return request(opening)
}

async function transaction<T>(
  name: StoreName,
  mode: IDBTransactionMode,
  work: (store: IDBObjectStore) => Promise<T>,
  signal?: AbortSignal,
): Promise<T> {
  const database = await openJournal()
  try {
    signal?.throwIfAborted()
    const tx = database.transaction(name, mode)
    const cancel = () => tx.abort()
    signal?.addEventListener('abort', cancel, { once: true })
    const settled = new Promise<void>((resolve, reject) => {
      tx.oncomplete = () => resolve()
      tx.onabort = () => reject(tx.error ?? new Error('Запись в журнал чата отменена'))
    })
    try {
      const result = await Promise.all([work(tx.objectStore(name)), settled])
      return result[0]
    } finally {
      signal?.removeEventListener('abort', cancel)
    }
  } finally {
    database.close()
  }
}

export function canonicalSend(value: unknown): string {
  return JSON.stringify(value, (_, field: unknown) => {
    if (!field || typeof field !== 'object' || Array.isArray(field)) return field
    return Object.fromEntries(Object.entries(field).sort(([left], [right]) => left < right ? -1 : left > right ? 1 : 0))
  })
}

export function createSendJournal(scope: string, channelId: string, generation: number, signal: AbortSignal) {
  function current(channel: string) {
    signal.throwIfAborted()
    if (channel !== channelId) throw new Error('Канал изменился')
  }

  function sendKey(clientId: string) {
    return JSON.stringify([scope, clientId])
  }

  async function draftChange<T>(
    channel: string,
    expected: string | null,
    change: (store: IDBObjectStore) => Promise<T>,
  ): Promise<T | { kind: 'conflict'; current: ComposerDraft | null }> {
    current(channel)
    return transaction('drafts', 'readwrite', async (store) => {
      const row = await request<DraftRow | undefined>(store.get(scope))
      current(channel)
      if ((row?.revision ?? null) !== expected) {
        return { kind: 'conflict', current: row ? { text: row.text, revision: row.revision } : null }
      }
      return change(store)
    }, signal)
  }

  const drafts: ComposerDraftAdapter = {
    signal,
    async load(channel) {
      current(channel)
      const row = await transaction('drafts', 'readonly', (store) => request<DraftRow | undefined>(store.get(scope)))
      current(channel)
      return row ? { text: row.text, revision: row.revision } : null
    },
    save(channel, text, expected) {
      return draftChange(channel, expected, async (store) => {
        const draft = { text, revision: crypto.randomUUID() }
        await request(store.put({ key: scope, ...draft } satisfies DraftRow))
        return { kind: 'saved' as const, draft }
      })
    },
    clear(channel, expected) {
      return draftChange(channel, expected, async (store) => {
        await request(store.delete(scope))
        return { kind: 'cleared' as const }
      })
    },
  }

  // One attachment slot per authorized composer. Another tab must not overwrite
  // an unfinished binding or clear a newer one with a late acknowledgement.
  async function pendingAttachment() {
    return transaction('attachments', 'readonly', store =>
      request<PendingAttachment | undefined>(store.get(scope)), signal)
  }

  async function saveAttachment(command: AttachmentCommand, caption?: PendingAttachment['caption']) {
    await transaction('attachments', 'readwrite', async store => {
      const pending = await request<PendingAttachment | undefined>(store.get(scope))
      if (pending && canonicalSend(pending.command) !== canonicalSend(command)) {
        throw new Error('Уже есть незавершённое прикрепление')
      }
      await request(store.put({ key: scope, command, caption }))
    }, signal)
  }

  async function finishAttachment(key: string) {
    await transaction('attachments', 'readwrite', async store => {
      const pending = await request<PendingAttachment | undefined>(store.get(scope))
      if (pending?.command.key === key) await request(store.delete(scope))
    }, signal)
  }

  async function bindCaption(clientId: string, message: string) {
    await transaction('attachments', 'readwrite', async store => {
      const pending = await request<PendingAttachment | undefined>(store.get(scope))
      if (pending?.caption?.client_message_id === clientId) {
        await request(store.put({ key: scope, command: { ...pending.command, message } }))
      }
    }, signal)
  }

  async function prepare(attempt: ComposerSendAttempt): Promise<void> {
    current(attempt.channelId)
    attempt.signal.throwIfAborted()
    const input = JSON.parse(canonicalSend(attempt.input)) as SavedInput
    await transaction('sends', 'readwrite', async (store) => {
      current(attempt.channelId)
      attempt.signal.throwIfAborted()
      const key = sendKey(input.client_message_id)
      const existing = await request<SendRow | undefined>(store.get(key))
      if (existing) {
        if (existing.scope !== scope || existing.channel !== attempt.channelId
          || canonicalSend(existing.input) !== canonicalSend(input)) {
          throw new Error('В сохранённых сообщениях обнаружен конфликт')
        }
        return
      }
      await request(store.add({
        key,
        scope,
        channel: attempt.channelId,
        generation,
        input,
        snapshot: attempt.snapshot,
      } satisfies SendRow))
    })
    current(attempt.channelId)
    attempt.signal.throwIfAborted()
  }

  async function dispatch(input: SavedInput, path: string, body: string): Promise<{ path: string; body: string }> {
    current(channelId)
    return transaction('sends', 'readwrite', async (store) => {
      const row = await request<SendRow | undefined>(store.get(sendKey(input.client_message_id)))
      current(channelId)
      if (!row || row.scope !== scope || row.channel !== channelId
        || (!row.dispatch && row.generation !== generation) || canonicalSend(row.input) !== canonicalSend(input)) {
        throw new Error('Запрос не совпадает с подготовленным сообщением')
      }
      if (row.dispatch) {
        if (row.dispatch.path !== path || row.dispatch.body !== body) {
          throw new Error('Повтор не совпадает с исходной отправкой')
        }
        return row.dispatch
      }
      const intent = { path, body }
      await request(store.put({ ...row, dispatch: intent }))
      return intent
    })
  }

  async function importLegacySend(input: SavedInput, path: string, body: string): Promise<void> {
    await transaction('sends', 'readwrite', async (store) => {
      const key = sendKey(input.client_message_id)
      const existing = await request<SendRow | undefined>(store.get(key))
      current(channelId)
      if (existing) {
        if (canonicalSend(existing.input) !== canonicalSend(input) || existing.dispatch?.body !== body) {
          throw new Error('В сохранённых сообщениях обнаружен конфликт')
        }
        return
      }
      // Workspace persisted the client key before calling its previous send route.
      // Keep that uncertain operation available for owner lookup and explicit retry.
      await request(store.add({
        key, scope, channel: channelId, generation, input, snapshot: null, dispatch: { path, body },
      } satisfies SendRow))
    })
  }

  async function outstanding(): Promise<SendRow[]> {
    current(channelId)
    const rows = await transaction('sends', 'readonly', (store) => request<SendRow[]>(store.index('scope').getAll(scope)))
    current(channelId)
    return rows.filter((row) => row.channel === channelId && row.dispatch)
  }

  async function settle(clientId: string, recovered: boolean) {
    current(channelId)
    const row = await transaction('sends', 'readonly', (store) => request<SendRow | undefined>(store.get(sendKey(clientId))))
    if (!row?.dispatch || row.channel !== channelId) return
    // The mounted composer tracks the original POST and SDK retries, and owns its queued CAS.
    // Only restored operations have no such tracker in the new chat.
    if (recovered && row.snapshot !== null) await drafts.clear(channelId, row.snapshot.revision)
    await transaction('sends', 'readwrite', async (store) => {
      current(channelId)
      await request(store.delete(row.key))
    })
  }

  async function discard(clientId: string) {
    current(channelId)
    await transaction('sends', 'readwrite', async (store) => {
      current(channelId)
      const key = sendKey(clientId)
      const existing = await request<SendRow | undefined>(store.get(key))
      if (existing && existing.channel === channelId && existing.scope === scope) {
        await request(store.delete(key))
      }
    })
  }

  return { drafts, prepare, dispatch, importLegacySend, outstanding, settle, discard,
    pendingAttachment, saveAttachment, finishAttachment, bindCaption }
}
