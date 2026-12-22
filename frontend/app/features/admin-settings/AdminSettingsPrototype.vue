<script setup lang="ts">
import { computed, getCurrentInstance, ref, watch } from 'vue'
import { onBeforeRouteLeave } from 'vue-router'
import { FxAlert } from '~/components/ui'
import FxButton from '~/components/ui/FxButton.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import { FxEmpty, FxTag } from '~/components/ui/controls'
import {
  AUDIT_OBJECT_OPTIONS,
  AUDIT_RESULT_OPTIONS,
  INITIAL_SETTING_FIELDS,
  PROTOTYPE_SETTINGS_BANNER,
  REDACTED_FIELD_LABEL,
  SETTING_GROUPS,
  buildSettingConsequences,
  createDemoAuditEntry,
  createInitialAuditEntries,
  createInitialSettingValues,
  filterAuditEntries,
  filterSettingGroups,
  formatAuditTimestamp,
  formatSettingDisplayValue,
  getRoleCapabilities,
  resultLabel,
  resultTagType,
  sanitizeAuditChange,
  type AdminSettingsView,
  type AuditFieldChange,
  type AuditFilters,
  type AuditLogEntry,
  type DemoRoleId,
  type SettingConsequence,
  type SettingFieldDefinition,
  type SettingGroupId,
} from './adminSettingsData'

const props = withDefaults(
  defineProps<{
    initialView?: AdminSettingsView
    initialRole?: DemoRoleId
  }>(),
  {
    initialView: 'settings',
    initialRole: 'admin',
  },
)

type PendingTransition =
  | { kind: 'view'; view: AdminSettingsView }
  | { kind: 'role'; role: DemoRoleId }
  | { kind: 'mobile-back' }
  | { kind: 'route'; path: string }

const activeView = ref<AdminSettingsView>(props.initialView)
const activeRole = ref<DemoRoleId>(props.initialRole)
const selectedGroupId = ref<SettingGroupId>('profile')
const mobileDetailOpen = ref(false)
const settingsQuery = ref('')

const committedValues = ref<Record<string, string>>(createInitialSettingValues())
const draftValues = ref<Record<string, string>>({ ...committedValues.value })
const auditEntries = ref<AuditLogEntry[]>(createInitialAuditEntries())
const selectedAuditId = ref<string | null>(auditEntries.value[0]?.id ?? null)
const auditSeq = ref(1)

const savedNotice = ref<{ message: string; auditId: string } | null>(null)
const pendingTransition = ref<PendingTransition | null>(null)
let allowNextRouteLeave = false

const auditFilters = ref<AuditFilters>({
  query: '',
  dateFrom: '',
  dateTo: '',
  actor: '',
  objectType: '',
  result: '',
})

watch(
  () => props.initialView,
  (next) => {
    if (!isDirty.value) {
      activeView.value = next
    }
  },
)

const capabilities = computed(() => getRoleCapabilities(activeRole.value))

const dirtyFields = computed<SettingFieldDefinition[]>(() =>
  INITIAL_SETTING_FIELDS.filter(
    (field) =>
      !field.sensitive &&
      draftValues.value[field.key] !== committedValues.value[field.key],
  ),
)

const isDirty = computed(() => dirtyFields.value.length > 0)

const dirtyCountByGroup = computed<Record<SettingGroupId, number>>(() => {
  const counts: Record<SettingGroupId, number> = {
    profile: 0,
    locale: 0,
    security: 0,
  }
  for (const field of dirtyFields.value) {
    counts[field.groupId] += 1
  }
  return counts
})

const filteredGroups = computed(() =>
  filterSettingGroups(
    SETTING_GROUPS,
    INITIAL_SETTING_FIELDS,
    settingsQuery.value,
    capabilities.value.canViewSecurityGroup,
  ),
)

const activeGroupEntry = computed(() => {
  const match = filteredGroups.value.find(
    (entry) => entry.group.id === selectedGroupId.value,
  )
  return match ?? filteredGroups.value[0] ?? null
})

watch(filteredGroups, (entries) => {
  if (entries.length === 0) return
  if (!entries.some((entry) => entry.group.id === selectedGroupId.value)) {
    selectedGroupId.value = entries[0]!.group.id
  }
})

const changePreviews = computed(() =>
  dirtyFields.value.map((field) => {
    const beforeRaw = committedValues.value[field.key] ?? ''
    const afterRaw = draftValues.value[field.key] ?? ''
    return {
      field,
      before: formatSettingDisplayValue(field, beforeRaw),
      after: formatSettingDisplayValue(field, afterRaw),
      consequences: buildSettingConsequences(field.key, beforeRaw, afterRaw),
    }
  }),
)

const allConsequences = computed<SettingConsequence[]>(() =>
  changePreviews.value.flatMap((item) => item.consequences),
)

const actorOptions = computed(() => {
  const names = new Set<string>()
  for (const entry of auditEntries.value) {
    names.add(entry.actorName)
  }
  return [...names].sort((a, b) => a.localeCompare(b, 'ru'))
})

const filteredAuditEntries = computed(() =>
  filterAuditEntries(auditEntries.value, auditFilters.value),
)

const selectedAuditEntry = computed<AuditLogEntry | null>(() => {
  if (!capabilities.value.canViewAudit) return null
  if (!selectedAuditId.value) return null
  const found = filteredAuditEntries.value.find(
    (entry) => entry.id === selectedAuditId.value,
  )
  return found ?? null
})

