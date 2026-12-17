import { onScopeDispose, ref, watch, type Ref } from 'vue'
import * as v from 'valibot'
import { draftKey, lifetime, readRecord } from '~/core/drafts/storage'
import { useSessionStore } from '~/stores/session.store'

export function useDraft<T>(
  entity: string[],
  schema: v.GenericSchema<unknown, T>,
  initial: () => T,
  empty: (value: T) => boolean,
) {
  const session = useSessionStore()
  const owner = session.identity?.id
  const scope = session.queryScope
  const context = [session.activeAccountId, session.activeCompanyId, session.activeRoleId]
  const key = draftKey(owner ?? '', context, entity)
  const value = ref(initial()) as Ref<T>
  const shared = ref(false)
  const conflict = ref(false)
  const failed = ref(false)
  let last: string | null = null
  let editing = false
  let restoring = false
  const current = () => !!owner && context.every(Boolean) && scope === session.queryScope

  function restore(raw: string | null) {
    restoring = true
    try {
      value.value = raw === null ? initial() : v.parse(schema, JSON.parse(raw))
      last = raw
      editing = false
      conflict.value = false
    } finally {
      restoring = false
    }
  }
  if (current()) {
    try {
      const local = readRecord(sessionStorage, key)
      const remote = readRecord(localStorage, key)
      shared.value = local === null && remote !== null
      restore(local ?? remote)
      editing = local !== null
    } catch {
      failed.value = true
    }
  }
  function save(force = false) {
    if (restoring || !current()) return
    const raw = empty(value.value) ? null : JSON.stringify(value.value)
    const data = JSON.stringify({ value: raw, expires: Date.now() + lifetime })
    try {
      if (shared.value && !force && readRecord(localStorage, key) !== last) {
        conflict.value = true
      }
      const target = shared.value && !conflict.value ? localStorage : sessionStorage
      if (raw === null) target.removeItem(key)
      else target.setItem(key, data)
      if (shared.value && !conflict.value) sessionStorage.removeItem(key)
      if (!conflict.value) last = raw
      failed.value = false
      editing = raw !== null
    } catch {
      failed.value = true
    }
  }
  watch(value, () => save(), { deep: true, flush: 'sync' })
  function toggle(enabled: boolean) {
    if (!current()) return
    try {
      if (!enabled && last === readRecord(localStorage, key)) localStorage.removeItem(key)
      shared.value = enabled
      conflict.value = false
      if (enabled) last = null
      save()
    } catch {
      failed.value = true
    }
  }
  function reconcile(useOther: boolean) {
    if (!current()) return
    try {
      if (useOther) {
        restore(readRecord(localStorage, key))
        sessionStorage.removeItem(key)
      } else {
        conflict.value = false
        save(true)
      }
    } catch {
      failed.value = true
    }
  }
  function receive(event: StorageEvent) {
    if (event.key !== key || !current() || (!shared.value && editing)) return
    try {
      const remote = readRecord(localStorage, key)
      if (remote === last || (!shared.value && remote === null)) return
      shared.value = true
      if (!editing) restore(remote)
      else {
        conflict.value = true
        save()
      }
    } catch {
      failed.value = true
    }
  }
  function clear() {
    if (!current()) return
    try {
      sessionStorage.removeItem(key)
      if (shared.value && readRecord(localStorage, key) === last) localStorage.removeItem(key)
    } catch {
      failed.value = true
    }
    restore(null)
  }
  function beforeUnload(event: BeforeUnloadEvent) {
    if (!current() || !failed.value || empty(value.value)) return
    event.preventDefault()
    event.returnValue = true
  }
  window.addEventListener('storage', receive)
  window.addEventListener('beforeunload', beforeUnload)
  function removeListeners() {
    window.removeEventListener('storage', receive)
    window.removeEventListener('beforeunload', beforeUnload)
  }
  watch(() => session.queryScope, () => {
    removeListeners()
    restore(null)
    shared.value = false
    failed.value = false
  }, { flush: 'sync', once: true })
  onScopeDispose(removeListeners)
  return { value, shared, conflict, failed, toggle, reconcile, clear }
}
