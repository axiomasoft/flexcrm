<script setup lang="ts">
import { computed, onScopeDispose } from 'vue'
import { FxFlex, FxSpin, FxTag, FxText } from '~/components/ui/controls'
import { useDriveLink } from '~/composables/useDriveLink'
import { useWorkspace } from '~/composables/useWorkspace'
import type { PanelProps } from '~/core/contracts/panel'
import { usePanelStackStore } from '~/stores/panelStack.store'

const props = defineProps<PanelProps>()
const emit = defineEmits<{ close: []; afterLeave: [] }>()
const { api, state, project, can, run, error, busy, refresh } = useWorkspace(
  () => ({ view: 'project', id: props.id }) as const,
)
const driveLink = useDriveLink()
const selected = computed(() => project(props.id))
const members = computed(() => new Set(selected.value?.members))
const panels = usePanelStackStore()
onScopeDispose(panels.beforeClose({ kind: 'project', id: props.id }, () => !busy.value))

function assign(user: string, enabled: boolean) {
  void run(async () => {
    await api('member', { user, project: props.id, enabled })
    await refresh('access')
  })
}
</script>

<template>
  <FxSheet
    :show="show"
    :title="selected?.title ?? 'Проект'"
    :busy="busy"
    :width="560"
    @close="emit('close')"
    @after-leave="emit('afterLeave')"
  >
    <template v-if="selected">
      <FxFlex :size="18">
        <NuxtLink :to="'/work/tasks?project=' + selected.id">Задачи</NuxtLink>
        <NuxtLink v-if="can('messenger.chats.read')" :to="'/messenger/chats?chat=' + selected.id"
          >Чат проекта</NuxtLink
        >
        <NuxtLink v-if="can('files.objects.read')" :to="driveLink(selected.drive_id)"
          >Открыть папку</NuxtLink
        >
      </FxFlex>
      <h3>Участники проекта</h3>
      <FxText depth="3"
        >Участие открывает задачи, чат и файлы этого проекта. Доступ ко всем проектам задаётся
        отдельно в разделе «Доступ и роли».</FxText
      >
      <template v-for="u in state?.users" :key="u.id">
        <div v-if="members.has(u.id) || can('projects.member.manage')" class="row">
          <FxAvatar :name="u.name" /><span class="wide">{{ u.name }}</span>
          <FxTag v-if="u.id === selected.owner_user_id" round size="small">Руководитель</FxTag>
          <FxButton
            v-else-if="can('projects.member.manage')"
            size="small"
            :disabled="busy"
            @click="assign(u.id, !members.has(u.id))"
            >{{ members.has(u.id) ? 'Убрать' : 'Добавить' }}</FxButton
          >
        </div></template
      >
      <FxAlert v-if="error" type="error">{{ error }}</FxAlert>
    </template>
    <FxAlert v-else-if="error || state" type="warning">{{ error || 'Проект недоступен' }}</FxAlert>
    <FxSpin v-else />
  </FxSheet>
</template>
