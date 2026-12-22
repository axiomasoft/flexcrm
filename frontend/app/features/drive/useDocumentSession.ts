import { computed, inject, onBeforeUnmount, onMounted, onScopeDispose, ref, watch, type InjectionKey } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router'
import { isDriveDenied, type createDriveAdapter } from './driveAdapter'
import { createVaulterClient, type Node } from '@vaulter/vue'
import { useCollaboration } from '@vaulter/vue-collaboration'
import { useWorkspace } from '~/composables/useWorkspace'
import * as v from 'valibot'
import { useMessage } from '~/components/ui/controls'
import { documentCloseGuard } from '~/core/contracts/panel'

export type RevisionState = {
  kind: 'document'
  nodeId: string
  type: string
  mode: 'head' | 'pin'
  version: number
  head: { revisionId: string | null; version: number; checkpointVersion: number }
  pin: { revisionId: string; version: number } | null
  capabilities: string[]
}
export const documentContext: InjectionKey<{
  adapter: ReturnType<typeof createDriveAdapter>
  current: () => { node: Node; revision: RevisionState } | undefined
  readonly revisionFailed: boolean
  refresh: () => Promise<void>
  denied: () => void
}> = Symbol('document-context')

const Token = v.object({
  token: v.string(), scope: v.picklist(['write', 'read']), exp: v.number(), room: v.string(), url: v.string(),
})

export function useDocumentSession(id: string) {
  const { state, name } = useWorkspace({ view: 'drive' })
  const message = useMessage()
  const context = inject(documentContext)
  if (!context) throw new Error('Нет контекста документа')
  const { adapter } = context
  const client = createVaulterClient({
    // useCollaboration requests a fresh owner grant on each reconnect and generation change.
    fetch: async () => {
      adapter.assertCurrent()
      const current = context.current()
      if (!current || current.node.id !== id || !current.node.document || current.revision.mode !== 'head')
        throw new Error('Документ недоступен')
      const ticket = v.parse(Token, await adapter.json('/api/v1/docs/' + id + '/collab-token', { method: 'POST' }))
      const endpoint = new URL(ticket.url, window.location.origin)
      const generation = Number(ticket.room.split('.').at(-1))
      const mode = ticket.scope
      if (endpoint.host !== window.location.host || !['https:', 'http:', 'ws:', 'wss:'].includes(endpoint.protocol)
        || endpoint.pathname !== '/collaboration' || endpoint.search || endpoint.hash || endpoint.username || endpoint.password
        || !Number.isSafeInteger(generation) || !ticket.room.endsWith('.' + current.node.drive_id + '.' + id + '.' + generation)
        || ticket.exp * 1000 <= Date.now() || (mode === 'write' && !context.current()?.revision.capabilities.includes('redact'))) {
        context.denied()
        throw new Error('Рабочая область изменилась')
      }
      endpoint.protocol = window.location.protocol === 'https:' ? 'wss:' : 'ws:'
      adapter.assertCurrent()
      return Response.json({ data: {
        protocol: 'yjs', version: 'yjs/2', node_id: id, mode, token: ticket.token, expires_at: ticket.exp,
        generation, schema_version: current.node.document.schema_version, endpoint: endpoint.href,
        options: { room: ticket.room, drive_id: current.node.drive_id, writer_binding: true },
      } })
    },
  })
  const room = useCollaboration(id, { client, supportedSchemaVersion: 2 })
  const { connected, readOnly, collaborators, status, error, awareness } = room
  // A transport interruption can also make the editor read-only while its binding recovers.
  const writeAccess = computed(() =>
    context.current()?.revision.capabilities.includes('redact') === true &&
    room.session.value?.mode !== 'read' && !isDriveDenied(error.value)
  )
  const writable = computed(() => writeAccess.value && connected.value && !readOnly.value && !error.value)
  const dirty = ref(false)
  const failed = computed(() => !!error.value || status.value === 'error')
  const peers = computed(() => {
    const ids = collaborators.value
      .map((peer) => peer.user?.id)
      .filter((user): user is string => typeof user === 'string' && user !== state.value?.actor)
    return [...new Set(ids)].map((id) => ({ id, name: name(id) }))
  })
  watch([awareness, connected, () => state.value?.actor], ([presence, ready]) => {
    if (presence && ready && state.value)
      presence.setLocalState?.({
        ...presence.getLocalState?.(),
        user: { id: state.value.actor, name: name(state.value.actor) },
      })
  })
  watch(
    status,
    (value) => {
      // Vaulter advances to saved only on a durable acknowledgement for this generation.
      if (value === 'saved' && dirty.value) {
        dirty.value = false
        void context.refresh()
      }
    },
    { flush: 'sync' },
  )
  const label = computed(() => {
    if (failed.value) return dirty.value ? 'Правки не сохранены' : 'Нет соединения'
    if (!connected.value) return 'Подключение…'
    if (dirty.value || status.value === 'pending') return 'Сохранение…'
    if (!writable.value) return 'Только просмотр'
    return status.value === 'saved' ? 'Сохранено' : 'Синхронизировано'
  })
  let retryTimer: ReturnType<typeof setTimeout> | undefined
  function clearRetry() {
    if (retryTimer !== undefined) {
      clearTimeout(retryTimer)
      retryTimer = undefined
    }
  }
  async function connect(attempt = 0) {
    clearRetry()
    try {
      await room.connect()
    } catch (caught) {
      if (!adapter.signal.aborted && typeof navigator !== 'undefined' && navigator.onLine
        && !connected.value && !isDriveDenied(caught)
        && (caught as { name?: string })?.name !== 'CollaborationCompatibilityError'
        && attempt < 6) {
        retryTimer = setTimeout(() => {
          retryTimer = undefined
          if (!adapter.signal.aborted && navigator.onLine && !connected.value) void connect(attempt + 1)
        }, 500 * (attempt + 1))
      }
    }
  }
  function offline() {
    clearRetry()
    // Drop the transport only. Vaulter replays unacknowledged edits on connect.
    room.disconnect()
  }
  function reconnect() {
    clearRetry()
    if (!adapter.signal.aborted && !connected.value) void connect(0)
  }
  function warn(event: BeforeUnloadEvent) {
    if (dirty.value) {
      event.preventDefault()
      event.returnValue = true
    }
  }
  function checkSaved() {
    if (!dirty.value) return true
    message.warning('Дождитесь сохранения правок или скопируйте текст перед выходом.')
    return false
  }
  const register = inject(documentCloseGuard, null)
  if (register) onScopeDispose(register(checkSaved))
  else {
    onBeforeRouteLeave(checkSaved)
    onBeforeRouteUpdate(checkSaved)
  }
  onMounted(() => {
    window.addEventListener('offline', offline)
    window.addEventListener('online', reconnect)
    window.addEventListener('beforeunload', warn)
    void connect()
  })
  onBeforeUnmount(() => {
    clearRetry()
    window.removeEventListener('offline', offline)
    window.removeEventListener('online', reconnect)
    window.removeEventListener('beforeunload', warn)
    room.dispose()
    room.doc.value.destroy()
  })
  return { doc: room.doc, connected, writable, writeAccess, label, peers, failed, connect, dirty }
}
