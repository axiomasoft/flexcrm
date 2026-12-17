<script setup lang="ts">
import { computed, defineAsyncComponent, useTemplateRef } from 'vue'
import {
  FxEmpty,
  FxSelect,
  FxSpin,
  FxTable,
  FxTag,
  FxTabs,
  FxTab,
  FxBadge,
} from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { closed, overdue, statuses, statusTone } from './taskList'
import { useTaskList } from './useTaskList'

const TaskForm = defineAsyncComponent(() => import('./TaskForm.vue'))

const {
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
} = useTaskList()
const taskForm = useTemplateRef<InstanceType<typeof TaskForm>>('taskForm')
let createdTask: string | undefined
function finishCreation(id?: string) {
  createdTask = id
  creating.value = false
}
function openCreatedTask() {
  if (!createdTask) return
  show(createdTask)
  createdTask = undefined
}
const roleOptions = [
  { label: 'Все роли', value: 'all' },
  { label: 'Делаю', value: 'self' },
  { label: 'Поручил', value: 'author' },
]
const projectOptions = computed(() =>
  state.value?.projects.map((p) => ({ value: p.id, label: p.title })),
)
</script>
<template>
  <section class="fx-work">
    <header class="bar">
      <h1>Задачи</h1>
      <FxButton v-if="can('tasks.task.create')" type="primary" @click="creating = true"
        ><template #icon><FxIcon name="plus" /></template>Создать</FxButton
      >
      <FxSearchInput v-model="search" placeholder="Поиск по задачам" />
    </header>
    <div class="tools">
      <FxTabs v-model:value="filter" type="line" size="small" class="task-tabs" :tabs-padding="4">
        <FxTab v-for="tab in tabs" :key="tab.id" :name="tab.id">
          {{ tab.label }}
          <FxBadge
            style="margin-left: 6px"
            :type="tab.id === 'late' && tab.count ? 'error' : 'default'"
            :value="tab.count"
            show-zero
          />
        </FxTab>
      </FxTabs>
      <FxSelect
        v-model:value="role"
        aria-label="Моя роль в задаче"
        class="filter"
        :options="roleOptions"
      />
      <FxSelect
        :value="projectId || null"
        placeholder="Все проекты"
        aria-label="Проект"
        clearable
        filterable
        class="filter"
        :options="projectOptions"
        @update:value="chooseProject"
      />
    </div>
    <FxAlert v-if="error" type="error" role="alert">{{ error }}</FxAlert>
    <div class="surface scroll">
      <FxTable :bordered="false" :single-line="true" size="medium" style="white-space: nowrap">
        <thead>
          <tr>
            <th>Название</th>
            <th>Статус</th>
            <th>
              <FxButton text type="primary" @click="sort = !sort">
                Крайний срок {{ sort ? '↑' : '↕' }}
              </FxButton>
            </th>
            <th>Постановщик</th>
            <th>Исполнитель</th>
            <th>Проект</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="t in rows" :key="t.id">
            <td>
              <FxButton text type="primary" class="title" :data-panel-trigger="`task:${t.id}`" @click="show(t.id)">
                <FxIcon
                  :name="closed(t) ? 'done' : t.priority === 3 ? 'flag' : 'dot'"
                  :class="{ late: t.priority === 3 && !closed(t) }"
                />{{ t.title }}
              </FxButton>
            </td>
            <td>
              <FxTag round :bordered="false" size="small" :type="statusTone(t.status)">{{
                statuses[t.status]
              }}</FxTag>
            </td>
            <td :class="{ late: overdue(t, +now) }">{{ localDate(t.due_at, true) }}</td>
            <td>{{ name(t.author_id) }}</td>
            <td>
              <div class="row">
                <FxAvatar :name="name(t.assignee_id)" :size="26" />{{ name(t.assignee_id) }}
              </div>
            </td>
            <td>{{ project(t.project_id)?.title || '—' }}</td>
          </tr>
        </tbody>
      </FxTable>
      <div v-if="!rows.length && !error" class="empty">
        <FxSpin v-if="!state" />
        <FxEmpty
          v-else
          :description="
            search || projectId || role !== 'all' || filter !== 'open' || state.counts?.all
              ? 'Нет подходящих задач'
              : 'Задач пока нет'
          "
        >
          <template v-if="!state.tasks.length && can('tasks.task.create')" #extra>
            <FxButton secondary type="primary" @click="creating = true">Новая задача</FxButton>
          </template>
        </FxEmpty>
      </div>
    </div>
    <FxPager v-model="page" :total="state?.total" :size="state?.size" />
    <FxSheet
      :show="creating"
      title="Новая задача"
      :width="660"
      :busy="taskForm?.busy"
      @close="finishCreation()"
      @after-leave="openCreatedTask"
    >
      <TaskForm
        ref="taskForm"
        :project-id="projectId"
        @close="finishCreation()"
        @created="finishCreation"
      />
    </FxSheet>
  </section>
</template>
<style scoped lang="scss">
.title {
  display: flex;
  align-items: center;
  gap: 10px;
  font-weight: 550;
  white-space: normal;
  min-width: 180px;
  max-width: 480px;
  overflow-wrap: anywhere;
}
.late {
  color: var(--color-status-error);
}
.task-tabs {
  flex: 1;
  min-width: min(410px, 100%);
}
.filter {
  width: 170px;
}
.title :deep(.n-button__content) {
  white-space: normal;
  text-align: left;
  gap: 8px;
}
@media (max-width: 767px) {
  .filter {
    flex: 1;
    min-width: 120px;
  }
}
</style>
