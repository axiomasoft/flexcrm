import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useIntervalFn } from '@vueuse/core'
import type { Task } from '~/core/contracts/workspace'
import { localDate, useWorkspace } from '~/composables/useWorkspace'
import { useSheetContent } from '~/composables/useSheetContent'
import { closed, overdue, taskActions } from '../taskList'

export function useTaskList() {
  const { api, state, run, error, busy, can, name, project, refresh } = useWorkspace()
  const route = useRoute(),
    router = useRouter()
  const creating = ref(false)
  const search = ref(''),
    role = ref('all'),
    filter = ref('open'),
    sort = ref(false),
    reason = ref(''),
    rejecting = ref(false)
  const now = ref(Date.now())
  useIntervalFn(() => {
    now.value = Date.now()
  }, 30000)
  const projectId = computed(() => String(route.query.project || ''))
  const {
    content: selected,
    visible: detailsVisible,
    afterLeave,
  } = useSheetContent(() => state.value?.tasks.find((t) => t.id === route.query.task))
  const visible = computed(() =>
    (state.value?.tasks ?? []).filter((t) => {
      if (projectId.value && t.project_id !== projectId.value) return false
      if (role.value === 'self' && t.assignee_id !== state.value?.actor) return false
      if (role.value === 'author' && t.author_id !== state.value?.actor) return false
      return [t.title, t.description, name(t.assignee_id), project(t.project_id)?.title]
        .join(' ')
        .toLowerCase()
        .includes(search.value.trim().toLowerCase())
    }),
  )
  const tabs = computed(() => [
    { id: 'open', label: 'Активные', items: visible.value.filter((t) => !closed(t)) },
    {
      id: 'late',
      label: 'Просроченные',
      items: visible.value.filter((t) => overdue(t, +now.value)),
    },
    { id: 'done', label: 'Завершённые', items: visible.value.filter(closed) },
    { id: 'all', label: 'Все', items: visible.value },
  ])
  const rows = computed(() => {
    const list = tabs.value.find((x) => x.id === filter.value)?.items ?? []
    return sort.value
      ? [...list].sort((a, b) => (a.due_at || 'z').localeCompare(b.due_at || 'z'))
      : list
  })
  const actions = computed(() =>
    selected.value && state.value ? taskActions(selected.value, state.value.actor, can) : [],
  )
  function show(id?: string) {
    void router.push({ query: { ...route.query, task: id } })
  }
  function clearDetails() {
    afterLeave()
    rejecting.value = false
    reason.value = ''
  }
  function change(t: Task, action: string) {
    if (action === 'reject' && !rejecting.value) {
      rejecting.value = true
      return
    }
    void run(async () => {
      await api('transition', {
        id: t.id,
        version: t.version,
        action,
        reason: reason.value || null,
      })
      rejecting.value = false
      reason.value = ''
      await refresh()
    })
  }

  return {
    state,
    error,
    busy,
    can,
    name,
    project,
    route,
    router,
    creating,
    search,
    role,
    filter,
    sort,
    reason,
    rejecting,
    now,
    projectId,
    selected,
    detailsVisible,
    clearDetails,
    tabs,
    rows,
    actions,
    show,
    change,
  }
}
