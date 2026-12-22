<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import type { Attachment } from '@axiomasoft/chatom'
import { useRecipientDirectory, type DiscussionMember } from './chatomClient'
import {
  MEMBER_ROLE_LABELS,
  canChangeMemberRole,
  canRemoveMember,
  describeChannelMutationError,
  filterDirectoryPeople,
  filterMembersList,
  getChannelAccessSummary,
  getMemberProtectionReason,
  type MutableMemberRole,
} from './messengerChannels'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSheet from '~/components/ui/FxSheet.vue'

const props = withDefaults(defineProps<{
  show: boolean
  title: string
  channelKind?: string | null
  actorId?: string | null
  canManage: boolean
  canAdd: boolean
  canRemove: boolean
  canChangeRole: boolean
  canList: boolean
  files: Attachment[]
  listMembers: () => Promise<DiscussionMember[]>
  changeMember: (id: string, role: MutableMemberRole | null, historyVisible: boolean) => Promise<void>
  download: (file: Attachment) => Promise<void>
}>(), {
  channelKind: null,
  actorId: null,
})

const emit = defineEmits<{ close: [] }>()

const members = ref<DiscussionMember[]>([])
const listed = ref(false)
const { names: people, loading: loadingPeople, error: directoryError } = useRecipientDirectory(
  () => props.show && props.canList,
)

const user = ref('')
const role = ref<MutableMemberRole>('participant')
const historyVisible = ref(false)
const memberSearch = ref('')
const addSearch = ref('')
const confirmRemoveId = ref('')
const loadingMembers = ref(false)
const mutating = ref(false)
const pendingKey = ref('')
const error = ref('')
const errorRetryable = ref(false)
const errorNeedsRefresh = ref(false)
const notice = ref('')
let generation = 0

const busy = computed(() => loadingMembers.value || mutating.value)
const accessSummary = computed(() => getChannelAccessSummary(props.channelKind))

const filteredMembers = computed(() => filterMembersList(members.value, people.value, memberSearch.value))

const currentMemberIds = computed(() => new Set(members.value.map(({ user_id }) => user_id)))

const eligible = computed(() => {
  if (!listed.value) return []
  return filterDirectoryPeople(people.value, '', currentMemberIds.value)
})

const filteredEligible = computed(() =>
  filterDirectoryPeople(people.value, addSearch.value, currentMemberIds.value, user.value),
)

const canInvite = computed(() => props.canAdd && props.canManage && eligible.value.some(([id]) => id === user.value))

const confirmTarget = computed(() =>
  confirmRemoveId.value ? members.value.find((entry) => entry.user_id === confirmRemoveId.value) ?? null : null,
)

const alertRetryLabel = computed(() => {
  if (busy.value) return ''
  if (errorNeedsRefresh.value) return 'Обновить список'
  if (errorRetryable.value && !listed.value) return 'Повторить'
  return ''
})

function memberDisplayName(userId: string): string {
  const base = people.value.get(userId) || 'Участник'
  return props.actorId && userId === props.actorId ? `${base} (вы)` : base
}

function protectionReason(entry: DiscussionMember): string | null {
  return getMemberProtectionReason(entry, members.value, props.actorId)
}

function canEditRole(entry: DiscussionMember): boolean {
  return canChangeMemberRole(
    entry,
    { canManage: props.canManage, canChangeRole: props.canChangeRole },
    members.value,
    props.actorId,
  )
}

function canExclude(entry: DiscussionMember): boolean {
  return canRemoveMember(
    entry,
    { canManage: props.canManage, canRemove: props.canRemove, canChangeRole: props.canChangeRole },
    members.value,
    props.actorId,
  )
}

function clearFeedback() {
  error.value = ''
  errorRetryable.value = false
  errorNeedsRefresh.value = false
  notice.value = ''
}

function applyError(cause: unknown, action: 'load_members' | 'change_member' | 'refresh_members') {
  const info = describeChannelMutationError(cause, action)
  error.value = info.message
  errorRetryable.value = info.retryable
  errorNeedsRefresh.value = info.needsRefresh
}