const sanitizedSelectedChanges = computed<AuditFieldChange[]>(() => {
  const entry = selectedAuditEntry.value
  if (!entry) return []
  return entry.changes.map(sanitizeAuditChange)
})

const hasActiveAuditFilters = computed(
  () =>
    Boolean(
      auditFilters.value.query.trim() ||
        auditFilters.value.dateFrom ||
        auditFilters.value.dateTo ||
        auditFilters.value.actor ||
        auditFilters.value.objectType ||
        auditFilters.value.result,
    ),
)

const router = getCurrentInstance()?.appContext.config.globalProperties.$router
if (router) {
  onBeforeRouteLeave((to) => {
    if (!isDirty.value || allowNextRouteLeave) {
      allowNextRouteLeave = false
      return true
    }
    pendingTransition.value = { kind: 'route', path: to.fullPath }
    return false
  })
}

function updateDraft(field: SettingFieldDefinition, value: string) {
  if (!capabilities.value.canEditSettings || field.sensitive) return
  savedNotice.value = null
  draftValues.value = {
    ...draftValues.value,
    [field.key]: value,
  }
}

function resetDrafts() {
  draftValues.value = { ...committedValues.value }
  savedNotice.value = null
}

function requestViewSwitch(view: AdminSettingsView) {
  if (view === activeView.value) return
  if (isDirty.value) {
    pendingTransition.value = { kind: 'view', view }
    return
  }
  activeView.value = view
}

function requestRoleSwitch(role: DemoRoleId) {
  if (role === activeRole.value) return
  if (isDirty.value) {
    pendingTransition.value = { kind: 'role', role }
    return
  }
  activeRole.value = role
  savedNotice.value = null
}

function selectGroup(groupId: SettingGroupId) {
  selectedGroupId.value = groupId
  mobileDetailOpen.value = true
}

function requestMobileBack() {
  if (isDirty.value && dirtyCountByGroup.value[selectedGroupId.value] > 0) {
    pendingTransition.value = { kind: 'mobile-back' }
    return
  }
  mobileDetailOpen.value = false
}

function stayOnCurrentScreen() {
  pendingTransition.value = null
}

function discardAndContinue() {
  const next = pendingTransition.value
  pendingTransition.value = null
  resetDrafts()
  if (!next) return

  if (next.kind === 'view') {
    activeView.value = next.view
  } else if (next.kind === 'role') {
    activeRole.value = next.role
  } else if (next.kind === 'mobile-back') {
    mobileDetailOpen.value = false
  } else if (next.kind === 'route' && router) {
    allowNextRouteLeave = true
    void router.push(next.path)
  }
}

function saveDraftChanges() {
  if (!capabilities.value.canEditSettings || !isDirty.value) return

  const changedByGroup = new Map<SettingGroupId, AuditFieldChange[]>()
  const nextCommitted = { ...committedValues.value }

  for (const field of dirtyFields.value) {
    const beforeRaw = committedValues.value[field.key] ?? ''
    const afterRaw = draftValues.value[field.key] ?? ''
    nextCommitted[field.key] = afterRaw

    const groupList = changedByGroup.get(field.groupId) ?? []
    groupList.push({
      fieldKey: field.key,
      label: field.label,
      before: formatSettingDisplayValue(field, beforeRaw),
      after: formatSettingDisplayValue(field, afterRaw),
      sensitive: field.sensitive,
    })
    changedByGroup.set(field.groupId, groupList)
  }

  const nowIso = new Date().toISOString()
  const createdEntries: AuditLogEntry[] = []

  for (const [groupId, changes] of changedByGroup.entries()) {
    const group = SETTING_GROUPS.find((g) => g.id === groupId)
    if (!group) continue
    const id = `aud-demo-${auditSeq.value++}`
    createdEntries.push(
      createDemoAuditEntry({
        id,
        timestamp: nowIso,
        role: capabilities.value,
        group,
        changes,
      }),
    )
  }

  committedValues.value = nextCommitted
  draftValues.value = { ...nextCommitted }
  auditEntries.value = [...createdEntries, ...auditEntries.value]
  const latestId = createdEntries[0]?.id ?? null
  selectedAuditId.value = latestId

  savedNotice.value = {
    message: `Сохранено локально (${createdEntries.length} ${createdEntries.length === 1 ? 'запись' : 'записи'} в демо-журнале). Реальные настройки не изменены.`,
    auditId: latestId ?? '',
  }
}

function openAuditEntryFromNotice() {
  const id = savedNotice.value?.auditId
  activeView.value = 'audit'
  resetAuditFilters()
  if (id) {
    selectedAuditId.value = id
  }
}

function resetAuditFilters() {
  auditFilters.value = {
    query: '',
    dateFrom: '',
    dateTo: '',
    actor: '',
    objectType: '',
    result: '',
  }
}

function toggleAuditEntry(id: string) {
  selectedAuditId.value = selectedAuditId.value === id ? null : id
}
</script>

