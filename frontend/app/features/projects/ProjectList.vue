<script setup lang="ts">
import { FxCard, FxEmpty, FxFlex, FxSpin, FxText } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { computed, ref } from 'vue'
import { usePanelStackStore } from '~/stores/panelStack.store'
import * as v from 'valibot'
import { CreatedSchema } from '~/core/contracts/workspace'
import { useWorkspace } from '~/composables/useWorkspace'
import { useListRoute } from '~/composables/useListRoute'
import { useDriveLink } from '~/composables/useDriveLink'

const driveLink = useDriveLink()
const panels = usePanelStackStore()
const { search, page, q } = useListRoute()
const { api, state, can, name, run, error, busy, refresh } = useWorkspace(
  () => ({ view: 'projects', q: q.value, page: page.value }) as const,
)
const creating = ref(false)
const items = computed(() => state.value?.projects)
let createdProject: string | undefined
function create(title: string) {
  void run(async () => {
    const { id } = v.parse(CreatedSchema, await api('project', { title }))
    await refresh('project')
    createdProject = id
    creating.value = false
  })
}
function openCreatedProject() {
  if (!createdProject) return
  void panels.open({ kind: 'project', id: createdProject })
  createdProject = undefined
}
</script>
<template>
  <section class="fx-work">
    <header class="bar">
      <h1>Проекты</h1>
      <FxButton v-if="can('projects.project.create')" type="primary" @click="creating = true"
        ><template #icon><FxIcon name="plus" /></template>Создать проект</FxButton
      >
      <FxSearchInput v-model="search" placeholder="Найти проект" />
    </header>
    <FxAlert v-if="error && !creating" type="error" role="alert">{{ error }}</FxAlert>
    <FxSpin v-if="!state && !error" />
    <FxCard v-else-if="!items?.length && !error"
      ><FxEmpty :description="search ? 'Проект не найден' : 'Нет доступных проектов'"
        ><template #extra
          >В каждом проекте есть задачи, обсуждение и папка на диске компании.</template
        ></FxEmpty
      ></FxCard
    >
    <div class="cols">
      <FxCard v-for="p in items" :key="p.id" hoverable>
        <template #header>
          <FxButton
            text
            type="primary"
            class="project-name"
            :data-panel-trigger="`project:${p.id}:title`"
            @click="panels.open({ kind: 'project', id: p.id }, $event.currentTarget as HTMLElement)"
          >
            <template #icon><FxIcon name="folder" /></template>
            <span class="clip">{{ p.title }}</span></FxButton
          >
        </template>
        <FxFlex vertical align="start">
          <FxText depth="3">Руководитель · {{ name(p.owner_user_id) }}</FxText>
          <FxButton
            text
            :data-panel-trigger="`project:${p.id}:members`"
            @click="panels.open({ kind: 'project', id: p.id }, $event.currentTarget as HTMLElement)"
            >Участники · {{ p.member_count ?? 0 }}</FxButton
          >
        </FxFlex>
        <template #footer
          ><FxFlex :size="18">
            <NuxtLink :to="'/work/tasks?project=' + p.id"
              >Задачи · {{ p.task_count ?? 0 }}</NuxtLink
            >
            <NuxtLink v-if="can('messenger.chats.read')" :to="'/messenger/chats?chat=' + p.id"
              >Чат</NuxtLink
            >
            <NuxtLink v-if="can('files.objects.read')" :to="driveLink(p.drive_id)">Папка</NuxtLink>
          </FxFlex></template
        >
      </FxCard>
    </div>
    <FxPager v-model="page" :total="state?.total" :size="state?.size" />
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
