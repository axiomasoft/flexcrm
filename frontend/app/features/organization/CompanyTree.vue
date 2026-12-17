<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { onBeforeRouteLeave } from 'vue-router'
import { FxCard, FxCheckbox, FxSelect, FxTextField } from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import { getApiClient } from '~/core/api/clientSingleton'
import { unavailable, type CellCall, type CellResult } from '~/core/api/cellTransport'
import { ApiError } from '~/core/contracts/problem.contracts'
import { useSessionStore } from '~/stores/session.store'

type Node = CellResult<'org.departments.index'>['data'][number]
type Person = CellResult<'org.users.index'>['data'][number]
type Detail = CellResult<'org.departments.show'>
type Leadership = CellResult<'org.departments.leadership'>
type Preview = CellResult<'org.departments.change_preview'>
type Mode = 'new' | 'move' | 'close' | 'reassign' | 'secondary' | 'team'
type Selection = { departmentIds: string[]; employeeIds: string[] }
type PendingCommand = { scope: string; run: (signal: AbortSignal) => Promise<string | undefined> }

const props = defineProps<{ picking?: boolean }>()
const emit = defineEmits<{ confirmed: [selection: Selection]; draftChanged: [hasSelection: boolean] }>()
const session = useSessionStore()
const rights = ref<NonNullable<CellResult<'org.departments.index'>['permissions']>>([])
const canEdit = computed(() => rights.value.includes('org.department.edit'))
const canCreate = computed(() => rights.value.includes('org.department.create'))
const canClose = computed(() => canEdit.value && rights.value.includes('org.department.delete'))
const activeContext = session.contextHeaders
const roots = ref<Node[]>([])
const branches = ref(new Map<string, { nodes: Node[]; next: string | null }>())
const expanded = ref(new Set<string>())
const rootCursor = ref<string | null>(null)
const query = ref('')
const selected = ref<Detail>()
const people = ref<Person[]>([])
const leadership = ref<Leadership>()
const peopleNext = ref<string | null>(null)
const personQuery = ref('')
const searchPeople = ref<Person[]>([])
const departments = ref<Node[]>([])
const candidatePeople = ref<Person[]>([])
const departmentQuery = ref('')
const candidateQuery = ref('')
const failure = ref('')
const actionFailure = ref('')
const rowFailure = ref('')
const rootBusy = ref(false)
const opening = ref(false)
const expandBusy = ref(new Set<string>())
const busy = ref(false)
const mode = ref<Mode>()
const preview = ref<Preview>()
const name = ref('')
const destination = ref<string | null>(null)
const head = ref<string | null>(null)
const user = ref<string | null>(null)
const role = ref<'member' | 'head' | 'deputy'>('member')
const primary = ref(false)
const team = ref<Selection>({ departmentIds: [], employeeIds: [] })
const teamDirty = ref(false)
const finalTeam = ref<Selection>()
const notice = ref('')
const initialDraft = ref('')
const key = ref('')
const pending = ref<PendingCommand>()
const conflicted = ref(false)
let focused: HTMLElement | null = null
let rootRun: AbortController | undefined
let detailRun: AbortController | undefined
let peopleRun: AbortController | undefined
let leadershipRun: AbortController | undefined
let optionsRun: AbortController | undefined
let searchRun: AbortController | undefined
let commandRun: AbortController | undefined
const openController = new AbortController()