<template>
  <div class="fx-admin-proto" data-testid="admin-settings-prototype">
    <FxAlert
      type="warning"
      class="fx-admin-proto__banner"
      title="Демонстрационный макет"
      data-testid="prototype-banner"
    >
      <strong>{{ PROTOTYPE_SETTINGS_BANNER }}</strong>. Все правки хранятся только в памяти
      экрана, сетевые запросы не выполняются.
    </FxAlert>

    <FxPageHeader
      title="Настройки компании и журнал изменений"
      description="Общие параметры организации отдельно от личных предпочтений сотрудников. Изменения сразу фиксируются в локальном демо-журнале."
      eyebrow="Администрирование · UI-63"
      class="fx-admin-proto__header"
    >
      <template #actions>
        <div class="fx-admin-proto__role-switch" role="group" aria-label="Роль для просмотра макета">
          <span class="fx-admin-proto__role-label">Роль в макете:</span>
          <button
            type="button"
            class="fx-admin-proto__pill"
            :class="{ 'is-active': activeRole === 'admin' }"
            :aria-pressed="activeRole === 'admin'"
            data-testid="role-switch-admin"
            @click="requestRoleSwitch('admin')"
          >
            Администратор
          </button>
          <button
            type="button"
            class="fx-admin-proto__pill"
            :class="{ 'is-active': activeRole === 'manager' }"
            :aria-pressed="activeRole === 'manager'"
            data-testid="role-switch-manager"
            @click="requestRoleSwitch('manager')"
          >
            Менеджер
          </button>
        </div>
      </template>

      <template #tabs>
        <nav class="fx-admin-proto__tabs" aria-label="Разделы администрирования">
          <button
            type="button"
            class="fx-admin-proto__tab"
            :class="{ 'is-active': activeView === 'settings' }"
            :aria-current="activeView === 'settings' ? 'page' : undefined"
            data-testid="tab-settings"
            @click="requestViewSwitch('settings')"
          >
            Настройки компании
            <span v-if="isDirty" class="fx-admin-proto__dirty-dot" data-testid="dirty-indicator">
              {{ dirtyFields.length }}
            </span>
          </button>
          <button
            type="button"
            class="fx-admin-proto__tab"
            :class="{ 'is-active': activeView === 'audit' }"
            :aria-current="activeView === 'audit' ? 'page' : undefined"
            data-testid="tab-audit"
            @click="requestViewSwitch('audit')"
          >
            Журнал изменений
            <span v-if="capabilities.canViewAudit" class="fx-admin-proto__count">
              {{ auditEntries.length }}
            </span>
          </button>
        </nav>
      </template>
    </FxPageHeader>

    <section
      class="fx-admin-proto__role-summary"
      :class="`is-${activeRole}`"
      data-testid="role-summary"
    >
      <div class="fx-admin-proto__role-summary-head">
        <strong>{{ capabilities.roleLabel }}</strong>
        <FxTag :type="capabilities.canEditSettings ? 'success' : 'warning'" size="small">
          {{ capabilities.badgeLabel }}
        </FxTag>
      </div>
      <p>{{ capabilities.summary }}</p>
      <p class="fx-admin-proto__personal-note">
        Личные предпочтения сотрудника (персональный язык, тема, личные уведомления) меняются в
        профиле пользователя и не перезаписывают настройки компании.
      </p>
    </section>

    <FxAlert
      v-if="pendingTransition"
      type="warning"
      title="Есть несохранённые изменения"
      data-testid="unsaved-guard-banner"
    >
      Перед переходом выберите действие: остаться и сохранить изменения в демо-журнале либо
      сбросить черновик.
      <template #actions>
        <FxButton size="small" data-testid="unsaved-stay-btn" @click="stayOnCurrentScreen">
          Остаться
        </FxButton>
        <FxButton
          size="small"
          type="warning"
          data-testid="unsaved-discard-btn"
          @click="discardAndContinue"
        >
          Сбросить и перейти
        </FxButton>
      </template>
    </FxAlert>

    <FxAlert
      v-if="savedNotice"
      type="success"
      title="Изменения применены в макете"
      data-testid="settings-saved-notice"
    >
      {{ savedNotice.message }}
      <template #actions>
        <FxButton
          size="small"
          secondary
          data-testid="open-saved-audit-btn"
          @click="openAuditEntryFromNotice"
        >
          Открыть запись в журнале
        </FxButton>
      </template>
    </FxAlert>

    <!-- Settings View -->
    <section
      v-if="activeView === 'settings'"
      class="fx-admin-proto__settings"
      :class="{ 'is-mobile-detail': mobileDetailOpen }"
      data-testid="settings-view"
    >
      <FxAlert
        v-if="!capabilities.canEditSettings"
        type="info"
        title="Режим только для чтения"
        data-testid="settings-readonly-notice"
      >
        У роли «{{ capabilities.roleLabel }}» нет прав на редактирование параметров компании.
        Раздел безопасности скрыт политикой доступа.
      </FxAlert>

      <div class="fx-admin-proto__settings-layout">
        <aside class="fx-admin-proto__groups-panel" aria-label="Группы настроек">
          <label class="fx-admin-proto__field-label" for="settings-search">
            Поиск по настройкам
          </label>
          <input
            id="settings-search"
            v-model="settingsQuery"
            type="search"
            class="fx-admin-proto__input"
            placeholder="Например: пояс, домен, 2FA…"
            data-testid="settings-search-input"
          />

          <div
            v-if="filteredGroups.length === 0"
            class="fx-admin-proto__empty-box"
            data-testid="settings-search-empty"
          >
            <FxEmpty description="Параметры не найдены" />
            <FxButton size="small" @click="settingsQuery = ''">Сбросить поиск</FxButton>
          </div>

          <ul v-else class="fx-admin-proto__group-list">
            <li v-for="entry in filteredGroups" :key="entry.group.id">
              <button
                type="button"
                class="fx-admin-proto__group-item"
                :class="{
                  'is-active': activeGroupEntry?.group.id === entry.group.id,
                  'is-restricted': entry.restricted,
                }"
                :data-testid="`settings-group-${entry.group.id}`"
                @click="selectGroup(entry.group.id)"
              >
                <div class="fx-admin-proto__group-item-top">
                  <span class="fx-admin-proto__group-title">{{ entry.group.title }}</span>
                  <FxTag
                    v-if="dirtyCountByGroup[entry.group.id] > 0"
                    type="warning"
                    size="small"
                  >
                    {{ dirtyCountByGroup[entry.group.id] }}
                  </FxTag>
                  <FxTag v-else-if="entry.restricted" type="error" size="small">
                    Закрыто
                  </FxTag>
                </div>
                <span class="fx-admin-proto__group-meta">
                  {{ entry.group.scopeLabel }}
                  <template v-if="!entry.restricted"> · {{ entry.fields.length }} пар.</template>
                </span>
              </button>
            </li>
          </ul>
        </aside>

        <div class="fx-admin-proto__group-detail">
          <div class="fx-admin-proto__mobile-bar">
            <FxButton
              size="small"
              secondary
              data-testid="mobile-back-to-groups"
              @click="requestMobileBack"
            >
              ← К группам
            </FxButton>
          </div>

          <template v-if="activeGroupEntry">
            <div class="fx-admin-proto__panel-head">
              <div>
                <h2>{{ activeGroupEntry.group.title }}</h2>
                <p class="fx-admin-proto__muted">{{ activeGroupEntry.group.description }}</p>
              </div>
              <FxTag type="info" size="small">{{ activeGroupEntry.group.scopeLabel }}</FxTag>
            </div>

            <div
              v-if="activeGroupEntry.restricted"
              class="fx-admin-proto__forbidden"
              data-testid="security-group-forbidden"
            >
              <h3>Раздел ограничен</h3>
              <p>
                Политики безопасности и закрытые ключи доступны только администратору компании.
              </p>
            </div>

            <div v-else class="fx-admin-proto__fields">
              <div
                v-for="field in activeGroupEntry.fields"
                :key="field.id"
                class="fx-admin-proto__field-card"
                :class="{
                  'is-dirty':
                    !field.sensitive &&
                    draftValues[field.key] !== committedValues[field.key],
                  'is-sensitive': field.sensitive,
                }"
                :data-testid="`setting-field-${field.key}`"
              >
                <div class="fx-admin-proto__field-head">
                  <label :for="`field-${field.id}`" class="fx-admin-proto__field-title">
                    {{ field.label }}
                  </label>
                  <div class="fx-admin-proto__field-badges">
                    <FxTag size="small">{{ field.scopeLabel }}</FxTag>
                    <FxTag v-if="field.sensitive" type="warning" size="small">
                      Закрытое поле
                    </FxTag>
                  </div>
                </div>

                <p class="fx-admin-proto__field-desc">{{ field.description }}</p>
                <p v-if="field.personalContrast" class="fx-admin-proto__field-hint">
                  {{ field.personalContrast }}
                </p>

                <div
                  v-if="field.sensitive"
                  class="fx-admin-proto__secret-mask"
                  :data-testid="`secret-mask-${field.key}`"
                >
                  <span>{{ REDACTED_FIELD_LABEL }}</span>
                  <small>Не отображается в деталях, предпросмотре и журнале</small>
                </div>

                <input
                  v-else-if="field.kind === 'text'"
                  :id="`field-${field.id}`"
                  type="text"
                  class="fx-admin-proto__input"
                  :value="draftValues[field.key]"
                  :disabled="!capabilities.canEditSettings"
                  :data-testid="`setting-input-${field.key}`"
                  @input="
                    updateDraft(field, ($event.target as HTMLInputElement).value)
                  "
                />

                <div v-else-if="field.kind === 'number'" class="fx-admin-proto__number-wrap">
                  <input
                    :id="`field-${field.id}`"
                    type="number"
                    class="fx-admin-proto__input"
                    :value="draftValues[field.key]"
                    :min="field.min"
                    :max="field.max"
                    :disabled="!capabilities.canEditSettings"
                    :data-testid="`setting-input-${field.key}`"
                    @input="
                      updateDraft(field, ($event.target as HTMLInputElement).value)
                    "
                  />
                  <span v-if="field.unit" class="fx-admin-proto__unit">{{ field.unit }}</span>
                </div>

                <select
                  v-else-if="field.kind === 'select'"
                  :id="`field-${field.id}`"
                  class="fx-admin-proto__input"
                  :value="draftValues[field.key]"
                  :disabled="!capabilities.canEditSettings"
                  :data-testid="`setting-input-${field.key}`"
                  @change="
                    updateDraft(field, ($event.target as HTMLSelectElement).value)
                  "
                >
                  <option
                    v-for="opt in field.options"
                    :key="opt.value"
                    :value="opt.value"
                  >
                    {{ opt.label }}
                  </option>
                </select>

                <label v-else-if="field.kind === 'switch'" class="fx-admin-proto__switch-row">
                  <input
                    :id="`field-${field.id}`"
                    type="checkbox"
                    :checked="draftValues[field.key] === 'true'"
                    :disabled="!capabilities.canEditSettings"
                    :data-testid="`setting-input-${field.key}`"
                    @change="
                      updateDraft(
                        field,
                        ($event.target as HTMLInputElement).checked ? 'true' : 'false',
                      )
                    "
                  />
                  <span>
                    {{ draftValues[field.key] === 'true' ? 'Включено' : 'Выключено' }}
                  </span>
                </label>
              </div>
            </div>

            <!-- Preview & Consequences -->
            <section
              v-if="changePreviews.length > 0"
              class="fx-admin-proto__preview"
              data-testid="changes-preview-panel"
            >
              <h3>Предпросмотр изменений ({{ changePreviews.length }})</h3>
              <ul class="fx-admin-proto__diff-list">
                <li
                  v-for="item in changePreviews"
                  :key="item.field.key"
                  :data-testid="`preview-item-${item.field.key}`"
                >
                  <div class="fx-admin-proto__diff-title">
                    <strong>{{ item.field.label }}</strong>
                    <span class="fx-admin-proto__muted">{{ item.field.scopeLabel }}</span>
                  </div>
                  <div class="fx-admin-proto__diff-values">
                    <span class="fx-admin-proto__before">До: {{ item.before }}</span>
                    <span class="fx-admin-proto__arrow" aria-hidden="true">→</span>
                    <span class="fx-admin-proto__after">После: {{ item.after }}</span>
                  </div>
                </li>
              </ul>

              <div
                v-if="allConsequences.length > 0"
                class="fx-admin-proto__consequences"
                data-testid="consequences-preview"
              >
                <h4>Последствия изменений</h4>
                <ul>
                  <li
                    v-for="(item, idx) in allConsequences"
                    :key="`${item.area}-${idx}`"
                    :class="`is-${item.severity}`"
                  >
                    <strong>{{ item.area }}:</strong> {{ item.message }}
                  </li>
                </ul>
              </div>
            </section>

            <footer class="fx-admin-proto__actions-bar">
              <span class="fx-admin-proto__muted">
                <template v-if="isDirty">
                  Несохранённых правок: {{ dirtyFields.length }}
                </template>
                <template v-else>Нет несохранённых изменений</template>
              </span>
              <div class="fx-admin-proto__actions-btns">
                <FxButton
                  :disabled="!isDirty"
                  data-testid="reset-settings-btn"
                  @click="resetDrafts"
                >
                  Отменить
                </FxButton>
                <FxButton
                  type="primary"
                  :disabled="!isDirty || !capabilities.canEditSettings"
                  data-testid="save-settings-btn"
                  @click="saveDraftChanges"
                >
                  Сохранить в демо-журнал
                </FxButton>
              </div>
            </footer>
          </template>
        </div>
      </div>
    </section>

    <!-- Audit View -->
    <section v-else class="fx-admin-proto__audit" data-testid="audit-view">
      <div
        v-if="!capabilities.canViewAudit"
        class="fx-admin-proto__forbidden"
        data-testid="audit-forbidden-state"
      >
        <FxTag type="error" size="small">Доступ запрещён · 403 (макет)</FxTag>
        <h2>Журнал изменений недоступен роли «{{ capabilities.roleLabel }}»</h2>
        <p>
          Просмотр истории изменений компании и сравнение значений «до/после» разрешены только
          администратору компании. Записи не передаются и не отображаются.
        </p>
        <FxButton secondary @click="requestViewSwitch('settings')">
          Вернуться к настройкам
        </FxButton>
      </div>

      <template v-else>
        <div class="fx-admin-proto__audit-filters" data-testid="audit-filters">
          <div class="fx-admin-proto__filter-field">
            <label class="fx-admin-proto__field-label" for="audit-q">Поиск</label>
            <input
              id="audit-q"
              v-model="auditFilters.query"
              type="search"
              class="fx-admin-proto__input"
              placeholder="Действие, объект, инициатор…"
              data-testid="audit-filter-query"
            />
          </div>
          <div class="fx-admin-proto__filter-field">
            <label class="fx-admin-proto__field-label" for="audit-date-from">Дата с</label>
            <input
              id="audit-date-from"
              v-model="auditFilters.dateFrom"
              type="date"
              class="fx-admin-proto__input"
              data-testid="audit-filter-date-from"
            />
          </div>
          <div class="fx-admin-proto__filter-field">
            <label class="fx-admin-proto__field-label" for="audit-date-to">Дата по</label>
            <input
              id="audit-date-to"
              v-model="auditFilters.dateTo"
              type="date"
              class="fx-admin-proto__input"
              data-testid="audit-filter-date-to"
            />
          </div>
          <div class="fx-admin-proto__filter-field">
            <label class="fx-admin-proto__field-label" for="audit-actor">Инициатор</label>
            <select
              id="audit-actor"
              v-model="auditFilters.actor"
              class="fx-admin-proto__input"
              data-testid="audit-filter-actor"
            >
              <option value="">Все инициаторы</option>
              <option v-for="actor in actorOptions" :key="actor" :value="actor">
                {{ actor }}
              </option>
            </select>
          </div>
          <div class="fx-admin-proto__filter-field">
            <label class="fx-admin-proto__field-label" for="audit-object">Объект</label>
            <select
              id="audit-object"
              v-model="auditFilters.objectType"
              class="fx-admin-proto__input"
              data-testid="audit-filter-object"
            >
              <option
                v-for="opt in AUDIT_OBJECT_OPTIONS"
                :key="opt.value || 'all'"
                :value="opt.value"
              >
                {{ opt.label }}
              </option>
            </select>
          </div>
          <div class="fx-admin-proto__filter-field">
            <label class="fx-admin-proto__field-label" for="audit-result">Результат</label>
            <select
              id="audit-result"
              v-model="auditFilters.result"
              class="fx-admin-proto__input"
              data-testid="audit-filter-result"
            >
              <option
                v-for="opt in AUDIT_RESULT_OPTIONS"
                :key="opt.value || 'all'"
                :value="opt.value"
              >
                {{ opt.label }}
              </option>
            </select>
          </div>
          <div class="fx-admin-proto__filter-reset">
            <FxButton
              size="small"
              :disabled="!hasActiveAuditFilters"
              data-testid="audit-reset-filters"
              @click="resetAuditFilters"
            >
              Сбросить фильтры
            </FxButton>
          </div>
        </div>

        <div
          v-if="filteredAuditEntries.length === 0"
          class="fx-admin-proto__empty-box"
          data-testid="audit-empty-state"
        >
          <FxEmpty description="По заданным фильтрам записей не найдено" />
          <FxButton size="small" @click="resetAuditFilters">Показать все записи</FxButton>
        </div>

        <div v-else class="fx-admin-proto__audit-layout">
          <ol class="fx-admin-proto__audit-list" data-testid="audit-list">
            <li
              v-for="entry in filteredAuditEntries"
              :key="entry.id"
              class="fx-admin-proto__audit-item"
              :class="{ 'is-selected': selectedAuditId === entry.id }"
              :data-testid="`audit-entry-${entry.id}`"
            >
              <button
                type="button"
                class="fx-admin-proto__audit-row"
                :aria-expanded="selectedAuditId === entry.id"
                @click="toggleAuditEntry(entry.id)"
              >
                <div class="fx-admin-proto__audit-row-top">
                  <strong>{{ entry.action }}</strong>
                  <FxTag :type="resultTagType(entry.result)" size="small">
                    {{ resultLabel(entry.result) }}
                  </FxTag>
                </div>
                <p class="fx-admin-proto__audit-summary">{{ entry.summary }}</p>
                <div class="fx-admin-proto__audit-meta">
                  <span>{{ formatAuditTimestamp(entry.timestamp) }}</span>
                  <span>· {{ entry.actorName }} ({{ entry.actorRole }})</span>
                  <span>· {{ entry.objectLabel }}</span>
                </div>
              </button>

              <!-- Inline comparison for compact/mobile view -->
              <div
                v-if="selectedAuditId === entry.id"
                class="fx-admin-proto__audit-inline-detail"
              >
                <div
                  v-for="change in entry.changes.map(sanitizeAuditChange)"
                  :key="change.fieldKey"
                  class="fx-admin-proto__diff-card"
                >
                  <strong>{{ change.label }}</strong>
                  <div class="fx-admin-proto__diff-values">
                    <span class="fx-admin-proto__before">До: {{ change.before }}</span>
                    <span class="fx-admin-proto__arrow" aria-hidden="true">→</span>
                    <span class="fx-admin-proto__after">После: {{ change.after }}</span>
                  </div>
                </div>
                <p v-if="entry.detailsNote" class="fx-admin-proto__muted">
                  {{ entry.detailsNote }}
                </p>
              </div>
            </li>
          </ol>

          <aside
            class="fx-admin-proto__audit-detail"
            aria-label="Сравнение значений до и после"
            data-testid="audit-detail-panel"
          >
            <template v-if="selectedAuditEntry">
              <div class="fx-admin-proto__panel-head">
                <div>
                  <h3>{{ selectedAuditEntry.action }}</h3>
                  <p class="fx-admin-proto__muted">
                    {{ formatAuditTimestamp(selectedAuditEntry.timestamp) }} ·
                    {{ selectedAuditEntry.actorName }}
                  </p>
                </div>
                <FxTag :type="resultTagType(selectedAuditEntry.result)" size="small">
                  {{ resultLabel(selectedAuditEntry.result) }}
                </FxTag>
              </div>

              <dl class="fx-admin-proto__detail-meta">
                <div>
                  <dt>Объект</dt>
                  <dd>{{ selectedAuditEntry.objectLabel }} ({{ selectedAuditEntry.objectId }})</dd>
                </div>
                <div>
                  <dt>Область действия</dt>
                  <dd>{{ selectedAuditEntry.scopeLabel }}</dd>
                </div>
                <div>
                  <dt>Инициатор</dt>
                  <dd>{{ selectedAuditEntry.actorName }} — {{ selectedAuditEntry.actorRole }}</dd>
                </div>
              </dl>

              <h4>Сравнение допустимых значений</h4>
              <ul class="fx-admin-proto__diff-list">
                <li
                  v-for="change in sanitizedSelectedChanges"
                  :key="change.fieldKey"
                  :data-testid="`audit-diff-${change.fieldKey}`"
                >
                  <div class="fx-admin-proto__diff-title">
                    <strong>{{ change.label }}</strong>
                    <FxTag v-if="change.sensitive" type="warning" size="small">
                      Закрытое поле
                    </FxTag>
                  </div>
                  <div class="fx-admin-proto__diff-values">
                    <span class="fx-admin-proto__before">До: {{ change.before }}</span>
                    <span class="fx-admin-proto__arrow" aria-hidden="true">→</span>
                    <span class="fx-admin-proto__after">После: {{ change.after }}</span>
                  </div>
                </li>
              </ul>

              <p v-if="selectedAuditEntry.detailsNote" class="fx-admin-proto__muted">
                {{ selectedAuditEntry.detailsNote }}
              </p>
            </template>
            <FxEmpty v-else description="Выберите запись для сравнения до и после" />
          </aside>
        </div>
      </template>
    </section>
  </div>
