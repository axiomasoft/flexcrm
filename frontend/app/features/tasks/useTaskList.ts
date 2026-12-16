import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useIntervalFn } from '@vueuse/core'
import { useWorkspace } from '~/composables/useWorkspace'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useListRoute } from '~/composables/useListRoute'

export function useTaskList() {
  const { field, search, q, page } = useListRoute()
  const route = useRoute(),
    router = useRouter()
  const creating = ref(false)
  const panels = usePanelStackStore()
  const role = field('role', 'all', ['all', 'self', 'author'])
  const filter = field('status', 'open', ['open', 'late', 'done', 'all'])
  const order = field('sort', '', ['due'])
  const sort = computed({
    get: () => order.value === 'due',
    set: (enabled: boolean) => {
      order.value = enabled ? 'due' : ''
    },
  })
  const now = ref(Date.now())
  useIntervalFn(() => {
    now.value = Date.now()
  }, 30000)
  const projectId = computed(() =>
    typeof route.query.project === 'string' ? route.query.project : '',
  )
  const { state, error, can, name, project } = useWorkspace(() => ({
    view: 'tasks' as const,
    project: projectId.value || undefined,
    role: role.value,
    status: filter.value,
    sort: order.value || undefined,
    page: page.value,
    q: q.value,
  }))
  const tabs = computed(() => [
    { id: 'open', label: 'Активные', count: state.value?.counts?.open ?? 0 },
    { id: 'late', label: 'Просроченные', count: state.value?.counts?.late ?? 0 },
    { id: 'done', label: 'Завершённые', count: state.value?.counts?.done ?? 0 },
    { id: 'all', label: 'Все', count: state.value?.counts?.all ?? 0 },
  ])
  const rows = computed(() => state.value?.tasks ?? [])
  function show(id: string) {
    void panels.open({ kind: 'task', id })
  }
  function chooseProject(id: string | null) {
    void router.push({ query: { ...route.query, page: undefined, project: id || undefined } })
  }

  return {
    state,
    error,
    can,
    name,
    project,
    creating,
    search,
    page,
    role,
    filter,
    sort,
    now,
    projectId,
    tabs,
    rows,
    show,
    chooseProject,
  }
}