const call: CellCall = (operation, input, context, signal) => {
  const request = getApiClient().call
  if (!request) throw unavailable()
  return request(operation, input, context, signal)
}
function message(error: unknown) {
  if (error instanceof ApiError && error.status === 403) return 'Нет доступа в текущей рабочей области.'
  if (error instanceof ApiError && error.status === 404) return 'Запись недоступна.'
  if (requiresPreview(error)) return 'Данные изменились. Обновите предпросмотр.'
  if (error instanceof ApiError && error.errorCode === 'org.department_member_already_assigned') return 'Сотрудник уже состоит в этом отделе.'
  return error instanceof Error ? error.message : 'Не удалось получить данные.'
}
function requiresPreview(error: unknown) {
  return error instanceof ApiError && ([412, 428].includes(error.status) || error.errorCode === 'org.department_preview_changed')
}
function options(nodes: Node[]) {
  return nodes.flatMap((node) => node.id && node.name ? [{ label: node.name, value: node.id }] : [])
}
function optionProps(option: unknown, value: string | null) {
  const selected = typeof option === 'object' && option !== null && 'value' in option && option.value === value
  return { role: 'option', 'aria-selected': selected }
}
const visible = computed(() => {
  const result: { node: Node; depth: number }[] = []
  function add(nodes: Node[], depth: number) {
    for (const node of nodes) {
      result.push({ node, depth })
      if (node.id && expanded.value.has(node.id) && !query.value.trim()) add(branches.value.get(node.id)?.nodes ?? [], depth + 1)
    }
  }
  add(roots.value, 0)
  return result
})
const availableDepartments = computed(() => options(departments.value.filter((node) => mode.value === 'new' || node.id !== selected.value?.id)))
const availablePeople = computed(() => candidatePeople.value
  .filter((person) => mode.value !== 'secondary' || !people.value.some((member) => member.id === person.id))
  .flatMap((person) => person.id && person.full_name ? [{ label: person.full_name, value: person.id }] : []))
const canPlanDepartment = computed(() => selected.value?.id !== undefined && selected.value.version !== undefined && selected.value.parent_id !== undefined)
const headChanged = computed(() => selected.value?.head_user_id !== undefined && head.value !== selected.value.head_user_id)
const draft = computed(() => JSON.stringify([name.value, destination.value, head.value, user.value, role.value, primary.value, team.value]))
const dirty = computed(() => pending.value !== undefined || preview.value !== undefined || draft.value !== initialDraft.value || teamDirty.value)
const needPreview = computed(() => mode.value === 'move' || mode.value === 'close' || mode.value === 'reassign')
const canSave = computed(() => {
  if (conflicted.value) return false
  if (pending.value) return true
  if (mode.value === 'new') return Boolean(name.value.trim())
  if (mode.value === 'secondary') return user.value !== null
  return Boolean(preview.value && needPreview.value)
})
const canPreview = computed(() => mode.value === 'reassign' ? destination.value !== null :
  mode.value !== 'move' || destination.value !== selected.value?.parent_id || headChanged.value)

