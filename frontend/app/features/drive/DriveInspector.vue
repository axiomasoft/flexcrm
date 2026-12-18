<script setup lang="ts">
import {
  VaulterFolderPicker, VaulterGrantsPanel, VaulterSharePanel, VaulterViewer, VIEWER_KEYS, builtinViewers,
  createViewerRegistry, humanByteSize, provideVaulterClient, provideViewerRegistry,
  type FileRevision, type GrantList, type Node, type Share,
} from '@vaulter/vue'
import { computed, defineComponent, h, onMounted, onScopeDispose, provide, reactive, ref, shallowRef, type App } from 'vue'
import FxButton from '~/components/ui/FxButton.vue'
import { FxDrawer, FxDrawerContent, FxSpin, useMessage } from '~/components/ui/controls'
import { createDriveAdapter, isDriveDenied } from './driveAdapter'

type Activity = { id: string; createdAt: string; verb: string }
type Inspector = {
  node: Node
  capabilities: string[]
  sections: {
    access: { kind: 'direct' | 'inherited' | 'policy'; role: string; expiresAt: string | null }[]
    activity?: { items: Activity[]; nextCursor: string | null }
  }
}
type MovePreview = {
  sourceEtag: string
  targetEtag: string
  conflicts: string[]
  aclChanges: { directRetained: number; inheritedLost: number; inheritedGained: number; expandedSubjects: number }
  confirmation: string | null
}
type DriveCommand = { key: string; id: string; etag: string } & (
  | { kind: 'add'; file: File }
  | { kind: 'restore'; revision: string }
  | { kind: 'copy'; target: string }
)
type Destination = { action: 'move' | 'copy' | 'restore'; node: Node }

