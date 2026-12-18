<script setup lang="ts">
import { computed, onScopeDispose, reactive, ref, watch } from 'vue'
import { FxCheckbox, FxDatePicker, FxFlex, FxFormItem, FxSelect, FxText, FxTextField } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable, type ProjectCreate } from '~/core/api/cellTransport'
import { ApiError } from '~/core/contracts/problem.contracts'
import { useSessionStore } from '~/stores/session.store'

const props = defineProps<{ show: boolean }>()
const emit = defineEmits<{ close: []; created: [id: string]; afterLeave: [] }>()
const session = useSessionStore()
const stages = ['Описание', 'Участники и доступ', 'Инструменты']
const visibility = [
  { label: 'Только участники', value: 'private' },
  { label: 'Все сотрудники компании', value: 'internal_company' },
]
const tools = { tasks: 'Задачи', drive: 'Файлы', chat: 'Общий чат', feed: 'Группа в ленте', notifications: 'Уведомления' }
function draft() {
  return {
    code: '', name: '', goal: '', description: '', tags: '', startsOn: null as string | null, endsOn: null as string | null,
    visibility: 'private' as ProjectCreate['visibility'], owner: null as string | null,
    members: [] as string[], guests: [] as string[],
    switches: { tasks: true, drive: true, chat: true, feed: true, notifications: true },
  }
}
const form = reactive(draft())
const step = ref(0)
const busy = ref(false)
const error = ref('')
const unavailableRoster = ref(false)
const options = ref<{ value: string; label: string }[]>([])
const listboxProps = { role: 'listbox' }
function optionProps(option: unknown, selected: readonly string[]) {
  const active = typeof option === 'object' && option !== null && 'value' in option && typeof option.value === 'string' && selected.includes(option.value)
  return { role: 'option', 'aria-selected': active }
}
const people = computed(() => options.value.filter((p) => p.value !== session.identity?.id && p.value !== form.owner))
const tags = computed(() => Array.from(new Set(form.tags.split(',').map((tag) => tag.trim()).filter(Boolean))))
const invalid = computed(() => !form.name.trim() || !/^[A-Z0-9][A-Z0-9_-]{1,15}$/.test(form.code) ||
  !!(form.startsOn && form.endsOn && form.endsOn < form.startsOn) || tags.value.length > 20 || tags.value.some((tag) => tag.length > 64))
let search: AbortController | undefined
let pending: { key: string; body: ProjectCreate } | undefined
async function roster(q = '') {
  search?.abort()
  const run = search = new AbortController()
  try {
    const call = getApiClient().call
    if (!call) throw unavailable()
    const result = await call('org.users.index', { q, limit: 100 }, session.contextHeaders, run.signal)
    if (run.signal.aborted) return
    const selected = [form.owner, ...form.members, ...form.guests]
    const names = new Map(options.value.filter((p) => selected.includes(p.value)).map((p) => [p.value, p.label]))
    for (const p of result.data) {
      if (p.id && p.full_name && p.status === 'active') names.set(p.id, p.full_name)
    }
    options.value = [...names].map(([value, label]) => ({ value, label }))
    unavailableRoster.value = false
  } catch {
    if (!run.signal.aborted) unavailableRoster.value = true
  }
}
watch(() => props.show, (show) => {
  if (show) {
    if (!pending) {
      Object.assign(form, draft())
      step.value = 0
      error.value = ''
      options.value = []
    }
    void roster()
  } else search?.abort()
})
onScopeDispose(() => search?.abort())
async function submit() {
  if (invalid.value || busy.value) return
  if (step.value < 2) { step.value++; return }
  busy.value = true
  error.value = ''
  pending ??= {
    key: crypto.randomUUID(),
    body: {
      code: form.code, name: form.name.trim(), description: form.description.trim() || null, goal: form.goal.trim() || null,
      startsOn: form.startsOn, endsOn: form.endsOn, visibility: form.visibility, tags: tags.value,
      ownerId: form.owner ?? undefined, switches: { ...form.switches }, guestScope: 'assigned_or_followed_only',
      memberRefs: [
        ...form.members.map((userId) => ({ userId, role: 'project_member' as const })),
        ...form.guests.map((userId) => ({ userId, role: 'external_guest' as const })),
      ],
    },
  }
  const context = session.contextHeaders
  try {
    const call = getApiClient().call
    if (!call) throw unavailable()
    const result = await call('projects.project.create', pending.body, { ...context, idempotencyKey: pending.key })
    if (!context.signal.aborted) {
      pending = undefined
      emit('created', result.data.id)
    }
  } catch (e) {
    if (e instanceof ApiError && [403, 404, 409, 422].includes(e.status)) {
      pending = undefined
      error.value = e.status === 403 ? 'Недостаточно прав для создания проекта или изменения состава.'
        : 'Проверьте код проекта, сроки и состав участников.'
    } else error.value = 'Ответ не получен. Повторите создание с теми же данными.'
  } finally { busy.value = false }
}
</script>

