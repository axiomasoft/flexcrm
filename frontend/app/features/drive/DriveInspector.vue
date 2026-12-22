<script setup lang="ts">
import {
  VaulterFolderPicker, VaulterGrantsPanel, VaulterSharePanel, VaulterViewer, VIEWER_KEYS, builtinViewers,
  createViewerRegistry, humanByteSize, provideVaulterClient, provideViewerRegistry,
  type FileRevision, type Grant, type GrantList, type Node, type Share,
} from '@vaulter/vue'
import { computed, defineComponent, h, onMounted, onScopeDispose, provide, reactive, ref, shallowRef, type App } from 'vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { FxDrawer, FxDrawerContent, FxSpin, useMessage } from '~/components/ui/controls'
import DriveConfirmPopover from './DriveConfirmPopover.vue'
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
  | { kind: 'restoreTrash'; target?: string }
  | { kind: 'copy'; target: string }
)
type Destination = { action: 'move' | 'copy' | 'restore'; node: Node }
type AccessConfirmDraft = {
  publish: boolean
  form: HTMLFormElement
  subjectId: string
  role: string
  scope: string
  expiry: string
}
type RevisionWithMeta = FileRevision & {
  created_by?: string | null
  author?: { name?: string | null; label?: string | null; id?: string | number } | string | null
}
type TrashedNode = Node & {
  deleted_at?: string | null
  trashed_at?: string | null
  original_path?: string | null
}
type ErrorKind = 'denied' | 'conflict' | 'generic' | null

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
const errorKind = ref<ErrorKind>(null)
const trash = shallowRef<Node[]>([])
const versions = shallowRef<FileRevision[]>([])
const activity = shallowRef<Activity[]>([])
const trashCursor = ref<string | null>(null)
const versionsCursor = ref<string | null>(null)
const activityCursor = ref<string | null>(null)
const picker = shallowRef<Destination>()
const preview = shallowRef<MovePreview & { target: Node; key: string }>()
const retryPreview = ref<string>()
const activeConfirm = ref<string | null>(null)
const confirmClose = ref(false)
const accessConfirm = shallowRef<AccessConfirmDraft>()
const grantsPanelRef = ref<{ list: () => Promise<Grant[]>; grant: () => Promise<void> }>()
const sharesPanelRef = ref<{ list: () => Promise<Share[]>; create: () => Promise<void> }>()
const initiator = typeof document !== 'undefined' ? document.activeElement : null
const origins = { direct: 'Прямой доступ', inherited: 'По наследованию', policy: 'Правило диска' }
const roles: Record<string, string> = { owner: 'Владелец', organizer: 'Организатор', writer: 'Редактор', commenter: 'Комментатор', reader: 'Читатель', previewer: 'Просмотр', reviewer: 'Рецензент' }
const scopes: Record<string, string> = { item: 'Этот объект', subtree: 'С вложенными объектами' }
const audiences: Record<string, string> = { authenticated: 'Вошедшие пользователи', tenant: 'Участники компании', anyone: 'По ссылке' }
const pendingLabels: Record<DriveCommand['kind'], string> = {
  add: 'Загрузка новой версии',
  restore: 'Восстановление версии',
  restoreTrash: 'Восстановление из корзины',
  copy: 'Копирование объекта',
}
const date = (value: string) => new Date(value).toLocaleString('ru-RU')
const headNumber = computed(() => node.value?.file?.revision_number ?? versions.value.find(v => v.is_head)?.number)
const drawerTitle = computed(() => nodeId ? (node.value?.name || 'Свойства') : 'Корзина')
function revisionAuthor(version: FileRevision): string | null {
  const meta = version as RevisionWithMeta
  if (typeof meta.author === 'string' && meta.author.trim()) return meta.author.trim()
  if (meta.author && typeof meta.author === 'object') {
    const label = meta.author.name || meta.author.label || (meta.author.id !== undefined ? String(meta.author.id) : '')
    if (label.trim()) return label.trim()
  }
  if (typeof meta.created_by === 'string' && meta.created_by.trim()) return meta.created_by.trim()
  return null
}
function trashedAt(item: Node): string | null {
  const meta = item as TrashedNode
  return meta.trashed_at ?? meta.deleted_at ?? null
}
function trashedOrigin(item: Node): string | null {
  const meta = item as TrashedNode
  return meta.original_path?.trim() || null
}
function restoreDescription(version: FileRevision): string {
  const base = `Создастся новая текущая версия из редакции от ${date(version.created_at)}.`
  return headNumber.value != null
    ? `${base} Текущая версия ${headNumber.value} останется в истории.`
    : base
}
function panelErrorMessage(failure: unknown, fallback: string): string {
  const status = (failure as { status?: number })?.status
  if (status === 409 || status === 412) return 'Данные изменились. Обновите список перед повтором.'
  return fallback
}
function toggleConfirm(key: string) {
  activeConfirm.value = activeConfirm.value === key ? null : key
}
function closeConfirm(key?: string) {
  if (!key || activeConfirm.value === key) activeConfirm.value = null
}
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

