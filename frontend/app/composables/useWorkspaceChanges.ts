import { inject, provide, onScopeDispose, watch, type InjectionKey } from 'vue'
import { useQueryClient } from '@tanstack/vue-query'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'
import { getApiClient } from '~/core/api/clientSingleton'
import type { ShellBootstrap } from '~/core/contracts/shell.contracts'
import {
  invalidateWorkspace,
  isWorkspaceChange,
  type WorkspaceChange,
} from '~/core/api/workspaceChanges'

const changes: InjectionKey<(change: WorkspaceChange) => void> = Symbol('workspaceChanges')

// Only send invalidation hints. Each tab reloads its own authorized projection.
export function provideWorkspaceChanges() {
  const session = useSessionStore()
  const shell = useShellStore()
  const client = useQueryClient()
  if (typeof BroadcastChannel === 'undefined' || !getApiClient().workspace) return
  let channel: BroadcastChannel | null = null
  let lastBootstrap: ShellBootstrap | null = null

  function close() {
    const previous = channel
    if (!previous) return
    channel = null
    previous.onmessage = null
    previous.close()
  }

  provide(changes, (change) => channel?.postMessage({ company: session.activeCompanyId, change }))
  onScopeDispose(close)
  watch(() => session.queryScope, close, { flush: 'sync' })
  watch(
    [() => session.queryScope, () => shell.bootstrap],
    ([scope, bootstrap]) => {
      if (
        !bootstrap || !session.identity ||
        bootstrap.tenant.account_id !== session.activeAccountId ||
        bootstrap.context.company_id !== session.activeCompanyId ||
        bootstrap.context.active_role_id !== session.activeRoleId ||
        bootstrap.context.role_epoch !== session.sessionEpoch
      ) {
        close()
        return
      }
      // A context can retire even if the same company and role are selected again.
      if (bootstrap === lastBootstrap) return
      lastBootstrap = bootstrap
      if (channel) return
      try {
        const current = new BroadcastChannel('flexcrm.workspace.v1')
        channel = current
        current.onmessage = ({ data }) => {
          if (current !== channel || session.queryScope !== scope) return
          if (data?.company !== bootstrap.context.company_id || !isWorkspaceChange(data?.change)) return
          void invalidateWorkspace(client, [...scope, 'workspace'], data.change)
        }
      } catch {
        // Embedded clients can disable cross-tab communication. Polling still refreshes data.
      }
    },
    { immediate: true, flush: 'post' },
  )
}

export const useWorkspaceChanges = () => inject(changes, () => {})
