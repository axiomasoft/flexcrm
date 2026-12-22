<script setup lang="ts">
import { computed, onScopeDispose, reactive, ref, shallowRef, watch } from 'vue'
import {
  FxCheckbox,
  FxDatePicker,
  FxFlex,
  FxFormItem,
  FxSelect,
  FxTag,
  FxText,
  FxTextField,
} from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxDraftOptions from '~/components/ui/FxDraftOptions.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { useDraft } from '~/composables/useDraft'
import { unavailable } from '~/core/api/cellTransport'
import { getApiClient } from '~/core/api/clientSingleton'
import { draftKey } from '~/core/drafts/storage'
import { useSessionStore } from '~/stores/session.store'
import { projectCoverInitials } from './projectList'
import {
  createEmptyProjectDraft,
  formatProjectCreateError,
  isEmptyProjectDraft,
  parseProjectTags,
  PROJECT_MAX_DESCRIPTION,
  PROJECT_MAX_GOAL,
  PROJECT_MAX_NAME,
  PROJECT_TOOLS,
  PROJECT_VISIBILITY_CHOICES,
  PROJECT_WIZARD_STAGES,
  ProjectDraftSchema,
  restoreProjectCreate,
  saveProjectCreate,
  validateProjectStep0,
  validateProjectStep1,
  type ProjectToolKey,
  type ProjectWizardStep,
} from './projectWizard'

const props = defineProps<{ show: boolean }>()
const emit = defineEmits<{ close: []; created: [id: string]; afterLeave: [] }>()
const session = useSessionStore()

const draft = useDraft(
  ['project', 'new'],
  ProjectDraftSchema,
  createEmptyProjectDraft,
  isEmptyProjectDraft,
)
const scope = session.queryScope
const commandKey = draftKey(
  session.identity?.id ?? '',
  [session.activeAccountId, session.activeCompanyId, session.activeRoleId],
  ['project', 'new', 'pending'],
)
const pendingState = shallowRef<ReturnType<typeof restoreProjectCreate>>(null)
const form = computed(() => pendingState.value?.snapshot ?? draft.value.value)

const busy = ref(false)
const error = ref('')
const errorTargetStep = ref<0 | 1 | null>(null)
const recoveryFailed = ref(false)
try {
  pendingState.value = restoreProjectCreate(commandKey)
} catch {
  recoveryFailed.value = true
}
const unavailableRoster = ref(false)
const options = ref<{ value: string; label: string }[]>([])
const selectedLabels = new Map<string, string>()

const attemptedStep = reactive({ 0: false, 1: false })
const touched = reactive({
  name: false,
  code: false,
  goal: false,
  description: false,
  dates: false,
  tags: false,
})

const listboxProps = { role: 'listbox' }
function optionProps(option: unknown, selected: readonly string[]) {
  const active =
    typeof option === 'object' &&
    option !== null &&
    'value' in option &&
    typeof option.value === 'string' &&
    selected.includes(option.value)
  return { role: 'option', 'aria-selected': active }
}

const hasDraft = computed(() => !isEmptyProjectDraft(form.value))
const draftLabel = computed(() => {
  if (pendingState.value) return 'Ожидает подтверждения'
  if (draft.failed.value) return 'Черновик не сохранён'
  if (draft.conflict.value) return 'Конфликт черновиков'
  return 'Черновик сохранён'
})
const fieldsLocked = computed(() => busy.value || pendingState.value !== null)
const step = computed({
  get: (): ProjectWizardStep => form.value.step,
  set: (value: ProjectWizardStep) => {
    form.value.step = value
  },
})

const visibilityInfo = computed(
  () =>
    PROJECT_VISIBILITY_CHOICES.find((item) => item.value === form.value.visibility) ??
    PROJECT_VISIBILITY_CHOICES[0],
)
const ownerPlaceholder = computed(() => session.identity?.fullName || 'Я')
const tags = computed(() => parseProjectTags(form.value.tags))

const step0Errors = computed(() => validateProjectStep0(form.value))
const step1Errors = computed(() => validateProjectStep1(form.value, session.identity?.id))
const hasStep0Errors = computed(() => Object.keys(step0Errors.value).length > 0)
const hasStep1Errors = computed(() => Object.keys(step1Errors.value).length > 0)