// The owner keys this drawer by workspace, drive, node and pinned revision.
const { driveId, nodeId, revisionId, allowRestore } = defineProps<{
  driveId: string
  nodeId: string | null
  revisionId?: string | null
  allowRestore: boolean
}>()
const emit = defineEmits<{ close: []; changed: []; denied: [] }>()
const message = useMessage()
const stop = new AbortController()
const adapter = createDriveAdapter({ signal: stop.signal, onDenied: deny })
const { client } = adapter
const panel = shallowRef<Inspector>()
const node = computed(() => panel.value?.node)
const busy = ref(false)
const pending = shallowRef<DriveCommand>()
adapter.signal.addEventListener('abort', clearInspector, { once: true })
const error = ref('')
const trash = shallowRef<Node[]>([])
const versions = shallowRef<FileRevision[]>([])
const activity = shallowRef<Activity[]>([])
const trashCursor = ref<string | null>(null)
const versionsCursor = ref<string | null>(null)
const activityCursor = ref<string | null>(null)
const picker = shallowRef<Destination>()
const preview = shallowRef<MovePreview & { target: Node; key: string }>()
const retryPreview = ref<string>()
const initiator = import.meta.client ? document.activeElement : null
const origins = { direct: 'Прямой доступ', inherited: 'По наследованию', policy: 'Правило диска' }
const roles: Record<string, string> = { owner: 'Владелец', organizer: 'Организатор', writer: 'Редактор', commenter: 'Комментатор', reader: 'Читатель', previewer: 'Просмотр', reviewer: 'Рецензент' }
const date = (value: string) => new Date(value).toLocaleString('ru-RU')
function mutation(action?: 'grant_add' | 'grant_revoke' | 'share_add' | 'share_revoke') {
  if (pending.value || (action && !writable(action))) throw new Error('Действие недоступно')
  return adapter.forMutation(crypto.randomUUID())
}
const can = (section: string) => panel.value?.capabilities.includes(section) === true
const abilities = {
  move: 'move', copy: 'copy', trash: 'trash', revision_add: 'edit', revision_restore: 'edit',
  grant_add: 'manage', grant_revoke: 'manage', share_add: 'share', share_revoke: 'share',
} as const
function writable(action: keyof typeof abilities) {
  return can(action) && node.value?.abilities[abilities[action]] === true
}
const restorable = (item: Node) => allowRestore && item.abilities.restore
const opened = reactive({ revisions: !!revisionId, activity: false, grants: false, shares: false, preview: false })
type Section = keyof typeof opened
const grants = shallowRef<GrantList>()
const shares = shallowRef<Share[]>([])
const path = '/api/v1/files/nodes/' + encodeURIComponent(nodeId ?? '')
const provider = { provide } as unknown as App
// The package's default file link opens an unsigned URL. Use the same signed read as the file list.
const fileViewer = defineComponent({
  inheritAttrs: false,
  setup: () => () => node.value?.file && node.value.abilities.download
    ? h(FxButton, { disabled: busy.value, onClick: () => run(() => download(node.value!)) },
        () => 'Скачать текущую версию')
    : h('p', 'Предпросмотр недоступен.'),
})
provideViewerRegistry(provider, createViewerRegistry({
  ...builtinViewers(),
  [VIEWER_KEYS.download]: fileViewer,
  [VIEWER_KEYS.unsupported]: fileViewer,
}))
provideVaulterClient(provider, {
  ...client,
  nodes: {
    ...client.nodes,
    async children(id, query) {
      if (id !== driveId) throw new Error('Диск изменился')
      const limit = query?.perPage ?? 50
      const page = await adapter.page({ driveId, parentId: query?.parent, kind: 'folder', cursor: query?.cursor, limit })
      return { data: page.items, meta: { next_cursor: page.nextCursor, per_page: limit } }
    },
    async getWithIncludes(id) {
      const current = await client.nodes.get(id)
      const page = await adapter.page({ driveId, parentId: id, limit: 1 }, stop.signal)
      return { ...current, breadcrumb: page.breadcrumbs.slice(1) }
    },
  },
  files: {
    ...client.files,
    async download(id) {
      const blob = await client.files.download(id)
      adapter.assertCurrent()
      return blob
    },
  },
  grants: {
    ...client.grants,
    create: (id, input) => mutation('grant_add').grants.create(id, {
      ...input, expiresAt: input.expiresAt ? new Date(input.expiresAt).toISOString() : undefined,
    }),
    revoke: (id, grant, options) => mutation('grant_revoke').grants.revoke(id, grant, options),
  },
  shares: {
    ...client.shares,
    async create(id, input) {
      const expiry = Date.parse(input?.expiresAt ?? '')
      if (!input || input.audience !== 'authenticated' || !Number.isFinite(expiry) || expiry <= Date.now()) {
        message.warning('Укажите будущую дату окончания доступа.')
        throw new Error('Срок ссылки не указан')
      }
      return mutation('share_add').shares.create(id, { ...input, expiresAt: new Date(expiry).toISOString() })
    },
    revoke: (id, share, options) => mutation('share_revoke').shares.revoke(id, share, options),
  },
})