function clearPending() {
  pending.value = undefined
  confirmClose.value = false
}
function clearInspector() {
  clearPending()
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
  activeConfirm.value = null
  accessConfirm.value = undefined
}
function deny() {
  if (stop.signal.aborted) return
  stop.abort()
  errorKind.value = 'denied'
  error.value = 'Объект недоступен.'
  emit('denied')
}
function forceClose() {
  confirmClose.value = false
  stop.abort()
  emit('close')
}
function close() {
  if (pending.value) {
    activeConfirm.value = null
    confirmClose.value = true
    return
  }
  forceClose()
}
onScopeDispose(() => {
  stop.abort()
  if (typeof document !== 'undefined' && initiator instanceof HTMLElement && initiator.isConnected) initiator.focus()
})
async function run(work: () => Promise<void>) {
  if (busy.value || adapter.signal.aborted || (pending.value && work !== retryCommand && work !== cancelCommand)) return
  busy.value = true
  error.value = ''
  errorKind.value = null
  try { await work() }
  catch (failure) {
    if (adapter.signal.aborted) return
    const status = (failure as { status?: number })?.status
    if (isDriveDenied(failure)) {
      deny()
    } else if (status === 409 || status === 412) {
      errorKind.value = 'conflict'
      if (nodeId === null) {
        activeConfirm.value = null
        error.value = 'Имя занято или исходная папка недоступна. Обновите корзину или выберите другую папку.'
        try {
          await loadTrash()
        } catch (reason) {
          if (isDriveDenied(reason)) deny()
        }
        return
      }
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
    } else {
      errorKind.value = 'generic'
      error.value = status === 422
        ? 'Сервер отклонил запрос. Проверьте данные перед повтором.'
        : 'Не удалось подтвердить результат. Обновите данные перед повтором.'
    }
  } finally { busy.value = false }
}
async function loadInspector({ withActivity, cursor, refreshVersions }: {
  withActivity?: boolean
  cursor?: string | null
  refreshVersions?: boolean
} = {}) {
  const query = new URLSearchParams()
  for (const section of ['properties', 'access']) query.append('sections[]', section)
  if (withActivity) query.append('sections[]', 'activity')
  if (cursor) query.set('cursor', cursor)
  const data = await adapter.json<Inspector>(path + '/inspector?' + query, { signal: stop.signal })
  if (data.node.id !== nodeId || data.node.drive_id !== driveId) throw Object.assign(new Error(), { status: 404 })
  adapter.assertCurrent()
  const previous = node.value
  const resetHistory = refreshVersions || previous?.etag !== data.node.etag
    || previous?.file?.revision_id !== data.node.file?.revision_id
    || previous?.file?.revision_number !== data.node.file?.revision_number
  panel.value = data
  if (withActivity || !can('activity')) {
    activity.value = [...(cursor && can('activity') ? activity.value : []), ...(data.sections.activity?.items ?? [])]
    activityCursor.value = data.sections.activity?.nextCursor ?? null
  }
  if (resetHistory || !can('revisions')) {
    if (activeConfirm.value?.startsWith('restore:')) activeConfirm.value = null
    versions.value = []
    versionsCursor.value = null
  }
  if (!writable('move')) {
    preview.value = undefined
    retryPreview.value = undefined
  }
  if (!can('grants')) grants.value = undefined
  if (!can('shares')) shares.value = []
  if (opened.revisions && resetHistory) await loadHistory()
}
async function loadVersions(cursor?: string | null) {
  if (!node.value?.file || !can('revisions')) return
  const page = await client.files.revisions(node.value.id, { cursor })
  adapter.assertCurrent()
  const file = node.value.file
  if (page.data.some(head => head.is_head && (
    (file.revision_id && head.id !== file.revision_id)
    || (file.revision_number != null && head.number !== file.revision_number)
  ))) {
    throw Object.assign(new Error('Версия файла изменилась'), { status: 409 })
  }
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
  activeConfirm.value = null
  if (nodeId === null) return loadTrash()
  await loadInspector({ withActivity: opened.activity, refreshVersions: true })
  for (const section of ['grants', 'shares'] as const) {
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
  if (section === 'activity') return loadInspector({ withActivity: true })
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
  if (section === 'revisions') await loadHistory()
}
async function loadHistory() {
  if (!node.value?.file || !can('revisions')) return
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
  activeConfirm.value = null
  if (!nodeId || !grants.value || !writable('grant_revoke')) return
  await mutation('grant_revoke').grants.revoke(nodeId, id, { etag: grants.value.etag })
  adapter.assertCurrent()
  await reload()
}
async function revokeShare(share: Share) {
  activeConfirm.value = null
  if (!nodeId || !writable('share_revoke')) return
  await mutation('share_revoke').shares.revoke(nodeId, share.id, { etag: share.etag })
  adapter.assertCurrent()
  await reload()
}
onMounted(() => run(reload))
async function copyText(text: string, okMessage: string) {
  try {
    await navigator.clipboard.writeText(text)
    adapter.assertCurrent()
    message.success(okMessage)
  } catch {
    message.info('Скопируйте ссылку вручную.')
  }
}
async function link(revision?: FileRevision) {
  if (!node.value) return
  const url = new URL('/drive/files', window.location.origin)
  url.searchParams.set('drive', driveId)
  url.searchParams.set('node', node.value.id)
  if (revision) url.searchParams.set('revision', revision.id)
  await copyText(url.href, 'Ссылка скопирована. Для открытия нужен доступ к объекту.')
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
async function executeCommand(command: DriveCommand) {
  const { id, etag, key } = command
  const writer = adapter.forMutation(key)
  switch (command.kind) {
    case 'add': return writer.files.addRevision(id, command.file, { etag })
    case 'restore': return writer.files.restoreRevision(id, command.revision, { etag })
    case 'copy': return writer.nodes.copy(id, command.target)
    case 'restoreTrash': {
      const restored = await writer.nodes.restore(id, { etag, destinationId: command.target, onConflict: 'fail' })
      if (restored.id !== id || (command.target && restored.parent_id !== command.target)) throw new Error()
      return restored
    }
  }
}
// Preserve the original request in this drawer until receipt, refusal or explicit cancellation.
async function sendCommand(command: DriveCommand) {
  adapter.assertCurrent()
  pending.value = command
  try {
    const receipt = await executeCommand(command)
    if (!receipt?.id || (command.kind === 'copy' && receipt.id === command.id)) throw new Error()
  } catch (failure) {
    adapter.assertCurrent()
    const { status, code } = (failure ?? {}) as { status?: number; code?: string }
    if (!status || status >= 500 || (command.kind === 'add' && status === 409 && code === 'upload_completion_in_progress')) {
      errorKind.value = 'generic'
      error.value = 'Результат не подтверждён. Можно повторить операцию с исходными данными.'
      return
    }
    clearPending()
    throw failure
  }
  adapter.assertCurrent()
  // A later failure refreshing the panel must never turn a completed write into a retry.
  clearPending()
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
  if (activeConfirm.value !== 'restore:' + revision.id) return
  activeConfirm.value = null
  if (!writable('revision_restore') || revision.is_head || !versions.value.includes(revision)) return
  await sendCommand({ kind: 'restore', id: file.id, etag: file.etag, revision: revision.id, key: crypto.randomUUID() })
}
async function remove(item: Node) {
  activeConfirm.value = null
  if (!writable('trash')) return
  await mutation().nodes.trash(item.id, { etag: item.etag })
  adapter.assertCurrent()
  emit('changed')
  forceClose()
}
function post<T>(action: string, body: object, key?: string) {
  return adapter.json<T>(path + '/' + action, {
    method: 'POST', signal: stop.signal, body: JSON.stringify(body),
    headers: { 'Content-Type': 'application/json', ...(key ? { 'Idempotency-Key': key } : {}) },
  })
}
const pickerLabels = {
  move: { title: 'Перемещение в папку', confirm: 'Переместить сюда' },
  copy: { title: 'Копирование в папку', confirm: 'Копировать сюда' },
  restore: { title: 'Восстановление в папку', confirm: 'Восстановить сюда' },
} as const
async function review(targetId: string) {
  preview.value = undefined
  await loadInspector()
  const target = await client.nodes.get(targetId)
  if (node.value?.kind === 'folder' && target.id === node.value.id) {
    errorKind.value = 'conflict'
    error.value = 'Нельзя переместить папку в саму себя.'
    return
  }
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
  await restoreTrash(choice.node, targetId)
}
async function restoreTrash(item: Node, target?: string) {
  if (!restorable(item)) return
  await sendCommand({ kind: 'restoreTrash', id: item.id, etag: item.etag, target, key: crypto.randomUUID() })
}
async function confirmMove() {
  if (!writable('move') || !preview.value?.confirmation) return
  const { target, sourceEtag, targetEtag, confirmation, key } = preview.value
  const result = await post<{ data: Node }>('move-confirmed', { targetId: target.id, sourceEtag, targetEtag, confirmation }, key)
  if (result.data.id !== nodeId || result.data.parent_id !== target.id) throw new Error()
  adapter.assertCurrent()
  emit('changed')
  forceClose()
}
function validateAccessForm(form: HTMLFormElement, publish: boolean): string | null {
  const expiry = form.querySelector<HTMLInputElement>('input[type="datetime-local"]')?.value?.trim() ?? ''
  if (busy.value || pending.value || !writable(publish ? 'share_add' : 'grant_add') || !navigator.onLine) {
    message.warning('Действие недоступно.')
    return null
  }
  if ((publish || expiry) && (!expiry || !(Date.parse(expiry) > Date.now()))) {
    message.warning('Укажите будущую дату окончания доступа.')
    return null
  }
  return expiry
}
function confirmAccess(event: Event, publish: boolean) {
  const form = event.target as HTMLFormElement
  event.preventDefault()
  event.stopPropagation()
  const expiry = validateAccessForm(form, publish)
  if (expiry === null) return
  activeConfirm.value = null
  const subjectInput = form.querySelector<HTMLInputElement>('input[type="text"], input:not([type])')
  const roleSelect = form.querySelector<HTMLSelectElement>('select[aria-label="Role"]')
  const scopeSelect = form.querySelector<HTMLSelectElement>('select[aria-label="Scope"]')
  accessConfirm.value = {
    publish,
    form,
    subjectId: subjectInput?.value?.trim() ?? '',
    role: roleSelect?.value ?? 'reader',
    scope: scopeSelect?.value ?? 'item',
    expiry,
  }
}
function submitConfirmedAccess() {
  const draft = accessConfirm.value
  accessConfirm.value = undefined
  if (!draft || !draft.form.isConnected) return
  if (!draft.form.reportValidity() || validateAccessForm(draft.form, draft.publish) !== draft.expiry) return
  // Await the panel's submit method so a rejected write stays inside the inspector.
  void run(async () => {
    try {
      if (draft.publish) await sharesPanelRef.value!.create()
      else await grantsPanelRef.value!.grant()
    } catch (failure) {
      if (adapter.signal.aborted || isDriveDenied(failure)) throw failure
      retryPreview.value = undefined
      errorKind.value = 'conflict'
      error.value = panelErrorMessage(failure, draft.publish
        ? 'Не удалось подтвердить создание ссылки. Обновите список перед повтором.'
        : 'Не удалось подтвердить выдачу прав. Обновите список перед повтором.')
      return
    }
    if (!draft.publish) await reload()
  })
}
async function refreshInspector() {
  await reload()
  await grantsPanelRef.value?.list()
  await sharesPanelRef.value?.list()
}
</script>

<template>
  <FxDrawer show placement="right" width="min(360px, 100vw)" :close-on-esc="!picker && !confirmClose && !accessConfirm" @update:show="!$event && close()">
    <FxDrawerContent :title="drawerTitle" closable>
      <section class="fx-work inspector" data-vaulter-theme :aria-busy="busy">
        <FxSpin v-if="busy" />
        <FxAlert
          v-if="error"
          :type="errorKind === 'conflict' ? 'warning' : 'error'"
          :retry-label="!adapter.signal.aborted && !pending && !retryPreview ? 'Обновить' : ''"
          :retrying="busy"
          @retry="run(refreshInspector)"
        >
          {{ error }}
        </FxAlert>
        <div v-if="pending && !busy" class="actions">
          <FxButton type="primary" :disabled="busy" @click="run(retryCommand)">Повторить отправку</FxButton>
          <FxButton :disabled="busy" @click="run(cancelCommand)">Отменить повтор</FxButton>
        </div>
        <FxButton v-else-if="retryPreview && !pending" :disabled="busy" @click="run(() => review(retryPreview!))">Новый предпросмотр</FxButton>
        <template v-if="nodeId === null">
          <p v-if="!busy && !error && !trash.length">Корзина пуста</p>
          <article v-for="item in trash" :key="item.id" :data-trash-item="item.id">
            <strong>{{ item.name }}</strong>
            <small v-if="trashedAt(item) || trashedOrigin(item)">
              <span v-if="trashedAt(item)">Удалён {{ date(trashedAt(item)!) }}</span>
              <span v-if="trashedAt(item) && trashedOrigin(item)"> · </span>
              <span v-if="trashedOrigin(item)">Из: {{ trashedOrigin(item) }}</span>
            </small>
            <div v-if="restorable(item)" class="actions">
              <FxButton :disabled="busy || !!pending" @click="picker = { action: 'restore', node: item }">Восстановить в папку</FxButton>
              <FxButton :disabled="busy || !!pending" @click="run(() => restoreTrash(item))">На прежнее место</FxButton>
            </div>
          </article>
          <FxButton v-if="trashCursor" :disabled="busy || !!pending" @click="run(() => loadTrash(trashCursor))">Ещё объекты</FxButton>
        </template>
        <div v-if="panel && node" class="properties" :inert="busy || !!pending">
          <div class="summary-block">
            <h2>{{ node.name }}</h2>
            <small>
              {{ date(node.updated_at) }} · {{ node.file ? humanByteSize(node.file.size_bytes) : node.kind === 'folder' ? 'Папка' : 'Документ' }}
              <template v-if="headNumber != null"> · Версия {{ headNumber }}</template>
            </small>
            <p v-if="node.file && !can('preview') && !revisionId" class="muted">Предпросмотр недоступен.</p>
          </div>
          <details v-if="node.file && can('preview') && !revisionId" :open="opened.preview" @toggle="toggle('preview', $event)">
            <summary>Предпросмотр</summary>
            <VaulterViewer v-if="opened.preview" :key="node.id + ':' + node.etag + ':' + (node.file.revision_id ?? '')" :node="node" readonly />
          </details>
          <FxButton @click="run(() => link())">Внутренняя ссылка</FxButton>
          <div class="actions" :inert="busy">
            <FxButton v-if="writable('move')" @click="picker = { action: 'move', node }">Переместить</FxButton>
            <FxButton v-if="writable('copy')" @click="picker = { action: 'copy', node }">Копировать</FxButton>
            <DriveConfirmPopover
              v-if="writable('trash')"
              :show="activeConfirm === 'trash'"
              :title="'Переместить «' + node.name + '» в корзину?'"
              description="Объект можно будет восстановить из корзины, если не истечёт срок хранения."
              confirm-label="В корзину"
              confirm-type="error"
              :busy="busy"
              @close="closeConfirm('trash')"
              @confirm="run(() => remove(node!))"
            >
              <FxButton :aria-expanded="activeConfirm === 'trash'" @click="toggleConfirm('trash')">В корзину</FxButton>
            </DriveConfirmPopover>
          </div>
          <article v-if="preview" aria-live="polite">
            <h3>Перемещение в «{{ preview.target.name }}»</h3>
            <p v-if="preview.conflicts.length">Имя занято. Выберите другую папку.</p>
            <p>Прямых прав сохранится {{ preview.aclChanges.directRetained }}. По наследованию добавится {{ preview.aclChanges.inheritedGained }}, исчезнет {{ preview.aclChanges.inheritedLost }}.</p>
            <strong v-if="preview.aclChanges.expandedSubjects">Права расширятся у {{ preview.aclChanges.expandedSubjects }} получателей.</strong>
            <div class="actions">
              <FxButton v-if="preview.confirmation && !preview.conflicts.length && writable('move')" type="primary" :disabled="busy" @click="run(confirmMove)">Подтвердить перемещение</FxButton>
              <FxButton :disabled="busy" @click="preview = undefined">Отменить</FxButton>
            </div>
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
            <VaulterGrantsPanel
              v-if="opened.grants && writable('grant_add')"
              ref="grantsPanelRef"
              :node-id="node.id"
              :roles="['reader', 'commenter', 'writer']"
            >
              <template #loading><p class="muted">Загрузка прав…</p></template>
              <template #item="{ grant, revoke }">
                <div class="entry-row">
                  <span>
                    {{ grant.subject.type }}#{{ grant.subject.id }} · {{ roles[grant.role] ?? grant.role }} · {{ scopes[grant.scope] ?? grant.scope }}
                    <span v-if="grant.expires_at"> до {{ date(grant.expires_at) }}</span>
                    <small v-if="grant.created_by" class="muted"> (выдал: {{ grant.created_by }})</small>
                  </span>
                  <DriveConfirmPopover
                    v-if="writable('grant_revoke')"
                    :show="activeConfirm === 'grant:' + grant.id"
                    :title="'Отозвать доступ у ' + grant.subject.type + '#' + grant.subject.id + '?'"
                    :description="(roles[grant.role] ?? grant.role) + ' · ' + (scopes[grant.scope] ?? grant.scope) + '. Получатель потеряет доступ к объекту.'"
                    confirm-label="Отозвать"
                    confirm-type="error"
                    :busy="busy"
                    @close="closeConfirm('grant:' + grant.id)"
                    @confirm="run(async () => { activeConfirm = null; await revoke(); await reload() })"
                  >
                    <FxButton
                      size="small"
                      :aria-label="'Revoke ' + grant.subject.type + '#' + grant.subject.id"
                      :aria-expanded="activeConfirm === 'grant:' + grant.id"
                      @click="toggleConfirm('grant:' + grant.id)"
                    >Отозвать</FxButton>
                  </DriveConfirmPopover>
                </div>
              </template>
              <template #subject="{ setSubject, subjectId }">
                <label>Идентификатор сотрудника
                  <input required :value="subjectId" pattern="[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}" @input="setSubject({ type: 'org_user', id: ($event.target as HTMLInputElement).value.trim() })" />
                </label>
              </template>
              <template #error="{ error: loadError }">
                <FxAlert
                  type="error"
                  retry-label="Повторить"
                  @retry="grantsPanelRef?.list()"
                >
                  {{ panelErrorMessage(loadError, 'Не удалось загрузить права доступа.') }}
                </FxAlert>
              </template>
            </VaulterGrantsPanel>
            <template v-else-if="opened.grants && grants">
              <p v-if="!grants.data.length">Нет выданных прав.</p>
              <div v-for="grant in grants.data" :key="grant.id" class="entry-row">
                <span>
                  {{ grant.subject.type }}#{{ grant.subject.id }} · {{ roles[grant.role] ?? grant.role }} · {{ scopes[grant.scope] ?? grant.scope }}
                  <span v-if="grant.expires_at"> до {{ date(grant.expires_at) }}</span>
                  <small v-if="grant.created_by" class="muted"> (выдал: {{ grant.created_by }})</small>
                </span>
                <DriveConfirmPopover
                  v-if="writable('grant_revoke')"
                  :show="activeConfirm === 'grant:' + grant.id"
                  :title="'Отозвать доступ у ' + grant.subject.type + '#' + grant.subject.id + '?'"
                  :description="(roles[grant.role] ?? grant.role) + ' · ' + (scopes[grant.scope] ?? grant.scope) + '. Получатель потеряет доступ к объекту.'"
                  confirm-label="Отозвать"
                  confirm-type="error"
                  :busy="busy"
                  @close="closeConfirm('grant:' + grant.id)"
                  @confirm="run(() => revokeGrant(grant.id))"
                >
                  <FxButton
                    size="small"
                    :aria-label="'Revoke ' + grant.subject.type + '#' + grant.subject.id"
                    :aria-expanded="activeConfirm === 'grant:' + grant.id"
                    @click="toggleConfirm('grant:' + grant.id)"
                  >Отозвать</FxButton>
                </DriveConfirmPopover>
              </div>
            </template>
          </details>
          <details v-if="can('shares')" :open="opened.shares" @toggle="toggle('shares', $event)" @submit.capture="confirmAccess($event, true)">
            <summary>Поделиться ссылкой</summary>
            <p v-if="writable('share_add')">Только для вошедших пользователей. Выберите срок действия.</p>
            <VaulterSharePanel
              v-if="opened.shares && writable('share_add')"
              ref="sharesPanelRef"
              :node-id="node.id"
              :audiences="['authenticated']"
              :roles="['reader']"
              :scopes="['item']"
            >
              <template #loading><p class="muted">Загрузка ссылок…</p></template>
              <template #created="{ share, url, copy, dismiss, copied }">
                <div class="created-share" role="status">
                  <p>Скопируйте ссылку сейчас — токен показывается только один раз.</p>
                  <small v-if="share.expires_at" class="muted">Действует до {{ date(share.expires_at) }}</small>
                  <input class="created-share__input" type="text" :value="url" readonly aria-label="Ссылка для доступа" @focus="($event.target as HTMLInputElement).select()" />
                  <div class="actions">
                    <FxButton size="small" type="primary" @click="copy">{{ copied ? 'Скопировано' : 'Копировать' }}</FxButton>
                    <FxButton size="small" @click="dismiss">Закрыть</FxButton>
                  </div>
                </div>
              </template>
              <template #item="{ share, revoke }">
                <div class="entry-row">
                  <span>
                    {{ audiences[share.audience] ?? share.audience }} · {{ roles[share.role] ?? share.role }} · {{ scopes[share.scope] ?? share.scope }}
                    <span v-if="share.expires_at"> до {{ date(share.expires_at) }}</span>
                    <span v-else> · Без срока</span>
                  </span>
                  <DriveConfirmPopover
                    v-if="writable('share_revoke')"
                    :show="activeConfirm === 'share:' + share.id"
                    title="Отозвать ссылку доступа?"
                    :description="(share.expires_at ? 'Действовала до ' + date(share.expires_at) + '. ' : '') + 'Пользователи со старой ссылкой больше не смогут открыть объект.'"
                    confirm-label="Отозвать"
                    confirm-type="error"
                    :busy="busy"
                    @close="closeConfirm('share:' + share.id)"
                    @confirm="run(async () => { activeConfirm = null; await revoke(); await reload() })"
                  >
                    <FxButton size="small" :aria-expanded="activeConfirm === 'share:' + share.id" @click="toggleConfirm('share:' + share.id)">Отозвать</FxButton>
                  </DriveConfirmPopover>
                </div>
              </template>
              <template #error="{ error: loadError }">
                <FxAlert
                  type="error"
                  retry-label="Повторить"
                  @retry="sharesPanelRef?.list()"
                >
                  {{ panelErrorMessage(loadError, 'Не удалось загрузить ссылки доступа.') }}
                </FxAlert>
              </template>
            </VaulterSharePanel>
            <template v-else-if="opened.shares">
              <p v-if="!shares.length">Нет активных ссылок.</p>
              <div v-for="share in shares" :key="share.id" class="entry-row">
                <span>
                  {{ audiences[share.audience] ?? share.audience }} · {{ roles[share.role] ?? share.role }} · {{ scopes[share.scope] ?? share.scope }}
                  <span v-if="share.expires_at"> до {{ date(share.expires_at) }}</span>
                  <span v-else> · Без срока</span>
                </span>
                <DriveConfirmPopover
                  v-if="writable('share_revoke')"
                  :show="activeConfirm === 'share:' + share.id"
                  title="Отозвать ссылку доступа?"
                  :description="(share.expires_at ? 'Действовала до ' + date(share.expires_at) + '. ' : '') + 'Пользователи со старой ссылкой больше не смогут открыть объект.'"
                  confirm-label="Отозвать"
                  confirm-type="error"
                  :busy="busy"
                  @close="closeConfirm('share:' + share.id)"
                  @confirm="run(() => revokeShare(share))"
                >
                  <FxButton size="small" :aria-expanded="activeConfirm === 'share:' + share.id" @click="toggleConfirm('share:' + share.id)">Отозвать</FxButton>
                </DriveConfirmPopover>
              </div>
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
              <div class="revision-head">
                <strong>Версия {{ version.number }} {{ version.is_head ? '· Текущая' : '' }} {{ revisionId === version.id ? '· По ссылке' : '' }}</strong>
                <small>
                  {{ date(version.created_at) }} · {{ humanByteSize(version.size_bytes) }}
                  <template v-if="revisionAuthor(version)"> · {{ revisionAuthor(version) }}</template>
                </small>
              </div>
              <div class="actions" :inert="busy">
                <FxButton v-if="node.abilities.download" size="small" @click="run(() => download(node!, version))">Скачать</FxButton>
                <FxButton size="small" @click="run(() => link(version))">Ссылка на версию</FxButton>
                <DriveConfirmPopover
                  v-if="!version.is_head && writable('revision_restore')"
                  :show="activeConfirm === 'restore:' + version.id"
                  :title="'Восстановить версию ' + version.number + '?'"
                  :description="restoreDescription(version)"
                  confirm-label="Восстановить"
                  confirm-type="primary"
                  :busy="busy"
                  @close="closeConfirm('restore:' + version.id)"
                  @confirm="run(() => restoreRevision(node!, version))"
                >
                  <FxButton size="small" :aria-expanded="activeConfirm === 'restore:' + version.id" @click="toggleConfirm('restore:' + version.id)">Восстановить версию</FxButton>
                </DriveConfirmPopover>
              </div>
            </article>
            <FxButton v-if="versionsCursor" @click="run(() => loadVersions(versionsCursor))">Ещё версии</FxButton>
          </details>
          <details v-if="can('activity')" :open="opened.activity" @toggle="toggle('activity', $event)">
            <summary>Журнал</summary>
            <p v-if="!activity.length">Записей пока нет</p>
            <p v-for="event in activity" :key="event.id">{{ date(event.createdAt) }} · {{ event.verb }}</p>
            <FxButton v-if="activityCursor" @click="run(() => loadInspector({ withActivity: true, cursor: activityCursor }))">Ещё события</FxButton>
          </details>
        </div>
        <VaulterFolderPicker v-if="picker" open :drive-id="driveId" :node="picker.node" root-label="Корень диска"
          @close="picker = undefined" @picked="id => run(() => picked(id))">
          <template #header>{{ pickerLabels[picker.action].title }}</template>
          <template #empty>Вложенных папок нет</template>
          <template #footer="{ moveHere, canMoveHere, cancel }">
            <FxButton type="primary" :disabled="!canMoveHere" @click="moveHere">{{ pickerLabels[picker.action].confirm }}</FxButton>
            <FxButton @click="cancel">Отменить</FxButton>
          </template>
        </VaulterFolderPicker>
      </section>
    </FxDrawerContent>
  </FxDrawer>

  <FxSheet
    :show="confirmClose"
    title="Результат не подтверждён"
    :width="420"
    :busy="busy"
    @close="confirmClose = false"
  >
    <p>
      Операция «{{ pending ? pendingLabels[pending.kind] : 'Изменение файла' }}» ещё не подтверждена.
      Если закрыть панель сейчас, повтор с исходными данными будет отменён.
    </p>
    <template #footer>
      <FxButton @click="confirmClose = false">Вернуться</FxButton>
      <FxButton type="error" @click="forceClose">Закрыть без повтора</FxButton>
    </template>
  </FxSheet>

  <FxSheet
    :show="!!accessConfirm"
    :title="accessConfirm?.publish ? 'Подтверждение создания ссылки' : 'Подтверждение выдачи прав'"
    :width="420"
    :busy="busy"
    @close="accessConfirm = undefined"
  >
    <dl v-if="accessConfirm" class="confirm-summary">
      <template v-if="node">
        <dt>Объект</dt>
        <dd>{{ node.name }}</dd>
      </template>
      <template v-if="accessConfirm.publish">
        <dt>Аудитория</dt>
        <dd>Только вошедшие пользователи</dd>
      </template>
      <template v-else>
        <dt>Получатель</dt>
        <dd>{{ accessConfirm.subjectId }}</dd>
      </template>
      <dt>Уровень доступа</dt>
      <dd>{{ roles[accessConfirm.role] ?? accessConfirm.role }}</dd>
      <dt>Область</dt>
      <dd>{{ scopes[accessConfirm.scope] ?? accessConfirm.scope }}</dd>
      <dt>Срок действия</dt>
      <dd>{{ accessConfirm.expiry ? 'до ' + date(accessConfirm.expiry) : 'Без срока' }}</dd>
    </dl>
    <template #footer>
      <FxButton @click="accessConfirm = undefined">Отмена</FxButton>
      <FxButton type="primary" @click="submitConfirmedAccess">
        {{ accessConfirm?.publish ? 'Создать ссылку' : 'Выдать права' }}
      </FxButton>
    </template>
  </FxSheet>
</template>

<style scoped>
.inspector, .properties, article, .summary-block, .revision-head, .created-share {
  display: grid;
  gap: 12px;
  overflow-wrap: anywhere;
  min-width: 0;
}
.summary-block, .revision-head { gap: 4px; }
.inspector > *, .properties > *, .inspector :deep(input) { min-width: 0; max-width: 100%; }
.actions, .inspector :deep(form) { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.entry-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding-block: 6px;
}
.entry-row > span { min-width: 0; flex: 1 1 160px; overflow-wrap: anywhere; }
.created-share {
  padding: 10px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
}
.created-share__input { width: 100%; }
.muted { color: var(--color-text-muted); margin: 0; }
.confirm-summary {
  display: grid;
  grid-template-columns: max-content minmax(0, 1fr);
  gap: var(--spacing-xs) var(--spacing-md);
  margin: 0;
}
.confirm-summary dt { color: var(--color-text-muted); }
.confirm-summary dd { margin: 0; overflow-wrap: anywhere; }
details, article { padding-block: 12px; border-top: 1px solid var(--color-border); }
summary { cursor: pointer; font-weight: 600; margin-bottom: 8px; }
.inspector :deep(img) { max-width: 100%; max-height: 240px; object-fit: contain; }
@media (max-width: 640px), (pointer: coarse) {
  .inspector :deep(.actions button),
  .entry-row :deep(button) {
    min-height: var(--layout-touch-target);
    padding-inline: var(--spacing-sm);
  }
}
</style>