function visibleStep0Error(field: keyof typeof step0Errors.value): string {
  if (field === 'dates' && step0Errors.value.dates) return step0Errors.value.dates
  return attemptedStep[0] || touched[field] ? (step0Errors.value[field] ?? '') : ''
}

function visibleStep1Error(field: keyof typeof step1Errors.value): string {
  if (field === 'total' && step1Errors.value.total) return step1Errors.value.total
  if (attemptedStep[1]) return step1Errors.value[field] ?? ''
  return step1Errors.value[field] && field !== 'owner' ? step1Errors.value[field]! : ''
}

const memberRoleIds = computed(() => new Set([
  ...form.value.moderators,
  ...form.value.members,
  ...form.value.guests,
]))
const actorId = computed(() => session.identity?.id ?? null)

function excludeIds(ids: readonly (string | null | undefined)[]) {
  const blocked = new Set(ids.filter((id): id is string => Boolean(id)))
  return options.value.filter((person) => !blocked.has(person.value))
}

const ownerOptions = computed(() => excludeIds([...memberRoleIds.value]))
const moderatorOptions = computed(() =>
  excludeIds([actorId.value, form.value.owner, ...form.value.members, ...form.value.guests]),
)
const memberOptions = computed(() =>
  excludeIds([actorId.value, form.value.owner, ...form.value.moderators, ...form.value.guests]),
)
const guestOptions = computed(() =>
  excludeIds([actorId.value, form.value.owner, ...form.value.moderators, ...form.value.members]),
)

function rememberOption(value: string, label: string) {
  if (value && label) selectedLabels.set(value, label)
}

function labelOf(id: string): string {
  return (
    selectedLabels.get(id) ??
    options.value.find((item) => item.value === id)?.label ??
    id
  )
}

const effectiveOwnerLabel = computed(() => {
  if (form.value.owner) return labelOf(form.value.owner)
  if (actorId.value) return `${session.identity?.fullName || 'Я'} (вы)`
  return 'Не указан'
})

const selectedTeam = computed(() => {
  const items: {
    id: string
    name: string
    role: 'owner' | 'moderators' | 'members' | 'guests'
    roleLabel: string
  }[] = []
  if (form.value.owner) {
    items.push({ id: form.value.owner, name: labelOf(form.value.owner), role: 'owner', roleLabel: 'Руководитель' })
  }
  for (const id of form.value.moderators) {
    items.push({ id, name: labelOf(id), role: 'moderators', roleLabel: 'Модератор' })
  }
  for (const id of form.value.members) {
    items.push({ id, name: labelOf(id), role: 'members', roleLabel: 'Участник' })
  }
  for (const id of form.value.guests) {
    items.push({ id, name: labelOf(id), role: 'guests', roleLabel: 'Гость' })
  }
  return items
})

const enabledTools = computed(() =>
  (Object.keys(PROJECT_TOOLS) as ProjectToolKey[]).filter((key) => form.value.switches[key]),
)

function removeMember(role: 'owner' | 'moderators' | 'members' | 'guests', id: string) {
  if (fieldsLocked.value) return
  if (role === 'owner') {
    form.value.owner = null
    return
  }
  form.value[role] = form.value[role].filter((item) => item !== id)
}

let search: AbortController | undefined
let inFlight = false

async function roster(q = '') {
  search?.abort()
  const run = (search = new AbortController())
  try {
    const call = getApiClient().call
    if (!call) throw unavailable()
    const result = await call('org.users.index', { q, limit: 100 }, session.contextHeaders, run.signal)
    if (run.signal.aborted) return
    const selected = [
      form.value.owner,
      ...form.value.moderators,
      ...form.value.members,
      ...form.value.guests,
    ].filter((id): id is string => Boolean(id))
    const names = new Map<string, string>()
    for (const id of selected) {
      const existing = selectedLabels.get(id) ?? options.value.find((p) => p.value === id)?.label
      if (existing) names.set(id, existing)
    }
    for (const person of result.data) {
      if (person.id && person.full_name && person.status === 'active') {
        names.set(person.id, person.full_name)
        if (selected.includes(person.id)) rememberOption(person.id, person.full_name)
      }
    }
    options.value = [...names].map(([value, label]) => ({ value, label }))
    unavailableRoster.value = false
  } catch {
    if (!run.signal.aborted) unavailableRoster.value = true
  }
}

