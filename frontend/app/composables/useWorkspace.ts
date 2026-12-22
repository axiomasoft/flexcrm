import { computed, onScopeDispose, ref, toValue, type MaybeRefOrGetter } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import * as v from 'valibot'
import { unavailable } from '~/core/api/cellTransport'
import { getApiClient } from '~/core/api/clientSingleton'
import { useWorkspaceChanges } from './useWorkspaceChanges'
import { invalidateWorkspace, type WorkspaceChange } from '~/core/api/workspaceChanges'
import { ApiError } from '~/core/contracts/problem.contracts'
import { type Workspace, type WorkspaceView, WorkspaceSchema } from '~/core/contracts/workspace'
import { useSessionStore } from '~/stores/session.store'

class InvalidWorkspaceError extends Error {}

export function useWorkspace(view: MaybeRefOrGetter<WorkspaceView> | null) {
  const available = !!getApiClient().workspace
  const notify = useWorkspaceChanges()
  const request = computed(() => toValue(view))
  const session = useSessionStore()
  const client = useQueryClient()
  const busy = ref(false)
  const failure = ref('')
  const scope = computed(() => [...session.queryScope, 'workspace'] as const)
  const owner = session.contextEpoch
  let disposed = false
  onScopeDispose(() => {
    disposed = true
  })

  function assertCurrent() {
    if (disposed || owner !== session.contextEpoch) throw new Error('Рабочая область изменилась')
  }

  async function api(action = '', data?: unknown, signal?: AbortSignal) {
    // A query may outlive one of several observers. Mutations belong to this screen.
    if (!signal) assertCurrent()
    const transport = getApiClient()
    if (!transport.workspace) throw unavailable()
    const result = await transport.workspace(session.contextHeaders, action, data, signal)
    if (!signal) assertCurrent()
    return result
  }
  const query = useQuery({
    enabled: available && view !== null,
    queryKey: computed(() => [...scope.value, request.value?.view, request.value] as const),
    queryFn: async ({ signal, queryKey }) => {
      const params = queryKey[queryKey.length - 1] as WorkspaceView
      const result = v.parse(WorkspaceSchema, await api('view', params, signal))
      if (
        result.company !== session.activeCompanyId ||
        (params.view === 'tasks' && !result.counts) ||
        (['tasks', 'projects'].includes(params.view) &&
          (result.total === undefined || !result.size))
      ) {
        throw new InvalidWorkspaceError('Получены некорректные данные рабочей области')
      }
      return result
    },
    staleTime: 15000,
    gcTime: 60000,
    retry: false,
    refetchOnWindowFocus: true,
    refetchOnReconnect: 'always',
    refetchInterval: 60000,
  })
  const state = computed<Workspace | undefined>((previous) => {
    if (!available) return
    const data = query.data.value
    if (request.value?.view !== 'task') return query.isError.value ? undefined : data
    const issue = query.error.value
    if (!issue) return data
    // Only keep the already visible task during a transient refetch failure.
    // A denied or invalid response breaks continuity even if the cache retains data.
    if (data !== previous || data?.company !== session.activeCompanyId) return
    if (issue instanceof InvalidWorkspaceError || v.isValiError(issue)) return
    const status = typeof issue === 'object' && 'status' in issue ? issue.status : null
    if (typeof status === 'number' && status < 500 && ![408, 409, 429].includes(status)) return
    return data
  })
  const error = computed(() =>
    available ? failure.value || query.error.value?.message || '' : unavailable().message,
  )
  const errorStatus = computed(() =>
    query.error.value instanceof ApiError ? query.error.value.status : null,
  )
  const isPending = computed(() => available && view !== null && query.isPending.value)
  const isFetching = computed(() => available && view !== null && query.isFetching.value)
  const retry = () => query.refetch()
  const can = (permission: string) =>
    permission === 'tasks.task.submit'
      ? !!state.value?.task_submit
      : (state.value?.permissions.includes(permission) ?? false)
  const names = computed(() => new Map(state.value?.users.map((u) => [u.id, u.name])))
  const projects = computed(() => new Map(state.value?.projects.map((p) => [p.id, p])))
  const name = (id: string) => names.value.get(id) ?? 'Сотрудник'
  const project = (id: string | null) => (id === null ? undefined : projects.value.get(id))
  async function run(work: () => Promise<void>) {
    if (busy.value) return
    busy.value = true
    failure.value = ''
    try {
      await work()
    } catch (e) {
      failure.value = e instanceof Error ? e.message : 'Не удалось выполнить действие'
    } finally {
      busy.value = false
    }
  }
  async function refresh(change: WorkspaceChange) {
    assertCurrent()
    notify(change)
    await invalidateWorkspace(client, scope.value, change)
    assertCurrent()
  }
  return { state, scope, can, api, name, project, busy, error, errorStatus, isPending, isFetching, retry, run, refresh, notify }
}

export function localDate(value: string | null, time = false) {
  if (!value) return '—'
  const date = new Date(
    value.includes('T')
      ? value
      : value.replace(' ', 'T') + (/(Z|[+-]\d\d(:\d\d)?)$/.test(value) ? '' : 'Z'),
  )
  return date.toLocaleString('ru-RU', {
    day: 'numeric',
    month: 'short',
    ...(time ? { hour: '2-digit', minute: '2-digit' } : {}),
  })
}
