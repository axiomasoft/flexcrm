<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import { FxTag } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'
import {
  ALLOWED_SEGMENT_FIELDS,
  MARKETING_CHANNEL_LABELS,
  MAX_RULE_CONDITIONS,
  MAX_RULE_DEPTH,
  MAX_STATIC_CONTACTS,
  SEGMENT_FIELD_LABELS,
  SEGMENT_OPERATORS,
  SEGMENT_OPERATOR_LABELS,
  buildChannelLabel,
  buildExclusionReasonLabel,
  isSegmentRuleGroup,
  isValidPurpose,
  isValidUuid,
  parseStaticContactIds,
  validateSegmentRuleTree,
  type AllowedSegmentField,
  type EvaluationSummary,
  type MarketingChannel,
  type SegmentCondition,
  type SegmentEvaluationResult,
  type SegmentLogic,
  type SegmentMode,
  type SegmentOperator,
  type SegmentOverlapComparison,
  type SegmentRecord,
  type SegmentRuleGroup,
} from './marketingRequest'

export type { EvaluationSummary, SegmentCondition, SegmentRuleGroup }

export interface SegmentSavePayload {
  segmentId?: string
  expectedVersion?: number
  name: string
  mode: SegmentMode
  rule: SegmentRuleGroup | null
  staticContactIds: string[]
}

export interface SegmentEvaluatePayload {
  segmentId?: string
  version?: number
  name: string
  mode: SegmentMode
  rule: SegmentRuleGroup | null
  staticContactIds: string[]
  channel: MarketingChannel
  purpose: string
  listId: string
}

export interface ConsentInspectPayload {
  recipientId: string
  listId: string
  channel: MarketingChannel
  purpose: string
}

const ALLOWED_FIELDS = ALLOWED_SEGMENT_FIELDS

const props = withDefaults(
  defineProps<{
    segments?: SegmentRecord[]
    activeSegment?: SegmentRecord | null
    evaluation?: SegmentEvaluationResult | null
    evaluationState?: 'idle' | 'loading' | 'ready' | 'error'
    comparison?: SegmentOverlapComparison | null
    apiConnected?: boolean
    forbidden?: boolean
    busy?: boolean
    errorMessage?: string
    initialListId?: string
  }>(),
  {
    segments: () => [],
    activeSegment: null,
    evaluation: null,
    evaluationState: 'idle',
    comparison: null,
    apiConnected: true,
    forbidden: false,
    busy: false,
    errorMessage: '',
    initialListId: '',
  },
)

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'save', payload: SegmentSavePayload): void
  (e: 'evaluate', payload: SegmentEvaluatePayload): void
  (e: 'selectSegment', segmentId: string): void
  (e: 'inspectConsent', payload: ConsentInspectPayload): void
  (e: 'retry'): void
}>()

const session = useSessionStore()
const scopeKey = computed(() => JSON.stringify(session.queryScope))

const name = ref('')
const mode = ref<SegmentMode>('rules')
const rule = ref<SegmentRuleGroup>({
  logic: 'AND',
  conditions: [{ field: 'contact.has_email', op: 'eq', value: true }],
})
const staticIdsRaw = ref('')
const channel = ref<MarketingChannel>('email')
const purpose = ref('marketing_newsletter')
const listId = ref(props.initialListId)

const localError = ref('')
const lastEvaluatedSignature = ref<string | null>(null)
const breakdownTab = ref<'excluded' | 'duplicates' | 'eligible'>('excluded')
const mobileStep = ref<'params' | 'rules' | 'summary'>('params')
const summarySheetOpen = ref(false)
const suppressDirtyWatch = ref(false)

function cloneRuleTree(node: SegmentRuleGroup): SegmentRuleGroup {
  return {
    logic: node.logic,
    conditions: node.conditions.map((child) => {
      if (isSegmentRuleGroup(child)) {
        return cloneRuleTree(child)
      }
      return {
        field: child.field,
        op: child.op,
        value: Array.isArray(child.value) ? [...child.value] : child.value,
      }
    }),
  }
}

function buildSnapshotSignature(): string {
  return JSON.stringify({
    name: name.value.trim(),
    mode: mode.value,
    rule: mode.value === 'rules' ? rule.value : null,
    staticIds: mode.value === 'static' ? parsedStatic.value.validIds : [],
    channel: channel.value,
    purpose: purpose.value.trim(),
    listId: listId.value.trim().toLowerCase(),
  })
}

const parsedStatic = computed(() => parseStaticContactIds(staticIdsRaw.value))

const ruleValidation = computed(() => {
  if (mode.value !== 'rules') {
    return { valid: true, conditionCount: 0, forbiddenFields: [] as string[], error: null }
  }
  return validateSegmentRuleTree(rule.value)
})

const validationError = computed(() => {
  if (mode.value === 'rules' && !ruleValidation.value.valid) {
    return ruleValidation.value.error ?? 'Проверьте корректность правил сегмента.'
  }
  if (mode.value === 'static') {
    if (parsedStatic.value.invalidTokens.length > 0) {
      return `Некорректные UUID контактов: ${parsedStatic.value.invalidTokens.slice(0, 3).join(', ')}`
    }
    if (parsedStatic.value.exceedsLimit) {
      return `Статический список не может превышать ${MAX_STATIC_CONTACTS} контактов.`
    }
  }
  if (!isValidPurpose(purpose.value)) {
    return 'Цель должна соответствовать формату: строчная латиница, цифры, _, ., - (2–64 символа).'
  }
  if (listId.value.trim() && !isValidUuid(listId.value)) {
    return 'Идентификатор списка (listId) должен быть корректным UUID.'
  }
  return ''
})

