<script setup lang="ts">
import { computed, onScopeDispose, ref, watch } from 'vue'
import { FxCard, FxEmpty, FxFlex, FxSelect, FxSpin, FxTag, FxText } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { useListRoute } from '~/composables/useListRoute'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable, type CellResult } from '~/core/api/cellTransport'
import { ApiError } from '~/core/contracts/problem.contracts'
import { usePanelStackStore } from '~/stores/panelStack.store'
import { useSessionStore } from '~/stores/session.store'
import ProjectWizard from './ProjectWizard.vue'

const session = useSessionStore()
const panels = usePanelStackStore()
const { field, search, q } = useListRoute()
const filters = [
  { label: 'Действующие', value: 'active' }, { label: 'Мои проекты', value: 'own' },
  { label: 'Открытые', value: 'open' }, { label: 'Закрытые', value: 'private' },
  { label: 'В архиве', value: 'archived' },
]
const filter = field('status', 'active', filters.map((item) => item.value))
const projects = ref<CellResult<'projects.project.list'>['data']>([])
const creationEnabled = import.meta.env.VITE_FLEXCRM_PROJECT_CREATION !== 'off'
const creating = ref(false)
const loaded = ref(false)
const loading = ref(false)
const error = ref('')
const after = ref<string>()
const filtered = computed(() => projects.value.filter((p) => {
  if (filter.value === 'archived' ? p.status !== 'archived' : p.status !== 'active') return false
  if (filter.value === 'own' && p.owner_id !== session.identity?.id) return false
  if (filter.value === 'private' && p.visibility !== 'private') return false
  if (filter.value === 'open' && p.visibility === 'private') return false
  return [p.code, p.name, ...(p.tags ?? [])].join(' ').toLocaleLowerCase().includes(q.value.toLocaleLowerCase())
}))
let pending: AbortController | undefined
let created: string | undefined
async function load(more = false) {
  pending?.abort()
  const run = pending = new AbortController()
  loading.value = true
  error.value = ''
  if (!more) {
    projects.value = []
    loaded.value = false
    after.value = undefined
  }
  try {
    const call = getApiClient().call
    if (!call) throw unavailable()
    const { data } = await call('projects.project.list', { after: after.value }, session.contextHeaders, run.signal)
    if (run.signal.aborted) return
    projects.value.push(...data)
    after.value = data.length === 100 ? data.at(-1)?.id : undefined
    loaded.value = true
  } catch (e) {
    if (!run.signal.aborted) error.value = e instanceof ApiError && e.status === 403
      ? 'Нет доступа к проектам в выбранной компании.' : 'Не удалось получить список проектов.'
  } finally {
    if (!run.signal.aborted) loading.value = false
  }
}
watch(() => session.queryScope, () => {
  creating.value = false
  created = undefined
  void load()
}, { immediate: true })
watch(() => panels.stack.length, (size, previous) => {
  if (!size && previous) void load()
})
onScopeDispose(() => pending?.abort())
function finish() {
  if (created) {
    void panels.open({ kind: 'project', id: created })
    created = undefined
  }
}
</script>

<template>
  <section class="fx-work">
    <header class="bar">
      <h1>Проекты</h1>
      <FxButton v-if="loaded && creationEnabled" type="primary" @click="creating = true">
        <template #icon><FxIcon name="plus" /></template>Создать проект
      </FxButton>
      <FxSearchInput v-model="search" placeholder="Название, код или тег" />
      <FxSelect v-model:value="filter" class="filter" :options="filters" aria-label="Фильтр проектов" />
    </header>
    <FxAlert v-if="error" type="error" role="alert">
      {{ error }} <FxButton text @click="load()">Обновить список</FxButton>
    </FxAlert>
    <FxSpin v-if="loading && !loaded" />
    <FxCard v-else-if="!filtered.length && !error">
      <FxEmpty :description="search ? 'Совпадений нет' : 'Нет проектов по выбранному фильтру'" />
    </FxCard>
    <div class="cols">
      <FxCard v-for="project in filtered" :key="project.id" hoverable>
        <template #header>
          <FxButton text type="primary" class="project-name"
            :data-panel-trigger="'project:' + project.id + ':title'"
            @click="panels.open({ kind: 'project', id: project.id }, $event.currentTarget as HTMLElement)">
            <template #icon><FxIcon name="folder" /></template>
            <span class="clip">{{ project.name || project.code }}</span>
          </FxButton>
        </template>
        <FxFlex vertical align="start">
          <FxText depth="3">{{ project.code }} · {{ project.visibility === 'private' ? 'Закрытый' : 'Открытый' }}</FxText>
          <span v-if="project.goal">{{ project.goal }}</span>
          <FxText v-if="project.endsOn">Срок до {{ project.endsOn }}</FxText>
          <FxFlex>
            <FxTag v-if="project.status === 'archived'">В архиве</FxTag>
            <FxTag v-else-if="project.fence_pending" type="warning">Изменение прав</FxTag>
            <FxTag v-else-if="project.provisioning_state === 'degraded'" type="warning">Требуется проверка</FxTag>
            <FxTag v-else-if="project.provisioning_state === 'provisioning'">Подготовка</FxTag>
            <FxTag v-for="tag in project.tags" :key="tag">{{ tag }}</FxTag>
          </FxFlex>
        </FxFlex>
        <template #footer>
          <FxButton text :data-panel-trigger="'project:' + project.id + ':members'"
            @click="panels.open({ kind: 'project', id: project.id }, $event.currentTarget as HTMLElement)">
            {{ project.memberRefs ? 'Участники · ' + project.memberRefs.length : 'Открыть проект' }}
          </FxButton>
        </template>
      </FxCard>
    </div>
    <FxButton v-if="after" :loading="loading" @click="load(true)">Показать ещё</FxButton>
    <ProjectWizard :key="session.contextEpoch" :show="creating" @close="creating = false"
      @created="(id) => { created = id; creating = false }" @after-leave="finish" />
  </section>
</template>

<style scoped>
.filter { max-width: 220px; }
.project-name { max-width: 100%; font-size: 17px; font-weight: 600; }
.project-name :deep(.n-button__content) { min-width: 0; }
</style>
