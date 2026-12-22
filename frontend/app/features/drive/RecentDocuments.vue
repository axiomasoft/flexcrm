<script setup lang="ts">
import { computed, defineAsyncComponent, nextTick, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useInfiniteQuery, useQuery } from '@tanstack/vue-query'
import type { Node } from '@vaulter/vue'
import { FileText, Sheet } from 'lucide-vue-next'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxViewBar from '~/components/ui/FxViewBar.vue'
import { FxEmpty, FxSelect, FxSpin, FxTextField } from '~/components/ui/controls'
import { useDriveLink } from '~/composables/useDriveLink'
import { useSessionStore } from '~/stores/session.store'
import { createDriveAdapter } from './driveAdapter'

const DocumentWorkspace = defineAsyncComponent(() => import('./DocumentWorkspace.vue'))
const session = useSessionStore()
const route = useRoute()
const router = useRouter()
const driveLink = useDriveLink()
const view = ref('list')
const search = ref('')
const list = ref<HTMLElement>()
const opening = ref('')
const failure = ref('')
const selected = computed(() => typeof route.query.document === 'string' ? route.query.document : '')
const uuid = /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/
const validDocument = computed(() => uuid.test(selected.value) && route.query.revision === undefined
  && (route.query.revisionId === undefined || (typeof route.query.revisionId === 'string' && uuid.test(route.query.revisionId))))
const client = computed(() => createDriveAdapter())
const available = computed(() => !!session.activeCompanyId && !!session.activeRoleId)
const entry = useQuery({
  queryKey: computed(() => [...session.queryScope, 'recent-document-entry', selected.value, route.query.revisionId]),
  enabled: computed(() => available.value && validDocument.value),
  queryFn: () => client.value.client.nodes.get(selected.value),
  retry: false,
  gcTime: 0,
  refetchOnWindowFocus: false,
})
const recent = useInfiniteQuery({
  queryKey: computed(() => [...session.queryScope, 'recent-documents']),
  enabled: computed(() => available.value && !selected.value),
  initialPageParam: null as string | null,
  queryFn: ({ pageParam, signal }) => client.value.recent(null, pageParam, signal),
  getNextPageParam: (page) => page.nextCursor,
  gcTime: 0,
  retry: false,
  refetchOnWindowFocus: true,
  refetchInterval: 30000,
})
const destination = useQuery({
  queryKey: computed(() => [...session.queryScope, 'recent-document-destination']),
  enabled: computed(() => available.value && !selected.value),
  queryFn: async ({ signal }) => {
    const adapter = client.value
    const drive = (await adapter.drives(signal)).find(item => item.profile === 'company')
    if (!drive) return null
    const root = (await adapter.page({ driveId: drive.id, limit: 1 }, signal)).breadcrumbs.at(-1)
    if (!root) return null
    const node = await adapter.client.nodes.get(root.id)
    return node.drive_id === drive.id && node.id === root.id && node.abilities.create ? node : null
  },
  retry: false, gcTime: 0,
})
const title = ref('')
const format = ref('vaulter/rich-text')
async function create() {
  const parent = destination.data.value
  if (opening.value || !parent || destination.isError.value || !title.value.trim()) return
  const adapter = client.value
  const path = route.fullPath
  opening.value = 'create'
  failure.value = ''
  try {
    const node = await adapter.forMutation(crypto.randomUUID()).documents.create(parent.drive_id, {
      name: title.value.trim(), type: format.value, parentId: parent.id,
    })
    adapter.assertCurrent()
    if (path !== route.fullPath) return
    title.value = ''
    opening.value = ''
    await open(node)
  } catch {
    if (!adapter.signal.aborted && path === route.fullPath)
      failure.value = 'Не удалось подтвердить создание. Проверьте содержимое диска.'
  } finally {
    if (!adapter.signal.aborted) opening.value = ''
  }
}
const documents = computed(() => {
  if (!available.value || recent.isError.value) return []
  const term = search.value.trim().toLocaleLowerCase('ru')
  return recent.data.value?.pages.flatMap(page => page.items).filter(node =>
    node.kind === 'document' && node.abilities.view && node.name.toLocaleLowerCase('ru').includes(term),
  ) ?? []
})
const when = new Intl.DateTimeFormat('ru', { dateStyle: 'medium', timeStyle: 'short' })
const kind = (node: Node) => node.document?.type ?? node.presentation?.document_type
function disabledReason(node: Node) {
  if (!node.abilities.view || node.presentation?.type_available === false) return 'Редактор недоступен'
  switch (kind(node)) {
    case 'vaulter/rich-text': return ''
    case 'vaulter/spreadsheet': return ''
    case 'vaulter/template': return 'Редактирование шаблонов недоступно'
    default: return 'Формат не поддерживается'
  }
}

