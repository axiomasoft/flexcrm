<script setup lang="ts">
import Conversation from './Conversation.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxBadge } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import { useListRoute } from '~/composables/useListRoute'
import { computed } from 'vue'
import { useQuery } from '@tanstack/vue-query'
import { useRoute, useRouter } from 'vue-router'
import { useMediaQuery } from '@vueuse/core'
import * as v from 'valibot'
import { ThreadsSchema, type Thread } from '~/core/contracts/workspace'
import { localDate, useWorkspace } from '~/composables/useWorkspace'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useShellStore } from '~/stores/shell.store'

const shell = useShellStore()
const panels = usePanelStackStore()
const route = useRoute(),
  router = useRouter()
const mobile = useMediaQuery('(max-width:767px)')
const { api, scope, error } = useWorkspace(null)
const { search } = useListRoute()
const tasksOnly = computed(() => route.path.startsWith('/messenger/tasks'))
const query = useQuery({
  queryKey: computed(() => [...scope.value, 'threads']),
  queryFn: async ({ signal }) => v.parse(ThreadsSchema, await api('threads', undefined, signal)),
  refetchOnWindowFocus: true,
  refetchInterval: 30000,
  retry: false,
})
const subjects = { company: 'Компания', project: 'Проект', task: 'Задача' }
const icons = { company: 'users', project: 'folder', task: 'check-square' }
const threads = computed(() => {
  const list = query.isError.value ? [] : (query.data.value?.threads ?? [])
  if (tasksOnly.value) return list.filter((t) => t.kind === 'task')
  const company = list.find((t) => t.kind === 'company')
  return company ? [company, ...list.filter((t) => t !== company)] : list
})
const matches = computed(() =>
  threads.value.filter((t) =>
    [t.title, t.preview].join(' ').toLowerCase().includes(search.value.trim().toLowerCase()),
  ),
)
const selected = computed(() =>
  route.query.chat
    ? threads.value.find((t) => t.id === route.query.chat)
    : mobile.value
      ? null
      : threads.value[0],
)
const hideList = computed(() => mobile.value && !!selected.value)
function open(t: Thread) {
  void router.push({ path: route.path, query: { ...route.query, chat: t.id } })
}
</script>

<template>
  <ShellSectionRail
    class="fx-work messenger"
    :tabs="shell.activeWorkspaceRail?.tabs ?? []"
    :active-tab-id="tasksOnly ? 'tasks' : 'chats'"
    :show-secondary-list="!hideList"
    :class="{ browsing: !hideList }"
    @select-tab="router.push($event.route)"
  >
    <template #list>
      <div class="stack pad">
        <div class="row">
          <h2 class="wide">{{ tasksOnly ? 'Задачи' : 'Мессенджер' }}</h2>
          <FxBadge :value="threads.length" type="info" show-zero />
        </div>
        <FxSearchInput
          v-model="search"
          label="Поиск бесед"
          :placeholder="tasksOnly ? 'Найти задачу' : 'Найти чат'"
        />
      </div>
      <div class="scroll threads">
        <FxButton
          text
          v-for="t in matches"
          :key="t.id"
          class="thread"
          :class="{ chosen: selected?.id === t.id }"
          @click="open(t)"
        >
          <span class="round" :class="t.kind"><FxIcon :name="icons[t.kind]" :size="21" /></span>
          <span class="info"
            ><strong class="clip">{{ t.title }}</strong>
            <small class="clip">{{ t.preview || 'Пока нет сообщений' }}</small>
            <small class="line"
              >{{ subjects[t.kind] }} <span v-if="t.at">· {{ localDate(t.at, true) }}</span></small
            >
          </span>
        </FxButton>
        <FxAlert v-if="error || query.error.value" type="error">
          {{ error || query.error.value?.message }}
        </FxAlert>
        <div v-else-if="!matches.length" class="empty">
          <span>{{
            query.isPending.value
              ? 'Загрузка…'
              : search
                ? 'Ничего не найдено'
                : 'Нет доступных бесед'
          }}</span>
          <NuxtLink v-if="tasksOnly" to="/work/tasks">Открыть задачи</NuxtLink>
        </div>
      </div>
    </template>
    <template v-if="selected">
      <header class="row pad">
        <FxButton
          v-if="mobile"
          quaternary
          circle
          aria-label="К списку"
          @click="router.push({ query: { ...route.query, chat: undefined } })"
        >
          <FxIcon name="back" />
        </FxButton>
        <div class="wide clip">
          <h2 class="clip">{{ selected.title }}</h2>
          <small>{{
            selected.kind === 'company' ? 'Все сотрудники компании' : subjects[selected.kind]
          }}</small>
        </div>
        <FxButton
          v-if="selected.kind !== 'company'"
          text
          type="primary"
          @click="panels.open({ kind: selected.kind, id: selected.id })"
        >
          Открыть <FxIcon name="open" :size="16" />
        </FxButton>
      </header>
      <Conversation :key="selected.id" :id="selected.id" :kind="selected.kind" />
    </template>
    <div v-else class="empty wide">
      <FxIcon name="messages" :size="44" />
      <h2>{{ route.query.chat ? 'Беседа недоступна' : 'Выберите беседу' }}</h2>
    </div>
  </ShellSectionRail>
</template>
<style scoped lang="scss">
.threads {
  padding: 0 9px 10px;
  @include fx-scrollbar;
}
.thread {
  justify-content: flex-start;
  border: 0;
  background: none;
  color: inherit;
  width: 100%;
  text-align: left;
  display: flex;
  align-items: center;
  gap: 11px;
  padding: 12px;
  cursor: pointer;
  border-radius: 12px;
  font: inherit;
}
.thread .round {
  border-radius: 50%;
  width: 43px;
  height: 43px;
}
.task {
  background: color-mix(in srgb, var(--color-status-success) 14%, transparent);
  color: var(--color-status-success);
}
.project {
  background: color-mix(in srgb, var(--color-status-warning) 14%, transparent);
  color: var(--color-status-warning);
}
.thread:hover {
  background: var(--color-shell-sidebar-hover);
}
.thread.chosen {
  background: var(--color-shell-sidebar-active);
}
.info {
  flex: 1;
  display: grid;
  min-width: 0;
  gap: 3px;
}
.line {
  font-size: 11px;
}
header {
  border-bottom: 1px solid var(--color-border);
}
@media (max-width: 767px) {
  .browsing :deep(.fx-rail-shell__list) {
    display: flex;
    flex: 1;
    width: auto;
    min-width: 0;
  }
  .browsing :deep(.fx-rail-shell__content) {
    display: none;
  }
}
</style>