</template>

<style scoped lang="scss">
.fx-admin-proto {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md, 16px);
  padding: var(--spacing-md, 16px);
  color: var(--color-text);
  max-width: 1280px;
  min-width: 0;
}

.fx-admin-proto__role-switch {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--spacing-xs, 8px);
}

.fx-admin-proto__role-label {
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted);
}

.fx-admin-proto__pill {
  border: 1px solid var(--color-border);
  background: var(--color-bg-elevated, var(--color-bg-page));
  color: var(--color-text);
  border-radius: var(--radius-md, 8px);
  padding: 6px 12px;
  font-size: var(--text-xs, 0.75rem);
  font-weight: 600;
  cursor: pointer;

  &.is-active {
    border-color: var(--color-action-primary, var(--color-link));
    background: var(--color-shell-rail-active, rgba(9, 105, 218, 0.1));
    color: var(--color-action-primary, var(--color-link));
  }
}

.fx-admin-proto__tabs {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs, 8px);
  border-bottom: 1px solid var(--color-border);
  padding-top: var(--spacing-xs, 8px);
}

.fx-admin-proto__tab {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  border: none;
  border-bottom: 2px solid transparent;
  background: transparent;
  color: var(--color-text-muted);
  padding: 10px 14px;
  font-size: var(--text-sm, 0.875rem);
  font-weight: 600;
  cursor: pointer;

  &.is-active {
    color: var(--color-text);
    border-bottom-color: var(--color-action-primary, var(--color-link));
  }
}

