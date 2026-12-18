<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import type { Attachment } from '@axiomasoft/chatom'
import { useRecipientDirectory, type DiscussionMember } from './chatomClient'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSheet from '~/components/ui/FxSheet.vue'

const props = defineProps<{
  show: boolean
  title: string
  canManage: boolean
  canAdd: boolean
  canRemove: boolean
  canChangeRole: boolean
  canList: boolean
  files: Attachment[]
  listMembers: () => Promise<DiscussionMember[]>
  changeMember: (id: string, role: 'participant' | 'moderator' | null, historyVisible: boolean) => Promise<void>
  download: (file: Attachment) => Promise<void>
}>()
const emit = defineEmits<{ close: [] }>()
const members = ref<DiscussionMember[]>([])
const listed = ref(false)
const { names: people, loading: loadingPeople, error: directoryError } = useRecipientDirectory(() => props.show && props.canList)
const user = ref('')
const role = ref<'participant' | 'moderator'>('participant')
const historyVisible = ref(false)
const busy = ref(false)
const error = ref('')
let generation = 0
const eligible = computed(() => {
  if (!listed.value) return []
  const current = new Set(members.value.map(({ user_id }) => user_id))
  return [...people.value].filter(([id]) => !current.has(id))
})
const canInvite = computed(() => props.canAdd && eligible.value.some(([id]) => id === user.value))
const labels = { owner: 'Владелец', moderator: 'Модератор', participant: 'Участник', guest: 'Гость' }

watch([() => props.show, () => props.canList], async ([show, canList]) => {
  const attempt = ++generation
  members.value = []
  listed.value = false
  user.value = ''
  role.value = 'participant'
  historyVisible.value = false
  error.value = ''
  busy.value = false
  if (!show || !canList) return
  busy.value = true
  try {
    const result = await props.listMembers()
    if (generation === attempt) {
      members.value = result
      listed.value = true
    }
  } catch {
    if (generation === attempt) error.value = 'Не удалось загрузить участников'
  } finally {
    if (generation === attempt) busy.value = false
  }
})

async function change(id: string, nextRole: 'participant' | 'moderator' | null, history: boolean) {
  if (!props.canManage || busy.value || !id) return
  const attempt = generation
  busy.value = true
  error.value = ''
  try {
    await props.changeMember(id, nextRole, history)
    if (generation !== attempt) return
    const result = await props.listMembers()
    if (generation === attempt) {
      members.value = result
      user.value = ''
      historyVisible.value = false
    }
  } catch {
    if (generation === attempt) error.value = 'Не удалось изменить состав чата'
  } finally {
    if (generation === attempt) busy.value = false
  }
}
</script>

<template>
  <FxSheet :show="show" :title="`Сведения о чате · ${title}`" :busy="busy" @close="emit('close')">
    <FxAlert v-if="error" type="error" role="alert">{{ error }}</FxAlert>
    <section v-if="canList" aria-label="Участники" class="stack">
      <h3>Участники</h3>
      <p v-if="busy" role="status">Загрузка…</p>
      <ul class="stack member-list">
        <li v-for="entry in members" :key="entry.user_id" class="row">
          <span class="wide">{{ people.get(entry.user_id) || 'Участник' }} · {{ labels[entry.role] }}</span>
          <FxButton v-if="canChangeRole && ['participant', 'moderator'].includes(entry.role)" size="small" :disabled="busy"
            @click="change(entry.user_id, entry.role === 'moderator' ? 'participant' : 'moderator', entry.history_visible)">
            {{ entry.role === 'moderator' ? 'Снять роль модератора' : 'Назначить модератором' }}
          </FxButton>
          <FxButton v-if="canRemove && (entry.role === 'participant' || (canChangeRole && entry.role === 'moderator'))" size="small" type="error" text :disabled="busy"
            @click="change(entry.user_id, null, false)">Исключить</FxButton>
        </li>
      </ul>
      <FxAlert v-if="directoryError" type="error" role="alert">{{ directoryError }}</FxAlert>
      <form v-if="canAdd" class="stack" @submit.prevent="canInvite && change(user, role, historyVisible)">
        <label>Добавить участника
          <select v-model="user" required :disabled="busy || !eligible.length">
            <option value="" disabled>{{ loadingPeople || busy ? 'Загрузка…' : eligible.length ? 'Выберите сотрудника' : 'Нет доступных сотрудников' }}</option>
            <option v-for="[id, name] in eligible" :key="id" :value="id">{{ name }}</option>
          </select>
        </label>
        <label>Роль
          <select v-model="role" :disabled="busy">
            <option value="participant">Участник</option>
            <option v-if="canChangeRole" value="moderator">Модератор</option>
          </select>
        </label>
        <label><input v-model="historyVisible" type="checkbox" :disabled="busy"> Разрешить просмотр предыдущей истории</label>
        <FxButton attr-type="submit" type="primary" :disabled="busy || !canInvite">Подтвердить добавление</FxButton>
      </form>
    </section>
    <section v-if="files.length" class="stack">
      <h3>Файлы в загруженных сообщениях</h3>
      <FxButton v-for="file in files" :key="file.url" text @click="download(file)">{{ file.name || 'Скачать вложение' }}</FxButton>
    </section>
    <slot />
  </FxSheet>
</template>

<style scoped>
.member-list { padding: 0; list-style: none; }
select { display: block; width: 100%; padding: 8px; border: 1px solid var(--color-border); color: inherit; background: var(--color-surface); border-radius: 6px; }
</style>
