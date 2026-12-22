<script setup lang="ts">
import { computed, defineAsyncComponent, nextTick, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useInfiniteQuery, useQuery } from '@tanstack/vue-query'
import type { Node } from '@vaulter/vue'
import { ExternalLink, FileText, FolderOpen, Sheet } from 'lucide-vue-next'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSearchInput from '~/components/ui/FxSearchInput.vue'
import FxViewBar from '~/components/ui/FxViewBar.vue'
import { FxEmpty, FxSelect, FxSpin, FxTextField } from '~/components/ui/controls'
import { useDriveLink } from '~/composables/useDriveLink'
import { useSessionStore } from '~/stores/session.store'
import { createDriveAdapter, isDriveDenied } from './driveAdapter'

const DocumentWorkspace = defineAsyncComponent(() => import('./DocumentWorkspace.vue'))
const session = useSessionStore()
const route = useRoute()
const router = useRouter()
const driveLink = useDriveLink()

type ViewMode = 'list' | 'grid'
type SortMode = 'opened' | 'modified' | 'name'
type TypeFilter = 'all' | 'vaulter/rich-text' | 'vaulter/spreadsheet'

const parseView = (value: unknown): ViewMode => value === 'grid' ? 'grid' : 'list'
const parseSort = (value: unknown): SortMode => value === 'name' || value === 'modified' ? value : 'opened'
const parseType = (value: unknown): TypeFilter =>
  value === 'vaulter/rich-text' || value === 'vaulter/spreadsheet' ? value : 'all'

const view = ref<ViewMode>(parseView(route.query.view))
const sort = ref<SortMode>(parseSort(route.query.sort))
const typeFilter = ref<TypeFilter>(parseType(route.query.type))
const search = ref('')
const list = ref<HTMLElement>()
const opening = ref('')
const failure = ref('')
const deniedIds = ref(new Set<string>())

const selected = computed(() => typeof route.query.document === 'string' ? route.query.document : '')
const uuid = /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/
const validDocument = computed(() => uuid.test(selected.value) && route.query.revision === undefined
  && (route.query.revisionId === undefined || (typeof route.query.revisionId === 'string' && uuid.test(route.query.revisionId))))
const scopeKey = computed(() => JSON.stringify(session.queryScope))
const client = computed(() => createDriveAdapter())
const available = computed(() => !!session.activeCompanyId && !!session.activeRoleId)

function listQuery() {
  return {
    ...driveLink().query,
    view: view.value === 'grid' ? 'grid' : undefined,
    sort: sort.value === 'opened' ? undefined : sort.value,
    type: typeFilter.value === 'all' ? undefined : typeFilter.value,
  }
}

watch([view, sort, typeFilter], () => {
  if (selected.value) return
  const next = listQuery()
  if (route.query.view === next.view && route.query.sort === next.sort && route.query.type === next.type) return
  void router.replace({ query: { ...route.query, view: next.view, sort: next.sort, type: next.type } })
})

watch(() => [route.query.view, route.query.sort, route.query.type] as const, ([qView, qSort, qType]) => {
  if (selected.value) return
  view.value = parseView(qView)
  sort.value = parseSort(qSort)
  typeFilter.value = parseType(qType)
})

const entry = useQuery({
  queryKey: computed(() => [...session.queryScope, 'recent-document-entry', selected.value, route.query.revisionId]),
  enabled: computed(() => available.value && validDocument.value),
  queryFn: () => client.value.client.nodes.get(selected.value),
  retry: false,
  gcTime: 0,
  refetchOnWindowFocus: false,
})
const entryDenied = computed(() => isDriveDenied(entry.error.value) || deniedIds.value.has(selected.value))
const entryReady = computed(() => validDocument.value && !entryDenied.value &&
  entry.data.value?.id === selected.value && entry.data.value.kind === 'document' && !disabledReason(entry.data.value))
watch(entry.error, error => {
  if (isDriveDenied(error)) deniedIds.value.add(selected.value)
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
const recentDenied = computed(() => isDriveDenied(recent.error.value))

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
  retry: false,
  gcTime: 0,
})

const title = ref('')
const format = ref('vaulter/rich-text')
async function create() {
  const parent = destination.data.value
  if (opening.value || !parent || !parent.abilities.create || destination.isError.value || !title.value.trim()) return
  const adapter = client.value
  const owner = session.contextEpoch
  const currentScope = scopeKey.value
  const path = route.fullPath
  opening.value = 'create'
  failure.value = ''
  try {
    const node = await adapter.forMutation(crypto.randomUUID()).documents.create(parent.drive_id, {
      name: title.value.trim(), type: format.value, parentId: parent.id,
    })
    adapter.assertCurrent()
    if (owner !== session.contextEpoch || currentScope !== scopeKey.value || path !== route.fullPath) return
    title.value = ''
    opening.value = ''
    await open(node)
  } catch (error) {
    if (!adapter.signal.aborted && owner === session.contextEpoch && currentScope === scopeKey.value && path === route.fullPath) {
      failure.value = isDriveDenied(error)
        ? 'Нет прав на создание документа на диске компании.'
        : 'Не удалось подтвердить создание. Проверьте содержимое диска.'
    }
  } finally {
    if (!adapter.signal.aborted && owner === session.contextEpoch && currentScope === scopeKey.value) opening.value = ''
  }
}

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