async function loadRoots(append = false) {
  rootRun?.abort()
  const run = new AbortController()
  rootRun = run
  rootBusy.value = true
  failure.value = ''
  if (!append) {
    roots.value = []
    rootCursor.value = null
  }
  try {
    const q = query.value.trim()
    const result = await call('org.departments.index', {
      ...(q ? { q } : { parentId: null }), cursor: append ? rootCursor.value ?? undefined : undefined,
    }, activeContext, run.signal)
    rights.value = result.permissions ?? []
    roots.value = [...roots.value, ...result.data]
    rootCursor.value = result.meta.next_cursor
  } catch (error) {
    if (!run.signal.aborted) failure.value = message(error)
  } finally {
    if (!run.signal.aborted) rootBusy.value = false
  }
}
async function loadBranch(node: Node, append = false) {
  const id = node.id
  if (!id || expandBusy.value.has(id)) return
  expandBusy.value.add(id)
  failure.value = ''
  try {
    const prior = branches.value.get(id)
    const result = await call('org.departments.index', {
      parentId: id, cursor: append ? prior?.next ?? undefined : undefined,
    }, activeContext, openController.signal)
    branches.value.set(id, { nodes: [...(append ? prior?.nodes ?? [] : []), ...result.data], next: result.meta.next_cursor })
  } catch (error) {
    if (!openController.signal.aborted) failure.value = message(error)
  } finally {
    expandBusy.value.delete(id)
  }
}
function toggle(node: Node) {
  if (!node.id) return
  if (expanded.value.has(node.id)) {
    expanded.value.delete(node.id)
    return
  }
  branches.value.delete(node.id)
  expanded.value.add(node.id)
  void loadBranch(node)
}
async function inspect(id: string) {
  detailRun?.abort()
  peopleRun?.abort()
  leadershipRun?.abort()
  const run = new AbortController()
  detailRun = run
  selected.value = undefined
  people.value = []
  leadership.value = undefined
  rowFailure.value = ''
  personQuery.value = ''
  opening.value = true
  try {
    selected.value = await call('org.departments.show', { id }, activeContext, run.signal)
    if (selected.value.id !== undefined) await Promise.all([loadPeople(id), loadLeadership(id)])
  } catch (error) {
    if (!run.signal.aborted) rowFailure.value = message(error)
  } finally {
    if (!run.signal.aborted) opening.value = false
  }
}
async function loadLeadership(id: string, append = false) {
  leadershipRun?.abort()
  const run = new AbortController()
  leadershipRun = run
  const previous = append ? leadership.value?.deputies : undefined
  try {
    const value = await call('org.departments.leadership', {
      id, cursor: previous?.meta.next_cursor ?? undefined,
    }, activeContext, run.signal)
    if (selected.value?.id !== id) return
    if (previous && value.deputies) value.deputies.data = [...previous.data, ...value.deputies.data]
    leadership.value = value
  } catch (error) {
    if (!run.signal.aborted && selected.value?.id === id && !(error instanceof ApiError && [403, 404].includes(error.status))) {
      rowFailure.value = message(error)
    }
  }
}
async function loadPeople(id: string, append = false) {
  peopleRun?.abort()
  const run = new AbortController()
  peopleRun = run
  if (!append) {
    people.value = []
    peopleNext.value = null
  }
  try {
    const data = await call('org.users.index', {
      departmentId: id, q: personQuery.value.trim(), cursor: append ? peopleNext.value ?? undefined : undefined,
    }, activeContext, run.signal)
    if (selected.value?.id === id) {
      people.value.push(...data.data)
      peopleNext.value = data.meta.next_cursor
    }
  } catch (error) {
    if (!run.signal.aborted && selected.value?.id === id) rowFailure.value = message(error)
  }
}
async function loadOptions() {
  optionsRun?.abort()
  const run = new AbortController()
  optionsRun = run
  try {
    const [nodes, users] = await Promise.all([
      call('org.departments.index', { q: departmentQuery.value.trim(), limit: 100 }, activeContext, run.signal),
      call('org.users.index', { q: candidateQuery.value.trim(), limit: 100 }, activeContext, run.signal),
    ])
    departments.value = nodes.data
    candidatePeople.value = users.data
  } catch (error) {
    if (!run.signal.aborted) actionFailure.value = message(error)
  }
}
async function findPeople(q: string) {
  searchRun?.abort()
  const run = new AbortController()
  searchRun = run
  searchPeople.value = []
  if (!q) return
  try {
    const result = await call('org.users.index', { q, limit: 25 }, activeContext, run.signal)
    searchPeople.value = result.data
  } catch (error) {
    if (!run.signal.aborted) failure.value = message(error)
  }
}
watch(query, (_value, _prior, onCleanup) => {
  const timer = setTimeout(() => {
    void loadRoots()
    void findPeople(query.value.trim())
  }, 250)
  onCleanup(() => clearTimeout(timer))
})
watch(personQuery, (_value, _prior, onCleanup) => {
  const timer = setTimeout(() => {
    if (selected.value?.id) void loadPeople(selected.value.id)
  }, 250)
  onCleanup(() => clearTimeout(timer))
})
watch([departmentQuery, candidateQuery], (_value, _prior, onCleanup) => {
  const timer = setTimeout(() => { if (mode.value) void loadOptions() }, 250)
  onCleanup(() => clearTimeout(timer))
})
watch([name, user, destination, head, role, primary], () => {
  commandRun?.abort()
  pending.value = undefined
  conflicted.value = false
  preview.value = undefined
  key.value = crypto.randomUUID()
})
onBeforeUnmount(() => {
  for (const controller of [rootRun, detailRun, peopleRun, leadershipRun, optionsRun, searchRun, commandRun, openController]) controller?.abort()
})
void loadRoots()

