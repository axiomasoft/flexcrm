<script setup lang="ts">
import { computed, useTemplateRef } from 'vue'
import {
  NAlert,
  NButton,
  NEmpty,
  NInput,
  NSelect,
  NSpin,
  NTable,
  NTag,
  NTabs,
  NTab,
  NBadge,
} from 'naive-ui'
import { closed, overdue, statuses } from './taskList'
import { useTaskList } from './composables/useTaskList'
import TaskForm from './TaskForm.vue'
const {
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
const statusTone = (status: string) =>
  status === 'done' ? 'success' : ['waiting', 'review'].includes(status) ? 'warning' : 'info'
function chooseProject(id: string | null) {
  void router.push({ query: { project: id || undefined } })
}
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
      <NTabs v-model:value="filter" type="line" size="small" class="task-tabs" :tabs-padding="4">
        <NTab v-for="tab in tabs" :key="tab.id" :name="tab.id">
          {{ tab.label }}
          <NBadge
            style="margin-left: 6px"
            :type="tab.id === 'late' && tab.items.length ? 'error' : 'default'"
            :value="tab.items.length"
            show-zero
          />
        </NTab>
      </NTabs>
      <NSelect
        v-model:value="role"
        aria-label="Моя роль в задаче"
        class="filter"
        :options="roleOptions"
      />
      <NSelect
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
    <NAlert v-if="error && !selected" type="error" role="alert">{{ error }}</NAlert>
    <NAlert v-else-if="route.query.task && state && !selected" type="warning"
      >Задача недоступна</NAlert
    >
    <div class="surface scroll">
      <NTable :bordered="false" :single-line="true" size="medium" style="white-space: nowrap">
        <thead>
          <tr>
            <th>Название</th>
            <th>Статус</th>
            <th>
              <NButton text type="primary" @click="sort = !sort">
                Крайний срок {{ sort ? '↑' : '↕' }}
              </NButton>
            </th>
            <th>Постановщик</th>
            <th>Исполнитель</th>
            <th>Проект</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="t in rows" :key="t.id">
            <td>
              <NButton text type="primary" class="title" @click="show(t.id)">
                <FxIcon
                  :name="closed(t) ? 'done' : t.priority === 3 ? 'flag' : 'dot'"
                  :class="{ late: t.priority === 3 && !closed(t) }"
                />{{ t.title }}
              </NButton>
            </td>
            <td>
              <NTag round :bordered="false" size="small" :type="statusTone(t.status)">{{
                statuses[t.status]
              }}</NTag>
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
      </NTable>
      <div v-if="!rows.length && !error" class="empty">
        <NSpin v-if="!state" />
        <NEmpty
          v-else
          :description="state.tasks.length ? 'Нет подходящих задач' : 'Задач пока нет'"
        >
          <template v-if="!state.tasks.length && can('tasks.task.create')" #extra>
            <NButton secondary type="primary" @click="creating = true">Новая задача</NButton>
          </template>
        </NEmpty>
      </div>
    </div>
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
    <FxSheet
      :show="detailsVisible"
      :width="980"
      :busy="busy"
      title="Задача"
      @close="show()"
      @after-leave="clearDetails"
    >
      <div v-if="selected" class="details">
        <div class="stack">
          <div class="row">
            <NTag round :bordered="false" :type="statusTone(selected.status)">{{
              statuses[selected.status]
            }}</NTag><small
              >{{ ['', 'Низкий', 'Обычный', 'Высокий'][selected.priority] }} приоритет</small
            >
          </div>
          <h2>{{ selected.title }}</h2>
          <p v-if="selected.description" class="body">{{ selected.description }}</p>
          <div>
            <small>Постановщик</small>
            <p>{{ name(selected.author_id) }}</p>
          </div>
          <div>
            <small>Исполнитель</small>
            <p>{{ name(selected.assignee_id) }}</p>
          </div>
          <div>
            <small>Крайний срок</small>
            <p :class="{ late: overdue(selected, +now) }">
              {{ localDate(selected.due_at, true) }}
            </p>
          </div>
          <div v-if="selected.project_id">
            <small>Проект</small>
            <p>
              <NuxtLink :to="'/work/projects?project=' + selected.project_id">{{
                project(selected.project_id)?.title
              }}</NuxtLink>
            </p>
          </div>
          <NInput
            v-if="rejecting"
            v-model:value="reason"
            type="textarea"
            placeholder="Что доработать?"
            :maxlength="2000"
            :autosize="{ minRows: 2, maxRows: 5 }"
          />
          <div class="row">
            <FxButton
              v-for="(action, i) in actions"
              :key="action.id"
              :type="i === 0 ? 'primary' : 'default'"
              :disabled="busy || (action.id === 'reject' && rejecting && !reason.trim())"
              @click="change(selected, action.id)"
              >{{ action.title }}</FxButton
            >
          </div>
          <NAlert type="error" v-if="error">{{ error }}</NAlert>
        </div>
        <div v-if="can('messenger.chats.read')" class="stack chat">
          <div class="row">
            <h3>Обсуждение</h3>
            <NuxtLink class="push" :to="'/messenger/tasks?chat=' + selected.id"
              >В мессенджер ↗</NuxtLink
            >
          </div>
          <FxConversation kind="task" :id="selected.id" :key="selected.id" />
        </div>
      </div>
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
.details {
  display: grid;
  grid-template-columns: 1fr 1.15fr;
  gap: 24px;
  overflow-wrap: anywhere;
}
.body {
  white-space: pre-wrap;
  max-height: 28vh;
  overflow: auto;
}
.chat {
  height: clamp(340px, 62vh, 640px);
}
.chat :deep(.conversation) {
  border-radius: 12px;
}
@media (max-width: 767px) {
  .details {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