<template>
  <FxSheet :show="props.show" title="Новый проект" :busy="busy" :width="660" @close="emit('close')" @after-leave="emit('afterLeave')">
    <FxText depth="3" aria-live="polite">Шаг {{ step + 1 }} из 3 · {{ stages[step] }}</FxText>
    <div v-if="step === 0" class="stack">
      <label>Название проекта<FxTextField v-model:value="form.name" autofocus maxlength="160" placeholder="Открытие филиала" /></label>
      <label>Код проекта<FxTextField :value="form.code" maxlength="16" placeholder="BRANCH-01" @update:value="form.code = $event.toUpperCase()" /></label>
      <FxText depth="3">От 2 до 16 латинских букв и цифр. Можно использовать дефис и подчёркивание внутри кода.</FxText>
      <label>Цель<FxTextField v-model:value="form.goal" :input-props="{ 'aria-label': 'Цель' }" maxlength="500" /></label>
      <label>Описание<FxTextField v-model:value="form.description" type="textarea" :rows="3" maxlength="12000" /></label>
      <FxFlex>
        <label>Начало<FxDatePicker v-model:formatted-value="form.startsOn" value-format="yyyy-MM-dd" type="date" clearable /></label>
        <label>Завершение<FxDatePicker v-model:formatted-value="form.endsOn" value-format="yyyy-MM-dd" type="date" clearable /></label>
      </FxFlex>
      <FxAlert v-if="form.endsOn && form.startsOn && form.endsOn < form.startsOn" type="error">Завершение раньше начала проекта.</FxAlert>
      <label>Теги через запятую<FxTextField v-model:value="form.tags" placeholder="До 20 тегов по 64 символа" /></label>
    </div>
    <div v-else-if="step === 1" class="stack">
      <FxFormItem label="Видимость">
        <FxSelect v-model:value="form.visibility" aria-label="Видимость" :options="visibility" />
      </FxFormItem>
      <FxFormItem label="Руководитель">
        <FxSelect v-model:value="form.owner" aria-label="Руководитель" :options="options.filter((p) => !form.members.includes(p.value) && !form.guests.includes(p.value))"
          clearable filterable remote placeholder="Я" :virtual-scroll="false" :menu-props="listboxProps"
          :node-props="(option) => optionProps(option, form.owner ? [form.owner] : [])" @search="roster" />
      </FxFormItem>
      <FxFormItem label="Участники">
        <FxSelect v-model:value="form.members" aria-label="Участники" multiple filterable remote :options="people.filter((p) => !form.guests.includes(p.value))"
          :virtual-scroll="false" :menu-props="listboxProps" :node-props="(option) => optionProps(option, form.members)" @search="roster" />
      </FxFormItem>
      <FxFormItem label="Гости">
        <FxSelect v-model:value="form.guests" aria-label="Гости" multiple filterable remote :options="people.filter((p) => !form.members.includes(p.value))"
          :virtual-scroll="false" :menu-props="listboxProps" :node-props="(option) => optionProps(option, form.guests)" @search="roster" />
      </FxFormItem>
      <FxText depth="3">Гости видят только назначенные им задачи и задачи, за которыми наблюдают.</FxText>
      <FxAlert v-if="unavailableRoster" type="warning">Список сотрудников недоступен. Можно создать проект для себя.</FxAlert>
    </div>
    <template v-else>
      <h3>{{ form.name }}</h3>
      <FxCheckbox v-for="(label, tool) in tools" :key="tool" v-model:checked="form.switches[tool]" :disabled="busy || !!error && !!pending">{{ label }}</FxCheckbox>
      <FxText depth="3">После создания в карточке появится статус подготовки диска, чата и группы.</FxText>
    </template>
    <FxAlert v-if="error" type="error" role="alert">{{ error }}</FxAlert>
    <FxFlex justify="end">
      <FxButton v-if="step" :disabled="busy || !!pending" @click="step--; error = ''">Назад</FxButton>
      <FxButton type="primary" :disabled="invalid || busy" :loading="busy" @click="submit">
        {{ step < 2 ? 'Далее' : pending ? 'Повторить создание' : 'Создать проект' }}
      </FxButton>
    </FxFlex>
  </FxSheet>
</template>