const summary = computed<EvaluationSummary | null>(() => {
  if (props.forbidden || !props.apiConnected) return null
  return props.evaluation?.summary ?? null
})

const previewDigest = computed<string | null>(() => {
  if (props.forbidden || !props.apiConnected) return null
  return props.evaluation?.previewDigest ?? null
})

const isDirty = computed(() => {
  if (!summary.value || !lastEvaluatedSignature.value) return false
  return buildSnapshotSignature() !== lastEvaluatedSignature.value
})

const displayState = computed<'forbidden' | 'disconnected' | 'loading' | 'error' | 'ready' | 'idle'>(() => {
  if (props.forbidden) return 'forbidden'
  if (!props.apiConnected) return 'disconnected'
  if (props.evaluationState === 'loading' || props.busy) return 'loading'
  if (props.evaluationState === 'error' || props.errorMessage) return 'error'
  if (summary.value !== null) return 'ready'
  return 'idle'
})

const canSave = computed(() => {
  if (props.forbidden || !props.apiConnected || props.busy) return false
  if (!name.value.trim()) return false
  if (mode.value === 'rules' && !ruleValidation.value.valid) return false
  if (mode.value === 'static') {
    if (parsedStatic.value.invalidTokens.length > 0 || parsedStatic.value.exceedsLimit) return false
  }
  return true
})

const canEvaluate = computed(() => {
  if (props.forbidden || !props.apiConnected || props.busy) return false
  if (validationError.value) return false
  if (mode.value === 'rules' && !ruleValidation.value.valid) return false
  if (listId.value.trim() && !isValidUuid(listId.value)) return false
  return true
})

const totalConditionsCount = computed(() => ruleValidation.value.conditionCount)

const channelOptions = computed(() =>
  (Object.keys(MARKETING_CHANNEL_LABELS) as MarketingChannel[]).map((value) => ({
    value,
    label: MARKETING_CHANNEL_LABELS[value],
  })),
)

const activeBreakdownCount = computed(() => {
  if (!props.evaluation) return 0
  if (breakdownTab.value === 'excluded') return props.evaluation.excluded.length
  if (breakdownTab.value === 'duplicates') return props.evaluation.duplicates.length
  return props.evaluation.eligible.length
})

const segmentFieldLabel = (field: string): string => {
  if (field in SEGMENT_FIELD_LABELS) {
    return `${SEGMENT_FIELD_LABELS[field as AllowedSegmentField]} (${field})`
  }
  return `Запрещённое поле (${field})`
}

function isConditionDisallowed(cond: SegmentCondition): boolean {
  return !(ALLOWED_FIELDS as readonly string[]).includes(cond.field)
}

function addCondition(group: SegmentRuleGroup = rule.value): void {
  if (props.forbidden || totalConditionsCount.value >= MAX_RULE_CONDITIONS) return
  group.conditions.push({ field: 'contact.has_email', op: 'eq', value: true })
}

function addGroup(parent: SegmentRuleGroup = rule.value, depth = 1): void {
  if (props.forbidden || depth >= MAX_RULE_DEPTH || totalConditionsCount.value >= MAX_RULE_CONDITIONS) return
  parent.conditions.push({
    logic: parent.logic === 'AND' ? 'OR' : 'AND',
    conditions: [{ field: 'contact.has_email', op: 'eq', value: true }],
  })
}

function removeChild(parent: SegmentRuleGroup, index: number): void {
  if (props.forbidden) return
  if (parent === rule.value && parent.conditions.length <= 1) return
  parent.conditions.splice(index, 1)
}

function setGroupLogic(group: SegmentRuleGroup, logic: SegmentLogic): void {
  if (props.forbidden) return
  group.logic = logic
}

function updateConditionValue(cond: SegmentCondition, raw: string): void {
  if (cond.op === 'in') {
    cond.value = raw
      .split(',')
      .map((s) => s.trim())
      .filter((s) => s.length > 0)
    return
  }
  if (raw === 'true') {
    cond.value = true
    return
  }
  if (raw === 'false') {
    cond.value = false
    return
  }
  cond.value = raw
}

function formatConditionValue(value: SegmentCondition['value']): string {
  if (Array.isArray(value)) return value.join(', ')
  return String(value)
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    if (summarySheetOpen.value) {
      summarySheetOpen.value = false
      return
    }
    emit('close')
  }
}

function buildSavePayload(): SegmentSavePayload {
  return {
    segmentId: props.activeSegment?.id,
    expectedVersion: props.activeSegment?.version,
    name: name.value.trim(),
    mode: mode.value,
    rule: mode.value === 'rules' ? cloneRuleTree(rule.value) : null,
    staticContactIds: mode.value === 'static' ? parsedStatic.value.validIds : [],
  }
}

function triggerSave(): void {
  localError.value = ''
  if (props.forbidden || !props.apiConnected) return
  if (!name.value.trim()) {
    localError.value = 'Укажите название сегмента.'
    return
  }
  if (mode.value === 'rules' && !ruleValidation.value.valid) {
    localError.value = ruleValidation.value.error ?? 'Исправьте ошибки в правилах сегмента.'
    return
  }
  if (mode.value === 'static' && (parsedStatic.value.invalidTokens.length > 0 || parsedStatic.value.exceedsLimit)) {
    localError.value = validationError.value
    return
  }
  emit('save', buildSavePayload())
}

