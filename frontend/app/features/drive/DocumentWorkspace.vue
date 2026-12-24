<script setup lang="ts">
import { computed, onScopeDispose, provide, ref, shallowRef, watch } from 'vue'
import { useHead } from '#imports'
import { NuxtLink } from '#components'
import { ArrowLeft, ChevronRight, ClipboardCheck, Download, FileText, History, Upload, Maximize2, Minimize2, Share2 } from 'lucide-vue-next'
import { useRoute, useRouter } from 'vue-router'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import * as v from 'valibot'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxIconBox, FxPopover, FxSpin, useMessage } from '~/components/ui/controls'
import { useDriveLink } from '~/composables/useDriveLink'
import { useWorkspace } from '~/composables/useWorkspace'
import DriveDocument from './DriveDocument.vue'
import DriveDocumentTitle from './DriveDocumentTitle.vue'
import { createDriveAdapter, isDriveDenied } from './driveAdapter'
import { documentContext, type RevisionState } from './useDocumentSession'

const props = defineProps<{ id: string; standalone?: boolean }>()
const emit = defineEmits<{ denied: [id: string] }>()
const { scope, state, notify } = useWorkspace({ view: 'drive' })
const router = useRouter()
const route = useRoute()
const driveLink = useDriveLink()
const cache = useQueryClient()
const message = useMessage()
const title = ref<InstanceType<typeof DriveDocumentTitle>>()
const manualLink = ref('')
const revoked = ref(false)
const conflictPlan = shallowRef<{
  planId: string
  expectedRemote: string
  conflicts: { id: string; location: string; choices: ('local' | 'remote' | 'manual')[] }[]
} | null>(null)
const editorView = ref<InstanceType<typeof DriveDocument>>()
const reviewOpen = ref(false)
const filePicker = ref<HTMLInputElement>()
const importFile = shallowRef<File>()
const jobLabels: Record<string, string> = {
  queued: 'В очереди', running: 'Выполняется', completed: 'Готово', failed: 'Ошибка', cancelled: 'Отменено',
}
function closeReview() {
  reviewOpen.value = false
  importFile.value = undefined
}
const task = ref('')
const job = shallowRef<{ id: string; state: string; kind: string }>()
const stop = new AbortController()
const adapter = createDriveAdapter({
  signal: stop.signal,
  onDenied: deny,
  onHistoryDenied: recheckDocument,
})
const uuid = v.pipe(v.string(), v.uuid())
const pin = computed(() => route.query.revisionId)
const validPin = computed(() => typeof pin.value === 'string' && v.is(uuid, pin.value) ? pin.value : undefined)
const valid = computed(() => v.is(uuid, props.id) && route.query.revision === undefined &&
  (pin.value === undefined || validPin.value !== undefined))