watch(
  () => [
    form.value.owner,
    ...form.value.moderators,
    ...form.value.members,
    ...form.value.guests,
  ],
  () => {
    for (const option of options.value) {
      if (
        option.value === form.value.owner ||
        form.value.moderators.includes(option.value) ||
        form.value.members.includes(option.value) ||
        form.value.guests.includes(option.value)
      ) {
        rememberOption(option.value, option.label)
      }
    }
  },
)

watch(
  () => props.show,
  (show) => {
    if (show) {
      if (!pendingState.value) {
        error.value = ''
        errorTargetStep.value = null
      }
      void roster()
    } else {
      search?.abort()
    }
  },
  { immediate: true },
)

watch(
  () => session.queryScope,
  () => {
    search?.abort()
    pendingState.value = null
    error.value = ''
    errorTargetStep.value = null
    selectedLabels.clear()
    options.value = []
    attemptedStep[0] = false
    attemptedStep[1] = false
  },
)

onScopeDispose(() => search?.abort())

function clearError() {
  if (!pendingState.value) {
    error.value = ''
    errorTargetStep.value = null
  }
}

function resetTouched() {
  attemptedStep[0] = false
  attemptedStep[1] = false
  touched.name = false
  touched.code = false
  touched.goal = false
  touched.description = false
  touched.dates = false
  touched.tags = false
}

function discardDraft() {
  if (fieldsLocked.value) return
  draft.clear()
  selectedLabels.clear()
  error.value = ''
  errorTargetStep.value = null
  resetTouched()
}

function goToStep(target: ProjectWizardStep) {
  if (fieldsLocked.value || target === step.value) return
  if (target < step.value) {
    step.value = target
    clearError()
    return
  }
  if (target >= 1) {
    attemptedStep[0] = true
    if (hasStep0Errors.value) {
      step.value = 0
      return
    }
  }
  if (target === 2) {
    attemptedStep[1] = true
    if (hasStep1Errors.value) {
      step.value = 1
      return
    }
  }
  step.value = target
  clearError()
}

function finishCommand() {
  const key = pendingState.value?.key
  pendingState.value = null
  try {
    if (restoreProjectCreate(commandKey)?.key === key) sessionStorage.removeItem(commandKey)
  } catch {
    recoveryFailed.value = true
  }
}

async function submit() {
  if (inFlight || busy.value || scope !== session.queryScope) return
  if (step.value === 0) {
    attemptedStep[0] = true
    if (hasStep0Errors.value) return
    step.value = 1
    clearError()
    return
  }
  if (step.value === 1) {
    attemptedStep[1] = true
    if (hasStep1Errors.value) return
    step.value = 2
    clearError()
    return
  }

  if (!pendingState.value) {
    attemptedStep[0] = true
    if (hasStep0Errors.value) {
      step.value = 0
      return
    }
    attemptedStep[1] = true
    if (hasStep1Errors.value) {
      step.value = 1
      return
    }

    try {
      const existing = restoreProjectCreate(commandKey)
      recoveryFailed.value = false
      if (existing) {
        pendingState.value = existing
        return
      }
      pendingState.value = saveProjectCreate(commandKey, form.value)
    } catch {
      recoveryFailed.value = true
      return
    }
  }
  inFlight = true
  busy.value = true
  error.value = ''
  errorTargetStep.value = null
  const active = pendingState.value
  const context = session.contextHeaders
  try {
    const call = getApiClient().call
    if (!call) throw unavailable()
    const result = await call('projects.project.create', JSON.parse(active.body), {
      ...context,
      idempotencyKey: active.key,
    })
    if (!context.signal.aborted && pendingState.value === active) {
      finishCommand()
      if (JSON.stringify(draft.value.value) === JSON.stringify(active.snapshot)) draft.clear()
      selectedLabels.clear()
      resetTouched()
      emit('created', result.data.id)
    }
  } catch (failure) {
    if (context.signal.aborted || pendingState.value !== active) return
    const formatted = formatProjectCreateError(failure)
    if (formatted.clearPending) {
      if (JSON.stringify(draft.value.value) !== JSON.stringify(active.snapshot)) {
        draft.value.value = structuredClone(active.snapshot)
      }
      finishCommand()
    }
    error.value = formatted.message
    errorTargetStep.value = formatted.targetStep
  } finally {
    inFlight = false
    busy.value = false
  }
}