async function loadMembers(attempt = generation) {
  if (!props.show || !props.canList) return
  loadingMembers.value = true
  error.value = ''
  errorRetryable.value = false
  errorNeedsRefresh.value = false
  try {
    const result = await props.listMembers()
    if (generation !== attempt) return
    members.value = result
    listed.value = true
    if (confirmRemoveId.value && !result.some((entry) => entry.user_id === confirmRemoveId.value)) {
      confirmRemoveId.value = ''
    }
    if (user.value && result.some((entry) => entry.user_id === user.value)) {
      user.value = ''
    }
  } catch (cause) {
    if (generation === attempt) applyError(cause, 'load_members')
  } finally {
    if (generation === attempt) loadingMembers.value = false
  }
}

watch([() => props.show, () => props.canList], async ([show, canList]) => {
  const attempt = ++generation
  members.value = []
  listed.value = false
  user.value = ''
  role.value = 'participant'
  historyVisible.value = false
  memberSearch.value = ''
  addSearch.value = ''
  confirmRemoveId.value = ''
  loadingMembers.value = false
  mutating.value = false
  pendingKey.value = ''
  clearFeedback()
  if (!show || !canList) return
  await loadMembers(attempt)
}, { immediate: true })

function requestClose() {
  if (busy.value) return
  confirmRemoveId.value = ''
  emit('close')
}

function promptRemove(entry: DiscussionMember) {
  if (busy.value || !canExclude(entry)) return
  notice.value = ''
  confirmRemoveId.value = entry.user_id
}

async function change(
  action: 'add' | 'role' | 'remove',
  id: string,
  nextRole: MutableMemberRole | null,
  history: boolean,
) {
  if (!props.canManage || busy.value || !id) return
  const existing = members.value.find((entry) => entry.user_id === id)
  if (action === 'add') {
    if (!props.canAdd) return
    if (existing) {
      error.value = 'Этот сотрудник уже состоит в чате.'
      errorRetryable.value = false
      errorNeedsRefresh.value = false
      return
    }
    if (nextRole === 'moderator' && !props.canChangeRole) return
  } else if (action === 'role') {
    if (!existing || !canEditRole(existing) || !nextRole) return
  } else {
    if (!existing || !canExclude(existing)) return
  }

  const attempt = generation
  mutating.value = true
  pendingKey.value = action === 'add' ? 'add' : `${id}:${action}`
  clearFeedback()
  try {
    await props.changeMember(id, nextRole, history)
    if (generation !== attempt) return
    confirmRemoveId.value = ''
    if (action === 'add') {
      user.value = ''
      role.value = 'participant'
      historyVisible.value = false
      addSearch.value = ''
    }
    try {
      const result = await props.listMembers()
      if (generation !== attempt) return
      members.value = result
      listed.value = true
      notice.value = action === 'add'
        ? 'Участник добавлен в чат.'
        : action === 'remove'
          ? 'Участник исключён из чата.'
          : 'Роль участника обновлена.'
    } catch (refreshCause) {
      if (generation === attempt) applyError(refreshCause, 'refresh_members')
    }
  } catch (cause) {
    if (generation === attempt) applyError(cause, 'change_member')
  } finally {
    if (generation === attempt) {
      mutating.value = false
      pendingKey.value = ''
    }
  }
}

function handleRetry() {
  if (busy.value) return
  void loadMembers(generation)
}
</script>