.fx-admin-proto__dirty-dot,
.fx-admin-proto__count {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 20px;
  height: 20px;
  padding: 0 6px;
  border-radius: 999px;
  font-size: 11px;
  font-variant-numeric: tabular-nums;
}

.fx-admin-proto__dirty-dot {
  background: var(--color-warning, #d97706);
  color: #fff;
}

.fx-admin-proto__count {
  background: var(--color-shell-rail-active, rgba(128, 128, 128, 0.15));
  color: var(--color-text-muted);
}

.fx-admin-proto__role-summary {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 12px 14px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md, 8px);
  background: var(--color-bg-elevated, var(--color-bg-page));
  font-size: var(--text-sm, 0.875rem);

  p {
    margin: 0;
  }
}

.fx-admin-proto__role-summary-head {
  display: flex;
  align-items: center;
  gap: 8px;
}

.fx-admin-proto__personal-note {
  color: var(--color-text-muted);
  font-size: var(--text-xs, 0.75rem);
}

.fx-admin-proto__settings {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md, 16px);
}

.fx-admin-proto__settings-layout {
  display: grid;
  grid-template-columns: minmax(220px, 280px) minmax(0, 1fr);
  gap: var(--spacing-md, 16px);
  align-items: start;
}

.fx-admin-proto__groups-panel,
.fx-admin-proto__group-detail,
.fx-admin-proto__audit-detail,
.fx-admin-proto__audit-filters,
.fx-admin-proto__forbidden {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md, 8px);
  background: var(--color-bg-elevated, var(--color-bg-page));
  padding: 14px;
  min-width: 0;
}

