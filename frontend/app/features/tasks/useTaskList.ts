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
  const view = field('view', 'list', ['list', 'deadlines', 'kanban', 'gantt'])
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
  const { state, error, errorStatus, isPending, isFetching, retry, can, name, project } = useWorkspace(() => ({
    view: 'tasks' as const,
    project: projectId.value || undefined,
    role: role.value,
    status: filter.value,
    sort: order.value || undefined,
    page: view.value === 'gantt' ? 1 : page.value,
    q: q.value,
  }))
  const tabs = computed(() => [
    { id: 'open', label: 'Активные', count: state.value?.counts?.open ?? 0 },
    { id: 'late', label: 'Просроченные', count: state.value?.counts?.late ?? 0 },
    { id: 'done', label: 'Завершённые', count: state.value?.counts?.done ?? 0 },
    { id: 'all', label: 'Все', count: state.value?.counts?.all ?? 0 },
  ])
  const rows = computed(() => state.value?.tasks ?? [])
  const activeProject = computed(() => (projectId.value ? project(projectId.value) : undefined))
  const hasActiveFilters = computed(() =>
    Boolean(search.value.trim() || projectId.value || role.value !== 'all' || filter.value !== 'open' || sort.value),
  )
  const onlyCompleted = computed(() =>
    filter.value === 'open' && state.value?.counts?.open === 0 && state.value.counts.done > 0,
  )
  function show(id: string, trigger?: HTMLElement) {
    void panels.open({ kind: 'task', id }, trigger)
  }
  function chooseProject(id: string | null) {
    void router.push({ query: { ...route.query, page: undefined, project: id || undefined }, hash: route.hash })
  }
  function resetFilters() {
    void router.replace({
      query: {
        ...route.query,
        q: undefined,
        project: undefined,
        role: undefined,
        status: undefined,
        sort: undefined,
        page: undefined,
      },
      hash: route.hash,
    })
  }

  return {
    state,
    error,
    errorStatus,
    isPending,
    isFetching,
    retry,
    can,
    name,
    project,
    activeProject,
    hasActiveFilters,
    onlyCompleted,
    creating,
    search,
    q,
    page,
    role,
    filter,
    view,
    sort,
    now,
    projectId,
    tabs,
    rows,
    show,
    chooseProject,
    resetFilters,
  }
}