const docs = '/api/v1/docs/' + encodeURIComponent(props.id)
const sheets = '/api/v1/sheets/' + encodeURIComponent(props.id)
const queryKey = computed(() => [...scope.value, 'drive', 'revision-state', props.id, pin.value])
const revisionSchema = v.object({
  kind: v.literal('document'), nodeId: uuid, type: v.string(), version: v.number(),
  mode: v.picklist(['head', 'pin']),
  head: v.object({ revisionId: v.nullable(uuid), version: v.number(), checkpointVersion: v.number() }),
  pin: v.nullable(v.object({ revisionId: uuid, version: v.number() })),
  latestReviewPin: v.optional(v.nullable(v.object({
    revisionId: uuid,
    number: v.number(),
    pinnedAt: v.string(),
    pinnedBy: v.nullable(v.string()),
    reason: v.string(),
  }))),
  lastSeen: v.optional(v.nullable(v.object({
    revisionId: uuid,
    number: v.nullable(v.number()),
    seenAt: v.nullable(v.string()),
  }))),
  capabilities: v.array(v.string()),
})
async function readRevision(revisionId?: string, signal?: AbortSignal): Promise<RevisionState> {
  const path = docs + '/revision-state' + (revisionId ? '?revisionId=' + encodeURIComponent(revisionId) : '')
  const data = v.parse(revisionSchema, await adapter.json(path, { signal }))
  if (data.nodeId !== props.id || !data.capabilities.includes('read') ||
    (revisionId ? data.mode !== 'pin' || data.pin?.revisionId !== revisionId || data.version !== data.pin.version
      : data.mode !== 'head' || data.pin !== null || data.version !== data.head.version)) {
    deny()
    throw new Error('Редакция недоступна')
  }
  return data
}
const deniedError = computed(() => revoked.value || isDriveDenied(query.error.value))
const query = useQuery({
  queryKey,
  enabled: computed(() => valid.value && !revoked.value),
  queryFn: async ({ signal }) => {
    const revision = await readRevision(validPin.value, signal)
    const node = await adapter.client.nodes.get(props.id)
    adapter.assertCurrent()
    signal.throwIfAborted()
    if (node.id !== revision.nodeId || !node.document || node.kind !== 'document' || !node.abilities.view) {
      deny()
      throw new Error('Документ недоступен')
    }
    return { node, revision }
  },
  retry: false, gcTime: 0, staleTime: 0,
  refetchOnWindowFocus: true, refetchOnReconnect: true, refetchInterval: 15000,
})
const current = computed(() => !deniedError.value && valid.value ? query.data.value : undefined)
const info = computed(() => current.value?.node)
const revision = computed(() => current.value?.revision)
const can = (capability: string) => revision.value?.mode === 'head' && revision.value.capabilities.includes(capability)
const spreadsheet = computed(() => revision.value?.type === 'vaulter/spreadsheet')
const text = computed(() => revision.value?.type === 'vaulter/rich-text')
const routeFolder = computed(() => typeof route.query.folder === 'string' && v.is(uuid, route.query.folder) ? route.query.folder : undefined)
const routeDrive = computed(() => typeof route.query.drive === 'string' && v.is(uuid, route.query.drive) ? route.query.drive : undefined)
const driveId = computed(() => info.value?.drive_id ?? routeDrive.value)
const folder = computed(() => info.value?.parent_id ?? routeFolder.value)
const rootLabel = computed(() => state.value?.projects.find(p => p.drive_id === driveId.value)?.title ?? 'Общий диск')
const folderLabel = computed(() => state.value?.projects.find(p => p.drive_id === folder.value)?.title ?? 'Папка документа')
function fileLink(targetFolder?: string | null) {
  const link = driveLink(targetFolder)
  return {
    ...link,
    query: { ...link.query, drive: driveId.value || undefined },
  }
}
const fromRecent = computed(() => route.path === '/drive/documents' || route.query.from === 'recent')
const recentListQuery = computed(() => ({
  ...driveLink().query,
  view: route.query.view === 'grid' ? 'grid' : undefined,
  sort: route.query.sort === 'name' || route.query.sort === 'modified' ? route.query.sort : undefined,
  type: route.query.type === 'vaulter/rich-text' || route.query.type === 'vaulter/spreadsheet' ? route.query.type : undefined,
}))
const back = computed(() => fromRecent.value ? { path: '/drive/documents', query: recentListQuery.value } : fileLink(folder.value))
const contextQuery = computed(() => ({
  ...driveLink().query,
  from: fromRecent.value ? 'recent' : undefined,
  view: fromRecent.value ? recentListQuery.value.view : undefined,
  sort: fromRecent.value ? recentListQuery.value.sort : undefined,
  type: fromRecent.value ? recentListQuery.value.type : undefined,
  revisionId: validPin.value,
  sheet: typeof route.query.sheet === 'string' ? route.query.sheet : undefined,
}))
const direct = computed(() => ({
  path: '/doc/' + encodeURIComponent(props.id),
  query: fromRecent.value ? contextQuery.value : {
    ...contextQuery.value,
    drive: driveId.value,
    folder: folder.value,
  },
}))
const embedded = computed(() => fromRecent.value
  ? {
      path: '/drive/documents',
      query: {
        ...recentListQuery.value,
        revisionId: validPin.value,
        sheet: typeof route.query.sheet === 'string' ? route.query.sheet : undefined,
        document: props.id,
      },
    }
  : {
      path: '/drive/files',
      query: {
        ...contextQuery.value,
        drive: driveId.value || undefined,
        folder: folder.value || undefined,
        document: props.id,
      },
    })