function triggerEvaluate(): void {
  localError.value = ''
  if (props.forbidden) return
  if (!props.apiConnected) {
    localError.value = 'API маркетинга не подключён. Расчёт охвата недоступен.'
    return
  }
  if (validationError.value) {
    localError.value = validationError.value
    return
  }
  if (mode.value === 'rules' && !ruleValidation.value.valid) {
    localError.value = ruleValidation.value.error ?? 'Исправьте ошибки в правилах сегмента.'
    return
  }
  lastEvaluatedSignature.value = buildSnapshotSignature()
  emit('evaluate', {
    segmentId: props.activeSegment?.id,
    version: props.activeSegment?.version,
    name: name.value.trim(),
    mode: mode.value,
    rule: mode.value === 'rules' ? cloneRuleTree(rule.value) : null,
    staticContactIds: mode.value === 'static' ? parsedStatic.value.validIds : [],
    channel: channel.value,
    purpose: purpose.value.trim(),
    listId: listId.value.trim().toLowerCase(),
  })
}

function onSelectSegment(event: Event): void {
  const target = event.target as HTMLSelectElement | null
  if (!target?.value) return
  emit('selectSegment', target.value)
}

function onInspectConsent(recipientId: string): void {
  if (props.forbidden) return
  emit('inspectConsent', {
    recipientId,
    listId: props.evaluation?.listId || listId.value.trim().toLowerCase(),
    channel: props.evaluation?.channel || channel.value,
    purpose: props.evaluation?.purpose || purpose.value.trim(),
  })
}

function resetLocalState(): void {
  localError.value = ''
  lastEvaluatedSignature.value = null
  summarySheetOpen.value = false
  breakdownTab.value = 'excluded'
  mobileStep.value = 'params'
  suppressDirtyWatch.value = true
  name.value = ''
  mode.value = 'rules'
  rule.value = {
    logic: 'AND',
    conditions: [{ field: 'contact.has_email', op: 'eq', value: true }],
  }
  staticIdsRaw.value = ''
  channel.value = 'email'
  purpose.value = 'marketing_newsletter'
  listId.value = props.initialListId
  suppressDirtyWatch.value = false
}

watch(
  () => props.activeSegment,
  (seg) => {
    if (!seg) return
    suppressDirtyWatch.value = true
    name.value = seg.name
    mode.value = seg.mode
    if (seg.rule) {
      rule.value = cloneRuleTree(seg.rule)
    }
    localError.value = ''
    lastEvaluatedSignature.value = null
    suppressDirtyWatch.value = false
  },
  { immediate: true },
)

watch(
  () => props.evaluation,
  (ev) => {
    if (ev) {
      lastEvaluatedSignature.value = buildSnapshotSignature()
      if (ev.excluded.length > 0) breakdownTab.value = 'excluded'
      else if (ev.duplicates.length > 0) breakdownTab.value = 'duplicates'
      else breakdownTab.value = 'eligible'
    } else if (!suppressDirtyWatch.value) {
      lastEvaluatedSignature.value = null
    }
  },
)

watch(
  () => props.initialListId,
  (val) => {
    if (val && !listId.value) listId.value = val
  },
)

watch(scopeKey, () => {
  resetLocalState()
})

watch(
  () => props.forbidden,
  (isForbidden) => {
    if (isForbidden) {
      lastEvaluatedSignature.value = null
      summarySheetOpen.value = false
    }
  },
)
</script>