function typeLabel(node: Node) {
  return kind(node) === 'vaulter/spreadsheet' ? 'Таблица' : 'Текстовый документ'
}

function timestamp(value?: string | null) {
  if (!value) return 0
  const parsed = Date.parse(value)
  return Number.isFinite(parsed) ? parsed : 0
}

const when = new Intl.DateTimeFormat('ru', { dateStyle: 'medium', timeStyle: 'short' })
function formatDate(value?: string | null) {
  const parsed = timestamp(value)
  return parsed ? when.format(new Date(parsed)) : '—'
}

const hasActiveFilters = computed(() => !!search.value.trim() || typeFilter.value !== 'all')
function resetFilters() {
  search.value = ''
  typeFilter.value = 'all'
}

const documents = computed(() => {
  if (!available.value || recent.isError.value) return []
  const term = search.value.trim().toLocaleLowerCase('ru')
  const items = (recent.data.value?.pages.flatMap(page => page.items) ?? []).filter(node => {
    if (node.kind !== 'document' || !node.abilities.view || deniedIds.value.has(node.id)) return false
    if (typeFilter.value !== 'all' && kind(node) !== typeFilter.value) return false
    return node.name.toLocaleLowerCase('ru').includes(term)
  })
  return [...items].sort((a, b) => {
    if (sort.value === 'name') {
      const byName = a.name.localeCompare(b.name, 'ru')
      if (byName !== 0) return byName
    } else if (sort.value === 'modified') {
      const byModified = timestamp(b.content_modified_at ?? b.updated_at) - timestamp(a.content_modified_at ?? a.updated_at)
      if (byModified !== 0) return byModified
    }
    const byOpened = timestamp(b.openedAt) - timestamp(a.openedAt)
    if (byOpened !== 0) return byOpened
    return a.name.localeCompare(b.name, 'ru')
  })
})

function standaloneHref(node: Node) {
  return router.resolve({
    path: '/doc/' + encodeURIComponent(node.id),
    query: { ...listQuery(), from: 'recent' },
  }).href
}

function folderTarget(node: Node) {
  return {
    path: '/drive/files',
    query: {
      ...driveLink().query,
      drive: node.drive_id || undefined,
      folder: node.parent_id || undefined,
      node: node.id,
    },
  }
}

async function open(node: Node) {
  if (opening.value || disabledReason(node)) return
  const owner = session.contextEpoch
  const currentScope = scopeKey.value
  const path = route.fullPath
  const adapter = client.value
  opening.value = node.id
  failure.value = ''
  try {
    const current = await adapter.client.nodes.get(node.id)
    if (current.id !== node.id || current.kind !== 'document' || disabledReason(current))
      throw Object.assign(new Error('Документ недоступен'), { status: 403 })
    if (owner !== session.contextEpoch || currentScope !== scopeKey.value || route.fullPath !== path) return
    await adapter.recordView(current)
    if (owner !== session.contextEpoch || currentScope !== scopeKey.value || route.fullPath !== path) return
    await router.push({ query: { ...listQuery(), document: current.id } })
  } catch (error) {
    if (owner === session.contextEpoch && currentScope === scopeKey.value && route.fullPath === path) {
      if (isDriveDenied(error)) deniedIds.value.add(node.id)
      failure.value = isDriveDenied(error)
        ? 'Нет прав доступа к документу или он был удалён.'
        : 'Не удалось открыть документ. Проверьте доступ и повторите попытку.'
      await recent.refetch()
    }
  } finally {
    if (owner === session.contextEpoch && currentScope === scopeKey.value) opening.value = ''
  }
}

function back() {
  // Route navigation keeps useDocumentSession's unsaved-edit guard in force.
  return router.replace({ query: listQuery() })
}

function escape(event: KeyboardEvent) {
  if (event.key !== 'Escape' || event.defaultPrevented || event.isComposing) return
  if (document.querySelector('[role="dialog"], [role="menu"]')) return
  event.preventDefault()
  void back()
}

