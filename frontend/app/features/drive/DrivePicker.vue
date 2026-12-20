<script setup lang="ts">
import { onMounted, onScopeDispose, ref, shallowRef } from 'vue'
import type { Node } from '@vaulter/vue'
import type { DriveChoice } from '~/core/contracts/extensions'
import FxSheet from '~/components/ui/FxSheet.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { createDriveAdapter, type DriveSummary } from './driveAdapter'

const props = defineProps<{ purpose: 'message_attachment' | 'task_result' }>()
const emit = defineEmits<{ close: []; select: [choice: DriveChoice] }>()
const stop = new AbortController()
const adapter = createDriveAdapter({ signal: stop.signal, onDenied: () => emit('close') })
const drives = shallowRef<DriveSummary[]>([])
const drive = ref('')
const items = shallowRef<Node[]>([])
const folder = ref('')
const parent = shallowRef<Node>()
const next = ref<string | null>(null)
const busy = ref(false)
const error = ref('')
const mode = ref<'live' | 'pin'>(props.purpose === 'task_result' ? 'pin' : 'live')
onScopeDispose(() => stop.abort())
async function run(action: () => Promise<void>) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try { await action() }
  catch { error.value = 'Не удалось проверить файл. Проверьте доступ и состояние загрузки.' }
  finally { busy.value = false }
}
async function load(id?: string, cursor?: string) {
  if (!cursor) { items.value = []; parent.value = undefined; next.value = null }
  const page = await adapter.page({ driveId: drive.value, parentId: id, cursor })
  folder.value = page.breadcrumbs.at(-1)?.id ?? ''
  if (folder.value) parent.value = await adapter.client.nodes.get(folder.value)
  items.value = [...items.value, ...page.items.filter(n => n.abilities.view)]
  next.value = page.nextCursor
}
onMounted(() => run(async () => {
  drives.value = [...await adapter.drives(), ...(await adapter.projects()).map(d => ({ ...d, profile: 'project', status: 'active' }))]
  drive.value = drives.value[0]?.id ?? ''
  if (drive.value) await load()
}))
async function choose(node: Node) {
  if (node.kind === 'folder') return load(node.id)
  const pin = mode.value === 'pin'
  const revisionId = node.file?.revision_id ?? node.document?.revision_id
  if (pin && !revisionId) throw new Error()
  const receipt = await adapter.json<DriveChoice & { scan: string }>('/api/v1/files/nodes/' + node.id + '/resolve-pointer', {
    method: 'POST', headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ purpose: props.purpose, mode: mode.value, revisionId: pin ? revisionId : undefined }),
  })
  if (receipt.scan !== 'clean' || receipt.mode !== mode.value || (pin && receipt.revisionId !== revisionId)) throw new Error()
  emit('select', { nodeId: node.id, revisionId: receipt.revisionId, revisionKind: receipt.revisionKind, mode: mode.value })
}
function upload(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (file && parent.value?.abilities.create) void run(async () => {
    await adapter.client.files.upload(drive.value, file, { parentId: folder.value })
    await load(folder.value)
  })
}
</script>
<template>
  <FxSheet show title="Выбор с диска" @close="emit('close')">
    <p>Для открытия {{ purpose === 'task_result' ? 'проверяющему' : 'участникам беседы' }} нужен отдельный доступ на диске.</p>
    <p v-if="error" role="alert">{{ error }}</p>
    <select v-model="drive" aria-label="Диск" :disabled="busy" @change="run(() => load())">
      <option v-for="d in drives" :key="d.id" :value="d.id">{{ d.name }}</option>
    </select>
    <select v-if="purpose === 'message_attachment'" v-model="mode" aria-label="Редакция" :disabled="busy">
      <option value="live">Текущая версия</option><option value="pin">Закрепить версию</option>
    </select>
    <FxButton v-if="parent?.parent_id" :disabled="busy" @click="run(() => load(parent?.parent_id ?? undefined))">Вверх</FxButton>
    <label v-if="parent?.abilities.create">Загрузить файл <input type="file" :disabled="busy" @change="upload"></label>
    <p v-if="busy" role="status">Проверка…</p>
    <p v-else-if="!items.length">Нет доступных файлов</p>
    <FxButton v-for="item in items" :key="item.id" :disabled="busy" @click="run(() => choose(item))">
      {{ item.kind === 'folder' ? 'Папка · ' : '' }}{{ item.name }}
    </FxButton>
    <FxButton v-if="next" :disabled="busy" @click="run(() => load(folder, next!))">Ещё</FxButton>
  </FxSheet>
</template>