useHead(() => ({ title: info.value?.name ?? 'Документ' }))
function clear() {
  closeReview()
  manualLink.value = ''
  job.value = undefined
  projection.value = undefined
  pending.value = undefined
  conflictPlan.value = null
  cell.value = ''
  receipt.value = ''
  task.value = ''
}
function deny() {
  if (stop.signal.aborted) return
  revoked.value = true
  stop.abort()
  clear()
  cache.removeQueries({ queryKey: queryKey.value, exact: true })
  cache.removeQueries({ queryKey: [...scope.value, 'drive', 'comments', props.id], exact: true })
  emit('denied', props.id)
}
onScopeDispose(() => stop.abort())
async function recheckDocument(): Promise<void> {
  if (stop.signal.aborted) return
  // Both snapshots in a comparison can fail together. Share one permission check.
  const result = await query.refetch({ cancelRefetch: false })
  if (!result.isSuccess || !result.data.node.abilities.view) deny()
}
async function refresh() {
  if (!deniedError.value && valid.value && !adapter.signal.aborted) await query.refetch()
}
provide(documentContext, {
  adapter, current: () => current.value, refresh, denied: deny,
  get revisionFailed() { return query.isError.value },
  openHistoryTarget: async (target) => {
    if (!editorView.value?.openHistoryTarget) {
      return { status: 'unavailable', reason: 'editor_not_ready' }
    }
    return editorView.value.openHistoryTarget(target)
  },
})
async function share() {
  const url = new URL(router.resolve(direct.value).href, window.location.origin).href
  try {
    await navigator.clipboard.writeText(url)
    adapter.assertCurrent()
    message.success('Ссылка скопирована. Открыть документ смогут сотрудники с доступом.')
  } catch {
    if (!adapter.signal.aborted) manualLink.value = url
  }
}
async function rename(name: string, sequence: number) {
  const node = info.value
  if (!node || !can('redact') || node.sequence !== sequence) return
  try {
    await adapter.forMutation(crypto.randomUUID()).nodes.update(node.id, { name }, { etag: node.etag })
    adapter.assertCurrent()
    notify('drive')
  } finally { await refresh() }
}
async function perform(label: string, action: () => Promise<void>) {
  if (task.value || adapter.signal.aborted) return
  task.value = label
  try { await action() }
  catch {
    if (!adapter.signal.aborted) message.error('Не удалось выполнить действие. Проверьте доступ и версию документа.')
  } finally { task.value = '' }
}
async function review() {
  const head = revision.value?.head
  if (!can('review') || !head?.revisionId || head.version !== head.checkpointVersion) return
  await adapter.json(docs + '/revision-pins/' + head.revisionId, {
    method: 'PUT', headers: { 'Idempotency-Key': crypto.randomUUID() },
  })
  const saved = await readRevision(head.revisionId)
  if (saved.version !== head.version) throw new Error()
  await router.push({ query: { ...route.query, revisionId: head.revisionId } })
}
async function exchange(file?: File) {
  if (!text.value || !can(file ? 'redact' : 'export')) return
  const body = new FormData()
  if (file) body.set('file', file)
  const result = await adapter.json<{ data: NonNullable<typeof job.value> }>(docs + '/docx/' + (file ? 'import' : 'export'), {
    method: 'POST', headers: { 'Idempotency-Key': crypto.randomUUID() }, body: file ? body : undefined,
  })
  if (!v.is(uuid, result.data.id)) throw new Error()
  job.value = result.data
}
function importDocx(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (file && !/\.docx$/i.test(file.name)) {
    message.error('Выберите файл DOCX')
    return
  }
  importFile.value = file
}
async function checkJob() {
  const id = job.value?.id
  if (!id) return
  const result = await adapter.json<{ data: NonNullable<typeof job.value> }>(docs + '/docx/jobs/' + id)
  if (result.data.id !== id) throw new Error()
  job.value = result.data
  if (job.value.state === 'completed') await refresh()
}
async function download() {
  if (!job.value || !can('export')) return
  const blob = await adapter.artifact(props.id, job.value.id)
  adapter.assertCurrent()
  const anchor = document.createElement('a')
  anchor.href = URL.createObjectURL(blob)
  anchor.download = info.value!.name + '.docx'
  anchor.click()
  setTimeout(() => URL.revokeObjectURL(anchor.href), 1000)
}
type Projection = {
  marker: { generation: number; position: number }
  pv: { global: number; drive: number; node: number; subject: number }
  ranges: { sheet_id: string; cells: { a1: string; literal?: string | number | boolean; display_text?: string }[] }[]
}
type Receipt = { command_id: string; state: 'committed' | 'running'; receipt_id?: string; marker?: Projection['marker'] }
const sheet = ref(typeof route.query.sheet === 'string' ? route.query.sheet : '')
const address = ref('A1')
const projection = shallowRef<Projection>()
const cell = ref('')
const receipt = ref('')
const pending = shallowRef<{ id: string; etag: string; body: string }>()
const point = computed(() => /^([A-Z]{1,3})([1-9][0-9]{0,6})$/.exec(address.value))
const activeCell = computed(() => projection.value?.ranges[0]?.cells.find(item => item.a1 === address.value))
const editableCell = computed(() => can('redact') && !!projection.value && !!point.value &&
  (activeCell.value === undefined || typeof activeCell.value.literal === 'number'))
