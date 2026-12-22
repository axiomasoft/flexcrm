<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxFlex, FxInput, FxSelect, FxTag, FxText } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'
import { newSalesIdempotencyKey } from './ClientPicker.vue'

export interface DealTimelineEntry {
  id: string
  occurred_at: string
  entry_type: string
  visibility_scope: string
  source_module: string
  source_ref_type?: string | null
  source_ref_id?: string | null
  title?: string | null
  body?: string | null
  actionable?: boolean
  status?: string | null
}

const props = withDefaults(
  defineProps<{
    entries: DealTimelineEntry[]
    hasMore?: boolean
    busy?: boolean
    loading?: boolean
    error?: string | null
    forbidden?: boolean
    canComplete?: boolean
    completingId?: string | null
    canAddNote?: boolean
    noteBusy?: boolean
    noteError?: string | null
    noteSuccessSeq?: number
  }>(),
  {
    hasMore: false,
    busy: false,
    loading: false,
    error: null,
    forbidden: false,
    canComplete: false,
    completingId: null,
    canAddNote: false,
    noteBusy: false,
    noteError: null,
    noteSuccessSeq: 0,
  },
)

const emit = defineEmits<{
  filterChange: [payload: { actionable: boolean | null; source: string | null }]
  loadMore: []
  retry: []
  completeActivity: [payload: { activityId: string; idempotencyKey: string }]
  createNote: [payload: { body: string; idempotencyKey: string }]
  createTask: []
  openEntry: [entry: DealTimelineEntry]
  quickAction: [kind: 'call' | 'meeting' | 'email']
}>()

const session = useSessionStore()

const actionableFilter = ref<string>('all')
const sourceFilter = ref<string>('all')
const noteBody = ref<string>('')
const noteIdempotencyKey = ref<string | null>(null)
const noteValidationError = ref<string | null>(null)
const completeKeys = ref<Record<string, string>>({})

const actionableOptions = [
  { value: 'all', label: 'Все события' },
  { value: 'true', label: 'Только дела и задачи' },
  { value: 'false', label: 'Только история' },
]

const sourceOptions = [
  { value: 'all', label: 'Все источники' },
  { value: 'crm', label: 'CRM' },
  { value: 'calendar', label: 'Календарь' },
  { value: 'tasks', label: 'Задачи' },
  { value: 'commerce', label: 'Предложения' },
]

const STATUS_LABELS: Record<string, string> = {
  planned: 'Запланировано',
  done: 'Выполнено',
  canceled: 'Отменено',
  missed: 'Пропущено',
}

const visibleEntries = computed(() =>
  props.entries.filter((entry) => {
    if (actionableFilter.value === 'true' && !entry.actionable) return false
    if (actionableFilter.value === 'false' && entry.actionable) return false
    if (sourceFilter.value !== 'all' && entry.source_module !== sourceFilter.value) return false
    return true
  }),
)

function statusLabel(status: string | null | undefined): string {
  if (!status) return ''
  return STATUS_LABELS[status] ?? status
}

function canCompleteEntry(entry: DealTimelineEntry): boolean {
  return (
    props.canComplete &&
    !props.forbidden &&
    Boolean(entry.actionable) &&
    entry.source_ref_type === 'activity' &&
    Boolean(entry.source_ref_id) &&
    entry.status !== 'done' &&
    entry.status !== 'canceled'
  )
}

function notifyFilter() {
  emit('filterChange', {
    actionable: actionableFilter.value === 'all' ? null : actionableFilter.value === 'true',
    source: sourceFilter.value === 'all' ? null : sourceFilter.value,
  })
}

function onNoteInput(value: string) {
  if (value !== noteBody.value) {
    noteIdempotencyKey.value = null
  }
  noteBody.value = value
  noteValidationError.value = null
}

function submitNote() {
  if (props.forbidden || !props.canAddNote || props.noteBusy || props.busy) return
  const trimmed = noteBody.value.trim()
  if (!trimmed) {
    noteValidationError.value = 'Введите текст заметки.'
    return
  }
  noteValidationError.value = null
  if (!noteIdempotencyKey.value) {
    noteIdempotencyKey.value = newSalesIdempotencyKey('timeline-note')
  }
  emit('createNote', {
    body: trimmed,
    idempotencyKey: noteIdempotencyKey.value,
  })
}

function onComplete(entry: DealTimelineEntry) {
  if (!canCompleteEntry(entry) || !entry.source_ref_id || props.busy || props.completingId === entry.source_ref_id) {
    return
  }
  const activityId = entry.source_ref_id
  if (!completeKeys.value[activityId]) {
    completeKeys.value[activityId] = newSalesIdempotencyKey('activity-done')
  }
  emit('completeActivity', {
    activityId,
    idempotencyKey: completeKeys.value[activityId],
  })
}

watch(
  () => props.noteSuccessSeq,
  (next, prev) => {
    if (next !== prev && next > 0) {
      noteBody.value = ''
      noteIdempotencyKey.value = null
      noteValidationError.value = null
    }
  },
)

watch(
  () => JSON.stringify(session.queryScope),
  () => {
    actionableFilter.value = 'all'
    sourceFilter.value = 'all'
    noteBody.value = ''
    noteIdempotencyKey.value = null
    noteValidationError.value = null
    completeKeys.value = {}
  },
)
</script>