const primaryLabel = computed(() => {
  if (step.value < 2) return 'Далее'
  return pendingState.value ? 'Повторить создание' : 'Создать проект'
})

const coverPreviewName = computed(() => form.value.name.trim() || 'Новый проект')
const coverPreviewInitials = computed(() =>
  projectCoverInitials({ name: form.value.name || 'Новый проект', code: form.value.code }),
)
</script>

<template>
  <FxSheet
    :show="props.show"
    title="Новый проект"
    :busy="busy"
    :dirty="hasDraft"
    :dirty-label="draftLabel"
    :width="660"
    @close="emit('close')"
    @after-leave="emit('afterLeave')"
  >
    <div class="wizard-steps">
      <FxText depth="3" aria-live="polite" class="wizard-steps__status">
        Шаг {{ step + 1 }} из 3 · {{ PROJECT_WIZARD_STAGES[step] }}
      </FxText>
      <div class="wizard-steps__nav" role="tablist" aria-label="Шаги создания проекта">
        <button
          v-for="(stage, index) in PROJECT_WIZARD_STAGES"
          :key="stage"
          type="button"
          role="tab"
          class="wizard-steps__pill"
          :class="{
            'wizard-steps__pill--active': step === index,
            'wizard-steps__pill--done': step > index,
          }"
          :aria-selected="step === index"
          :disabled="fieldsLocked"
          @click="goToStep(index as ProjectWizardStep)"
        >
          <span class="wizard-steps__index">{{ index + 1 }}</span>
          <span class="wizard-steps__label">{{ stage }}</span>
        </button>
      </div>
    </div>

    <div v-if="step === 0" class="stack wizard-panel">
      <div class="wizard-cover" aria-label="Образец оформления проекта">
        <span class="wizard-cover__avatar" aria-hidden="true">{{ coverPreviewInitials }}</span>
        <div class="wizard-cover__meta">
          <div class="wizard-cover__title">{{ coverPreviewName }}</div>
          <div class="wizard-cover__sub">
            <span v-if="form.code">{{ form.code }}</span>
            <FxTag size="small" :type="form.visibility === 'private' ? 'default' : 'info'">
              {{ visibilityInfo.label }}
            </FxTag>
          </div>
        </div>
      </div>

      <label class="wizard-field">
        <span>Название проекта</span>
        <FxTextField
          v-model:value="form.name"
          autofocus
          :disabled="fieldsLocked"
          :maxlength="PROJECT_MAX_NAME"
          placeholder="Открытие филиала"
          :status="visibleStep0Error('name') ? 'error' : undefined"
          :input-props="{
            'aria-invalid': visibleStep0Error('name') ? 'true' : undefined,
            'aria-describedby': visibleStep0Error('name') ? 'pw-err-name' : undefined,
          }"
          @blur="touched.name = true"
        />
        <span v-if="visibleStep0Error('name')" id="pw-err-name" class="wizard-error" role="alert">
          {{ visibleStep0Error('name') }}
        </span>
      </label>

      <label class="wizard-field">
        <span>Код проекта</span>
        <FxTextField
          :value="form.code"
          :disabled="fieldsLocked"
          maxlength="16"
          placeholder="BRANCH-01"
          :status="visibleStep0Error('code') ? 'error' : undefined"
          :input-props="{
            'aria-invalid': visibleStep0Error('code') ? 'true' : undefined,
            'aria-describedby': visibleStep0Error('code') ? 'pw-err-code pw-hint-code' : 'pw-hint-code',
          }"
          @update:value="form.code = $event.toUpperCase()"
          @blur="touched.code = true"
        />
        <FxText id="pw-hint-code" depth="3" class="wizard-hint">
          От 2 до 16 латинских букв и цифр. Можно использовать дефис и подчёркивание внутри кода.
        </FxText>
        <span v-if="visibleStep0Error('code')" id="pw-err-code" class="wizard-error" role="alert">
          {{ visibleStep0Error('code') }}
        </span>
      </label>

      <label class="wizard-field">
        <span>Цель</span>
        <FxTextField
          v-model:value="form.goal"
          :disabled="fieldsLocked"
          :input-props="{
            'aria-label': 'Цель',
            'aria-invalid': visibleStep0Error('goal') ? 'true' : undefined,
            'aria-describedby': visibleStep0Error('goal') ? 'pw-err-goal' : undefined,
          }"
          :maxlength="PROJECT_MAX_GOAL"
          :status="visibleStep0Error('goal') ? 'error' : undefined"
          @blur="touched.goal = true"
        />
        <span v-if="visibleStep0Error('goal')" id="pw-err-goal" class="wizard-error" role="alert">
          {{ visibleStep0Error('goal') }}
        </span>
      </label>

      <label class="wizard-field">
        <span>Описание</span>
        <FxTextField
          v-model:value="form.description"
          :disabled="fieldsLocked"
          type="textarea"
          :rows="3"
          :maxlength="PROJECT_MAX_DESCRIPTION"
          :status="visibleStep0Error('description') ? 'error' : undefined"
          :input-props="{
            'aria-invalid': visibleStep0Error('description') ? 'true' : undefined,
            'aria-describedby': visibleStep0Error('description') ? 'pw-err-description' : undefined,
          }"
          @blur="touched.description = true"
        />
        <span
          v-if="visibleStep0Error('description')"
          id="pw-err-description"
          class="wizard-error"
          role="alert"
        >
          {{ visibleStep0Error('description') }}
        </span>
      </label>

      <div class="wizard-dates">
        <label class="wizard-field">
          <span>Начало</span>
          <FxDatePicker
            v-model:formatted-value="form.startsOn"
            :disabled="fieldsLocked"
            value-format="yyyy-MM-dd"
            type="date"
            clearable
            @update:formatted-value="touched.dates = true"
          />
        </label>
        <label class="wizard-field">
          <span>Завершение</span>
          <FxDatePicker
            v-model:formatted-value="form.endsOn"
            :disabled="fieldsLocked"
            value-format="yyyy-MM-dd"
            type="date"
            clearable
            @update:formatted-value="touched.dates = true"
          />
        </label>
      </div>
      <FxAlert v-if="visibleStep0Error('dates')" type="error" role="alert">
        {{ visibleStep0Error('dates') }}
      </FxAlert>

      <label class="wizard-field">
        <span>Теги через запятую</span>
        <FxTextField
          v-model:value="form.tags"
          :disabled="fieldsLocked"
          placeholder="До 20 тегов по 64 символа"
          :status="visibleStep0Error('tags') ? 'error' : undefined"
          :input-props="{
            'aria-invalid': visibleStep0Error('tags') ? 'true' : undefined,
            'aria-describedby': visibleStep0Error('tags') ? 'pw-err-tags' : undefined,
          }"
          @blur="touched.tags = true"
        />
        <span v-if="visibleStep0Error('tags')" id="pw-err-tags" class="wizard-error" role="alert">
          {{ visibleStep0Error('tags') }}
        </span>
        <FxText v-else-if="tags.length" depth="3" class="wizard-hint">
          Тегов: {{ tags.length }} из 20
        </FxText>
      </label>
    </div>

    <div v-else-if="step === 1" class="stack wizard-panel">
      <FxFormItem label="Видимость">
        <div class="wizard-field">
          <FxSelect
            v-model:value="form.visibility"
            :disabled="fieldsLocked"
            aria-label="Видимость"
            :options="PROJECT_VISIBILITY_CHOICES.map(({ label, value }) => ({ label, value }))"
          />
          <FxText depth="3" class="wizard-hint">{{ visibilityInfo.hint }}</FxText>
        </div>
      </FxFormItem>

      <FxFormItem label="Руководитель">
        <div class="wizard-field">
          <FxSelect
            v-model:value="form.owner"
            :disabled="fieldsLocked"
            aria-label="Руководитель"
            :options="ownerOptions"
            clearable
            filterable
            remote
            :placeholder="ownerPlaceholder"
            :virtual-scroll="false"
            :menu-props="listboxProps"
            :node-props="(option) => optionProps(option, form.owner ? [form.owner] : [])"
            @search="roster"
          />
          <span v-if="visibleStep1Error('owner')" class="wizard-error" role="alert">
            {{ visibleStep1Error('owner') }}
          </span>
        </div>
      </FxFormItem>

      <FxFormItem label="Модераторы">
        <div class="wizard-field">
          <FxSelect
            v-model:value="form.moderators"
            :disabled="fieldsLocked"
            aria-label="Модераторы"
            multiple
            filterable
            remote
            :options="moderatorOptions"
            :virtual-scroll="false"
            :menu-props="listboxProps"
            :node-props="(option) => optionProps(option, form.moderators)"
            @search="roster"
          />
          <span v-if="visibleStep1Error('moderators')" class="wizard-error" role="alert">
            {{ visibleStep1Error('moderators') }}
          </span>
        </div>
      </FxFormItem>

      <FxFormItem label="Участники">
        <div class="wizard-field">
          <FxSelect
            v-model:value="form.members"
            :disabled="fieldsLocked"
            aria-label="Участники"
            multiple
            filterable
            remote
            :options="memberOptions"
            :virtual-scroll="false"
            :menu-props="listboxProps"
            :node-props="(option) => optionProps(option, form.members)"
            @search="roster"
          />
          <span v-if="visibleStep1Error('members')" class="wizard-error" role="alert">
            {{ visibleStep1Error('members') }}
          </span>
        </div>
      </FxFormItem>

      <FxFormItem label="Гости">
        <div class="wizard-field">
          <FxSelect
            v-model:value="form.guests"
            :disabled="fieldsLocked"
            aria-label="Гости"
            multiple
            filterable
            remote
            :options="guestOptions"
            :virtual-scroll="false"
            :menu-props="listboxProps"
            :node-props="(option) => optionProps(option, form.guests)"
            @search="roster"
          />
          <FxText depth="3" class="wizard-hint">
            Гости видят только назначенные им задачи и задачи, за которыми наблюдают.
          </FxText>
          <span v-if="visibleStep1Error('guests')" class="wizard-error" role="alert">
            {{ visibleStep1Error('guests') }}
          </span>
        </div>
      </FxFormItem>

      <FxAlert v-if="visibleStep1Error('total')" type="error" role="alert">
        {{ visibleStep1Error('total') }}
      </FxAlert>

      <details v-if="selectedTeam.length" class="wizard-roster">
        <summary class="wizard-roster__summary">
          Выбранные сотрудники · {{ selectedTeam.length }}
        </summary>
        <ul class="wizard-roster__list">
          <li v-for="person in selectedTeam" :key="`${person.role}:${person.id}`" class="wizard-roster__item">
            <span class="wizard-roster__name">{{ person.name }}</span>
            <FxTag size="small">{{ person.roleLabel }}</FxTag>
            <FxButton
              text
              size="small"
              :disabled="fieldsLocked"
              :aria-label="`Убрать ${person.name}`"
              @click="removeMember(person.role, person.id)"
            >
              Убрать
            </FxButton>
          </li>
        </ul>
      </details>

      <FxAlert v-if="unavailableRoster" type="warning">
        Список сотрудников недоступен. Можно создать проект для себя.
      </FxAlert>
    </div>

    <div v-else class="stack wizard-panel">
      <div class="wizard-summary">
        <div class="wizard-cover">
          <span class="wizard-cover__avatar" aria-hidden="true">{{ coverPreviewInitials }}</span>
          <div class="wizard-cover__meta">
            <div class="wizard-cover__title">{{ form.name.trim() }}</div>
            <div class="wizard-cover__sub">
              <span>{{ form.code }}</span>
              <FxTag size="small" :type="form.visibility === 'private' ? 'default' : 'info'">
                {{ visibilityInfo.label }}
              </FxTag>
            </div>
          </div>
        </div>
        <dl class="wizard-summary__grid">
          <dt>Доступ</dt>
          <dd>{{ visibilityInfo.hint }}</dd>
          <dt>Руководитель</dt>
          <dd>{{ effectiveOwnerLabel }}</dd>
          <dt>Команда</dt>
          <dd>
            Модераторов: {{ form.moderators.length }} · Участников: {{ form.members.length }} · Гостей: {{ form.guests.length }}
          </dd>
          <template v-if="form.startsOn || form.endsOn">
            <dt>Сроки</dt>
            <dd>{{ form.startsOn || '—' }} — {{ form.endsOn || '—' }}</dd>
          </template>
          <template v-if="tags.length">
            <dt>Теги</dt>
            <dd>{{ tags.join(', ') }}</dd>
          </template>
        </dl>
      </div>

      <div class="wizard-tools">
        <div class="wizard-tools__heading">Подключаемые разделы</div>
        <div v-for="(toolMeta, toolKey) in PROJECT_TOOLS" :key="toolKey" class="wizard-tools__item">
          <FxCheckbox
            v-model:checked="form.switches[toolKey]"
            :disabled="fieldsLocked"
          >
            {{ toolMeta.label }}
          </FxCheckbox>
          <FxText depth="3" class="wizard-hint">{{ toolMeta.hint }}</FxText>
        </div>
      </div>

      <FxAlert v-if="!enabledTools.length" type="info">
        Дополнительные разделы отключены — будет создана только карточка проекта.
      </FxAlert>

      <FxText depth="3" class="wizard-hint">
        После создания в карточке появится статус подготовки диска, чата и группы. При частичной готовности можно повторить подключение.
      </FxText>
    </div>

    <FxDraftOptions
      v-if="!fieldsLocked && (hasDraft || draft.failed.value || draft.conflict.value || draft.shared.value)"
      :shared="draft.shared.value"
      :conflict="draft.conflict.value"
      :failed="draft.failed.value"
      :dirty="hasDraft"
      @toggle="draft.toggle"
      @reconcile="draft.reconcile"
    />

    <FxAlert v-if="recoveryFailed" type="error" role="alert">
      Не удалось прочитать или сохранить команду создания. Проверьте доступ к хранилищу вкладки.
    </FxAlert>
    <FxAlert v-if="error" type="error" role="alert">
      {{ error }}
      <template v-if="errorTargetStep !== null && step !== errorTargetStep && !pendingState" #actions>
        <FxButton size="small" secondary type="error" @click="goToStep(errorTargetStep)">
          {{ errorTargetStep === 0 ? 'К описанию' : 'К участникам' }}
        </FxButton>
      </template>
    </FxAlert>

    <template #footer>
      <div class="wizard-footer">
        <FxButton
          v-if="hasDraft && !pendingState"
          text
          class="wizard-footer__discard"
          :disabled="busy"
          @click="discardDraft"
        >
          Сбросить черновик
        </FxButton>
        <FxFlex justify="end" class="wizard-footer__actions">
          <FxButton v-if="step" :disabled="fieldsLocked" @click="goToStep((step - 1) as ProjectWizardStep)">
            Назад
          </FxButton>
          <FxButton type="primary" :disabled="busy" :loading="busy" @click="submit">
            {{ primaryLabel }}
          </FxButton>
        </FxFlex>
      </div>
    </template>
  </FxSheet>