function clearInspector() {
  pending.value = undefined
  grants.value = undefined
  shares.value = []
  panel.value = undefined
  trash.value = []
  versions.value = []
  activity.value = []
  trashCursor.value = null
  versionsCursor.value = null
  activityCursor.value = null
  picker.value = undefined
  preview.value = undefined
  retryPreview.value = undefined
}
function deny() {
  if (stop.signal.aborted) return
  stop.abort()
  error.value = 'Объект недоступен.'
  emit('denied')
}
function close() {
  if (pending.value && !window.confirm('Результат не подтверждён. Закрыть без повтора?')) return
  stop.abort()
  emit('close')
}
onScopeDispose(() => {
  stop.abort()
  if (import.meta.client && initiator instanceof HTMLElement && initiator.isConnected) initiator.focus()
})
async function run(work: () => Promise<void>) {
  if (busy.value || adapter.signal.aborted || (pending.value && work !== retryCommand && work !== cancelCommand)) return
  busy.value = true
  error.value = ''
  try { await work() }
  catch (failure) {
    if (adapter.signal.aborted) return
    const status = (failure as { status?: number })?.status
    if (isDriveDenied(failure)) {
      deny()
    } else if (status === 409 || status === 412) {
      const target = preview.value?.target.id ?? retryPreview.value
      clearInspector()
      error.value = 'Объект изменился или имя занято. Обновите данные.'
      if (target) {
        try {
          await reload()
          adapter.assertCurrent()
          if (writable('move')) {
            retryPreview.value = target
            error.value = 'Папка или права изменились. Проверьте перемещение ещё раз.'
          }
        } catch (reason) {
          if (isDriveDenied(reason)) deny()
        }
      }
    } else error.value = 'Не удалось подтвердить результат. Обновите данные перед повтором.'
  } finally { busy.value = false }
}
async function loadInspector(withActivity = false, cursor?: string | null) {
  const query = new URLSearchParams()
  for (const section of ['properties', 'access']) query.append('sections[]', section)
  if (withActivity) query.append('sections[]', 'activity')
  if (cursor) query.set('cursor', cursor)
  const data = await adapter.json<Inspector>(path + '/inspector?' + query, { signal: stop.signal })
  if (data.node.id !== nodeId || data.node.drive_id !== driveId) throw Object.assign(new Error(), { status: 404 })
  adapter.assertCurrent()
  panel.value = data
  if (withActivity || !can('activity')) {
    activity.value = [...(cursor && can('activity') ? activity.value : []), ...(data.sections.activity?.items ?? [])]
    activityCursor.value = data.sections.activity?.nextCursor ?? null
  }
  if (!can('revisions')) {
    versions.value = []
    versionsCursor.value = null
  }
  if (!writable('move')) {
    preview.value = undefined
    retryPreview.value = undefined
  }
  if (!can('grants')) grants.value = undefined
  if (!can('shares')) shares.value = []
}
async function loadVersions(cursor?: string | null) {
  if (!node.value?.file || !can('revisions')) return
  const page = await client.files.revisions(node.value.id, { cursor })
  adapter.assertCurrent()
  versions.value = [...(cursor ? versions.value : []), ...page.data]
  versionsCursor.value = page.meta.next_cursor
}
async function loadTrash(cursor?: string | null) {
  const page = await client.trash.list(driveId, { cursor })
  adapter.assertCurrent()
  trash.value = [...(cursor ? trash.value : []), ...page.data]
  trashCursor.value = page.meta.next_cursor
}
async function reload() {
  preview.value = undefined
  retryPreview.value = undefined
  if (nodeId === null) return loadTrash()
  await loadInspector()
  for (const section of ['revisions', 'activity', 'grants', 'shares'] as const) {
    if (opened[section]) await loadSection(section)
  }
}
function toggle(section: Section, event: Event) {
  const open = (event.currentTarget as HTMLDetailsElement).open
  if (open === opened[section]) return
  opened[section] = open
  if (open) void run(() => loadSection(section))
}
async function loadSection(section: Section) {
  if (!can(section) || !nodeId) return
  if (section === 'activity') return loadInspector(true)
  // The package panels always render a creation form. Use the same typed list for read-only access.
  if (section === 'grants' && !writable('grant_add')) {
    const list = await client.grants.listTagged(nodeId)
    adapter.assertCurrent()
    grants.value = list
  }
  if (section === 'shares' && !writable('share_add')) {
    const list = await client.shares.list(nodeId)
    adapter.assertCurrent()
    shares.value = list
  }
  if (section !== 'revisions') return
  await loadVersions()
  const seen = new Set<string>()
  while (revisionId && versionsCursor.value && !versions.value.some(v => v.id === revisionId)) {
    stop.signal.throwIfAborted()
    const previous = versionsCursor.value
    if (seen.has(previous)) throw new Error()
    seen.add(previous)
    await loadVersions(previous)
  }
}
async function revokeGrant(id: string) {
  if (!nodeId || !grants.value || !writable('grant_revoke')) return
  await mutation('grant_revoke').grants.revoke(nodeId, id, { etag: grants.value.etag })
  adapter.assertCurrent()
  await reload()
}
async function revokeShare(share: Share) {
  if (!nodeId || !writable('share_revoke')) return
  await mutation('share_revoke').shares.revoke(nodeId, share.id, { etag: share.etag })
  adapter.assertCurrent()
  await reload()
}
onMounted(() => run(reload))
async function link(revision?: FileRevision) {
  if (!node.value) return
  const url = new URL('/drive/files', window.location.origin)
  url.searchParams.set('drive', driveId)
  url.searchParams.set('node', node.value.id)
  if (revision) url.searchParams.set('revision', revision.id)
  await navigator.clipboard.writeText(url.href)
  adapter.assertCurrent()
  message.success('Ссылка скопирована. Для открытия нужен доступ к объекту.')
}
async function download(file: Node, revision?: FileRevision) {
  if (!file.abilities.download || file.id !== nodeId || (revisionId && !revision)) return
  const blob = revision
    ? await client.files.downloadRevision(file.id, revision.id)
    : await client.files.download(file.id)
  adapter.assertCurrent()
  if (!revision) await adapter.recordView(file)
  stop.signal.throwIfAborted()
  adapter.assertCurrent()
  const anchor = document.createElement('a')
  anchor.href = URL.createObjectURL(blob)
  anchor.download = file.name
  anchor.click()
  setTimeout(() => URL.revokeObjectURL(anchor.href), 1000)
}
// Preserve the original request in this drawer until receipt, refusal or explicit cancellation.
async function sendCommand(command: DriveCommand) {
  adapter.assertCurrent()
  const { id, etag, key } = command
  const writer = adapter.forMutation(key)
  pending.value = command
  try {
    const receipt = command.kind === 'add'
      ? await writer.files.addRevision(id, command.file, { etag })
      : command.kind === 'restore'
        ? await writer.files.restoreRevision(id, command.revision, { etag })
        : await writer.nodes.copy(id, command.target)
    if (!receipt?.id || (command.kind === 'copy' && receipt.id === id)) throw new Error()
  } catch (failure) {
    adapter.assertCurrent()
    const { status, code } = (failure ?? {}) as { status?: number; code?: string }
    if (!status || status >= 500 || (command.kind === 'add' && status === 409 && code === 'upload_completion_in_progress')) {
      error.value = 'Результат не подтверждён. Можно повторить операцию с исходными данными.'
      return
    }
    pending.value = undefined
    throw failure
  }
  adapter.assertCurrent()
  // A later failure refreshing the panel must never turn a completed write into a retry.
  pending.value = undefined
  emit('changed')
  if (command.kind !== 'copy') await reload()
}
async function retryCommand() {
  if (pending.value) await sendCommand(pending.value)
}
async function cancelCommand() {
  clearInspector()
  await reload()
}
function upload(event: Event, file: Node) {
  const input = event.target as HTMLInputElement
  const selected = input.files?.[0]
  input.value = ''
  if (selected && writable('revision_add')) void run(() => sendCommand({
    kind: 'add', id: file.id, etag: file.etag, file: selected, key: crypto.randomUUID(),
  }))
}
async function restoreRevision(file: Node, revision: FileRevision) {
  if (!writable('revision_restore') || !window.confirm('Создать новую текущую версию из выбранной редакции?')) return
  await sendCommand({ kind: 'restore', id: file.id, etag: file.etag, revision: revision.id, key: crypto.randomUUID() })
}
async function remove(item: Node) {
  if (!writable('trash') || !window.confirm('Переместить объект в корзину?')) return
  await mutation().nodes.trash(item.id, { etag: item.etag })
  adapter.assertCurrent()
  emit('changed')
  close()
}
function post<T>(action: string, body: object, key?: string) {
  return adapter.json<T>(path + '/' + action, {
    method: 'POST', signal: stop.signal, body: JSON.stringify(body),
    headers: { 'Content-Type': 'application/json', ...(key ? { 'Idempotency-Key': key } : {}) },
  })
}
async function review(targetId: string) {
  preview.value = undefined
  await loadInspector()
  const target = await client.nodes.get(targetId)
  if (!writable('move') || target.drive_id !== driveId || target.id !== targetId || target.kind !== 'folder')
    throw Object.assign(new Error(), { status: 403 })
  retryPreview.value = targetId
  const result = await post<MovePreview>('move-preview', { targetId, sourceEtag: node.value!.etag, targetEtag: target.etag })
  if (result.sourceEtag !== node.value!.etag || result.targetEtag !== target.etag) throw new Error()
  preview.value = { ...result, target, key: crypto.randomUUID() }
  retryPreview.value = undefined
}
async function picked(folder: string | null) {
  const choice = picker.value
  picker.value = undefined
  if (!choice || !(choice.action === 'restore' ? restorable(choice.node) : writable(choice.action))) return
  const targetId = folder ?? (await adapter.page({ driveId, limit: 1 }, stop.signal)).breadcrumbs[0]?.id
  if (!targetId) throw new Error()
  stop.signal.throwIfAborted()
  if (choice.action === 'move') return review(targetId)
  if (choice.action === 'copy') {
    return sendCommand({ kind: 'copy', id: choice.node.id, etag: choice.node.etag, target: targetId, key: crypto.randomUUID() })
  }
  await mutation().nodes.restore(choice.node.id, { etag: choice.node.etag, destinationId: targetId, onConflict: 'fail' })
  await loadTrash()
  adapter.assertCurrent()
  emit('changed')
}
async function confirmMove() {
  if (!writable('move') || !preview.value?.confirmation) return
  const { target, sourceEtag, targetEtag, confirmation, key } = preview.value
  const result = await post<{ data: Node }>('move-confirmed', { targetId: target.id, sourceEtag, targetEtag, confirmation }, key)
  if (result.data.id !== nodeId || result.data.parent_id !== target.id) throw new Error()
  adapter.assertCurrent()
  emit('changed')
  close()
}
function confirmAccess(event: Event, publish: boolean) {
  const expiry = (event.target as HTMLFormElement).querySelector<HTMLInputElement>('input[type="datetime-local"]')?.value
  if (busy.value || pending.value || !writable(publish ? 'share_add' : 'grant_add') || !navigator.onLine) {
    message.warning('Действие недоступно.')
  } else if ((publish || expiry) && (!expiry || !(Date.parse(expiry) > Date.now()))) {
    message.warning('Укажите будущую дату окончания доступа.')
  } else if (window.confirm(publish
    ? 'Создать ссылку для вошедших пользователей до ' + date(expiry!) + '?' : 'Выдать выбранные права?')) {
    return
  }
  event.preventDefault()
  event.stopPropagation()
}
</script>