<template>
  <FxSurface class="activity-timeline" data-testid="activity-timeline" :state="loading ? 'pending' : 'ready'">
    <FxFlex justify="space-between" align="center" gap="sm" wrap>
      <FxText as="h3" size="sm" weight="semibold">Хронология и дела</FxText>
      <FxFlex v-if="!forbidden" gap="xs" wrap>
        <FxSelect
          v-model:value="actionableFilter"
          :options="actionableOptions"
          data-testid="timeline-actionable-filter"
          @update:value="notifyFilter"
        />
        <FxSelect
          v-model:value="sourceFilter"
          :options="sourceOptions"
          data-testid="timeline-source-filter"
          @update:value="notifyFilter"
        />
      </FxFlex>
    </FxFlex>

    <FxAlert
      v-if="forbidden"
      type="error"
      title="Доступ к хронологии и делам запрещён (403)."
      data-testid="timeline-forbidden"
    >
      История событий, заметки и действия по делам скрыты.
    </FxAlert>

    <template v-else>
      <FxFlex v-if="canAddNote" gap="xs" wrap class="timeline-quick-actions" data-testid="timeline-quick-actions">
        <FxButton size="small" secondary :disabled="busy" data-testid="timeline-quick-task" @click="emit('createTask')">
          Задача
        </FxButton>
        <FxButton size="small" secondary :disabled="busy" data-testid="timeline-quick-call" @click="emit('quickAction', 'call')">
          Звонок
        </FxButton>
        <FxButton size="small" secondary :disabled="busy" data-testid="timeline-quick-meeting" @click="emit('quickAction', 'meeting')">
          Встреча
        </FxButton>
        <FxButton size="small" secondary :disabled="busy" data-testid="timeline-quick-email" @click="emit('quickAction', 'email')">
          Письмо
        </FxButton>
      </FxFlex>

      <div v-if="canAddNote" class="timeline-note-form" data-testid="timeline-note-form">
        <FxInput
          :value="noteBody"
          placeholder="Добавить заметку по сделке"
          :disabled="noteBusy || busy"
          data-testid="timeline-note-input"
          @update:value="onNoteInput"
        />
        <FxButton
          size="small"
          type="primary"
          :loading="noteBusy"
          :disabled="noteBusy || busy"
          data-testid="timeline-note-submit"
          @click="submitNote"
        >
          Сохранить заметку
        </FxButton>
      </div>
      <FxAlert v-if="noteValidationError" type="warning" :title="noteValidationError" data-testid="timeline-note-validation" />
      <FxAlert v-if="noteError" type="error" :title="noteError" data-testid="timeline-note-error" />

      <FxAlert
        v-if="error"
        type="error"
        :title="error"
        retry-label="Повторить"
        data-testid="timeline-error"
        @retry="emit('retry')"
      />

      <ul v-if="visibleEntries.length > 0" class="timeline-list" data-testid="timeline-entries">
        <li
          v-for="entry in visibleEntries"
          :key="entry.id"
          class="timeline-row"
          :data-entry-id="entry.id"
        >
          <FxFlex justify="space-between" align="center" gap="xs" wrap>
            <FxText size="sm" weight="medium">{{ entry.title || entry.entry_type }}</FxText>
            <FxFlex gap="xs" align="center" wrap>
              <FxTag v-if="entry.actionable" type="info" size="small">Дело</FxTag>
              <FxTag
                v-if="entry.status"
                :type="entry.status === 'done' ? 'success' : entry.status === 'missed' ? 'error' : 'default'"
                size="small"
              >
                {{ statusLabel(entry.status) }}
              </FxTag>
              <FxText size="xs" muted>{{ entry.source_module }}</FxText>
              <FxText size="xs" muted>{{ entry.occurred_at }}</FxText>
            </FxFlex>
          </FxFlex>
          <FxText v-if="entry.body" size="xs" muted>{{ entry.body }}</FxText>
          <FxFlex v-if="entry.source_ref_id || canCompleteEntry(entry)" gap="xs" class="timeline-row__actions">
            <FxButton
              v-if="entry.source_ref_id"
              size="small"
              quaternary
              :data-open-entry="entry.id"
              @click="emit('openEntry', entry)"
            >
              Открыть
            </FxButton>
            <FxButton
              v-if="canCompleteEntry(entry)"
              size="small"
              secondary
              type="success"
              :loading="completingId === entry.source_ref_id"
              :disabled="busy || completingId === entry.source_ref_id"
              :data-complete-activity="entry.source_ref_id"
              @click="onComplete(entry)"
            >
              Завершить
            </FxButton>
          </FxFlex>
        </li>
      </ul>
      <FxText v-else-if="!error" size="xs" muted>Событий по выбранному фильтру нет.</FxText>

      <FxButton
        v-if="hasMore"
        size="small"
        quaternary
        :disabled="busy"
        data-testid="timeline-load-more"
        @click="emit('loadMore')"
      >
        Загрузить ещё
      </FxButton>
    </template>
  </FxSurface>
</template>

<style scoped>
.activity-timeline {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: var(--spacing-sm, 12px);
}
.timeline-quick-actions {
  margin-top: 2px;
}
.timeline-note-form {
  display: flex;
  gap: 8px;
  align-items: center;
  flex-wrap: wrap;
}
.timeline-note-form > :first-child {
  flex: 1 1 200px;
}
.timeline-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.timeline-row {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 6px 8px;
  border-radius: 6px;
  border: 1px solid var(--fx-border, var(--color-border, #d0d7de));
}
.timeline-row__actions {
  margin-top: 2px;
}
</style>