</template>

<style scoped lang="scss">
.wizard-steps {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
}

.wizard-steps__status {
  font-size: var(--text-sm, 13px);
}

.wizard-steps__nav {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--spacing-2xs);
}

.wizard-steps__pill {
  display: inline-flex;
  align-items: center;
  gap: var(--spacing-2xs);
  min-width: 0;
  padding: var(--spacing-2xs) var(--spacing-xs);
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border);
  background: var(--color-bg-subtle);
  color: var(--color-text-muted);
  font: inherit;
  font-size: var(--text-xs, 12px);
  text-align: start;
  cursor: pointer;
}

.wizard-steps__pill--active {
  color: var(--color-text);
  border-color: color-mix(in srgb, var(--color-action-primary) 55%, transparent);
  background: color-mix(in srgb, var(--color-action-primary) 10%, var(--color-bg-elevated));
  font-weight: 600;
}

.wizard-steps__pill--done {
  color: var(--color-text);
}

.wizard-steps__pill:disabled {
  opacity: 0.65;
  cursor: default;
}

.wizard-steps__index {
  display: inline-grid;
  place-items: center;
  width: 18px;
  height: 18px;
  border-radius: var(--radius-full);
  background: var(--color-bg-elevated);
  border: 1px solid var(--color-border);
  flex-shrink: 0;
  font-size: 11px;
}