<template>
  <FxSheet
    :show="show"
    :title="`Сведения о чате · ${title}`"
    :busy="busy"
    @close="requestClose"
  >
    <section class="access-summary" data-channel-access-summary aria-label="Правила доступа">
      <div class="access-summary__row">
        <span class="access-summary__label">Тип:</span>
        <strong>{{ accessSummary.label }}</strong>
      </div>
      <div class="access-summary__row">
        <span class="access-summary__label">Публикация:</span>
        <span>{{ accessSummary.publishing }}</span>
      </div>
      <div class="access-summary__row">
        <span class="access-summary__label">История:</span>
        <span>{{ accessSummary.history }}</span>
      </div>
    </section>

    <FxAlert
      v-if="error"
      type="error"
      role="alert"
      :retry-label="alertRetryLabel"
      :retrying="loadingMembers"
      @retry="handleRetry"
    >
      {{ error }}
    </FxAlert>

    <FxAlert v-if="notice" type="success" role="status">
      {{ notice }}
    </FxAlert>

    <section v-if="canList" aria-label="Участники" class="stack">
      <div class="section-head">
        <h3 class="section-title">Участники{{ listed ? ` (${members.length})` : '' }}</h3>
        <FxButton v-if="listed" size="small" text :disabled="busy" @click="loadMembers()">
          Обновить
        </FxButton>
      </div>

      <label v-if="members.length > 0" class="search-field">
        <span class="sr-only">Поиск участников</span>
        <input
          v-model="memberSearch"
          type="search"
          data-member-search
          placeholder="Найти участника или роль"
          :disabled="loadingMembers"
        >
      </label>

      <p v-if="loadingMembers" role="status">Загрузка участников…</p>

      <ul v-if="filteredMembers.length" class="stack member-list">
        <li
          v-for="entry in filteredMembers"
          :key="entry.user_id"
          class="member-row"
          :data-member-id="entry.user_id"
          :data-member-role="entry.role"
        >
          <div class="member-row__main">
            <div class="member-row__identity">
              <strong class="member-row__name">{{ memberDisplayName(entry.user_id) }}</strong>
              <span class="role-badge">{{ MEMBER_ROLE_LABELS[entry.role] }}</span>
            </div>
            <small v-if="!entry.history_visible && entry.role !== 'owner'" class="member-row__meta">
              История до входа скрыта
            </small>
            <small v-if="protectionReason(entry)" class="member-row__protection" data-member-protection>
              {{ protectionReason(entry) }}
            </small>
          </div>
          <div v-if="canEditRole(entry) || canExclude(entry)" class="member-row__actions">
            <FxButton
              v-if="canEditRole(entry)"
              size="small"
              :loading="mutating && pendingKey === `${entry.user_id}:role`"
              :disabled="busy"
              @click="change('role', entry.user_id, entry.role === 'moderator' ? 'participant' : 'moderator', entry.history_visible)"
            >
              {{ entry.role === 'moderator' ? 'Снять роль модератора' : 'Назначить модератором' }}
            </FxButton>
            <FxButton
              v-if="canExclude(entry)"
              size="small"
              type="error"
              text
              :disabled="busy"
              @click="promptRemove(entry)"
            >
              Исключить
            </FxButton>
          </div>
          <div
            v-if="confirmTarget?.user_id === entry.user_id"
            class="remove-confirm"
            role="alertdialog"
            :aria-label="`Подтверждение исключения: ${memberDisplayName(entry.user_id)}`"
            data-remove-confirm
          >
            <p class="remove-confirm__text">
              Исключить «{{ memberDisplayName(entry.user_id) }}» из чата? Доступ к переписке и файлам будет закрыт.
              При повторном добавлении история до входа будет скрыта.
            </p>
            <div class="remove-confirm__actions">
              <FxButton size="small" :disabled="busy" @click="confirmRemoveId = ''">Отмена</FxButton>
              <FxButton
                size="small"
                type="error"
                :loading="mutating && pendingKey === `${entry.user_id}:remove`"
                :disabled="busy"
                @click="change('remove', entry.user_id, null, false)"
              >
                Подтвердить исключение
              </FxButton>
            </div>
          </div>
        </li>
      </ul>
      <div v-else-if="listed && memberSearch.trim()" class="empty-filter">
        <span>Участники не найдены</span>
        <FxButton size="small" text @click="memberSearch = ''">Сбросить поиск</FxButton>
      </div>

      <FxAlert v-if="directoryError" type="error" role="alert">{{ directoryError }}</FxAlert>

      <form
        v-if="canAdd && canManage"
        class="stack add-form"
        data-add-member-form
        @submit.prevent="canInvite && change('add', user, role, historyVisible)"
      >
        <h4>Добавить участника</h4>
        <label>Поиск сотрудника
          <input
            v-model="addSearch"
            type="search"
            data-add-member-search
            placeholder="Введите имя сотрудника"
            :disabled="busy || loadingPeople"
          >
        </label>
        <label>Сотрудник
          <select v-model="user" required :disabled="busy || !filteredEligible.length">
            <option value="" disabled>
              {{ loadingPeople || loadingMembers ? 'Загрузка…' : filteredEligible.length ? 'Выберите сотрудника' : addSearch.trim() ? 'Сотрудники не найдены' : 'Нет доступных сотрудников' }}
            </option>
            <option v-for="[id, name] in filteredEligible" :key="id" :value="id">{{ name }}</option>
          </select>
        </label>
        <div v-if="addSearch.trim() && !filteredEligible.length" class="empty-filter">
          <span>По запросу «{{ addSearch.trim() }}» никого не найдено</span>
          <FxButton size="small" text @click="addSearch = ''">Сбросить</FxButton>
        </div>
        <label>Роль
          <select v-model="role" :disabled="busy">
            <option value="participant">Участник</option>
            <option v-if="canChangeRole" value="moderator">Модератор</option>
          </select>
        </label>
        <label class="checkbox-row">
          <input v-model="historyVisible" type="checkbox" :disabled="busy">
          <span>Разрешить просмотр предыдущей истории</span>
        </label>
        <small v-if="!historyVisible" class="hint-text">
          Новый участник увидит только сообщения после добавления. При повторном входе история до входа всегда скрывается.
        </small>
        <FxButton
          attr-type="submit"
          type="primary"
          :loading="mutating && pendingKey === 'add'"
          :disabled="busy || !canInvite"
        >
          Подтвердить добавление
        </FxButton>
      </form>
    </section>

    <section v-if="files.length" class="stack">
      <h3>Файлы в загруженных сообщениях</h3>
      <FxButton v-for="file in files" :key="file.url" text @click="download(file)">
        {{ file.name || 'Скачать вложение' }}
      </FxButton>
    </section>

    <section class="stack" data-channel-notifications>
      <h3>Уведомления</h3>
      <p class="hint-text">
        Персональные правила доставки сообщений и режим тишины настраиваются в центре уведомлений.
      </p>
    </section>

    <slot />

    <template #footer>
      <FxButton :disabled="busy" @click="requestClose">Закрыть</FxButton>
    </template>
  </FxSheet>
