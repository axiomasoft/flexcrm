<script setup lang="ts">
import { NAlert, NButton, NCard, NEmpty, NFlex, NSpin, NText, NTag } from 'naive-ui'
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import * as v from 'valibot'
import { CreatedSchema } from '~/core/contracts/workspace'
import { useWorkspace } from '~/composables/useWorkspace'
import { useDriveLink } from '~/composables/useDriveLink'
import { useSheetContent } from '~/composables/useSheetContent'
const driveLink = useDriveLink()
const route = useRoute(),
  router = useRouter()
const { api, state, project, can, name, run, error, busy, refresh } = useWorkspace()
const creating = ref(false),
  search = ref('')
const items = computed(() =>
  state.value?.projects.filter((p) =>
    p.title.toLowerCase().includes(search.value.trim().toLowerCase()),
  ),
)
const {
  content: selected,
  visible,
  afterLeave,
} = useSheetContent(() => project(String(route.query.project ?? '')))
const counts = computed(() => {
  const map = new Map<string, number>()
  for (const task of state.value?.tasks ?? [])
    if (task.project_id) map.set(task.project_id, 1 + (map.get(task.project_id) ?? 0))
  return map
})
let createdProject: string | undefined
function create(title: string) {
  void run(async () => {
    const { id } = v.parse(CreatedSchema, await api('project', { title }))
    await refresh()
    createdProject = id
    creating.value = false
  })
}
function openCreatedProject() {
  if (!createdProject) return
  void router.push({ query: { project: createdProject } })
  createdProject = undefined
}
function assign(user: string, enabled: boolean) {
  void run(async () => {
    await api('member', { user, project: selected.value?.id, enabled })
    await refresh()
  })
}
</script>
<template>
  <section class="fx-work">
    <header class="bar">
      <h1>Проекты</h1>
      <NButton v-if="can('projects.project.create')" type="primary" @click="creating = true"
        ><template #icon><FxIcon name="plus" /></template>Создать проект</NButton
      >
      <FxSearchInput v-model="search" placeholder="Найти проект" />
    </header>
    <NAlert v-if="error && !creating && !selected" type="error" role="alert">{{ error }}</NAlert>
    <NSpin v-if="!state && !error" />
    <NCard v-else-if="!items?.length && !error"
      ><NEmpty :description="search ? 'Проект не найден' : 'Нет доступных проектов'"
        ><template #extra
          >В каждом проекте есть задачи, обсуждение и папка на диске компании.</template
        ></NEmpty
      ></NCard
    >
    <div class="cols">
      <NCard v-for="p in items" :key="p.id" hoverable>
        <template #header>
          <NButton
            text
            type="primary"
            class="project-name"
            @click="router.push({ query: { project: p.id } })"
          >
            <template #icon><FxIcon name="folder" /></template>
            <span class="clip">{{ p.title }}</span></NButton
          >
        </template>
        <NFlex vertical align="start">
          <NText depth="3">Руководитель · {{ name(p.owner_user_id) }}</NText>
          <NButton text @click="router.push({ query: { project: p.id } })"
            >Участники · {{ p.members.length }}</NButton
          >
        </NFlex>
        <template #footer
          ><NFlex :size="18">
            <NuxtLink :to="'/work/tasks?project=' + p.id"
              >Задачи · {{ counts.get(p.id) ?? 0 }}</NuxtLink
            >
            <NuxtLink v-if="can('messenger.chats.read')" :to="'/messenger/chats?chat=' + p.id"
              >Чат</NuxtLink
            >
            <NuxtLink v-if="can('files.objects.read')" :to="driveLink(p.drive_id)">Папка</NuxtLink>
          </NFlex></template
        >
      </NCard>
    </div>
    <FxNameModal
      :show="creating"
      title="Новый проект"
      label="Название проекта"
      placeholder="Например, открытие филиала"
      :limit="140"
      :busy="busy"
      :error="error"
      @close="creating = false"
      @submit="create"
      @after-leave="openCreatedProject"
    >
      Доступ получат руководитель, участники и сотрудники с доступом ко всем проектам.
    </FxNameModal>
    <FxSheet
      :show="visible"
      :title="selected?.title ?? ''"
      :busy="busy"
      :width="560"
      @close="router.push({ query: {} })"
      @after-leave="afterLeave"
    >
      <template v-if="selected">
        <NFlex :size="18">
          <NuxtLink :to="'/work/tasks?project=' + selected.id">Задачи</NuxtLink>
          <NuxtLink v-if="can('messenger.chats.read')" :to="'/messenger/chats?chat=' + selected.id"
            >Чат проекта</NuxtLink
          >
          <NuxtLink v-if="can('files.objects.read')" :to="driveLink(selected.drive_id)"
            >Открыть папку</NuxtLink
          >
        </NFlex>
        <h3>Участники проекта</h3>
        <NText depth="3"
          >Участие открывает задачи, чат и файлы этого проекта. Доступ ко всем проектам задаётся
          отдельно в разделе «Доступ и роли».</NText
        >
        <template v-for="u in state?.users" :key="u.id">
          <div v-if="selected.members.includes(u.id) || can('projects.member.manage')" class="row">
            <FxAvatar :name="u.name" /><span class="wide">{{ u.name }}</span>
            <NTag v-if="u.id === selected.owner_user_id" round size="small">Руководитель</NTag>
            <NButton
              v-else-if="can('projects.member.manage')"
              size="small"
              :disabled="busy"
              @click="assign(u.id, !selected.members.includes(u.id))"
              >{{ selected.members.includes(u.id) ? 'Убрать' : 'Добавить' }}</NButton
            >
          </div></template
        >
        <NAlert v-if="error" type="error">{{ error }}</NAlert>
      </template>
    </FxSheet>
  </section>
</template>
<style scoped>
.project-name {
  max-width: 100%;
  font-size: 17px;
  font-weight: 600;
}
.project-name :deep(.n-button__content) {
  min-width: 0;
}
</style>