function begin(action: Mode, person?: Person) {
  focused = document.activeElement instanceof HTMLElement ? document.activeElement : null
  mode.value = action
  pending.value = undefined
  conflicted.value = false
  preview.value = undefined
  actionFailure.value = ''
  name.value = ''
  head.value = action === 'move' ? selected.value?.head_user_id ?? null : null
  destination.value = action === 'move' || action === 'close' ? selected.value?.parent_id ?? null : null
  user.value = person?.id ?? null
  role.value = person?.member_role ?? 'member'
  primary.value = person?.is_primary ?? false
  departmentQuery.value = ''
  candidateQuery.value = ''
  team.value = { departmentIds: [], employeeIds: [] }
  teamDirty.value = false
  key.value = crypto.randomUUID()
  initialDraft.value = draft.value
  if (action !== 'team') void loadOptions()
}
function canLeave() {
  return !mode.value || (!busy.value && (!dirty.value || window.confirm('Закрыть форму без сохранения изменений?')))
}
onBeforeRouteLeave(canLeave)
function close() {
  if (!canLeave()) return
  mode.value = undefined
  void nextTick(() => focused?.focus())
}
function confirmTeam() {
  const choice = { departmentIds: [...team.value.departmentIds], employeeIds: [...team.value.employeeIds] }
  finalTeam.value = choice
  emit('confirmed', choice)
  mode.value = undefined
  void nextTick(() => focused?.focus())
}
function toggleChoice(kind: keyof Selection, id: string, checked: boolean) {
  const list = team.value[kind]
  team.value[kind] = checked ? [...new Set([...list, id])] : list.filter((value) => value !== id)
  emit('draftChanged', Boolean(team.value.departmentIds.length || team.value.employeeIds.length))
}