<template>
  <section
    class="segment-builder"
    tabindex="-1"
    aria-label="Конструктор сегментов"
    :data-state="displayState"
    :data-dirty="isDirty ? 'true' : undefined"
    @keydown="onKeydown"
  >
    <header class="segment-builder__header">
      <div class="segment-builder__title-block">
        <h2>Сегменты аудитории</h2>
        <p class="segment-builder__subtitle">
          Соберите условия и проверьте, кого включат или исключат по каналу и согласию.
        </p>
      </div>
      <div class="segment-builder__badges">
        <FxTag v-if="!apiConnected" type="warning" size="small" :bordered="false">
          API не подключён
        </FxTag>
        <FxTag v-else-if="forbidden" type="error" size="small" :bordered="false">
          Доступ запрещён (403)
        </FxTag>
        <FxTag v-else-if="isDirty" type="warning" size="small" :bordered="false">
          Условия изменены — требуется пересчёт
        </FxTag>
        <FxTag v-else-if="summary !== null" type="info" size="small" :bordered="false">
          Предпросмотр готов · отправка отключена
        </FxTag>
        <FxTag v-else size="small" :bordered="false">
          Расчёт не выполнялся
        </FxTag>
      </div>
    </header>

    <FxAlert
      v-if="forbidden"
      type="error"
      title="Недостаточно прав для работы с сегментами"
      class="segment-builder__banner"
    >
      Сервер отклонил запрос с кодом 403. Данные скрыты до получения прав или смены роли.
    </FxAlert>

    <FxAlert
      v-else-if="!apiConnected"
      type="warning"
      title="Сервис сегментации не подключён"
      class="segment-builder__banner"
    >
      Реальный охват, сохранение сегментов и разрешение на отправку не рассчитываются. Вымышленные числа не показываются.
    </FxAlert>

    <FxAlert
      v-else
      type="info"
      class="segment-builder__banner"
    >
      Предпросмотр только проверяет состав и согласия. Реальная отправка рассылки отключена.
    </FxAlert>

    <nav class="segment-builder__mobile-steps" aria-label="Шаги настройки сегмента">
      <button
        type="button"
        class="segment-builder__step-btn"
        :class="{ 'is-active': mobileStep === 'params' }"
        @click="mobileStep = 'params'"
      >
        1. Параметры
      </button>
      <button
        type="button"
        class="segment-builder__step-btn"
        :class="{ 'is-active': mobileStep === 'rules' }"
        @click="mobileStep = 'rules'"
      >
        2. Условия
      </button>
      <button
        type="button"
        class="segment-builder__step-btn"
        :class="{ 'is-active': mobileStep === 'summary' }"
        @click="mobileStep = 'summary'"
      >
        3. Итог
        <span v-if="isDirty" class="segment-builder__step-dot" aria-label="Требуется пересчёт" />
      </button>
    </nav>

    <div class="segment-builder__layout">
      <!-- Left column: params, rules & groups -->
      <div class="segment-builder__editor">
        <fieldset
          class="segment-builder__fieldset segment-builder__panel"
          :class="{ 'is-mobile-hidden': mobileStep !== 'params' }"
          :disabled="forbidden"
        >
          <legend class="segment-builder__legend">Параметры сегмента</legend>

          <div v-if="segments.length > 0 && !forbidden && apiConnected" class="segment-builder__field">
            <label for="segment-select">Сохранённый сегмент</label>
            <select
              id="segment-select"
              :value="activeSegment?.id ?? ''"
              @change="onSelectSegment"
            >
              <option value="">Новый сегмент</option>
              <option v-for="seg in segments" :key="seg.id" :value="seg.id">
                {{ seg.name }} (версия {{ seg.version }})
              </option>
            </select>
          </div>

          <div class="segment-builder__mode" role="radiogroup" aria-label="Режим формирования сегмента">
            <label class="segment-builder__radio">
              <input v-model="mode" type="radio" value="rules" />
              Динамические правила
            </label>
            <label class="segment-builder__radio">
              <input v-model="mode" type="radio" value="static" />
              Статический список
            </label>
          </div>

          <div class="segment-builder__fields">
            <label class="segment-builder__field">
              <span>Название сегмента</span>
              <input
                v-model="name"
                type="text"
                maxlength="200"
                placeholder="Например, активные подписчики email"
              />
            </label>

            <label class="segment-builder__field">
              <span>Канал</span>
              <select v-model="channel">
                <option v-for="opt in channelOptions" :key="opt.value" :value="opt.value">
                  {{ opt.label }}
                </option>
              </select>
            </label>

            <label class="segment-builder__field">
              <span>Цель обработки / рассылки</span>
              <input
                v-model="purpose"
                type="text"
                maxlength="64"
                placeholder="marketing_newsletter"
              />
            </label>

            <label class="segment-builder__field">
              <span>ID списка рассылки (listId)</span>
              <input
                v-model="listId"
                type="text"
                maxlength="64"
                placeholder="UUID списка согласий"
              />
            </label>
          </div>
        </fieldset>

        <fieldset
          class="segment-builder__fieldset segment-builder__panel"
          :class="{ 'is-mobile-hidden': mobileStep !== 'rules' }"
          :disabled="forbidden"
        >
          <legend class="segment-builder__legend">
            {{ mode === 'rules' ? 'Условия и группы отбора' : 'Статический список контактов' }}
          </legend>

          <div v-if="mode === 'rules'" class="segment-builder__rules">
            <div class="segment-builder__group-header">
              <label class="segment-builder__logic">
                <span>Логика корневой группы</span>
                <select
                  :value="rule.logic"
                  aria-label="Логика группы правил"
                  @change="setGroupLogic(rule, ($event.target as HTMLSelectElement).value as SegmentLogic)"
                >
                  <option value="AND">И (все условия)</option>
                  <option value="OR">ИЛИ (любое условие)</option>
                </select>
              </label>
              <span class="segment-builder__counter">
                Условий: {{ totalConditionsCount }} / {{ MAX_RULE_CONDITIONS }}
              </span>
            </div>

            <div class="segment-builder__conditions">
              <template v-for="(child, idx) in rule.conditions" :key="idx">
                <!-- Nested rule group -->
                <div
                  v-if="isSegmentRuleGroup(child)"
                  class="segment-builder__subgroup"
                  data-testid="segment-subgroup"
                >
                  <div class="segment-builder__subgroup-head">
                    <select
                      :value="child.logic"
                      aria-label="Логика вложенной группы"
                      @change="setGroupLogic(child, ($event.target as HTMLSelectElement).value as SegmentLogic)"
                    >
                      <option value="AND">И (все)</option>
                      <option value="OR">ИЛИ (любое)</option>
                    </select>
                    <FxButton
                      size="tiny"
                      secondary
                      :disabled="totalConditionsCount >= MAX_RULE_CONDITIONS"
                      @click="addCondition(child)"
                    >
                      + Условие
                    </FxButton>
                    <FxButton
                      size="tiny"
                      quaternary
                      type="error"
                      @click="removeChild(rule, idx)"
                    >
                      Удалить группу
                    </FxButton>
                  </div>

                  <div
                    v-for="(subCond, subIdx) in child.conditions"
                    :key="`${idx}-${subIdx}`"
                    class="segment-builder__condition"
                  >
                    <template v-if="!isSegmentRuleGroup(subCond)">
                      <select
                        v-model="subCond.field"
                        aria-label="Поле фильтра"
                        :class="{ 'is-invalid': isConditionDisallowed(subCond) }"
                      >
                        <option
                          v-if="isConditionDisallowed(subCond)"
                          :value="subCond.field"
                        >
                          {{ segmentFieldLabel(subCond.field) }}
                        </option>
                        <option v-for="f in ALLOWED_FIELDS" :key="f" :value="f">
                          {{ segmentFieldLabel(f) }}
                        </option>
                      </select>
                      <select v-model="subCond.op" aria-label="Оператор">
                        <option v-for="op in SEGMENT_OPERATORS" :key="op" :value="op">
                          {{ SEGMENT_OPERATOR_LABELS[op] }}
                        </option>
                      </select>
                      <input
                        v-if="subCond.op !== 'exists'"
                        :value="formatConditionValue(subCond.value)"
                        type="text"
                        aria-label="Значение"
                        placeholder="Значение"
                        @input="updateConditionValue(subCond, ($event.target as HTMLInputElement).value)"
                      />
                      <FxButton
                        size="tiny"
                        quaternary
                        :disabled="child.conditions.length <= 1"
                        @click="removeChild(child, subIdx)"
                      >
                        Удалить
                      </FxButton>
                    </template>
                  </div>
                </div>

                <!-- Flat condition -->
                <div
                  v-else
                  class="segment-builder__condition"
                  :class="{ 'is-invalid': isConditionDisallowed(child) }"
                >
                  <select v-model="child.field" aria-label="Поле фильтра">
                    <option v-if="isConditionDisallowed(child)" :value="child.field">
                      {{ segmentFieldLabel(child.field) }}
                    </option>
                    <option v-for="f in ALLOWED_FIELDS" :key="f" :value="f">
                      {{ segmentFieldLabel(f) }}
                    </option>
                  </select>
                  <select v-model="child.op" aria-label="Оператор">
                    <option v-for="op in SEGMENT_OPERATORS" :key="op" :value="op">
                      {{ SEGMENT_OPERATOR_LABELS[op] }}
                    </option>
                  </select>
                  <input
                    v-if="child.op !== 'exists'"
                    :value="formatConditionValue(child.value)"
                    type="text"
                    aria-label="Значение"
                    placeholder="Значение"
                    @input="updateConditionValue(child, ($event.target as HTMLInputElement).value)"
                  />
                  <FxButton
                    size="tiny"
                    quaternary
                    :disabled="rule.conditions.length <= 1"
                    @click="removeChild(rule, idx)"
                  >
                    Удалить
                  </FxButton>
                </div>
              </template>
            </div>

            <div class="segment-builder__rule-actions">
              <FxButton
                size="small"
                secondary
                :disabled="totalConditionsCount >= MAX_RULE_CONDITIONS"
                @click="addCondition(rule)"
              >
                Добавить условие
              </FxButton>
              <FxButton
                size="small"
                secondary
                :disabled="totalConditionsCount >= MAX_RULE_CONDITIONS"
                @click="addGroup(rule, 1)"
              >
                Добавить группу И/ИЛИ
              </FxButton>
            </div>
          </div>

          <div v-else class="segment-builder__static">
            <label class="segment-builder__field">
              <span>UUID контактов (по одному в строке или через запятую, до {{ MAX_STATIC_CONTACTS }})</span>
              <textarea
                v-model="staticIdsRaw"
                rows="6"
                placeholder="0193f1a0-0000-7000-8000-000000000001"
              />
            </label>
            <p class="segment-builder__hint">
              Уникальных UUID: {{ parsedStatic.validIds.length }} ·
              Дублей удалено при разборе: {{ parsedStatic.duplicateCount }}
              <template v-if="parsedStatic.invalidTokens.length > 0">
                · Ошибочных значений: {{ parsedStatic.invalidTokens.length }}
              </template>
            </p>
          </div>

          <FxAlert
            v-if="ruleValidation.forbiddenFields.length > 0"
            type="error"
            class="segment-builder__inline-alert"
          >
            Недопустимые поля фильтрации: {{ ruleValidation.forbiddenFields.join(', ') }}. Сохранение и расчёт заблокированы.
          </FxAlert>

          <FxAlert
            v-else-if="localError || validationError"
            type="warning"
            class="segment-builder__inline-alert"
          >
            {{ localError || validationError }}
          </FxAlert>
        </fieldset>

        <footer class="segment-builder__actions">
          <FxButton
            v-if="segments.length > 0 || activeSegment"
            secondary
            :disabled="!canSave"
            @click="triggerSave"
          >
            {{ activeSegment ? 'Сохранить новую версию' : 'Сохранить сегмент' }}
          </FxButton>
          <FxButton
            type="primary"
            :loading="evaluationState === 'loading' || busy"
            :disabled="!canEvaluate"
            @click="triggerEvaluate"
          >
            Рассчитать состав (без отправки)
          </FxButton>
          <FxButton
            class="segment-builder__mobile-sheet-trigger"
            secondary
            @click="summarySheetOpen = true"
          >
            Итог и причины
          </FxButton>
        </footer>
      </div>

      <!-- Right column: calculation result & exclusions -->
      <aside
        class="segment-builder__summary-panel segment-builder__panel"
        :class="{ 'is-mobile-hidden': mobileStep !== 'summary' }"
        aria-label="Итоги расчёта сегмента"
      >
        <div class="segment-builder__summary-head">
          <h3>Итог расчёта</h3>
          <span v-if="isDirty" class="segment-builder__dirty-pill" role="status">
            Условия изменены — требуется пересчёт
          </span>
        </div>

        <FxEmptyState
          v-if="displayState === 'forbidden'"
          variant="forbidden"
          title="Расчёт недоступен"
          description="Текущая роль не имеет прав на просмотр или расчёт сегментов (403)."
        />

        <FxEmptyState
          v-else-if="displayState === 'disconnected'"
          icon="plug"
          title="Нет подключённого API"
          description="Подключите сервис маркетинга, чтобы рассчитать реальных кандидатов, исключения и дубли. Вымышленный охват не отображается."
        />

        <FxEmptyState
          v-else-if="displayState === 'idle'"
          icon="search"
          title="Расчёт ещё не выполнялся"
          description="Задайте условия и нажмите «Рассчитать состав (без отправки)». Отсутствие расчёта не равно нулевому охвату."
        />

        <div v-else-if="displayState === 'loading'" class="segment-builder__loading" role="status">
          Выполняется проверка кандидатов, дублей и согласий…
        </div>

        <FxAlert
          v-else-if="displayState === 'error'"
          type="error"
          retry-label="Повторить"
          @retry="emit('retry')"
        >
          {{ errorMessage || 'Не удалось выполнить расчёт сегмента.' }}
        </FxAlert>

        <template v-else-if="summary">
          <div class="segment-builder__summary" role="status">
            <div class="segment-builder__kpi">
              <span class="segment-builder__kpi-label">Кандидаты</span>
              <strong class="segment-builder__kpi-value">{{ summary.totalCandidates }}</strong>
            </div>
            <div class="segment-builder__kpi segment-builder__kpi--ok">
              <span class="segment-builder__kpi-label">Доступно</span>
              <strong class="segment-builder__kpi-value">{{ summary.eligibleCount }}</strong>
            </div>
            <div class="segment-builder__kpi segment-builder__kpi--warn">
              <span class="segment-builder__kpi-label">Дубли</span>
              <strong class="segment-builder__kpi-value">{{ summary.duplicateCount }}</strong>
            </div>
            <div class="segment-builder__kpi segment-builder__kpi--muted">
              <span class="segment-builder__kpi-label">Исключено</span>
              <strong class="segment-builder__kpi-value">{{ summary.excludedCount }}</strong>
            </div>
          </div>

          <p v-if="previewDigest" class="segment-builder__digest">
            Хэш предпросмотра: <code>{{ previewDigest }}</code>
          </p>

          <p class="segment-builder__meta-line">
            Канал: <strong>{{ buildChannelLabel(evaluation?.channel ?? channel) }}</strong> ·
            Цель: <strong>{{ evaluation?.purpose ?? purpose }}</strong>
            <template v-if="evaluation">
              · Версия: <strong>{{ evaluation.version }}</strong>
            </template>
          </p>

          <div v-if="comparison" class="segment-builder__comparison" data-testid="segment-comparison">
            <h4>Сравнение пересекающихся сегментов</h4>
            <p>
              Уникальных получателей: <strong>{{ comparison.uniqueTotal }}</strong> ·
              Пересечение: <strong>{{ comparison.intersectionCount }}</strong> ·
              Только A: <strong>{{ comparison.onlyACount }}</strong> ·
              Только B: <strong>{{ comparison.onlyBCount }}</strong> ·
              Доступно без дублей: <strong>{{ comparison.eligibleCount }}</strong> ·
              Исключено/отозвано: <strong>{{ comparison.excludedRevokedOrMissingCount }}</strong>
            </p>
          </div>

          <div class="segment-builder__breakdown-tabs" role="tablist" aria-label="Детализация состава">
            <button
              type="button"
              role="tab"
              :aria-selected="breakdownTab === 'excluded'"
              :class="{ 'is-active': breakdownTab === 'excluded' }"
              @click="breakdownTab = 'excluded'"
            >
              Исключённые ({{ evaluation?.excluded.length ?? 0 }})
            </button>
            <button
              type="button"
              role="tab"
              :aria-selected="breakdownTab === 'duplicates'"
              :class="{ 'is-active': breakdownTab === 'duplicates' }"
              @click="breakdownTab = 'duplicates'"
            >
              Дубли ({{ evaluation?.duplicates.length ?? 0 }})
            </button>
            <button
              type="button"
              role="tab"
              :aria-selected="breakdownTab === 'eligible'"
              :class="{ 'is-active': breakdownTab === 'eligible' }"
              @click="breakdownTab = 'eligible'"
            >
              Доступные ({{ evaluation?.eligible.length ?? 0 }})
            </button>
          </div>

          <div v-if="activeBreakdownCount === 0" class="segment-builder__empty-list">
            В выбранной категории записей нет.
          </div>

          <ul v-else-if="breakdownTab === 'excluded'" class="segment-builder__list">
            <li
              v-for="item in evaluation?.excluded ?? []"
              :key="`ex-${item.recipientId}`"
              class="segment-builder__row"
            >
              <div class="segment-builder__row-main">
                <code class="segment-builder__id">{{ item.recipientId }}</code>
                <span class="segment-builder__reason">
                  {{ buildExclusionReasonLabel(item.reason, item.detail) }}
                </span>
              </div>
              <FxButton size="tiny" secondary @click="onInspectConsent(item.recipientId)">
                История согласий
              </FxButton>
            </li>
          </ul>

          <ul v-else-if="breakdownTab === 'duplicates'" class="segment-builder__list">
            <li
              v-for="item in evaluation?.duplicates ?? []"
              :key="`dup-${item.recipientId}`"
              class="segment-builder__row"
            >
              <div class="segment-builder__row-main">
                <code class="segment-builder__id">{{ item.recipientId }}</code>
                <span class="segment-builder__reason">
                  Дубль адреса контакта {{ item.duplicateOf }}
                </span>
              </div>
              <FxButton size="tiny" secondary @click="onInspectConsent(item.recipientId)">
                История согласий
              </FxButton>
            </li>
          </ul>

          <ul v-else class="segment-builder__list">
            <li
              v-for="item in evaluation?.eligible ?? []"
              :key="`ok-${item.recipientId}`"
              class="segment-builder__row"
            >
              <div class="segment-builder__row-main">
                <code class="segment-builder__id">{{ item.recipientId }}</code>
                <span class="segment-builder__reason">
                  Подтверждённый адрес #{{ item.destinationHash }}
                </span>
              </div>
              <FxButton size="tiny" secondary @click="onInspectConsent(item.recipientId)">
                История согласий
              </FxButton>
            </li>
          </ul>
        </template>
      </aside>
    </div>

    <!-- Mobile sheet for evaluation summary & exclusion reasons -->
    <FxSheet
      :show="summarySheetOpen"
      title="Итог расчёта и причины исключения"
      variant="panel"
      :dirty="isDirty"
      dirty-label="Условия изменены — требуется пересчёт"
      @close="summarySheetOpen = false"
    >
      <template v-if="forbidden">
        <FxAlert type="error">Доступ запрещён (403). Данные скрыты.</FxAlert>
      </template>
      <template v-else-if="!apiConnected">
        <FxAlert type="warning">API маркетинга не подключён. Реальный охват недоступен.</FxAlert>
      </template>
      <template v-else-if="!summary">
        <p>Расчёт ещё не выполнялся.</p>
      </template>
      <template v-else>
        <div class="segment-builder__summary">
          <div class="segment-builder__kpi">
            <span class="segment-builder__kpi-label">Кандидаты</span>
            <strong class="segment-builder__kpi-value">{{ summary.totalCandidates }}</strong>
          </div>
          <div class="segment-builder__kpi segment-builder__kpi--ok">
            <span class="segment-builder__kpi-label">Доступно</span>
            <strong class="segment-builder__kpi-value">{{ summary.eligibleCount }}</strong>
          </div>
          <div class="segment-builder__kpi segment-builder__kpi--warn">
            <span class="segment-builder__kpi-label">Дубли</span>
            <strong class="segment-builder__kpi-value">{{ summary.duplicateCount }}</strong>
          </div>
          <div class="segment-builder__kpi segment-builder__kpi--muted">
            <span class="segment-builder__kpi-label">Исключено</span>
            <strong class="segment-builder__kpi-value">{{ summary.excludedCount }}</strong>
          </div>
        </div>
        <h4>Исключённые получатели</h4>
        <ul v-if="evaluation && evaluation.excluded.length > 0" class="segment-builder__list">
          <li v-for="item in evaluation.excluded" :key="`sh-${item.recipientId}`" class="segment-builder__row">
            <div class="segment-builder__row-main">
              <code class="segment-builder__id">{{ item.recipientId }}</code>
              <span class="segment-builder__reason">
                {{ buildExclusionReasonLabel(item.reason, item.detail) }}
              </span>
            </div>
            <FxButton
              size="tiny"
              secondary
              @click="summarySheetOpen = false; onInspectConsent(item.recipientId)"
            >
              История согласий
            </FxButton>
          </li>
        </ul>
        <p v-else>Исключённых получателей нет.</p>
      </template>
      <template #footer>
        <FxButton secondary @click="summarySheetOpen = false">
          <template #icon><FxIcon name="x" :size="16" /></template>
          Закрыть
        </FxButton>
      </template>
    </FxSheet>
  </section>