watch([sheet, address], () => { projection.value = undefined; cell.value = ''; receipt.value = '' })
watch(pin, clear)
async function readCell() {
  const name = sheet.value.trim()
  const range = address.value
  if (!name || !point.value || !spreadsheet.value || !can('read')) return
  const params = new URLSearchParams({ sheet_id: name, range, limit: '1' })
  const { data } = await adapter.json<{ data: Projection }>(sheets + '/projection?' + params)
  if (name !== sheet.value.trim() || range !== address.value || !can('read')) return
  if (!data.marker || !data.pv || data.ranges.some(row => row.sheet_id !== name)) throw new Error()
  projection.value = data
  cell.value = String(activeCell.value?.literal ?? '')
}
async function commitCell() {
  if (!can('redact') || !spreadsheet.value) return
  if (!pending.value) {
    const base = projection.value
    const match = point.value
    const value = Number(cell.value)
    if (!editableCell.value || !base || !match || !cell.value.trim() || !Number.isFinite(value)) return
    const column = Array.from(match[1]!).reduce((n, c) => n * 26 + c.charCodeAt(0) - 64, 0)
    const id = crypto.randomUUID()
    const { generation, position } = base.marker
    pending.value = {
      id, etag: '"' + props.id + '.' + generation + '.' + position + '"',
      body: JSON.stringify({
        command_id: id, policy: 'exact_base', expected_generation: generation, pv: base.pv,
        commands: [{ kind: 'set_number', sheet_id: sheet.value.trim(), row: Number(match[2]), column,
          expected: activeCell.value?.literal ?? null, value }],
      }),
    }
  }
  const command = pending.value
  try {
    const { data } = await adapter.json<{ data: Receipt }>(sheets + '/commands', {
      method: 'POST', body: command.body, headers: {
        'Content-Type': 'application/json', 'If-Match': command.etag, 'Idempotency-Key': command.id,
      },
    })
    if (data.command_id !== command.id || data.state !== 'committed' || !data.receipt_id) return
    pending.value = undefined
    receipt.value = data.receipt_id
    await readCell()
    await refresh()
  } catch (failure) {
    const status = (failure as { status?: number })?.status
    if (status && status >= 400 && status < 500 && ![408, 429].includes(status)) {
      pending.value = undefined
      projection.value = undefined
    }
    throw failure
  }
}
watch(spreadsheet, ready => {
  if (ready && sheet.value && can('read')) void perform('Загрузка ячейки', readCell)
})
</script>