.wizard-steps__label {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.wizard-panel {
  min-width: 0;
}

.wizard-cover {
  display: flex;
  align-items: center;
  gap: var(--spacing-sm);
  padding: var(--spacing-sm);
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border);
  background: var(--color-bg-subtle);
  min-width: 0;
}

.wizard-cover__avatar {
  display: inline-grid;
  place-items: center;
  width: 40px;
  height: 40px;
  border-radius: var(--radius-md);
  background: var(--color-shell-rail-active);
  color: var(--color-action-primary);
  font-weight: 700;
  font-size: var(--text-sm, 13px);
  flex-shrink: 0;
}

.wizard-cover__meta {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.wizard-cover__title {
  font-weight: 600;
  color: var(--color-text);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.wizard-cover__sub {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
}

.wizard-field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  width: 100%;
  min-width: 0;
}

.wizard-dates {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--spacing-sm);
}

.wizard-hint {
  font-size: var(--text-xs, 12px);
  line-height: 1.4;
}

.wizard-error {
  font-size: var(--text-xs, 12px);
  line-height: 1.4;
  color: var(--color-status-error);
}

.wizard-roster {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: var(--spacing-xs) var(--spacing-sm);
  background: var(--color-bg-subtle);
}

.wizard-roster__summary {
  cursor: pointer;
  font-size: var(--text-sm, 13px);
  font-weight: 500;
  color: var(--color-text);
  min-height: 28px;
  display: flex;
  align-items: center;
}