</template>

<style scoped lang="scss">
.segment-builder {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
  min-width: 0;
  outline: none;
}

.segment-builder__header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--spacing-sm);
}

.segment-builder__title-block {
  min-width: 0;

  h2 {
    margin: 0;
    font-size: var(--text-lg, 18px);
    color: var(--color-text);
  }
}

.segment-builder__subtitle {
  margin: var(--spacing-2xs) 0 0;
  font-size: var(--text-sm);
  color: var(--color-text-muted);
}

.segment-builder__badges {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
}

.segment-builder__banner {
  min-width: 0;
}

.segment-builder__mobile-steps {
  display: none;
}

.segment-builder__layout {
  display: grid;
  grid-template-columns: minmax(0, 1.3fr) minmax(300px, 1fr);
  gap: var(--spacing-md);
  align-items: start;
}

.segment-builder__editor {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
  min-width: 0;
}

.segment-builder__panel {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  background: var(--color-bg-elevated);
  padding: var(--spacing-md);
  min-width: 0;
}

.segment-builder__fieldset {
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);

  &:disabled {
    opacity: 0.65;
  }
}

.segment-builder__legend {
  padding: 0 var(--spacing-xs);
  font-size: var(--text-sm);
  font-weight: 600;
  color: var(--color-text);
}