<template>
  <section class="office" :class="{ standalone }">
    <header class="office-head">
      <FxButton
        quaternary
        circle
        aria-label="Вернуться в папку"
        @click="router.push(back)"
      >
        <template #icon><FxIconBox :component="ArrowLeft" /></template>
      </FxButton>
      <nav aria-label="Путь на диске">
        <div class="folders">
          <NuxtLink :to="fileLink(null)">{{ rootLabel }}</NuxtLink>
          <template v-if="folder && folder !== driveId">
            <ChevronRight :size="14" />
            <NuxtLink :to="fileLink(folder)">{{ folderLabel }}</NuxtLink>
          </template>
        </div>
        <ChevronRight class="separator" :size="14" />
        <FileText class="doc-icon" :size="20" />
        <DriveDocumentTitle
          v-if="info && info.abilities.edit && can('redact')"
          ref="title"
          :name="info.name"
          :sequence="info.sequence"
          :rename="rename"
        />
        <h1 v-else-if="info">{{ info.name }}</h1>
      </nav>
      <template v-if="revision">
        <span class="mode">{{ revision.pin ? 'Только просмотр · закреплённая редакция' : can('redact') ? 'Редактирование' : 'Только просмотр' }}</span>
        <FxPopover
          trigger="click" placement="bottom-end" :show="reviewOpen"
          :theme-overrides="{ padding: '0', borderRadius: 'var(--radius-lg)', color: 'var(--color-bg-elevated)' }"
          @update:show="$event ? reviewOpen = true : closeReview()"
        >
          <template #trigger>
            <FxButton
              class="review-trigger" secondary aria-label="Проверка" :aria-expanded="reviewOpen"
              :title="'Текущая версия ' + revision.head.version" @keydown.esc="closeReview"
            >
              <template #icon><FxIconBox :component="ClipboardCheck" /></template>
              <span class="review-label">Проверка</span>
            </FxButton>
          </template>
          <div class="review-menu" role="dialog" aria-label="Проверка документа" @keydown.esc.stop="closeReview">
            <section>
              <strong>Текущая версия {{ revision.head.version }}</strong>
              <span>Контрольная точка {{ revision.head.checkpointVersion }}</span>
              <small>{{ revision.pin ? 'Закреплена редакция ' + revision.pin.version : can('redact') ? 'Редактирование' : 'Только просмотр' }}</small>
              <FxButton v-if="text && !revision.pin" size="small" secondary block
                @click="closeReview(); editorView?.openHistory()">
                <template #icon><FxIconBox :component="History" /></template>История изменений
              </FxButton>
              <FxButton v-if="can('review')" size="small" block type="primary"
                :disabled="!!task || !revision.head.revisionId || revision.head.version !== revision.head.checkpointVersion"
                @click="perform('Закрепление', review)">На проверку</FxButton>
              <small v-if="text && can('redact') && revision.head.version !== revision.head.checkpointVersion">
                Отправить на проверку можно после сохранения контрольной точки.
              </small>
            </section>
            <section v-if="text && (can('redact') || can('export'))">
              <strong>Обмен DOCX</strong>
              <input ref="filePicker" hidden type="file" accept=".docx" @change="importDocx">
              <template v-if="importFile && can('redact')">
                <span>{{ importFile.name }}</span>
                <small>При импорте оформление и часть элементов могут измениться.</small>
                <div class="review-actions">
                  <FxButton size="small" :disabled="!!task" @click="importFile = undefined">Отмена</FxButton>
                  <FxButton size="small" type="primary" :disabled="!!task"
                    @click="perform('Импорт', async () => { await exchange(importFile); importFile = undefined })">Импортировать</FxButton>
                </div>
              </template>
              <template v-else>
                <FxButton v-if="can('redact')" size="small" block secondary :disabled="!!task" @click="filePicker?.click()">
                  <template #icon><FxIconBox :component="Upload" /></template>Выбрать DOCX для импорта
                </FxButton>
                <FxButton v-if="can('export')" size="small" block secondary :disabled="!!task" @click="perform('Экспорт', () => exchange())">
                  <template #icon><FxIconBox :component="Download" /></template>Подготовить DOCX
                </FxButton>
              </template>
              <template v-if="job">
                <span role="status">{{ job.kind === 'export' ? 'Экспорт' : 'Импорт' }} · {{ jobLabels[job.state] ?? job.state }}</span>
                <FxButton v-if="job.state === 'completed' && job.kind === 'export' && can('export')" size="small" type="primary"
                  :disabled="!!task" @click="perform('Скачивание', download)">Скачать DOCX</FxButton>
                <FxButton v-else-if="job.state !== 'completed'" size="small" :disabled="!!task"
                  @click="perform('Проверка', checkJob)">Проверить состояние</FxButton>
              </template>
            </section>
            <section v-if="task" role="status">{{ task }}…</section>
          </div>
        </FxPopover>
      </template>
      <template v-if="info">
        <FxButton
          quaternary
          :aria-label="standalone ? 'Открыть на диске' : 'На весь экран'"
          :title="standalone ? 'Открыть на диске' : 'На весь экран'"
          @click="router.push(standalone ? embedded : direct)"
        >
          <template #icon><FxIconBox :component="standalone ? Minimize2 : Maximize2" /></template>
        </FxButton>
        <FxButton type="primary" aria-label="Поделиться" @click="share">
          <template #icon><FxIconBox :component="Share2" /></template
          ><span class="share">Поделиться</span>
        </FxButton>
      </template>
    </header>
    <div v-if="manualLink" class="fallback">
      <input
        readonly
        :value="manualLink"
        aria-label="Ссылка на документ"
        @focus=";($event.target as HTMLInputElement).select()"
      />
      <FxButton size="small" @click="manualLink = ''">Закрыть</FxButton>
    </div>
    <FxAlert v-if="deniedError || !valid" type="error" role="alert">Документ или редакция недоступны.</FxAlert>
    <FxAlert v-else-if="conflictPlan" type="warning" role="region" aria-label="Разрешение конфликтов">
      Обнаружены конфликты ({{ conflictPlan.conflicts.length }}). Выберите решение по каждому фрагменту перед применением.
    </FxAlert>
    <FxAlert
      v-else-if="query.error.value"
      type="error"
      role="alert"
      retry-label="Повторить"
      :retrying="query.isFetching.value"
      @retry="refresh"
    >
      Не удалось обновить сведения о документе.
    </FxAlert>
    <article v-if="revision?.pin" class="pinned">
      <h2>Закреплённая редакция {{ revision.pin.version }}</h2>
      <p>На проверку передана редакция {{ revision.pin.revisionId }}. Изменения текущей версии её не меняют.</p>
      <FxButton @click="router.push({ query: { ...route.query, revisionId: undefined } })">Перейти к текущей версии</FxButton>
    </article>
    <article v-else-if="info && spreadsheet" class="workbook">
      <h2>Таблица</h2>
      <p>Доступны просмотр ячейки и ввод чисел. Импорт и экспорт книг пока недоступны.</p>
      <form class="sheet-row" @submit.prevent="perform('Чтение', readCell)">
        <label>Лист <input v-model.trim="sheet" required maxlength="255" :disabled="!!task || !!pending"></label>
        <label>Ячейка <input v-model="address" required maxlength="10" :disabled="!!task || !!pending"></label>
        <FxButton attr-type="submit" :disabled="!!task || !!pending || !point || !sheet">Открыть ячейку</FxButton>
      </form>
      <section v-if="projection" class="sheet-row">
        <strong>{{ address }}</strong>
        <span>{{ activeCell?.display_text ?? activeCell?.literal ?? 'Пусто' }}</span>
        <label v-if="editableCell">Новое число <input v-model="cell" inputmode="decimal" :disabled="!!task || !!pending"></label>
        <span v-else>Только просмотр</span>
        <FxButton v-if="editableCell || (pending && can('redact'))" :disabled="!!task || !cell.trim() || !Number.isFinite(Number(cell))"
          @click="perform('Сохранение', commitCell)">{{ pending ? 'Проверить команду' : 'Записать число' }}</FxButton>
      </section>
      <p v-if="pending" role="status">Ожидается подтверждение. Повторная проверка использует ту же команду.</p>
      <p v-else-if="receipt" role="status">Изменение принято. Квитанция {{ receipt }}</p>
    </article>
    <DriveDocument
      ref="editorView"
      v-else-if="info && text && revision?.mode === 'head'"
      :key="id"
      :id="id"
      :name="info.name"
      :parent="info.parent_id ?? info.drive_id"
      @share="share"
      @rename="title?.focus()"
    />
    <article v-else-if="info" class="pinned">
      <p>Для этого формата редактор недоступен. Шаблон можно открыть после подключения поддерживаемого редактора.</p>
      <FxButton @click="router.push(back)">{{ fromRecent ? 'Вернуться к недавним документам' : 'Вернуться к файлу в папке' }}</FxButton>
    </article>
    <FxSpin v-else-if="!query.error.value && !deniedError && valid" />
  </section>