.wizard-roster__list {
  list-style: none;
  margin: var(--spacing-xs) 0 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-2xs);
}

.wizard-roster__item {
  display: flex;
  align-items: center;
  gap: var(--spacing-xs);
  min-width: 0;
}

.wizard-roster__name {
  flex: 1 1 auto;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.wizard-summary {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.wizard-summary__grid {
  display: grid;
  grid-template-columns: minmax(96px, 128px) minmax(0, 1fr);
  gap: var(--spacing-2xs) var(--spacing-sm);
  margin: 0;
  font-size: var(--text-sm, 13px);

  dt {
    color: var(--color-text-muted);
  }

  dd {
    margin: 0;
    color: var(--color-text);
    overflow-wrap: anywhere;
  }
}

.wizard-tools {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
}

.wizard-tools__heading {
  font-size: var(--text-sm, 13px);
  font-weight: 600;
  color: var(--color-text);
}

.wizard-tools__item {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding-inline-start: var(--spacing-2xs);
}

.wizard-footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
  width: 100%;
}

.wizard-footer__discard {
  margin-inline-end: auto;
}

.wizard-footer__actions {
  margin-inline-start: auto;
}

@include fx-respond-below($bp-mobile) {
  .wizard-steps__nav {
    display: none;
  }

  .wizard-dates {
    grid-template-columns: 1fr;
  }

  .wizard-summary__grid {
    grid-template-columns: 1fr;
    gap: 2px;

    dd {
      margin-block-end: var(--spacing-2xs);
    }
  }

  .wizard-footer {
    flex-direction: column-reverse;
    align-items: stretch;
  }

  .wizard-footer__discard,
  .wizard-footer__actions {
    margin-inline: 0;
  }

  .wizard-footer__actions {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
  }
}
</style>