.fx-admin-proto__groups-panel {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.fx-admin-proto__group-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.fx-admin-proto__group-item {
  width: 100%;
  text-align: left;
  border: 1px solid transparent;
  border-radius: var(--radius-md, 8px);
  background: transparent;
  color: var(--color-text);
  padding: 10px;
  cursor: pointer;
  display: flex;
  flex-direction: column;
  gap: 4px;

  &:hover {
    background: var(--color-shell-rail-active, rgba(128, 128, 128, 0.08));
  }

  &.is-active {
    border-color: var(--color-action-primary, var(--color-link));
    background: var(--color-shell-rail-active, rgba(9, 105, 218, 0.08));
  }
}

.fx-admin-proto__group-item-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.fx-admin-proto__group-title {
  font-weight: 600;
  font-size: var(--text-sm, 0.875rem);
}

.fx-admin-proto__group-meta,
.fx-admin-proto__muted {
  color: var(--color-text-muted);
  font-size: var(--text-xs, 0.75rem);
  margin: 0;
}

.fx-admin-proto__group-detail {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.fx-admin-proto__mobile-bar {
  display: none;
}

.fx-admin-proto__panel-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;

  h2,
  h3 {
    margin: 0 0 4px;
  }
}

.fx-admin-proto__fields {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.fx-admin-proto__field-card {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md, 8px);
  padding: 12px;
  display: flex;
  flex-direction: column;
  gap: 6px;

  &.is-dirty {
    border-color: var(--color-warning, #d97706);
  }
}

.fx-admin-proto__field-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

.fx-admin-proto__field-title,
.fx-admin-proto__field-label {
  font-weight: 600;
  font-size: var(--text-sm, 0.875rem);
}

.fx-admin-proto__field-badges {
  display: inline-flex;
  gap: 6px;
  flex-wrap: wrap;
}

.fx-admin-proto__field-desc,
.fx-admin-proto__field-hint {
  margin: 0;
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted);
}

.fx-admin-proto__field-hint {
  font-style: italic;
}

.fx-admin-proto__input {
  width: 100%;
  min-height: 36px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-bg-page);
  color: var(--color-text);
  padding: 6px 10px;
  font-size: var(--text-sm, 0.875rem);

  &:disabled {
    opacity: 0.65;
    cursor: not-allowed;
  }
}

