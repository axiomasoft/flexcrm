import { inject, provide, onScopeDispose, type InjectionKey } from 'vue'
import { useQueryClient } from '@tanstack/vue-query'
import { useSessionStore } from '~/stores/session.store'
import {
  invalidateWorkspace,
  isWorkspaceChange,
  type WorkspaceChange,
} from '~/core/api/workspaceChanges'

const changes: InjectionKey<(change: WorkspaceChange) => void> = Symbol('workspaceChanges')

// Only send invalidation hints. Each tab reloads its own authorized projection.
export function provideWorkspaceChanges() {
  const session = useSessionStore()
  const client = useQueryClient()
  if (typeof BroadcastChannel === 'undefined') return
  let channel: BroadcastChannel
  try {
    channel = new BroadcastChannel('flexcrm.workspace.v1')
  } catch {
    // Embedded clients can disable cross-tab communication. Polling still refreshes data.
    return
  }
  channel.onmessage = ({ data }) => {
    if (data?.company !== session.activeCompanyId || !isWorkspaceChange(data?.change)) return
    void invalidateWorkspace(client, [...session.queryScope, 'workspace'], data.change)
  }
  provide(changes, (change) => channel.postMessage({ company: session.activeCompanyId, change }))
  onScopeDispose(() => channel.close())
}

export const useWorkspaceChanges = () => inject(changes, () => {})
