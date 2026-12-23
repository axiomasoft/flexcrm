import { computed, inject, onBeforeUnmount, onMounted, onScopeDispose, ref, watch, type InjectionKey } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router'
import { isDriveDenied, type createDriveAdapter } from './driveAdapter'
import { createOfficeHost } from './officeHost'
import { createVaulterClient, type Node } from '@vaulter/vue'
import { useCollaboration } from '@vaulter/vue-collaboration'
import { useWorkspace } from '~/composables/useWorkspace'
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
  latestReviewPin?: {
    revisionId: string
    number: number
    pinnedAt: string
    pinnedBy: string | null
    reason: string
  } | null
  lastSeen?: {
    revisionId: string
    number: number | null
    seenAt: string | null
  } | null
  capabilities: string[]
}
export type HistoryTargetRequest = {
  revisionId?: string | null
  blockId?: string | null
  changeKey?: string | null
  fallbackQuote?: string | null
}
export type HistoryTargetOutcome = {
  status: 'opened' | 'pending_checkpoint' | 'unavailable'
  changeKey?: string | null
  blockId?: string | null
  reason?: string
}
export const documentContext: InjectionKey<{
  adapter: ReturnType<typeof createDriveAdapter>
  current: () => { node: Node; revision: RevisionState } | undefined
  readonly revisionFailed: boolean
  refresh: () => Promise<void>
  denied: () => void
  openHistoryTarget?: (target: HistoryTargetRequest) => Promise<HistoryTargetOutcome>
}> = Symbol('document-context')

export function useDocumentSession(id: string) {
  const { state, name } = useWorkspace({ view: 'drive' })
  const message = useMessage()
  const context = inject(documentContext)
  if (!context) throw new Error('Нет контекста документа')
  const { adapter } = context
  const host = createOfficeHost({
    adapter,
    current: () => context.current(),
    onDenied: () => context.denied(),
    supportedSchemaVersion: 2,
  })
  const client = createVaulterClient({
    // useCollaboration requests a fresh owner grant on each reconnect and generation change.
    fetch: async () => Response.json({ data: await host.rooms.open(id) }),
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
    host.dispose()
    room.doc.value.destroy()
  })
  return { doc: room.doc, connected, writable, writeAccess, label, peers, failed, connect, dirty }
}