async function calculate() {
  const detail = selected.value
  const change = mode.value
  if (!detail?.id || !detail.version || (change !== 'move' && change !== 'close' && change !== 'reassign')) return
  busy.value = true
  actionFailure.value = ''
  const run = new AbortController()
  commandRun = run
  const common = { departmentId: detail.id, expectedVersion: detail.version }
  try {
    if (change === 'reassign') {
      if (!user.value || !destination.value) return
      preview.value = await call('org.departments.change_preview', {
        ...common, change, userId: user.value, targetDepartmentId: destination.value, memberRole: role.value, isPrimary: primary.value,
      }, { ...activeContext, idempotencyKey: crypto.randomUUID() }, run.signal)
    } else {
      preview.value = await call('org.departments.change_preview', {
        ...common, change, ...(change === 'close' || destination.value !== detail.parent_id ? { parentId: destination.value } : {}),
        ...(change === 'move' && headChanged.value ? { headId: head.value } : {}),
      }, { ...activeContext, idempotencyKey: crypto.randomUUID() }, run.signal)
    }
    pending.value = undefined
    conflicted.value = false
    key.value = crypto.randomUUID()
  } catch (error) {
    if (!run.signal.aborted) {
      actionFailure.value = message(error)
      if (requiresPreview(error)) await inspect(detail.id)
    }
  } finally {
    busy.value = false
  }
}
function makeCommand(): PendingCommand | undefined {
  const detail = selected.value
  const action = mode.value
  const context = Object.freeze({ ...activeContext, idempotencyKey: key.value })
  const scope = JSON.stringify(session.queryScope)
  if (action === 'new') {
    const body = Object.freeze({ name: name.value.trim(), parent_id: destination.value, ...(head.value ? { head_user_id: head.value } : {}) })
    return { scope, run: async (signal) => (await call('org.departments.store', body, context, signal)).id }
  }
  if (!detail?.id) return
  const id = detail.id
  if (action === 'secondary' && user.value) {
    const body = Object.freeze({ id, user_id: user.value, member_role: role.value, is_primary: false as const })
    return { scope, run: async (signal) => {
      await call('org.departments.members.add', body, context, signal)
      return id
    } }
  }
  if (!preview.value) return
  const { previewRef, expectedOrgEpoch } = preview.value
  if (action === 'reassign' && destination.value && user.value) {
    const body = Object.freeze({
      id, userId: user.value, targetDepartmentId: destination.value, memberRole: role.value,
      isPrimary: primary.value, previewRef, expectedOrgEpoch,
    })
    return { scope, run: async (signal) => (await call('org.departments.transfer_member', body, context, signal)).departmentId }
  }
  if (action !== 'move' && action !== 'close') return
  const body = Object.freeze({
    id, previewRef, expectedOrgEpoch,
    ...(action === 'close' || destination.value !== detail.parent_id ? { parent_id: destination.value } : {}),
    ...(action === 'move' && headChanged.value ? { head_user_id: head.value } : {}),
    ...(action === 'close' ? { status: 'closed' as const } : {}),
  })
  const precondition = Object.freeze({ ...context, ifMatch: detail.etag })
  return { scope, run: async (signal) => {
    const receipt = await call('org.departments.update', body, precondition, signal)
    return action === 'close' ? undefined : receipt.id
  } }
}
async function save() {
  if (!canSave.value || busy.value) return
  const command = pending.value ?? makeCommand()
  if (!command || command.scope !== JSON.stringify(session.queryScope)) return
  pending.value = command
  busy.value = true
  actionFailure.value = ''
  const run = new AbortController()
  commandRun = run
  let inspectId: string | undefined
  try {
    inspectId = await command.run(run.signal)
  } catch (error) {
    if (!run.signal.aborted) {
      if (requiresPreview(error)) {
        pending.value = undefined
        preview.value = undefined
        actionFailure.value = message(error)
        if (selected.value?.id) await inspect(selected.value.id)
      } else if (error instanceof ApiError && ['org.idempotency_key_conflict', 'org.department_member_already_assigned'].includes(error.errorCode)) {
        conflicted.value = true
        actionFailure.value = message(error)
      } else if (!(error instanceof ApiError) || error.status >= 500 || error.status === 409) {
        actionFailure.value = 'Не удалось подтвердить результат. Повторите ту же команду.'
      } else {
        actionFailure.value = message(error)
      }
    }
    return
  } finally {
    busy.value = false
  }
  pending.value = undefined
  if (mode.value === 'reassign') notice.value = 'Перевод выполнен.'
  mode.value = undefined
  branches.value.clear()
  expanded.value.clear()
  selected.value = undefined
  leadership.value = undefined
  await loadRoots()
  if (inspectId) await inspect(inspectId)
  await nextTick()
  if (focused?.isConnected) focused.focus()
  else document.querySelector<HTMLElement>('#company-tree-search input')?.focus()
}
const labels: Record<Mode, string> = {
  new: 'Новый отдел', move: 'Переместить отдел', close: 'Закрыть отдел', reassign: 'Перевести сотрудника',
  secondary: 'Добавить по совместительству', team: 'Подбор команды проекта',
}
</script>