watch(scopeKey, () => {
  deniedIds.value.clear()
  title.value = ''
  search.value = ''
  typeFilter.value = 'all'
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
    <div>
      <FxButton quaternary @click="back">К недавним документам</FxButton>
      <FxAlert v-if="validDocument && entry.isError.value && !entryDenied" type="error" role="alert"
        retry-label="Повторить" :retrying="entry.isFetching.value" @retry="entry.refetch()">
        {{ entryReady ? 'Не удалось обновить сведения о документе.' : 'Не удалось загрузить документ.' }}
        Проверьте соединение и повторите попытку.
      </FxAlert>
    </div>
    <FxSpin v-if="validDocument && entry.isPending.value" />
    <DocumentWorkspace v-else-if="entryReady"
      :key="JSON.stringify([session.queryScope, selected, route.query.revisionId])" :id="selected"
      @denied="deniedIds.add($event)" />
    <FxAlert v-else-if="!validDocument || entryDenied || !entry.isError.value" type="error" role="alert">
      Документ или выбранная редакция недоступны. Возможно, ссылка устарела или нет прав доступа.
    </FxAlert>
  </section>
  <section v-else ref="list" class="fx-work fx-office" tabindex="-1" aria-labelledby="recent-heading">
    <header class="bar">
      <h1 id="recent-heading">Недавние документы</h1>
      <FxButton quaternary @click="router.push(driveLink())">На диск</FxButton>
      <FxSearchInput v-model="search" placeholder="Поиск по названию" />
      <FxSelect v-model:value="typeFilter" class="control-select" aria-label="Тип документа" :options="[
        { value: 'all', label: 'Все типы' },
        { value: 'vaulter/rich-text', label: 'Текстовые' },
        { value: 'vaulter/spreadsheet', label: 'Таблицы' },
      ]" />
      <FxSelect v-model:value="sort" class="control-select" aria-label="Сортировка" :options="[
        { value: 'opened', label: 'По открытию' },
        { value: 'modified', label: 'По изменению' },
        { value: 'name', label: 'По названию' },
      ]" />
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
    <FxAlert v-else-if="recent.isError.value && recentDenied" type="error" role="alert">
      Нет доступа к списку недавних документов. Проверьте выбранную компанию и роль.
    </FxAlert>
    <FxAlert v-else-if="recent.isError.value" type="error" role="alert"
      retry-label="Повторить" :retrying="recent.isFetching.value" @retry="recent.refetch()">
      Не удалось обновить список документов.
    </FxAlert>
    <FxSpin v-else-if="recent.isPending.value" />
    <FxEmpty v-else-if="!documents.length" :description="hasActiveFilters ? 'Ничего не найдено' : 'Нет недавно открытых документов'">
      <template v-if="hasActiveFilters" #extra>
        <FxButton @click="resetFilters">Сбросить фильтры</FxButton>
      </template>
    </FxEmpty>
    <ul v-else class="documents" :class="{ tiles: view === 'grid' }">
      <li v-for="node in documents" :key="node.id" class="surface">
        <div class="doc-main">
          <component :is="kind(node) === 'vaulter/spreadsheet' ? Sheet : FileText" :size="20" aria-hidden="true" />
          <FxButton text type="primary" :data-document="node.id" :title="node.name" :loading="opening === node.id"
            :disabled="!!opening || !!disabledReason(node)" @click="open(node)">
            <span class="clip">{{ node.name }}</span>
          </FxButton>
        </div>
        <span class="hint">{{ disabledReason(node) || (node.abilities.edit ? typeLabel(node) : 'Только просмотр') }}</span>
        <div class="doc-actions">
          <a v-if="!disabledReason(node)" class="doc-link" :href="standaloneHref(node)" target="_blank"
            rel="noopener noreferrer" :aria-label="`Открыть «${node.name}» в новом окне`" title="Открыть в новом окне">
            <ExternalLink :size="16" aria-hidden="true" />
            <span>В окне</span>
          </a>
          <FxButton v-if="node.drive_id" size="small" quaternary :aria-label="`Показать «${node.name}» в папке`"
            title="Показать в папке" @click="router.push(folderTarget(node))">
            <FolderOpen :size="16" aria-hidden="true" />
            <span>В папке</span>
          </FxButton>
        </div>
        <time :datetime="node.openedAt">{{ formatDate(node.openedAt) }}</time>
        <details class="doc-details">
          <summary>Сведения</summary>
          <p class="full-name">{{ node.name }}</p>
          <p class="hint">
            {{ typeLabel(node) }} · Открыт: {{ formatDate(node.openedAt) }}
            <template v-if="node.content_modified_at ?? node.updated_at">
              · Изменён: {{ formatDate(node.content_modified_at ?? node.updated_at) }}
            </template>
          </p>
        </details>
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
.control-select { width: min(170px, 100%); }
form.bar > :is(.n-select, .n-input) { width: min(250px, 100%); }
.documents { display: grid; gap: 8px; padding: 0; margin: 0; list-style: none; }
.documents li { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; padding: 14px; min-width: 0; }
.doc-main { display: flex; align-items: center; gap: 8px; min-width: 0; flex: 1 1 200px; }
.doc-main button { max-width: 100%; min-width: 0; }
.doc-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.doc-link {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 0.875rem;
  color: var(--color-link);
  text-decoration: none;
}
.doc-link:hover { text-decoration: underline; }
.doc-details { width: 100%; font-size: 0.875rem; }
.doc-details summary { cursor: pointer; color: var(--color-text-muted); }
.full-name { margin: 4px 0; overflow-wrap: anywhere; font-weight: 500; }
.hint, time { font-size: 0.875rem; color: var(--color-text-muted); }
time { margin-inline-start: auto; }
.tiles { grid-template-columns: repeat(auto-fill, minmax(min(100%, 260px), 1fr)); }
.tiles li { align-items: flex-start; flex-direction: column; }
.tiles .doc-main { flex: none; width: 100%; }
.tiles time { margin-inline-start: 0; }
</style>
