<script setup lang="ts">
import { computed, ref } from 'vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxFlex, FxSelect, FxTag, FxText } from '~/components/ui/controls'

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
}

const props = defineProps<{
  entries: DealTimelineEntry[]
  hasMore?: boolean
  busy?: boolean
}>()

const emit = defineEmits<{
  filterChange: [payload: { actionable: boolean | null; source: string | null }]
  loadMore: []
}>()

const actionableFilter = ref<string>('all')
const sourceFilter = ref<string>('all')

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

const visibleEntries = computed(() =>
  props.entries.filter((entry) => {
    if (actionableFilter.value === 'true' && !entry.actionable) return false
    if (actionableFilter.value === 'false' && entry.actionable) return false
    if (sourceFilter.value !== 'all' && entry.source_module !== sourceFilter.value) return false
    return true
  }),
)

function notifyFilter() {
  emit('filterChange', {
    actionable: actionableFilter.value === 'all' ? null : actionableFilter.value === 'true',
    source: sourceFilter.value === 'all' ? null : sourceFilter.value,
  })
}
</script>

<template>
  <FxSurface class="activity-timeline" data-testid="activity-timeline" padding="sm">
    <FxFlex justify="space-between" align="center" gap="sm">
      <FxText as="h3" size="sm" weight="semibold">Хронология и дела</FxText>
      <FxFlex gap="xs">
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

    <ul v-if="visibleEntries.length > 0" class="timeline-list" data-testid="timeline-entries">
      <li v-for="entry in visibleEntries" :key="entry.id" class="timeline-row">
        <FxFlex justify="space-between" align="center" gap="xs">
          <FxText size="sm" weight="medium">{{ entry.title || entry.entry_type }}</FxText>
          <FxFlex gap="xs" align="center">
            <FxTag v-if="entry.actionable" type="info">Дело</FxTag>
            <FxText size="xs" muted>{{ entry.source_module }}</FxText>
            <FxText size="xs" muted>{{ entry.occurred_at }}</FxText>
          </FxFlex>
        </FxFlex>
        <FxText v-if="entry.body" size="xs" muted>{{ entry.body }}</FxText>
      </li>
    </ul>
    <FxText v-else size="xs" muted>Событий по выбранному фильтру нет.</FxText>

    <FxButton v-if="hasMore" size="sm" variant="ghost" :disabled="busy" data-testid="timeline-load-more" @click="emit('loadMore')">
      Загрузить ещё
    </FxButton>
  </FxSurface>
</template>

<style scoped>
.activity-timeline {
  display: flex;
  flex-direction: column;
  gap: 8px;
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
  padding: 6px 8px;
  border-radius: 6px;
  border: 1px solid var(--fx-border, #d0d7de);
}
</style>
