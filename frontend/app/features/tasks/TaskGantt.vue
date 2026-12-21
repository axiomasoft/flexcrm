<script setup lang="ts">
import { computed, ref } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxBadge, FxEmpty, FxSelect, FxSpin, FxTable, FxTag } from '~/components/ui/controls'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable } from '~/core/api/cellTransport'
import { useSessionStore } from '~/stores/session.store'

export interface GanttTaskRow {
  id: string
  title: string
  status: string
  planned_start_at: string | null
  estimated_seconds: number | null
  due_at: string | null
  version: number
  has_hidden_predecessor: boolean
  recurrence_rule_id?: string | null
  occurrence_key?: string | null
  recurrence_detached?: boolean
}

export interface GanttDependencyEdge {
  id: string
  predecessor_task_id: string
  successor_task_id: string
  dependency_type: 'FS' | 'SS' | 'FF' | 'SF'
  lag_minutes: number
}

export interface ScheduleImpact {
  task_id: string
  previous_planned_start_at: string | null
  planned_start_at: string
  planned_end_at: string
  estimated_seconds: number
  due_at: string | null
  version: number
}

const props = withDefaults(
  defineProps<{
    projectId?: string
    zone?: string
    bulkShiftEnabled?: boolean
    items?: GanttTaskRow[]
    dependencies?: GanttDependencyEdge[]
  }>(),
  {
    projectId: '',
    zone: 'Europe/Moscow',
    bulkShiftEnabled: true,
    items: () => [],
    dependencies: () => [],
  },
)

const emit = defineEmits<{
  applied: [updated: ScheduleImpact[]]
  close: []
}>()

const session = useSessionStore()
const loading = ref(false)
const error = ref<string | null>(null)
const selectedZone = ref(props.zone)
const previewImpacts = ref<ScheduleImpact[]>([])
const planToken = ref<string | null>(null)
const previewVersions = ref<Record<string, number>>({})
const activeTaskId = ref<string | null>(null)

const zoneOptions = [
  { label: 'Europe/Moscow (MSK)', value: 'Europe/Moscow' },
  { label: 'UTC', value: 'UTC' },
]

const dependencyBySuccessor = computed(() => {
  const map = new Map<string, GanttDependencyEdge[]>()
  for (const dep of props.dependencies) {
    const list = map.get(dep.successor_task_id) ?? []
    list.push(dep)
    map.set(dep.successor_task_id, list)
  }
  return map
})

async function requestPreview(task: GanttTaskRow, plannedStartAt: string, estimatedSeconds: number) {
  if (!props.bulkShiftEnabled || task.has_hidden_predecessor) return
  error.value = null
  loading.value = true
  try {
    const call = getApiClient().call
    if (!call) throw unavailable()
    const res = await call(
      'tasks.schedule.preview',
      {
        taskId: task.id,
        change: { plannedStartAt, estimatedSeconds },
        zone: selectedZone.value,
      },
      session.contextHeaders,
    )
    activeTaskId.value = task.id
    previewImpacts.value = res.impacts ?? []
    planToken.value = res.planToken ?? null
    previewVersions.value = res.versions ?? {}
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'Не удалось рассчитать перенос расписания.'
    previewImpacts.value = []
    planToken.value = null
  } finally {
    loading.value = false
  }
}

async function confirmApply() {
  if (!props.bulkShiftEnabled || !activeTaskId.value || !planToken.value) return
  error.value = null
  loading.value = true
  try {
    const call = getApiClient().call
    if (!call) throw unavailable()
    const res = await call(
      'tasks.schedule.apply',
      {
        id: activeTaskId.value,
        planToken: planToken.value,
        expectedVersions: previewVersions.value,
      },
      {
        ...session.contextHeaders,
        idempotencyKey: crypto.randomUUID(),
      },
    )
    const updated: ScheduleImpact[] = res.updated ?? []
    previewImpacts.value = []
    planToken.value = null
    activeTaskId.value = null
    emit('applied', updated)
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'Конфликт версий или графа зависимостей. Повторите предпросмотр.'
  } finally {
    loading.value = false
  }
}

function cancelPreview() {
  previewImpacts.value = []
  planToken.value = null
  activeTaskId.value = null
  error.value = null
}

defineExpose({ requestPreview, confirmApply, cancelPreview })
</script>

<template>
  <section class="task-gantt" data-testid="task-gantt" @keydown.escape="emit('close')">
    <header class="task-gantt__toolbar">
      <FxSelect v-model:value="selectedZone" :options="zoneOptions" size="small" />
      <FxTag v-if="!bulkShiftEnabled" type="warning">Только чтение зависимостей</FxTag>
    </header>

    <FxAlert v-if="error" type="error" :title="error" />
    <FxSpin :show="loading">
      <FxEmpty v-if="!items.length" description="Нет задач в выбранном окне Ганта" />
      <FxTable v-else size="small" data-testid="task-gantt-table">
        <thead>
          <tr>
            <th>Задача</th>
            <th>План (старт)</th>
            <th>Оценка (ч)</th>
            <th>Срок (due_at)</th>
            <th>Связи</th>
            <th>Действия</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in items" :key="row.id" :data-gantt-task="row.id">
            <td>
              {{ row.title }}
              <FxBadge v-if="row.recurrence_detached" value="отделена" />
            </td>
            <td>{{ row.planned_start_at ?? '—' }}</td>
            <td>{{ row.estimated_seconds != null ? Math.round(row.estimated_seconds / 3600) : '—' }}</td>
            <td>{{ row.due_at ?? '—' }}</td>
            <td>
              <FxTag v-if="row.has_hidden_predecessor" type="warning">Скрытый предшественник</FxTag>
              <FxTag
                v-for="dep in dependencyBySuccessor.get(row.id) ?? []"
                :key="dep.id"
                size="small"
              >
                {{ dep.dependency_type }} {{ dep.lag_minutes ? `+${dep.lag_minutes}м` : '' }}
              </FxTag>
            </td>
            <td>
              <FxButton
                v-if="bulkShiftEnabled && !row.has_hidden_predecessor"
                size="tiny"
                @click="requestPreview(row, row.planned_start_at ?? new Date().toISOString(), row.estimated_seconds ?? 3600)"
              >
                Предпросмотр
              </FxButton>
            </td>
          </tr>
        </tbody>
      </FxTable>
    </FxSpin>

    <div v-if="previewImpacts.length" class="task-gantt__preview" data-testid="task-gantt-preview">
      <h4>Предпросмотр влияния ({{ previewImpacts.length }})</h4>
      <ul>
        <li v-for="impact in previewImpacts" :key="impact.task_id">
          {{ impact.task_id }}: {{ impact.planned_start_at }} → {{ impact.planned_end_at }} (due_at: {{ impact.due_at ?? '—' }})
        </li>
      </ul>
      <FxButton type="primary" size="small" @click="confirmApply">Применить план</FxButton>
      <FxButton size="small" @click="cancelPreview">Отмена</FxButton>
    </div>
  </section>
</template>
