import { computed, ref } from 'vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import * as v from 'valibot'
import { getApiClient } from '~/core/api/clientSingleton'
import { WorkspaceSchema } from '~/core/contracts/workspace'
import { useSessionStore } from '~/stores/session.store'

export function useWorkspace() {
  const session = useSessionStore()
  const client = useQueryClient()
  const busy = ref(false)
  const failure = ref('')
  const scope = computed(() => [
    'workspace',
    session.identity?.id,
    session.activeAccountId,
    session.activeCompanyId,
    session.activeRoleId,
    session.sessionEpoch,
  ])
  async function api(action = '', data?: unknown) {
    const transport = getApiClient()
    if (!transport.workspace) throw new Error('Для работы с данными подключите API FlexCRM.')
    return transport.workspace(session.contextHeaders, action, data)
  }
  const query = useQuery({
    queryKey: computed(() => [...scope.value, 'directory']),
    queryFn: async () => v.parse(WorkspaceSchema, await api()),
    staleTime: 0,
    retry: false,
    refetchOnWindowFocus: true,
    refetchInterval: 30000,
  })
  const state = computed(() => (query.isError.value ? undefined : query.data.value))
  const error = computed(() => failure.value || query.error.value?.message || '')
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
  const refresh = () => client.invalidateQueries({ queryKey: scope.value })
  return { state, scope, can, api, name, project, busy, error, run, refresh }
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