</template>

<style scoped>
.access-summary {
  display: grid;
  gap: 4px;
  padding: 10px 12px;
  border: 1px solid var(--color-border);
  border-radius: 8px;
  background: var(--color-bg-subtle);
  font-size: 13px;
}
.access-summary__row {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.access-summary__label {
  color: var(--color-text-muted);
}
.section-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.section-title {
  margin: 0;
}
.member-list {
  padding: 0;
  margin: 0;
  list-style: none;
}
.member-row {
  display: grid;
  gap: 8px;
  padding: 10px 12px;
  border: 1px solid var(--color-border);
  border-radius: 8px;
}
.member-row__main {
  display: grid;
  gap: 4px;
  min-width: 0;
}
.member-row__identity {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}
.member-row__name {
  overflow-wrap: anywhere;
}
.role-badge {
  display: inline-flex;
  align-items: center;
  padding: 2px 8px;
  border-radius: var(--radius-full, 999px);
  border: 1px solid var(--color-border);
  font-size: 12px;
  color: var(--color-text-muted);
}
.member-row__meta,
.member-row__protection,
.hint-text {
  margin: 0;
  font-size: 12px;
  color: var(--color-text-muted);
}
.member-row__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}
.remove-confirm {
  display: grid;
  gap: 8px;
  padding: 10px;
  border-radius: 6px;
  border: 1px solid color-mix(in srgb, var(--color-status-error, #d03050) 45%, transparent);
  background: color-mix(in srgb, var(--color-status-error, #d03050) 8%, var(--color-surface));
}
.remove-confirm__text {
  margin: 0;
  font-size: 13px;
}
.remove-confirm__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 8px;
}
.add-form {
  padding-top: 8px;
  border-top: 1px solid var(--color-border);
}
.add-form h4 {
  margin: 0;
}
.checkbox-row {
  display: flex;
  align-items: flex-start;
  gap: 8px;
}
.checkbox-row input {
  width: auto;
  margin-top: 3px;
}
.empty-filter {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  font-size: 13px;
  color: var(--color-text-muted);
}
select,
input:not([type='checkbox']) {
  display: block;
  width: 100%;
  padding: 8px;
  border: 1px solid var(--color-border);
  color: inherit;
  background: var(--color-surface);
  border-radius: 6px;
  box-sizing: border-box;
}
.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  padding: 0;
  margin: -1px;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
  white-space: nowrap;
  border: 0;
}
</style>