.fx-admin-proto__number-wrap {
  display: flex;
  align-items: center;
  gap: 8px;
  max-width: 220px;
}

.fx-admin-proto__unit {
  font-size: var(--text-sm, 0.875rem);
  color: var(--color-text-muted);
  white-space: nowrap;
}

.fx-admin-proto__switch-row {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  font-size: var(--text-sm, 0.875rem);
  cursor: pointer;
}

.fx-admin-proto__secret-mask {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding: 8px 10px;
  border-radius: var(--radius-sm, 6px);
  border: 1px dashed var(--color-border);
  background: var(--color-bg-page);
  font-size: var(--text-sm, 0.875rem);
  color: var(--color-text-muted);

  small {
    font-size: var(--text-xs, 0.75rem);
  }
}

.fx-admin-proto__preview {
  border: 1px solid var(--color-warning, #d97706);
  border-radius: var(--radius-md, 8px);
  padding: 12px;
  display: flex;
  flex-direction: column;
  gap: 10px;

  h3,
  h4 {
    margin: 0;
    font-size: var(--text-sm, 0.875rem);
  }
}

.fx-admin-proto__diff-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;

  li {
    border: 1px solid var(--color-border);
    border-radius: var(--radius-sm, 6px);
    padding: 8px 10px;
    display: flex;
    flex-direction: column;
    gap: 4px;
  }
}