.segment-builder__mode {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-md);
}

.segment-builder__radio {
  display: inline-flex;
  align-items: center;
  gap: var(--spacing-xs);
  font-size: var(--text-sm);
  color: var(--color-text);
  cursor: pointer;
}

.segment-builder__fields {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--spacing-sm);
}

.segment-builder__field {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-2xs);
  font-size: var(--text-sm);
  color: var(--color-text-muted);
  min-width: 0;

  input,
  select,
  textarea {
    width: 100%;
    min-width: 0;
    padding: var(--spacing-xs) var(--spacing-sm);
    border: 1px solid var(--color-border-strong);
    border-radius: var(--radius-md);
    background: var(--color-bg-elevated);
    color: var(--color-text);
    font: inherit;
  }

  textarea {
    resize: vertical;
  }
}

.segment-builder__group-header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: var(--spacing-sm);
}

.segment-builder__logic {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-2xs);
  font-size: var(--text-sm);
  color: var(--color-text-muted);

  select {
    padding: var(--spacing-xs) var(--spacing-sm);
    border: 1px solid var(--color-border-strong);
    border-radius: var(--radius-md);
    background: var(--color-bg-elevated);
    color: var(--color-text);
    font: inherit;
  }
}

.segment-builder__counter {
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
}

.segment-builder__conditions {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  margin-top: var(--spacing-sm);
}