</template>
<style scoped lang="scss">
.sheet-row { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; padding: 8px 14px; }
.mode { color: var(--color-text-muted); font-size: 13px; margin-inline: 8px; }
.review-menu {
  width: min(312px, calc(100vw - 32px));
  max-height: min(70dvh, 560px);
  overflow: auto;
  color: var(--color-text);
  overflow-wrap: anywhere;
  section { display: grid; gap: 9px; padding: 16px; }
  section + section { border-top: 1px solid var(--color-border); }
  small { font-size: 12px; color: var(--color-text-muted); }
}
.review-actions { display: flex; justify-content: flex-end; gap: 8px; }
.office-head { container-type: inline-size; }
@container (max-width: 860px) {
  .mode, .review-label, .share { display: none; }
}
.workbook, .pinned { padding: 16px; overflow: auto; overflow-wrap: anywhere; }
.sheet-row input { max-width: 100%; border: 1px solid var(--color-border); border-radius: 6px; padding: 6px; }
.office {
  height: 100%;
  display: flex;
  flex-direction: column;
  min-width: 0;
  color: var(--color-text);
  background: var(--color-bg-elevated);
  border: 1px solid var(--color-border);
  border-radius: 12px;
  overflow: hidden;
  font-size: 14px;
}
.office.standalone {
  border: none;
  border-radius: 0;
}
.office-head,
nav,
.folders,
.fallback {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
}
.office-head,
.fallback {
  padding: 9px 14px;
  border-bottom: 1px solid var(--color-border);
}
nav,
input {
  flex: 1;
}
nav {
  color: var(--color-text-muted);
}
nav svg {
  flex: none;
}
.doc-icon {
  color: var(--color-action-primary);
}
.folders {
  max-width: 54%;
  overflow: auto;
  scrollbar-width: thin;
}
.folders a,
h1 {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: inherit;
  text-decoration: none;
  min-width: 5em;
}
.folders a:hover {
  color: var(--color-link);
  text-decoration: underline;
}
h1 {
  margin: 0;
  font-size: 16px;
  color: var(--color-text);
}
@media (max-width: 800px) {
  .office-head {
    padding: 6px;
    gap: 2px;
  }
  .share,
  .separator {
    display: none;
  }
  nav {
    flex-wrap: wrap;
    gap: 0;
  }
  .folders {
    max-width: 100%;
    width: 100%;
    font-size: 12px;
  }
  nav h1 {
    max-width: calc(100% - 22px);
  }
}
@media print {
  .office-head,
  .fallback {
    display: none;
  }
}
</style>