async function open(node: Node) {
  if (opening.value || disabledReason(node)) return
  const owner = session.contextEpoch
  const path = route.fullPath
  const adapter = client.value
  opening.value = node.id
  failure.value = ''
  try {
    const current = await adapter.client.nodes.get(node.id)
    if (current.id !== node.id || current.kind !== 'document' || disabledReason(current))
      throw new Error('Документ недоступен')
    if (owner !== session.contextEpoch || route.fullPath !== path) return
    await adapter.recordView(current)
    if (owner !== session.contextEpoch || route.fullPath !== path) return
    await router.push({ query: { ...driveLink().query, document: current.id } })
  } catch {
    if (owner === session.contextEpoch && route.fullPath === path) {
      failure.value = 'Не удалось открыть документ. Проверьте доступ и повторите попытку.'
      await recent.refetch()
    }
  } finally {
    if (owner === session.contextEpoch) opening.value = ''
  }
}
function back() {
  // Route navigation keeps useDocumentSession's unsaved-edit guard in force.
  return router.replace({ query: driveLink().query })
}
function escape(event: KeyboardEvent) {
  if (event.key !== 'Escape' || event.defaultPrevented || event.isComposing) return
  if (document.querySelector('[role="dialog"], [role="menu"]')) return
  event.preventDefault()
  void back()
}
watch(() => session.contextEpoch, () => {
  title.value = ''
  search.value = ''
  opening.value = ''
  failure.value = ''
})
watch(selected, async (id, previous, cleanup) => {
  if (id) {
    window.addEventListener('keydown', escape)
    cleanup(() => window.removeEventListener('keydown', escape))
  } else if (previous && available.value) {
    await nextTick()
    await recent.refetch()
    await nextTick()
    const trigger = Array.from(list.value?.querySelectorAll<HTMLButtonElement>('[data-document]') ?? [])
      .find(button => button.dataset.document === previous && !button.disabled)
    const target = trigger ?? list.value
    target?.focus()
  }
}, { immediate: true })
</script>

<template>
  <section v-if="selected && available" class="opened">
    <FxButton quaternary @click="back">К недавним документам</FxButton>
    <FxSpin v-if="validDocument && entry.isPending.value" />
    <DocumentWorkspace v-else-if="validDocument && entry.isSuccess.value && entry.data.value?.id === selected
      && entry.data.value.kind === 'document' && !disabledReason(entry.data.value)" :key="JSON.stringify([session.queryScope, selected, route.query.revisionId])" :id="selected" />
    <FxAlert v-else type="error" role="alert">Документ или выбранная редакция недоступны.</FxAlert>
  </section>
  <section v-else ref="list" class="fx-work fx-office" tabindex="-1" aria-labelledby="recent-heading">
    <header class="bar">
      <h1 id="recent-heading">Недавние документы</h1>
      <FxButton quaternary @click="router.push(driveLink())">На диск</FxButton>
      <FxSearchInput v-model="search" placeholder="Поиск по названию" />
      <FxViewBar v-model="view" label="Представление" :options="[
        { id: 'list', label: 'Список', icon: 'list' },
        { id: 'grid', label: 'Плитка', icon: 'grid' },
      ]" />
    </header>
    <form v-if="destination.data.value && !destination.isError.value" class="bar" @submit.prevent="create">
      <span>Создать на диске компании</span>
      <FxSelect v-model:value="format" aria-label="Формат документа" :disabled="!!opening" :options="[
        { value: 'vaulter/rich-text', label: 'Текстовый документ' },
        { value: 'vaulter/spreadsheet', label: 'Таблица' },
        { value: 'template', label: 'Шаблон — редактор недоступен', disabled: true },
      ]" />
      <FxTextField v-model:value="title" placeholder="Название" :input-props="{ 'aria-label': 'Название', required: true }"
        :maxlength="180" :disabled="!!opening" />
      <FxButton type="primary" attr-type="submit" :disabled="!!opening || !title.trim()">Создать</FxButton>
    </form>
    <p class="hint">Текст открывается в Editor Pro. При импорте DOCX оформление может измениться.</p>
    <FxAlert v-if="failure" type="error" role="alert">{{ failure }}</FxAlert>
    <FxEmpty v-if="!available" description="Выберите компанию и роль" />
    <FxAlert v-else-if="recent.isError.value" type="error" role="alert">
      Не удалось обновить список документов.
      <FxButton size="small" @click="recent.refetch()">Повторить</FxButton>
    </FxAlert>
    <FxSpin v-else-if="recent.isPending.value" />
    <FxEmpty v-else-if="!documents.length" :description="search ? 'Ничего не найдено' : 'Нет недавно открытых документов'" />
    <ul v-else class="documents" :class="{ tiles: view === 'grid' }">
      <li v-for="node in documents" :key="node.id" class="surface">
        <component :is="kind(node) === 'vaulter/spreadsheet' ? Sheet : FileText" :size="20" aria-hidden="true" />
        <FxButton text type="primary" :data-document="node.id" :loading="opening === node.id"
          :disabled="!!opening || !!disabledReason(node)" @click="open(node)">
          <span class="clip">{{ node.name }}</span>
        </FxButton>
        <span class="hint">{{ disabledReason(node) || (node.abilities.edit ? (kind(node) === 'vaulter/spreadsheet' ? 'Таблица' : 'Текстовый документ') : 'Только просмотр') }}</span>
        <time :datetime="node.openedAt">{{ when.format(new Date(node.openedAt)) }}</time>
      </li>
    </ul>
    <FxButton v-if="recent.hasNextPage.value && !recent.isError.value" :loading="recent.isFetchingNextPage.value"
      @click="recent.fetchNextPage()">Ещё документы</FxButton>
  </section>
</template>

<style scoped>
.opened { display: grid; height: 100%; grid-template-rows: auto minmax(0, 1fr); }
.opened > :first-child { justify-self: start; }
.bar { flex-wrap: wrap; }
form.bar > :is(.n-select, .n-input) { width: min(250px, 100%); }
.documents { display: grid; gap: 8px; padding: 0; margin: 0; list-style: none; }
.documents li { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; padding: 14px; min-width: 0; }
.documents button { max-width: 100%; min-width: 0; }
.hint, time { font-size: 0.875rem; color: var(--color-text-muted); }
time { margin-inline-start: auto; }
.tiles { grid-template-columns: repeat(auto-fill, minmax(min(100%, 240px), 1fr)); }
.tiles li { align-items: flex-start; flex-direction: column; }
.tiles time { margin-inline-start: 0; }
</style>