.segment-builder__condition {
  display: grid;
  grid-template-columns: minmax(180px, 1.5fr) minmax(110px, 0.9fr) minmax(120px, 1fr) auto;
  gap: var(--spacing-xs);
  align-items: center;

  select,
  input {
    width: 100%;
    min-width: 0;
    padding: var(--spacing-xs) var(--spacing-sm);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-bg-elevated);
    color: var(--color-text);
    font-size: var(--text-sm);
  }

  &.is-invalid select,
  select.is-invalid {
    border-color: var(--color-text-danger);
  }
}

.segment-builder__subgroup {
  border: 1px dashed var(--color-border-strong);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
  padding: var(--spacing-sm);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
}

.segment-builder__subgroup-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);

  select {
    padding: 4px var(--spacing-xs);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-bg-elevated);
    color: var(--color-text);
    font-size: var(--text-sm);
  }
}

.segment-builder__rule-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
  margin-top: var(--spacing-sm);
}

.segment-builder__hint {
  margin: var(--spacing-xs) 0 0;
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
}

.segment-builder__inline-alert {
  margin-top: var(--spacing-xs);
}

.segment-builder__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: var(--spacing-xs);
}

.segment-builder__mobile-sheet-trigger {
  display: none;
}

.segment-builder__summary-panel {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.segment-builder__summary-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs);

  h3 {
    margin: 0;
    font-size: var(--text-base);
    color: var(--color-text);
  }
}

