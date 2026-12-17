import { computed, inject, onBeforeUnmount, onMounted, onScopeDispose, ref, watch } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router'
import { createVaulterClient } from '@vaulter/vue'
import { useCollaboration } from '@vaulter/vue-collaboration'
import { useWorkspace } from '~/composables/useWorkspace'
import * as v from 'valibot'
import { useMessage } from '~/components/ui/controls'
import { documentCloseGuard } from '~/core/contracts/panel'

const SessionSchema = v.looseObject({
  endpoint: v.literal('/collaboration'),
  node_id: v.string(),
  token: v.string(),
  mode: v.picklist(['write', 'read']),
  options: v.object({ room: v.string(), drive_id: v.string(), writer_binding: v.literal(true) }),
})

export function useDocumentSession(id: string) {
  const { api, state, name, scope } = useWorkspace({ view: 'drive' })
  const message = useMessage()
  const owner = JSON.stringify(scope.value)
  const client = createVaulterClient({
    // Keep the normal CRM assertion refresh, company headers and API error handling.
    fetch: async () => {
      if (JSON.stringify(scope.value) !== owner) throw new Error('Рабочая область изменилась')
      const session = v.parse(SessionSchema, await api('document-session', { id }))
      const endpoint = new URL(session.endpoint, window.location.origin)
      endpoint.protocol = window.location.protocol === 'https:' ? 'wss:' : 'ws:'
      return Response.json({ data: { ...session, endpoint: endpoint.href } })
    },
  })
  const room = useCollaboration(id, { client, supportedSchemaVersion: 1 })
  const { connected, readOnly, collaborators, status, error, awareness } = room
  const writable = computed(
    () => !!state.value?.disk_write && connected.value && !readOnly.value && !error.value,
  )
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
      if (value === 'saved') dirty.value = false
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
  async function connect() {
    try {
      await room.connect()
    } catch {
      /* useCollaboration exposes the session error. */
    }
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
    window.addEventListener('beforeunload', warn)
    void connect()
  })
  onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', warn)
    room.dispose()
    room.doc.value.destroy()
  })
  return { doc: room.doc, connected, writable, label, peers, failed, connect, dirty }
}
