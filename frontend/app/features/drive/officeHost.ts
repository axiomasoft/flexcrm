import * as v from 'valibot'
import type { Node } from '@vaulter/vue'
import type { createDriveAdapter } from './driveAdapter'

export type OfficeHostRevision = {
  kind: 'document'
  nodeId: string
  type: string
  mode: 'head' | 'pin'
  version: number
  head: { revisionId: string | null; version: number; checkpointVersion: number }
  pin: { revisionId: string; version: number } | null
  capabilities: string[]
}

export type OfficeHostDocument = {
  node: Node
  revision: OfficeHostRevision
}

export type OfficeRoomTicket = {
  protocol: 'yjs'
  version: 'yjs/2'
  node_id: string
  mode: 'write' | 'read'
  token: string
  expires_at: number
  generation: number
  schema_version: number
  endpoint: string
  options: {
    room: string
    drive_id: string
    writer_binding: boolean
  }
}

export type OfficeHostOptions = {
  adapter: ReturnType<typeof createDriveAdapter>
  current: () => OfficeHostDocument | undefined
  onDenied: () => void
  supportedSchemaVersion?: number
}

const TokenSchema = v.object({
  token: v.string(),
  scope: v.picklist(['write', 'read']),
  exp: v.number(),
  room: v.string(),
  url: v.string(),
})

export function createOfficeHost(options: OfficeHostOptions) {
  const { adapter, current, onDenied } = options
  const supportedSchemaVersion = options.supportedSchemaVersion ?? 2
  const lifecycle = new AbortController()
  const signal = AbortSignal.any([adapter.signal, lifecycle.signal])

  function assertCurrent() {
    signal.throwIfAborted()
    adapter.assertCurrent()
  }

  async function openRoom(id: string, requestSignal?: AbortSignal): Promise<OfficeRoomTicket> {
    const combinedSignal = requestSignal ? AbortSignal.any([signal, requestSignal]) : signal
    combinedSignal.throwIfAborted()
    assertCurrent()

    const doc = current()
    if (!doc || doc.node.id !== id || !doc.node.document || doc.revision.mode !== 'head') {
      throw new Error('Документ недоступен')
    }
    if (doc.node.document.schema_version !== supportedSchemaVersion) {
      onDenied()
      throw Object.assign(new Error('Несовместимая схема документа'), {
        name: 'CollaborationCompatibilityError',
      })
    }

    const rawTicket = await adapter.json('/api/v1/docs/' + id + '/collab-token', {
      method: 'POST',
      signal: combinedSignal,
    })

    combinedSignal.throwIfAborted()
    assertCurrent()

    const ticket = v.parse(TokenSchema, rawTicket)
    const endpoint = new URL(ticket.url, window.location.origin)
    const generation = Number(ticket.room.split('.').at(-1))
    const mode = ticket.scope
    const latest = current()

    if (
      endpoint.host !== window.location.host ||
      !['https:', 'http:', 'ws:', 'wss:'].includes(endpoint.protocol) ||
      endpoint.pathname !== '/collaboration' ||
      endpoint.search ||
      endpoint.hash ||
      endpoint.username ||
      endpoint.password ||
      !Number.isSafeInteger(generation) ||
      !ticket.room.endsWith('.' + doc.node.drive_id + '.' + id + '.' + generation) ||
      ticket.exp * 1000 <= Date.now() ||
      (mode === 'write' && !latest?.revision.capabilities.includes('redact'))
    ) {
      onDenied()
      throw new Error('Рабочая область изменилась')
    }

    endpoint.protocol = window.location.protocol === 'https:' ? 'wss:' : 'ws:'
    combinedSignal.throwIfAborted()
    assertCurrent()

    return {
      protocol: 'yjs',
      version: 'yjs/2',
      node_id: id,
      mode,
      token: ticket.token,
      expires_at: ticket.exp,
      generation,
      schema_version: doc.node.document.schema_version,
      endpoint: endpoint.href,
      options: {
        room: ticket.room,
        drive_id: doc.node.drive_id,
        writer_binding: true,
      },
    }
  }

  return {
    signal,
    assertCurrent,
    rooms: {
      open: openRoom,
    },
    dispose() {
      lifecycle.abort()
    },
  }
}