<template>
  <FxDrawer show placement="right" width="min(360px, 100vw)" :close-on-esc="!picker" @update:show="!$event && close()">
    <FxDrawerContent :title="nodeId ? 'Свойства' : 'Корзина'" closable>
      <section class="fx-work inspector" data-vaulter-theme :aria-busy="busy">
        <FxSpin v-if="busy" />
        <p v-if="error" role="alert">{{ error }}</p>
        <div v-if="pending && !busy" class="actions">
          <FxButton type="primary" :disabled="busy" @click="run(retryCommand)">Повторить отправку</FxButton>
          <FxButton :disabled="busy" @click="run(cancelCommand)">Отменить повтор</FxButton>
        </div>
        <FxButton v-else-if="retryPreview && !pending" :disabled="busy" @click="run(() => review(retryPreview!))">Новый предпросмотр</FxButton>
        <FxButton v-else-if="error && !adapter.signal.aborted" :disabled="busy" @click="run(reload)">Обновить</FxButton>
        <template v-if="nodeId === null">
          <p v-if="!busy && !error && !trash.length">Корзина пуста</p>
          <article v-for="item in trash" :key="item.id">
            {{ item.name }}
            <template v-if="restorable(item)">
              <FxButton :disabled="busy" @click="picker = { action: 'restore', node: item }">Восстановить в папку</FxButton>
              <FxButton :disabled="busy" @click="run(async () => {
                await mutation().nodes.restore(item.id, { etag: item.etag, onConflict: 'fail' })
                adapter.assertCurrent()
                emit('changed')
                await loadTrash()
              })">На прежнее место</FxButton>
            </template>
          </article>
          <FxButton v-if="trashCursor" @click="run(() => loadTrash(trashCursor))">Ещё объекты</FxButton>
        </template>
        <div v-if="panel && node" class="properties" :inert="busy || !!pending">
          <h2>{{ node.name }}</h2>
          <small>{{ date(node.updated_at) }} · {{ node.file ? humanByteSize(node.file.size_bytes) : node.kind === 'folder' ? 'Папка' : 'Документ' }}</small>
          <details v-if="node.file && can('preview') && !revisionId" :open="opened.preview" @toggle="toggle('preview', $event)">
            <summary>Предпросмотр</summary>
            <VaulterViewer v-if="opened.preview" :key="node.etag" :node="node" readonly />
          </details>
          <FxButton @click="run(() => link())">Внутренняя ссылка</FxButton>
          <div class="actions" :inert="busy">
            <FxButton v-if="writable('move')" @click="picker = { action: 'move', node }">Переместить</FxButton>
            <FxButton v-if="writable('copy')" @click="picker = { action: 'copy', node }">Копировать</FxButton>
            <FxButton v-if="writable('trash')" @click="run(() => remove(node!))">В корзину</FxButton>
          </div>
          <article v-if="preview" aria-live="polite">
            <h3>Перемещение в «{{ preview.target.name }}»</h3>
            <p v-if="preview.conflicts.length">Имя занято. Выберите другую папку.</p>
            <p>Прямых прав сохранится {{ preview.aclChanges.directRetained }}. По наследованию добавится {{ preview.aclChanges.inheritedGained }}, исчезнет {{ preview.aclChanges.inheritedLost }}.</p>
            <strong v-if="preview.aclChanges.expandedSubjects">Права расширятся у {{ preview.aclChanges.expandedSubjects }} получателей.</strong>
            <FxButton v-if="preview.confirmation && !preview.conflicts.length && writable('move')" type="primary" :disabled="busy" @click="run(confirmMove)">Подтвердить перемещение</FxButton>
            <FxButton :disabled="busy" @click="preview = undefined">Отменить</FxButton>
          </article>
          <details open>
            <summary>Мой доступ</summary>
            <p v-for="(reason, index) in panel.sections.access" :key="index">
              {{ origins[reason.kind] }} · {{ roles[reason.role] ?? reason.role }}
              <span v-if="reason.expiresAt"> до {{ date(reason.expiresAt) }}</span>
            </p>
          </details>
          <details v-if="can('grants')" :open="opened.grants" @toggle="toggle('grants', $event)" @submit.capture="confirmAccess($event, false)">
            <summary>Управление доступом</summary>
            <VaulterGrantsPanel v-if="opened.grants && writable('grant_add')" :node-id="node.id" :roles="['reader', 'commenter', 'writer']" @granted="run(reload)">
              <template #item="{ grant, revoke }">
                {{ grant.subject.type }}#{{ grant.subject.id }} · {{ roles[grant.role] ?? grant.role }} · {{ grant.scope }}
                <span v-if="grant.expires_at"> до {{ date(grant.expires_at) }}</span>
                <FxButton v-if="writable('grant_revoke')" :aria-label="'Revoke ' + grant.subject.type + '#' + grant.subject.id" @click="run(async () => { await revoke(); await reload() })">Отозвать</FxButton>
              </template>
              <template #subject="{ setSubject, subjectId }">
                <label>Идентификатор сотрудника
                  <input required :value="subjectId" pattern="[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}" @input="setSubject({ type: 'org_user', id: ($event.target as HTMLInputElement).value.trim() })" />
                </label>
              </template>
            </VaulterGrantsPanel>
            <template v-else-if="opened.grants && grants">
              <p v-if="!grants.data.length">Нет выданных прав.</p>
              <p v-for="grant in grants.data" :key="grant.id">
                {{ grant.subject.type }}#{{ grant.subject.id }} · {{ roles[grant.role] ?? grant.role }} · {{ grant.scope }}
                <span v-if="grant.expires_at"> до {{ date(grant.expires_at) }}</span>
                <FxButton v-if="writable('grant_revoke')" @click="run(() => revokeGrant(grant.id))">Отозвать</FxButton>
              </p>
            </template>
          </details>
          <details v-if="can('shares')" :open="opened.shares" @toggle="toggle('shares', $event)" @submit.capture="confirmAccess($event, true)">
            <summary>Поделиться ссылкой</summary>
            <p v-if="writable('share_add')">Только для вошедших пользователей. Выберите срок действия.</p>
            <VaulterSharePanel v-if="opened.shares && writable('share_add')" :node-id="node.id" :audiences="['authenticated']" :roles="['reader']" :scopes="['item']">
              <template #item="{ share, revoke }">
                {{ share.expires_at ? date(share.expires_at) : 'Без срока' }}
                <FxButton v-if="writable('share_revoke')" @click="run(async () => { await revoke(); await reload() })">Отозвать</FxButton>
              </template>
            </VaulterSharePanel>
            <template v-else-if="opened.shares">
              <p v-for="share in shares" :key="share.id">
                {{ share.expires_at ? date(share.expires_at) : 'Без срока' }}
                <FxButton v-if="writable('share_revoke')" @click="run(() => revokeShare(share))">Отозвать</FxButton>
              </p>
            </template>
          </details>
          <p v-if="revisionId && !can('revisions')" role="alert">Закреплённая версия недоступна.</p>
          <details v-if="node.file && can('revisions')" :open="opened.revisions" @toggle="toggle('revisions', $event)">
            <summary>История версий</summary>
            <label v-if="writable('revision_add')">Добавить версию
              <input type="file" :disabled="busy || !!pending" @change="upload($event, node)" />
            </label>
            <p v-if="revisionId && !busy && !versions.some(v => v.id === revisionId)" role="alert">Закреплённая версия недоступна.</p>
            <article v-for="version in versions" :key="version.id" :data-revision="version.id">
              <strong>Версия {{ version.number }} {{ version.is_head ? '· Текущая' : '' }} {{ revisionId === version.id ? '· По ссылке' : '' }}</strong>
              <small>{{ date(version.created_at) }} · {{ humanByteSize(version.size_bytes) }}</small>
              <div class="actions" :inert="busy">
                <FxButton v-if="node.abilities.download" size="small" @click="run(() => download(node!, version))">Скачать</FxButton>
                <FxButton size="small" @click="run(() => link(version))">Ссылка на версию</FxButton>
                <FxButton v-if="!version.is_head && writable('revision_restore')" size="small" @click="run(() => restoreRevision(node!, version))">Восстановить версию</FxButton>
              </div>
            </article>
            <FxButton v-if="versionsCursor" @click="run(() => loadVersions(versionsCursor))">Ещё версии</FxButton>
          </details>
          <details v-if="can('activity')" :open="opened.activity" @toggle="toggle('activity', $event)">
            <summary>Журнал</summary>
            <p v-if="!activity.length">Записей пока нет</p>
            <p v-for="event in activity" :key="event.id">{{ date(event.createdAt) }} · {{ event.verb }}</p>
            <FxButton v-if="activityCursor" @click="run(() => loadInspector(true, activityCursor))">Ещё события</FxButton>
          </details>
        </div>
        <VaulterFolderPicker v-if="picker" open :drive-id="driveId" :node="picker.node" root-label="Корень диска"
          @close="picker = undefined" @picked="id => run(() => picked(id))">
          <template #header>Папка назначения</template>
          <template #empty>Вложенных папок нет</template>
          <template #footer="{ moveHere, canMoveHere, cancel }">
            <FxButton :disabled="!canMoveHere" @click="moveHere">Выбрать папку</FxButton>
            <FxButton @click="cancel">Отменить</FxButton>
          </template>
        </VaulterFolderPicker>
      </section>
    </FxDrawerContent>
  </FxDrawer>
</template>

<style scoped>
.inspector, .properties, article { display: grid; gap: 12px; overflow-wrap: anywhere; min-width: 0; }
.inspector > *, .properties > *, .inspector :deep(input) { min-width: 0; max-width: 100%; }
.actions, .inspector :deep(form) { display: flex; flex-wrap: wrap; gap: 8px; }
details, article { padding-block: 12px; border-top: 1px solid var(--color-border); }
summary { cursor: pointer; font-weight: 600; margin-bottom: 8px; }
.inspector :deep(img) { max-width: 100%; max-height: 240px; object-fit: contain; }
</style>