.fx-admin-proto__diff-title {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  font-size: var(--text-xs, 0.75rem);
}

.fx-admin-proto__diff-values {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  font-size: var(--text-xs, 0.75rem);
}

.fx-admin-proto__before {
  color: var(--color-text-muted);
}

.fx-admin-proto__after {
  font-weight: 600;
}

.fx-admin-proto__consequences ul {
  margin: 6px 0 0;
  padding-left: 18px;
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: var(--text-xs, 0.75rem);
}

.fx-admin-proto__actions-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 10px;
  border-top: 1px solid var(--color-border);
  padding-top: 12px;
}

.fx-admin-proto__actions-btns {
  display: inline-flex;
  gap: 8px;
  flex-wrap: wrap;
}

.fx-admin-proto__forbidden {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 10px;

  h2,
  h3,
  p {
    margin: 0;
  }
}

.fx-admin-proto__audit {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md, 16px);
}

.fx-admin-proto__audit-filters {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
  gap: 10px;
  align-items: end;
}

.fx-admin-proto__filter-field {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.fx-admin-proto__filter-reset {
  display: flex;
  align-items: center;
}

.fx-admin-proto__audit-layout {
  display: grid;
  grid-template-columns: minmax(0, 1.3fr) minmax(280px, 0.9fr);
  gap: var(--spacing-md, 16px);
  align-items: start;
}

.fx-admin-proto__audit-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.fx-admin-proto__audit-item {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md, 8px);
  background: var(--color-bg-elevated, var(--color-bg-page));
  overflow: hidden;

  &.is-selected {
    border-color: var(--color-action-primary, var(--color-link));
  }
}

.fx-admin-proto__audit-row {
  width: 100%;
  text-align: left;
  border: none;
  background: transparent;
  color: var(--color-text);
  padding: 12px;
  display: flex;
  flex-direction: column;
  gap: 6px;
  cursor: pointer;
}

.fx-admin-proto__audit-row-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

.fx-admin-proto__audit-summary {
  margin: 0;
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted);
}

.fx-admin-proto__audit-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted);
  font-variant-numeric: tabular-nums;
}

.fx-admin-proto__audit-inline-detail {
  display: none;
  border-top: 1px solid var(--color-border);
  padding: 10px 12px;
  flex-direction: column;
  gap: 8px;
}

.fx-admin-proto__diff-card {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: var(--text-xs, 0.75rem);
}

.fx-admin-proto__audit-detail {
  display: flex;
  flex-direction: column;
  gap: 12px;

  h4 {
    margin: 0;
    font-size: var(--text-sm, 0.875rem);
  }
}

.fx-admin-proto__detail-meta {
  margin: 0;
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
  gap: 8px;
  font-size: var(--text-xs, 0.75rem);

  dt {
    color: var(--color-text-muted);
    margin-bottom: 2px;
  }

  dd {
    margin: 0;
    font-weight: 500;
  }
}

.fx-admin-proto__empty-box {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
  padding: 20px;
  border: 1px dashed var(--color-border);
  border-radius: var(--radius-md, 8px);
}

@media (max-width: 767px) {
  .fx-admin-proto__settings-layout,
  .fx-admin-proto__audit-layout {
    grid-template-columns: 1fr;
  }

  .fx-admin-proto__settings:not(.is-mobile-detail) .fx-admin-proto__group-detail {
    display: none;
  }

  .fx-admin-proto__settings.is-mobile-detail .fx-admin-proto__groups-panel {
    display: none;
  }

  .fx-admin-proto__mobile-bar {
    display: flex;
  }

  .fx-admin-proto__audit-detail {
    display: none;
  }

  .fx-admin-proto__audit-inline-detail {
    display: flex;
  }
}
</style>