.segment-builder__dirty-pill {
  display: inline-flex;
  align-items: center;
  padding: 2px var(--spacing-xs);
  border-radius: var(--radius-full);
  font-size: var(--text-xs, 12px);
  font-weight: 500;
  background: var(--color-bg-subtle);
  border: 1px solid var(--color-border-strong);
  color: var(--color-text);
}

.segment-builder__loading {
  padding: var(--spacing-md);
  text-align: center;
  font-size: var(--text-sm);
  color: var(--color-text-muted);
}

.segment-builder__summary {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--spacing-xs);
}

.segment-builder__kpi {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: var(--spacing-sm);
  background: var(--color-bg-subtle);
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.segment-builder__kpi-label {
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
}

.segment-builder__kpi-value {
  font-size: var(--text-xl, 22px);
  color: var(--color-text);
}

.segment-builder__digest,
.segment-builder__meta-line {
  margin: 0;
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
  overflow-wrap: anywhere;

  code {
    font-family: monospace;
    font-size: var(--text-xs, 12px);
  }
}

.segment-builder__comparison {
  padding: var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
  font-size: var(--text-xs, 12px);

  h4 {
    margin: 0 0 var(--spacing-2xs);
    font-size: var(--text-sm);
    color: var(--color-text);
  }

  p {
    margin: 0;
    color: var(--color-text-muted);
  }
}

.segment-builder__breakdown-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-2xs);
  border-bottom: 1px solid var(--color-border);
  padding-bottom: var(--spacing-xs);

  button {
    padding: var(--spacing-2xs) var(--spacing-xs);
    border: 1px solid transparent;
    border-radius: var(--radius-md);
    background: transparent;
    color: var(--color-text-muted);
    font-size: var(--text-xs, 12px);
    cursor: pointer;

    &.is-active {
      color: var(--color-text);
      border-color: var(--color-border-strong);
      background: var(--color-bg-subtle);
      font-weight: 600;
    }
  }
}

.segment-builder__empty-list {
  padding: var(--spacing-sm);
  font-size: var(--text-sm);
  color: var(--color-text-muted);
}

.segment-builder__list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  max-height: 360px;
  overflow-y: auto;
}

.segment-builder__row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs);
  padding: var(--spacing-xs) var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
}

.segment-builder__row-main {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
  flex: 1 1 180px;
}

.segment-builder__id {
  font-size: var(--text-xs, 12px);
  color: var(--color-text);
  overflow-wrap: anywhere;
}

.segment-builder__reason {
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
}

@include fx-respond-below($bp-tablet) {
  .segment-builder__layout {
    grid-template-columns: minmax(0, 1fr);
  }
}

@include fx-respond-below($bp-mobile) {
  .segment-builder__mobile-steps {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: var(--spacing-xs);
  }

  .segment-builder__step-btn {
    position: relative;
    min-height: var(--layout-touch-target);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
    background: var(--color-bg-elevated);
    color: var(--color-text-muted);
    font-size: var(--text-xs, 12px);
    font-weight: 500;
    cursor: pointer;

    &.is-active {
      color: var(--color-text);
      border-color: var(--color-action-primary);
      background: var(--color-bg-subtle);
      font-weight: 600;
    }
  }

  .segment-builder__step-dot {
    display: inline-block;
    width: 8px;
    height: 8px;
    margin-left: 4px;
    border-radius: var(--radius-full);
    background: var(--color-action-primary);
  }

  .segment-builder__fields,
  .segment-builder__condition {
    grid-template-columns: minmax(0, 1fr);
  }

  .is-mobile-hidden {
    display: none;
  }

  .segment-builder__mobile-sheet-trigger {
    display: inline-flex;
  }
}
</style>