<template>
  <section class="fx-work">
    <header class="bar">
      <h1>Структура компании</h1>
      <FxSearchInput id="company-tree-search" v-model="query" placeholder="Найти отдел или сотрудника" />
      <FxButton v-if="canCreate && !props.picking" type="primary" @click="begin('new')">Новый отдел</FxButton>
      <FxButton v-if="!props.picking" @click="begin('team')">Подобрать команду</FxButton>
    </header>
    <FxAlert v-if="failure" type="error" role="alert">{{ failure }}</FxAlert>
    <FxAlert v-if="notice" type="success" role="status">{{ notice }}</FxAlert>
    <div class="company-layout">
      <FxCard>
        <ul class="department-list" aria-label="Дерево отделов" :aria-busy="rootBusy">
          <li v-for="({ node, depth }, index) in visible" :key="node.id ?? index" :style="{ paddingInlineStart: depth * 20 + 'px' }">
            <FxButton
              v-if="node.id && node.hasChildren && !query.trim()"
              quaternary size="small"
              :aria-label="(expanded.has(node.id) ? 'Свернуть: ' : 'Раскрыть: ') + node.name"
              :aria-expanded="expanded.has(node.id)"
              :loading="expandBusy.has(node.id)"
              @click="toggle(node)"
            ><FxIcon :name="expanded.has(node.id) ? 'chevron-down' : 'chevron-right'" /></FxButton>
            <span v-else class="tree-indent" />
            <FxButton v-if="node.id && node.name" text :type="selected?.id === node.id ? 'primary' : 'default'" @click="inspect(node.id)">{{ node.name }}</FxButton>
            <span v-else>{{ node.name ?? 'Отдел недоступен' }}</span>
            <FxCheckbox
              v-if="node.id && node.name && (props.picking || mode === 'team')" :checked="team.departmentIds.includes(node.id)"
              :aria-label="'Выбрать отдел ' + node.name" @update:checked="toggleChoice('departmentIds', node.id, $event)"
            />
            <FxButton v-if="node.id && expanded.has(node.id) && branches.get(node.id)?.next" text @click="loadBranch(node, true)">Ещё в отделе</FxButton>
          </li>
        </ul>
        <p v-if="!rootBusy && !visible.length && !failure">Отделы не найдены.</p>
        <FxButton v-if="rootCursor" text :loading="rootBusy" @click="loadRoots(true)">Показать ещё отделы</FxButton>
        <div v-if="query.trim() && searchPeople.length" class="stack">
          <h2>Сотрудники</h2>
          <ul class="department-list">
            <li v-for="(person, index) in searchPeople" :key="person.id ?? index">
              <slot v-if="!props.picking && person.id && person.full_name" name="member" :person="person" :department="undefined">{{ person.full_name }}</slot>
              <template v-else>{{ person.full_name ?? 'Сотрудник недоступен' }}</template>
              <FxCheckbox v-if="props.picking && person.id && person.full_name" :checked="team.employeeIds.includes(person.id)" :aria-label="'Выбрать ' + person.full_name"
                @update:checked="toggleChoice('employeeIds', person.id, $event)" />
            </li>
          </ul>
        </div>
      </FxCard>
      <FxCard :aria-busy="opening">
        <p v-if="!selected && !rowFailure">{{ opening ? 'Загрузка…' : 'Выберите отдел.' }}</p>
        <div v-if="selected" class="stack">
          <h2>{{ selected.name ?? 'Отдел' }}</h2>
          <dl v-if="leadership" class="responsible">
            <div v-if="leadership.head !== undefined"><dt>Руководитель</dt><dd>{{ leadership.head?.full_name ?? '—' }}</dd></div>
            <div v-if="leadership.deputies"><dt>Заместители</dt><dd>{{ leadership.deputies.data.map((person) => person.full_name).filter(Boolean).join(', ') || '—' }}</dd></div>
          </dl>
          <FxButton v-if="selected.id && leadership?.deputies?.meta.next_cursor" text @click="loadLeadership(selected.id, true)">Показать ещё заместителей</FxButton>
          <div v-if="!props.picking" class="row wrap">
            <FxButton v-if="canEdit && canPlanDepartment" text @click="begin('move')">Переместить отдел</FxButton>
            <FxButton v-if="canEdit && selected.id" text @click="begin('secondary')">Добавить по совместительству</FxButton>
            <FxButton v-if="canClose && canPlanDepartment" text type="error" @click="begin('close')">Закрыть отдел</FxButton>
          </div>
          <template v-if="selected.id">
            <h3>Сотрудники отдела</h3>
            <FxSearchInput v-model="personQuery" placeholder="Поиск в отделе" />
            <ul class="department-list">
              <li v-for="(person, index) in people" :key="person.id ?? index" class="person">
                <span>
                  <slot v-if="!props.picking && person.id && person.full_name" name="member" :person="person" :department="selected">{{ person.full_name }}</slot>
                  <template v-else>{{ person.full_name ?? 'Сотрудник недоступен' }}</template>
                  <small v-if="person.is_primary">Основной отдел</small></span>
                <FxButton v-if="canEdit && selected.version && !props.picking && person.id && person.full_name && person.status === 'active' && person.member_role !== undefined && person.is_primary !== undefined" text :aria-label="'Перевести ' + person.full_name" @click="begin('reassign', person)">Перевести</FxButton>
                <FxCheckbox
                  v-if="props.picking && person.id && person.full_name" :checked="team.employeeIds.includes(person.id)"
                  :aria-label="'Выбрать ' + person.full_name" @update:checked="toggleChoice('employeeIds', person.id, $event)"
                />
              </li>
            </ul>
            <p v-if="!people.length && !opening">Сотрудники не найдены.</p>
            <FxButton v-if="peopleNext" text @click="loadPeople(selected.id, true)">Показать ещё сотрудников</FxButton>
          </template>
        </div>
        <FxAlert v-if="rowFailure" type="error" role="alert">{{ rowFailure }}</FxAlert>
      </FxCard>
    </div>
    <FxButton v-if="props.picking" type="primary" :disabled="!team.departmentIds.length && !team.employeeIds.length" @click="confirmTeam">Подтвердить выбор</FxButton>
    <p v-if="finalTeam && !props.picking" role="status">
      Выбрано отделов: {{ finalTeam.departmentIds.length }}. Выбрано сотрудников: {{ finalTeam.employeeIds.length }}.
    </p>

    <FxSheet :show="Boolean(mode)" :title="mode ? labels[mode] : ''" :width="mode === 'team' ? 960 : 500" :busy="busy" @close="close">
      <template v-if="mode === 'team'">
        <CompanyTree picking @draft-changed="(change) => { teamDirty = change }" @confirmed="(selection) => { team = selection; confirmTeam() }" />
        <FxButton disabled>Сохранить команду</FxButton>
      </template>
      <template v-else>
        <label v-if="mode === 'new'">Название отдела
          <FxTextField v-model:value="name" autofocus :input-props="{ 'aria-label': 'Название отдела' }" :maxlength="200" :disabled="busy" />
        </label>
        <template v-if="mode !== 'secondary'">
          <label>Найти целевой отдел
            <FxTextField v-model:value="departmentQuery" :input-props="{ 'aria-label': 'Найти целевой отдел' }" />
          </label>
          <FxSelect v-model:value="destination" :options="availableDepartments" aria-label="Целевой отдел" clearable
            :virtual-scroll="false" :menu-props="{ role: 'listbox' }" :node-props="(option) => optionProps(option, destination)"
            :placeholder="mode === 'reassign' ? 'Целевой отдел' : 'Верхний уровень'" :disabled="busy" />
        </template>
        <template v-if="mode === 'new' || mode === 'secondary' || (mode === 'move' && selected?.head_user_id !== undefined)">
          <label>Найти сотрудника
            <FxTextField v-model:value="candidateQuery" :input-props="{ 'aria-label': 'Найти сотрудника' }" />
          </label>
          <FxSelect v-if="mode === 'secondary'" v-model:value="user" :options="availablePeople" aria-label="Сотрудник" placeholder="Сотрудник" :virtual-scroll="false"
            :menu-props="{ role: 'listbox' }" :node-props="(option) => optionProps(option, user)" :disabled="busy" />
          <FxSelect v-else v-model:value="head" :options="availablePeople" aria-label="Руководитель" placeholder="Руководитель" clearable :virtual-scroll="false"
            :menu-props="{ role: 'listbox' }" :node-props="(option) => optionProps(option, head)" :disabled="busy" />
        </template>
        <FxSelect v-if="mode === 'reassign' || mode === 'secondary'" v-model:value="role" aria-label="Членство в отделе" :virtual-scroll="false" :disabled="busy"
          :options="[{ label: 'Участник', value: 'member' }, { label: 'Руководитель', value: 'head' }, { label: 'Заместитель', value: 'deputy' }]" />
        <FxCheckbox v-if="mode === 'reassign'" v-model:checked="primary" :disabled="busy">Основной отдел</FxCheckbox>
        <div v-if="preview" class="stack" aria-live="polite">
          <h3>Последствия изменения</h3>
          <dl class="responsible">
            <div v-if="preview.impact.departmentCount !== undefined"><dt>Отделы</dt><dd>{{ preview.impact.departmentCount }}</dd></div>
            <div v-if="preview.impact.memberCount !== undefined"><dt>Сотрудники</dt><dd>{{ preview.impact.memberCount }}</dd></div>
            <div v-if="preview.impact.affectedProjectCount !== undefined"><dt>Затронутые проекты</dt><dd>{{ preview.impact.affectedProjectCount }}</dd></div>
            <div v-if="preview.impact.unassignedTaskCount !== undefined"><dt>Задачи без ответственного</dt><dd>{{ preview.impact.unassignedTaskCount }}</dd></div>
          </dl>
          <h4 v-if="preview.impact.lostPermissions !== undefined">Унаследованные права, которые будут потеряны</h4>
          <p v-if="preview.impact.lostPermissions?.length === 0">Потери прав отсутствуют.</p>
          <p v-if="preview.impact.lostPermissions?.includes('projects.project.view')">Чтение проектов</p>
          <ul v-if="preview.impact.affectedProjectIds?.length">
            <li v-for="projectId in preview.impact.affectedProjectIds" :key="projectId">{{ projectId }}</li>
          </ul>
        </div>
        <FxAlert v-if="actionFailure" type="error" role="alert">{{ actionFailure }}</FxAlert>
        <div class="row wrap">
          <FxButton :disabled="busy" @click="close">Отмена</FxButton>
          <FxButton v-if="needPreview && !preview" :disabled="!canPreview" :loading="busy" type="primary" @click="calculate">Предпросмотр последствий</FxButton>
          <FxButton v-else :disabled="!canSave" :loading="busy" type="primary" @click="save">
            {{ needPreview ? 'Подтвердить изменение' : mode === 'secondary' ? 'Добавить по совместительству' : 'Создать отдел' }}
          </FxButton>
        </div>
      </template>
    </FxSheet>
  </section>
</template>

<style scoped>
.company-layout { display: grid; grid-template-columns: minmax(0, 1fr) minmax(280px, 320px); gap: 16px; }
.department-list { list-style: none; padding: 0; margin: 0; }
.department-list li { display: flex; align-items: center; gap: 6px; min-height: 34px; }
.tree-indent { width: 20px; flex: 0 0 20px; }
.person { justify-content: space-between; }
.person small { display: block; opacity: .76; }
.responsible { display: grid; gap: 8px; margin: 0; }
.responsible div { display: flex; gap: 8px; justify-content: space-between; }
.responsible dd { margin: 0; text-align: end; }
.wrap { flex-wrap: wrap; }
@media (max-width: 760px) {
  .company-layout { grid-template-columns: 1fr; }
}
</style>
